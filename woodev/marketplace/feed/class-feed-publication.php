<?php
/**
 * Opt-in marketplace catalogue file publication.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Jobs\Feed_Jobs;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Job_Names;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates store mutations with assembly and exposes file status to the adapter.
 *
 * @since 2.1.56
 */
final class Feed_Publication {
	private const RETRY_DELAYS = [ 30, 120, 300 ];

	private const WATCHDOG_DELAY = 60;

	private string $adapter_id;

	private Feed_Storage $storage;

	private Wpdb_Account_Store $accounts;

	private Job_Gate $gate;

	private Feed_Item_Store $items;

	private Feed_Builder $builder;

	private Feed_Lifecycle $lifecycle;

	private Feed_Jobs $jobs;

	private Feed_Address $address;

	private Wpdb_Link_Store $links;

	private ?string $link_table;

	private string $change_hook;

	private string $account_saved_hook;

	/** @var callable */
	private $log_error;

	private ?Feed_References $refs;

	private ?Feed_References $exposure;

	private ?Feed_Item_Assets $asset_document;

	private Feed_Document $document;

	private bool $tracks_drafts;

	/**
	 * Creates the publication service for an opted-in adapter.
	 *
	 * @since 2.1.56
	 *
	 * @param string               $adapter_id Marketplace adapter id.
	 * @param Job_Names            $names      Plugin's job names.
	 * @param Wpdb_Account_Store   $accounts   Plugin's accounts.
	 * @param Job_Gate             $gate       Account and licence gate.
	 * @param Feed_Item_Store      $items      Item store.
	 * @param Feed_Storage         $storage    Site and account storage.
	 * @param Feed_Document        $document   Document format.
	 * @param Wpdb_Link_Store      $links      Offer links.
	 * @param Feed_Lifecycle       $lifecycle  Shop eligibility.
	 * @param callable             $log_error Plugin error logger.
	 * @param Feed_References|null $refs       Optional generation references.
	 * @param string|null          $link_table Offer link table for dirty attachment checks.
	 */
	public function __construct( string $adapter_id, Job_Names $names, Wpdb_Account_Store $accounts, Job_Gate $gate, Feed_Item_Store $items, Feed_Storage $storage, Feed_Document $document, Wpdb_Link_Store $links, Feed_Lifecycle $lifecycle, callable $log_error, ?Feed_References $refs = null, ?string $link_table = null ) {
		$this->adapter_id = $adapter_id;
		$this->storage    = $storage;
		$this->accounts   = $accounts;
		$this->gate       = $gate;
		$this->items      = $items;
		$this->refs       = $document instanceof Feed_Item_Assets ? $refs : null;
		$this->exposure   = $document instanceof Tracks_Feed_Exposure ? $refs : null;
		$this->asset_document = $document instanceof Feed_Item_Assets ? $document : null;
		$this->document = $document;
		$this->tracks_drafts = $document instanceof Local_Feed_Publication && null !== $refs;
		$this->builder    = new Feed_Builder( $items, $document, $refs );
		$this->lifecycle  = $lifecycle;
		$this->jobs       = new Feed_Jobs( $names );
		$this->address    = new Feed_Address( $names->group(), $storage, $accounts, $document, $log_error, $this->exposure );
		$this->log_error  = $log_error;
		$this->links      = $links;
		$this->link_table = $link_table;
		$this->change_hook = $names->hook( 'feed_changed' );
		$this->account_saved_hook = $names->hook( 'account_saved' );
	}

