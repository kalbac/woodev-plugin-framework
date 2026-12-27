<?php
/**
 * Harness of the «Товары сайта» provider tests: the export harness plus the WooCommerce tables and the wired services.
 *
 * @package Woodev\Tests\Unit\Marketplace\Admin\Products
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Products;

use Brain\Monkey\Functions;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Activity;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Provider;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Reader;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Selection;
use Woodev\Framework\Marketplace\Catalog\Validation_Report;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Wpdb_Catalog_Cache;
use Woodev\Framework\Marketplace\Flows\Card_Linker;
use Woodev\Framework\Marketplace\Flows\Link_Detacher;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Jobs\Link_Scheduler;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Settings;
use Woodev\Framework\Marketplace\Settings\Warehouse_Options;
use Woodev\Framework\Marketplace\Sync\Price_Intents;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Export_Test_Case;

/**
 * The export harness (one account, product doubles, real stores on SQLite, a fake Action Scheduler) with the catalogue of
 * {@see Products_Shop} on the same database, the bulk actions wired as the module wires them, and the provider over both.
 */
abstract class Products_Test_Case extends Export_Test_Case {
	/**
	 * @var Products_Shop
	 */
	protected $shop;

	/**
	 * Products the user may not edit (the product whose right decides).
	 *
	 * @var int[]
	 */
	protected $forbidden = [];

	/**
	 * Shop products the linking job would try to match.
	 *
	 * @var int
	 */
	protected $candidates = 7;

	/**
	 * Shop products the linking job would try to match inside one category.
	 *
	 * @var int
	 */
	protected $category_candidates = 3;

	/**
	 * The category of every count of candidates asked for (null: the whole shop).
	 *
	 * @var array<int,int|null>
	 */
	protected $candidates_asked = [];

	/**
	 * Action ids the provider's adapter cannot serve.
	 *
	 * @var string[]
	 */
	protected $withheld = [];

	/**
	 * What the provider's adapter says about links; null for an adapter that keeps no notes.
	 *
	 * @var \Woodev\Framework\Marketplace\Admin\Shared\Link_Notes|null
	 */
	protected $link_notes;

	/**
	 * The articles each queued price pull was asked for (#1797).
	 *
	 * @var array<int,string[]>
	 */
	protected $pulled = [];

	/**
	 * Whether queueing a price pull is refused, as Action Scheduler does when it cannot store the action.
	 *
	 * @var bool
	 */
	protected $pull_refused = false;

	protected function setUp(): void {
		parent::setUp();

		$this->forbidden  = [];
		$this->candidates       = 7;
		$this->candidates_asked = [];
		$this->withheld         = [];
		$this->link_notes       = null;
		$this->pulled           = [];
		$this->pull_refused     = false;
		$this->shop       = new Products_Shop( $this->db, $this->account_id );
		$this->hook_stock();

		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		// The shop's price format without decimals: «1 290 ₽» with no-break spaces, as `wc_price()` writes it for the rig's shop (#2274).
		Functions\when( 'wc_price' )->alias(
			static function ( $amount ): string {
				return '<span class="amount"><bdi>' . number_format( (float) $amount, 0, ',', "\u{a0}" ) . '&nbsp;<span>&#8381;</span></bdi></span>';
			}
		);
		Functions\when( 'wc_placeholder_img_src' )->justReturn( 'https://example.test/placeholder.png' );
	}

	/**
	 * The linker the actions write through; null builds the plain one (switches off).
	 *
	 * @var Card_Linker|null
	 */
	protected $linker;

	/**
	 * Product ids the linker recorded a first stock send for.
	 *
	 * @var int[]
	 */
	protected $first_stock_sends = [];

	/**
	 * Makes the actions link through a linker that follows a «sync on link» decision and records its first sends.
	 *
	 * @param bool $on         What the account's «sync on link» setting says.
	 * @param bool $with_price Whether the linker has a price recorder (a marketplace with a price pusher).
	 * @return void
	 */
	protected function sync_on_link( bool $on, bool $with_price = true ): void {
		$this->first_stock_sends = [];
		$this->linker            = new Card_Linker(
			$this->links(),
			static function () use ( $on ): bool {
				return $on;
			},
			function ( Link_Record $link ): void {
				$this->first_stock_sends[] = $link->wc_product_id();
			},
			$with_price ? static function (): void {} : null
		);
	}

