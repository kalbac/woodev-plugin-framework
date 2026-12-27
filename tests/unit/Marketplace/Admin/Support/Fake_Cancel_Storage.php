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
	/** @var array<int,array<string,string[]>> */
	private $saved_cancel_meta = [];
	/** @var array<string,int> */
	private $cancel_locks = [];
	/** @var int */
	private $cancel_connection = 11;
	/** @var bool */
	private $cancel_lock_busy = false;
	/** @var bool */
	private $cancel_meta_writable = true;
	/** @var bool */
	private $cancel_reads_fail = false;
	/** @var bool */
	private $cancel_delete_throws = false;
	/** @var bool */
	private $cancel_release_throws = false;
	/** @var callable|null Invoked after persisting an added receipt. */
	private $after_cancel_write;

	private function fake_cancel_lock(): void {
		$this->previous_cancel_db = $GLOBALS['wpdb'] ?? null;
		$this->cancel_db_installed = true;
		$this->cancel_locks        = [];
		$db                       = Mockery::mock( '\wpdb' );
		$db->dbname               = 'test';
		$db->prefix               = 'wp_';
		$db->last_error           = '';
		$db->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( string $sql, ...$args ): string {
				return sprintf( $sql, ...$args );
			}
		);
		$db->shouldReceive( 'get_var' )->andReturnUsing(
			function ( string $sql ): string {
				if ( 1 === preg_match( '/GET_LOCK\((\w+), (\d+)\)/', $sql, $matches ) ) {
					$name  = $matches[1];
					$owned = $this->cancel_locks[ $name ] ?? 0;
					if ( 0 !== $owned ) {
						return $owned === $this->cancel_connection && 0 === strpos( $sql, 'SELECT GET_LOCK' ) ? '1' : '';
					}
					if ( $this->cancel_lock_busy ) {
						return '';
					}
					$this->cancel_locks[ $name ] = $this->cancel_connection;
					return 0 === strpos( $sql, 'SELECT GET_LOCK' ) ? '1' : (string) $this->cancel_connection;
				}

				$this->assertSame( 1, preg_match( '/^SELECT IS_USED_LOCK\((\w+)\) = CONNECTION_ID\(\) AND \((\d+) = 0 OR CONNECTION_ID\(\) = \d+\)$/', $sql, $matches ) );
				$owner = (int) $matches[2];
				return ( $this->cancel_locks[ $matches[1] ] ?? 0 ) === $this->cancel_connection && ( 0 === $owner || $owner === $this->cancel_connection ) ? '1' : '0';
			}
		);
		$db->shouldReceive( 'query' )->andReturnUsing(
			function ( string $sql ): int {
				$this->assertSame( 1, preg_match( '/^SELECT IF\(CONNECTION_ID\(\) = (\d+), RELEASE_LOCK\((\w+)\), NULL\)$/', $sql, $matches ) );
				if ( (int) $matches[1] !== $this->cancel_connection ) {
					return 0;
				}
				if ( $this->cancel_release_throws ) {
					throw new \RuntimeException( 'fixture lock release failed' );
				}
				unset( $this->cancel_locks[ $matches[2] ] );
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
		$loaded  = [];
		$added   = [];
		$deleted = [];
		$order->shouldReceive( 'read_meta_data' )->with( true )->andReturnUsing(
			function () use ( &$loaded, &$added, &$deleted, $id ): void {
				$GLOBALS['wpdb']->last_error = $this->cancel_reads_fail ? 'fixture meta read failed' : '';
				$loaded                       = $this->saved_cancel_meta[ $id ] ?? [];
				$added                        = [];
				$deleted                      = [];
			}
		);
		$order->shouldReceive( 'get_meta' )->with( Mockery::type( 'string' ), false, 'edit' )->andReturnUsing(
			static function ( string $key ) use ( &$loaded ): array {
				return array_map( static fn( string $value ): object => (object) [ 'value' => $value ], $loaded[ $key ] ?? [] );
			}
		);
		$order->shouldReceive( 'add_meta_data' )->andReturnUsing(
			static function ( string $key, string $value ) use ( &$added ): void {
				$added[ $key ][] = $value;
			}
		);
		$order->shouldReceive( 'delete_meta_data_value' )->andReturnUsing(
			static function ( string $key, string $value ) use ( &$deleted ): void {
				$deleted[ $key ][] = $value;
			}
		);
		$order->shouldReceive( 'save_meta_data' )->andReturnUsing(
			function () use ( &$added, &$deleted, $id ): void {
				if ( ! $this->cancel_meta_writable ) {
					return;
				}
				foreach ( $deleted as $key => $values ) {
					if ( $this->cancel_delete_throws ) {
						throw new \RuntimeException( 'fixture meta delete failed' );
					}
					$this->saved_cancel_meta[ $id ][ $key ] = array_values( array_diff( $this->saved_cancel_meta[ $id ][ $key ], $values ) );
				}
				foreach ( $added as $key => $values ) {
					$this->saved_cancel_meta[ $id ][ $key ] = array_merge( $this->saved_cancel_meta[ $id ][ $key ] ?? [], $values );
					if ( null !== $this->after_cancel_write ) {
						( $this->after_cancel_write )( $id, $key );
					}
				}
			}
		);
	}
}
