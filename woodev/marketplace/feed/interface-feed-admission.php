<?php

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;

/**
 * Optional, account-scoped decision before a new offer enters the local feed.
 *
 * @since 2.1.67
 */
interface Feed_Admission extends Local_Feed_Publication {
	/**
	 * Decides from the selected account's state. Called by previews and jobs, so
	 * this must have no side effects and make no marketplace requests.
	 *
	 * @since 2.1.67
	 *
	 * @param Account $account Current account.
	 * @return string|null A non-empty plain-text merchant refusal, or null to admit.
	 */
	public function feed_admission_refusal( Account $account ): ?string;
}
