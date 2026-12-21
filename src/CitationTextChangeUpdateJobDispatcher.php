<?php

namespace SCI;

use JobQueueGroup;
use JobSpecification;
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
	 * @var Store
	 */
	private $store;

	/**
	 * @var ReferenceBacklinksLookup
	 */
	private $referenceBacklinksLookup;

	private BagOStuff $cache;

	private CacheKeyProvider $cacheKeyProvider;

	private JobQueueGroup $jobQueueGroup;

	private int $pagesPerJob;

	/**
	 * @var bool
	 */
	private $enabledUpdateJobState = true;

	/**
	 * @since  1.0
	 *
	 * @param Store $store
	 * @param ReferenceBacklinksLookup $referenceBacklinksLookup
	 */
	public function __construct(
		Store $store,
		ReferenceBacklinksLookup $referenceBacklinksLookup,
		BagOStuff $cache,
		CacheKeyProvider $cacheKeyProvider,
		JobQueueGroup $jobQueueGroup,
		int $pagesPerJob
	) {
		$this->store = $store;
		$this->referenceBacklinksLookup = $referenceBacklinksLookup;
		$this->cache = $cache;
		$this->cacheKeyProvider = $cacheKeyProvider;
		$this->jobQueueGroup = $jobQueueGroup;
		$this->pagesPerJob = $pagesPerJob;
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

		if ( ( $citingPages = $this->findCitingPages( $subjectIdList ) ) === [] ) {
			return false;
		}

		$this->store->getConnection( 'mw.db' )->onTransactionCommitOrIdle(
			function () use ( $subject, $citingPages ) {
				$this->refreshCitingPages( $subject, $citingPages );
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
	 * @return WikiPage[]
	 */
	private function findCitingPages( array $subjectIdList ): array {
		if ( $subjectIdList === [] ) {
			return [];
		}

		$dataItems = $this->store->getObjectIds()->getDataItemsFromList( $subjectIdList );
		$citingPages = [];

		foreach ( $dataItems as $dataItem ) {
			$referenceBacklinks = $this->referenceBacklinksLookup->findAllReferenceBacklinksFor(
				$this->referenceBacklinksLookup->tryToFindCitationKeyFor( $dataItem )
			);

			foreach ( $referenceBacklinks as $referenceBacklink ) {
				$citingPages[$referenceBacklink->getHash()] = $referenceBacklink;
			}
		}

		return $citingPages;
	}

	/**
	 * @param WikiPage[] $citingPages
	 */
	private function refreshCitingPages( WikiPage $subject, array $citingPages ): void {
		$cacheKeys = [];
		$pages = [];

		foreach ( $citingPages as $citingPage ) {
			$cacheKeys[] = $this->cacheKeyProvider->getCacheKeyForReferenceList( $citingPage->getHash() );

			$title = $citingPage->getTitle();
			$pageId = $title === null ? 0 : $title->getArticleID();

			if ( $pageId > 0 ) {
				$pages[$pageId] = [ $title->getNamespace(), $title->getDBkey() ];
			}
		}

		$this->cache->deleteMulti( $cacheKeys );

		foreach ( array_chunk( $pages, $this->pagesPerJob, true ) as $pagesOfJob ) {
			$this->jobQueueGroup->lazyPush(
				new JobSpecification( 'htmlCacheUpdate', [ 'pages' => $pagesOfJob ], [], $subject->getTitle() )
			);
		}
	}
}
