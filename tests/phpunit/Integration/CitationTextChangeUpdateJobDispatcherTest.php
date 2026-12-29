<?php

namespace SCI\Tests\Integration;

use MediaWiki\Context\RequestContext;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;
use SCI\CacheKeyProvider;
use SCI\HookRegistry;
use SCI\Options;
use SMW\DataItems\WikiPage;
use SMW\Tests\SMWIntegrationTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \SCI\CitationTextChangeUpdateJobDispatcher
 * @covers \SCI\CachedReferenceListOutputRenderer
 * @group semantic-cite
 * @group Database
 *
 * @license GPL-2.0-or-later
 */
class CitationTextChangeUpdateJobDispatcherTest extends SMWIntegrationTestCase {

	private HashBagOStuff $cache;

	protected function setUp(): void {
		parent::setUp();

		$this->testEnvironment->tearDown();

		$this->cache = new HashBagOStuff();

		$hookRegistry = new HookRegistry(
			$this->getStore(),
			$this->cache,
			new Options( [
				'numberOfReferenceListColumns' => 1,
				'browseLinkToCitationResource' => false,
				'showTooltipForCitationReference' => false,
				'tooltipRequestCacheTTL' => false,
				'citationReferenceCaptionFormat' => 1,
				'referenceListType' => 'ol',
				'enabledStrictParserValidation' => true,
				'cachePrefix' => 'foo',
				'enabledCitationTextChangeUpdateJob' => true,
				'responsiveMonoColumnCharacterBoundLength' => 100
			] )
		);

		$hookRegistry->register();
	}

	public function testChangedCitationTextTouchesCitingPage(): void {
		$this->editPage( 'CitationSource', '{{#scite:Foo|type=text|citation text=First}}' );
		$this->editPage( 'CitingPage', '[[CiteRef::Foo]]' );
		$this->runJobs( [ 'minJobs' => 0 ] );
		$this->setTouchedOf( 'CitingPage', '20260101000000' );

		$this->editPage( 'CitationSource', '{{#scite:Foo|type=text|citation text=Second}}' );
		$this->runJobs( [ 'minJobs' => 0 ] );

		$this->assertGreaterThan( '20260101000000', $this->touchedOf( 'CitingPage' ) );
	}

	public function testCitingPageShowsChangedCitationTextAfterAViewDuringTheChangeCachedTheOldOne(): void {
		$this->editPage( 'ViewedCitationSource', '{{#scite:Foo|type=text|citation text=First}}' );
		$this->editPage( 'ViewedCitingPage', '[[CiteRef::Foo]]' );
		$this->runJobs( [ 'minJobs' => 0 ] );
		$this->setTouchedOf( 'ViewedCitingPage', '20260101000000' );
		$this->referenceListOf( 'ViewedCitingPage' );
		$referenceListWithOldText = $this->cache->get( $this->referenceListCacheKeyOf( 'ViewedCitingPage' ) );

		$this->editPage( 'ViewedCitationSource', '{{#scite:Foo|type=text|citation text=Second}}' );
		$this->runJobs( [ 'minJobs' => 0 ] );
		$this->cache->set( $this->referenceListCacheKeyOf( 'ViewedCitingPage' ), $referenceListWithOldText );

		$this->assertStringContainsString( 'Second', $this->referenceListOf( 'ViewedCitingPage' ) );
	}

	public function testReferenceListHoldsTheReferencesOfTheViewedParseAfterAnotherTextWasParsed(): void {
		$this->editPage( 'TwoReferencesSource', '{{#scite:Kept1|type=text|citation text=First}} {{#scite:Kept2|type=text|citation text=Second}}' );
		$this->editPage( 'TwoReferencesPage', '[[CiteRef::Kept1]] [[CiteRef::Kept2]]' );
		$viewedParse = $this->parse( 'TwoReferencesPage' );
		$this->parse( 'TwoReferencesPage', '[[CiteRef::Kept2]]' );

		$referenceList = $this->referenceListAddedTo( $viewedParse, 'TwoReferencesPage' );

		$this->assertStringContainsString( 'First', $referenceList );
		$this->assertStringContainsString( 'Second', $referenceList );
	}

	public function testTextWithoutReferencesHasNoReferenceListAfterACitingTextOfThePageWasParsed(): void {
		$this->editPage( 'FormerlyCitingPage', 'Text' );
		$this->parse( 'FormerlyCitingPage', '[[CiteRef::Foo]]' );

		$this->assertSame( '', $this->referenceListAddedTo( $this->parse( 'FormerlyCitingPage' ), 'FormerlyCitingPage' ) );
	}

	public function testSelfCitingPageWithCitationTextDifferingPerParseLeavesNoJobsQueued(): void {
		$this->editPage( 'SelfCitingPage', '[[CiteRef::Foo]] {{#scite:Foo|type=text|citation text=A <pre>x</pre> text}}' );

		$this->runJobs( [ 'minJobs' => 0 ], [ 'maxJobs' => 100 ] );
	}

	public function testPagesCitingEachOtherWithCitationTextsDifferingPerParseLeaveNoJobsQueued(): void {
		$this->editPage( 'MutualPageA', '[[CiteRef::Bar]] {{#scite:Foo|type=text|citation text=A <pre>x</pre> text}}' );
		$this->editPage( 'MutualPageB', '[[CiteRef::Foo]] {{#scite:Bar|type=text|citation text=A <pre>y</pre> text}}' );

		$this->runJobs( [ 'minJobs' => 0 ], [ 'maxJobs' => 100 ] );
	}

