<?php

namespace SCI;

use SMW\DataItems\WikiPage;
use SMW\NamespaceExaminer;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class CachedReferenceListOutputRenderer {

	/**
	 * @var ReferenceListOutputRenderer
	 */
	private $referenceListOutputRenderer;

	/**
	 * @var MediaWikiContextInteractor
	 */
	private $contextInteractor;

	/**
	 * @var NamespaceExaminer
	 */
	private $namespaceExaminer;

	/**
	 * @var BagOStuff
	 */
	private $cache;

	/**
	 * @var CacheKeyProvider
	 */
	private $cacheKeyProvider;

	/**
	 * @var WikiPage
	 */
	private $subject;

	/**
	 * @var array
	 */
	private $defaultOptions = [];

	/**
	 * @since 1.0
	 *
	 * @param ReferenceListOutputRenderer $referenceListOutputRenderer
	 * @param MediaWikiContextInteractor $contextInteractor
	 * @param NamespaceExaminer $namespaceExaminer
	 * @param BagOStuff $cache
	 * @param CacheKeyProvider $cacheKeyProvider
	 */
	public function __construct( ReferenceListOutputRenderer $referenceListOutputRenderer, MediaWikiContextInteractor $contextInteractor, NamespaceExaminer $namespaceExaminer, BagOStuff $cache, CacheKeyProvider $cacheKeyProvider ) {
		$this->referenceListOutputRenderer = $referenceListOutputRenderer;
		$this->contextInteractor = $contextInteractor;
		$this->namespaceExaminer = $namespaceExaminer;
		$this->cache = $cache;
		$this->cacheKeyProvider = $cacheKeyProvider;
	}

	/**
	 * @since 1.0
	 *
	 * @return WikiPage
	 */
	public function getSubject() {
		if ( $this->subject === null ) {
			$this->subject = WikiPage::newFromTitle( $this->contextInteractor->getTitle() );
		}

		return $this->subject;
	}

	/**
	 * @since 1.0
	 *
	 * @param string &$text
	 */
	public function addReferenceListToText( &$text ) {
		if ( $this->contextInteractor->hasMagicWord( 'SCI_NOREFERENCELIST' ) || !$this->contextInteractor->hasAction( 'view' ) ) {
			return $this->removeReferenceListPlaceholder( $text );
		}

		if ( !$this->namespaceExaminer->isSemanticEnabled( $this->getSubject()->getNamespace() ) ) {
			return '';
		}

		$this->addReferenceListToCorrectTextPosition( $text );
	}

	private function removeReferenceListPlaceholder( &$text ) {
		if ( strpos( $text, 'scite-custom-referencelist' ) === false ) {
			return null;
		}

		return $text = preg_replace(
			"/<div id=\"scite-custom-referencelist\"([^>]*)>(?:\\s*<div[^>]*>\\s*)?(<h2|<span)([^>]*>.*?)(?:<\\/div>\\s*)?<\\/div>/s",
			'',
			$text
		);
	}

	private function addReferenceListToCorrectTextPosition( &$text ) {
		// Remember the default options before trying to replace all list
		// placeholders to ensure to reset options to the default option
		// for when a list doesn't specify an option
		$this->defaultOptions = [
			'listtype' => $this->referenceListOutputRenderer->getReferenceListType(),
			'columns'  => $this->referenceListOutputRenderer->getNumberOfReferenceListColumns(),
			'browse'   => $this->referenceListOutputRenderer->getBrowseLinkToCitationResourceVisibility()
		];

		// Find out whether to place the list into a custom position or not
		if ( strpos( $text, 'scite-custom-referencelist' ) !== false ) {
			return $text = preg_replace_callback(
				"/<div id=\"scite-custom-referencelist\"([^>]*)>(?:\\s*<div[^>]*>\\s*)?(<h2|<span)([^>]*>.*?)(?:<\\/div>\\s*)?<\\/div>/s",
				[ $this, 'getCustomizedRenderedHtmlReferenceList' ],
				$text
			);
		}

		// #27 auto-referencelist for the NS_FILE can not be managed accurately therefore
		// disable such list
		if ( $this->contextInteractor->getTitle()->getNamespace() !== NS_FILE ) {
			$text .= $this->getRenderedHtmlReferenceList();
		}
	}

	private function getCustomizedRenderedHtmlReferenceList( $customOptions ) {
		$this->searchForReferenceListHeaderTocId( $customOptions );

		// Reset options
		$this->referenceListOutputRenderer->setReferenceListHeader( '' );
		$this->referenceListOutputRenderer->setReferenceListType( $this->defaultOptions['listtype'] );
		$this->referenceListOutputRenderer->setNumberOfReferenceListColumns( $this->defaultOptions['columns'] );
		$this->referenceListOutputRenderer->setBrowseLinkToCitationResourceVisibility( $this->defaultOptions['browse'] );

		$customOptions = explode( 'data-', $customOptions[1] );

		$references = '';
		$fingerprint = '';

		foreach ( $customOptions as $options ) {

			if ( strpos( $options, '=' ) === false ) {
				continue;
			}

			$options = explode( '=', trim( str_replace( '"', '', $options ) ) );
			$this->doFilterValidOption( $options, $references, $fingerprint );
		}

		return $this->getRenderedHtmlReferenceList( $references, $fingerprint );
	}

	private function searchForReferenceListHeaderTocId( array $options ) {
		$headerId = [];
		$this->referenceListOutputRenderer->setReferenceListHeaderTocId( '' );

		// We know where to expect the index from preg_*
		if ( isset( $options[3] ) ) {
			preg_match( "/id=\"(.*)\"/", $options[3], $headerId );
		}

		if ( $headerId !== [] ) {
			$this->referenceListOutputRenderer->setReferenceListHeaderTocId( $headerId[1] );
		}
	}

	private function doFilterValidOption( $options, &$references, &$fingerprint ) {
		$columns = '';
		$header = '';

		switch ( $options[0] ) {
			case 'browselinks':
				$this->referenceListOutputRenderer->setBrowseLinkToCitationResourceVisibility(
					filter_var( $options[1], FILTER_VALIDATE_BOOLEAN )
				);
				break;
			case 'listtype':
				$this->referenceListOutputRenderer->setReferenceListType( $options[1] );
				break;
			case 'columns':
				$columns = $options[1] < 0 ? 0 : $options[1];
				$this->referenceListOutputRenderer->setNumberOfReferenceListColumns(
					$columns
				);
				break;
			case 'header':
				$header = $options[1];
				$this->referenceListOutputRenderer->setReferenceListHeader( $header );
				break;
			case 'references':
				$references = $options[1];
				break;
		}

		$fingerprint = $header . $columns;
	}

	private function getRenderedHtmlReferenceList( $references = '', $fingerprint = '' ) {
		$citationReferences = $this->contextInteractor->getCitationReferences();

		if ( !$this->isCacheable( $citationReferences ) ) {
			return $this->renderReferenceList( $references, $citationReferences );
		}

		$lang = $this->contextInteractor->getLanguageCode();

		// Keep the root cache entry based on the subject to ensure
		// that it can be flushed at once
		$key = $this->cacheKeyProvider->getCacheKeyForReferenceList(
			$this->getSubject()->getHash()
		);

		$revId = $this->contextInteractor->getTitle()->getLatestRevID();
		$touched = $this->contextInteractor->getTitle()->getTouched();

		// Create an individual hash for when loose references are used, and for
		// when another parse of the same revision yields other references
		$renderedReferenceListHash = md5(
			$this->getSubject()->getHash() . $references . $fingerprint . json_encode( $citationReferences['reference-pos'] ?? [] )
		);

		$container = $this->cache->get( $key );

		if ( !is_array( $container ) || ( $container['revId'] ?? null ) != $revId || ( $container['touched'] ?? null ) !== $touched ) {
			$container = [];
		}

		if ( isset( $container['text'][$lang][$renderedReferenceListHash] ) ) {
			return $container['text'][$lang][$renderedReferenceListHash];
		}

		$renderedReferenceList = $this->renderReferenceList( $references, $citationReferences );

		$container['revId'] = $revId;
		$container['touched'] = $touched;
		$container['text'][$lang][$renderedReferenceListHash] = $renderedReferenceList;

		$this->cache->set(
			$key,
			$container
		);

		return $renderedReferenceList;
	}

	private function isCacheable( ?array $citationReferences ): bool {
		return $citationReferences !== null
			&& $this->contextInteractor->isOutputOfLatestRevision()
			&& $this->wasTouchedBeforeRequest();
	}

	/**
	 * page_touched counts in seconds and htmlCacheUpdate jobs skip a page already
	 * touched in the same second, so a list with the text from before a citation
	 * change made in that second would never be dropped.
	 */
	private function wasTouchedBeforeRequest(): bool {
		return $this->contextInteractor->getTitle()->getTouched() < $this->contextInteractor->getRequestTime();
	}

	private function renderReferenceList( string $references, ?array $citationReferences ): string {
		return $this->referenceListOutputRenderer->doRenderReferenceListFor(
			$this->getSubject(),
			json_decode( html_entity_decode( $references ) ),
			$citationReferences
		);
	}

}
