<?php
/**
 * Assembles a listing's catalog text from product and account values.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Mapping;
use Woodev\Framework\Marketplace\Catalog\Source;
use Woodev\Framework\Marketplace\Catalog\Source_Resolver;
use Woodev\Framework\Marketplace\Catalog\Validation_Report;
use Woodev\Framework\Marketplace\Settings\Listing_Text_Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves assembled text to a fixed source before validation and export.
 *
 * @since 2.1.58
 */
final class Listing_Text {
	/**
	 * Applies the account rules to the effective mapping.
	 *
	 * @since 2.1.58
	 * @param Listing_Text_Settings $settings Adapter policy.
	 * @param Account               $account  Account.
	 * @param Mapping               $mapping  Mapping after account and product values were resolved.
	 * @param \WC_Product           $product  Exported product or variation.
	 * @param \WC_Product|null      $parent   Parent of the variation.
	 * @return array{Mapping,Validation_Report}
	 */
	public static function resolve( Listing_Text_Settings $settings, Account $account, Mapping $mapping, \WC_Product $product, ?\WC_Product $parent ): array {
		$rules   = $settings->listing_text_settings( $account );
		$sources = $mapping->sources();
		$report  = new Validation_Report();
		$hidden  = $rules['hidden_tags'] ?? [ 'hide' ];
		$title   = $rules['title_field'] ?? '';
		$desc    = $rules['description_field'] ?? '';

		if ( '' !== $title ) {
			$limit = $rules['title_limit'] ?? PHP_INT_MAX;
			if ( ! isset( $sources[ $title ] ) ) {
				$name   = self::plain( self::field( 'parent_name', $product, $parent ), $hidden );
				$values = [];
				if ( ! empty( $rules['append_variation_values'] ) && $product->get_parent_id() > 0 ) {
					foreach ( array_keys( $product->get_attributes() ) as $key ) {
						$source = new Source( Source::WC_ATTRIBUTE, '', (string) $key );
						foreach ( Source_Resolver::values( $source, $product ) as $value ) {
							$values[] = self::plain( $value, $hidden );
						}
					}
				}

				$suffix    = implode( ', ', array_filter( $values, 'strlen' ) );
				$budget    = '' === $suffix ? $limit : max( 0, $limit - mb_strlen( $suffix ) - 1 );
				$shortened = self::shorten_name( $name, $budget );
				if ( '' === $shortened && '' === $suffix ) {
					$shortened = $name;
				}
				$assembled = self::join( ' ', [ $shortened, $suffix ] );
				$filtered  = self::filter( 'title', $assembled, $account, $product, $parent );
				$text      = $assembled === $filtered ? $assembled : self::plain( $filtered, $hidden );

				if ( $shortened !== $name && mb_strlen( $text ) <= $limit ) {
					/* translators: %d: maximum listing title length. */
					$report = $report->with_issue( Validation_Report::WARNING, 'listing_title_shortened', sprintf( __( 'Название сокращено до %d знаков', 'woodev-plugin-framework' ), $limit ), $title, Validation_Report::FIX_PRODUCT );
				}
				$sources[ $title ] = new Source( Source::FIXED, $text );
			}

			$source = $sources[ $title ] ?? null;
			if ( null !== $source ) {
				$text = Source_Resolver::values( $source, $product, $parent )[0] ?? '';
				if ( mb_strlen( $text ) > $limit ) {
					/* translators: %d: maximum listing title length. */
					$report = $report->with_issue( Validation_Report::ERROR, 'listing_title_too_long', sprintf( __( 'Название длиннее %d знаков', 'woodev-plugin-framework' ), $limit ), $title, Validation_Report::FIX_PRODUCT );
				}
				$check = $rules['title_error'] ?? null;
				$error = null === $check || '' === $text ? null : $check( $text );
				if ( null !== $error && '' !== $error ) {
					$report = $report->with_issue( Validation_Report::ERROR, 'listing_title_content', $error, $title, Validation_Report::FIX_PRODUCT );
				}
			}
		}

		if ( '' !== $desc ) {
			if ( ! isset( $sources[ $desc ] ) ) {
				$allowed    = $rules['allowed_html'] ?? [];
				$line_break = isset( $allowed['br'] ) ? '<br>' : "\n";
				$separator  = $rules['separator'] ?? $line_break;
				$parts      = self::description_parts( $rules['blocks'] ?? [], $product, $parent, $line_break, $rules['free_text'] ?? '', $hidden );
				$parts     = array_map(
					static function ( string $part ) use ( $hidden, $allowed ): string {
						return trim( wp_kses( self::without_hidden( $part, $hidden ), $allowed ) );
					},
					$parts
				);
				$text = self::filter( 'description', self::join( $separator, $parts ), $account, $product, $parent );
				$sources[ $desc ] = new Source( Source::FIXED, trim( wp_kses( self::without_hidden( $text, $hidden ), $allowed ) ) );
			}

			$limit = $rules['description_limit'] ?? PHP_INT_MAX;
			$text  = Source_Resolver::values( $sources[ $desc ], $product, $parent )[0] ?? '';
			if ( mb_strlen( $text ) > $limit ) {
				/* translators: %d: maximum listing description length. */
				$report = $report->with_issue( Validation_Report::ERROR, 'listing_description_too_long', sprintf( __( 'Описание длиннее %d знаков', 'woodev-plugin-framework' ), $limit ), $desc, Validation_Report::FIX_PRODUCT );
			}
		}

		return [ new Mapping( $mapping->id(), $mapping->remote_category(), $mapping->profile_id(), $sources ), $report ];
	}

