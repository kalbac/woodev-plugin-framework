<?php
/**
 * The stock and price intents of `sync_state`.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Stock;

use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Ledger\Account_Rows;
defined( 'ABSPATH' ) || exit;

/**
 * Writes the «what WooCommerce wants on the marketplace» side of a `sync_state` row (spec 3.1): the complete normalised
 * `pending_payload` and its `pending_rev`. Only the payload columns are touched; the in-flight and sent columns belong to the
 * single per-account flusher (cards W3-1 / W3-2).
 *
 * {@see self::record()} is idempotent: writing the payload a row already holds as pending changes nothing, so a retried writer
 * cannot inflate the revision. A different payload replaces the pending one and bumps the revision (collapse keeps the newest).
 *
 * @since 2.0.29
 */
final class Sync_State_Store {
	public const KIND_STOCK = 'stock';
	public const KIND_PRICE = 'price';

	/**
	 * Marks a pending payload that takes the stock away from a warehouse the product has left.
	 *
	 * @since 2.1.25
	 */
	public const VACATE_FLAG = 'vacate';

	/**
	 * The pending payload of a left warehouse.
	 *
	 * @since 2.1.25
	 */
	public const VACATE_PAYLOAD = [
		'stock'           => 0,
		self::VACATE_FLAG => true,
	];

	/**
	 * Key of a sent stock payload that marks the zero of a removed product on a marketplace with no archive
	 * ({@see \Woodev\Framework\Marketplace\Sync\Archiveless_Stock_Rules}).
	 *
	 * @since 2.1.36
	 */
	public const REMOVAL_FLAG = 'removed';

