<?php
/**
 * The later try of a stock record a refused read of the links lost.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Sync\Stock_Intents;

defined( 'ABSPATH' ) || exit;

/**
 * `woodev_{plugin id}_retry_stock( product_id, removal )`: records what the links of a product should say now
 * ({@see Stock_Intents::record_again()}). A WooCommerce hook runs inside a checkout or a product save and cannot fail, and
 * nothing else would remember the change it lost, so it is queued here. Nothing is sent: the flush does that. Like the hooks,
 * the job takes no job gate.
 *
 * A try that fails is repeated on the ladder of {@see Backoff} and given up after five attempts with a log line. One waiting
 * try of a product, whatever its attempt, covers every later loss of the same kind: a product never has two chains waiting.
 *
 * @since 2.1.31
 */
final class Retry_Stock_Runner {
	public const JOB          = 'retry_stock';
	public const MAX_ATTEMPTS = 5;

	/**
	 * Job names of the plugin.
	 *
	 * @var Job_Names
	 */
	private $names;

	/**
	 * Stock intents.
	 *
	 * @var Stock_Intents
	 */
	private $stock;

	/**
	 * Writes a line to the error log: `function ( string $line ): void`.
	 *
	 * @var callable
	 */
	private $log_error;

	/**
	 * Price jobs, for a marketplace that takes prices.
	 *
	 * @var Price_Scheduler|null
	 */
	private $prices;

	/**
	 * Creates the runner.
	 *
	 * @since 2.1.31
	 *
	 * @param Job_Names            $names     Job names of the plugin.
	 * @param Stock_Intents        $stock     Stock intents.
	 * @param callable             $log_error `function ( string $line ): void`.
	 * @param Price_Scheduler|null $prices    Price jobs; null for a marketplace without a price pusher.
	 */
	public function __construct( Job_Names $names, Stock_Intents $stock, callable $log_error, ?Price_Scheduler $prices = null ) {
		$this->names     = $names;
		$this->stock     = $stock;
		$this->log_error = $log_error;
		$this->prices    = $prices;
	}

	/**
	 * Hooks the job and takes the lost reads of the recorder's hooks.
	 *
	 * @since 2.1.31
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( $this->names->hook( self::JOB ), [ $this, 'run' ], 10, 3 );
		$this->stock->retry_unread_with( [ $this, 'defer' ] );
	}

	/**
	 * Takes a stock hook whose links could not be read. Never throws: the hook is in the middle of someone's request.
	 *
	 * @since 2.1.31
	 *
	 * @param int        $product_id Product or variation id.
	 * @param bool       $removal    Whether the hook was the product's removal.
	 * @param \Throwable $failure    What the read threw.
	 * @return void
	 */
	public function defer( int $product_id, bool $removal, \Throwable $failure ): void {
		$this->log( 'retry_stock: the stock of product ' . $product_id . ' was not recorded: ' . $failure->getMessage() );
		$this->queue_try( $product_id, $removal, 0 );
	}

	/**
	 * Takes the first send of a fresh link that could not be recorded: the stock goes through this job, the price through the
	 * account's recompute. Linking again would not repeat it, the product being linked already. Never throws.
	 *
	 * @since 2.1.31
	 *
	 * @param int        $account_id Account id.
	 * @param int        $product_id Product or variation id.
	 * @param bool       $send_price Whether the price was to be sent too.
	 * @param \Throwable $failure    What the read threw.
	 * @return void
	 */
	public function defer_first_send( int $account_id, int $product_id, bool $send_price, \Throwable $failure ): void {
		$this->log( 'retry_stock: account ' . $account_id . ', product ' . $product_id . ': the first send of the new link was not recorded: ' . $failure->getMessage() );
		$this->queue_try( $product_id, false, 0 );

		if ( ! $send_price || null === $this->prices ) {
			return;
		}

		try {
			$this->prices->queue_recompute( $account_id );
		} catch ( \Throwable $e ) {
			$this->log( 'retry_stock: the price recompute of account ' . $account_id . ' was not queued: ' . $e->getMessage() );
		}
	}

