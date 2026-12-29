<?php

namespace SCI;

use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;
use SMW\DataItems\DataItem;
use SMW\DataItems\WikiPage;
use SMW\DataTypeRegistry;
use SMW\Services\ServicesFactory as ApplicationFactory;
use SMW\Store;
use WeakMap;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class HookRegistry {

	/**
	 * @var array
	 */
	private $handlers = [];

	/**
	 * @var Options
	 */
	private $options;

	/**
	 * @var CitationReferencePositionJournal
	 */
	private $citationReferencePositionJournal;

	/**
	 * @since 1.0
	 *
	 * @param Store $store
	 * @param BagOStuff $cache
	 * @param Options $options
	 */
	public function __construct( Store $store, BagOStuff $cache, Options $options ) {
		$this->options = $options;

		$this->addCallbackHandlers(
			$store,
			$cache,
			$this->options
		);
	}

	/**
	 * @note Usually only used during unit/integration testing
	 *
	 * @since  1.0
	 *
	 * @param string $key
	 * @param mixed $value
	 */
	public function setOption( $key, $value ) {
		$this->options->set( $key, $value );
	}

	/**
	 * @since  1.0
	 *
	 * @param string $name
	 *
	 * @return bool
	 */
	public function isRegistered( $name ) {
		return \MediaWiki\MediaWikiServices::getInstance()->getHookContainer()->isRegistered( $name );
	}

	/**
	 * @since  1.0
	 */
	public function clear() {
		if ( !defined( 'MW_PHPUNIT_TEST' ) ) {
			return;
		}

		foreach ( $this->handlers as $name => $callback ) {
			\MediaWiki\MediaWikiServices::getInstance()->getHookContainer()->clear( $name );
		}
	}

	/**
	 * @since  1.0
	 *
	 * @param string $name
	 *
	 * @return callable|false
	 */
	public function getHandlerFor( $name ) {
		return isset( $this->handlers[$name] ) ? $this->handlers[$name] : false;
	}

	/**
	 * @since  1.0
	 */
	public function register() {
		// *** not clear why this has been added
		//if ( !defined( 'MW_PHPUNIT_TEST' ) ) {
		//	return;
		//}

		foreach ( $this->handlers as $name => $callback ) {
			\MediaWiki\MediaWikiServices::getInstance()->getHookContainer()->register( $name, $callback );
		}
	}

	/**
	 * @see https://www.semantic-mediawiki.org/wiki/Hooks/SMW::Config::BeforeCompletion
	 *
	 * @since  1.3
	 *
	 * @param array &$config
	 *
	 * @return bool
	 */
	public static function onBeforeConfigCompletion( &$config ) {
		$exemptionlist = [
			PropertyRegistry::SCI_CITE
		];

		// Exclude listed properties from indexing
		if ( isset( $config['smwgFulltextSearchPropertyExemptionList'] ) ) {
			$config['smwgFulltextSearchPropertyExemptionList'] = array_merge(
				$config['smwgFulltextSearchPropertyExemptionList'],
				$exemptionlist
			);
		}

		// Exclude listed properties from dependency detection as each of the
		// selected object would trigger an automatic change without the necessary
		// human intervention and can therefore produce unwanted query updates
		if ( isset( $config['smwgQueryDependencyPropertyExemptionList'] ) ) {
			$config['smwgQueryDependencyPropertyExemptionList'] = array_merge(
				$config['smwgQueryDependencyPropertyExemptionList'],
				$exemptionlist
			);
		}

		return true;
	}

	public function onDataTypeInit() {
		$dataTypeRegistry = DataTypeRegistry::getInstance();

		$dataTypeRegistry->registerDatatype(
			'_sci_ref',
			'\SCI\DataValues\CitationReferenceValue',
			DataItem::TYPE_BLOB
		);

		$types = [
			'_sci_doi',
			'_sci_pmcid',
			'_sci_pmid',
			'_sci_oclc',
			'_sci_viaf',
			'_sci_olid'
		];

		foreach ( $types as $type ) {
			$dataTypeRegistry->registerDatatype(
				$type,
				'\SCI\DataValues\ResourceIdentifierStringValue',
				DataItem::TYPE_BLOB
			);
		}

		$callback = function () {
			return $this->citationReferencePositionJournal;
		};

		// SMW 3.1+
		if ( method_exists( $dataTypeRegistry, 'registerCallable' ) ) {
			$dataTypeRegistry->registerCallable( '_sci_ref', 'sci.citationreferencepositionjournal', $callback );
		} else {
			$dataTypeRegistry->registerExtraneousFunction(
				'\SCI\CitationReferencePositionJournal',
				$callback
			);
		}

		return true;
	}

	private function addCallbackHandlers( $store, $cache, $options ) {
		$propertyRegistry = new PropertyRegistry();
		$namespaceExaminer = ApplicationFactory::getInstance()->getNamespaceExaminer();

		$cacheKeyProvider = new CacheKeyProvider();
		$cacheKeyProvider->setCachePrefix( $options->get( 'cachePrefix' ) );

		$this->citationReferencePositionJournal = new CitationReferencePositionJournal(
			$cache,
			$cacheKeyProvider
		);

		$referenceBacklinksLookup = new ReferenceBacklinksLookup( $store );

		/**
		 * @see https://www.semantic-mediawiki.org/wiki/Hooks/SMW::Property::initProperties
		 */
		$this->handlers['SMW::Property::initProperties'] = static function ( $corePropertyRegistry ) use ( $propertyRegistry ) {
			return $propertyRegistry->registerTo( $corePropertyRegistry );
		};

		/**
		 * @see https://www.semantic-mediawiki.org/wiki/Hooks/SMW::DataType::initTypes
		 */
		$this->handlers['SMW::DataType::initTypes'] = [ $this, 'onDataTypeInit' ];

		/**
		 * @see https://www.semantic-mediawiki.org/wiki/Hooks/SMW::Browse::AfterIncomingPropertiesLookupComplete
		 */
		$this->handlers['SMW::Browse::AfterIncomingPropertiesLookupComplete'] = static function ( $store, $semanticData, $requestOptions ) use ( $referenceBacklinksLookup ) {
			$referenceBacklinksLookup->setRequestOptions( $requestOptions );
			$referenceBacklinksLookup->setStore( $store );

			$referenceBacklinksLookup->addReferenceBacklinksTo(
				$semanticData
			);

			return true;
		};

		$this->handlers['SMW::Browse::BeforeIncomingPropertyValuesFurtherLinkCreate'] = static function ( $property, $subject, &$html ) use ( $referenceBacklinksLookup ) {
			return $referenceBacklinksLookup->getSpecialPropertySearchFurtherLink( $property, $subject, $html );
		};

		/**
		 * @see https://www.semantic-mediawiki.org/wiki/Hooks/SMW::Parser::BeforeMagicWordsFinder
		 */
		$this->handlers['SMW::Parser::BeforeMagicWordsFinder'] = static function ( array &$magicWords ) {
			$magicWords = array_merge( $magicWords, [ 'SCI_NOREFERENCELIST' ] );
			return true;
		};

		/**
		 * @see https://www.semantic-mediawiki.org/wiki/Hooks/SMW::SQLStore::AddCustomFixedPropertyTables
		 */
		$this->handlers['SMW::SQLStore::AddCustomFixedPropertyTables'] = static function ( array &$customFixedProperties ) use( $propertyRegistry ) {
			$properties = [
				$propertyRegistry::SCI_CITE_KEY,
				$propertyRegistry::SCI_CITE_REFERENCE,
				$propertyRegistry::SCI_CITE_TEXT,
				$propertyRegistry::SCI_CITE,
				$propertyRegistry::SCI_DOI,
				$propertyRegistry::SCI_PMCID,
				$propertyRegistry::SCI_PMID,
				$propertyRegistry::SCI_OCLC,
				$propertyRegistry::SCI_VIAF,
				$propertyRegistry::SCI_OLID
			];

			foreach ( $properties as $property ) {
				$customFixedProperties[$property] = str_replace( '__', '_', $property );
			}

			return true;
		};

		/**
		 * @see https://www.mediawiki.org/wiki/Manual:Hooks/BeforePageDisplay
		 */
		$this->handlers['BeforePageDisplay'] = static function ( &$outputPage, &$skin ) use( $namespaceExaminer, $options ) {
			if ( !$namespaceExaminer->isSemanticEnabled( $outputPage->getTitle()->getNamespace() ) ) {
				return true;
			}

			$outputPage->addModuleStyles( 'ext.scite.styles' );

			$outputPage->addModules(
				[
					'ext.scite.styles',
					'ext.scite.tooltip'
				]
			);

			$outputPage->addJsConfigVars( 'ext.scite.config', [
				'showTooltipForCitationReference' => $options->get( 'showTooltipForCitationReference' ),
				'tooltipRequestCacheTTL' => $options->get( 'tooltipRequestCacheTTL' ),
				'cachePrefix' => $options->get( 'cachePrefix' )
			] );

			return true;
		};

		/**
		 * @note This is bit of a hack but there is no other way to get access to
		 * the ParserOutput so that it can be used in OutputPageBeforeHTML. The words
		 * and the citation references are carried over on the OutputPage's own metadata, since OutputPage does
		 * not merge extension data itself.
		 *
		 * @see https://www.mediawiki.org/wiki/Manual:Hooks/OutputPageParserOutput
		 */
		$this->handlers['OutputPageParserOutput'] = static function ( &$outputPage, $parserOutput ) {
			$outputPage->getMetadata()->setExtensionData(
				'smwmagicwords',
				$parserOutput->getExtensionData( 'smwmagicwords' )
			);

			$outputPage->getMetadata()->setExtensionData(
				'sci-citationreferences',
				$parserOutput->getExtensionData( 'sci-citationreferences' )
			);

			return true;
		};

		/**
		 * @see https://www.mediawiki.org/wiki/Manual:Hooks/OutputPageBeforeHTML
		 */
		$this->handlers['OutputPageBeforeHTML'] = function ( &$outputPage, &$text ) use ( $store, $namespaceExaminer, $cache, $cacheKeyProvider, $options ) {
			$referenceListFactory = new ReferenceListFactory(
				$store,
				$namespaceExaminer,
				$this->citationReferencePositionJournal
			);

			$cachedReferenceListOutputRenderer = $referenceListFactory->newCachedReferenceListOutputRenderer(
				new MediaWikiContextInteractor( $outputPage->getContext() ),
				$cache,
				$cacheKeyProvider,
				$options
			);

			$cachedReferenceListOutputRenderer->addReferenceListToText( $text );

			return true;
		};

		/**
		 * @see https://www.semantic-mediawiki.org/wiki/Hooks#SMW::Store::BeforeDataUpdateComplete
		 */
		$this->handlers['SMW::Store::BeforeDataUpdateComplete'] = function ( $store, $semanticData ) use ( $cache, $cacheKeyProvider ) {
			$hash = $semanticData->getSubject()->getHash();

			// No remaining reference means it is time to purge the cache once
			// more because as long as a CiteRef exists, CitationReferencePositionJournal
			// is able recompute and update the entries but with no CiteRef left
			// the last entry will remain and needs to be purged at this point
			if ( !$this->citationReferencePositionJournal->hasCitationReference( $semanticData ) ) {
				$cache->delete(
					$cacheKeyProvider->getCacheKeyForCitationReference( $hash )
				);
			}

			$cache->delete(
				$cacheKeyProvider->getCacheKeyForReferenceList( $hash )
			);

			return true;
		};

		/**
		 * @see https://www.semantic-mediawiki.org/wiki/Hooks#SMW::SQLStore::AfterDeleteSubjectComplete
		 */
		$this->handlers['SMW::SQLStore::AfterDeleteSubjectComplete'] = static function ( $store, $title ) use ( $cache, $cacheKeyProvider ) {
			$hash = WikiPage::newFromTitle( $title )->getHash();

			$cache->delete(
				$cacheKeyProvider->getCacheKeyForCitationReference( $hash )
			);

			$cache->delete(
				$cacheKeyProvider->getCacheKeyForReferenceList( $hash )
			);

			return true;
		};

		/**
		 * @see https://www.semantic-mediawiki.org/wiki/Hooks#SMW::SQLStore::AfterDataUpdateComplete
		 */
		$this->handlers['SMW::SQLStore::AfterDataUpdateComplete'] = static function ( $store, $semanticData, $compositePropertyTableDiffIterator ) use ( $referenceBacklinksLookup, $cache, $cacheKeyProvider, $options ) {
			$referenceBacklinksLookup->setStore( $store );

			$citationTextChangeUpdateJobDispatcher = new CitationTextChangeUpdateJobDispatcher(
				$store,
				$referenceBacklinksLookup,
				$cache,
				$cacheKeyProvider,
				MediaWikiServices::getInstance()->getJobQueueGroup(),
				MediaWikiServices::getInstance()->getLinkBatchFactory(),
				MediaWikiServices::getInstance()->getMainConfig()->get( MainConfigNames::UpdateRowsPerJob )
			);

			$citationTextChangeUpdateJobDispatcher->setEnabledUpdateJobState(
				$options->get( 'enabledCitationTextChangeUpdateJob' )
			);

			$citationTextChangeUpdateJobDispatcher->dispatchUpdateJobFor(
				$semanticData->getSubject(),
				$compositePropertyTableDiffIterator
			);

			return true;
		};

		$journalsBeforeParse = new WeakMap();

		/**
		 * @see https://www.mediawiki.org/wiki/Manual:Hooks/ParserClearState
		 */
		$this->handlers['ParserClearState'] = function ( $parser ) use ( $journalsBeforeParse ) {
			if ( $this->isPageParse( $parser ) ) {
				$journalsBeforeParse[$parser] = $this->findJournalOfPageParsedBy( $parser );
			}

			return true;
		};

		/**
		 * @note The journal is shared by all parses of a page, so it belongs to this
		 * parse only if this parse changed it.
		 *
		 * @see https://www.mediawiki.org/wiki/Manual:Hooks/ParserAfterTidy
		 */
		$this->handlers['ParserAfterTidy'] = function ( $parser ) use ( $journalsBeforeParse ) {
			if ( $this->isPageParse( $parser ) ) {
				$journal = $this->findJournalOfPageParsedBy( $parser );

				$parser->getOutput()->setExtensionData(
					'sci-citationreferences',
					$journal === null || $journal === ( $journalsBeforeParse[$parser] ?? null ) ? [] : $journal
				);
			}

			return true;
		};

		/**
		 * @see https://www.mediawiki.org/wiki/Manual:Hooks/ParserFirstCallInit
		 */
		$this->handlers['ParserFirstCallInit'] = static function ( &$parser ) use ( $namespaceExaminer, $options ) {
			$parserFunctionFactory = new ParserFunctionFactory();

			[ $name, $definition, $flag ] = $parserFunctionFactory->newSciteParserFunctionDefinition(
				$namespaceExaminer,
				$options
			);

			$parser->setFunctionHook( $name, $definition, $flag );

			[ $name, $definition, $flag ] = $parserFunctionFactory->newReferenceListParserFunctionDefinition();

			$parser->setFunctionHook( $name, $definition, $flag );

			return true;
		};
	}

	private function isPageParse( Parser $parser ): bool {
		return $parser->getPage() !== null && !$parser->getOptions()->getInterfaceMessage();
	}

	private function findJournalOfPageParsedBy( Parser $parser ): ?array {
		return $this->citationReferencePositionJournal->getJournalBySubject(
			WikiPage::newFromTitle( Title::newFromPageReference( $parser->getPage() ) )
		);
	}

}
