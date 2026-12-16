<?php
/**
 * Listing text on the normal export context and validation path.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Flows;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Conditional_Catalog_Schema;
use Woodev\Framework\Marketplace\Catalog\Export_Validator;
use Woodev\Framework\Marketplace\Catalog\Source;
use Woodev\Framework\Marketplace\Catalog\Source_Resolver;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Fields;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Settings;
use Woodev\Framework\Marketplace\Settings\Extension_Field;
use Woodev\Framework\Marketplace\Settings\Listing_Text_Settings;
use Woodev\Tests\Unit\Marketplace\Support\Export_Test_Case;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Export_Facts;

/**
 * Exercises the adapter contract with synthetic products and account settings.
 *
 * @covers \Woodev\Framework\Marketplace\Flows\Listing_Text
 */
final class ListingTextTest extends Export_Test_Case {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/Support/wc-product-attribute-stub.php';
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'esc_html' )->alias( 'htmlspecialchars' );
		Functions\when( 'wp_kses' )->alias(
			static function ( string $text, array $allowed ): string {
				return strip_tags( $text, '<' . implode( '><', array_keys( $allowed ) ) . '>' );
			}
		);
		Functions\when( 'wc_attribute_label' )->returnArg( 1 );
	}

	public function test_simple_product_uses_account_order_hidden_tags_and_both_filters(): void {
		$this->opt_in();
		$this->set_account( [ 'text_rules' => [
			'blocks' => [ 'free_text', 'short', 'full' ],
			'free_text' => '0',
			'separator' => '<p></p>',
			'hidden_tags' => [ 'hide', 'private-note' ],
		] ] );
		$account = $this->account_now();
		$product = $this->add_product();
		$product->shouldReceive( 'get_short_description' )->andReturn( '<PRIVATE-NOTE data-test=">">outer<hide>inner</hide>remainder</PRIVATE-NOTE><em>Short</em>' );
		$product->shouldReceive( 'get_description' )->andReturn( '<strong>Full</strong><hide>hidden</hide>' );
		$prefix = 'woodev_marketplace_' . $account->adapter_id() . '_listing_';
		Filters\expectApplied( $prefix . 'title' )->once()->with( 'Товар ' . $product->get_id(), $product, $account, null )->andReturn( 'Рюкзак' );
		Filters\expectApplied( $prefix . 'description' )->once()->with( '0<p></p><em>Short</em><p></p><strong>Full</strong>', $product, $account, null )
			->andReturn( '<u>Display</u><hide>secret from filter</hide><br><em>Short</em>' );

		$context = $this->contexts()->build( $account, $product, null );
		$this->assertSame( 'Рюкзак', $context->mapping()->source_for( 'Title' )->value() );
		$this->assertSame( 'Display<br><em>Short</em>', $context->mapping()->source_for( 'Description' )->value() );
	}

	public function test_variation_keeps_its_suffix_and_uses_only_its_own_attribute_values(): void {
		$this->opt_in();
		$this->set_account( [ 'text_rules' => [
			'blocks' => [ 'full', 'short', 'attributes' ],
			'append_variation_values' => true,
		] ] );
		$account = $this->account_now();
		$parent = $this->add_product( [ 'id' => 400, 'type' => 'variable', 'name' => 'Рюкзак походный водостойкий прочный вместительный экспедиционный' ] );
		$parent->shouldReceive( 'get_description' )->andReturn( '<p>Full</p>' );
		$parent->shouldReceive( 'get_short_description' )->andReturn( 'Short' );
		$parent->shouldReceive( 'get_attributes' )->andReturn( [
			'material' => $this->attribute( 'Material', [ 'Canvas' ] ),
			'pa_colour' => $this->attribute( 'pa_colour', [ 'Blue', 'Red' ], true ),
			'size' => $this->attribute( 'Size', [ 'S', 'L' ], true ),
		] );
		$variation = $this->add_product( [ 'parent_id' => 400, 'type' => 'variation' ] );
		$variation->shouldReceive( 'get_description' )->andReturn( 'Variation<hide>size chart</hide>' );
		$variation->shouldReceive( 'get_attributes' )->andReturn( [ 'pa_colour' => 'blue', 'size' => '' ] );
		$variation->shouldReceive( 'get_attribute' )->with( 'pa_colour' )->andReturn( 'Синий' );
		$variation->shouldReceive( 'get_attribute' )->with( 'size' )->andReturn( '' );

		$context = $this->contexts()->build( $account, $variation, null );
		$this->assertSame( 'Рюкзак походный водостойкий прочный Синий', $context->mapping()->source_for( 'Title' )->value() );
		$this->assertSame( 'Variation<br><p>Full</p><br>Short<br>pa_colour: Синий<br>Material: Canvas', $context->mapping()->source_for( 'Description' )->value() );
		$report = ( new Export_Validator( [] ) )->validate( $variation, $context->mapping(), $context->profile(), $context->raw_context() );
		$this->assertSame( [], $report->errors() );
		$this->assertSame( [ 'Название сокращено до 50 знаков' ], array_column( $report->warnings(), 'message' ) );
	}

	public function test_title_override_replaces_assembly_and_description_limit_uses_final_text(): void {
		$this->opt_in();
		$this->set_account( [ 'text_rules' => [
			'blocks' => [ 'free_text' ],
			'free_text' => str_repeat( 'ё', 7501 ),
		] ] );
		$account = $this->account_now();
		$product = $this->add_product();
		$row = $this->add_link( $product, Link_Record::STATE_UNLINKED, [
			'attribute_overrides' => [ 'Title' => Catalog_Value_Fields::entries( 'Своя цена 500 ₽' ) ],
		] );
		Filters\expectApplied( 'woodev_marketplace_' . $account->adapter_id() . '_listing_title' )->never();

		$context = $this->contexts()->build( $account, $product, $row );
		$this->assertSame( 'Своя цена 500 ₽', $context->mapping()->source_for( 'Title' )->value() );
		$this->assertSame( 7501, mb_strlen( $context->mapping()->source_for( 'Description' )->value() ) );
		$report = ( new Export_Validator( [] ) )->validate( $product, $context->mapping(), $context->profile(), $context->raw_context() );
		$this->assertSame( [ 'listing_title_content', 'listing_description_too_long' ], array_column( $report->errors(), 'code' ) );
		$this->assertSame( [], $report->warnings() );
	}

	public function test_mapped_sources_remain_available_and_assembly_requires_opt_in(): void {
		$this->mappings()->update( $this->mapping_id, 'Mapped', [ 'category_ref' => 'c-1' ], null, [
			'Title' => [ 'source' => Source::FIELD, 'wc_key' => 'name' ],
			'Other' => [ 'source' => Source::FIXED, 'value' => 'kept' ],
		] );
		$product = $this->add_product();
		$account = $this->account_now();
		$plain = $this->contexts()->build( $account, $product, null );
		$this->assertSame( Source::FIELD, $plain->mapping()->source_for( 'Title' )->kind() );
		$this->assertNull( $plain->mapping()->source_for( 'Description' ) );
		$this->assertArrayNotHasKey( 'listing_text_issues', $plain->raw_context() );

		$this->opt_in();
		$this->set_account( [ 'text_rules' => [ 'blocks' => [ 'free_text' ], 'free_text' => 'Account description' ] ] );
		$opted_in = $this->contexts()->build( $this->account_now(), $product, null );
		$this->assertSame( Source::FIELD, $opted_in->mapping()->source_for( 'Title' )->kind() );
		$this->assertSame( 'Account description', $opted_in->mapping()->source_for( 'Description' )->value() );
		$this->assertSame( 'kept', $opted_in->mapping()->source_for( 'Other' )->value() );
	}

	public function test_empty_af8_values_allow_listing_assembly_and_preserve_unrelated_empty_overrides(): void {
		$this->opt_in();
		$this->set_account( [
			Catalog_Value_Fields::ACCOUNT_KEY => [ 'title' => '', 'description' => '', 'other' => '' ],
			'text_rules' => [ 'blocks' => [ 'free_text' ], 'free_text' => 'Generated description' ],
		] );
		$account = $this->account_now();
		$builder = $this->contexts( null, $this->catalog_values() );
		$product = $this->add_product();
		$plain = $builder->build( $account, $product, null );
		$this->assertSame( 'Товар ' . $product->get_id(), $plain->mapping()->source_for( 'Title' )->value() );
		$this->assertSame( 'Generated description', $plain->mapping()->source_for( 'Description' )->value() );
		$this->assertSame( [ 'Other' => Catalog_Value_Fields::entries( '' ) ], $plain->overrides() );

		$parent = $this->add_product( [ 'id' => 400, 'type' => 'variable', 'name' => 'Parent product' ] );
		$this->links()->insert_if_absent( Link_Record::parent_row( $this->account_id, 400, [
			'attribute_overrides' => [ 'Title' => [], 'Description' => Catalog_Value_Fields::entries( 'Parent description' ) ],
		] ) );
		$variation = $this->add_product( [ 'parent_id' => $parent->get_id(), 'type' => 'variation' ] );
		$row = $this->add_link( $variation, Link_Record::STATE_UNLINKED, [
			'attribute_overrides' => [ 'Title' => Catalog_Value_Fields::entries( '' ), 'Description' => [] ],
		] );
		$context = $builder->build( $account, $variation, $row );
		$this->assertSame( 'Parent product', $context->mapping()->source_for( 'Title' )->value() );
		$this->assertArrayNotHasKey( 'Title', $context->overrides() );
		$this->assertSame( 'Parent description', $context->mapping()->source_for( 'Description' )->value() );
		$this->assertSame( Catalog_Value_Fields::entries( 'Parent description' ), $context->overrides()['Description'] );

		$this->mappings()->update( $this->mapping_id, 'Mapped', [ 'category_ref' => 'c-1' ], null, [
			'Title' => [ 'source' => Source::FIXED, 'value' => 'Mapped title' ],
		] );
		$mapped = $builder->build( $account, $variation, $row );
		$this->assertSame( 'Mapped title', $mapped->mapping()->source_for( 'Title' )->value() );
		$this->assertArrayNotHasKey( 'Title', $mapped->overrides() );

		$this->mappings()->update( $this->mapping_id, 'Mapped', [ 'category_ref' => 'c-1' ], null, [
			'Title' => [ 'source' => Source::FIXED, 'value' => '' ],
		] );
		$blank_mapping = $builder->build( $account, $variation, $row );
		$this->assertSame( '', $blank_mapping->mapping()->source_for( 'Title' )->value() );
		$this->assertArrayNotHasKey( 'Title', $blank_mapping->overrides() );

		$this->links()->update_attribute_overrides( $row->link_id(), [
			'Title' => Catalog_Value_Fields::entries( '0' ),
			'Description' => Catalog_Value_Fields::entries( 'Variation description' ),
		] );
		$own = $builder->build( $account, $variation, $row );
		$this->assertSame( '0', $own->mapping()->source_for( 'Title' )->value() );
		$this->assertSame( Catalog_Value_Fields::entries( '0' ), $own->overrides()['Title'] );
		$this->assertSame( 'Variation description', $own->mapping()->source_for( 'Description' )->value() );
	}

	/**
	 * @dataProvider description_boundaries
	 */
	public function test_description_limits_follow_each_resolved_source( string $origin, int $extra ): void {
		$this->opt_in();
		$text = '<p>' . str_repeat( 'ё', 7493 + $extra ) . '</p>';
		$this->set_account( [ 'text_rules' => [ 'blocks' => [ 'free_text' ], 'free_text' => $text ] ] );
		$product = $this->add_product();
		$row = null;
		if ( 'mapped' === $origin ) {
			$product->shouldReceive( 'get_description' )->andReturn( $text );
			$this->mappings()->update( $this->mapping_id, 'Mapped', [ 'category_ref' => 'c-1' ], null, [
				'Description' => [ 'source' => Source::FIELD, 'wc_key' => 'description' ],
			] );
		} elseif ( 'override' === $origin ) {
			$row = $this->add_link( $product, Link_Record::STATE_UNLINKED, [
				'attribute_overrides' => [ 'Description' => Catalog_Value_Fields::entries( $text ) ],
			] );
		}

		$context = $this->contexts()->build( $this->account_now(), $product, $row );
		$source = $context->mapping()->source_for( 'Description' );
		$this->assertSame( $text, Source_Resolver::values( $source, $product )[0] );
		$report = ( new Export_Validator( [] ) )->validate( $product, $context->mapping(), $context->profile(), $context->raw_context() );
		$this->assertSame( $extra ? [ 'listing_description_too_long' ] : [], array_column( $report->errors(), 'code' ) );
	}

	public static function description_boundaries(): array {
		return [
			'assembled fits' => [ 'assembled', 0 ],
			'assembled exceeds' => [ 'assembled', 1 ],
			'mapped fits' => [ 'mapped', 0 ],
			'mapped exceeds' => [ 'mapped', 1 ],
			'override fits' => [ 'override', 0 ],
			'override exceeds' => [ 'override', 1 ],
		];
	}

	public function test_af7_hides_an_invalid_listing_field_until_the_driver_is_filled(): void {
		$this->opt_in();
		$this->set_account( [ 'text_rules' => [ 'blocks' => [ 'free_text' ], 'free_text' => str_repeat( 'ё', 7501 ) ] ] );
		$schema = \Mockery::mock( Conditional_Catalog_Schema::class );
		$schema->shouldReceive( 'field_rules' )->twice()->with( [ 'category_ref' => 'c-1' ] )->andReturn( [
			'Description' => [ 'visible' => [ 'operator' => 'and', 'pairs' => [ [ 'field' => 'driver', 'operator' => 'filled' ] ] ] ],
		] );
		$product = $this->add_product();
		$account = $this->account_now();
		$builder = $this->contexts( $schema );
		$validator = new Export_Validator( [] );

		$hidden = $builder->build( $account, $product, null );
		$this->assertNull( $hidden->mapping()->source_for( 'Description' ) );
		$this->assertSame( [], $validator->validate( $product, $hidden->mapping(), $hidden->profile(), $hidden->raw_context() )->errors() );

		$this->mappings()->update( $this->mapping_id, 'Mapped', [ 'category_ref' => 'c-1' ], null, [
			'driver' => [ 'source' => Source::FIXED, 'value' => 'yes' ],
		] );
		$shown = $builder->build( $account, $product, null );
		$this->assertNotNull( $shown->mapping()->source_for( 'Description' ) );
		$full = $validator->validate( $product, $shown->mapping(), $shown->profile(), $shown->raw_context() );
		$this->assertSame( [ 'listing_description_too_long' ], array_column( $full->errors(), 'code' ) );

		$mapping_scope = [ 'scope' => Export_Validator::SCOPE_MAPPING ] + $shown->raw_context();
		$this->assertSame( [], $validator->validate( $product, $shown->mapping(), $shown->profile(), $mapping_scope )->errors() );
	}

	public function test_hidden_only_attributes_are_omitted_and_plain_text_blocks_keep_separation(): void {
		$this->opt_in();
		$this->set_account( [ 'text_rules' => [ 'blocks' => [ 'attributes', 'free_text' ], 'free_text' => 'Footer', 'allowed_html' => [] ] ] );
		$product = $this->add_product();
		$product->shouldReceive( 'get_attributes' )->andReturn( [
			'hidden' => $this->attribute( 'Hidden', [ '<hide>private</hide>' ] ),
			'size' => $this->attribute( 'Size', [ '0', '<hide>private</hide>', 'L' ] ),
		] );

		$context = $this->contexts()->build( $this->account_now(), $product, null );
		$this->assertSame( "Size: 0, L\nFooter", $context->mapping()->source_for( 'Description' )->value() );
	}

	public function test_title_limit_checks_the_filtered_value_and_preserves_a_single_long_word(): void {
		$this->opt_in();
		$account = $this->account_now();
		$long_word = str_repeat( 'Я', 51 );
		$product = $this->add_product( [ 'name' => $long_word ] );
		$validator = new Export_Validator( [] );
		$builder = $this->contexts();
		$hook = 'woodev_marketplace_' . $account->adapter_id() . '_listing_title';
		Filters\expectApplied( $hook )->once()->with( $long_word, $product, $account, null )->andReturn( $long_word );

		$context = $builder->build( $account, $product, null );
		$this->assertSame( $long_word, $context->mapping()->source_for( 'Title' )->value() );
		$report = $validator->validate( $product, $context->mapping(), $context->profile(), $context->raw_context() );
		$this->assertSame( [ 'listing_title_too_long' ], array_column( $report->errors(), 'code' ) );
		$this->assertSame( [], $report->warnings() );

		$short_product = $this->add_product( [ 'name' => 'Short' ] );
		Filters\expectApplied( $hook )->once()->with( 'Short', $short_product, $account, null )->andReturn( $long_word );
		$filtered = $builder->build( $account, $short_product, null );
		$this->assertSame( $long_word, $filtered->mapping()->source_for( 'Title' )->value() );
		$report = $validator->validate( $short_product, $filtered->mapping(), $filtered->profile(), $filtered->raw_context() );
		$this->assertSame( [ 'listing_title_too_long' ], array_column( $report->errors(), 'code' ) );
	}

	private function catalog_values(): Catalog_Value_Settings {
		return new class() implements Catalog_Value_Settings {
			public function catalog_value_fields(): array {
				return [
					'Title' => Extension_Field::text( 'title', 'Title' ),
					'Description' => Extension_Field::text( 'description', 'Description' ),
					'Other' => Extension_Field::text( 'other', 'Other' ),
				];
			}
		};
	}

	private function opt_in(): void {
		$this->facts = new class() extends Fake_Export_Facts implements Listing_Text_Settings {
			public function listing_text_settings( Account $account ): array {
				return (array) $account->setting( 'text_rules', [] ) + [
					'title_field' => 'Title',
					'description_field' => 'Description',
					'title_limit' => 50,
					'description_limit' => 7500,
					'allowed_html' => array_fill_keys( [ 'p', 'br', 'strong', 'em', 'ul', 'ol', 'li' ], [] ),
					'title_error' => static function ( string $title ): ?string {
						return false !== strpos( $title, '₽' ) ? 'Убери цену из названия' : null;
					},
				];
			}
		};
	}

	private function attribute( string $name, array $options, bool $variation = false ): \WC_Product_Attribute {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( $name );
		$attribute->set_options( $options );
		$attribute->set_variation( $variation );

		return $attribute;
	}
}
