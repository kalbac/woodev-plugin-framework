<?php
/**
 * Admission to the price queue after a verified discrepancy on a served offer.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Stock\Sync_State_Store;
use Woodev\Framework\Marketplace\Sync\Price_Context;

defined( 'ABSPATH' ) || exit;

/**
 * Opt-in price reconciliation for a tracked file. The adapter verifies the report and price read-back.
 *
 * @since 2.1.63
 * @phpstan-type Price_Target array{account_id:int,link_id:int,offer_id:string,report_id:string,report_order:int,item_id:int,version:int,first_served_at:int,card_id:string,revision:int,payload:array<string,string|null>}
 */
final class Feed_Price_Reconciliation {
	private \wpdb $db;

	private Schema $schema;

	private Wpdb_Account_Store $accounts;

	private Wpdb_Link_Store $links;

	private Price_Context $contexts;

	private Feed_Publication $publication;

	private string $card_id_name;

	/**
	 * Connects to the existing export, calculation and price queue state.
	 *
	 * @internal
	 * @since 2.1.63
	 * @param \wpdb              $db           Database.
	 * @param Schema             $schema       Account, link, feed and queue table names.
	 * @param Wpdb_Account_Store $accounts     Account settings.
	 * @param Wpdb_Link_Store    $links        Link settings.
	 * @param Price_Context      $contexts     The shared price calculation.
	 * @param Feed_Publication   $publication  Current feed exposure.
	 * @param string             $card_id_name Remote card identifier name.
	 */
	public function __construct( \wpdb $db, Schema $schema, Wpdb_Account_Store $accounts, Wpdb_Link_Store $links, Price_Context $contexts, Feed_Publication $publication, string $card_id_name ) {
		$this->db           = $db;
		$this->schema       = $schema;
		$this->accounts     = $accounts;
		$this->links        = $links;
		$this->contexts     = $contexts;
		$this->publication  = $publication;
		$this->card_id_name = $card_id_name;
	}

