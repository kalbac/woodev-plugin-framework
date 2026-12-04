<?php
/**
 * WooCommerce stock changes → `sync_state` intents.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Sync;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Stock\Stock_Policy;
use Woodev\Framework\Marketplace\Stock\Sync_State_Queue;
use Woodev\Framework\Marketplace\Stock\Sync_State_Store;

defined( 'ABSPATH' ) || exit;

/**
 * The request-time half of `site` stock mode and of the archive flow. **Nothing here calls the marketplace**: a change only
 * becomes the pending payload of its pair, and the account's flusher sends it.
 *
 * - **A stock change** (`woocommerce_product_set_stock` / `woocommerce_variation_set_stock`, fired by every WooCommerce stock
 *   write: the product form, an order's reduce or restore, our own writes) records `{stock}` for each offer link of the product
 *   in an account in `site` mode with `sync_stock` on and a chosen warehouse ({@see Stock_Warehouse}). The quantity follows
 *   {@see Stock_Policy}. A variable product that manages its variations' stock records for every variation it manages.
 * - **A changed warehouse**: recording a link's stock also wants zero on every other warehouse that may still hold its units
 *   ({@see Sync_State_Store::record_vacate()}), so one product feeds one warehouse. Not while the stock is not
 *   managed: then the left ones keep what they hold.
 * - **A switched-off warehouse** keeps its intents like any other; the sender holds them until the marketplace lists it again.
 * - **A product trashed or deleted** with a `created` link records `{stock: 0, archive: true}`; the flusher archives the card
 *   once the marketplace has accepted the zero. A pair without a warehouse is archived without the zero. Taking the product out
 *   of the trash records its stock again, which cancels an archive not yet done. Where the marketplace has no archive
 *   ({@see Archiveless_Stock_Rules}) the zero is all that happens and the link keeps its state. A product in the trash records
 *   no stock number.
 *
 * Accounts in `marketplace` mode get nothing: the marketplace's stock is the truth there, and the plugin's own mirror write
 * must not echo back.
 *
 * @since 2.1.0
 */
final class Stock_Intents {
	public const ARCHIVE_FLAG = 'archive';

	/**
	 * Returns an account: `function ( int $account_id ): ?Account`.
	 *
	 * @var callable
	 */
	private $accounts;

	/**
	 * Links.
	 *
	 * @var Wpdb_Link_Store
	 */
	private $links;

	/**
	 * Pending side of `sync_state`.
	 *
	 * @var Sync_State_Store
	 */
	private $intents;

	/**
	 * Readback side of `sync_state` (for the reservation of the `wc_plus_reserved` formula).
	 *
	 * @var Sync_State_Queue
	 */
	private $queue;

	/**
	 * Formula.
	 *
	 * @var Stock_Policy
	 */
	private $policy;

	/**
	 * Takes a hook the database refused: `function ( int $product_id, bool $removal, \Throwable $failure ): void`.
	 *
	 * @var callable|null
	 */
	private $retry_unread;

	/**
	 * How the marketplace holds stock.
	 *
	 * @var Stock_Model
	 */
	private $model;

	/**
	 * Creates the recorder.
	 *
	 * @since 2.1.0
	 *
	 * @param callable         $accounts `function ( int $account_id ): ?Account`.
	 * @param Wpdb_Link_Store  $links    Links.
	 * @param Sync_State_Store $intents  Pending side of `sync_state`.
	 * @param Sync_State_Queue $queue    Readback side of `sync_state`.
	 * @param Stock_Policy     $policy   The formula in force (the adapter's `stock_policy()`).
	 * @param Stock_Model|null $model    How the marketplace holds stock ({@see Stock_Model::of()}); warehouses when null. Added in 2.1.36.
	 */
	public function __construct( callable $accounts, Wpdb_Link_Store $links, Sync_State_Store $intents, Sync_State_Queue $queue, Stock_Policy $policy, ?Stock_Model $model = null ) {
		$this->accounts = $accounts;
		$this->links    = $links;
		$this->intents  = $intents;
		$this->queue    = $queue;
		$this->policy   = $policy;
		$this->model    = $model ?? new Stock_Model();
	}

