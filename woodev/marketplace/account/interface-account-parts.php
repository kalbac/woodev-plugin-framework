<?php
/**
 * A marketplace that splits a seller's access into parts.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: the adapter of a marketplace whose tariff, subscription or seller status closes some parts of its API implements it.
 * The framework asks on «Проверить подключение», on the tool «Проверить доступ» and once a day, stores the answers, skips the
 * jobs of a refused part and shows the reason where the part is worked with. An adapter without the interface behaves as if every
 * part were open.
 *
 * @since 2.1.36
 */
interface Account_Parts {
	/**
	 * Reads how the marketplace stands on each part of an account, with **read** requests the plugin makes anyway — never with a
	 * write made to probe.
	 *
	 * The question is bounded: ask `$request` before every remote request ({@see Part_Request::take()}) and send nothing when it
	 * refuses. A part the plugin could not read this time (a timeout, a throttle, a 5xx) is left out of the answer, so the stored
	 * state stays, and reported with {@see Part_Request::retry_later()}. A refusal of one method is the answer for its part, not
	 * an error. A failure that is not about one part (the keys are not accepted, the whole marketplace is down or throttles) is
	 * thrown, and the adapter's error classifier judges it as it judges any other failure.
	 *
	 * @since 2.1.36
	 *
	 * @param Account      $account Account, with its credentials.
	 * @param Part_Request $request What this question may spend.
	 * @return Part_State[] One state per part that could be read.
	 */
	public function check_parts( Account $account, Part_Request $request ): array;
}
