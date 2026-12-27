<?php
/**
 * Unit tests for the buttons and the saves of the product tab: nonce, capability, account.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Product;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Health_Result;
use Woodev\Framework\Marketplace\Admin\Guard\Admin_Guard;
use Woodev\Framework\Marketplace\Admin\Product\Link_Form_Input;
use Woodev\Framework\Marketplace\Admin\Product\Link_Settings_Writer;
use Woodev\Framework\Marketplace\Admin\Product\Panel_Reader;
use Woodev\Framework\Marketplace\Admin\Product\Panel_View;
use Woodev\Framework\Marketplace\Admin\Product\Product_Extension;
use Woodev\Framework\Marketplace\Admin\Product\Product_Tab;
use Woodev\Framework\Marketplace\Admin\Product\Screen_Names;
use Woodev\Framework\Marketplace\Data\Pinned_Offer_Id;
use Woodev\Framework\Marketplace\Data\Wpdb_Mapping_Store;
use Woodev\Framework\Marketplace\Flows\Export_Service;
use Woodev\Framework\Marketplace\Flows\Link_Detacher;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Jobs\Link_Scheduler;
use Woodev\Framework\Marketplace\Settings\Warehouse_Options;
use Woodev\Framework\Marketplace\Sync\Price_Intents;
use Woodev\Tests\Unit\Marketplace\Admin\Support\Json_Answer;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Article_Policy;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Settings_Extension;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Catalog_Value_Adapter;
use Woodev\Tests\Unit\Marketplace\Support\Sync_Test_Case;

/**
 * The tab's mutations all go through the guard: a button needs the nonce of its operation and `edit_product` on the product, the
 * ones that write remotely `manage_woocommerce` as well; a save needs the tab's own nonce field. A refused request changes nothing.
 */
final class ProductTabAjaxTest extends Sync_Test_Case {
	/**
	 * Capabilities the user holds (the second argument of `current_user_can()` is ignored).
	 *
	 * @var string[]
	 */
	private $caps = [ 'edit_product', 'manage_woocommerce' ];