	/**
	 * Hooks the recorder.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_product_set_stock', [ $this, 'on_stock_change' ] );
		add_action( 'woocommerce_variation_set_stock', [ $this, 'on_stock_change' ] );
		add_action( 'wp_trash_post', [ $this, 'on_removed' ] );
		add_action( 'before_delete_post', [ $this, 'on_removed' ] );
		add_action( 'untrashed_post', [ $this, 'on_restored' ] );

		// A product without stock management changes no quantity, only its status.
		if ( $this->model->sends_unmanaged() ) {
			add_action( 'woocommerce_product_set_stock_status', [ $this, 'on_stock_status_change' ], 10, 3 );
			add_action( 'woocommerce_variation_set_stock_status', [ $this, 'on_stock_status_change' ], 10, 3 );
		}
	}

	/**
	 * Names who tries a hook again when the database refuses to read the product's links, or (since 2.1.32) to store what the
	 * hook records. A hook never throws that refusal outside a stock transaction: it runs inside a checkout or a product save.
	 * Without a taker the hook records nothing.
	 *
	 * @since 2.1.31
	 *
	 * @param callable $retry `function ( int $product_id, bool $removal, \Throwable $failure ): void`; must not throw.
	 * @return void
	 */
	public function retry_unread_with( callable $retry ): void {
		$this->retry_unread = $retry;
	}

	/**
	 * Records the new stock of a product for every pair it feeds.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $product The product whose stock changed.
	 * @return void
	 * @throws Persistence_Exception Inside a stock transaction, when the database refuses a write.
	 */
	public function on_stock_change( $product ): void {
		if ( ! $product instanceof \WC_Product || 'trash' === get_post_status( $product->get_id() ) ) {
			return;
		}

		$this->record_or_retry(
			$this->offers_or_retry( $product->get_id(), false ),
			function ( Link_Record $link ) use ( $product ): void {
				if ( $this->fed_by( $link, $product ) ) {
					$this->record_stock( $link );
				}
			},
			$product->get_id(),
			false
		);
	}

	/**
	 * Records the new stock of a product whose stock status changed: all there is to hear of a product without stock management.
	 *
	 * @since 2.1.36
	 *
	 * @param mixed $product_id Product or variation id.
	 * @param mixed $status     New stock status.
	 * @param mixed $product    The product.
	 * @return void
	 * @throws Persistence_Exception Inside a stock transaction, when the database refuses a write.
	 */
	public function on_stock_status_change( $product_id, $status = '', $product = null ): void {
		$this->on_stock_change( $product );
	}

	/**
	 * Records the archive intent of a trashed or deleted product's created cards.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $post_id Post id.
	 * @return void
	 * @throws Persistence_Exception Inside a stock transaction, when the database refuses a write.
	 */
	public function on_removed( $post_id ): void {
		if ( ! self::is_product( (int) $post_id ) ) {
			return;
		}

		$this->record_or_retry( $this->offers_or_retry( (int) $post_id, true ), [ $this, 'record_archive' ], (int) $post_id, true );
	}

	/**
	 * Records the archive intent of one link: stock zero, then the card goes to the marketplace's archive. Only a `created`
	 * card is archived. The product screen's archive action calls this, and so does the trash hook.
	 *
	 * @since 2.1.0
	 *
	 * @param Link_Record $link Link.
	 * @return bool True when the intent was recorded.
	 */
	public function record_archive( Link_Record $link ): bool {
		$account = $this->account( $link->account_id() );

		if ( null === $account || Link_Record::STATE_CREATED !== $link->card_state() || null === $link->link_id() ) {
			return false;
		}

		return $this->intents->record(
			$account->id(),
			(int) $link->link_id(),
			(int) $this->model->warehouse_for_link( $account, $link ),
			Sync_State_Store::KIND_STOCK,
			[
				'stock'            => 0,
				self::ARCHIVE_FLAG => true,
			]
		);
	}

	/**
	 * Records the stock of a product taken out of the trash again.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $post_id Post id.
	 * @return void
	 * @throws Persistence_Exception Inside a stock transaction, when the database refuses a write.
	 */
	public function on_restored( $post_id ): void {
		$product = self::is_product( (int) $post_id ) ? wc_get_product( (int) $post_id ) : null;

		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$this->record_or_retry( $this->offers_or_retry( $product->get_id(), false ), [ $this, 'record_stock' ], $product->get_id(), false );
	}

	/**
	 * Records what the links of a product should say now: the later try of a hook whose links could not be read. A product that
	 * is in the trash or deleted gets the archive intent, and only when the hook that failed was its removal: a stock change
	 * never archives. A product that is there gets its current stock, also after a removal that was taken back.
	 *
	 * @since 2.1.31
	 *
	 * @param int  $product_id Product or variation id.
	 * @param bool $removal    Whether the hook that failed was the product's removal.
	 * @return void
	 * @throws \RuntimeException When the database refuses the read of the links or a write.
	 */
	public function record_again( int $product_id, bool $removal ): void {
		// The links first: a database that still refuses reads fails the try here, before a refused product read looks like «gone».
		$links = $this->links->offers_of_product_or_fail( $product_id );
		$gone  = in_array( get_post_status( $product_id ), [ false, 'trash' ], true );

		if ( $gone && ! $removal ) {
			return; // The removal has its own hook.
		}

		foreach ( $links as $link ) {
			if ( $gone ) {
				$this->record_archive( $link );
			} else {
				$this->record_stock( $link );
			}
		}
	}

