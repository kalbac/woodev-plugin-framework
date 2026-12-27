<?php
/**
 * A cancellation that takes no reason, scripted.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Support;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Order\Reasonless_Canceller;

/**
 * {@see Fake_Order_Canceller} for a marketplace that gives no reasons.
 */
final class Fake_Reasonless_Canceller extends Fake_Order_Canceller implements Reasonless_Canceller {
	/** @var \Throwable|null The first cancellation's failure. */
	public $failure;

	/** @var callable|null Runs after the sender records the attempt. */
	public $on_cancel;

	/** @var callable|null Runs when the existing refresh is queued. */
	public $on_refresh;

	/**
	 * Cancels.
	 *
	 * @param Account $account        Account.
	 * @param string  $posting_number Posting.
	 * @param int     $reason_id      Reason.
	 * @param string  $message        Message.
	 * @return array{title:string}
	 */
	public function cancel( Account $account, string $posting_number, int $reason_id, string $message ): array {
		$this->cancelled[] = [ $account->id(), $posting_number, $reason_id, $message ];

		if ( null !== $this->on_cancel ) {
			( $this->on_cancel )();
		}

		if ( null !== $this->failure ) {
			$failure       = $this->failure;
			$this->failure = null;
			throw $failure;
		}

		return [ 'title' => '' ];
	}

	public function queue_refresh( Account $account, string $posting_number ): void {
		parent::queue_refresh( $account, $posting_number );

		if ( null !== $this->on_refresh ) {
			( $this->on_refresh )();
		}
	}

	/**
	 * @return string
	 */
	public function cancel_warning(): string {
		return 'За отмену по вине продавца начисляется штраф.';
	}
}