	/**
	 * Boots the request stubs: valid nonces are `ok:` + the action.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Json_Answer::install();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'map_deep' )->alias(
			static function ( $value ) {
				return $value;
			}
		);
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) {
				return 'ok:' . $action === $nonce ? 1 : false;
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function ( $cap ) {
				return in_array( $cap, $this->caps, true );
			}
		);

		$this->caps = [ 'edit_product', 'manage_woocommerce' ];
		$_POST      = [];
		$_REQUEST   = [];
	}

	/**
	 * Clears the request.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_POST    = [];
		$_REQUEST = [];
		parent::tearDown();
	}

	public function test_a_button_with_a_forged_nonce_is_refused_and_changes_nothing(): void {
		$id = $this->tab_product( 'ART-1', 5001 );
		$this->request_button( 'archive', $id, 'forged' );

		$answer = $this->press();

		$this->assertFalse( $answer->success );
		$this->assertSame( 403, $answer->status );
		$this->assertNull( $this->stock_row( $id ) );
	}

	public function test_the_nonce_of_another_operation_does_not_authorise_a_button(): void {
		$id = $this->tab_product( 'ART-2', 5002 );
		$this->request_button( 'archive', $id, 'ok:woodev_fake_product_save_detach' );

		$this->assertSame( 403, $this->press()->status );
		$this->assertNull( $this->stock_row( $id ) );
	}

	public function test_a_user_without_edit_product_is_refused(): void {
		$id         = $this->tab_product( 'ART-3', 5003 );
		$this->caps = [ 'manage_woocommerce' ];
		$this->request_button( 'archive', $id, 'ok:woodev_fake_product_save_archive' );

		$this->assertSame( 403, $this->press()->status );
		$this->assertNull( $this->stock_row( $id ) );
	}

	public function test_a_remote_write_needs_the_shop_capability_as_well(): void {
		$id         = $this->tab_product( 'ART-4', 5004 );
		$this->caps = [ 'edit_product' ];

		foreach ( [ 'archive', 'export', 'link' ] as $op ) {
			$this->request_button( $op, $id, 'ok:woodev_fake_product_save_' . $op );

			$this->assertSame( 403, $this->press()->status, $op );
		}

		$this->assertNull( $this->stock_row( $id ) );
	}

	public function test_detach_needs_only_edit_product(): void {
		$id         = $this->tab_product( 'ART-5', 5005, false );
		$this->caps = [ 'edit_product' ];
		$this->request_button( 'detach', $id, 'ok:woodev_fake_product_save_detach' );

		$answer = $this->press();

		$this->assertSame( 409, $answer->status ); // Past the guard: the product has no link to detach.
	}

	public function test_operations_the_marketplace_cannot_serve_get_no_button_and_no_answer(): void {
		$id = $this->tab_product( 'ART-12', 5012 );

		foreach ( [ 'export', 'link' ] as $op ) {
			$this->request_button( $op, $id, 'ok:woodev_fake_product_save_' . $op );

			$this->assertSame( 400, $this->press( [ 'export', 'link' ] )->status, $op );
		}

		$this->request_button( 'archive', $id, 'ok:woodev_fake_product_save_archive' );

		$this->assertTrue( $this->press( [ 'export', 'link' ] )->success ); // The others still work.
	}

	public function test_an_unknown_account_is_refused(): void {
		$id = $this->tab_product( 'ART-6', 5006 );
		$this->request_button( 'archive', $id, 'ok:woodev_fake_product_save_archive' );
		$_POST['account_id'] = '9999';

		$this->assertSame( 403, $this->press()->status );
	}

	public function test_a_disabled_account_is_refused(): void {
		$id      = $this->tab_product( 'ART-7', 5007 );
		$this->accounts()->set_enabled( $this->account_id, false );
		$this->request_button( 'archive', $id, 'ok:woodev_fake_product_save_archive' );

		$answer = $this->press();

		$this->assertSame( 400, $answer->status );
		$this->assertNull( $this->stock_row( $id ) );
	}

	public function test_a_malformed_request_is_a_400(): void {
		$_POST = [
			'op'         => 'archive',
			'product_id' => '12abc',
			'account_id' => (string) $this->account_id,
		];

		$this->assertSame( 400, $this->press()->status );
	}

	public function test_a_valid_archive_records_the_intent_and_answers_with_the_badge(): void {
		$id = $this->tab_product( 'ART-8', 5008 );
		$this->request_button( 'archive', $id, 'ok:woodev_fake_product_save_archive' );

		$answer = $this->press();

		$this->assertTrue( $answer->success );
		$this->assertSame( 'Создан', $answer->data['badge']['label'] );
		$this->assertNotNull( $this->stock_row( $id ) );
	}

	public function test_a_save_without_the_tab_nonce_writes_nothing(): void {
		$id                                           = $this->tab_product( 'ART-9', 5009, false );
		$_POST['woodev_fake']                         = [ (string) $this->account_id => [ 'sync_stock' => '0' ] ];
		$_REQUEST['woodev_fake_nonce']                = 'forged';

		$this->tab()->save_product( $id ); // The bare writer would fatal if the guard let the save through.

		$this->assertNull( $this->links()->find( $this->account_id, $id ) );
	}

	public function test_a_save_by_a_user_who_may_not_edit_the_product_writes_nothing(): void {
		$id                            = $this->tab_product( 'ART-10', 5010, false );
		$this->caps                    = [];
		$_POST['woodev_fake']          = [ (string) $this->account_id => [ 'sync_stock' => '0' ] ];
		$_REQUEST['woodev_fake_nonce'] = 'ok:woodev_fake_product_save';

		$this->tab()->save_product( $id );

		$this->assertNull( $this->links()->find( $this->account_id, $id ) );
	}

	public function test_normal_product_save_sets_and_clears_catalog_overrides_without_touching_other_values(): void {
		$id = $this->tab_product( 'AF8-1', 5030, false );
		$_REQUEST['woodev_fake_nonce'] = 'ok:woodev_fake_product_save';
		$_POST['woodev_fake'] = [
			$this->account_id => [
				'catalog_values' => [
					'address' => [ 'own' => '1', 'value' => '' ],
					'condition' => [ 'own' => '1', 'value' => '0' ],
					'delivery' => [ 'own' => '1', 'value' => [ 'pickup', 'courier' ] ],
				],
			],
		];
		$this->tab()->save_product( $id );
		$this->assertNull( $this->links()->find( $this->account_id, $id ) );

		$tab = $this->tab( [], false, null, new Fake_Catalog_Value_Adapter() );
		$tab->save_product( $id );
		$row = $this->links()->find( $this->account_id, $id );
		$this->assertSame( '', $row->attribute_overrides()['Address'][0]['value'] );
		$this->assertSame( '0', $row->attribute_overrides()['Condition'][0]['value'] );
		$this->assertSame( [ 'pickup', 'courier' ], array_column( $row->attribute_overrides()['Delivery'], 'value' ) );

		$legacy = [ [ 'dictionary_value_id' => 42, 'value' => 'retired' ] ];
		$this->links()->update_attribute_overrides( (int) $row->link_id(), [ 'Condition' => $legacy, 'Unlisted' => [] ] );
		$_POST['woodev_fake'][ $this->account_id ]['catalog_values'] = [
			'address' => [ 'own' => '0' ],
			'condition' => [ 'own' => '1', 'value' => 'retired' ],
			'delivery' => [ 'own' => '1' ],
		];
		$tab->save_product( $id );
		$tab->save_product( $id );

		$this->assertSame(
			[ 'Condition' => $legacy, 'Delivery' => [], 'Unlisted' => [] ],
			$this->links()->find( $this->account_id, $id )->attribute_overrides()
		);
	}

	public function test_the_fields_an_adapter_added_are_saved_with_the_tab_nonce_and_the_product_capability(): void {
		$id                            = $this->tab_product( 'ART-20', 5020, false );
		$_POST['woodev_fake_ext']      = [ 'buy_button' => 'always' ];
		$_REQUEST['woodev_fake_nonce'] = 'ok:woodev_fake_product_save';
		$this->products[ $id ]->shouldReceive( 'update_meta_data' )->once()->with( '_woodev_fake_ext_buy_button', 'always' );
		$this->products[ $id ]->shouldReceive( 'save_meta_data' )->once();

		$this->tab( [], true )->save_product( $id );

		$this->assertTrue( true ); // The `once()` expectations above are the assertions.
	}

	public function test_the_fields_an_adapter_added_are_not_saved_without_the_nonce_or_the_capability(): void {
		$id                       = $this->tab_product( 'ART-21', 5021, false );
		$_POST['woodev_fake_ext'] = [ 'buy_button' => 'always' ];
		$this->products[ $id ]->shouldReceive( 'update_meta_data' )->never();

		$_REQUEST['woodev_fake_nonce'] = 'forged';
		$this->tab( [], true )->save_product( $id );

		$this->caps                    = [];
		$_REQUEST['woodev_fake_nonce'] = 'ok:woodev_fake_product_save';
		$this->tab( [], true )->save_product( $id );

		$this->assertTrue( true ); // The `never()` expectations above are the assertions.
	}

	public function test_a_value_that_is_not_an_option_is_not_saved_and_a_tab_without_the_extension_ignores_the_post(): void {
		$id                            = $this->tab_product( 'ART-22', 5022, false );
		$_REQUEST['woodev_fake_nonce'] = 'ok:woodev_fake_product_save';
		$this->products[ $id ]->shouldReceive( 'update_meta_data' )->never();

		$_POST['woodev_fake_ext'] = [ 'buy_button' => 'sometimes' ];
		$this->tab( [], true )->save_product( $id );

		$_POST['woodev_fake_ext'] = [ 'buy_button' => 'always' ];
		$this->tab()->save_product( $id );

		$this->assertTrue( true ); // The `never()` expectation above is the assertion.
	}

	public function test_a_variations_own_choice_is_saved_by_its_loop_and_refused_without_the_nonce(): void {
		$id                                 = $this->tab_product( 'ART-23', 5023, false, 7000 );
		$_POST['woodev_fake_ext_variation'] = [ 3 => [ 'buy_button' => 'none' ] ];
		$this->products[ $id ]->shouldReceive( 'update_meta_data' )->once()->with( '_woodev_fake_ext_buy_button', 'none' );
		$this->products[ $id ]->shouldReceive( 'save_meta_data' )->once();

		$_REQUEST['woodev_fake_nonce'] = 'forged';
		$this->tab( [], true )->save_variation( $id, 3 );

		$_REQUEST['woodev_fake_nonce'] = 'ok:woodev_fake_product_save';
		$this->tab( [], true )->save_variation( $id, 4 ); // Another loop: nothing posted for it.
		$this->tab( [], true )->save_variation( $id, 3 );

		$this->assertTrue( true ); // The `once()` expectations above are the assertions.
	}

	public function test_a_variation_save_is_checked_against_its_parent_and_nonce(): void {
		$id                                   = $this->tab_product( 'ART-11', 5011, false, 7000 );
		$_POST['woodev_fake_variation']       = [ 3 => [ (string) $this->account_id => [ 'sync_stock' => '0' ] ] ];
		$_REQUEST['woodev_fake_nonce']        = 'forged';

		$this->tab()->save_variation( $id, 3 );

		$this->assertNull( $this->links()->find( $this->account_id, $id ) );
	}

	public function test_variation_catalog_override_saves_to_its_own_link(): void {
		$id = $this->tab_product( 'AF8-2', 5031, false, 7000 );
		$_POST['woodev_fake_variation'] = [
			3 => [
				$this->account_id => [
					'catalog_values' => [ 'delivery' => [ 'own' => '1', 'value' => [ 'courier' ] ] ],
				],
			],
		];
		$_REQUEST['woodev_fake_nonce'] = 'ok:woodev_fake_product_save';
		$tab = $this->tab( [], false, null, new Fake_Catalog_Value_Adapter() );

		$tab->save_variation( $id, 4 );
		$this->assertNull( $this->links()->find( $this->account_id, $id ) );
		$tab->save_variation( $id, 3 );

		$row = $this->links()->find( $this->account_id, $id );
		$this->assertSame( 7000, $row->wc_parent_id() );
		$this->assertSame( 'courier', $row->attribute_overrides()['Delivery'][0]['value'] );
		$this->assertNull( $this->links()->find( $this->account_id, 7000 ) );
	}

	/**
	 * @dataProvider catalog_save_targets
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_catalog_save_keeps_the_previous_value_on_collection_error( bool $variation ): void {
		$id  = $this->tab_product( 'COLLECTION', 5033, false, $variation ? 7000 : null );
		$tab = $this->tab( [], false, null, new Fake_Catalog_Value_Adapter() );
		$_REQUEST['woodev_fake_nonce'] = 'ok:woodev_fake_product_save';
		\Mockery::mock( 'alias:WC_Admin_Meta_Boxes' )->shouldReceive( 'add_error' )->twice()->with(
			sprintf( 'Fake, аккаунт «%s»: %s', $this->account_now()->name(), Fake_Catalog_Value_Adapter::CHANNELS_ERROR )
		);

		$save = function ( array $channels ) use ( $id, $tab, $variation ): void {
			$account_block = [
				$this->account_id => [
					'catalog_values' => [
						'channels' => [ 'own' => '1', 'value' => $channels ],
						'delivery' => [ 'own' => '1', 'value' => [ 'courier', 'pickup' ] ],
					],
				],
			];
			if ( $variation ) {
				$_POST['woodev_fake_variation'][3] = $account_block;
				$tab->save_variation( $id, 3 );
			} else {
				$_POST['woodev_fake'] = $account_block;
				$tab->save_product( $id );
			}
		};

		$save( [ '3', '2' ] );
		$this->assertNull( $this->links()->find( $this->account_id, $id ) );

		$save( [ '3', '3', '1' ] );
		$before = $this->links()->find( $this->account_id, $id )->attribute_overrides();
		$this->assertSame( [ '3', '1' ], array_column( $before['Channels'], 'value' ) );
		$this->assertSame( [ 'courier', 'pickup' ], array_column( $before['Delivery'], 'value' ) );

		$save( [ '3', '2' ] );
		$this->assertSame( $before, $this->links()->find( $this->account_id, $id )->attribute_overrides() );
	}

	public static function catalog_save_targets(): array {
		return [
			'product'   => [ false ],
			'variation' => [ true ],
		];
	}

	public function test_the_tab_and_the_hooks_are_named_after_the_marketplace(): void {
		$tabs = $this->tab()->add_tab( [ 'general' => [] ] );

		$this->assertArrayHasKey( 'woodev_fake', $tabs );
		$this->assertSame( 'Fake', $tabs['woodev_fake']['label'] );
		$this->assertSame( 'woodev_fake_product_data', $tabs['woodev_fake']['target'] );
		$this->assertContains( 'show_if_variable', $tabs['woodev_fake']['class'] );
	}

	public function test_a_variations_collapsed_header_is_hooked(): void {
		Actions\expectAdded( 'woocommerce_variation_header' )->once();

		$this->tab()->register();

		$this->addToAssertionCount( 1 ); // expectAdded() is verified when the test ends.
	}

	public function test_the_tab_opens_on_the_first_enabled_account_that_is_connected(): void {
		$second = $this->accounts()->save(
			new Account(
				0,
				'fake',
				'Второй',
				true,
				[
					'cabinet_ref' => 'cabinet-5528',
					'api_token'   => 'tok-2222-3333',
				],
				null,
				[ 'currency' => 'RUB' ]
			)
		);

		$tab     = $this->tab();
		$pick    = new \ReflectionMethod( Product_Tab::class, 'default_account_id' );
		$enabled = $this->accounts()->all( 'fake', true );

		if ( PHP_VERSION_ID < 80100 ) {
			$pick->setAccessible( true ); // Needed before PHP 8.1, deprecated after it.
		}

		$this->assertSame( $this->account_id, $pick->invoke( $tab, $enabled ), 'no check has run yet: the first one' );

		$this->accounts()->set_health( $this->account_id, new Health_Result( Health_Result::AUTH_FAILED, 'Ключ отклонён' ) );

		$this->assertSame( $second, $pick->invoke( $tab, $enabled ), 'the first one is refused by the marketplace: the first connected one' );

		$this->accounts()->set_health( $second, new Health_Result( Health_Result::UNREACHABLE ) );

		$this->assertSame( $this->account_id, $pick->invoke( $tab, $enabled ), 'none is connected: the first enabled one' );
		$this->assertSame( 0, $pick->invoke( $tab, [] ) );
	}

	public function test_a_detach_whose_links_cannot_be_read_does_not_say_there_is_no_link(): void {
		$id = $this->tab_product( 'ART-30', 5030 );
		$this->request_button( 'detach', $id, 'ok:woodev_fake_product_save_detach' );
		$this->refuse_link_reads();

		$answer = $this->press();

		$this->assertSame( 500, $answer->status );
		$this->assertSame( 'Не удалось снять связь. Повторите чуть позже.', $answer->data['message'] );
	}

	public function test_an_action_that_is_done_answers_without_a_badge_when_the_row_cannot_be_read(): void {
		$id = $this->tab_product( 'ART-31', 5031 );
		$this->request_button( 'link', $id, 'ok:woodev_fake_product_save_link' );
		Functions\when( 'wc_get_product_term_ids' )->justReturn( [] ); // The product has no category.
		$this->refuse_link_reads();

		$answer = $this->press();

		$this->assertTrue( $answer->success );
		$this->assertNull( $answer->data['badge'] );
	}

	public function test_a_tab_whose_links_cannot_be_read_says_so_and_prints_no_fields(): void {
		$id = $this->tab_product( 'ART-32', 5032 );

		$GLOBALS['product_object'] = $this->products[ $id ];
		Functions\stubEscapeFunctions();
		$this->refuse_link_reads();

		ob_start();

		try {
			$this->tab_reading_links()->render_panel();
		} finally {
			$html = (string) ob_get_clean();
			unset( $GLOBALS['product_object'] );
		}

		$this->assertStringContainsString( 'id="woodev_fake_product_data"', $html );
		$this->assertStringContainsString( 'Не удалось прочитать связь товара с «Fake»', $html );
		$this->assertStringNotContainsString( '<input', $html );
		$this->assertStringNotContainsString( '<select', $html );
	}

	public function test_a_variation_whose_link_cannot_be_read_says_so_and_prints_no_fields_or_header(): void {
		$id            = $this->tab_product( 'ART-33', 5033, true, 7000 );
		$variation     = \Mockery::mock( 'WP_Post' );
		$variation->ID = $id;
		$tab           = $this->tab_reading_links();
		Functions\stubEscapeFunctions();
		$this->refuse_link_reads();

		ob_start();

		try {
			$tab->render_variation_header( $variation );
			$header = (string) ob_get_contents();
			$tab->render_variation( 0, [], $variation );
		} finally {
			$html = (string) ob_get_clean();
		}

		$this->assertSame( '', $header );
		$this->assertStringContainsString( 'Не удалось прочитать связь товара с «Fake»', $html );
		$this->assertStringNotContainsString( '<input', $html );
		$this->assertStringNotContainsString( '<select', $html );
	}

	/**
	 * Runs the AJAX handler and returns the answer.
	 *
	 * @param string[] $withheld Operations the marketplace cannot serve.
	 * @return Json_Answer
	 */
	private function press( array $withheld = [] ): Json_Answer {
		try {
			$this->tab( $withheld )->handle_ajax();
		} catch ( Json_Answer $answer ) {
			return $answer;
		}

		$this->fail( 'The handler sent no answer.' );
	}

