<?php
/**
 * Which mapping a product uses and which values override it.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Source;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Flows\Category_Ancestry;
use Woodev\Framework\Marketplace\Flows\Link_Context_Resolver;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Fields;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Settings;
use Woodev\Framework\Marketplace\Settings\Extension_Field;
use Woodev\Tests\Unit\Marketplace\Support\Export_Test_Case;

/**
 * @covers \Woodev\Framework\Marketplace\Flows\Link_Context_Resolver
 * @covers \Woodev\Framework\Marketplace\Flows\Category_Ancestry
 */
final class LinkContextResolverTest extends Export_Test_Case {
	/**
	 * Categories are walked closest first: all direct ones, then their parents, each term once, and a cycle ends.
	 *
	 * @return void
	 */
	public function test_ancestry_is_closest_first_and_survives_a_cycle(): void {
		$parents = [
			1 => 10,
			2 => 10,
			10 => 100,
			100 => 0,
		];

		$ordered = Category_Ancestry::expand(
			[ 1, 2, 1 ],
			static function ( int $term ) use ( $parents ): int {
				return $parents[ $term ] ?? 0;
			}
		);

		$this->assertSame( [ 1, 2, 10, 100 ], $ordered );

		$loop = Category_Ancestry::expand(
			[ 5 ],
			static function ( int $term ): int {
				return 5 === $term ? 6 : 5;
			}
		);

		$this->assertSame( [ 5, 6 ], $loop );
	}

	/**
	 * The mapping comes from the link's explicit id, else the parent row's, else the product's categories.
	 *
	 * @return void
	 */
	public function test_the_mapping_is_explicit_then_parent_then_category(): void {
		$explicit = $this->mappings()->create( 'Явная', null, [ 'category_ref' => 'c-2' ], null, [] );
		$parented = $this->mappings()->create( 'Родитель', null, [ 'category_ref' => 'c-3' ], null, [] );
		$resolver = new Link_Context_Resolver( $this->links(), $this->mappings() );

		$own = $this->add_product();
		$this->add_link( $own, Link_Record::STATE_UNLINKED, [ 'mapping_id' => $explicit ] );
		$this->assertSame( $explicit, $resolver->effective_mapping( $this->account_id, (int) $own->get_id(), [ self::TERM ] )->id() );

		$parent = $this->add_product( [ 'id' => 500, 'type' => 'variable' ] );
		$this->links()->insert_if_absent( Link_Record::parent_row( $this->account_id, 500, [ 'mapping_id' => $parented ] ) );
		$variation = $this->add_product( [ 'parent_id' => 500 ] );
		$this->assertSame( $parented, $resolver->effective_mapping( $this->account_id, (int) $variation->get_id(), [ self::TERM ], 500 )->id(), 'a variation without a row follows its parent row' );

		$plain = $this->add_product();
		$this->assertSame( $this->mapping_id, $resolver->effective_mapping( $this->account_id, (int) $plain->get_id(), [ 999, self::TERM ] )->id() );
		$this->assertNull( $resolver->effective_mapping( $this->account_id, (int) $plain->get_id(), [ 999 ] ) );
		$this->assertSame( $parent->get_id(), 500 );
	}

	/**
	 * A variation's own override wins over the parent's, attribute by attribute.
	 *
	 * @return void
	 */
	public function test_the_variations_override_wins_over_the_parents(): void {
		$resolver = new Link_Context_Resolver( $this->links(), $this->mappings() );

		$this->links()->insert_if_absent(
			Link_Record::parent_row(
				$this->account_id,
				600,
				[
					'attribute_overrides' => [
						'1' => [ [ 'dictionary_value_id' => 7, 'value' => 'parent' ] ],
						'2' => [ [ 'dictionary_value_id' => 0, 'value' => 'only parent' ] ],
					],
				]
			)
		);
		$variation = $this->add_product( [ 'parent_id' => 600 ] );
		$this->add_link( $variation, Link_Record::STATE_UNLINKED, [ 'attribute_overrides' => [ '1' => [ [ 'dictionary_value_id' => 0, 'value' => 'own' ] ] ] ] );

		$values = $resolver->override_values( $this->account_id, (int) $variation->get_id() );
		$this->assertSame( 'own', $values['1'][0]['value'] );
		$this->assertSame( 'only parent', $values['2'][0]['value'] );

		$mapping = $resolver->effective_mapping( $this->account_id, (int) $variation->get_id(), [ self::TERM ] );
		$this->assertSame( Source::FIXED, $mapping->source_for( '1' )->kind() );
		$this->assertSame( 'own', $mapping->source_for( '1' )->value() );
	}

