<?php

namespace SCI\Tests\Integration;

use SCI\HookRegistry;
use SCI\Options;
use SMW\Tests\SMWIntegrationTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \SCI\CitationTextChangeUpdateJobDispatcher
 * @group semantic-cite
 * @group Database
 *
 * @license GPL-2.0-or-later
 */
class CitationTextChangeUpdateJobDispatcherTest extends SMWIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->testEnvironment->tearDown();

		$hookRegistry = new HookRegistry(
			$this->getStore(),
			new HashBagOStuff(),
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