	/**
	 * Prepares the request of a button.
	 *
	 * @param string $op         Operation.
	 * @param int    $product_id Product.
	 * @param string $nonce      Nonce sent.
	 * @return void
	 */
	private function request_button( string $op, int $product_id, string $nonce ): void {
		$_POST = [
			'op'         => $op,
			'product_id' => (string) $product_id,
			'account_id' => (string) $this->account_id,
		];

		$_REQUEST['_wpnonce'] = $nonce;
	}

	/**
	 * Creates a product the tab can act on.
	 *
	 * @param string   $offer     Article.
	 * @param int      $remote_id The marketplace's item id.
	 * @param bool     $linked    Whether it has a created link.
	 * @param int|null $parent_id Parent product, for a variation.
	 * @return int Product id.
	 */
	private function tab_product( string $offer, int $remote_id, bool $linked = true, ?int $parent_id = null ): int {
		$id = $linked ? $this->stock_product( $offer, $remote_id ) : $this->product( 10 );

		$this->products[ $id ]->shouldReceive( 'get_type' )->andReturn( 'simple' );
		$this->products[ $id ]->shouldReceive( 'is_type' )->andReturn( false );
		$this->products[ $id ]->shouldReceive( 'get_children' )->andReturn( [] );
		$this->products[ $id ]->shouldReceive( 'get_parent_id' )->andReturn( (int) $parent_id );

		return $id;
	}

