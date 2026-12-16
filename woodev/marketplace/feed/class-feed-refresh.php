<?php
/**
 * Refreshes the content of existing catalogue items on shop edits.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Catalog\Export_Validator;
use Woodev\Framework\Marketplace\Catalog\Rules\Currency_Rule;
use Woodev\Framework\Marketplace\Catalog\Rules\Selling_Price_Rule;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Flows\Category_Ancestry;
use Woodev\Framework\Marketplace\Flows\Export_Context_Builder;
use Woodev\Framework\Marketplace\Flows\Export_Service;
use Woodev\Framework\Marketplace\Jobs\Claim_Lost;
use Woodev\Framework\Marketplace\Jobs\Feed_Jobs;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Job_Names;
use Woodev\Framework\Marketplace\Settings\Effective_Settings;
use Woodev\Framework\Marketplace\Sync\Price_Intents;

defined( 'ABSPATH' ) || exit;

/**
 * Coalesces dirty sources, rebuilds bounded pages of managed items and leaves assembly to AF1.
 *
 * @since 2.1.57
 */
final class Feed_Refresh {
	/** @internal */
	public const STATE = 'refresh.json';
	private const PAGE_SIZE = 25;
	private const WATCHDOG = 120;
	private const QUIET_SECONDS = 5;
	private const STORAGE_RETRY_DELAYS = [ 30, 120, 600 ];

	private string $adapter_id;

	private Wpdb_Account_Store $accounts;

	private Job_Gate $gate;

	private Feed_Storage $storage;

	private Feed_Item_Store $items;

	private Wpdb_Link_Store $links;

	private Feed_Publication $publication;

	private Export_Context_Builder $contexts;

	private Export_Validator $validator;

	private Export_Service $export;

	private Feed_Export_Gateway $gateway;

	private string $link_table;

	private Feed_Jobs $jobs;

	private string $variation_meta_key;

	private ?Feed_References $refs;

	/** @var callable */
	private $log_error;

	/**
	 * Connects the refresh worker to the same source, validation and storage as export.
	 *
	 * @since 2.1.57
	 * @since 2.1.58 Added automatic export admission.
	 * @param string                 $adapter_id  Adapter id.
	 * @param Job_Names              $names       Plugin's job names.
	 * @param Wpdb_Account_Store     $accounts    Accounts.
	 * @param Job_Gate               $gate        Account gate and export claim.
	 * @param Feed_Storage           $storage     Private catalogue storage.
	 * @param Feed_Item_Store        $items       Managed snapshots.
	 * @param Wpdb_Link_Store        $links       Product links.
	 * @param Feed_Publication       $publication Assembly scheduler.
	 * @param Export_Context_Builder $contexts    Export data sources.
	 * @param Export_Validator       $validator   Export validator.
	 * @param Export_Service         $export      Export admission.
	 * @param Feed_Export_Gateway    $gateway     Adapter's item builder.
	 * @param string                 $link_table  Link table.
	 * @param Feed_References|null   $refs Optional attachment index.
	 * @param callable               $log_error   Error logger.
	 */
	public function __construct( string $adapter_id, Job_Names $names, Wpdb_Account_Store $accounts, Job_Gate $gate, Feed_Storage $storage, Feed_Item_Store $items, Wpdb_Link_Store $links, Feed_Publication $publication, Export_Context_Builder $contexts, Export_Validator $validator, Export_Service $export, Feed_Export_Gateway $gateway, string $link_table, callable $log_error, ?Feed_References $refs = null ) {
		$this->adapter_id  = $adapter_id;
		$this->accounts    = $accounts;
		$this->gate        = $gate;
		$this->storage     = $storage;
		$this->items       = $items;
		$this->links       = $links;
		$this->publication = $publication;
		$this->contexts    = $contexts;
		$this->validator   = $validator;
		$this->export      = $export;
		$this->gateway     = $gateway;
		$this->link_table  = $link_table;
		$this->jobs        = new Feed_Jobs( $names );
		$this->variation_meta_key = '_' . $names->hook( 'feed_new_variation_accounts' );
		$this->log_error   = $log_error;
		$this->refs        = $refs;
	}