	/**
	 * Reads text blocks; a variation's own description precedes the first selected WooCommerce text.
	 *
	 * @param list<string>     $blocks    Ordered blocks.
	 * @param \WC_Product      $product   Product or variation.
	 * @param \WC_Product|null $parent    Parent of the variation.
	 * @param string           $separator Description separator.
	 * @param string           $free_text Account text.
	 * @param string[]         $hidden    Hidden tag names.
	 * @return string[]
	 */
	private static function description_parts( array $blocks, \WC_Product $product, ?\WC_Product $parent, string $separator, string $free_text, array $hidden ): array {
		$parts          = [];
		$base           = $parent ?? $product;
		$variation_text = null !== $parent ? self::field( 'description', $product ) : '';

		foreach ( $blocks as $block ) {
			if ( 'short' === $block || 'full' === $block ) {
				if ( '' !== $variation_text ) {
					$parts[]        = $variation_text;
					$variation_text = '';
				}
				$parts[] = self::field( 'short' === $block ? 'short_description' : 'description', $base );
			} elseif ( 'attributes' === $block ) {
				$parts[] = self::attributes( $product, $parent, $separator, $hidden );
			} elseif ( 'free_text' === $block ) {
				$parts[] = $free_text;
			}
		}

		return $parts;
	}

	/**
	 * Prints variation attributes before the other attributes, one per line.
	 *
	 * @param \WC_Product      $product   Product or variation.
	 * @param \WC_Product|null $parent    Parent of the variation.
	 * @param string           $separator Separator used between attribute lines.
	 * @param string[]         $hidden    Hidden tag names.
	 * @return string
	 */
	private static function attributes( \WC_Product $product, ?\WC_Product $parent, string $separator, array $hidden ): string {
		$variation = [];
		$other     = [];

		foreach ( ( $parent ?? $product )->get_attributes() as $key => $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute ) {
				continue;
			}

			$source   = new Source( Source::WC_ATTRIBUTE, '', (string) $key );
			$variable = $attribute->get_variation();
			$values   = array_map(
				static function ( string $value ) use ( $hidden ): string {
					return trim( self::without_hidden( $value, $hidden ) );
				},
				Source_Resolver::values( $source, $variable ? $product : ( $parent ?? $product ) )
			);
			$values = self::join( ', ', $values );
			if ( '' === $values ) {
				continue;
			}

			$label = self::without_hidden( wc_attribute_label( $attribute->get_name(), $parent ?? $product ), $hidden );
			$line  = esc_html( $label . ': ' . $values );
			if ( $variable ) {
				$variation[] = $line;
			} else {
				$other[] = $line;
			}
		}