	/**
	 * Runs the job.
	 *
	 * @since 2.1.31
	 *
	 * @param mixed $product_id Product or variation id.
	 * @param mixed $removal    Whether the lost hook was the product's removal.
	 * @param mixed $attempt    Failed attempts of the job so far.
	 * @return void
	 */
	public function run( $product_id = 0, $removal = 0, $attempt = 0 ): void {
		$product_id = (int) $product_id;
		$removal    = (bool) $removal;

		try {
			$this->stock->record_again( $product_id, $removal );
		} catch ( \Throwable $e ) {
			$this->retry( $product_id, $removal, (int) $attempt + 1, $e );
		}
	}

	/**
	 * Queues a try of a product, unless one of the same kind already waits. A refusal of Action Scheduler is logged.
	 *
	 * @param int  $product_id Product or variation id.
	 * @param bool $removal    Whether the lost hook was the product's removal.
	 * @param int  $failed     Failed attempts so far; 0 for a hook that has just lost its read.
	 * @return void
	 */
	private function queue_try( int $product_id, bool $removal, int $failed ): void {
		try {
			if ( ! $this->is_waiting( $product_id, $removal ) ) {
				$this->schedule( self::arguments( $product_id, $removal, $failed ), Backoff::seconds_after( $failed + 1 ) );
			}
		} catch ( \Throwable $e ) {
			$this->log( 'retry_stock: product ' . $product_id . ' was not queued: ' . $e->getMessage() );
		}
	}

	/**
	 * Queues a failed try again, or gives up after the last attempt.
	 *
	 * @param int        $product_id Product or variation id.
	 * @param bool       $removal    Whether the lost hook was the product's removal.
	 * @param int        $failed     Failed attempts, this one included.
	 * @param \Throwable $error      What failed.
	 * @return void
	 */
	private function retry( int $product_id, bool $removal, int $failed, \Throwable $error ): void {
		$this->log( 'retry_stock: product ' . $product_id . ' (attempt ' . $failed . '): ' . get_class( $error ) . ': ' . $error->getMessage() );

		if ( $failed >= self::MAX_ATTEMPTS ) {
			$this->log( 'retry_stock: product ' . $product_id . ' was given up; its next stock change or «Отправить остатки» records it.' );

			return;
		}

		$this->queue_try( $product_id, $removal, $failed );
	}

	/**
	 * Tells whether a try of this product and kind waits to start, at any attempt. Action Scheduler matches arguments exactly, so
	 * each attempt is asked for.
	 *
	 * @param int  $product_id Product or variation id.
	 * @param bool $removal    Whether the lost hook was the product's removal.
	 * @return bool
	 */
	private function is_waiting( int $product_id, bool $removal ): bool {
		for ( $failed = 0; $failed < self::MAX_ATTEMPTS; $failed++ ) {
			$pending = as_get_scheduled_actions(
				[
					'hook'     => $this->names->hook( self::JOB ),
					'args'     => self::arguments( $product_id, $removal, $failed ),
					'group'    => $this->names->group(),
					'status'   => 'pending',
					'per_page' => 1,
				],
				'ids'
			);

			if ( [] !== (array) $pending ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Builds the arguments of a try.
	 *
	 * @param int  $product_id Product or variation id.
	 * @param bool $removal    Whether the lost hook was the product's removal.
	 * @param int  $failed     Failed attempts so far.
	 * @return int[]
	 */
	private static function arguments( int $product_id, bool $removal, int $failed ): array {
		return $failed > 0 ? [ $product_id, (int) $removal, $failed ] : [ $product_id, (int) $removal ];
	}

	/**
	 * Schedules one try.
	 *
	 * @param int[] $args  Arguments of the action.
	 * @param int   $delay Seconds to wait.
	 * @return void
	 * @throws \RuntimeException When Action Scheduler refuses the action.
	 */
	private function schedule( array $args, int $delay ): void {
		if ( 0 === as_schedule_single_action( time() + $delay, $this->names->hook( self::JOB ), $args, $this->names->group() ) ) {
			throw new \RuntimeException( 'Action Scheduler did not queue the stock retry.' );
		}
	}

	/**
	 * Writes a line to the error log.
	 *
	 * @param string $line Line.
	 * @return void
	 */
	private function log( string $line ): void {
		call_user_func( $this->log_error, $line );
	}
}