	public function test_product_parent_mapping_and_account_defaults_resolve_by_presence(): void {
		$adapter = new class() implements Catalog_Value_Settings {
			public function catalog_value_fields(): array {
				return [
					'Blank' => Extension_Field::text( 'blank', 'Blank', 'account' ),
					'Flag' => Extension_Field::text( 'flag', 'Flag', 'account' ),
					'Choice' => Extension_Field::select( 'choice', 'Choice', [ '0' => 'Zero', '1' => 'One' ], '1' ),
					'Options' => Extension_Field::multiselect( 'options', 'Options', [ 'A' => 'A', 'B' => 'B' ] ),
					'Address' => Extension_Field::text( 'address', 'Address' ),
					'Cleared' => Extension_Field::text( 'cleared', 'Cleared', 'Fallback' ),
				];
			}
		};
		$account = new Account(
			$this->account_id,
			'fake',
			'Test',
			true,
			[],
			null,
			[
				Catalog_Value_Fields::ACCOUNT_KEY => [
					'options' => [ 'B', 'A' ],
					'address' => 'Fixture address',
					'cleared' => '',
				],
			]
		);
		$mapping_id = $this->mappings()->create( 'Test', null, [ 'category_ref' => 'c-2' ], null, [ 'Choice' => [ 'source' => Source::FIXED, 'value' => '0' ] ] );
		$this->links()->insert_if_absent(
			Link_Record::parent_row(
				$this->account_id,
				600,
				[
					'mapping_id' => $mapping_id,
					'attribute_overrides' => [
						'Blank' => Catalog_Value_Fields::entries( 'parent' ),
						'Flag' => Catalog_Value_Fields::entries( false ),
					],
				]
			)
		);
		$product = $this->add_product( [ 'parent_id' => 600 ] );
		$resolver = new Link_Context_Resolver( $this->links(), $this->mappings(), $adapter );
		$id = (int) $product->get_id();

		list( $mapping, $overrides ) = $resolver->resolve( $account, $id, [], 600 );
		$this->assertSame( 'parent', $mapping->source_for( 'Blank' )->value() );
		$this->assertSame( false, $overrides['Flag'][0]['value'] );
		$this->assertSame( '0', $mapping->source_for( 'Choice' )->value() );
		$this->assertArrayNotHasKey( 'Choice', $overrides );
		$this->assertSame( [ 'B', 'A' ], array_column( $overrides['Options'], 'value' ) );
		$this->assertSame( 'B', $mapping->source_for( 'Options' )->value() );
		$this->assertSame( 'Fixture address', $mapping->source_for( 'Address' )->value() );
		$this->assertSame( '', $overrides['Cleared'][0]['value'] );

		$this->links()->insert_if_absent(
			Link_Record::offer(
				$this->account_id,
				$id,
				0,
				(string) $product->get_sku(),
				[ 'attribute_overrides' => [ 'Blank' => [], 'Options' => Catalog_Value_Fields::entries( [ 'A' ] ) ] ]
			)
		);
		list( $mapping, $overrides ) = $resolver->resolve( $account, $id, [], 600 );
		$this->assertSame( '', $mapping->source_for( 'Blank' )->value() );
		$this->assertSame( [], $overrides['Blank'] );
		$this->assertSame( [ 'A' ], array_column( $overrides['Options'], 'value' ) );
		$this->assertSame( $overrides, $resolver->resolve( $account, $id, [], 600 )[1] );

		$plain = new Link_Context_Resolver( $this->links(), $this->mappings() );
		$this->assertArrayNotHasKey( 'Address', $plain->resolve( $account, $id, [], 600 )[1] );
	}
}
