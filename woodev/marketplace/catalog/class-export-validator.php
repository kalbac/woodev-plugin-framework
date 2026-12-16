<?php
/**
 * Pre-export validator.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Catalog;

use Woodev\Framework\Marketplace\Catalog\Rules\Category_Mapped_Rule;
use Woodev\Framework\Marketplace\Catalog\Rules\Required_Fields_Rule;
use Woodev\Framework\Marketplace\Catalog\Rules\Selling_Price_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a product against its mapping and profile before anything is sent. Request time, no API calls, no WordPress functions:
 * what the validator cannot read from the product it takes from the {@see Validation_Context}.
 *
 * Each check is a {@see Validation_Rule}. The layer ships the rule classes and the runner; the **list of rules in force for the full
 * scope, and their order, is the marketplace's** and is handed to the constructor (a typical order: category, category still in the
 * tree, required fields, dictionary values, weight and dimensions, images, article, price, currency, variation group). The mapping
 * scope keeps its two neutral rules. Every rule adds its own issues, so one report lists everything wrong with a product at once;
 * the bulk report groups products by the first error.
 *
 * Result shape (stable, read by the export job, the products screen and the validation modal): {@see Validation_Report} per product,
 * {@see Bulk_Validation_Report} for a selection.
 *
 * @since 2.0.29
 */
final class Export_Validator {
	/**
	 * Every rule of the marketplace: the product-dependent checks as well as the mapping checks. The default.
	 */
	public const SCOPE_FULL = 'full';

	/**
	 * Only the category and the field sources: what can be said about a mapping before a product is looked at. The mapping screen's
	 * «Проверить товары этой категории» and a migration acceptance test use it.
	 */
	public const SCOPE_MAPPING = 'mapping';

	public const CODE_NO_CATEGORY     = Category_Mapped_Rule::CODE;
	public const CODE_FIELD_NO_SOURCE = Required_Fields_Rule::CODE_NO_SOURCE;

	/**
	 * Rules of the full scope, in the order they run.
	 *
	 * @var Validation_Rule[]
	 */
	private $full_rules;

	/**
	 * Creates the validator.
	 *
	 * @since 2.0.29
	 *
	 * @param Validation_Rule[] $full_rules The marketplace's rules for the full scope, in the order they run.
	 * @throws \InvalidArgumentException When an element is not a {@see Validation_Rule}.
	 */
	public function __construct( array $full_rules ) {
		foreach ( $full_rules as $rule ) {
			if ( ! $rule instanceof Validation_Rule ) {
				throw new \InvalidArgumentException( 'The full-scope rule list holds something that is not a validation rule.' );
			}
		}

		$this->full_rules = array_values( $full_rules );
	}

	/**
	 * Validates one product.
	 *
	 * @since 2.0.29
	 *
	 * @param \WC_Product         $product WooCommerce product or variation.
	 * @param Mapping             $mapping Effective mapping (the link's overrides already laid over it).
	 * @param Profile             $profile Resolved export profile.
	 * @param array<string,mixed> $context Outside facts; the keys are listed on {@see Validation_Context}.
	 * @return Validation_Report
	 */
	public function validate( \WC_Product $product, Mapping $mapping, Profile $profile, array $context ): Validation_Report {
		if ( ! empty( $context['feed_category_error'] ) && self::SCOPE_MAPPING !== ( $context['scope'] ?? null ) ) {
			return ( new Validation_Report() )->with_issue(
				Validation_Report::ERROR,
				'category_excluded',
				(string) $context['feed_category_error'],
				null,
				Validation_Report::FIX_ACCOUNT
			);
		}

		if ( ! isset( $context['field_states'] ) && ! empty( $context['field_rules'] ) ) {
			$parent                  = ( new Validation_Context( $context ) )->parent_product();
			$context['field_states'] = Field_Conditions::for_product( $context['field_rules'], $mapping, $product, $parent );
		}

		$require_price_currency = ! empty( $context['require_price_currency'] );
		$configured_article     = self::SCOPE_MAPPING !== ( $context['scope'] ?? null ) && ! empty( $context['initial_offer_id_source'] );
		$text_issues = $context['listing_text_issues'] ?? [];
		$states      = $context['field_states'] ?? [];
		$context     = new Validation_Context( $context );
		$report      = new Validation_Report();

		if ( $configured_article ) {
			$report = ( new Rules\Offer_Id_Rule() )->check( $product, $mapping, $profile, $context, $report );
		}

		foreach ( $this->rules( $context->scope() ) as $rule ) {
			if ( $configured_article && $rule instanceof Rules\Offer_Id_Rule ) {
				continue;
			}

			$report = $rule->check( $product, $mapping, $profile, $context, $report );
		}

		if ( self::SCOPE_FULL === $context->scope() ) {
			foreach ( $text_issues as $issue ) {
				if ( $states[ $issue['field_id'] ]['visible'] ?? true ) {
					$report = $report->with_issue( $issue['level'], $issue['code'], $issue['message'], $issue['field_id'], $issue['fix'], $issue['summary'] );
				}
			}
		}

		// File prices must be usable even when the adapter omits the standard selling-price rule.
		$price_error = $context->price_error();
		if ( $require_price_currency && self::SCOPE_FULL === $context->scope() && null !== $price_error
			&& ! in_array( Selling_Price_Rule::CODE_RULE, array_column( $report->errors(), 'code' ), true ) ) {
			return $report->with_issue( Validation_Report::ERROR, Selling_Price_Rule::CODE_RULE, $price_error, null, Validation_Report::FIX_PROFILE );
		}

		return $report;
	}

	/**
	 * Returns the rules of a scope in the order they run.
	 *
	 * @param string $scope `SCOPE_FULL` or `SCOPE_MAPPING`.
	 * @return Validation_Rule[]
	 */
	private function rules( string $scope ): array {
		if ( self::SCOPE_MAPPING === $scope ) {
			return [ new Category_Mapped_Rule(), new Required_Fields_Rule( false ) ];
		}

		return $this->full_rules;
	}
}
