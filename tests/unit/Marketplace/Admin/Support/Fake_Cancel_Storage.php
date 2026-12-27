<?php
/**
 * Order-meta snapshots and the order lock used by both cancellation entry points.
 *
 * @package Woodev\Tests\Unit\Marketplace\Admin\Support
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Support;

use Mockery;
use Mockery\MockInterface;

trait Fake_Cancel_Storage {
	/** @var object|null */
	private $previous_cancel_db;
	/** @var bool */
	private $cancel_db_installed = false;
	/** @var array<int,array<string,string>> */
	private $saved_cancel_meta = [];
	/** @var string[] */
	private $cancel_locks = [];
	/** @var bool */
	private $cancel_lock_busy = false;
	/** @var bool */
	private $cancel_meta_writable = true;

	private function fake_cancel_lock(): void {
		$this->previous_cancel_db = $GLOBALS['wpdb'] ?? null;
		$this->cancel_db_installed = true;
		$this->cancel_locks        = [];
		$db                       = Mockery::mock( '\wpdb' );
		$db->dbname               = 'test';
		$db->prefix               = 'wp_';
		$db->last_error           = '';
		$db->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( string $sql, string $name ): string {
				return sprintf( $sql, $name, 0 );
			}
		);
		$db->shouldReceive( 'get_var' )->andReturnUsing(
			function ( string $sql ): string {
				if ( 1 === preg_match( '/^SELECT GET_LOCK\((\w+), 0\)$/', $sql, $matches ) ) {
					if ( $this->cancel_lock_busy || in_array( $matches[1], $this->cancel_locks, true ) ) {
						return '0';
					}
					$this->cancel_locks[] = $matches[1];
					return '1';
				}

				return 1 === preg_match( '/^SELECT IS_USED_LOCK\((\w+)\) = CONNECTION_ID\(\)$/', $sql, $matches ) && in_array( $matches[1], $this->cancel_locks, true ) ? '1' : '0';
			}
		);
		$db->shouldReceive( 'query' )->andReturnUsing(
			function ( string $sql ): int {
				if ( 1 !== preg_match( '/^SELECT RELEASE_LOCK\((\w+)\)$/', $sql, $matches ) ) {
					return 0;
				}
				$this->cancel_locks = array_diff( $this->cancel_locks, [ $matches[1] ] );
				return 1;
			}
		);
		$GLOBALS['wpdb'] = $db;
	}

	private function restore_cancel_db(): void {
		if ( $this->cancel_db_installed ) {
			$GLOBALS['wpdb'] = $this->previous_cancel_db;
		}
	}

	private function fake_cancel_meta( MockInterface $order, int $id ): void {
		$loaded = [];
		$order->shouldReceive( 'read_meta_data' )->with( true )->andReturnUsing(
			function () use ( &$loaded, $id ): void {
				$loaded = $this->saved_cancel_meta[ $id ] ?? [];
			}
		);
		$order->shouldReceive( 'get_meta' )->with( Mockery::type( 'string' ), true, 'edit' )->andReturnUsing(
			static function ( string $key ) use ( &$loaded ): string {
				return $loaded[ $key ] ?? '';
			}
		);
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			static function ( string $key, string $value ) use ( &$loaded ): void {
				$loaded[ $key ] = $value;
			}
		);
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing(
			static function ( string $key ) use ( &$loaded ): void {
				unset( $loaded[ $key ] );
			}
		);
		$order->shouldReceive( 'save_meta_data' )->andReturnUsing(
			function () use ( &$loaded, $id ): void {
				if ( $this->cancel_meta_writable ) {
					$this->saved_cancel_meta[ $id ] = $loaded;
				}
			}
		);
	}
}