	/**
	 * Hooks serving and assembly.
	 *
	 * @since 2.1.56
	 *
	 * @return void
	 */
	public function register(): void {
		$this->jobs->register( [ $this, 'build' ], [ $this, 'daily' ] );
		$this->address->register();
		add_action( $this->change_hook, [ $this, 'changed' ] );
		add_action( $this->account_saved_hook, [ $this, 'categories_changed' ] );
		add_action(
			'transition_post_status',
			function ( string $new_status, string $old_status, \WP_Post $post ): void {
				if ( $new_status !== $old_status && ( 'publish' === $new_status || 'publish' === $old_status ) && in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
					$this->product_changed( $post->ID, 'publish' !== $new_status );
				}
			},
			10,
			3
		);
		add_action(
			'before_delete_post',
			function ( int $product_id, \WP_Post $post ): void {
				if ( is_admin() && in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
					$this->product_changed( $product_id, true );
				}
			},
			9,
			2
		);
		add_action(
			'deleted_post',
			function ( int $product_id, \WP_Post $post ): void {
				if ( in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
					$this->product_changed( $product_id );
				}
			},
			10,
			2
		);
		add_action( 'admin_notices', [ $this, 'withdrawal_notice' ] );
		add_action(
			'set_object_terms',
			function ( int $product_id, array $terms, array $term_taxonomy_ids, string $taxonomy ): void {
				if ( 'product_cat' === $taxonomy ) {
					$this->product_changed( $product_id );
				}
			},
			10,
			4
		);
		add_action(
			'deleted_term_relationships',
			function ( int $product_id, array $term_taxonomy_ids, string $taxonomy ): void {
				if ( 'product_cat' === $taxonomy ) {
					$this->product_changed( $product_id );
				}
			},
			10,
			3
		);
	}

	/**
	 * Invalidates a draft after link retirement or a category settings change.
	 *
	 * @since 2.1.57
	 *
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function changed( int $account_id ): void {
		try {
			$this->mutate(
				$account_id,
				static function (): void {
				},
				false
			);
		} catch ( \Throwable $error ) {
			// WordPress product events must complete. The daily scan reconciles the durable shop state.
			( $this->log_error )( $error->getMessage() );
		}
	}

	/**
	 * Queues assembly after an account save and warns about newly excluded managed offers.
	 *
	 * @since 2.1.57
	 *
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function categories_changed( int $account_id ): void {
		try {
			if ( current_user_can( 'manage_woocommerce' ) ) {
				$account = $this->accounts->get( $account_id );
				if ( null !== $account && $account->is_enabled() && $account->allows_part( Account_Part::PUBLICATION ) && $this->lifecycle->has_new_exclusions( $account ) ) {
					if ( is_admin() ) {
						set_transient( $this->notice_key(), $this->withdrawal_notice_kind(), MINUTE_IN_SECONDS );
					}
					set_transient( self::settings_notice_key( $this->account_saved_hook, $account_id ), $this->withdrawal_notice_kind(), MINUTE_IN_SECONDS );
				}
			}
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		} finally {
			$this->changed( $account_id );
		}
	}

	/**
	 * Reconciles affected positions and schedules the account's next file.
	 *
	 * @param int  $product_id Product or variation id.
	 * @param bool $withdrawn The product became unpublished or is about to be deleted.
	 * @return void
	 */
	private function product_changed( int $product_id, bool $withdrawn = false ): void {
		try {
			$accounts = [];
			$can_warn = is_admin() && current_user_can( 'edit_post', $product_id );
			foreach ( $this->links->offers_of_product_or_fail( $product_id ) as $link ) {
				$accounts[ $link->account_id() ] = true;
				if ( $withdrawn && $can_warn && $this->items->is_managed( (int) $link->link_id() ) ) {
					set_transient( $this->notice_key(), $this->withdrawal_notice_kind(), MINUTE_IN_SECONDS );
					$withdrawn = false;
				}
			}
			foreach ( array_keys( $accounts ) as $account_id ) {
				$this->mutate(
					$account_id,
					function () use ( $account_id, $product_id, $can_warn ): void {
						$account = $this->accounts->get( $account_id );
						if ( null !== $account && $this->lifecycle->product_changed( $account, $product_id ) && $can_warn ) {
							set_transient( $this->notice_key(), $this->withdrawal_notice_kind(), MINUTE_IN_SECONDS );
						}
					},
					false
				);
			}
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		}
	}

