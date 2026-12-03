<?php
/**
 * Asking a marketplace which parts of an account's access are open, and keeping the answer.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Parts;
use Woodev\Framework\Marketplace\Account\Part_State;
use Woodev\Framework\Marketplace\Admin\Diagnostics\Report_Redactor;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;

defined( 'ABSPATH' ) || exit;

/**
 * The one way the parts of an account are learned: «Проверить подключение», the tool «Проверить доступ» and the daily job all
 * come here. The adapter reads ({@see Account_Parts}), secrets are taken out of the marketplace's sentences, and the states are
 * stored only while the account still has the credentials that were asked with.
 *
 * @since 2.1.36
 */
final class Part_Check {
	/**
	 * Accounts.
	 *
	 * @var Wpdb_Account_Store
	 */
	private $accounts;

	/**
	 * The adapter.
	 *
	 * @var Marketplace_Adapter
	 */
	private $adapter;

	/**
	 * Clock returning a Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Creates the check.
	 *
	 * @since 2.1.36
	 *
	 * @param Wpdb_Account_Store  $accounts Accounts.
	 * @param Marketplace_Adapter $adapter  The adapter.
	 * @param callable|null       $clock    `function (): int`; the system clock when null.
	 */
	public function __construct( Wpdb_Account_Store $accounts, Marketplace_Adapter $adapter, ?callable $clock = null ) {
		$this->accounts = $accounts;
		$this->adapter  = $adapter;
		$this->clock    = $clock ?? 'time';
	}

	/**
	 * Asks about an account's parts and stores the answers. Nothing happens for an adapter that does not split the access.
	 *
	 * @since 2.1.36
	 *
	 * @param Account $account Account, with its credentials.
	 * @return Part_State[] The states that were read, as stored; empty when none could be.
	 * @throws \Throwable Whatever the adapter throws for a failure that is not about one part.
	 */
	public function run( Account $account ): array {
		if ( ! $this->adapter instanceof Account_Parts ) {
			return [];
		}

		$states = $this->learned( $account, $this->adapter->check_parts( $account ) );

		if ( [] === $states || ! $this->accounts->set_part_states_for_credentials( $account->id(), $account->credentials(), $states ) ) {
			return [];
		}

		return $states;
	}

	/**
	 * Stamps the answers with the time and takes the account's secrets out of the marketplace's sentences.
	 *
	 * @param Account $account Account.
	 * @param mixed[] $answers What the adapter returned.
	 * @return Part_State[]
	 */
	private function learned( Account $account, array $answers ): array {
		$now     = new \DateTimeImmutable( '@' . (int) call_user_func( $this->clock ) );
		$names   = $this->adapter->credential_fields()->secrets();
		$secrets = array_values( array_filter( array_intersect_key( $account->credentials(), array_flip( $names ) ), 'is_string' ) );
		$states  = [];

		foreach ( $answers as $answer ) {
			if ( $answer instanceof Part_State ) {
				$states[] = $answer->learned( $now, Report_Redactor::redact_text( $answer->marketplace_message(), $names, $secrets ) );
			}
		}

		return $states;
	}
}
