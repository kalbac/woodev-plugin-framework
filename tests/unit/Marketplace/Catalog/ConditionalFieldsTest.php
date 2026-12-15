<?php
/**
 * Category field conditions in validation and the card builder's input.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Catalog;

use Woodev\Framework\Marketplace\Catalog\Export_Validator;
use Woodev\Framework\Marketplace\Catalog\Field_Conditions;
use Woodev\Framework\Marketplace\Catalog\Field_Definition;
use Woodev\Framework\Marketplace\Catalog\Profile;
use Woodev\Framework\Marketplace\Catalog\Rules\Required_Fields_Rule;
use Woodev\Framework\Marketplace\Catalog\Source;
use Woodev\Framework\Marketplace\Flows\Export_Context;

final class ConditionalFieldsTest extends Validator_Test_Case {
	public function test_or_accepts_a_later_pair_when_the_first_does_not_match(): void {
		$rules = [
			'dependent' => [
				'required' => [
					'operator' => 'or',
					'pairs'    => [
						[ 'field' => 'first', 'operator' => 'filled' ],
						[ 'field' => 'second', 'operator' => 'value', 'values' => [ '0' ] ],
					],
				],
			],
		];
		$read = static function ( string $field ): array {
			return 'second' === $field ? [ '0' ] : [];
		};

		$this->assertTrue( Field_Conditions::evaluate( $rules, $read )['dependent']['required'] );
	}

	public function test_used_refrigerators_require_shelf_only_for_the_applicable_subtypes(): void {
		$validator = new Export_Validator( [ new Required_Fields_Rule( true ) ] );
		$product   = $this->product();
		$profile   = new Profile( null, 'Profile' );
		$context   = [
			'fields'      => [ new Field_Definition( 'Shelf', 'Shelves', true, Field_Definition::TYPE_STRING ) ],
			'field_rules' => [ 'Shelf' => self::rules( 'xolodilniki', 'Shelf' ) ],
		];

		$used  = new Source( Source::FIXED, 'Б/у' );
		$built = new Source( Source::FIXED, 'Встраиваемый' );
		$this->assertSame(
			[ Required_Fields_Rule::CODE_NO_SOURCE ],
			$this->error_codes( $validator->validate( $product, $this->mapping( [ 'Condition' => $used, 'ProductSubType' => $built ] ), $profile, $context ) )
		);
		$this->assertSame( [], $this->validator_errors( $validator, [ 'Condition' => $used ], $context ) );
		$this->assertSame( [], $this->validator_errors( $validator, [ 'Condition' => new Source( Source::FIXED, 'Новое' ), 'ProductSubType' => $built ], $context ) );
	}

	public function test_wholesale_makes_an_optional_field_required(): void {
		$validator = new Export_Validator( [ new Required_Fields_Rule( true ) ] );
		$context   = [
			'fields'      => [ new Field_Definition( 'WholesaleMinOrderType', 'Minimum order type', false, Field_Definition::TYPE_STRING ) ],
			'field_rules' => [ 'WholesaleMinOrderType' => self::rules( 'naushniki_strelkovye', 'WholesaleMinOrderType' ) ],
		];

		$this->assertSame( [], $this->validator_errors( $validator, [], $context ) );
		$this->assertSame(
			[ Required_Fields_Rule::CODE_NO_SOURCE ],
			$this->validator_errors( $validator, [ 'WholesaleType' => new Source( Source::FIXED, 'Да' ) ], $context )
		);
	}

	public function test_builder_uses_all_selected_values_and_omits_inapplicable_saved_values(): void {
		$product = $this->product();
		$profile = new Profile( null, 'Profile' );
		$mapping = $this->mapping( [
			'Delivery'     => new Source( Source::FIXED, 'Постамат' ),
			'ReturnPolicy' => new Source( Source::FIXED, 'По браку — 24 часа' ),
		] );
		$facts = [ 'field_rules' => [ 'ReturnPolicy' => self::rules( 'obuv_2304199', 'ReturnPolicy' ) ] ];
		$saved = [ 'ReturnPolicy' => [ [ 'value' => 'По браку — 24 часа' ] ] ];

		$hidden = new Export_Context( $product, $mapping, $saved, $profile, $facts );
		$this->assertNull( $hidden->mapping()->source_for( 'ReturnPolicy' ) );
		$this->assertArrayNotHasKey( 'ReturnPolicy', $hidden->overrides() );

		$visible = new Export_Context( $product, $mapping, $saved + [ 'Delivery' => [ [ 'value' => 'Постамат' ], [ 'value' => 'ПВЗ' ] ] ], $profile, $facts );
		$this->assertNotNull( $visible->mapping()->source_for( 'ReturnPolicy' ) );
		$this->assertArrayHasKey( 'ReturnPolicy', $visible->overrides() );
	}

	private function validator_errors( Export_Validator $validator, array $sources, array $context ): array {
		return $this->error_codes( $validator->validate( $this->product(), $this->mapping( $sources ), new Profile( null, 'Profile' ), $context ) );
	}

	/** Normalizes the single XML content variant covered by these measured samples. */
	private static function rules( string $leaf, string $field ): array {
		$samples = json_decode( file_get_contents( dirname( __DIR__, 4 ) . '/docs-internal/research/2026-11-26-avito/m2-directory-fields.json' ), true, 512, JSON_THROW_ON_ERROR );
		$rules   = [];

		foreach ( $samples[ $leaf ]['fields'][ $field ]['dependencies'] as $dependency ) {
			$pairs = [];
			foreach ( $dependency['pairs'] as $pair ) {
				$pairs[] = [
					'field'    => $pair['source_field_tag'],
					'operator' => $pair['clause'],
					'values'   => $pair['values'] ?? [],
				];
			}
			$rules[ $dependency['action'] ] = [ 'operator' => $dependency['clause'], 'pairs' => $pairs ];
		}

		return $rules;
	}
}