	/**
	 * Displays the notice after the shop has changed the product.
	 *
	 * @since 2.1.57
	 *
	 * @return void
	 */
	public function withdrawal_notice(): void {
		$notice = (int) get_transient( $this->notice_key() );
		if ( $notice > 0 ) {
			delete_transient( $this->notice_key() );
			echo '<div class="notice notice-warning"><p>' . esc_html( self::withdrawal_message( $notice ) ) . '</p></div>';
		}
	}

	/**
	 * Returns the withdrawal warning for the settings schema refreshed after a save.
	 *
	 * @since 2.1.58
	 * @param string $account_saved_hook Account's settings hook.
	 * @param int    $account_id         Account id.
	 * @return string
	 */
	public static function settings_warning( string $account_saved_hook, int $account_id ): string {
		$key = self::settings_notice_key( $account_saved_hook, $account_id );
		$notice = (int) get_transient( $key );
		if ( 0 === $notice ) {
			return '';
		}

		delete_transient( $key );
		return self::withdrawal_message( $notice );
	}

	private static function settings_notice_key( string $account_saved_hook, int $account_id ): string {
		return $account_saved_hook . '_feed_notice_' . $account_id . '_' . get_current_user_id();
	}

	private function withdrawal_notice_kind(): int {
		return $this->document instanceof Local_Feed_Publication ? 2 : 1;
	}

	private static function withdrawal_message( int $notice ): string {
		if ( 2 === $notice ) {
			return __( 'Проверьте обновление файла и статус снимаемых с публикации объявлений.', 'woodev-plugin-framework' );
		}

		return __( 'При следующей загрузке объявления снятых с публикации товаров уйдут в архив.', 'woodev-plugin-framework' );
	}

	/**
	 * @return string The current user's notice key.
	 */
	private function notice_key(): string {
		return $this->change_hook . '_notice_' . get_current_user_id();
	}

	/**
	 * Resolves a withdrawn listing independently of its link.
	 *
	 * @since 2.1.57
	 *
	 * @param int    $account_id Account id.
	 * @param string $listing_id Remote listing number.
	 * @param string $article    File Id.
	 * @return array{article:string,listing_id:string,reason:string,removed_at:int,tombstone:bool}|null
	 */
	public function removed( int $account_id, string $listing_id, string $article ): ?array {
		return $this->items->removed( $account_id, $listing_id, $article );
	}

	/**
	 * Reads publication proof for the exact withdrawn position on an existing feed.
	 *
	 * @internal
	 * @since 2.1.69
	 * @param int    $account_id Account id.
	 * @param string $article    Exact file Id.
	 * @return array{account_id:int,article:string,listing_id:string,offer_version:int,published_at:int}|null
	 */
	public function published_closure( int $account_id, string $article ): ?array {
		return null === $this->storage->token( $account_id ) ? null : $this->items->published_closure( $account_id, $article );
	}

	/**
	 * Accepts an authoritative inactive observation from the adapter's report reader.
	 *
	 * @since 2.1.57
	 *
	 * @param int      $account_id    Account id.
	 * @param string   $article       Exact file Id, or empty when using the listing number alone.
	 * @param string   $listing_id    Exact listing number, or empty when using the file Id alone.
	 * @param int      $observed_at   Inactive observation time in Unix seconds.
	 * @param int|null $offer_version Exact published closure version from the evidence. Omission leaves the row unchanged.
	 * @return void
	 */
	public function confirm_closed( int $account_id, string $article, string $listing_id, int $observed_at, ?int $offer_version = null ): void {
		if ( null === $offer_version || $offer_version < 1 ) {
			return;
		}
		$this->mutate(
			$account_id,
			fn(): bool => $this->items->confirm_closed( $account_id, $article, $listing_id, $observed_at, $offer_version ),
			false,
			true
		);
	}