	/**
	 * Records the current stock of one link when its account pushes stock, and zero for every warehouse the link has left — only
	 * when the stock is recorded for the chosen warehouse, or no warehouse is chosen.
	 *
	 * @since 2.1.0
	 *
	 * @since 2.1.25 Zeroes the left warehouses.
	 * @since 2.1.26 Records for a switched-off warehouse too; the sender holds the intent until it is listed again.
	 *
	 * @param Link_Record $link Link.
	 * @return bool True when the current stock was recorded and can be sent now; false for a switched-off warehouse as well.
	 */
	public function record_stock( Link_Record $link ): bool {
		$account = $this->account( $link->account_id() );

		if ( null === $account || null === $link->link_id() || ! $link->sync_stock() || ! Stock_Mode::is_site( $account ) ) {
			return false;
		}

		// A product in the trash sells nowhere: a number recorded now (a cancelled unit) would replace its removal.
		if ( 'trash' === get_post_status( $link->wc_product_id() ) ) {
			return false;
		}

		// The chosen warehouse even while the marketplace has switched it off: what changes in the meantime has to go out once it
		// is listed again, and nothing else remembers it.
		$warehouse = $this->model->chosen_warehouse( $account, $link );
		$quantity  = $this->shop_quantity( $account, $link );

		// A chosen warehouse that gets nothing (no managed stock) must not cost the left one its stock: the product would stop
		// selling altogether. With no warehouse chosen, selling nowhere is what the merchant asked for.
		if ( null === $warehouse || null !== $quantity ) {
			$this->vacate_left_warehouses( $account, $link );
		}

		if ( null === $warehouse || null === $quantity ) {
			return false; // «Не выбран склад» or nothing to count: the diagnostics tell the merchant; no stock is sent.
		}

		$key      = Sync_State_Queue::key( $account->id(), (int) $link->link_id(), $warehouse, Sync_State_Store::KIND_STOCK );
		$reserved = Stock_Policy::FORMULA_PLUS_RESERVED === $this->policy->formula() ? $this->queue->remote_reserved( $key ) : null;
		$recorded = $this->intents->record( $account->id(), (int) $link->link_id(), $warehouse, Sync_State_Store::KIND_STOCK, [ 'stock' => $this->policy->pushed_quantity( $quantity, $reserved ) ] );

		return $recorded && Stock_Warehouse::is_available( $account, $warehouse );
	}

	/**
	 * Makes the stock of units that turned cancelled due again, one pair per article, although the number may equal the one last
	 * accepted: the marketplace need not give a cancelled unit back, and a unit cancelled before it was ingested, or ordered and
	 * cancelled between two sends, changes nothing in the shop's number.
	 *
	 * @since 2.1.28
	 *
	 * @param int      $account_id Account id.
	 * @param string[] $offer_ids  Seller article keys of the cancelled units.
	 * @return void
	 * @throws \RuntimeException When the database refuses the lookup of an article (since 2.1.31) or a write: the caller
	 *                           must not count the units as announced.
	 */
	public function on_units_cancelled( int $account_id, array $offer_ids ): void {
		foreach ( $offer_ids as $offer_id ) {
			$link = $this->links->find_by_offer_id( $account_id, (string) $offer_id );

			if ( null !== $link ) {
				$this->resend_stock( $link );
			}
		}
	}

	/**
	 * Records the current stock of one link and makes it go out even when it equals the accepted value. Does nothing for a link
	 * whose stock the shop does not send.
	 *
	 * @since 2.1.28
	 *
	 * @param Link_Record $link Link.
	 * @return void
	 * @throws \RuntimeException When the database refuses a write.
	 */
	public function resend_stock( Link_Record $link ): void {
		$account = $this->account( $link->account_id() );

		if ( null === $account || null === $link->link_id() || ! $link->sync_stock() || ! Stock_Mode::is_site( $account ) ) {
			return;
		}

		$this->record_stock( $link );

		$warehouse = $this->model->chosen_warehouse( $account, $link );

		// A product with nothing to count has no current number: an old one must not go out again.
		if ( null !== $warehouse && null !== $this->shop_quantity( $account, $link ) ) {
			$this->intents->request_resend( $account->id(), (int) $link->link_id(), $warehouse );
		}
	}

