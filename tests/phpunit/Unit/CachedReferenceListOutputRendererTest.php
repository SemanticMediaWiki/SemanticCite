<?php

namespace SCI\Tests;

use MediaWiki\Title\Title;
use SCI\CachedReferenceListOutputRenderer;
use SCI\CacheKeyProvider;
use SCI\MediaWikiContextInteractor;
use SCI\ReferenceListOutputRenderer;
use Wikimedia\ObjectCache\HashBagOStuff;

/**
 * @covers \SCI\CachedReferenceListOutputRenderer
 * @group semantic-cite
 *
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class CachedReferenceListOutputRendererTest extends \PHPUnit\Framework\TestCase {

	private const TOUCHED = '20260101000000';

	private $referenceListOutputRenderer;
	private $contextInteractor;
	private $namespaceExaminer;
	private $cache;
	private $cacheKeyProvider;

	protected function setUp(): void {
		$this->referenceListOutputRenderer = $this->getMockBuilder( '\SCI\ReferenceListOutputRenderer' )
			->disableOriginalConstructor()
			->getMock();

		$this->contextInteractor = $this->getMockBuilder( '\SCI\MediaWikiContextInteractor' )
			->disableOriginalConstructor()
			->getMock();

		$this->namespaceExaminer = $this->getMockBuilder( '\SMW\NamespaceExaminer' )
			->disableOriginalConstructor()
			->getMock();

		$this->cache = $this->getMockBuilder( '\Wikimedia\ObjectCache\BagOStuff' )
			->disableOriginalConstructor()
			->getMock();

		$this->cacheKeyProvider = $this->getMockBuilder( '\SCI\CacheKeyProvider' )
			->disableOriginalConstructor()
			->getMock();
	}

	public function testCanConstruct() {
		$this->assertInstanceOf(
			'\SCI\CachedReferenceListOutputRenderer',
			new CachedReferenceListOutputRenderer(
				$this->referenceListOutputRenderer,
				$this->contextInteractor,
				$this->namespaceExaminer,
				$this->cache,
				$this->cacheKeyProvider
			)
		);
	}

	public function testUnmodifiedTextForNotEnabledSemanticNamespace() {
		$this->contextInteractor->expects( $this->once() )
			->method( 'getTitle' )
			->willReturn( \MediaWiki\Title\Title::newFromText( __METHOD__ ) );

		$this->contextInteractor->expects( $this->once() )
			->method( 'hasAction' )
			->willReturn( true );

		$this->namespaceExaminer->expects( $this->once() )
			->method( 'isSemanticEnabled' )
			->willReturn( false );

		$instance =	new CachedReferenceListOutputRenderer(
			$this->referenceListOutputRenderer,
			$this->contextInteractor,
			$this->namespaceExaminer,
			$this->cache,
			$this->cacheKeyProvider
		);

		$text = '';
		$instance->addReferenceListToText( $text );

		$this->assertEmpty(
			$text
		);
	}

	public function testRemovalOfPlaceholderForDisabledReferencelist() {
		$this->contextInteractor->expects( $this->once() )
			->method( 'hasMagicWord' )
			->with( 'SCI_NOREFERENCELIST' )
			->willReturn( true );

		$instance =	new CachedReferenceListOutputRenderer(
			$this->referenceListOutputRenderer,
			$this->contextInteractor,
			$this->namespaceExaminer,
			$this->cache,
			$this->cacheKeyProvider
		);

		$text = '<div id="scite-custom-referencelist"><span></span></div>';
		$instance->addReferenceListToText( $text );

		$this->assertEmpty(
			$text
		);
	}

	public function testNoAutoReferencelistOnFileNamespace() {
		$this->contextInteractor->expects( $this->atLeastOnce() )
			->method( 'getTitle' )
			->willReturn( \MediaWiki\Title\Title::newFromText( __METHOD__, NS_FILE ) );

		$this->contextInteractor->expects( $this->once() )
			->method( 'hasAction' )
			->willReturn( true );

		$this->referenceListOutputRenderer->expects( $this->never() )
			->method( 'doRenderReferenceListFor' );

		$this->namespaceExaminer->expects( $this->once() )
			->method( 'isSemanticEnabled' )
			->willReturn( true );

		$instance =	new CachedReferenceListOutputRenderer(
			$this->referenceListOutputRenderer,
			$this->contextInteractor,
			$this->namespaceExaminer,
			$this->cache,
			$this->cacheKeyProvider
		);

		$text = '';
		$instance->addReferenceListToText( $text );
	}

	public function testNextViewServesTheCachedReferenceList() {
		$cache = new HashBagOStuff();
		$this->viewPage( $cache, 'First rendering' );

		$this->assertSame( 'First rendering', $this->viewPage( $cache, 'Second rendering' ) );
	}

	public function testOldRevisionIsNotServedTheReferenceListOfTheLatestOne() {
		$cache = new HashBagOStuff();
		$this->viewPage( $cache, 'List of latest revision' );

		$this->assertSame( 'List of old revision', $this->viewPage( $cache, 'List of old revision', isLatest: false ) );
	}

	public function testLatestRevisionIsNotServedTheReferenceListOfAnOldOne() {
		$cache = new HashBagOStuff();
		$this->viewPage( $cache, 'List of old revision', isLatest: false );

		$this->assertSame( 'List of latest revision', $this->viewPage( $cache, 'List of latest revision' ) );
	}

	public function testReferenceListOfUnknownCitationReferencesIsNotKept() {
		$cache = new HashBagOStuff();
		$this->viewPage( $cache, 'List of unknown references', citationReferences: null );

		$this->assertSame( 'List of known references', $this->viewPage( $cache, 'List of known references' ) );
	}

	public function testParseWithOtherCitationReferencesIsNotServedTheCachedReferenceList() {
		$cache = new HashBagOStuff();
		$this->viewPage( $cache, 'List of Foo', citationReferences: [ 'reference-pos' => [ 'foo' => [ '1-a' ] ] ] );

		$this->assertSame(
			'List of Bar',
			$this->viewPage( $cache, 'List of Bar', citationReferences: [ 'reference-pos' => [ 'bar' => [ '1-a' ] ] ] )
		);
	}

	public function testReferenceListOfAPageTouchedInTheSecondOfTheViewIsNotKept() {
		$cache = new HashBagOStuff();
		$this->viewPage( $cache, 'List with old text', requestTime: self::TOUCHED );

		$this->assertSame( 'List with new text', $this->viewPage( $cache, 'List with new text' ) );
	}

	private function viewPage(
		HashBagOStuff $cache, string $renderedList, bool $isLatest = true, ?array $citationReferences = [], string $requestTime = '20260101000001'
	): string {
		$title = $this->createStub( Title::class );
		$title->method( 'getDBkey' )->willReturn( 'Foo' );
		$title->method( 'getNamespace' )->willReturn( NS_MAIN );
		$title->method( 'getLatestRevID' )->willReturn( 42 );
		$title->method( 'getTouched' )->willReturn( self::TOUCHED );

		$contextInteractor = $this->createStub( MediaWikiContextInteractor::class );
		$contextInteractor->method( 'hasAction' )->willReturn( true );
		$contextInteractor->method( 'getTitle' )->willReturn( $title );
		$contextInteractor->method( 'getLanguageCode' )->willReturn( 'en' );
		$contextInteractor->method( 'isOutputOfLatestRevision' )->willReturn( $isLatest );
		$contextInteractor->method( 'getRequestTime' )->willReturn( $requestTime );
		$contextInteractor->method( 'getCitationReferences' )->willReturn( $citationReferences );

		$referenceListOutputRenderer = $this->createStub( ReferenceListOutputRenderer::class );
		$referenceListOutputRenderer->method( 'doRenderReferenceListFor' )->willReturn( $renderedList );

		$this->namespaceExaminer->method( 'isSemanticEnabled' )->willReturn( true );

		$text = '';
		( new CachedReferenceListOutputRenderer(
			$referenceListOutputRenderer,
			$contextInteractor,
			$this->namespaceExaminer,
			$cache,
			new CacheKeyProvider()
		) )->addReferenceListToText( $text );

		return $text;
	}

}
