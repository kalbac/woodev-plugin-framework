<?php
/**
 * The bounds of one question about an account's parts.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Account;

defined( 'ABSPATH' ) || exit;

/**
 * What one {@see Account_Parts::check_parts()} may spend: a number of remote requests and a time. The framework counts them at
 * the WordPress HTTP API and bounds each request's timeout; the adapter counts nothing. A part the adapter
 * leaves unread for a passing cause (a timeout, a throttle, a 5xx) it reports with {@see self::retry_later()}, so the question
 * is asked again on the retry ladder instead of a day later, and not before the marketplace's own wait is over.
 *
 * @since 2.1.38
 */
final class Part_Request {
	public const MAX_CALLS = 8;
	public const SECONDS   = 20;

	/**
	 * Clock: `function (): int`.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Requests still allowed.
	 *
	 * @var int
	 */
	private $calls_left;

	/**
	 * Unix time after which no request starts.
	 *
	 * @var int
	 */
	private $deadline;

	/**
	 * The longest wait the adapter asked for, or null when every part was read.
	 *
	 * @var int|null
	 */
	private $retry_after;

	/**
	 * Whether a request was refused.
	 *
	 * @var bool
	 */
	private $spent = false;

	/**
	 * Starts the bounds of one question.
	 *
	 * @since 2.1.38
	 *
	 * @param callable $clock   `function (): int`.
	 * @param int      $calls   Remote requests allowed.
	 * @param int      $seconds Seconds the question may take.
	 */
	public function __construct( callable $clock, int $calls = self::MAX_CALLS, int $seconds = self::SECONDS ) {
		$this->clock      = $clock;
		$this->calls_left = $calls;
		$this->deadline   = (int) call_user_func( $clock ) + $seconds;
	}

	/**
	 * Spends one remote request. Called by the framework for every request the question sends, not by the adapter.
	 *
	 * @since 2.1.38
	 *
	 * @return int Seconds the request may take.
	 * @throws Part_Request_Spent When the requests or the time are used up: send nothing.
	 */
	public function take(): int {
		$seconds = $this->deadline - (int) call_user_func( $this->clock );

		if ( $this->calls_left < 1 || $seconds < 1 ) {
			$this->spent = true;
			throw new Part_Request_Spent( 'The access check used its requests or its time.' );
		}

		--$this->calls_left;

		return $seconds;
	}

	/**
	 * Tells whether the question wanted more than it may spend.
	 *
	 * @since 2.1.38
	 *
	 * @return bool
	 */
	public function is_spent(): bool {
		return $this->spent;
	}

	/**
	 * Says a part was left unread for a passing cause.
	 *
	 * @since 2.1.38
	 *
	 * @param int $seconds Seconds the marketplace asked to wait; 0 when it named none.
	 * @return void
	 */
	public function retry_later( int $seconds = 0 ): void {
		$this->retry_after = max( (int) $this->retry_after, $seconds );
	}

	/**
	 * Returns the wait the adapter asked for.
	 *
	 * @since 2.1.38
	 *
	 * @return int|null Null when nothing was left unread; 0 when the marketplace named no wait.
	 */
	public function retry_after(): ?int {
		return $this->retry_after;
	}
}