	/**
	 * Captures a currently settled computed price before the adapter reads the remote price.
	 *
	 * Correlate the remote report row with this exact offer, card and first-served time before using
	 * the target. A null result leaves any ordinary or corrective send to the existing queue.
	 *
	 * @since 2.1.63
	 * @param int    $account_id   Account id.
	 * @param int    $link_id      Link id.
	 * @param string $offer_id     Exact id of this offer in the file.
	 * @param string $report_id    Normalized id of the current successful report.
	 * @param int    $report_order Stable order of that report.
	 * @return Price_Target|null The target and its revision, or null when it cannot be reconciled.
	 */
	public function target( int $account_id, int $link_id, string $offer_id, string $report_id, int $report_order ): ?array {
		$exposure = $this->publication->version_exposure( $account_id, $offer_id );
		if ( null === $exposure ) {
			return null;
		}
		$key = [
			'account_id'      => $account_id,
			'link_id'         => $link_id,
			'offer_id'        => $offer_id,
			'report_id'       => $report_id,
			'report_order'    => $report_order,
			'item_id'         => $exposure['id'],
			'version'         => $exposure['version'],
			'first_served_at' => $exposure['first_served_at'],
		];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL prepared in matching_price().
		$row = $this->db->get_row( $this->matching_price( $key ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the price reconciliation target.' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}

		$payload = $this->canonical_payload( $account_id, $link_id );
		if ( null === $payload || self::encode_payload( $payload ) !== $row['pending_payload'] ) {
			return null;
		}
		return $key + [
			'card_id'  => (string) $row['card_id'],
			'revision' => (int) $row['pending_rev'],
			'payload'  => $payload,
		];
	}

	/**
	 * Queues the captured target after the adapter verified a discrepancy on its remote card.
	 *
	 * Pass the original target after comparison, even if a newer one can now be read. The
	 * update spends this report's cause atomically with making just this settled price due.
	 *
	 * @since 2.1.63
	 * @param Price_Target $target The original target from {@see self::target()}.
	 * @return bool True when this call queued the correction.
	 */
	public function queue( array $target ): bool {
		if ( $target['payload'] !== $this->canonical_payload( $target['account_id'], $target['link_id'] ) ) {
			return false;
		}

		// Invalidate just the confirmed payload of this idle price row. Keep its revision so
		// a normal calculation that already read the row can still write its newer intent.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL prepared in matching_price().
		$changed = $this->db->query( $this->matching_price( $target, $target ) );
		if ( false === $changed ) {
			throw new Persistence_Exception( 'Could not queue the price reconciliation.' );
		}
		return 1 === $changed;
	}

	/**
	 * Reads the same local price as an ordinary price intent, without writing one.
	 *
	 * @param int $account_id Account id.
	 * @param int $link_id    Link id.
	 * @return array<string,string|null>|null
	 */
	private function canonical_payload( int $account_id, int $link_id ): ?array {
		$account = $this->accounts->get( $account_id );
		$link    = $this->links->get( $link_id );
		if ( null === $account || null === $link || $account_id !== $link->account_id() ) {
			return null;
		}
		$product = $this->contexts->product( $link->wc_product_id() );
		if ( null === $product ) {
			return null;
		}
		try {
			$pair = $this->contexts->price_pair( $account, $product, $link );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
		return null === $pair ? null : $this->contexts->payload( $pair );
	}

	/**
	 * Reads or conditionally updates the same eligible row. The write checks the captured
	 * revision, payload and card id under the same row locks as the ordinary queue writes.
	 *
	 * @param array{account_id:int,link_id:int,offer_id:string,report_id:string,report_order:int,item_id:int,version:int} $key     Report and offer.
	 * @param Price_Target|null                                                                                           $target Captured target when writing.
	 * @return string Prepared statement.
	 */
	private function matching_price( array $key, ?array $target = null ): string {
		$prefix = $this->db->prefix;
		$args   = [
			$this->schema->table_name( 'sync_state', $prefix ),
			$this->schema->table_name( 'accounts', $prefix ),
			$this->schema->table_name( 'links', $prefix ),
			$this->schema->table_name( 'link_ids', $prefix ),
			$this->card_id_name,
			$this->schema->table_name( 'feed_items', $prefix ),
			$key['item_id'],
		];
		$sql    = null === $target ? 'SELECT s.pending_rev, s.pending_payload, r.id_value AS card_id FROM ' : 'UPDATE ';
		$sql   .= '%i AS s
			JOIN %i AS a ON a.account_id = s.account_id
			JOIN %i AS l ON l.link_id = s.link_id AND l.account_id = s.account_id
			JOIN %i AS r ON r.link_id = l.link_id AND r.account_id = l.account_id AND r.id_name = %s
			JOIN %i AS f ON f.link_id = l.link_id AND f.account_id = l.account_id AND f.id = %d';
		if ( null !== $target ) {
			$sql   .= ' SET s.sent_payload = NULL, s.price_report_order = %d, s.pending_since = UTC_TIMESTAMP()';
			$args[] = $key['report_order'];
		}
		$sql .= " WHERE s.account_id = %d AND s.link_id = %d AND s.kind = %s AND s.warehouse_id = 0
			AND a.is_enabled = 1 AND a.price_direction = %s
			AND a.import_report_id = %s AND a.import_report_order = %d AND a.import_report_state = 'success'
			AND s.price_report_order < %d
			AND l.kind = %s AND l.card_state = %s AND l.sync_price = 1 AND BINARY l.offer_id = BINARY %s
			AND f.offer_version = %d AND BINARY f.article = BINARY l.offer_id AND f.removed_at = 0 AND f.item <> ''
			AND r.id_value <> '' AND s.pending_rev > 0 AND BINARY s.sent_payload = BINARY s.pending_payload
			AND s.in_flight_rev IS NULL AND s.in_flight_payload IS NULL AND s.task_id IS NULL
			AND s.refused_payload IS NULL AND s.error_code IS NULL AND s.attempts = 0 AND s.next_attempt_at IS NULL";
		array_push(
			$args,
			$key['account_id'],
			$key['link_id'],
			Sync_State_Store::KIND_PRICE,
			Wpdb_Account_Store::PRICE_TO_MARKETPLACE,
			$key['report_id'],
			$key['report_order'],
			$key['report_order'],
			Link_Record::KIND_OFFER,
			Link_Record::STATE_CREATED,
			$key['offer_id'],
			$key['version']
		);
		if ( null !== $target ) {
			$sql .= ' AND s.pending_rev = %d AND BINARY s.pending_payload = BINARY %s AND BINARY r.id_value = BINARY %s';
			array_push( $args, $target['revision'], self::encode_payload( $target['payload'] ), $target['card_id'] );
		}
		return $this->db->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- All fragments are fixed SQL.
	}

	/**
	 * Encodes the format used by the ordinary sync state recorder.
	 *
	 * @param array<string,string|null> $payload Canonical price.
	 * @return string
	 */
	private static function encode_payload( array $payload ): string {
		return (string) json_encode( $payload ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Same format as Sync_State_Store.
	}
}
