<?php
/**
 * Listing text with real WooCommerce attribute labels and the WordPress HTML allowlist.
 *
 * @package Woodev\Tests\Integration
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Mapping;
use Woodev\Framework\Marketplace\Flows\Listing_Text;
use Woodev\Framework\Marketplace\Settings\Listing_Text_Settings;
use Woodev\Tests\Integration\TestCase;

/**
 * Exercises the WooCommerce and WordPress boundary with a synthetic variation.
 *
 * @covers \Woodev\Framework\Marketplace\Flows\Listing_Text
 */
final class ListingTextTest extends TestCase {
	public function test_a_selected_taxonomy_value_and_clean_html_reach_the_listing(): void {
		register_taxonomy( 'pa_af12_colour', 'product' );
		$label = static function ( string $label, string $name ): string {
			return 'pa_af12_colour' === $name ? 'Цвет' : $label;
		};
		add_filter( 'woocommerce_attribute_label', $label, 10, 2 );
		$selected = wp_insert_term( 'Морская волна', 'pa_af12_colour', [ 'slug' => 'petrol' ] );
		$other    = wp_insert_term( 'Песочный', 'pa_af12_colour', [ 'slug' => 'sand' ] );
		$this->assertIsArray( $selected );
		$this->assertIsArray( $other );

		try {
			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( 1 );
			$attribute->set_name( 'pa_af12_colour' );
			$attribute->set_options( [ $selected['term_id'], $other['term_id'] ] );
			$attribute->set_variation( true );

			$parent = new \WC_Product_Variable();
			$parent->set_name( 'Рюкзак' );
			$parent->set_attributes( [ $attribute ] );
			$parent->set_description( '<p class="fixture">Описание</p><hide>таблица размеров</hide>' );

			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( 123 );
			$variation->set_attributes( [ 'pa_af12_colour' => 'petrol' ] );
			$variation->set_description( '<strong data-test="fixture">Модель</strong>' );

			$settings = new class() implements Listing_Text_Settings {
				public function listing_text_settings( Account $account ): array {
					return [
						'title_field' => 'Title',
						'description_field' => 'Description',
						'append_variation_values' => true,
						'blocks' => [ 'full', 'attributes' ],
						'allowed_html' => [ 'p' => [], 'br' => [], 'strong' => [] ],
					];
				}
			};

			list( $mapping, $report ) = Listing_Text::resolve( $settings, new Account( 1, 'af12_fixture', 'Fixture', true, [] ), new Mapping( 1, [ 'category_ref' => 'fixture' ], null ), $variation, $parent );
			$this->assertSame( 'Рюкзак Морская волна', $mapping->source_for( 'Title' )->value() );
			$this->assertSame( '<strong>Модель</strong><br><p>Описание</p><br>Цвет: Морская волна', $mapping->source_for( 'Description' )->value() );
			$this->assertSame( [], $report->issues() );
		} finally {
			remove_filter( 'woocommerce_attribute_label', $label, 10 );
			unregister_taxonomy( 'pa_af12_colour' );
		}
	}
}
