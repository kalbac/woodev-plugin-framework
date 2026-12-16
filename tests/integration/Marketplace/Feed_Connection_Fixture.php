<?php
/**
 * Test double for PHP's connection status after writing an XML response.
 *
 * @package Woodev\Tests\Integration
 */

namespace Woodev\Tests\Integration\Marketplace;

final class Feed_Connection_Fixture {
	public static ?int $status = null;
}

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Tests\Integration\Marketplace\Feed_Connection_Fixture;

function connection_status(): int {
	return Feed_Connection_Fixture::$status ?? \connection_status();
}