		return implode( $separator, array_merge( $variation, $other ) );
	}

	/**
	 * Reads an existing WooCommerce field source.
	 *
	 * @param string           $key     Field key.
	 * @param \WC_Product      $product Product.
	 * @param \WC_Product|null $parent  Parent of the variation.
	 * @return string
	 */
	private static function field( string $key, \WC_Product $product, ?\WC_Product $parent = null ): string {
		return Source_Resolver::values( new Source( Source::FIELD, '', $key ), $product, $parent )[0] ?? '';
	}

	/**
	 * Takes whole words that fit before the attribute suffix.
	 *
	 * @param string $name   Product name.
	 * @param int    $budget Space available.
	 * @return string
	 */
	private static function shorten_name( string $name, int $budget ): string {
		if ( mb_strlen( $name ) <= $budget ) {
			return $name;
		}

		$prefix = mb_substr( $name, 0, $budget + 1 );

		return (string) preg_replace( '/\s*\S*$/u', '', $prefix );
	}

	/**
	 * Filters the assembled text before final sanitization and validation.
	 *
	 * @param string           $kind    Hook suffix.
	 * @param string           $text    Text.
	 * @param Account          $account Account.
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent of the variation.
	 * @return string
	 */
	private static function filter( string $kind, string $text, Account $account, \WC_Product $product, ?\WC_Product $parent ): string {
		/**
		 * Filters the assembled listing title or description.
		 *
		 * @since 2.1.58
		 * @param string           $text    Assembled listing text.
		 * @param \WC_Product      $product Product or variation.
		 * @param Account          $account Marketplace account.
		 * @param \WC_Product|null $parent  Parent of the variation.
		 */
		$filtered = apply_filters( "woodev_marketplace_{$account->adapter_id()}_listing_{$kind}", $text, $product, $account, $parent );

		return is_string( $filtered ) ? $filtered : $text;
	}

	/**
	 * Strips hidden content, HTML and excess whitespace from a title part.
	 *
	 * @param string   $text   Title text.
	 * @param string[] $hidden Hidden tag names.
	 * @return string
	 */
	private static function plain( string $text, array $hidden ): string {
		$text = html_entity_decode( wp_strip_all_tags( self::without_hidden( $text, $hidden ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Drops nested sections enclosed by merchant-defined tags.
	 *
	 * @param string   $text Text to clean.
	 * @param string[] $tags Hidden tag names.
	 * @return string
	 */
	private static function without_hidden( string $text, array $tags ): string {
		$tags = array_filter(
			array_map( 'strtolower', $tags ),
			static function ( string $tag ): bool {
				return 1 === preg_match( '/^[a-z][a-z0-9_-]*$/D', $tag );
			}
		);
		if ( [] === $tags ) {
			return $text;
		}

		// Read whole tags so markup inside an attribute or HTML comment is ignored.
		preg_match_all( '~<!--.*?-->(*SKIP)(*F)|<(/?)([a-z][a-z0-9_:-]*)(?=[\s/>])(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>~is', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$out   = '';
		$from  = 0;
		$stack = [];
		foreach ( $matches as $match ) {
			list( $token, $offset ) = $match[0];
			$tag = strtolower( $match[2][0] );
			if ( ! in_array( $tag, $tags, true ) ) {
				continue;
			}
			if ( [] === $stack ) {
				$out .= substr( $text, $from, $offset - $from );
			}
			$from = $offset + strlen( $token );
			if ( '/' === $match[1][0] ) {
				if ( end( $stack ) === $tag ) {
					array_pop( $stack );
				}
			} elseif ( '/>' !== substr( $token, -2 ) ) {
				$stack[] = $tag;
			}
		}

		return $out . ( [] === $stack ? substr( $text, $from ) : '' );
	}

	/**
	 * Joins populated pieces, including the string "0".
	 *
	 * @param string   $separator Separator.
	 * @param string[] $parts     Pieces.
	 * @return string
	 */
	private static function join( string $separator, array $parts ): string {
		return implode( $separator, array_filter( $parts, 'strlen' ) );
	}
}
