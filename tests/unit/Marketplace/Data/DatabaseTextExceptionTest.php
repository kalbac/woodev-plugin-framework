<?php
/**
 * Which exception may carry the database's own text (#2113).
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Data;

use Woodev\Tests\Unit\TestCase;

/**
 * Merchant screens print the text of a failure unless it is a {@see \Woodev\Framework\Marketplace\Data\Persistence_Exception},
 * so a plain exception never quotes `$wpdb->last_error`.
 *
 * @coversNothing
 */
final class DatabaseTextExceptionTest extends TestCase {
	/**
	 * No marketplace class throws a plain RuntimeException that quotes the database.
	 *
	 * @return void
	 */
	public function test_no_plain_runtime_exception_quotes_the_database(): void {
		$root  = dirname( __DIR__, 4 ) . '/woodev/marketplace';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$found = [];

		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}

			if ( 1 === preg_match( '/new \\\\RuntimeException\([^;]*last_error/', (string) file_get_contents( $file->getPathname() ) ) ) {
				$found[] = substr( $file->getPathname(), strlen( $root ) + 1 );
			}
		}

		$this->assertSame( [], $found );
	}
}