	/**
	 * The sent payload of such a pair, until a send of the shop's stock is accepted. The zero hid a removed listing and counts
	 * nothing: the readback writes no zero into the shop's stock while the mark is there.
	 *
	 * @since 2.1.36
	 */
	public const REMOVAL_PAYLOAD = [
		'stock'            => 0,
		self::REMOVAL_FLAG => true,
	];

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Full table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Clock: Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Creates the store.
	 *
	 * @since 2.0.29
	 *
	 * @param \wpdb         $db    Database.
	 * @param string        $table Full table name.
	 * @param callable|null $clock `function (): int`; the system clock when null.
	 */
	public function __construct( \wpdb $db, string $table, ?callable $clock = null ) {
		$this->db    = $db;
		$this->table = $table;
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Deletes a batch of an account's stock and price send state.
	 *
	 * @since 2.1.5
	 *
	 * @param int $account_id Account id.
	 * @param int $limit      Most rows to delete in this call.
	 * @return int Rows deleted; 0 when the account has none left.
	 */
	public function delete_account( int $account_id, int $limit ): int {
		return Account_Rows::delete( $this->db, $this->table, $account_id, $limit );
	}

	/**
	 * Records a pending payload for a pair.
	 *
	 * @since 2.0.29
	 *
	 * @param int                      $account_id   Account id.
	 * @param int                      $link_id      Link id.
	 * @param int                      $warehouse_id Warehouse (0 for price).
	 * @param string                   $kind         `KIND_STOCK` or `KIND_PRICE`.
	 * @param array<string,mixed>      $payload      Complete payload.
	 * @param array<string,mixed>|null $source  What the payload was worked out from (2.1.10): for a price, the shop's own price fields, which the
	 *                                          one-time price pull puts back exactly if the merchant saved them while it ran. It is stored beside
	 *                                          the payload and never inside it, because the sender compares payloads as a whole. A payload
	 *                                          written again with a different source is a new revision (nothing is sent: the payloads are
	 *                                          equal); null leaves the stored source alone when the payload is the same and clears it otherwise.
	 * @return bool True when the row now holds the payload as pending; false when another writer won the revision (nothing was
	 *              stored: the caller reloads its data and tries again, or reports the intent as not stored).
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function record( int $account_id, int $link_id, int $warehouse_id, string $kind, array $payload, ?array $source = null ): bool {
		$json        = (string) json_encode( $payload ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The marketplace layer calls no WordPress function.
		$source_json = null === $source ? null : (string) json_encode( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- As above.
		$key  = [
			'account_id'   => $account_id,
			'link_id'      => $link_id,
			'warehouse_id' => $warehouse_id,
			'kind'         => $kind,
		];
		$row  = $this->pending( $key );

		if ( null !== $row && $json === $row['pending_payload'] && ( null === $source_json || $source_json === $row['pending_source'] ) ) {
			return true;
		}

		$now  = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) );
		$rev  = $this->newest_rev( $account_id, $link_id, $kind ) + 1;
		$done = null === $row
			? $this->db->insert(
				$this->table,
				$key + [
					'pending_payload' => $json,
					'pending_source'  => $source_json,
					'pending_rev'     => $rev,
					'pending_since'   => $now,
				]
			)
			: $this->db->update(
				$this->table,
				[
					'pending_payload' => $json,
					'pending_source'  => $source_json,
					'pending_rev'     => $rev,
					'pending_since'   => $now,
					'attempts'        => 0, // A new value is a new try, also for a pair that had failed (spec 4.1 d).
				],
				$key + [ 'pending_rev' => (int) $row['pending_rev'] ]
			);

		if ( false === $done ) {
			$error = (string) $this->db->last_error; // The read below clears it.

			// Two writers inserting the first row at once: the loser's INSERT fails on the primary key. That is a lost write, not a
			// database fault, when the row is there now.
			if ( null === $row && null !== $this->pending( $key ) ) {
				return false;
			}

			throw new Persistence_Exception( 'The sync intent could not be stored: ' . $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		// The update is keyed on the revision this call read (spec 3.5): zero rows means another writer stored a newer revision in
		// between, so this payload is NOT pending. Saying true here would let the caller report an intent that was never stored.
		return 0 !== $done;
	}

	/**
	 * Wants zero on a warehouse the product has left, so that the marketplace stops selling it from there. Recording the warehouse's
	 * stock again ({@see self::record()}) cancels a zero not yet sent.
	 *
	 * @since 2.1.25
	 *
	 * @param int $account_id   Account id.
	 * @param int $link_id      Link id.
	 * @param int $warehouse_id The left warehouse.
	 * @return bool See {@see self::record()}.
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function record_vacate( int $account_id, int $link_id, int $warehouse_id ): bool {
		return $this->record( $account_id, $link_id, $warehouse_id, self::KIND_STOCK, self::VACATE_PAYLOAD );
	}

	/**
	 * Makes a stock pair due again although its pending value may equal the sent one: what the marketplace holds can differ from
	 * what was last accepted (a cancelled order it did not give back).
	 *
	 * Written without the account claim, unlike the flusher's writes: it only forgets the sent value and the frozen in-flight one,
	 * so a send that is on its way acknowledges nothing as sent and the pair goes out once more. It is a new reason to send, so
	 * the failure count starts again, also for a pair that had failed for good; a wait the pair is in stays.
	 *
	 * @since 2.1.28
	 *
	 * @param int $account_id   Account id.
	 * @param int $link_id      Link id.
	 * @param int $warehouse_id Warehouse.
	 * @return void
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function request_resend( int $account_id, int $link_id, int $warehouse_id ): void {
		$changed = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table.
			$this->db->prepare( 'UPDATE %i SET sent_payload = CASE WHEN sent_payload = %s THEN sent_payload ELSE NULL END, in_flight_payload = NULL, attempts = 0 WHERE account_id = %d AND link_id = %d AND warehouse_id = %d AND kind = %s', $this->table, (string) json_encode( self::REMOVAL_PAYLOAD ), $account_id, $link_id, $warehouse_id, self::KIND_STOCK ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The marketplace layer calls no WordPress function.
		);

		if ( false === $changed ) {
			throw new Persistence_Exception( 'The pair could not be made due again: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}
	}

	/**
	 * Moves a pending payload from a retired pair (another warehouse) into this pair, unless this pair already holds a pending payload
	 * that is newer: an intent recorded here after the source one is never overwritten (critic PR #53 round 2, finding 11). The
	 * order is the pending revision, not `pending_since` (one second): {@see self::record()} numbers the intents of a link across
	 * its warehouse rows, so the source replaces the destination only when its revision is the higher one, whether or not either
	 * was already sent (card #55, PR #57 critic finding 1). A zero still wanted here from when the product had left this warehouse
	 * ({@see self::record_vacate()}) is replaced whatever its revision: the warehouse is the product's again. One
	 * statement each for the insert and the conditional update, so a save in between cannot be lost. Called before the source is
	 * retired, so a death between the two leaves the payload in both places, never in none (finding 12); repeating it is a no-op.
	 *
	 * @since 2.0.29
	 *
	 * @param int                 $account_id   Account id.
	 * @param int                 $link_id      Link id.
	 * @param int                 $warehouse_id Destination warehouse.
	 * @param string              $kind         Kind.
	 * @param array<string,mixed> $payload      The source's pending payload.
	 * @param string              $since        The source's `pending_since` (UTC datetime).
	 * @param int                 $rev          The source's `pending_rev`.
	 * @return void
	 * @throws \RuntimeException When the database refuses a write.
	 */
	public function move_in( int $account_id, int $link_id, int $warehouse_id, string $kind, array $payload, string $since, int $rev ): void {
		$json     = (string) json_encode( $payload ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The marketplace layer calls no WordPress function.
		$inserted = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
			$this->db->prepare(
				'INSERT IGNORE INTO %i (account_id, link_id, warehouse_id, kind, pending_payload, pending_rev, pending_since) VALUES (%d, %d, %d, %s, %s, %d, %s)',
				$this->table,
				$account_id,
				$link_id,
				$warehouse_id,
				$kind,
				$json,
				$rev,
				$since
			)
		);

		$updated = 1 === $inserted ? 0 : $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
			$this->db->prepare(
				'UPDATE %i SET pending_payload = %s, pending_rev = CASE WHEN pending_rev + 1 > %d THEN pending_rev + 1 ELSE %d END, pending_since = %s, attempts = 0 WHERE account_id = %d AND link_id = %d AND warehouse_id = %d AND kind = %s AND (pending_payload IS NULL OR pending_rev < %d OR pending_payload = %s)',
				$this->table,
				$json,
				$rev,
				$rev,
				$since,
				$account_id,
				$link_id,
				$warehouse_id,
				$kind,
				$rev,
				(string) json_encode( self::VACATE_PAYLOAD ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- As above.
			)
		);

		if ( false === $inserted || false === $updated ) {
			throw new Persistence_Exception( 'The moved sync intent could not be stored: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}
	}

	/**
	 * Reads the pending payload of a pair.
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id   Account id.
	 * @param int    $link_id      Link id.
	 * @param int    $warehouse_id Warehouse (0 for price).
	 * @param string $kind         Kind.
	 * @return array{payload:array<string,mixed>,rev:int}|null
	 */
	public function pending_of( int $account_id, int $link_id, int $warehouse_id, string $kind ): ?array {
		$row = $this->pending(
			[
				'account_id'   => $account_id,
				'link_id'      => $link_id,
				'warehouse_id' => $warehouse_id,
				'kind'         => $kind,
			]
		);

		if ( null === $row ) {
			return null;
		}

		$payload = json_decode( (string) $row['pending_payload'], true );

		return [
			'payload' => is_array( $payload ) ? $payload : [],
			'rev'     => (int) $row['pending_rev'],
		];
	}

	/**
	 * Tells whether recording this price would send nothing: it is the one a price task refused for good (a refusal, a quarantine or
	 * a second expiry) and no newer upload of the link is awaited. A price sent now would go out only after it changes.
	 *
	 * @since 2.1.25
	 *
	 * @param int                 $account_id Account id.
	 * @param int                 $link_id    Link id.
	 * @param array<string,mixed> $payload    The price payload that would be recorded.
	 * @return array{code:string,message:string}|null Null when the price would be sent. `code` is a
	 *                                                 {@see \Woodev\Framework\Marketplace\Price\Price_Refusal} code with its text as
	 *                                                 `message`; both '' when a later send replaced the text and was not decided.
	 */
	public function held_price( int $account_id, int $link_id, array $payload ): ?array {
		$row = $this->db->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
			$this->db->prepare(
				'SELECT error_code, last_error FROM %i WHERE account_id = %d AND link_id = %d AND warehouse_id = 0 AND kind = %s AND task_id IS NULL AND refused_payload = %s',
				$this->table,
				$account_id,
				$link_id,
				self::KIND_PRICE,
				(string) json_encode( $payload ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The marketplace layer calls no WordPress function.
			),
			'ARRAY_A'
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$code = (string) $row['error_code'];

		return [
			'code'    => $code,
			'message' => '' === $code ? '' : (string) $row['last_error'],
		];
	}

	/**
	 * Returns the highest pending revision among all rows (warehouses) of a link and kind.
	 *
	 * A new intent takes the next number after it, so revisions order the intents of one link across its warehouse rows, which
	 * a one-second `pending_since` cannot (card #55, PR #57 critic).
	 *
	 * @param int    $account_id Account id.
	 * @param int    $link_id    Link id.
	 * @param string $kind       Kind.
	 * @return int 0 when the link has no row.
	 */
	private function newest_rev( int $account_id, int $link_id, string $kind ): int {
		return (int) $this->db->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
			$this->db->prepare(
				'SELECT MAX(pending_rev) FROM %i WHERE account_id = %d AND link_id = %d AND kind = %s',
				$this->table,
				$account_id,
				$link_id,
				$kind
			)
		);
	}

	/**
	 * Reads what the screens show about links: what the marketplace holds and the last trouble. Read only.
	 *
	 * @since 2.0.29
	 *
	 * @param int   $account_id Account id.
	 * @param int[] $link_ids   Link ids.
	 * @return array<int,array{stock:array<string,mixed>|null,price:array<string,mixed>|null}> By link id; a link with no row is absent. `stock`:
	 *         `present`, `reserved`, `read_at` (null until a readback), `last_error`, `next_attempt_at` (Unix time or null). `price`: `sent`
	 *         (the payload the marketplace accepted, or null), `pending`, `last_error`, `error_code` (2.1.25: a
	 *         {@see \Woodev\Framework\Marketplace\Price\Price_Refusal} code when the error says why a price did not take effect, '' otherwise),
	 *         `next_attempt_at`.
	 */
	public function overview( int $account_id, array $link_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$sql  = 'SELECT link_id, kind, remote_present, remote_reserved, remote_read_at, pending_payload, sent_payload, last_error, error_code, next_attempt_at FROM %i WHERE account_id = %d AND link_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY remote_read_at ASC'; // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
		$rows = $this->db->get_results( $this->db->prepare( $sql, array_merge( [ $this->table, $account_id ], $ids ) ), 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared here.
		$out  = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$link_id         = (int) $row['link_id'];
			$out[ $link_id ] = $out[ $link_id ] ?? [
				'stock' => null,
				'price' => null,
			];

			if ( self::KIND_STOCK === $row['kind'] ) {
				$out[ $link_id ]['stock'] = [
					'present'         => null === $row['remote_present'] ? null : (int) $row['remote_present'],
					'reserved'        => null === $row['remote_reserved'] ? null : (int) $row['remote_reserved'],
					'read_at'         => null === $row['remote_read_at'] ? null : (string) $row['remote_read_at'],
					'last_error'      => (string) $row['last_error'],
					'next_attempt_at' => self::timestamp( $row['next_attempt_at'] ),
				];
			} elseif ( self::KIND_PRICE === $row['kind'] ) {
				$out[ $link_id ]['price'] = [
					'sent'            => self::decoded( $row['sent_payload'] ),
					'pending'         => self::decoded( $row['pending_payload'] ),
					'last_error'      => (string) $row['last_error'],
					'error_code'      => (string) $row['error_code'],
					'next_attempt_at' => self::timestamp( $row['next_attempt_at'] ),
				];
			}
		}

		return $out;
	}

	/**
	 * Decodes a stored JSON payload.
	 *
	 * @param mixed $json Column value.
	 * @return array<string,mixed>|null
	 */
	private static function decoded( $json ): ?array {
		$value = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The marketplace layer calls no WordPress function.

		return is_array( $value ) ? $value : null;
	}

	/**
	 * Converts a stored UTC time to a Unix time.
	 *
	 * @param mixed $value Column value.
	 * @return int|null
	 */
	private static function timestamp( $value ): ?int {
		$time = is_string( $value ) && '' !== $value ? strtotime( $value . ' UTC' ) : false;

		return false === $time ? null : $time;
	}

	/**
	 * Reads the pending columns of a row.
	 *
	 * @param array<string,int|string> $key Primary key.
	 * @return array<string,mixed>|null
	 */
	private function pending( array $key ): ?array {
		$row = $this->db->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
			$this->db->prepare(
				'SELECT pending_payload, pending_source, pending_rev FROM %i WHERE account_id = %d AND link_id = %d AND warehouse_id = %d AND kind = %s',
				$this->table,
				$key['account_id'],
				$key['link_id'],
				$key['warehouse_id'],
				$key['kind']
			),
			'ARRAY_A'
		);

		return is_array( $row ) ? $row : null;
	}
}