	/**
	 * Returns the shareable URL and the status of an existing account's catalogue.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return array{url:string,built_at:int,error:string,fetches:array<int,array<string,mixed>>,frozen:bool,hold:array{candidate_id:string,previous_count:int,candidate_count:int,removed:int}|null,pending_closures:array<int,array{article:string,removed_reason:string}>}|null
	 */
	public function status( int $account_id ): ?array {
		$account = $this->accounts->get( $account_id );
		if ( null === $account ) {
			return null;
		}

		$files = $this->storage->files( $account_id, $account->is_enabled() );
		$token = $this->storage->token( $account_id );
		if ( null === $files || null === $token ) {
			return null;
		}

		[ $enabled, $delay ] = $this->gate->check( $account_id, Account_Part::PUBLICATION );
		return [
			'url'              => $this->address->url( $account_id, $token ),
			'frozen'           => null === $enabled || $delay > 0,
			'pending_closures' => $this->items->pending_closures( $account_id ),
		] + $files->status();
	}

	/**
	 * Publishes the exact held XML after the caller authorizes confirmation.
	 *
	 * @internal
	 * @since 2.1.61
	 * @param int    $account_id   Account id.
	 * @param string $candidate_id Identity from status().
	 * @return bool Whether that candidate was released.
	 */
	public function confirm_held( int $account_id, string $candidate_id ): bool {
		$files = $this->storage->files( $account_id );
		if ( null === $files ) {
			return false;
		}

		return true === $files->with_build_lock(
			function () use ( $account_id, $candidate_id, $files ): bool {
				$state = $files->read( 'build.json' );
				if ( $candidate_id !== ( $state['hold']['candidate_id'] ?? null ) ) {
					return false;
				}

				[ $account, $delay ] = $this->gate->check( $account_id, Account_Part::PUBLICATION );
				if ( null === $account || $this->adapter_id !== $account->adapter_id() || $delay > 0 || ! $this->gate->allows_writes( $account )
					|| [] !== $files->read( Feed_Refresh::STATE ) || ( null !== $this->refs && null !== $this->link_table && $this->refs->has_dirty( $account_id, $this->link_table ) ) ) {
					return false;
				}

				$this->builder->publish_held( $files, $account_id, $state );
				$this->items->closures_published( $account_id, (int) $state['closure_marker'] );
				$files->write( 'build.json', [] );
				$this->collect_assets( $account_id, $files );
				return true;
			}
		);
	}

	/**
	 * Returns the scoped staging API for an in-progress item build.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param int $account_id Current item account.
	 * @return Feed_Asset_Store
	 */
	public function assets( int $account_id ): Feed_Asset_Store {
		$may_stage = function () use ( $account_id ): bool {
			$account = $this->accounts->get( $account_id );
			return null !== $account && $this->adapter_id === $account->adapter_id() && $account->is_enabled();
		};
		if ( null === $this->refs || ! $may_stage() ) {
			throw new \LogicException( 'Cannot stage assets outside an enabled asset-bearing catalogue account.' );
		}

		$files = $this->storage->files( $account_id, true, true );
		$token = $this->storage->token( $account_id );
		if ( null === $files || null === $token ) {
			throw new \RuntimeException( 'Catalogue storage was retired before asset staging.' );
		}
		return new Feed_Asset_Store(
			$files,
			$this->refs,
			$account_id,
			fn( string $asset ): string => $this->address->asset_url( $account_id, $token, $asset ),
			$may_stage
		);
	}

	/**
	 * Identifies the optional asset contract.
	 *
	 * @internal
	 * @since 2.1.59
	 * @return bool
	 */
	public function tracks_assets(): bool {
		return null !== $this->refs;
	}

	/**
	 * Captures the time before an adapter reads its attachment sources.
	 *
	 * @internal
	 * @since 2.1.59
	 * @return int|null
	 */
	public function asset_observation(): ?int {
		return null === $this->refs ? null : $this->refs->observation();
	}

