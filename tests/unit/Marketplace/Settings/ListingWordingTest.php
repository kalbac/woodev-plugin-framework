<?php
/**
 * Proof of the default and custom listing copy on shared merchant surfaces.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Settings;

use Brain\Monkey\Functions;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Credential_Fields;
use Woodev\Framework\Marketplace\Admin\Pages\Mappings\View_Config;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Remote_Cards_Definition;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Definition;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Module;
use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Deletion\Account_Deletion_Preview;
use Woodev\Framework\Marketplace\Settings\Listing_Noun;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Listing_Descriptor;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Settings_Descriptor;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace_Adapter;
use Woodev\Tests\Unit\TestCase;

final class ListingWordingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->alias(
			static function ( string $name, $default = false ) {
				return $default;
			}
		);
	}

	public function test_the_warehouse_free_marketplace_names_its_own_listings_on_shared_surfaces(): void {
		$fields     = new Credential_Fields( 'merchant_uid', [ 'access_token' ] );
		$descriptor = new Fake_Listing_Descriptor( $fields, 'Fake Market' );
		$adapter    = new Fake_Marketplace_Adapter(
			null,
			[
				'capabilities'        => [ Capability::CATALOG, Capability::NO_WAREHOUSES ],
				'settings_descriptor' => $descriptor,
			]
		);
		$listing    = Listing_Noun::for_descriptor( $adapter->settings_descriptor() );
		$market     = $descriptor->marketplace_name();
		$products   = Site_Products_Definition::build( [], $market, [], Site_Products_Module::withheld_actions( $adapter ), '', false, false, $listing );
		$catalogue  = Remote_Cards_Definition::build( [], $market, true, true, '', false, $listing );
		$mappings   = View_Config::messages( $listing );
		$deleted    = $this->deletion( $listing, ! $adapter->supports( Capability::NO_WAREHOUSES ) );

		$this->assertStringContainsString( 'Обновить объявление', (string) json_encode( $products, JSON_UNESCAPED_UNICODE ) );
		$this->assertSame( 'Все объявления', $catalogue['messages']['filter_any'] );
		$this->assertSame( 'Артикулы новых объявлений', $mappings['articlesHeading'] );
		$this->assertStringContainsString( 'Связи товаров и объявлений', $deleted['enabled_note'] );

		$copy = (string) json_encode( [ $products, $catalogue, $mappings, $deleted ], JSON_UNESCAPED_UNICODE );
		$this->assertStringNotContainsStringIgnoringCase( 'карточ', $copy );
		$this->assertStringNotContainsStringIgnoringCase( 'склад', $copy );
	}

	public function test_descriptors_without_custom_wording_keep_the_default_copy(): void {
		$descriptor = new Fake_Settings_Descriptor( new Credential_Fields( 'merchant_uid', [ 'access_token' ] ) );
		$this->assertNull( Listing_Noun::for_descriptor( $descriptor ) );
		$this->assertSame( 'Все карточки', Remote_Cards_Definition::build( [], 'Fake Market' )['messages']['filter_any'] );
		$this->assertSame( 'Артикулы новых карточек', View_Config::messages()['articlesHeading'] );
		$this->assertStringContainsString( 'Связи товаров с карточками', $this->deletion( null, true )['enabled_note'] );
		$this->assertStringContainsString( 'склад', (string) json_encode( $this->deletion( null, true ), JSON_UNESCAPED_UNICODE ) );
	}

	private function deletion( ?Listing_Noun $listing, bool $has_warehouses ): array {
		$count   = static function (): int {
			return 2;
		};
		$preview = new Account_Deletion_Preview( [ 'links' => $count, 'stock_postings' => $count ], false, null, false, $has_warehouses, false, $listing );

		return $preview->describe( new Account( 1, 'fake', 'Основной', true, [], null, [] ) );
	}
}
