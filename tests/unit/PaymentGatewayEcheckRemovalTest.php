<?php
/**
 * Guards the removal of the eCheck leftovers from the payment gateway module.
 *
 * @package Woodev\Tests\Unit
 */

namespace Woodev\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * ADR-005 keeps no deprecated wrapper for the removed eCheck payment type (#1552).
 */
class PaymentGatewayEcheckRemovalTest extends TestCase {

	/**
	 * Neither a declaration nor a call of the two wrappers may come back.
	 *
	 * @dataProvider payment_gateway_sources
	 *
	 * @param string $path Absolute path of a payment gateway PHP file.
	 */
	public function test_source_does_not_mention_the_removed_echeck_wrappers( string $path ): void {
		$this->assertDoesNotMatchRegularExpression(
			'/\bis_echeck(_gateway)?\b/',
			(string) file_get_contents( $path )
		);
	}

	/**
	 * Every PHP file of the payment gateway module.
	 *
	 * @return array<string, array{string}>
	 */
	public function payment_gateway_sources(): array {
		$root  = dirname( __DIR__, 2 ) . '/woodev/payment-gateway';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$cases = [];

		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$cases[ substr( $file->getPathname(), strlen( $root ) + 1 ) ] = [ $file->getPathname() ];
			}
		}

		return $cases;
	}
}
