<?php
/**
 * The lock of an account's articles on two real database connections.
 *
 * @package Woodev\Tests\Integration\Marketplace
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Marketplace\Data\Article_Lock;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Tests\Integration\TestCase;

/**
 * @covers \Woodev\Framework\Marketplace\Data\Article_Lock
 */
class ArticleLockTest extends TestCase {

	/**
	 * While one connection works on an account's articles another is refused after its wait and runs nothing; another account is
	 * free, and so is this one once the work is done.
	 *
	 * @return void
	 */
	public function test_one_connection_at_a_time_changes_an_accounts_articles(): void {
		$first  = $this->lock();
		$second = $this->lock();
		$ran    = [];

		$first->run(
			7,
			function () use ( $second, &$ran ): void {
				$ran[] = $second->run( 8, static fn(): string => 'another account' );

				try {
					$second->run(
						7,
						static function () use ( &$ran ): void {
							$ran[] = 'the held account';
						}
					);
					$this->fail( 'A held lock must refuse.' );
				} catch ( Persistence_Exception $e ) {
					$ran[] = 'refused';
				}
			}
		);
		$ran[] = $second->run( 7, static fn(): string => 'released' );

		$this->assertSame( [ 'another account', 'refused', 'released' ], $ran );
	}

	/**
	 * Builds the lock on a connection of its own.
	 *
	 * @return Article_Lock
	 */
	private function lock(): Article_Lock {
		return new Article_Lock( new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ), 'woodev_article_lock_test' );
	}
}
