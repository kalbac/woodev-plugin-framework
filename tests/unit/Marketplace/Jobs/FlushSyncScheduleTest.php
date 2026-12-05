<?php
/**
 * The flush of an account right after it is saved.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Jobs;

use Brain\Monkey\Functions;
use Woodev\Tests\Unit\Marketplace\Support\Sync_Test_Case;

/**
 * Saving an account starts its recurring flush at once, once.
 */
final class FlushSyncScheduleTest extends Sync_Test_Case {
	private const HOOK = 'woodev_fake_seller_flush_sync';

	public function test_registering_listens_to_the_saved_account(): void {
		$runner = $this->flush_runner();
		$runner->register();

		$this->assertNotFalse( has_action( 'woodev_fake_seller_account_saved', [ $runner, 'ensure_schedule_for' ] ) );
	}

	public function test_a_saved_account_gets_its_flush_due_at_once_and_only_once(): void {
		$due = [];
		Functions\when( 'as_schedule_recurring_action' )->alias(
			function ( int $when, int $interval, string $hook, array $args = [], string $group = '' ) use ( &$due ): int {
				$due[] = [ $when, $interval ];

				return $this->scheduler->add( $hook, $args, 'recurring', 0, $group );
			}
		);

		$runner = $this->flush_runner();
		$before = time();
		$runner->ensure_schedule_for( (string) $this->account_id );
		$runner->ensure_schedule_for( $this->account_id );

		$this->assertCount( 1, $this->scheduler->of( self::HOOK ) );
		$this->assertSame( [ $this->account_id ], $this->scheduler->of( self::HOOK )[0]['args'] );
		$this->assertSame( 60, $due[0][1] );
		$this->assertGreaterThanOrEqual( $before, $due[0][0] );
		$this->assertLessThanOrEqual( time(), $due[0][0], 'Due now, not an interval later.' );
	}

	public function test_a_switched_off_or_unknown_account_gets_nothing(): void {
		$this->accounts()->set_enabled( $this->account_id, false );

		$this->flush_runner()->ensure_schedule_for( $this->account_id );
		$this->flush_runner()->ensure_schedule_for( 404 );

		$this->assertSame( [], $this->scheduler->of( self::HOOK ) );
	}
}