	/**
	 * Listens to change sources only for file adapters.
	 *
	 * @since 2.1.57
	 * @param Job_Names $names         Plugin's job names.
	 * @param string    $mapping_table Adapter's mapping table.
	 * @param string    $profile_table Adapter's profile table.
	 * @return void
	 */
	public function register( Job_Names $names, string $mapping_table, string $profile_table ): void {
		add_action( $names->hook( 'feed_refresh' ), [ $this, 'run' ] );
		add_action( $names->hook( 'feed_daily' ), [ $this, 'recover' ] );
		add_action( $names->hook( 'account_price_rules_changed' ), [ $this, 'account_changed' ] );
		add_action( $names->hook( 'account_catalog_values_changed' ), [ $this, 'account_changed' ] );
		add_action( $names->hook( 'account_warehouse_changed' ), [ $this, 'account_changed' ] );

		// WooCommerce emits both hooks for price edits. Product IDs in the queue are a set.
		add_action( 'woocommerce_update_product', [ $this, 'product_changed' ] );
		add_action( 'woocommerce_update_product_variation', [ $this, 'product_changed' ] );
		add_action( 'woocommerce_product_object_updated_props', [ $this, 'price_changed' ], 10, 2 );
		add_action( 'wp_after_insert_post', [ $this, 'post_changed' ], 10, 4 );
		add_action( 'woocommerce_save_product_variation', [ $this, 'variation_saved' ] );
		add_action( 'woodev_marketplace_feed_publication_refused', [ $this, 'publication_refused' ], 10, 2 );
		add_action( 'added_term_relationship', [ $this, 'terms_changed' ], 10, 3 );
		add_action( 'deleted_term_relationships', [ $this, 'terms_changed' ], 10, 3 );
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
			add_action( $hook, [ $this, 'meta_changed' ], 10, 3 );
		}

		if ( null !== $this->refs ) {
			add_action( 'woodev_marketplace_feed_attachment_changed', [ $this, 'attachment_changed' ] );
			add_action( 'edit_attachment', [ $this, 'attachment_changed' ] );
			add_action( 'deleted_post', [ $this, 'attachment_deleted' ], 10, 2 );
			add_action( 'transition_post_status', [ $this, 'attachment_status' ], 10, 3 );
		}

		add_action( 'woodev_marketplace_feed_link_changed', [ $this, 'links_changed' ], 10, 2 );
		foreach ( [
			'mapping' => $mapping_table,
			'category' => $mapping_table,
			'profile' => $profile_table,
		] as $source => $table ) {
			add_action(
				'woodev_marketplace_feed_' . $source . '_changed',
				function ( string $changed_table, int $id ) use ( $table, $source ): void {
					if ( $table === $changed_table ) {
						$this->all_accounts( $source, $id );
					}
				},
				10,
				2
			);
		}

