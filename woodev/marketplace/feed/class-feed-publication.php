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
	 * @param callable           $log_error Plugin error logger.
	 */
	public function __construct( string $adapter_id, Job_Names $names, Wpdb_Account_Store $accounts, Job_Gate $gate, Feed_Item_Store $items, Feed_Storage $storage, Feed_Document $document, callable $log_error ) {
		$this->adapter_id = $adapter_id;
		$this->storage    = $storage;
		$this->accounts   = $accounts;
		$this->gate       = $gate;
		$this->items      = $items;
		$this->builder    = new Feed_Builder( $items, $document );
		$this->jobs       = new Feed_Jobs( $names );
		$this->address    = new Feed_Address( $names->group(), $storage, $accounts, $document, $log_error );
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
	 * Returns the shareable URL and the status of an existing account's catalogue.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return array{url:string,built_at:int,error:string,fetches:array<int,array<string,mixed>>}|null
	 */
	public function status( int $account_id ): ?array {
		$account = $this->accounts->get( $account_id );
		if ( null === $account ) {
			return null;
		}

		$files = $this->storage->files( $account_id, $account->is_enabled() );
		$token = $this->storage->token( $account_id );

		return null === $files || null === $token ? null : [ 'url' => $this->address->url( $account_id, $token ) ] + $files->status();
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
		$files = $this->storage->files( $id, true );
		if ( null === $files ) {
			throw new \RuntimeException( 'Cannot initialize catalogue storage.' );
		}

		$stored = $files->with_build_lock(
			function () use ( $id, $files, $items, $hold ): bool {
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
				return true;
			}
		);

		if ( true !== $stored ) {
			$hold();
			throw new \RuntimeException( 'Catalogue storage was removed during export.' );
		}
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
