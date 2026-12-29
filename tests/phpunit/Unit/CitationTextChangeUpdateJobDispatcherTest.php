<?php

namespace SCI\Tests;

use JobQueueGroup;
use MediaWiki\Cache\LinkBatchFactory;
use SCI\CacheKeyProvider;
use SCI\CitationTextChangeUpdateJobDispatcher;
use SMW\DataItems\Blob;
use SMW\DataItems\WikiPage;
use Wikimedia\ObjectCache\HashBagOStuff;

/**
 * @covers \SCI\CitationTextChangeUpdateJobDispatcher
 * @group semantic-cite
 *
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class CitationTextChangeUpdateJobDispatcherTest extends \PHPUnit\Framework\TestCase {

	private $store;
	private $referenceBacklinksLookup;
	private $cache;
	private $cacheKeyProvider;

	protected function setUp(): void {
		$this->store = $this->getMockBuilder( '\SMW\SQLStore\SQLStore' )
			->disableOriginalConstructor()
			->getMock();

		$this->referenceBacklinksLookup = $this->getMockBuilder( '\SCI\ReferenceBacklinksLookup' )
			->disableOriginalConstructor()
			->getMock();

		$this->cache = new HashBagOStuff();
		$this->cacheKeyProvider = new CacheKeyProvider();
	}

	public function testCanConstruct() {
		$this->assertInstanceOf(
			'\SCI\CitationTextChangeUpdateJobDispatcher',
			$this->newDispatcher()
		);
	}

	public function testChangedCitationTextClearsReferenceListCacheOfCitingPages() {
		$this->givenCitationTextChangeCitedBy( [ new WikiPage( 'Bar', NS_MAIN ), new WikiPage( 'Baz', NS_MAIN ) ] );
		$this->cacheReferenceListOf( [ 'Bar', 'Baz', 'Unrelated' ] );

		$this->newDispatcher()->dispatchUpdateJobFor(
			WikiPage::newFromText( __METHOD__ ),
			$this->newChangeOpWithDiff( $this->newCitationTextDiff( 'insert' ) )
		);

		$this->assertSame(
			[ 'Unrelated' ],
			$this->pagesWithCachedReferenceList( [ 'Bar', 'Baz', 'Unrelated' ] )
		);
	}

	public function testDisabledDispatcherKeepsReferenceListCacheOfCitingPages() {
		$this->givenCitationTextChangeCitedBy( [ new WikiPage( 'Bar', NS_MAIN ) ] );
		$this->cacheReferenceListOf( [ 'Bar' ] );

		$instance = $this->newDispatcher();
		$instance->setEnabledUpdateJobState( false );

		$instance->dispatchUpdateJobFor(
			WikiPage::newFromText( __METHOD__ ),
			$this->newChangeOpWithDiff( $this->newCitationTextDiff( 'insert' ) )
		);

		$this->assertSame(
			[ 'Bar' ],
			$this->pagesWithCachedReferenceList( [ 'Bar' ] )
		);
	}

	/**
	 * @dataProvider citationTextDiffActionProvider
	 */
	public function testDispatchJobForDiffableChange( $action ) {
		$this->givenCitationTextChangeCitedBy( [ new WikiPage( 'Bar', NS_MAIN ) ] );

		$this->assertTrue(
			$this->newDispatcher()->dispatchUpdateJobFor(
				WikiPage::newFromText( __METHOD__ ),
				$this->newChangeOpWithDiff( $this->newCitationTextDiff( $action ) )
			)
		);
	}

	public function testDispatchJobForNoValidDiff() {
		$this->givenCitationTextChangeCitedBy( [ new WikiPage( 'Bar', NS_MAIN ) ] );

		$this->assertFalse(
			$this->newDispatcher()->dispatchUpdateJobFor(
				WikiPage::newFromText( __METHOD__ ),
				$this->newChangeOpWithDiff( [] )
			)
		);
	}

	public static function citationTextDiffActionProvider() {
		yield [ 'delete' ];
		yield [ 'insert' ];
	}

	private function newDispatcher(): CitationTextChangeUpdateJobDispatcher {
		return new CitationTextChangeUpdateJobDispatcher(
			$this->store,
			$this->referenceBacklinksLookup,
			$this->cache,
			$this->cacheKeyProvider,
			$this->createMock( JobQueueGroup::class ),
			$this->createMock( LinkBatchFactory::class ),
			300
		);
	}

	private function givenCitationTextChangeCitedBy( array $citingPages ): void {
		$idTable = $this->getMockBuilder( '\SMW\SQLStore\EntityStore\EntityIdManager' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'getDataItemsFromList' ] )
			->getMock();

		$idTable->method( 'getDataItemsFromList' )
			->willReturn( [ new WikiPage( 'Foo', NS_MAIN ) ] );

		$connection = $this->getMockBuilder( '\SMW\MediaWiki\Connection\Database' )
			->disableOriginalConstructor()
			->getMock();

		$connection->method( 'onTransactionCommitOrIdle' )
			->willReturnCallback( static function ( callable $callback ) {
				$callback();
			} );

		$this->store->method( 'getPropertyTableInfoFetcher' )
			->willReturn( $this->createMock( '\SMW\SQLStore\PropertyTableInfoFetcher' ) );

		$this->store->method( 'getObjectIds' )
			->willReturn( $idTable );

		$this->store->method( 'getConnection' )
			->willReturn( $connection );

		$this->referenceBacklinksLookup->method( 'tryToFindCitationKeyFor' )
			->willReturn( new Blob( 'Foo' ) );

		$this->referenceBacklinksLookup->method( 'findAllReferenceBacklinksFor' )
			->willReturn( $citingPages );
	}

	private function newCitationTextDiff( string $action ): array {
		return [
			'sci_cite_text' => [
				$action => [
					[ 's_id' => 42 ]
				]
			]
		];
	}

	private function newChangeOpWithDiff( array $diff ) {
		$changeOp = $this->getMockBuilder( '\SMW\SQLStore\ChangeOp\ChangeOp' )
			->disableOriginalConstructor()
			->getMock();

		$changeOp->method( 'getOrderedDiffByTable' )
			->willReturn( $diff );

		return $changeOp;
	}

	private function cacheReferenceListOf( array $pageNames ): void {
		foreach ( $pageNames as $pageName ) {
			$this->cache->set( $this->referenceListCacheKeyOf( $pageName ), [ 'revId' => 1 ] );
		}
	}

	private function pagesWithCachedReferenceList( array $pageNames ): array {
		return array_values( array_filter(
			$pageNames,
			fn ( $pageName ) => $this->cache->get( $this->referenceListCacheKeyOf( $pageName ) ) !== false
		) );
	}

	private function referenceListCacheKeyOf( string $pageName ): string {
		return $this->cacheKeyProvider->getCacheKeyForReferenceList(
			( new WikiPage( $pageName, NS_MAIN ) )->getHash()
		);
	}

}