	public function testChangedCitationTextTouchesMoreThanTwentyCitingPagesInSeveralJobs(): void {
		$this->testEnvironment->addConfiguration( 'wgUpdateRowsPerJob', 10 );
		$this->editPage( 'CitationSource', '{{#scite:Foo|type=text|citation text=First}}' );

		foreach ( range( 1, 25 ) as $number ) {
			$this->editPage( "CitingPage$number", '[[CiteRef::Foo]]' );
		}

		$this->runJobs( [ 'minJobs' => 0 ] );
		$this->setTouchedOfCitingPages( '20260101000000' );

		$this->editPage( 'CitationSource', '{{#scite:Foo|type=text|citation text=Second}}' );
		$this->runJobs( [ 'minJobs' => 0 ] );

		$this->assertGreaterThan( '20260101000000', $this->earliestTouchedOfCitingPages() );
	}

	public function testChangingSeveralCitationsOfOnePageTouchesThePagesCitingEachOfThem(): void {
		$this->editPage( 'SeveralCitationsSource', '{{#scite:Several1|type=text|citation text=First}} {{#scite:Several2|type=text|citation text=First}}' );
		$this->editPage( 'PageCitingSeveral1', '[[CiteRef::Several1]]' );
		$this->editPage( 'PageCitingSeveral2', '[[CiteRef::Several2]]' );
		$this->runJobs( [ 'minJobs' => 0 ] );
		$this->setTouchedOf( 'PageCitingSeveral1', '20260101000000' );
		$this->setTouchedOf( 'PageCitingSeveral2', '20260101000000' );

		$this->editPage( 'SeveralCitationsSource', '{{#scite:Several1|type=text|citation text=Second}} {{#scite:Several2|type=text|citation text=Second}}' );
		$this->runJobs( [ 'minJobs' => 0 ] );

		$this->assertGreaterThan( '20260101000000', $this->touchedOf( 'PageCitingSeveral1' ) );
		$this->assertGreaterThan( '20260101000000', $this->touchedOf( 'PageCitingSeveral2' ) );
	}

	public function testRemovedCitationLeavesPagesCitingOthersUntouched(): void {
		$this->editPage( 'RemovedCitationSource', '{{#scite:Removed|type=text|citation text=First}}' );
		$this->editPage( 'PageCitingOther', '[[CiteRef::Other]]' );
		$this->runJobs( [ 'minJobs' => 0 ] );
		$this->setTouchedOf( 'PageCitingOther', '20260101000000' );

		$this->editPage( 'RemovedCitationSource', 'Text' );
		$this->runJobs( [ 'minJobs' => 0 ] );

		$this->assertSame( '20260101000000', $this->touchedOf( 'PageCitingOther' ) );
	}

	private function referenceListOf( string $pageName ): string {
		$this->getStore()->clear();
		$this->getServiceContainer()->getLinkCache()->clear();

		return $this->referenceListAddedTo( $this->parse( $pageName ), $pageName );
	}

	private function referenceListAddedTo( ParserOutput $parserOutput, string $pageName ): string {
		$context = new RequestContext();
		$context->setTitle( Title::newFromText( $pageName ) );
		$outputPage = $context->getOutput();
		$outputPage->setRevisionId( $context->getTitle()->getLatestRevID() );
		$text = '';

		$hookContainer = $this->getServiceContainer()->getHookContainer();
		$hookContainer->run( 'OutputPageParserOutput', [ $outputPage, $parserOutput ] );
		$hookContainer->run( 'OutputPageBeforeHTML', [ $outputPage, &$text ] );

		return $text;
	}

	private function parse( string $pageName, ?string $wikitext = null ): ParserOutput {
		$title = Title::newFromText( $pageName );

		return $this->getServiceContainer()->getParserFactory()->create()->parse(
			$wikitext ?? $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title )->getContent()->getText(),
			$title,
			ParserOptions::newFromAnon()
		);
	}

	private function referenceListCacheKeyOf( string $pageName ): string {
		$cacheKeyProvider = new CacheKeyProvider();
		$cacheKeyProvider->setCachePrefix( 'foo' );

		return $cacheKeyProvider->getCacheKeyForReferenceList( WikiPage::newFromText( $pageName )->getHash() );
	}

	private function setTouchedOfCitingPages( string $timestamp ): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'page' )
			->set( [ 'page_touched' => $this->getDb()->timestamp( $timestamp ) ] )
			->where( [ 'page_namespace' => NS_MAIN, $this->getDb()->expr( 'page_title', IExpression::LIKE, new LikeValue( 'CitingPage', $this->getDb()->anyString() ) ) ] )
			->execute();
	}

	private function earliestTouchedOfCitingPages(): string {
		return ConvertibleTimestamp::convert( TS_MW, $this->getDb()->newSelectQueryBuilder()
			->select( 'MIN(page_touched)' )
			->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN, $this->getDb()->expr( 'page_title', IExpression::LIKE, new LikeValue( 'CitingPage', $this->getDb()->anyString() ) ) ] )
			->fetchField() );
	}

	private function setTouchedOf( string $pageName, string $timestamp ): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'page' )
			->set( [ 'page_touched' => $this->getDb()->timestamp( $timestamp ) ] )
			->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $pageName ] )
			->execute();
	}

	private function touchedOf( string $pageName ): string {
		return ConvertibleTimestamp::convert( TS_MW, $this->getDb()->newSelectQueryBuilder()
			->select( 'page_touched' )
			->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $pageName ] )
			->fetchField() );
	}

}
