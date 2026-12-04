<?php
/**
 * The stock rules of a marketplace with no archive.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Ledger\Item_Result;
use Woodev\Framework\Marketplace\Sync\Archiveless_Stock_Rules;

/**
 * {@see Scripted_Stock_Pusher} as the rules of a marketplace that has no archive: the same verdicts, and `archive()` records the
 * call and answers `true`.
 */
final class Archiveless_Scripted_Rules implements Archiveless_Stock_Rules {
	/**
	 * The marketplace double.
	 *
	 * @var Scripted_Stock_Pusher
	 */
	private $market;

	/**
	 * Wraps the double.
	 *
	 * @param Scripted_Stock_Pusher $market The marketplace double.
	 */
	public function __construct( Scripted_Stock_Pusher $market ) {
		$this->market = $market;
	}

	/**
	 * Tells what a refused line means.
	 *
	 * @param Item_Result $answer The answer.
	 * @return string
	 */
	public function verdict( Item_Result $answer ): string {
		return $this->market->verdict( $answer );
	}

	/**
	 * Asked about a removed product's cards.
	 *
	 * @param Account                                            $account Account.
	 * @param \Woodev\Framework\Marketplace\Links\Product_Link[] $links   Links.
	 * @return bool
	 */
	public function archive( Account $account, array $links ): bool {
		return $this->market->archive( $account, $links );
	}
}
