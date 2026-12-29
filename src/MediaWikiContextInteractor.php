<?php

namespace SCI;

use MediaWiki\Context\IContextSource;
use MediaWiki\Title\Title;

/**
 * Helper class to avoid making objects depend on the IContextSource and instead
 * provide dedicated methods to access a specific aspect of the context.
 *
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 * @reviewer thomas-topway-it
 */
class MediaWikiContextInteractor {

	/**
	 * @var IContextSource
	 */
	private $context;

	/**
	 * @since 1.0
	 *
	 * @param IContextSource $context
	 */
	public function __construct( IContextSource $context ) {
		$this->context = $context;
	}

	/**
	 * @since 1.0
	 *
	 * @param string $magicword
	 *
	 * @return bool
	 */
	public function hasMagicWord( $magicword ) {
		$magicWords = $this->context->getOutput()->getMetadata()->getExtensionData( 'smwmagicwords' ) ?? [];

		return in_array( $magicword, $magicWords );
	}

	/**
	 * @return array|null Journal of the parse being output, null if that parse did not record it
	 */
	public function getCitationReferences(): ?array {
		return $this->context->getOutput()->getMetadata()->getExtensionData( 'sci-citationreferences' );
	}

	public function isOutputOfLatestRevision(): bool {
		return $this->context->getOutput()->getRevisionId() === $this->getTitle()->getLatestRevID();
	}

	/**
	 * @return string Start of the request in TS_MW format
	 */
	public function getRequestTime(): string {
		return wfTimestamp( TS_MW, (int)$_SERVER['REQUEST_TIME'] );
	}

	/**
	 * @since 1.0
	 *
	 * @param string $action
	 *
	 * @return bool
	 */
	public function hasAction( $action ) {
		return \Action::getActionName( $this->context ) === $action;
	}

	/**
	 * @since 1.0
	 *
	 * @return Title
	 */
	public function getTitle() {
		return $this->context->getTitle();
	}

	/**
	 * @since 1.0
	 *
	 * @return string
	 */
	public function getLanguageCode() {
		return $this->context->getLanguage()->getCode();
	}

}
