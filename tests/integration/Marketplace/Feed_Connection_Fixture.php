<?php
/**
 * Simulates a SAPI for the fixtures that dispatch REST requests inside PHPUnit.
 *
 * @package Woodev\Tests\Integration
 */

namespace Woodev\Tests\Integration\Marketplace;

final class Feed_Connection_Fixture {
	public static ?int $status = null;

	public static bool $capturing = false;

	public static array $headers = [];

	public static function capture( string $method, array $headers, callable $serve ): string {
		$before = $_SERVER['REQUEST_METHOD'] ?? null;
		$code   = http_response_code( 200 );
		$_SERVER['REQUEST_METHOD'] = $method;
		self::$capturing = true;
		foreach ( $headers as $name => $value ) {
			self::$headers[] = "$name: $value";
		}
		ob_start();
		try {
			$serve();
			return ob_get_contents();
		} finally {
			ob_end_clean();
			self::$capturing = false;
			self::$headers = [];
			http_response_code( $code ?: 200 );
			if ( null === $before ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $before;
			}
		}
	}
}

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Tests\Integration\Marketplace\Feed_Connection_Fixture;

function connection_status(): int {
	return Feed_Connection_Fixture::$status ?? \connection_status();
}

function ob_get_status( bool $full_status = false ): array {
	return Feed_Connection_Fixture::$capturing ? [] : \ob_get_status( $full_status );
}

function headers_sent(): bool {
	return ! Feed_Connection_Fixture::$capturing && \headers_sent();
}

function headers_list(): array {
	return Feed_Connection_Fixture::$capturing ? Feed_Connection_Fixture::$headers : \headers_list();
}