	/**
	 * Prepares matching references under the same account lock as the snapshot write.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param int                 $account_id Current item account.
	 * @param array<string,mixed> $row       Built item envelope.
	 * @return string|null Asset reference revision to store with the item.
	 */
	public function prepare_asset_snapshot( int $account_id, array $row ): ?string {
		if ( null === $this->refs || null === $this->asset_document ) {
			return null;
		}

		$files = $this->storage->files( $account_id );
		if ( null === $files ) {
			throw new \RuntimeException( 'Catalogue storage was retired before snapshot commit.' );
		}

		$deps = $this->asset_document->feed_item_assets( $row['item'] );
		if ( ! is_array( $deps['attachment_ids'] ?? null ) || ! is_array( $deps['asset_ids'] ?? null ) ) {
			throw new \InvalidArgumentException( 'Invalid catalogue asset dependencies.' );
		}

		foreach ( $deps['attachment_ids'] as $attachment ) {
			if ( ! is_int( $attachment ) || $attachment <= 0 ) {
				throw new \InvalidArgumentException( 'Invalid catalogue attachment id.' );
			}
		}
		foreach ( $deps['asset_ids'] as $asset ) {
			if ( ! is_string( $asset ) || ! Feed_Asset_Store::valid_id( $asset ) ) {
				throw new \InvalidArgumentException( 'Invalid catalogue asset id.' );
			}
			$path = $files->path( 'asset-' . $asset );
			clearstatcache( true, $path );
			if ( is_link( $path ) || ! is_file( $path ) ) {
				throw new \InvalidArgumentException( 'A catalogue snapshot referenced an unstaged asset.' );
			}
		}

		return $this->refs->snapshot(
			$account_id,
			[
				'attachment_ids' => array_values( array_unique( $deps['attachment_ids'] ) ),
				'asset_ids'      => array_values( array_unique( $deps['asset_ids'] ) ),
			],
			(int) ( $row['asset_observed'] ?? 0 )
		);
	}

	/**
	 * Checks whether a changed snapshot needs to invalidate the document checkpoint.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param string              $before Previous encoded item.
	 * @param string              $after  Updated encoded item.
	 * @param array<string,mixed> $item   Updated canonical item.
	 * @param string              $price  Current decimal price.
	 * @return bool
	 */
	public function item_xml_changed( string $before, string $after, array $item, string $price ): bool {
		if ( $before === $after ) {
			return false;
		}
		if ( null === $this->refs ) {
			return true;
		}
		$rendered = $this->document->feed_item( $item, $price );
		if ( '' === $rendered ) {
			throw new \InvalidArgumentException( 'The catalogue position rendered no content.' );
		}

		try {
			$old_item = json_decode( $before, true, 512, JSON_THROW_ON_ERROR );
			return null !== $this->exposure || ! is_array( $old_item ) || $rendered !== $this->document->feed_item( $old_item, $price );
		} catch ( \Throwable $error ) {
			return true;
		}
	}

	/**
	 * Reads the current version's first complete XML GET.
	 *
	 * @internal
	 * @since 2.1.60
	 * @param int    $account_id Account id.
	 * @param string $article    Exact offer id.
	 * @return int|null UTC Unix seconds, or null until confirmed.
	 */
	public function first_served_at( int $account_id, string $article ): ?int {
		return $this->version_exposure( $account_id, $article )['first_served_at'] ?? null;
	}

	/**
	 * Reads the current version and its first complete XML GET together.
	 *
	 * @internal
	 * @since 2.1.63
	 * @param int    $account_id Account id.
	 * @param string $article    Exact offer id.
	 * @return array{id:int,version:int,first_served_at:int}|null
	 */
	public function version_exposure( int $account_id, string $article ): ?array {
		return null === $this->exposure || null === $this->storage->token( $account_id )
			? null
			: $this->exposure->version_exposure( $account_id, $article );
	}

