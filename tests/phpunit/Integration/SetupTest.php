<?php

namespace SCI\Tests\Integration;

use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use SCI\Setup;

/**
 * Integration, for the MediaWiki services with which the extension registers its
 * hooks and builds its cache.
 *
 * @covers \SCI\Setup
 * @group semantic-cite
 *
 * @license GPL-2.0-or-later
 */
class SetupTest extends MediaWikiIntegrationTestCase {

	public function testCachePrefixIsWikiIdWhenMediaWikiHasNoCachePrefixSetting(): void {
		$this->setMwGlobals( [ 'wgCachePrefix' => false, 'scigCachePrefix' => '' ] );
		$this->removeCachePrefixSetting();

		Setup::onExtensionFunction();

		$this->assertSame( WikiMap::getCurrentWikiId(), $GLOBALS['scigCachePrefix'] );
	}

	public function testCachePrefixKeepsAnExplicitCachePrefixSetting(): void {
		$this->setMwGlobals( [ 'wgCachePrefix' => 'my-prefix', 'scigCachePrefix' => '' ] );

		Setup::onExtensionFunction();

		$this->assertSame( 'my-prefix', $GLOBALS['scigCachePrefix'] );
	}

	/**
	 * As in MediaWiki 1.47. Older versions need the setting to build their cache
	 * factory, so that is built first.
	 */
	private function removeCachePrefixSetting(): void {
		$this->getServiceContainer()->getObjectCacheFactory();
		unset( $GLOBALS['wgCachePrefix'] );
	}

}
