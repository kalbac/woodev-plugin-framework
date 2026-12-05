<?php
/**
 * The scheduler double itself: the delay it records does not depend on when the second ticks.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Action_Scheduler;

/**
 * @coversNothing
 */
final class FakeActionSchedulerTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A job computes `time() + delay` and the double subtracts `time()` back; a second passing in between must not eat one second.
	 *
	 * @return void
	 */
	public function test_the_recorded_delay_survives_a_second_boundary(): void {
		$scheduler = Fake_Action_Scheduler::install();
		$when      = time() + 30;

		usleep( 1100000 );
		as_schedule_single_action( $when, 'woodev_fake_hook' );

		$this->assertSame( 30, $scheduler->actions[0]['delay'] );
	}
}
