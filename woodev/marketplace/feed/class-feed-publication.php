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
	private string $adapter_id;

	private string $scope;

	private Wpdb_Account_Store $accounts;

	private Job_Gate $gate;

	private Feed_Item_Store $items;

	private Feed_Builder $builder;

	private Feed_Jobs $jobs;

	private Feed_Address $address;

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
	 * @param Feed_Document      $document   Document format.
	 * @param callable           $log_error Plugin error logger.
	 */
	public function __construct( string $adapter_id, Job_Names $names, Wpdb_Account_Store $accounts, Job_Gate $gate, Feed_Item_Store $items, Feed_Document $document, callable $log_error ) {
		$this->adapter_id = $adapter_id;
		$this->scope      = $accounts->table() . ':' . $names->group();
		$this->accounts   = $accounts;
		$this->gate       = $gate;
		$this->items      = $items;
		$this->builder    = new Feed_Builder( $items, $document );
		$this->jobs       = new Feed_Jobs( $names );
		$this->address    = new Feed_Address( $names->group(), $this->scope, $accounts, $document, [ $this, 'files' ], $log_error );
		$this->log_error  = $log_error;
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
	}

	/**
	 * Returns the download address for an account.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	public function url( int $account_id ): string {
		return $this->address->url( $account_id );
	}

	/**
	 * Returns the account's private storage. Use a persistent private volume when PHP jobs and HTTP run on separate workers.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return Feed_Files
	 */
	public function files( int $account_id ): Feed_Files {
		$root = (string) apply_filters( 'woodev_marketplace_feed_directory', sys_get_temp_dir() );
		$key  = hash_hmac( 'sha256', ABSPATH . ':' . $this->scope . ':' . $account_id, wp_salt( 'auth' ) );

		return new Feed_Files( rtrim( $root, '/\\' ) . '/woodev-feed-' . $key );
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
		$id    = $account->id();
		$files = $this->files( $id );

		$files->with_build_lock(
			function () use ( $id, $files, $items, $hold ): void {
				$hold();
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
				$this->items->put( $id, $items, $hold );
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
		[ $account, $delay ] = $this->gate->check( $account_id, Account_Part::PUBLICATION );
		if ( null === $account ) {
			return;
		}

		$files = $this->files( $account_id );
		$files->with_build_lock(
			function () use ( $account_id, $account, $delay, $files ): void {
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

				$this->jobs->queue( $account_id, time() + 1 );
				try {
					$this->builder->step( $account, $files, $state );
				} catch ( \Throwable $error ) {
					$files->write( 'build.json', [ 'error' => $error->getMessage() ] );
					throw $error;
				}
			}
		);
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
			$files = $this->files( $id );

			try {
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