	/**
	 * Stores an export and moves the next build to after the quiet period.
	 *
	 * @since 2.1.56
	 *
	 * @param Account                        $account Account.
	 * @param array<int,array<string,mixed>> $items   Built snapshots by link.
	 * @param callable                       $hold    Export claim guard.
	 * @return void
	 */
	public function submit( Account $account, array $items, callable $hold ): void {
		$hold();
		$id    = $account->id();
		$stored = $this->mutate(
			$id,
			function () use ( $id, $items, $hold ): void {
				if ( null !== $this->refs ) {
					foreach ( $items as &$row ) {
						$row['asset_revision'] = $this->prepare_asset_snapshot( $id, $row );
					}
					unset( $row );
					// Queue before commit. The refresh worker takes this same lock before reading its durable work.
					$this->jobs->queue_refresh( $id, time() );
				}
				$local_drafts = [];
				if ( $this->tracks_drafts ) {
					foreach ( $items as $link_id => $row ) {
						$link = $this->links->get( $link_id );
						if ( null !== $link && $id === $link->account_id() && $row['article'] === $link->offer_id()
							&& ! $link->is_created() && [] === $link->remote_ids()
							&& Link_Record::STATE_UNLINKED === ( $link->feed_previous_state() ?? $link->card_state() ) ) {
							$local_drafts[ $link_id ] = true;
						}
					}
				}
				$this->items->put( $id, $items, $hold, $local_drafts );
			},
			true
		);
		if ( ! $stored ) {
			$hold();
			throw new \RuntimeException( 'Cannot initialize catalogue storage or storage was removed during export.' );
		}
	}

	/**
	 * Invalidates and queues the draft under the build lock before applying a mutation.
	 *
	 * @param int      $id          Account id.
	 * @param callable $write       Runs under the build lock.
	 * @param bool     $create      Whether an explicit export may initialize storage.
	 * @param bool     $conditional Only invalidate when the callback reports a change.
	 * @return bool Whether storage existed and the callback ran.
	 */
	private function mutate( int $id, callable $write, bool $create, bool $conditional = false ): bool {
		$files = $this->storage->files( $id, $create, $create && null !== $this->refs );
		if ( null === $files ) {
			return false;
		}

		return true === $files->with_build_lock(
			function () use ( $id, $files, $write, $conditional ): bool {
				if ( $conditional && ! $write() ) {
					return true;
				}

				// Exports queue first. Conditional report writes invalidate only when they changed a position.
				$this->request_build( $id, $files );
				if ( ! $conditional ) {
					$write();
				}
				return true;
			}
		);
	}

	/**
	 * Invalidates the assembly checkpoint before a snapshot write under the build lock.
	 *
	 * @since 2.1.57
	 * @param int        $account_id Account id.
	 * @param Feed_Files $files      Locked account files.
	 * @return void
	 */
	public function request_build( int $account_id, Feed_Files $files ): void {
		$due = time() + $this->jobs->pause( $account_id );
		$files->write(
			'build.json',
			[
				'due'   => $due,
				'error' => $files->read( 'build.json' )['error'] ?? '',
			]
		);
		$this->jobs->queue( $account_id, $due );
	}