	/**
	 * Builds the tab over the real stores, with the collaborators the refused requests never reach left bare.
	 *
	 * @param string[]          $withheld Operations the marketplace cannot serve.
	 * @param bool              $extended Whether the adapter added fields to the tab.
	 * @param Panel_Reader|null $reader   Read side; a bare one when null.
	 * @return Product_Tab
	 */
	private function tab( array $withheld = [], bool $extended = false, ?Panel_Reader $reader = null, ?Fake_Catalog_Value_Adapter $catalog = null ): Product_Tab {
		$names  = new Screen_Names( 'fake', 'Fake' );
		$pinned = new Pinned_Offer_Id( 'fake', new Fake_Article_Policy() );
		$gate   = new License_Gate(
			function (): bool {
				return $this->licensed;
			}
		);

		return new Product_Tab(
			Admin_Guard::for_store( $this->accounts(), 'fake' ),
			$this->accounts(),
			$this->links(),
			$reader ?? $this->bare( Panel_Reader::class ),
			new Panel_View( $names ),
			null === $catalog ? $this->bare( Link_Settings_Writer::class ) : new Link_Settings_Writer(
				$this->links(),
				$this->bare( Price_Intents::class ),
				$this->bare( Wpdb_Mapping_Store::class ),
				$this->bare( Warehouse_Options::class ),
				$this->hook_stock(),
				$pinned,
				null,
				false,
				$catalog
			),
			new Link_Form_Input( $pinned, true, $catalog ),
			$this->bare( Export_Service::class ),
			new Link_Scheduler( $this->names() ),
			$gate,
			$this->bare( Link_Detacher::class ),
			$this->hook_stock(),
			$names,
			[
				'settings' => 'https://example.test/settings',
				'mappings' => 'https://example.test/mappings',
				'assets'   => 'https://example.test/assets/',
			],
			'1.0',
			$withheld,
			$extended ? new Product_Extension( new Fake_Settings_Extension(), $names ) : null
		);
	}

	/**
	 * Makes the database refuse every read of the links table from now on.
	 *
	 * @return void
	 */
	private function refuse_link_reads(): void {
		$this->db->fail_read = static function ( string $query ): bool {
			return 0 === strpos( $query, 'SELECT * FROM "' . Sqlite_Tables::table( 'links' ) . '"' );
		};
	}

	/**
	 * Builds a tab whose reader holds the links, which is as far as a refused read lets it get.
	 *
	 * @return Product_Tab
	 */
	private function tab_reading_links(): Product_Tab {
		$reader = $this->bare( Panel_Reader::class );
		$links  = new \ReflectionProperty( Panel_Reader::class, 'links' );

		if ( PHP_VERSION_ID < 80100 ) {
			$links->setAccessible( true ); // Needed before PHP 8.1, deprecated after it.
		}

		$links->setValue( $reader, $this->links() );

		return $this->tab( [], false, $reader );
	}

	/**
	 * Creates a final collaborator without running its constructor.
	 *
	 * @param string $class Class name.
	 * @return object
	 */
	private function bare( string $class ) {
		return ( new \ReflectionClass( $class ) )->newInstanceWithoutConstructor();
	}
}
