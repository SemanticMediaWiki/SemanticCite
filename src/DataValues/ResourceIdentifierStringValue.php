<?php

namespace SCI\DataValues;

use MediaWiki\Html\Html;
use SMW\DataItems\Blob;
use SMW\DataValues\StringValue;

/**
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class ResourceIdentifierStringValue extends StringValue {

	/**
	 * @var ResourceIdentifierStringValueParser
	 */
	private $resourceIdentifierStringValueParser;

	/**
	 * @param string $typeid
	 */
	public function __construct( $typeid = '' ) {
		parent::__construct( $typeid );
		$this->resourceIdentifierStringValueParser = new ResourceIdentifierStringValueParser( $typeid );
	}

	/**
	 * @see StringValue::parseUserValue
	 */
	protected function parseUserValue( $value ): void {
		$inputValue = $value;
	// $this->m_caption = $value;

		if ( !$this->resourceIdentifierStringValueParser->parse( $value ) ) {
			$this->addError( wfMessage( 'sci-datavalue-invalid-id-value', $inputValue, $this->resourceIdentifierStringValueParser->getCanonicalName() )->inContentLanguage()->escaped() );
			$this->m_dataitem = new Blob( 'ERROR' );
			return;
		}

		parent::parseUserValue( $value );
	}

	/**
	 * @see StringValue::getShortWikiText
	 */
	public function getShortWikiText( $linker = null ) {
		if ( !$this->isValid() ) {
			return '';
		}

		if ( !$this->m_caption ) {
			$this->m_caption = $this->m_dataitem->getString();
		}

		if ( $preferredCaption = $this->getPreferredCaption() ) {
			return htmlspecialchars( $preferredCaption );
		}

		if ( $linker === null ) {
			return htmlspecialchars( $this->m_caption );
		}

		return Html::rawElement(
			'span',
			[
				'class' => 'plainlinks'
			],
			'[' . $this->getTargetLink( urlencode( $this->m_caption ) ) . ' ' . htmlspecialchars( $this->m_caption ) . ']'
		);
	}

	/**
	 * @see StringValue::getShortHTMLText
	 */
	public function getShortHTMLText( $linker = null ) {
		if ( !$this->isValid() ) {
			return '';
		}

		if ( !$this->m_caption ) {
			$this->m_caption = $this->m_dataitem->getString();
		}

		if ( $preferredCaption = $this->getPreferredCaption() ) {
			return htmlspecialchars( $preferredCaption );
		}

		if ( $linker === null ) {
			return htmlspecialchars( $this->m_caption );
		}

		return Html::element(
			'a',
			[
				'href'   => $this->getTargetLink( $this->m_caption ),
				'target' => '_blank'
			],
			$this->m_caption
		);
	}

	/**
	 * @see StringValue::getLongWikiText
	 */
	public function getLongWikiText( $linked = null ) {
		return $this->getShortWikiText( $linked );
	}

	/**
	 * @see StringValue::getLongHTMLText
	 */
	public function getLongHTMLText( $linker = null ) {
		return $this->getShortHTMLText( $linker );
	}

	/**
	 * @see DataValue::getPreferredCaption
	 */
	public function getPreferredCaption() {
		if ( $this->m_outformat == '-' ) {
			return $this->m_caption;
		}

		return false;
	}

	private function getTargetLink( $target ) {
		return $this->resourceIdentifierStringValueParser->getResourceTargetUri() . $target;
	}

}