		$option = Effective_Settings::option_name( $this->adapter_id );
		add_action( 'add_option_' . $option, fn( string $name, $value ) => $this->defaults_changed( [], $value ), 10, 2 );
		add_action( 'update_option_' . $option, [ $this, 'defaults_changed' ], 10, 2 );
		add_action( 'delete_option_' . $option, fn() => $this->all_accounts( 'all', 0 ) );
	}

	/**
	 * Marks a changed product or variation, including a parent's managed variations.
	 *
	 * @since 2.1.57
	 * @param int $product_id Product or variation id.
	 * @return void
	 */
	public function product_changed( int $product_id ): void {
		try {
			$accounts = [];
			foreach ( $this->links->offers_of_product_or_fail( $product_id ) as $link ) {
				$accounts[ $link->account_id() ] = true;
			}
			foreach ( array_keys( $accounts ) as $account_id ) {
				$this->queue( $account_id, 'product', $product_id );
			}
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		}
	}

	/**
	 * Covers price saves on the same WooCommerce event as API intents.
	 *
	 * @since 2.1.57
	 * @param mixed $product Saved product.
	 * @param mixed $props   Changed properties.
	 * @return void
	 */
	public function price_changed( $product, $props ): void {
		if ( $product instanceof \WC_Product && [] !== array_intersect( Price_Intents::WATCHED_PROPS, (array) $props ) ) {
			$this->product_changed( $product->get_id() );
		}
	}

	/**
	 * Covers direct edits of product post content, including Quick Edit.
	 *
	 * @since 2.1.57
	 * @param int           $id     Post id.
	 * @param \WP_Post      $post   Saved post.
	 * @param bool          $update Whether this was an update.
	 * @param \WP_Post|null $before Previous post.
	 * @return void
	 */
	public function post_changed( int $id, \WP_Post $post, bool $update, ?\WP_Post $before ): void {
		if ( ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
			return;
		}

		if ( 'publish' === $post->post_status && ! in_array( $before->post_status ?? '', [ 'publish', 'trash' ], true ) ) {
			$this->published(
				$id,
				! $update && 'product_variation' === $post->post_type && doing_action( 'wp_ajax_woocommerce_add_variation' )
			);
		}

		if ( ! $update || null === $before ) {
			return;
		}

		foreach ( [ 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_parent', 'menu_order' ] as $field ) {
			if ( $before->{$field} !== $post->{$field} ) {
				$this->product_changed( $id );
				return;
			}
		}
	}

	private function published( int $product_id, bool $await_variation_save ): void {
		try {
			$accounts = [];
			foreach ( $this->accounts->all( $this->adapter_id, true ) as $account ) {
				if ( ! self::can_auto_add( $account ) ) {
					continue;
				}

				if ( $await_variation_save ) {
					$accounts[] = $account->id();
				} else {
					$this->queue( $account->id(), 'publish', $product_id );
				}
			}
			if ( [] !== $accounts ) {
				add_post_meta( $product_id, $this->variation_meta_key, $accounts, true );
			}
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		}
	}

	/**
	 * Admits a new WooCommerce admin variation once its edit form is saved.
	 *
	 * @since 2.1.58
	 * @param int $product_id Variation id.
	 * @return void
	 */
	public function variation_saved( int $product_id ): void {
		$accounts = get_post_meta( $product_id, $this->variation_meta_key, true );
		if ( ! is_array( $accounts ) || 'publish' !== get_post_status( $product_id ) ) {
			return;
		}

		delete_post_meta( $product_id, $this->variation_meta_key );
		foreach ( $accounts as $account_id ) {
			$this->queue( (int) $account_id, 'publish', $product_id );
		}
	}

	/**
	 * Drops automatic additions still awaiting admission when publication access is refused.
	 *
	 * @since 2.1.58
	 * @param string $table      Changed accounts table.
	 * @param int    $account_id Account id.
	 * @return void
	 */
	public function publication_refused( string $table, int $account_id ): void {
		if ( $this->accounts->table() !== $table ) {
			return;
		}

		try {
			$files = $this->storage->files( $account_id );
			if ( null === $files ) {
				return;
			}

			$files->with_build_lock(
				static function () use ( $files ): void {
					$state = $files->read( self::STATE );
					if ( ! isset( $state['pending']['publish'] ) ) {
						return;
					}

					unset( $state['pending']['publish'] );
					if ( [] === $state['pending'] ) {
						unset( $state['pending'] );
					}
					$files->write( self::STATE, $state );
				}
			);
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		}
	}

	private static function can_auto_add( ?Account $account ): bool {
		return null !== $account && $account->is_enabled() && $account->allows_part( Account_Part::PUBLICATION )
			&& true === $account->setting( Feed_Lifecycle::AUTO_ADD, false );
	}

	/**
	 * Covers direct edits of product taxonomies used in mapping and attributes.
	 *
	 * @since 2.1.57
	 * @param int    $id       Object id.
	 * @param mixed  $terms    Term-taxonomy id or ids.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function terms_changed( int $id, $terms, string $taxonomy ): void {
		if ( is_object_in_taxonomy( 'product', $taxonomy ) && 'product' === get_post_type( $id ) ) {
			$this->product_changed( $id );
		}
	}

	/**
	 * Covers product-specific metadata, including adapter fields saved outside WooCommerce CRUD.
	 *
	 * @since 2.1.57
	 * @param mixed  $meta_id Metadata id or ids.
	 * @param int    $id      Post id.
	 * @param string $key     Meta key.
	 * @return void
	 */
	public function meta_changed( $meta_id, int $id, string $key ): void {
		$type = get_post_type( $id );
		if ( 'attachment' === $type && in_array( $key, [ '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_attachment_image_alt' ], true ) ) {
			$this->attachment_changed( $id );
		}

		if ( ! in_array( $key, [ '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug' ], true )
			&& in_array( $type, [ 'product', 'product_variation' ], true ) ) {
			$this->product_changed( $id );
		}
	}

	/**
	 * Records a committed media change, including an explicit signal from a cooperating file writer.
	 *
	 * @since 2.1.59
	 * @param int $attachment_id Attachment id.
	 * @return void
	 */
	public function attachment_changed( int $attachment_id ): void {
		if ( $attachment_id <= 0 || null === $this->refs ) {
			return;
		}
		try {
			foreach ( $this->refs->signal( $attachment_id ) as $account_id ) {
				$this->queue( $account_id, 'attachment', $attachment_id );
			}
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		}
	}

	/**
	 * Records deletion after WordPress has removed the attachment as a candidate.
	 *
	 * @since 2.1.59
	 * @param int      $id   Former attachment id.
	 * @param \WP_Post $post Deleted post.
	 * @return void
	 */
	public function attachment_deleted( int $id, \WP_Post $post ): void {
		if ( 'attachment' === $post->post_type ) {
			$this->attachment_changed( $id );
		}
	}

	/**
	 * Records media trash and restoration where WordPress supports them.
	 *
	 * @since 2.1.59
	 * @param string   $new_status New status.
	 * @param string   $old_status Previous status.
	 * @param \WP_Post $post Affected post.
	 * @return void
	 */
	public function attachment_status( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'attachment' === $post->post_type && $new_status !== $old_status && ( 'trash' === $new_status || 'trash' === $old_status ) ) {
			$this->attachment_changed( (int) $post->ID );
		}
	}

	/**
	 * Marks product values scoped to a marketplace account.
	 *
	 * @since 2.1.57
	 * @param string $table    Source link table.
	 * @param int[]  $link_ids Changed link ids.
	 * @return void
	 */
	public function links_changed( string $table, array $link_ids ): void {
		if ( $this->link_table !== $table ) {
			return;
		}

		foreach ( $link_ids as $link_id ) {
			$link = $this->links->get( $link_id );
			if ( null !== $link ) {
				$this->queue( $link->account_id(), 'product', $link->wc_product_id() );
			}
		}
	}

	/**
	 * Marks catalogue defaults without reacting to orders and import switches in the same option.
	 *
	 * @since 2.1.57
	 * @param mixed $before Previous defaults.
	 * @param mixed $after  Saved defaults.
	 * @return void
	 */
	public function defaults_changed( $before, $after ): void {
		$before     = (array) $before;
		$after      = (array) $after;
		$extra      = ( $before[ Effective_Settings::EXTRA_KEY ] ?? [] ) !== ( $after[ Effective_Settings::EXTRA_KEY ] ?? [] );
		$price_keys = array_flip( Effective_Settings::PRICE_KEYS );
		$price      = array_intersect_key( $before, $price_keys ) !== array_intersect_key( $after, $price_keys );
		if ( ! $extra && ! $price ) {
			return;
		}

		foreach ( $this->accounts->all( $this->adapter_id, true ) as $account ) {
			if ( $extra || ! Effective_Settings::uses_own( $account->settings(), Effective_Settings::GROUP_PRICES ) ) {
				$this->account_changed( $account->id() );
			}
		}
	}

	/**
	 * Marks an account's snapshots after its price settings or defaults change.
	 *
	 * @since 2.1.57
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function account_changed( int $account_id ): void {
		$this->queue( $account_id, 'all', 0 );
	}

	/**
	 * Restarts work left behind after a hard process or scheduler failure.
	 *
	 * @since 2.1.57
	 * @return void
	 */
	public function recover(): void {
		foreach ( $this->accounts->all( $this->adapter_id, true ) as $account ) {
			try {
				$files = $this->storage->files( $account->id() );
				if ( null !== $files && ( [] !== $files->read( self::STATE ) || ( null !== $this->refs && $this->refs->has_dirty( $account->id(), $this->link_table ) ) ) ) {
					$this->jobs->queue_refresh( $account->id(), time() );
				}
			} catch ( \Throwable $error ) {
				( $this->log_error )( $error->getMessage() );
			}
		}
	}

	/**
	 * Runs a bounded refresh page under the same claim as export and the same item lock as assembly.
	 *
	 * @since 2.1.57
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function run( int $account_id ): void {
		$files = $this->storage->files( $account_id );
		if ( null === $files || ( null === $this->refs && [] === $files->read( self::STATE ) ) ) {
			return;
		}

		[ $account, $delay ] = $this->gate->check( $account_id, Account_Part::PUBLICATION );
		if ( null === $account ) {
			return;
		}

		if ( $delay > 0 || ! $this->gate->allows_writes( $account ) ) {
			$this->jobs->queue_refresh( $account_id, time() + max( $delay, Job_Gate::WRITE_DELAY ) );
			return;
		}

		$claim = $this->gate->claim( $account_id );
		if ( null === $claim ) {
			$this->jobs->queue_refresh( $account_id, time() + Job_Gate::BUSY_DELAY );
			return;
		}

		try {
			$files->with_build_lock(
				function () use ( $account, $account_id, $files, $claim ): void {
					$this->step(
						$account,
						$files,
						function () use ( $account_id, $claim ): void {
							if ( ! $this->gate->still_holds( $account_id, $claim ) ) {
								throw new Claim_Lost( 'The catalogue item refresh claim was lost.' );
							}
						}
					);
				}
			);
		} finally {
			$this->gate->release( $account_id, $claim );
		}
	}

	private function all_accounts( string $source, int $id ): void {
		foreach ( $this->accounts->all( $this->adapter_id, true ) as $account ) {
			$this->queue( $account->id(), $source, $id );
		}
	}

	private function queue( int $account_id, string $source, int $id ): void {
		try {
			$files = $this->storage->files( $account_id, 'publish' === $source );
			if ( null === $files ) {
				return;
			}

			$files->with_build_lock(
				function () use ( $files, $account_id, $source, $id ): void {
					if ( 'publish' === $source && ! self::can_auto_add( $this->accounts->get( $account_id ) ) ) {
						return;
					}

					$state = $files->read( self::STATE );
					if ( isset( $state['pending'][ $source ][ $id ] ) ) {
						return;
					}

					$state['pending'][ $source ][ $id ] = true;
					$files->write( self::STATE, $state );
					$pause = max( 0, (int) apply_filters( 'woodev_marketplace_feed_refresh_pause', self::QUIET_SECONDS, $account_id ) );
					$this->jobs->queue_refresh( $account_id, time() + $pause );
				}
			);
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		}
	}

	private function auto_add( Account $account, int $product_id, callable $hold ): void {
		// Read the current choice even if the event was queued while auto-add was enabled.
		$current = $this->accounts->get( $account->id() );
		if ( null === $current || ! self::can_auto_add( $current ) ) {
			return;
		}

		$this->export->enqueue(
			$current,
			[ $product_id ],
			$hold,
			function ( \WC_Product $product, ?Link_Record $link ) use ( $current ): bool {
				return ( null === $link || ( Link_Record::STATE_UNLINKED === $link->card_state() && ! $this->items->is_managed( (int) $link->link_id() ) ) )
					&& ( ! $product->is_type( 'variation' ) || ! get_post_meta( $product->get_id(), $this->variation_meta_key, true ) )
					&& '' === Feed_Lifecycle::refusal( $current, $product->get_id(), $product->get_parent_id() )
					&& $this->contexts->has_category_mapping( $product );
			}
		);
	}

	private function step( Account $account, Feed_Files $files, callable $hold ): void {
		$id    = $account->id();
		$state = $files->read( self::STATE );
		$due   = (int) ( $state['retry_due'] ?? 0 );
		if ( $due > time() ) {
			$this->jobs->queue_refresh( $id, $due );
			return;
		}

		$this->jobs->queue_refresh( $id, time() + self::WATCHDOG, true );

		// Product publication can precede WooCommerce's term, variation and meta writes. Admit it here, after the save.
		if ( ! empty( $state['pending']['publish'] ) ) {
			$deadline = microtime( true ) + 5;
			foreach ( array_slice( array_keys( $state['pending']['publish'] ), 0, self::PAGE_SIZE ) as $product_id ) {
				try {
					$this->auto_add( $account, $product_id, $hold );
				} catch ( \InvalidArgumentException $error ) {
					// Invalid product or mapping data must not stop other publications or snapshot refreshes.
					( $this->log_error )( 'Cannot automatically export product ' . $product_id . ': ' . $error->getMessage() );
				}
				unset( $state['pending']['publish'][ $product_id ] );
				if ( [] === $state['pending']['publish'] ) {
					unset( $state['pending']['publish'] );
				}
				$files->write( self::STATE, $state );
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
			if ( ! empty( $state['pending']['publish'] ) ) {
				$this->jobs->queue_refresh( $id, time() );
				$this->jobs->cancel_refresh_watchdog( $id );
				return;
			}
		}

		if ( empty( $state['active'] ) && empty( $state['pending'] ) ) {
			if ( null === $this->refs || ! $this->refs->has_dirty( $id, $this->link_table ) ) {
				$files->write( self::STATE, [] );
				$this->jobs->cancel_refresh_watchdog( $id );
				return;
			}
			$state['pending'] = [ 'attachment' => [] ];
		}

		if ( empty( $state['active'] ) ) {
			$state = [
				'active' => $state['pending'],
				'cursor' => 0,
			];
			$files->write( self::STATE, $state );
		}

		$scope = $state['active'];
		$narrow = [] === array_diff( array_keys( $scope ), [ 'product', 'attachment' ] );
		$products = $narrow ? array_keys( $scope['product'] ?? [] ) : [];
		$attachments = $narrow && isset( $scope['attachment'] ) ? array_keys( $scope['attachment'] ) : null;
		$rows = $this->items->refresh_page( $id, $this->link_table, $state['cursor'], self::PAGE_SIZE, $products, $this->refs, $attachments );
		$deadline = microtime( true ) + 5;
		foreach ( $rows as $row ) {
			$row_id = (int) $row['id'];
			$attempt = ( $state['retry_row'] ?? 0 ) === $row_id ? (int) $state['retry_attempt'] : 0;
			$retry = $this->rebuild( $account, $files, $row, $scope, $hold, $attempt );
			if ( null !== $retry ) {
				$state['retry_row'] = $row_id;
				$state['retry_attempt'] = $attempt + 1;
				$state['retry_due'] = time() + $retry;
				$files->write( self::STATE, $state );
				$this->jobs->queue_refresh( $id, $state['retry_due'] );
				$this->jobs->cancel_refresh_watchdog( $id );
				return;
			}
			unset( $state['retry_row'], $state['retry_attempt'], $state['retry_due'] );
			$state['cursor'] = $row_id;
			$files->write( self::STATE, $state );
			if ( microtime( true ) >= $deadline ) {
				$this->jobs->queue_refresh( $id, time() );
				$this->jobs->cancel_refresh_watchdog( $id );
				return;
			}
		}

		if ( count( $rows ) < self::PAGE_SIZE ) {
			$state = empty( $state['pending'] ) ? [] : [ 'pending' => $state['pending'] ];
			$files->write( self::STATE, $state );
		}

		if ( [] !== $state || ( null !== $this->refs && $this->refs->has_dirty( $id, $this->link_table ) ) ) {
			$this->jobs->queue_refresh( $id, time() );
		}
		$this->jobs->cancel_refresh_watchdog( $id );
	}

	/**
	 * @param Account                                                                                                                                    $account Account.
	 * @param Feed_Files                                                                                                                                 $files   Locked account files.
	 * @param array{id:string,link_id:string,article:string,item:string,price:string,refresh_error:string|null,asset_revision:string,asset_dirty:string} $row Stored row.
	 * @param array<string,array<int,true>>                                                                                                              $scope   Dirty sources.
	 * @param callable                                                                                                                                   $hold    Export claim guard.
	 * @param int                                                                                                                                        $attempt Failed attempts for this row.
	 * @return int|null Retry delay, or null when the row can be checkpointed.
	 */
	private function rebuild( Account $account, Feed_Files $files, array $row, array $scope, callable $hold, int $attempt ): ?int {
		$link_id = (int) $row['link_id'];
		$link    = $this->links->get( $link_id );
		if ( null === $link || ! $link->is_offer() || $link->offer_id() !== $row['article'] ) {
			// A detached or renamed link can no longer refresh this revision.
			if ( null !== $this->refs && (bool) $row['asset_dirty'] ) {
				$this->refs->acknowledge( $account->id(), $row['asset_revision'], $this->refs->observation() );
			}
			return null;
		}

		$observed = null === $this->refs ? 0 : $this->refs->observation();
		$product = $this->contexts->product( $link->wc_product_id() );
		if ( null === $product ) {
			if ( null !== $this->refs && (bool) $row['asset_dirty'] ) {
				$this->refs->acknowledge( $account->id(), $row['asset_revision'], $observed );
			}
			return null; // A missing product is handled by the catalogue lifecycle.
		}

		$revision = null;
		$xml_changed = false;
		$item  = null;
		$price = null;
		$error = null;
		$retry = null;
		try {
			$resolved = $this->contexts->resolve_mapping( $account, $product );
			$mapping  = $resolved[0];
			if ( ! (bool) $row['asset_dirty'] && ! isset( $scope['all'] )
				&& ! isset( $scope['product'][ $link->wc_product_id() ] )
				&& ! isset( $scope['product'][ $link->wc_parent_id() ] )
				&& ! isset( $scope['mapping'][ (int) $mapping->id() ] )
				&& ! isset( $scope['profile'][ (int) $mapping->profile_id() ] )
				&& ( empty( $scope['category'] ) || [] === array_intersect( array_keys( $scope['category'] ), Category_Ancestry::for_product( $product ) ) ) ) {
				return null;
			}

			$context = $this->contexts->build( $account, $product, $link, $resolved );
			$report  = $this->validator->validate( $product, $context->mapping(), $context->profile(), $context->raw_context() );
			$errors  = $report->errors();
			$pair    = $context->context()->price_pair();
			$price_errors = [ Selling_Price_Rule::CODE_PRICE, Selling_Price_Rule::CODE_OLD_PRICE, Selling_Price_Rule::CODE_RULE, Currency_Rule::CODE ];
			if ( null !== $pair && [] === array_intersect( $price_errors, array_column( $errors, 'code' ) ) ) {
				$decimal = $this->contexts->payload( $pair )['price'];
				$price   = Feed_Item_Store::valid_price( $decimal ) ? $decimal : null;
			}

			if ( $report->is_valid() ) {
				$built = $this->gateway->build_item( $link, $product, $context->mapping(), $context->overrides(), $context->profile(), $context->context() );
				$encoded     = Feed_Item_Store::encode_item( $built );
				$xml_changed = $this->publication->item_xml_changed( $row['item'], $encoded, $built['item'], $row['price'] );
				$revision    = $this->publication->prepare_asset_snapshot( $account->id(), $built );
				$item        = $encoded;
				$price       = $built['price'];
			} else {
				$error = implode( "\n", array_column( $errors, 'message' ) );
			}
		} catch ( Persistence_Exception $exception ) {
			throw $exception;
		} catch ( \Throwable $exception ) {
			if ( null !== $this->refs && $exception instanceof \RuntimeException ) {
				$retry = self::STORAGE_RETRY_DELAYS[ $attempt ] ?? null;
			}
			$error = $exception->getMessage();
			if ( '' === $error ) {
				$error = get_class( $exception );
			}
		}

		$hold();
		if ( null !== $retry ) {
			$this->items->refresh( $account->id(), (int) $row['id'], $link_id, $row['article'], null, null, $error );
			return $retry;
		}
		$price_changed = null !== $price && $price !== $row['price'];
		if ( ( null !== $item && $xml_changed ) || $price_changed ) {
			$this->publication->request_build( $account->id(), $files );
		}
		if ( ( null !== $item && $item !== $row['item'] ) || $price_changed || $error !== $row['refresh_error'] || null !== $revision ) {
			$this->items->refresh( $account->id(), (int) $row['id'], $link_id, $row['article'], $item, $price, $error, $revision );
		}
		if ( null !== $this->refs && null === $revision && (bool) $row['asset_dirty'] ) {
			$this->refs->acknowledge( $account->id(), $row['asset_revision'], $observed );
		}
		return null;
	}
}
