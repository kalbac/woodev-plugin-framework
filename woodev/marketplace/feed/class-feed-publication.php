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

	private Feed_Jobs $jobs;

	private Feed_Address $address;

	private Wpdb_Link_Store $links;

	private string $change_hook;

	private string $account_saved_hook;

	/** @var callable */
	private $log_error;

	/**
	 * Creates the publication service for an opted-in adapter.
	 *
	 * @since 2.1.56
	 *
	 * @param string             $adapter_id Marketplace adapter id.
	 * @param Job_Names          $names      Plugin's job names.
	 * @param Wpdb_Account_Store $accounts   Plugin's accounts.
	 * @param Job_Gate           $gate       Account and licence gate.
	 * @param Feed_Item_Store    $items      Item store.
	 * @param Feed_Storage       $storage    Site and account storage.
	 * @param Feed_Document      $document   Document format.
	 * @param Wpdb_Link_Store    $links      Offer links.
	 * @param Feed_Lifecycle     $lifecycle  Shop eligibility.
	 * @param callable           $log_error Plugin error logger.
	 */
	public function __construct( string $adapter_id, Job_Names $names, Wpdb_Account_Store $accounts, Job_Gate $gate, Feed_Item_Store $items, Feed_Storage $storage, Feed_Document $document, Wpdb_Link_Store $links, Feed_Lifecycle $lifecycle, callable $log_error ) {
		$this->adapter_id = $adapter_id;
		$this->storage    = $storage;
		$this->accounts   = $accounts;
		$this->gate       = $gate;
		$this->items      = $items;
		$this->builder    = new Feed_Builder( $items, $document, $links, $lifecycle );
		$this->jobs       = new Feed_Jobs( $names );
		$this->address    = new Feed_Address( $names->group(), $storage, $accounts, $document, $log_error );
		$this->log_error  = $log_error;
		$this->links      = $links;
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
		add_action( $this->account_saved_hook, [ $this, 'changed' ] );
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
	 * Lists the offer accounts to recheck after a product or parent changes publication state.
	 *
	 * @param int  $product_id Product or variation id.
	 * @param bool $withdrawn The product became unpublished.
	 * @return void
	 */
	private function product_changed( int $product_id, bool $withdrawn = false ): void {
		try {
			$accounts = [];
			foreach ( $this->links->offers_of_product_or_fail( $product_id ) as $link ) {
				$accounts[ $link->account_id() ] = true;
				if ( $withdrawn && is_admin() && current_user_can( 'edit_post', $product_id ) && $this->items->is_managed( (int) $link->link_id() ) ) {
					set_transient( $this->notice_key(), 1, MINUTE_IN_SECONDS );
					$withdrawn = false; // One notice covers all the linked offers of this product.
				}
			}
			foreach ( array_keys( $accounts ) as $account_id ) {
				$this->changed( $account_id );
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
		if ( get_transient( $this->notice_key() ) ) {
			delete_transient( $this->notice_key() );
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'При следующей загрузке объявления снятых с публикации товаров уйдут в архив.', 'woodev-plugin-framework' ) . '</p></div>';
		}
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
	 * Accepts an authoritative inactive observation from the adapter's report reader.
	 *
	 * @since 2.1.57
	 *
	 * @param int    $account_id  Account id.
	 * @param string $article     Exact file Id.
	 * @param string $listing_id  Listing number, if known.
	 * @param int    $observed_at Marketplace report time in Unix seconds.
	 * @return void
	 */
	public function confirm_closed( int $account_id, string $article, string $listing_id, int $observed_at ): void {
		$this->mutate(
			$account_id,
			function () use ( $account_id, $article, $listing_id, $observed_at ): void {
				$this->items->confirm_closed( $account_id, $article, $listing_id, $observed_at );
			},
			false
		);
	}

	/**
	 * Returns the shareable URL and the status of an existing account's catalogue.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return array{url:string,built_at:int,error:string,fetches:array<int,array<string,mixed>>,frozen:bool,pending_closures:array<int,array{article:string,removed_reason:string}>}|null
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
				$this->items->put( $id, $items, $hold );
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
	 * @param int      $id     Account id.
	 * @param callable $write Runs under the build lock.
	 * @param bool     $create Whether an explicit export may initialize storage.
	 * @return bool Whether storage existed and the callback ran.
	 */
	private function mutate( int $id, callable $write, bool $create ): bool {
		$files = $this->storage->files( $id, $create );
		if ( null === $files ) {
			return false;
		}

		return true === $files->with_build_lock(
			function () use ( $id, $files, $write ): bool {
				$due = time() + $this->jobs->pause( $id );
				// Queue first and invalidate the checkpoint before any item changes. The worker takes the same lock.
				$this->jobs->queue( $id, $due );
				$files->write(
					'build.json',
					[
						'due' => $due,
						'error' => $files->read( 'build.json' )['error'] ?? '',
					]
				);
				$write();
				return true;
			}
		);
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
					$complete = $this->builder->step( $account, $files, $state );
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
	 * Requests the daily build of each enabled account and recovers stranded builds.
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