	/**
	 * The bulk actions, over the harness' stores.
	 *
	 * @param Catalog_Value_Settings|null $values Adapter declaring catalog values.
	 * @return Site_Products_Bulk
	 */
	protected function bulk( ?Catalog_Value_Settings $values = null ): Site_Products_Bulk {
		return new Site_Products_Bulk(
			$this->service( $values ),
			$this->links(),
			$this->stock_hook,
			new Price_Intents( $this->accounts(), Sqlite_Tables::MARKETPLACE_ID, $this->links(), $this->contexts(), $this->intents(), [ $this, 'log_line' ] ),
			$this->contexts(),
			new Link_Detacher( $this->links(), $this->queue(), $this->ledger(), $this->accounts() ),
			new Link_Scheduler( $this->names() ),
			$this->ledger(),
			[
				'link_candidates' => function ( int $account_id, ?int $category = null ): int {
					$this->candidates_asked[] = $category;

					return null === $category ? $this->candidates : $this->category_candidates;
				},
				'pull_prices'     => function ( Account $account, array $offer_ids ): int {
					if ( $this->pull_refused ) {
						throw new \RuntimeException( 'Action Scheduler did not queue the price pull.' );
					}

					$this->pulled[] = $offer_ids;

					return 1;
				},
				'link_effect'     => function ( Account $account, string $unchanged ): string {
					return null === $this->linker ? $unchanged : $this->linker->remote_effect( $account, $unchanged );
				},
				'can_edit'        => function ( int $product_id ): bool {
					return ! in_array( $product_id, $this->forbidden, true );
				},
				'describe'        => static function ( int $product_id ): string {
					return 'Товар ' . $product_id;
				},
				'fix_urls'        => [ Validation_Report::FIX_MAPPING => 'https://example.test/mappings' ],
			]
		);
	}

	/**
	 * The reader over the harness' tables.
	 *
	 * @return Site_Products_Reader
	 */
	protected function reader(): Site_Products_Reader {
		return new Site_Products_Reader(
			$this->db,
			Sqlite_Tables::table( 'links' ),
			Sqlite_Tables::table( 'sync_state' ),
			static function ( int $term_id ): array {
				return [ $term_id ];
			}
		);
	}

	/**
	 * The activity reader over the harness' tables.
	 *
	 * @return Site_Products_Activity
	 */
	protected function activity(): Site_Products_Activity {
		return new Site_Products_Activity( $this->ledger(), $this->db, Sqlite_Tables::table( 'sync_state' ), Sqlite_Tables::table( 'accounts' ), $this->clock() );
	}

	/**
	 * The provider, wired like the module wires it.
	 *
	 * @return Site_Products_Provider
	 */
	protected function provider(): Site_Products_Provider {
		$reader = $this->reader();

		return new Site_Products_Provider(
			$this->accounts(),
			$reader,
			new Site_Products_Selection( $reader ),
			$this->activity(),
			$this->bulk(),
			new Warehouse_Options( new Wpdb_Catalog_Cache( $this->db, Sqlite_Tables::table( 'catalog_cache' ) ) ),
			new License_Gate(
				function (): bool {
					return $this->licensed;
				}
			),
			[
				'adapter_id'  => Sqlite_Tables::MARKETPLACE_ID,
				'marketplace' => 'Тестмаркет',
				'withheld'    => $this->withheld,
				'notes'       => $this->link_notes,
			]
		);
	}

	/**
	 * Row id of a product in the harness' account.
	 *
	 * @param int $product_id Product.
	 * @return string
	 */
	protected function row_id( int $product_id ): string {
		return $this->account_id . ':' . $product_id;
	}

	/**
	 * The context the engine resolves for the harness' account.
	 *
	 * @return array{account_id:string}
	 */
	protected function context(): array {
		return [ 'account_id' => (string) $this->account_id ];
	}
}
