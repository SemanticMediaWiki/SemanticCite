<?php

namespace SCI;

use JobQueueGroup;
use JobSpecification;
use MediaWiki\Cache\LinkBatchFactory;
use SMW\DataItems\Blob;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\SQLStore\ChangeOp\ChangeOp;
use SMW\Store;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * If a citation text was altered then lookup the pages that reference it,
 * clear their cached reference list and purge their HTML caches.
 *
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class CitationTextChangeUpdateJobDispatcher {

	/**
	 * @var bool
	 */
	private $enabledUpdateJobState = true;

	/**
	 * @since  1.0
	 */
	public function __construct(
		private readonly Store $store,
		private readonly ReferenceBacklinksLookup $referenceBacklinksLookup,
		private readonly BagOStuff $cache,
		private readonly CacheKeyProvider $cacheKeyProvider,
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly int $pagesPerJob
	) {
	}

	/**
	 * @since  1.0
	 *
	 * @param bool $enabledUpdateJobState
	 */
	public function setEnabledUpdateJobState( $enabledUpdateJobState ) {
		$this->enabledUpdateJobState = $enabledUpdateJobState;
	}

	/**
	 * @since  1.0
	 *
	 * @param WikiPage $subject
	 * @param ChangeOp $changeOp
	 *
	 * @return bool
	 */
	public function dispatchUpdateJobFor( WikiPage $subject, ChangeOp $changeOp ) {
		if ( !$this->enabledUpdateJobState ) {
			return false;
		}

		$tableName = $this->store->getPropertyTableInfoFetcher()->findTableIdForProperty(
			new Property( PropertyRegistry::SCI_CITE_TEXT )
		);

		$subjectIdList = $this->getSubjectListFrom(
			$changeOp->getOrderedDiffByTable( $tableName )
		);

		if ( ( $citationKeys = $this->findCitationKeys( $subjectIdList ) ) === [] ) {
			return false;
		}

		$this->store->getConnection( 'mw.db' )->onTransactionCommitOrIdle(
			function () use ( $subject, $citationKeys ) {
				$this->refreshPagesCiting( $citationKeys, $subject );
			}
		);

		return true;
	}

	private function getSubjectListFrom( array $orderedDiff ) {
		$subjectIdList = [];

		// Find out whether a cite text object was altered
		foreach ( $orderedDiff as $key => $value ) {

			if ( strpos( $key, 'sci_cite_text' ) === false ) {
				continue;
			}

			if ( !isset( $value['delete'] ) ) {
				$value['delete'] = [];
			}

			foreach ( $value['delete'] as $delete ) {
				$subjectIdList[] = $delete['s_id'];
			}

			if ( !isset( $value['insert'] ) ) {
				$value['insert'] = [];
			}

			foreach ( $value['insert'] as $insert ) {
				$subjectIdList[] = $insert['s_id'];
			}
		}

		return $subjectIdList;
	}

	/**
	 * @return Blob[]
	 */
	private function findCitationKeys( array $subjectIdList ): array {
		if ( $subjectIdList === [] ) {
			return [];
		}

		$citationKeys = [];

		foreach ( $this->store->getObjectIds()->getDataItemsFromList( $subjectIdList ) as $dataItem ) {
			$citationKey = $this->referenceBacklinksLookup->tryToFindCitationKeyFor( $dataItem );

			if ( $citationKey !== null ) {
				$citationKeys[$citationKey->getString()] = $citationKey;
			}
		}

		return $citationKeys;
	}

	/**
	 * Works through the citing pages in batches, as a citation can have more of
	 * them than fit in memory.
	 *
	 * @param Blob[] $citationKeys
	 */
	private function refreshPagesCiting( array $citationKeys, WikiPage $subject ): void {
		$citingPages = [];

		foreach ( $this->iterateCitingPages( $citationKeys ) as $citingPage ) {
			$citingPages[] = $citingPage;

			if ( count( $citingPages ) === $this->pagesPerJob ) {
				$this->refreshCitingPages( $citingPages, $subject );
				$citingPages = [];
			}
		}

		if ( $citingPages !== [] ) {
			$this->refreshCitingPages( $citingPages, $subject );
		}
	}

	/**
	 * @param Blob[] $citationKeys
	 *
	 * @return iterable<WikiPage>
	 */
	private function iterateCitingPages( array $citationKeys ): iterable {
		$seen = [];

		foreach ( $citationKeys as $citationKey ) {
			foreach ( $this->referenceBacklinksLookup->findAllReferenceBacklinksFor( $citationKey ) as $citingPage ) {
				$hash = $citingPage->getHash();

				if ( !isset( $seen[$hash] ) ) {
					$seen[$hash] = true;
					yield $citingPage;
				}
			}
		}
	}

	/**
	 * @param WikiPage[] $citingPages
	 */
	private function refreshCitingPages( array $citingPages, WikiPage $subject ): void {
		$this->cache->deleteMulti( array_map(
			fn ( WikiPage $citingPage ) => $this->cacheKeyProvider->getCacheKeyForReferenceList( $citingPage->getHash() ),
			$citingPages
		) );

		$pages = $this->getPagesById( $citingPages );

		if ( $pages !== [] ) {
			$this->jobQueueGroup->lazyPush(
				new JobSpecification( 'htmlCacheUpdate', [ 'pages' => $pages ], [], $subject->getTitle() )
			);
		}
	}

	/**
	 * @param WikiPage[] $citingPages
	 *
	 * @return array<int, array{int, string}>
	 */
	private function getPagesById( array $citingPages ): array {
		$titles = array_filter( array_map(
			static fn ( WikiPage $citingPage ) => $citingPage->getTitle(),
			$citingPages
		) );

		// Loads the page IDs in one query
		$linkBatch = $this->linkBatchFactory->newLinkBatch( $titles );
		$linkBatch->setCaller( __METHOD__ );
		$linkBatch->execute();

		$pages = [];

		foreach ( $titles as $title ) {
			if ( $title->getArticleID() > 0 ) {
				$pages[$title->getArticleID()] = [ $title->getNamespace(), $title->getDBkey() ];
			}
		}

		return $pages;
	}
}
