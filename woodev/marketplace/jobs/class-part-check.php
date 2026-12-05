<?php
/**
 * Asking a marketplace which parts of an account's access are open, and keeping the answer.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Parts;
use Woodev\Framework\Marketplace\Account\Part_Request;
use Woodev\Framework\Marketplace\Account\Part_State;
use Woodev\Framework\Marketplace\Admin\Diagnostics\Report_Redactor;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;

defined( 'ABSPATH' ) || exit;

/**
 * The one way the parts of an account are learned: «Проверить подключение», the tool «Проверить доступ» and the daily job all
 * come here. The adapter reads ({@see Account_Parts}) within the bounds of a {@see Part_Request}, secrets are taken out of the
 * marketplace's sentences, and the states are stored only while the account still has the credentials that were asked with.
 *
 * A question that could not be answered holds the next one back, whoever asks it: a throttle for the wait the marketplace named,
 * a passing failure (a timeout, a 5xx, spent bounds, a part left unread) for the next step of the {@see Backoff} ladder. While
 * the hold lasts nothing is sent. The hold is stored with the account's states, so new credentials start without it.
 *
 * @since 2.1.38
 */
final class Part_Check {
	private const THROTTLE_WAIT = 60;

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
	 * @since 2.1.38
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
	 * Returns how long the question about an account's parts is still held back.
	 *
	 * @since 2.1.38
	 *
	 * @param Account $account Account, with its credentials.
	 * @return int Seconds; 0 when it may be asked now.
	 */
	public function seconds_left( Account $account ): int {
		return max( 0, $this->accounts->part_hold( $account->id(), $account->credentials() )['until'] - $this->now() );
	}

	/**
	 * Asks about an account's parts and stores the answers. Nothing happens for an adapter that does not split the access, and
	 * nothing is sent while the question is held back.
	 *
	 * @since 2.1.38
	 *
	 * @param Account $account Account, with its credentials.
	 * @return Part_State[] The states that were read, as stored; empty when none could be.
	 * @throws \Throwable Whatever the adapter throws for a failure that is not about one part.
	 */
	public function run( Account $account ): array {
		if ( ! $this->adapter instanceof Account_Parts || $this->seconds_left( $account ) > 0 ) {
			return [];
		}

		$adapter = $this->adapter;
		$request = new Part_Request( $this->clock );

		try {
			$answers = Part_Request_Guard::run(
				$request,
				static function () use ( $adapter, $account, $request ): array {
					return $adapter->check_parts( $account, $request );
				}
			);
		} catch ( \Throwable $thrown ) {
			if ( $request->is_spent() ) {
				$this->hold_after_failure( $account, 0 );
				return [];
			}

			$this->hold_after( $account, $thrown );
			throw $thrown;
		}

		if ( $request->is_spent() ) {
			$this->hold_after_failure( $account, (int) $request->retry_after() );
		} elseif ( null === $request->retry_after() ) {
			$this->release( $account );
		} else {
			$this->hold_after_failure( $account, $request->retry_after() );
		}

		return $this->store( $account, $answers );
	}

	/**
	 * Stores the answers of one question.
	 *
	 * @param Account $account Account.
	 * @param mixed[] $answers What the adapter returned.
	 * @return Part_State[]
	 */
	private function store( Account $account, array $answers ): array {
		$states = $this->learned( $account, $answers );

		if ( [] === $states || ! $this->accounts->set_part_states_for_credentials( $account->id(), $account->credentials(), $states ) ) {
			return [];
		}

		return $states;
	}

	/**
	 * Holds the next question back after a thrown refusal that a later question may not meet.
	 *
	 * @param Account    $account Account.
	 * @param \Throwable $thrown  The refusal.
	 * @return void
	 */
	private function hold_after( Account $account, \Throwable $thrown ): void {
		$error = $this->adapter->error_classifier()->classify( $thrown );

		if ( null === $error ) {
			return;
		}

		if ( $error->is( Remote_Error::THROTTLE ) ) {
			// A wait is not a failed attempt.
			$failures = $this->accounts->part_hold( $account->id(), $account->credentials() )['failures'];
			$this->hold( $account, $failures, max( 1, (int) ( $error->retry_after() ?? self::THROTTLE_WAIT ) ) );
		} elseif ( $error->is( Remote_Error::RETRY ) ) {
			$this->hold_after_failure( $account, (int) $error->retry_after() );
		}
	}

	/**
	 * Counts a failed attempt and holds the next question back for its step of the ladder, or longer when asked to.
	 *
	 * @param Account $account Account.
	 * @param int     $asked   Seconds the marketplace asked to wait; 0 when it named none.
	 * @return void
	 */
	private function hold_after_failure( Account $account, int $asked ): void {
		$failures = $this->accounts->part_hold( $account->id(), $account->credentials() )['failures'] + 1;

		$this->hold( $account, $failures, max( $asked, Backoff::seconds_after( $failures ) ) );
	}

	/**
	 * Stores a hold.
	 *
	 * @param Account $account  Account.
	 * @param int     $failures Failed attempts in a row.
	 * @param int     $seconds  Seconds the marketplace is left alone.
	 * @return void
	 */
	private function hold( Account $account, int $failures, int $seconds ): void {
		$this->accounts->set_part_hold_for_credentials( $account->id(), $account->credentials(), $failures, $this->now() + $seconds );
	}

	/**
	 * Forgets the hold of an answered question.
	 *
	 * @param Account $account Account.
	 * @return void
	 */
	private function release( Account $account ): void {
		if ( $this->accounts->part_hold( $account->id(), $account->credentials() )['until'] > 0 ) {
			$this->accounts->set_part_hold_for_credentials( $account->id(), $account->credentials(), 0, 0 );
		}
	}

	/**
	 * Returns the time.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}

	/**
	 * Stamps the answers with the time and takes the account's secrets out of the marketplace's sentences.
	 *
	 * @param Account $account Account.
	 * @param mixed[] $answers What the adapter returned.
	 * @return Part_State[]
	 */
	private function learned( Account $account, array $answers ): array {
		$now     = new \DateTimeImmutable( '@' . $this->now() );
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