	/**
	 * Wants zero on every warehouse that may still hold the link's units and is no longer the chosen one: the marketplace would go
	 * on selling from it. For a warehouse the marketplace has switched off the zero is kept until it is listed again. A zero that
	 * was refused for good is tried again, as a new stock value would be.
	 *
	 * @param Account     $account Account.
	 * @param Link_Record $link    Link with an id.
	 * @return void
	 * @throws \RuntimeException When the database refuses a write.
	 */
	private function vacate_left_warehouses( Account $account, Link_Record $link ): void {
		$chosen = $this->model->chosen_warehouse( $account, $link );

		foreach ( $this->queue->warehouses_with_stock( $account->id(), (int) $link->link_id() ) as $warehouse ) {
			if ( $warehouse === $chosen ) {
				continue;
			}

			$this->intents->record_vacate( $account->id(), (int) $link->link_id(), $warehouse );
			$this->queue->retry_failed( Sync_State_Queue::key( $account->id(), (int) $link->link_id(), $warehouse, Sync_State_Store::KIND_STOCK ) );
		}
	}

	/**
	 * Records each link of a hook. A refused write never leaves the hook, which is inside a checkout or a product save: the
	 * product goes to the retry. Inside a stock transaction it is thrown on, so that the job behind it rolls back and repeats.
	 *
	 * @param Link_Record[] $links      Links of the product.
	 * @param callable      $record     `function ( Link_Record $link ): void`.
	 * @param int           $product_id Product or variation id.
	 * @param bool          $removal    Whether the hook is the product's removal.
	 * @return void
	 * @throws Persistence_Exception Inside a stock transaction.
	 */
	private function record_or_retry( array $links, callable $record, int $product_id, bool $removal ): void {
		try {
			foreach ( $links as $link ) {
				$record( $link );
			}
		} catch ( Persistence_Exception $e ) {
			if ( Stock_Transaction::is_running() ) {
				throw $e;
			}

			$this->hand_to_retry( $product_id, $removal, $e );
		}
	}

	/**
	 * Lists the links of a product for a hook. A refused read hands the hook to the retry and gives the hook nothing to do.
	 *
	 * @param int  $product_id Product or variation id.
	 * @param bool $removal    Whether the hook is the product's removal.
	 * @return Link_Record[]
	 */
	private function offers_or_retry( int $product_id, bool $removal ): array {
		try {
			return $this->links->offers_of_product_or_fail( $product_id );
		} catch ( Persistence_Exception $e ) {
			$this->hand_to_retry( $product_id, $removal, $e );

			return [];
		}
	}

	/**
	 * Gives a hook the database refused to whoever tries it again.
	 *
	 * @param int                   $product_id Product or variation id.
	 * @param bool                  $removal    Whether the hook is the product's removal.
	 * @param Persistence_Exception $failure    What was refused.
	 * @return void
	 */
	private function hand_to_retry( int $product_id, bool $removal, Persistence_Exception $failure ): void {
		if ( null !== $this->retry_unread ) {
			call_user_func( $this->retry_unread, $product_id, $removal, $failure );
		}
	}

	/**
	 * The shop's current number for a link, or null when its product has none to send.
	 *
	 * @param Account     $account Account.
	 * @param Link_Record $link    Link.
	 * @return int|null
	 */
	private function shop_quantity( Account $account, Link_Record $link ): ?int {
		$product = wc_get_product( $link->wc_product_id() );

		if ( ! $product instanceof \WC_Product ) {
			return null;
		}

		return $this->model->unmanaged_quantity( $account, $product ) ?? self::managed_quantity( $product );
	}

	/**
	 * Returns the stock a product sells from, or null when nothing manages it. A variation whose parent manages the stock reads
	 * the parent's pool, like {@see self::fed_by()}.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return int|null
	 */
	private static function managed_quantity( \WC_Product $product ): ?int {
		$stock = Stock_Model::is_managed( $product ) ? $product->get_stock_quantity() : null;

		return null === $stock ? null : (int) $stock;
	}

	/**
	 * Tells whether a link's stock comes from the product that changed: its own product, or the variable parent that manages it.
	 *
	 * @param Link_Record $link    Link.
	 * @param \WC_Product $product Product whose stock changed.
	 * @return bool
	 */
	private function fed_by( Link_Record $link, \WC_Product $product ): bool {
		if ( $link->wc_product_id() === $product->get_id() ) {
			return true;
		}

		$variation = wc_get_product( $link->wc_product_id() );

		return $variation instanceof \WC_Product && $variation->get_stock_managed_by_id() === $product->get_id();
	}

	/**
	 * Tells whether a post is a product or a variation.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private static function is_product( int $post_id ): bool {
		return in_array( get_post_type( $post_id ), [ 'product', 'product_variation' ], true );
	}

	/**
	 * Loads an account.
	 *
	 * @param int $account_id Account id.
	 * @return Account|null
	 */
	private function account( int $account_id ): ?Account {
		$account = call_user_func( $this->accounts, $account_id );

		return $account instanceof Account ? $account : null;
	}
}
