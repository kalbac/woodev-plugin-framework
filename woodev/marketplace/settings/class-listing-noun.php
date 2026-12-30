<?php
/**
 * The forms of a marketplace's listing noun.
 *
 * @package Woodev\Framework\Marketplace\Settings
 */

namespace Woodev\Framework\Marketplace\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies the noun forms used in sentences about marketplace listings.
 *
 * @since 2.1.72
 */
final class Listing_Noun {
	/** @var array<string,string> Translated noun forms. */
	private $forms = [];

	/**
	 * Creates a noun from its translated lower-case forms.
	 * The dative `to_one` is reserved for phrases such as «по объявлению».
	 *
	 * @since 2.1.72
	 * @param array<string,string> $forms `one`, `of_one`, `to_one`, `acc`, `with_one`, `about_one`, `many`, `of_many`,
	 *                                    meaning «объявление», «объявления», «объявлению», «объявление»,
	 *                                    «с объявлением», «об объявлении», «объявления», «объявлений» respectively.
	 * @throws \InvalidArgumentException If a required form is missing, blank or not a string.
	 */
	public function __construct( array $forms ) {
		foreach ( [ 'one', 'of_one', 'to_one', 'acc', 'with_one', 'about_one', 'many', 'of_many' ] as $form ) {
			$value = $forms[ $form ] ?? null;
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				throw new \InvalidArgumentException( 'The listing noun has no form "' . $form . '".' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The form name is a literal above.
			}
			$this->forms[ $form ] = trim( $value );
		}
	}

	/**
	 * Returns custom wording when the descriptor provides it.
	 *
	 * @since 2.1.72
	 * @param Settings_Descriptor $descriptor Marketplace descriptor.
	 * @return self|null Null keeps the existing marketplace copy.
	 */
	public static function for_descriptor( Settings_Descriptor $descriptor ): ?self {
		return $descriptor instanceof Listing_Wording ? $descriptor->listing_noun() : null;
	}

	/**
	 * Returns a translated form, optionally capitalised for the start of a sentence.
	 *
	 * @since 2.1.72
	 * @param string $form One of the forms accepted by the constructor.
	 * @param bool   $capitalised Whether to capitalise the initial letter.
	 * @throws \InvalidArgumentException If the form is unknown.
	 * @return string
	 */
	public function form( string $form, bool $capitalised = false ): string {
		if ( ! isset( $this->forms[ $form ] ) ) {
			throw new \InvalidArgumentException( 'Unknown listing noun form.' );
		}

		$text = $this->forms[ $form ];
		return $capitalised ? Posting_Noun::capitalised( $text ) : $text;
	}
}
