<?php
/**
 * Tracks normalized import reports independently of their result rows.
 *
 * @package Woodev\Framework\Marketplace\Jobs
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Data\Persistence_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps one ordered report observation per account and signals a new terminal success.
 *
 * @internal
 * @since 2.1.63
 */
final class Import_Report_Observations {
	private \wpdb $db;

	private string $table;

	private Export_Scheduler $scheduler;

	/**
	 * Connects the observation cursor to the usual import-results signal.
	 *
	 * @since 2.1.63
	 * @param \wpdb            $db        Database.
	 * @param string           $table     Accounts table.
	 * @param Export_Scheduler $scheduler Import scheduler.
	 */
	public function __construct( \wpdb $db, string $table, Export_Scheduler $scheduler ) {
		$this->db        = $db;
		$this->table     = $table;
		$this->scheduler = $scheduler;
	}

	/**
	 * Records the newest observation; a terminal state is final for that report.
	 *
	 * The adapter supplies the verified identity and a positive order that is stable for the same
	 * report and strictly increases for distinct reports in this account. Submit the observations
	 * after storing their rows, even if the rows did not change.
	 *
	 * @since 2.1.63
	 * @param int    $account_id Account id.
	 * @param string $report_id  Exact normalized report id, up to 191 bytes.
	 * @param int    $order      Report order, independent of when it was observed.
	 * @param string $state      Normalized state: processing, success or error.
	 * @return bool Whether this is the current successful report, including on retry.
	 */
	public function observe( int $account_id, string $report_id, int $order, string $state ): bool {
		if ( $account_id < 1 || '' === $report_id || strlen( $report_id ) > 191 || $order < 1 || ! in_array( $state, [ 'processing', 'success', 'error' ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid import report observation.' );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own table and live cursor.
		$changed = $this->db->query(
			$this->db->prepare(
				"UPDATE %i SET import_report_id = %s, import_report_order = %d, import_report_state = %s
				WHERE account_id = %d AND (
					(import_report_order < %d AND import_report_id <> %s)
					OR (import_report_order = %d AND import_report_id = %s AND import_report_state = 'processing' AND %s <> 'processing')
				)",
				$this->table,
				$report_id,
				$order,
				$state,
				$account_id,
				$order,
				$report_id,
				$order,
				$report_id,
				$state
			)
		);
		if ( false === $changed ) {
			throw new Persistence_Exception( 'Could not store the import report observation.' );
		}
		if ( 'success' !== $state ) {
			return false;
		}

		$current = $this->db->get_var(
			$this->db->prepare(
				"SELECT account_id FROM %i WHERE account_id = %d AND import_report_id = %s AND import_report_order = %d AND import_report_state = 'success'",
				$this->table,
				$account_id,
				$report_id,
				$order
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the import report observation.' );
		}
		if ( null === $current ) {
			return false;
		}
		if ( 1 === $changed ) {
			do_action( $this->scheduler->results_arrived_hook(), $account_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Built by Job_Names.
		}
		return true;
	}
}