	/**
	 * Runs one bounded assembly step. A queued successor also covers hard process exits.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function build( int $account_id ): void {
		$files = $this->storage->files( $account_id );
		if ( null === $files ) {
			return;
		}

		$files->with_build_lock(
			function () use ( $account_id, $files ): void {
				[ $account, $delay ] = $this->gate->check( $account_id, Account_Part::PUBLICATION );
				if ( null === $account ) {
					return;
				}

				$state = $files->read( 'build.json' );
				$due   = (int) ( $state['due'] ?? 0 );
				if ( $due <= 0 ) {
					return;
				}

				$delay = ! $this->gate->allows_writes( $account ) ? max( $delay, Job_Gate::WRITE_DELAY ) : $delay;
				if ( $delay > 0 || $due > time() ) {
					$this->jobs->queue( $account_id, max( $due, time() + $delay ) );
					return;
				}

				$this->jobs->queue( $account_id, time() + self::WATCHDOG_DELAY, true );
				try {
					$complete = $this->build_step( $account, $files, $state );
				} catch ( \Throwable $error ) {
					$this->after_build_failure( $account_id, $files, $state, $error );
					throw $error;
				}

				if ( ! $complete ) {
					$this->jobs->queue( $account_id, time() );
				}
				$this->jobs->cancel_watchdog( $account_id );
			}
		);
	}

	/**
	 * Completes shop reconciliation before letting the assembler read any snapshots.
	 *
	 * @param Account      $account Feed account.
	 * @param Feed_Files   $files   Account files.
	 * @param array<mixed> $state   Checkpoint used by the build and its retry handler.
	 * @return bool Whether publication has finished.
	 */
	private function build_step( Account $account, Feed_Files $files, array &$state ): bool {
		if ( ! isset( $state['closure_marker'] ) ) {
			// An AF1 checkpoint can still describe a partial file from before lifecycle reconciliation existed.
			unset( $state['cursor'], $state['count'], $state['active_count'], $state['bytes'] );
			$cursor = $this->lifecycle->prepare(
				$account,
				(int) ( $state['prepare_cursor'] ?? 0 ),
				null === $this->refs ? null : fn() => $this->jobs->queue_refresh( $account->id(), time() )
			);
			if ( null !== $cursor ) {
				$state['prepare_cursor'] = $cursor;
				unset( $state['retry'] );
				$files->write( 'build.json', $state );
				return false;
			}

			if ( $this->tracks_drafts ) {
				$this->lifecycle->discard_withdrawn_drafts( $account->id() );
			}
			$marker = -random_int( 1, PHP_INT_MAX );
			$this->items->prepare_closures( $account->id(), $marker );
			$state['closure_marker'] = $marker;
		}

		$complete = $this->builder->step( $account, $files, $state );
		if ( $complete && ! isset( $state['hold'] ) ) {
			$this->items->closures_published( $account->id(), (int) $state['closure_marker'] );
		}
		$this->collect_assets( $account->id(), $files );
		return $complete;
	}

	private function collect_assets( int $account_id, Feed_Files $files ): void {
		try {
			$this->builder->collect_assets( $account_id, $files );
		} catch ( \Throwable $error ) {
			// Leave the owned file records for the next maintenance pass.
			( $this->log_error )( $error->getMessage() );
		}
	}

	/**
	 * Keeps the durable checkpoint and retries temporary storage or database failures.
	 *
	 * @param int          $account_id Account id.
	 * @param Feed_Files   $files      Account's private files.
	 * @param array<mixed> $state      Last durable checkpoint.
	 * @param \Throwable   $error      Build failure.
	 * @return void
	 */
	private function after_build_failure( int $account_id, Feed_Files $files, array $state, \Throwable $error ): void {
		$next = (int) ( $state['retry'] ?? 0 );
		$wait = self::RETRY_DELAYS[ $next ] ?? null;

		if ( $error instanceof \RuntimeException && null !== $wait ) {
			$state['due']   = time() + $wait;
			$state['retry'] = $next + 1;
			$state['error'] = $error->getMessage();
			$files->write( 'build.json', $state );
			$this->jobs->queue( $account_id, $state['due'] );
		} else {
			$files->write( 'build.json', [ 'error' => $error->getMessage() ] );
		}

		$this->jobs->cancel_watchdog( $account_id );
	}

	/**
	 * Requests daily builds and recovers stranded builds while preserving held candidates.
	 *
	 * @since 2.1.56
	 *
	 * @return void
	 */
	public function daily(): void {
		foreach ( $this->accounts->all( $this->adapter_id, true ) as $account ) {
			$id    = $account->id();
			try {
				$files = $this->storage->files( $id );
				if ( null === $files ) {
					continue;
				}

				$files->with_build_lock(
					function () use ( $id, $files ): void {
						$state = $files->read( 'build.json' );
						if ( isset( $state['hold'] ) ) {
							return;
						}

						$due   = (int) ( $state['due'] ?? 0 );
						$this->jobs->queue( $id, max( time(), $due ) );
						if ( $due <= 0 ) {
							$files->write(
								'build.json',
								[
									'due' => time(),
									'error' => $state['error'] ?? '',
								]
							);
						}
					}
				);
			} catch ( \Throwable $error ) {
				( $this->log_error )( $error->getMessage() );
			}
		}
	}
}
