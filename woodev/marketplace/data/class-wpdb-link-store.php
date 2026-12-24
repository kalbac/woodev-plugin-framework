<?php
/**
 * The product link store in the `links` table.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Data;

use Woodev\Framework\Marketplace\Ledger\Account_Rows;
use Woodev\Framework\Marketplace\Links\Link_Store;
use Woodev\Framework\Marketplace\Links\Product_Link;
use Woodev\Framework\Marketplace\Price\Price_Override;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the links table.
 *
 * Two audiences share it:
 *
 * - the marketplace layer, through {@see Link_Store} and the shared {@see Product_Link} value (the remote identifiers travel in its
 *   `remote_ids` bag, whatever its names and values: they are kept whole in the `link_ids` table and found by name and value);
 * - the flows and screens, through {@see Link_Record}, which also carries the overrides, the mapping and the row kind.
 *
 * **The migration writes only through {@see self::insert_if_absent()}**: an existing link is never overwritten, so a re-run cannot
 * undo what the plugin has done since.
 */
final class Wpdb_Link_Store implements Link_Store {
	/**
	 * Flags of {@see Product_Link} that are columns.
	 *
	 * @var string[]
	 */
	private const FLAG_COLUMNS = [ 'sync_stock', 'sync_price', 'is_oversize' ];

	/**
	 * Outcomes of {@see self::insert_card()}.
	 */
	public const INSERTED   = 'inserted';
	public const EXISTS     = 'exists';
	public const FENCED_OUT = 'fenced_out';

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Full table name, prefix included.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Full name of the remote identifiers table.
	 *
	 * @var string
	 */
	private $ids_table;

	/**
	 * Full name of the barcodes table (`link_barcodes`), '' for a store built over tables of another layout.
	 *
	 * @var string
	 */
	private $barcodes_table;

	/**
	 * Returns the Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Held over every check of an article and the write that assigns it.
	 *
	 * @var Article_Lock
	 */
	private $article_lock;

	private ?Feed_Item_Store $feed;

	/** @var bool Whether exports stage a local feed. */
	private bool $local_feed;

	/**
	 * Creates the store.
	 *
	 * @param \wpdb                $db        Database.
	 * @param string               $table     Full name of the links table.
	 * @param string               $ids_table Full name of the remote identifiers table (`link_ids`).
	 * @param callable|null        $clock     Returns the Unix time; the system clock when null.
	 * @param Feed_Item_Store|null $feed Catalogue item errors on product screens.
	 * @param bool                 $local_feed Whether exports stage a local feed.
	 */
	public function __construct( \wpdb $db, string $table, string $ids_table, ?callable $clock = null, ?Feed_Item_Store $feed = null, bool $local_feed = false ) {
		$this->db        = $db;
		$this->table     = $table;
		$this->ids_table = $ids_table;
		$this->clock     = $clock ?? 'time';
		$this->feed      = $feed;
		$this->local_feed = $local_feed;

		$this->article_lock = new Article_Lock( $db, $table );

		// The barcodes table is the identifiers' sibling in every table set, so a caller need not name it.
		$this->barcodes_table = (string) preg_replace( '/link_ids$/', 'link_barcodes', $ids_table, 1, $found );
		$this->barcodes_table = 1 === $found ? $this->barcodes_table : '';
	}

	/**
	 * Whether this store's export admission preserves the state of the marketplace card.
	 *
	 * @internal
	 * @since 2.1.66
	 *
	 * @return bool
	 */
	public function stages_local_feed(): bool {
		return $this->local_feed;
	}

	/**
	 * Whether there is a card or feed position for an admin detach to withdraw.
	 *
	 * @internal
	 * @since 2.1.66
	 *
	 * @param Link_Record $row Current offer row.
	 * @return bool
	 */
	public function can_detach( Link_Record $row ): bool {
		$state = $row->card_state();
		if ( ! $this->local_feed ) {
			return Link_Record::STATE_UNLINKED !== $state;
		}
		if ( Link_Record::STATE_SUBMITTED === $state ) {
			return false;
		}

		return $row->is_created() || [] !== $row->remote_ids()
			|| ( null !== $this->feed && $this->feed->is_managed( (int) $row->link_id() ) );
	}

	/**
	 * Deletes a batch of an account's links: the remote ids of its links first, then the links.
	 *
	 * @since 2.1.5
	 *
	 * @param int $account_id Account id.
	 * @param int $limit      Most rows to delete in this call.
	 * @return int Rows deleted; 0 when the account has none left.
	 */
	public function delete_account( int $account_id, int $limit ): int {
		if ( '' !== $this->barcodes_table ) {
			$deleted = Account_Rows::delete( $this->db, $this->barcodes_table, $account_id, $limit );

			if ( $deleted > 0 ) {
				return $deleted;
			}
		}

		$deleted = Account_Rows::delete( $this->db, $this->ids_table, $account_id, $limit );

		return $deleted > 0 ? $deleted : Account_Rows::delete( $this->db, $this->table, $account_id, $limit );
	}

	/**
	 * Counts an account's links.
	 *
	 * @since 2.1.5
	 *
	 * @param int $account_id Account id.
	 * @return int
	 */
	public function count_for_account( int $account_id ): int {
		return Account_Rows::count( $this->db, $this->table, $account_id );
	}

	/**
	 * Finds the row of a product or variation, whatever its kind.
	 *
	 * @param int $account_id    Account id.
	 * @param int $wc_product_id Product or variation id.
	 * @return Link_Record|null
	 * @throws Persistence_Exception When the database refused the read, which must not be taken for «no row» (since 2.1.31).
	 */
	public function find( int $account_id, int $wc_product_id ): ?Link_Record {
		return $this->one(
			$this->db->prepare( 'SELECT * FROM %i WHERE account_id = %d AND wc_product_id = %d', $this->table, $account_id, $wc_product_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		);
	}

	/**
	 * Finds the offer row that owns an `offer_id`.
	 *
	 * @param int    $account_id Account id.
	 * @param string $offer_id   Seller article.
	 * @return Link_Record|null
	 * @throws Persistence_Exception When the database refused the read, which must not be taken for «no row» (since 2.1.31).
	 */
	public function find_by_offer_id( int $account_id, string $offer_id ): ?Link_Record {
		return $this->one(
			$this->db->prepare( 'SELECT * FROM %i WHERE account_id = %d AND offer_id = %s', $this->table, $account_id, $offer_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		);
	}

	/**
	 * Lists what each offer row of an account already says about its card: the article and whether the marketplace has given it any
	 * identifier. Linking by article reads it to leave every product that already has an identity alone.
	 *
	 * @param int $account_id Account id.
	 * @return array<int,array{offer_id:?string,has_remote_ids:bool,card_state:string}> By WooCommerce product id.
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function identity_map( int $account_id ): array {
		$rows = $this->rows(
			$this->db->prepare( 'SELECT wc_product_id, offer_id, card_state, EXISTS (SELECT 1 FROM %i AS known WHERE known.link_id = %i.link_id) AS has_remote_ids FROM %i WHERE account_id = %d AND kind = %s ORDER BY wc_product_id ASC', $this->ids_table, $this->table, $this->table, $account_id, Link_Record::KIND_OFFER ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		);
		$map  = [];

		foreach ( $rows as $row ) {
			$offer_id = $row['offer_id'];

			$map[ (int) $row['wc_product_id'] ] = [
				'offer_id'       => null === $offer_id || '' === $offer_id ? null : (string) $offer_id,
				'has_remote_ids' => 1 === (int) $row['has_remote_ids'],
				'card_state'     => (string) $row['card_state'],
			];
		}

		return $map;
	}

	/**
	 * Attaches an existing marketplace card to an offer row that has no card yet: the article, the remote ids, the state the
	 * marketplace reports and, for a failed card, its text.
	 *
	 * Only a row that is idle (`unlinked`, no article, no remote identifier, no task) is touched, so a row an export has queued or sent
	 * is never rewritten; with a fence the write also depends on the account claim.
	 *
	 * @param int                 $link_id Link id.
	 * @param array<string,mixed> $card    `offer_id`, `remote_ids` (name => id), `state`, `is_created`, `error_text`; optionally `is_oversize`, `barcodes` (string[], replaces the link's list), and `sync_stock` / `sync_price` (bool, written together; absent keeps the row's switches).
	 * @param Claim_Fence|null    $fence   The account claim the run holds, or null for a request-time link.
	 * @return bool True when the row now holds the card.
	 */
	public function adopt_card( int $link_id, array $card, ?Claim_Fence $fence = null ): bool {
		$account_id = $this->account_of( $link_id );

		return $this->article_lock->run(
			$account_id,
			function () use ( $account_id, $link_id, $card, $fence ): bool {
				if ( $this->offer_id_is_reserved( $account_id, (string) $card['offer_id'], $link_id ) ) {
					return false; // Another product waits for the marketplace to give its card this article.
				}

				return $this->write_adopted_card( $link_id, $card, $fence );
			}
		);
	}

	/**
	 * Writes an adopted card into an idle row; the caller holds the account's article lock and has checked the article.
	 *
	 * @param int                 $link_id Link id.
	 * @param array<string,mixed> $card    As {@see self::adopt_card()} takes it.
	 * @param Claim_Fence|null    $fence   The account claim the run holds, or null.
	 * @return bool True when the row now holds the card.
	 */
	private function write_adopted_card( int $link_id, array $card, ?Claim_Fence $fence ): bool {
		list( $fence_sql, $fence_args ) = $this->fence_clause( $fence );

		$error         = (string) ( $card['error_text'] ?? '' );
		$has_oversize  = array_key_exists( 'is_oversize', $card );
		$oversize_sql  = $has_oversize ? ', is_oversize = %d' : '';
		$oversize_args = $has_oversize ? [ (int) $card['is_oversize'] ] : [];
		$has_sync      = array_key_exists( 'sync_stock', $card ) || array_key_exists( 'sync_price', $card );
		$sync_sql      = $has_sync ? ', sync_stock = %d, sync_price = %d' : '';
		$sync_args     = $has_sync ? [ empty( $card['sync_stock'] ) ? 0 : 1, empty( $card['sync_price'] ) ? 0 : 1 ] : [];

		$sql = $this->db->prepare(
			'UPDATE %i SET offer_id = %s, card_state = %s, is_created = %d' . $oversize_sql . $sync_sql . ', last_error_code = NULL, last_error_text = ' . ( '' === $error ? 'NULL' : '%s' ) . ', updated_at = %s WHERE link_id = %d AND kind = %s AND card_state = %s AND NOT EXISTS (SELECT 1 FROM %i AS known WHERE known.link_id = %i.link_id) AND offer_id IS NULL AND last_task_id IS NULL' . $fence_sql, // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge(
				[ $this->table, (string) $card['offer_id'], (string) $card['state'], ! empty( $card['is_created'] ) ? 1 : 0 ],
				$oversize_args,
				$sync_args,
				'' === $error ? [] : [ $error ],
				[ $this->format_time( $this->now() ), $link_id, Link_Record::KIND_OFFER, Link_Record::STATE_UNLINKED, $this->ids_table, $this->table ],
				$fence_args
			)
		);

		return $this->atomically(
			function () use ( $sql, $link_id, $card ): bool {
				if ( 1 !== $this->affected( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
					return false;
				}

				$this->write_values( $link_id, (array) ( $card['remote_ids'] ?? [] ), (array) ( $card['barcodes'] ?? [] ) );

				return true;
			}
		);
	}

	/**
	 * Inserts a row unless the account already has one for that product or that `offer_id`.
	 *
	 * Insert-only on the natural keys: an existing row, whatever it holds, is left alone.
	 *
	 * @param Link_Record $record Row to insert; its link id is ignored.
	 * @return bool True when a row was inserted, false when a row already existed or another row waits for the article.
	 * @throws Persistence_Exception When the database refuses the insert or the article lock is not granted.
	 */
	public function insert_if_absent( Link_Record $record ): bool {
		return $this->holding_article(
			$record,
			function () use ( $record ): bool {
				if ( [] === $record->remote_ids() ) {
					return $this->insert_ignore( $record );
				}

				return $this->atomically(
					function () use ( $record ): bool {
						if ( ! $this->insert_ignore( $record ) ) {
							return false;
						}

						$this->write_ids( (int) $this->db->insert_id, $record->account_id(), $record->remote_ids(), false );

						return true;
					}
				);
			}
		);
	}

	/**
	 * Inserts the row of a link without its identifiers.
	 *
	 * @param Link_Record $record Row to insert.
	 * @return bool True when a row was inserted, false when a row already existed.
	 * @throws Persistence_Exception When the database refuses the insert.
	 */
	private function insert_ignore( Link_Record $record ): bool {
		if ( null !== $record->offer_id() && $this->offer_id_is_reserved( $record->account_id(), $record->offer_id() ) ) {
			return false; // The article is spoken for by a change that waits for the marketplace.
		}

		$columns               = $record->to_columns();
		$columns['updated_at'] = $this->format_time( $this->now() );
		$columns['card_state'] = '' === $columns['card_state'] ? Link_Record::STATE_UNLINKED : $columns['card_state'];
		$names                 = array_keys( $columns );
		$placeholders          = [];
		$values                = [];

		foreach ( $columns as $value ) {
			if ( null === $value ) {
				$placeholders[] = 'NULL';
				continue;
			}

			$placeholders[] = is_int( $value ) ? '%d' : '%s';
			$values[]       = $value;
		}

		$sql = 'INSERT IGNORE INTO %i (' . implode( ', ', array_fill( 0, count( $names ), '%i' ) ) . ') VALUES (' . implode( ', ', $placeholders ) . ')';

		$changed = $this->db->query( $this->db->prepare( $sql, array_merge( [ $this->table ], $names, $values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery -- Only fixed fragments and placeholders are concatenated.

		if ( false === $changed ) {
			throw Persistence_Exception::database( 'the link of product ' . $record->wc_product_id(), (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return 1 === $changed;
	}

	/**
	 * Inserts the row of an existing marketplace card, with the marketplace's text for a declined card in the same statement.
	 *
	 * With a fence the statement itself is conditional on the account claim — `INSERT … SELECT … FROM accounts WHERE the token is
	 * still held` — so a run whose claim was taken over inserts nothing; without one (a request-time link) it is the
	 * plain insert-if-absent. An existing row for the product or the article is never touched.
	 *
	 * @param Link_Record      $record     Row to insert; its link id is ignored.
	 * @param string           $error_text The marketplace's text for a declined card, '' for none.
	 * @param Claim_Fence|null $fence      The account claim the run holds, or null.
	 * @param array<int,mixed> $barcodes   Every barcode of the card's unit, in order (2.1.23).
	 * @return string {@see self::INSERTED}, {@see self::EXISTS} (a row for the product or the article is there) or {@see self::FENCED_OUT}.
	 * @throws Persistence_Exception When the database refuses the insert or the article lock is not granted.
	 */
	public function insert_card( Link_Record $record, string $error_text = '', ?Claim_Fence $fence = null, array $barcodes = [] ): string {
		return $this->holding_article(
			$record,
			function () use ( $record, $error_text, $fence, $barcodes ): string {
				if ( [] === $record->remote_ids() && [] === $barcodes ) {
					return $this->insert_card_row( $record, $error_text, $fence );
				}

				return $this->atomically(
					function () use ( $record, $error_text, $fence, $barcodes ): string {
						$outcome = $this->insert_card_row( $record, $error_text, $fence );

						if ( self::INSERTED === $outcome ) {
							$link_id = (int) $this->db->insert_id;

							$this->write_ids( $link_id, $record->account_id(), $record->remote_ids(), false );
							$this->write_barcodes( $link_id, $record->account_id(), $barcodes );
						}

						return $outcome;
					}
				);
			}
		);
	}

	/**
	 * Runs the insert of a row under the account's article lock; a row without an article (a variable product's parent) gives
	 * nothing away and takes no lock.
	 *
	 * @param Link_Record $record Row to insert.
	 * @param callable    $insert The check and the insert; whatever it returns is returned.
	 * @return mixed
	 * @throws Persistence_Exception When the lock is not granted or the database refuses the insert.
	 */
	private function holding_article( Link_Record $record, callable $insert ) {
		if ( null === $record->offer_id() ) {
			return $insert();
		}

		return $this->article_lock->run( $record->account_id(), $insert );
	}

	/**
	 * Inserts the row of an existing card without its identifiers.
	 *
	 * @param Link_Record      $record     Row to insert.
	 * @param string           $error_text The marketplace's text for a declined card, '' for none.
	 * @param Claim_Fence|null $fence      The account claim the run holds, or null.
	 * @return string {@see self::INSERTED}, {@see self::EXISTS} or {@see self::FENCED_OUT}.
	 * @throws Persistence_Exception When the database refuses the insert.
	 */
	private function insert_card_row( Link_Record $record, string $error_text, ?Claim_Fence $fence ): string {
		if ( null !== $record->offer_id() && $this->offer_id_is_reserved( $record->account_id(), $record->offer_id() ) ) {
			return self::EXISTS; // The article is spoken for by a change that waits for the marketplace.
		}

		$columns               = $record->to_columns();
		$columns['updated_at'] = $this->format_time( $this->now() );
		$columns['card_state'] = '' === $columns['card_state'] ? Link_Record::STATE_UNLINKED : $columns['card_state'];

		if ( '' !== $error_text ) {
			$columns['last_error_text'] = $error_text;
		}

		$names        = array_keys( $columns );
		$placeholders = [];
		$values       = [];

		foreach ( $columns as $value ) {
			if ( null === $value ) {
				$placeholders[] = 'NULL';
				continue;
			}

			$placeholders[] = is_int( $value ) ? '%d' : '%s';
			$values[]       = $value;
		}

		$head = 'INSERT IGNORE INTO %i (' . implode( ', ', array_fill( 0, count( $names ), '%i' ) ) . ') ';
		$args = array_merge( [ $this->table ], $names, $values );

		if ( null === $fence ) {
			$sql = $head . 'VALUES (' . implode( ', ', $placeholders ) . ')';
		} else {
			$sql    = $head . 'SELECT ' . implode( ', ', $placeholders ) . ' FROM %i AS claim_owner WHERE claim_owner.account_id = %d AND claim_owner.claim_token = %s AND claim_owner.claim_until > %s';
			$args[] = $fence->table();
			$args[] = $record->account_id();
			$args[] = $fence->token();
			$args[] = $this->format_time( $this->now() );
		}

		$changed = $this->db->query( $this->db->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery -- Only fixed fragments and placeholders are concatenated.

		if ( false === $changed ) {
			throw Persistence_Exception::database( 'the link of product ' . $record->wc_product_id(), (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		if ( 1 === $changed ) {
			return self::INSERTED;
		}

		return null !== $fence && ! $this->claim_held( $record->account_id(), $fence ) ? self::FENCED_OUT : self::EXISTS;
	}

	/**
	 * Tells whether a run still holds the claim of an account.
	 *
	 * @param int         $account_id Account id.
	 * @param Claim_Fence $fence      The run's claim.
	 * @return bool
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function claim_held( int $account_id, Claim_Fence $fence ): bool {
		$sql = $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE account_id = %d AND claim_token = %s AND claim_until > %s', $fence->table(), $account_id, $fence->token(), $this->format_time( $this->now() ) );

		return 1 === (int) $this->value( $sql, 'the account claim' );
	}

	/**
	 * Lists rows of one account in link id order, after a cursor.
	 *
	 * @param int $account_id    Account id.
	 * @param int $after_link_id Last link id already seen; 0 starts from the beginning.
	 * @param int $limit         Rows per page.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function page( int $account_id, int $after_link_id, int $limit ): array {
		return $this->records(
			$this->db->prepare( 'SELECT * FROM %i WHERE account_id = %d AND link_id > %d ORDER BY link_id ASC LIMIT %d', $this->table, $account_id, $after_link_id, $limit ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		);
	}

	/**
	 * Counts the rows of an account.
	 *
	 * @param int         $account_id Account id.
	 * @param string|null $kind       `offer` or `parent`; null counts both.
	 * @return int
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function count( int $account_id, ?string $kind = null ): int {
		$sql = null === $kind
			? $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE account_id = %d', $this->table, $account_id )
			: $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE account_id = %d AND kind = %s', $this->table, $account_id, $kind );

		return (int) $this->value( $sql );
	}

	/**
	 * Records what the marketplace says about a card the link did not know yet, without overwriting what is known.
	 *
	 * An identifier is written only while the link does not have one of that name (an identifier never changes once the marketplace
	 * assigned it), so a stale answer cannot erase a newer one. Used by a validation pass that runs under the claim of the link's
	 * account row: the state write carries that claim in its `WHERE`, and the identifiers are written only while it is still held, so
	 * a validator whose claim was taken over changes nothing.
	 *
	 * @param int                      $link_id        Link id.
	 * @param array<string,int|string> $remote_ids     Identifiers the marketplace reported; an empty value is «not known yet».
	 * @param string                   $card_state     New card state.
	 * @param bool                     $is_created     Whether the marketplace says the card is created.
	 * @param string                   $accounts_table Full name of the accounts table.
	 * @param string                   $claim_token    Token that must still own the link's account row.
	 * @return bool False when the claim is no longer held (or the link does not exist).
	 */
	public function fill_remote_state( int $link_id, array $remote_ids, string $card_state, bool $is_created, string $accounts_table, string $claim_token ): bool {
		$now = $this->format_time( $this->now() );
		$sql = $this->db->prepare(
			'UPDATE %i SET card_state = %s, is_created = %d, updated_at = %s WHERE link_id = %d AND EXISTS (SELECT 1 FROM %i AS claim_owner WHERE claim_owner.account_id = %i.account_id AND claim_owner.claim_token = %s AND claim_owner.claim_until > %s)',
			$this->table,
			$card_state,
			$is_created ? 1 : 0,
			$now,
			$link_id,
			$accounts_table,
			$this->table,
			$claim_token,
			$now
		);

		return $this->atomically(
			function () use ( $sql, $link_id, $remote_ids, $accounts_table, $claim_token ): bool {
				$account_id = $this->account_of( $link_id );
				$changed    = $this->affected( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.

				// MySQL counts a row whose new values equal the old ones as unchanged: then the claim must still be visible.
				if ( 1 !== $changed && ! $this->claim_held( $account_id, new Claim_Fence( $accounts_table, $claim_token ) ) ) {
					return false;
				}

				$this->write_ids( $link_id, $account_id, $remote_ids, true );

				return true;
			}
		);
	}

	/**
	 * Finds the link of a WooCommerce product or variation.
	 *
	 * @param int $account_id    Account id.
	 * @param int $wc_product_id Product or variation id.
	 * @return Product_Link|null Null for a missing row and for a parent row (a parent is never a card).
	 * @throws Persistence_Exception When the database refused the read (since 2.1.31).
	 */
	public function by_product( int $account_id, int $wc_product_id ): ?Product_Link {
		$record = $this->find( $account_id, $wc_product_id );

		return null !== $record && $record->is_offer() ? $this->to_product_link( $record ) : null;
	}

	/**
	 * Finds a link by the seller article (`offer_id`).
	 *
	 * @param int    $account_id Account id.
	 * @param string $sku        Seller article.
	 * @return Product_Link|null
	 * @throws Persistence_Exception When the database refused the read (since 2.1.31).
	 */
	public function by_seller_sku( int $account_id, string $sku ): ?Product_Link {
		$record = $this->find_by_offer_id( $account_id, $sku );

		return null === $record ? null : $this->to_product_link( $record );
	}

	/**
	 * Finds a link by one of its remote identifiers, whatever the adapter calls it (`product_id`, `nmID`, …). The value is compared as text.
	 * Only identifier rows whose link still exists count: a leftover row of a deleted link must not shadow the live link that holds the same value.
	 *
	 * @param int        $account_id Account id.
	 * @param string     $key        Identifier name.
	 * @param int|string $value      Identifier value.
	 * @return Product_Link|null
	 * @throws Persistence_Exception When the database refused the read (since 2.1.31).
	 */
	public function by_remote_id( int $account_id, string $key, $value ): ?Product_Link {
		$value = (string) $value;

		if ( '' === $key || '' === $value || '0' === $value ) {
			return null;
		}

		$link_id = $this->db->get_var(
			$this->db->prepare( 'SELECT ids.link_id FROM %i AS ids INNER JOIN %i AS links ON links.link_id = ids.link_id WHERE ids.account_id = %d AND ids.id_name = %s AND ids.id_value = %s ORDER BY ids.link_id ASC LIMIT 1', $this->ids_table, $this->table, $account_id, $key, $value ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		);

		$this->require_lookup_read();

		if ( null === $link_id ) {
			return null;
		}

		$record = $this->get( (int) $link_id );

		return null !== $record && $record->is_offer() ? $this->to_product_link( $record ) : null;
	}

	/**
	 * Inserts or updates the shared part of a link (identifiers, state, switches, warehouse). The identifiers it carries are written; one it does not carry is left as it is.
	 *
	 * An update leaves the overrides, the mapping and the row kind alone: they belong to the flows that hold a {@see Link_Record}.
	 *
	 * @param Product_Link $link Link to save; a null link id inserts.
	 * @return int Saved link id.
	 * @throws \RuntimeException When the database refuses a read of the row (since 2.1.31) or the write.
	 */
	public function save( Product_Link $link ): int {
		$existing = null === $link->link_id() ? $this->find( $link->account_id(), $link->wc_product_id() ) : null;
		$link_id  = $link->link_id() ?? ( null === $existing ? null : $existing->link_id() );
		$shared   = $this->shared_columns( $link );

		if ( null === $link_id ) {
			$shared['remote_ids'] = $link->remote_ids();
			$record               = Link_Record::offer( $link->account_id(), $link->wc_product_id(), $link->wc_parent_id(), $link->seller_sku(), $shared );

			if ( ! $this->insert_if_absent( $record ) ) {
				throw new \RuntimeException( 'The link could not be saved.' );
			}

			return (int) $this->find( $link->account_id(), $link->wc_product_id() )->link_id();
		}

		$shared['updated_at'] = $this->format_time( $this->now() );

		$this->atomically(
			function () use ( $shared, $link_id, $link ): void {
				if ( false === $this->db->update( $this->table, $shared, [ 'link_id' => $link_id ] ) ) {
					throw new \RuntimeException( 'The link could not be saved.' );
				}

				$this->write_ids( $link_id, $link->account_id(), $link->remote_ids(), false );
			}
		);

		return $link_id;
	}

	/**
	 * Changes the state of a link and records the last error text.
	 *
	 * @param int         $link_id Link id.
	 * @param string      $state   New state.
	 * @param string|null $error   Marketplace error text, or null to clear it.
	 * @return void
	 */
	public function set_state( int $link_id, string $state, ?string $error = null ): void {
		$this->db->update(
			$this->table,
			[
				'card_state'      => $state,
				'last_error_text' => $error,
				'updated_at'      => $this->format_time( $this->now() ),
			],
			[ 'link_id' => $link_id ]
		);
	}

	/**
	 * Serializes a configured export's admissions and schedule rollback with other article writes in the account.
	 *
	 * @since 2.1.59
	 *
	 * @template T
	 * @param int      $account_id Account.
	 * @param callable $work       Receives a function to admit links while the account lock is held.
	 * @phpstan-param callable(callable(int, string): bool): T $work
	 * @return T
	 */
	public function with_article_admission( int $account_id, callable $work ) {
		$admit = function ( int $link_id, string $offer_id ) use ( $account_id ): bool {
			return $this->queue_under_lock( $account_id, $link_id, $offer_id, true );
		};

		return $this->article_lock->run(
			$account_id,
			static function () use ( $work, $admit ) {
				return $work( $admit );
			}
		);
	}

	/**
	 * Puts a validated offer row into the export queue (`unlinked` → `queued`) and records its article. The
	 * article is written only while it is not frozen. A row being submitted right now and an archived card are left alone; any
	 * other row (a created card included: an update resends the whole card) is queued and loses its task fence, so a poll of an
	 * older task no longer moves it.
	 *
	 * @param int    $link_id  Link id.
	 * @param string $offer_id Article the card will be sent with.
	 * @param bool   $freeze   Freeze the first admitted article (since 2.1.59).
	 * @param bool   $keep_task Retain a legacy retry task while admitting its article.
	 * @return bool True when the row is now queued.
	 */
	public function queue( int $link_id, string $offer_id, bool $freeze = false, bool $keep_task = false ): bool {
		$account_id = $this->account_of( $link_id );

		return $this->article_lock->run(
			$account_id,
			function () use ( $account_id, $link_id, $offer_id, $freeze, $keep_task ): bool {
				return $this->queue_under_lock( $account_id, $link_id, $offer_id, $freeze, $keep_task );
			}
		);
	}

	/**
	 * @param int    $account_id Account whose article lock is held.
	 * @param int    $link_id    Link to queue.
	 * @param string $offer_id   Candidate article.
	 * @param bool   $freeze     Freeze the first admitted article.
	 * @param bool   $keep_task Retain a legacy retry task while admitting its article.
	 * @return bool
	 */
	private function queue_under_lock( int $account_id, int $link_id, string $offer_id, bool $freeze, bool $keep_task = false ): bool {
		$row = $this->get( $link_id );
		if ( null === $row || $account_id !== $row->account_id() ) {
			return false;
		}

		$tracks_admission = null !== $row->initial_offer_id_frozen();
		if ( $freeze ) {
			if ( ! $tracks_admission ) {
				throw Persistence_Exception::database( 'the first article: the link schema must be upgraded' );
			}

			// Another export or an adoption may already have fixed this row's article since validation.
			$offer_id = $row->frozen_offer_id() ?? $offer_id;
			if ( '' === $offer_id || $this->offer_id_is_taken( $account_id, $offer_id, $link_id ) ) {
				return false;
			}
		} elseif ( $this->offer_id_is_reserved( $account_id, $offer_id, $link_id ) ) {
			return false;
		}

		return $this->write_queued( $link_id, $offer_id, $freeze, $tracks_admission, $keep_task );
	}

	/**
	 * Writes the queued state and the article; the caller holds the account's article lock and has checked the article.
	 *
	 * @param int    $link_id  Link id.
	 * @param string $offer_id Article the card will be sent with.
	 * @param bool   $freeze           Freeze the first admitted article.
	 * @param bool   $tracks_admission The table supports the admission flag.
	 * @param bool   $keep_task Retain a legacy retry task while admitting its article.
	 * @return bool True when the row is now queued.
	 */
	private function write_queued( int $link_id, string $offer_id, bool $freeze, bool $tracks_admission, bool $keep_task ): bool {
		$now          = $this->format_time( $this->now() );
		$may_change   = $tracks_admission ? 'offer_id_frozen = 0 AND ' : '';
		$mark_frozen  = $freeze ? 'offer_id_frozen = 1, ' : '';
		$remember = $this->local_feed ? "feed_previous_state = IF(card_state = 'queued', feed_previous_state, card_state), " : '';
		$clear_task = $keep_task ? '' : 'last_task_id = NULL, ';
		$sql = $this->db->prepare(
			'UPDATE %i SET ' . $remember . 'card_state = %s, offer_id = CASE WHEN ' . $may_change . 'NOT EXISTS (SELECT 1 FROM %i AS known WHERE known.link_id = %i.link_id) AND card_state IN (%s, %s, %s) THEN %s ELSE offer_id END, ' . $mark_frozen . $clear_task . 'last_error_code = NULL, last_error_text = NULL, updated_at = %s WHERE link_id = %d AND kind = %s AND card_state NOT IN (%s, %s)',
			$this->table,
			Link_Record::STATE_QUEUED,
			$this->ids_table,
			$this->table,
			Link_Record::STATE_UNLINKED,
			Link_Record::STATE_QUEUED,
			Link_Record::STATE_FAILED,
			$offer_id,
			$now,
			$link_id,
			Link_Record::KIND_OFFER,
			Link_Record::STATE_SUBMITTED,
			Link_Record::STATE_ARCHIVED
		);

		$changed = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Own table, prepared above.
		if ( $freeze && false === $changed ) {
			throw Persistence_Exception::database( 'the first article', (string) $this->db->last_error );
		}

		return 1 === $changed;
	}

	/**
	 * Stores the validation result of a product that was not queued without changing its state.
	 *
	 * @param int         $link_id Link id.
	 * @param string      $code    First error code.
	 * @param string      $text    The report, for the merchant.
	 * @param string|null $state Only write while this state still holds, when given.
	 * @return void
	 */
	public function record_blocked( int $link_id, string $code, string $text, ?string $state = null ): void {
		$where = [ 'link_id' => $link_id ];
		if ( null !== $state ) {
			$where['card_state'] = $state;
		}

		$this->db->update(
			$this->table,
			[
				'last_error_code' => $code,
				'last_error_text' => $text,
				'updated_at'      => $this->format_time( $this->now() ),
			],
			$where
		);
	}

	/**
	 * Restores the row of a newly scheduled export that the scheduler refused.
	 * The caller still holds the account's article lock. A running task owns its row.
	 *
	 * @since 2.1.59
	 *
	 * @param Link_Record $before The row before admission.
	 * @param string|null $error   The scheduler refusal shown on the product.
	 * @return void
	 */
	public function restore_unscheduled_article( Link_Record $before, ?string $error ): void {
		$local = $this->local_feed ? [
			'feed_previous_state' => $before->feed_previous_state(),
			'last_task_id'        => $before->last_task_id(),
		] : [];
		$changed = $this->db->update(
			$this->table,
			$local + [
				'card_state'      => $before->card_state(),
				'offer_id'        => $before->offer_id(),
				'offer_id_frozen' => (int) $before->initial_offer_id_frozen(),
				'last_error_text' => $error,
				'updated_at'      => $this->format_time( $this->now() ),
			],
			[
				'link_id'      => $before->link_id(),
				'account_id'   => $before->account_id(),
				'card_state'   => Link_Record::STATE_QUEUED,
				'last_task_id' => null,
			]
		);
		if ( false === $changed ) {
			throw Persistence_Exception::database( 'the article after a refused export batch', (string) $this->db->last_error );
		}
	}

	/**
	 * Records a refusal on a queued row before it can enter a task.
	 *
	 * @since 2.1.67
	 *
	 * @param int         $link_id       Link id.
	 * @param string      $code          Refusal code.
	 * @param string      $text          Reason shown to the merchant.
	 * @param Claim_Fence $fence         The runner's account claim.
	 * @param bool        $only_unfrozen Whether to refuse only a provisional article.
	 * @return void
	 */
	public function refuse_queued_export( int $link_id, string $code, string $text, Claim_Fence $fence, bool $only_unfrozen = true ): void {
		list( $fence_sql, $fence_args ) = $this->fence_clause( $fence );
		$release = $this->local_feed ? "card_state = COALESCE(feed_previous_state, IF(is_created = 1, 'created', %s)), feed_previous_state = NULL, last_task_id = NULL, " : 'card_state = %s, ';
		$sql = $this->db->prepare(
			'UPDATE %i SET ' . $release . 'last_error_code = %s, last_error_text = %s, updated_at = %s WHERE link_id = %d AND kind = %s AND card_state = %s' . ( $only_unfrozen ? ' AND offer_id_frozen = 0' : '' ) . $fence_sql, // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The fence contains only placeholders.
			array_merge( [ $this->table, $this->local_feed ? Link_Record::STATE_UNLINKED : Link_Record::STATE_FAILED, $code, $text, $this->format_time( $this->now() ), $link_id, Link_Record::KIND_OFFER, Link_Record::STATE_QUEUED ], $fence_args )
		);
		if ( false === $this->db->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Own table, prepared above.
			throw Persistence_Exception::database( 'the first article refusal', (string) $this->db->last_error );
		}
	}

	/**
	 * Takes queued rows for a task: `queued` → `submitted` with `last_task_id`, in one UPDATE, then reads back the rows it won.
	 *
	 * A second runner holding the same link ids wins nothing, so a card is never sent twice in parallel; `last_task_id` is the
	 * generation every later write of this task carries, and the account claim (when given) the run's ownership.
	 *
	 * @param int              $task_id  Task id.
	 * @param int[]            $link_ids Link ids.
	 * @param Claim_Fence|null $fence            The account claim the run holds, or null.
	 * @param bool             $require_admitted Claim only rows whose article was frozen at admission (since 2.1.59).
	 * @return Link_Record[] The rows now owned by the task.
	 * @throws Persistence_Exception When the database refused a read or a configured claim write.
	 */
	public function claim_for_task( int $task_id, array $link_ids, ?Claim_Fence $fence = null, bool $require_admitted = false ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		list( $fence_sql, $fence_args ) = $this->fence_clause( $fence );

		$in        = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$admission = $require_admitted ? ' AND offer_id_frozen = 1' : '';
		$sql       = $this->db->prepare(
			'UPDATE %i SET card_state = %s, last_task_id = %d, updated_at = %s WHERE kind = %s AND card_state = %s AND link_id IN (' . $in . ')' . $admission . $fence_sql, // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge( [ $this->table, Link_Record::STATE_SUBMITTED, $task_id, $this->format_time( $this->now() ), Link_Record::KIND_OFFER, Link_Record::STATE_QUEUED ], $ids, $fence_args )
		);
		if ( false === $this->db->query( $sql ) && $require_admitted ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Own table, prepared above.
			throw Persistence_Exception::database( 'the export claim for admitted articles', (string) $this->db->last_error );
		}

		return $this->by_task( $task_id, [ Link_Record::STATE_SUBMITTED ] );
	}

	/**
	 * Lists the tasks that still own unfinished offer rows: rows in one of the given states whose task fence is set. The recovery
	 * sweep reads it, so such work is found whatever the age of its task.
	 *
	 * @param string[] $states Card states.
	 * @param int      $limit  Most task ids, oldest first.
	 * @return int[]
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function owning_task_ids( array $states, int $limit ): array {
		if ( [] === $states ) {
			return [];
		}

		$sql = $this->db->prepare(
			'SELECT DISTINCT last_task_id FROM %i WHERE kind = %s AND last_task_id IS NOT NULL AND card_state IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ') ORDER BY last_task_id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge( [ $this->table, Link_Record::KIND_OFFER ], array_values( $states ), [ $limit ] )
		);

		return array_map( 'intval', array_column( $this->rows( $sql ), 'last_task_id' ) );
	}

	/**
	 * Tells whether a task still owns a row in the state a run read: the read side of {@see self::advance()}'s fence, for a side
	 * effect that must not follow a reset or a newer task.
	 *
	 * @param int    $link_id Link id.
	 * @param int    $task_id Task that must own the row.
	 * @param string $state   State the run read.
	 * @return bool
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function still_owns( int $link_id, int $task_id, string $state ): bool {
		$sql = $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE link_id = %d AND last_task_id = %d AND card_state = %s', $this->table, $link_id, $task_id, $state );

		return 1 === (int) $this->value( $sql );
	}

	/**
	 * Tells whether a link waits for no task at all: a reset or a detach took it back from its task. A newer task, a moved state
	 * or a lost claim leave `last_task_id` set, so they do not count.
	 *
	 * @since 2.1.49
	 *
	 * @param int $link_id Link id.
	 * @return bool
	 * @throws Persistence_Exception When the database refused a read.
	 */
	public function waits_for_no_task( int $link_id ): bool {
		return 1 === (int) $this->value( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE link_id = %d AND last_task_id IS NULL', $this->table, $link_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
	}

	/**
	 * Lists the rows a task owns.
	 *
	 * @param int      $task_id Task id.
	 * @param string[] $states  Card states to keep; empty keeps every state.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function by_task( int $task_id, array $states = [] ): array {
		$sql = $this->db->prepare( 'SELECT * FROM %i WHERE last_task_id = %d', $this->table, $task_id );

		if ( [] !== $states ) {
			$sql .= $this->db->prepare( ' AND card_state IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ')', $states ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
		}

		return $this->records( $sql . ' ORDER BY link_id ASC' );
	}

	/**
	 * Lists which of the given rows a task still owns and failed with one error. Read by primary key: the caller names the task's
	 * own items.
	 *
	 * @since 2.1.37
	 *
	 * @param int    $task_id    Task id.
	 * @param int[]  $link_ids   Link ids.
	 * @param string $error_code Stored error code.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused a read.
	 */
	public function failed_among( int $task_id, array $link_ids, string $error_code ): array {
		if ( [] === $link_ids ) {
			return [];
		}

		$sql = $this->db->prepare(
			'SELECT * FROM %i WHERE link_id IN (' . implode( ', ', array_fill( 0, count( $link_ids ), '%d' ) ) . ') AND last_task_id = %d AND card_state = %s AND last_error_code = %s ORDER BY link_id ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge( [ $this->table ], array_values( $link_ids ), [ $task_id, Link_Record::STATE_FAILED, $error_code ] )
		);

		return $this->records( $sql );
	}

	/**
	 * Lists the tasks that own failed offer rows of an account with one of the given errors. One read over the account's failed
	 * rows (the `account_state` index); the caller takes its share of the tasks.
	 *
	 * @since 2.1.37
	 *
	 * @param int      $account_id  Account id.
	 * @param string[] $error_codes Stored error codes.
	 * @return int[]
	 * @throws Persistence_Exception When the database refused a read.
	 */
	public function failed_task_ids( int $account_id, array $error_codes ): array {
		if ( [] === $error_codes ) {
			return [];
		}

		$sql = $this->db->prepare(
			'SELECT DISTINCT last_task_id FROM %i WHERE account_id = %d AND card_state = %s AND kind = %s AND last_task_id IS NOT NULL AND last_error_code IN (' . implode( ', ', array_fill( 0, count( $error_codes ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge( [ $this->table, $account_id, Link_Record::STATE_FAILED, Link_Record::KIND_OFFER ], array_values( $error_codes ) )
		);

		return array_map( 'intval', array_column( $this->rows( $sql ), 'last_task_id' ) );
	}

	/**
	 * Lists the offer rows of a product in every account: the product's own and, for a variable product, its variations'.
	 *
	 * Answers an empty list when the database refuses a read, so it is for output that may simply show nothing, such as a button on
	 * a shop page: released plugins call it there without a catch. Anything that records or moves something uses
	 * {@see self::offers_of_product_or_fail()}.
	 *
	 * @param int $wc_product_id Product id.
	 * @return Link_Record[]
	 */
	public function offers_of_product( int $wc_product_id ): array {
		try {
			return $this->offers_of_product_or_fail( $wc_product_id );
		} catch ( Persistence_Exception $e ) {
			return [];
		}
	}

	/**
	 * Lists the offer rows of a product in every account, like {@see self::offers_of_product()}, but says when it could not. For
	 * whatever records or moves something: an empty answer there means «this product feeds no card».
	 *
	 * @since 2.1.31
	 *
	 * @param int $wc_product_id Product id.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused a read.
	 */
	public function offers_of_product_or_fail( int $wc_product_id ): array {
		return $this->records(
			$this->db->prepare( 'SELECT * FROM %i WHERE kind = %s AND (wc_product_id = %d OR wc_parent_id = %d) ORDER BY link_id ASC', $this->table, Link_Record::KIND_OFFER, $wc_product_id, $wc_product_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		);
	}

	/**
	 * Returns every row of some products and variations, of every account and kind, in two reads however many there are.
	 *
	 * @since 2.1.27
	 *
	 * @param int[] $product_ids Product and variation ids.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function rows_of_products( array $product_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		return $this->records(
			$this->db->prepare(
				'SELECT * FROM %i WHERE wc_product_id IN (' . $in . ') ORDER BY link_id ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->table ], $ids )
			)
		);
	}

	/**
	 * Records what the marketplace answered for a link's stock: the quantity it accepted (`last_pushed_stock`, for diagnostics and
	 * reconcile) and its last per-item error verbatim, or clears the error. Fenced by the account claim of the sender.
	 *
	 * @param int         $link_id  Link id.
	 * @param int|null    $quantity Quantity the marketplace accepted; null leaves it.
	 * @param string|null $code     The marketplace's code; null clears code and text.
	 * @param string|null $text     The marketplace's text.
	 * @param Claim_Fence $fence    The sender's account claim.
	 * @return bool False when the claim was lost.
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function record_stock_outcome( int $link_id, ?int $quantity, ?string $code, ?string $text, Claim_Fence $fence ): bool {
		$columns = [
			'last_error_code' => null === $code ? null : substr( $code, 0, 64 ),
			'last_error_text' => null === $code ? null : $text,
		];

		if ( null !== $quantity ) {
			$columns['last_pushed_stock']    = $quantity;
			$columns['last_pushed_stock_at'] = $this->format_time( $this->now() );
		}

		return $this->update_fenced( $link_id, $columns, $fence );
	}

	/**
	 * Marks a link archived on the marketplace, fenced by the account claim of the sender.
	 *
	 * @param int         $link_id Link id.
	 * @param string|null $text    Reason, or null.
	 * @param Claim_Fence $fence   The sender's account claim.
	 * @return bool False when the claim was lost.
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function mark_archived( int $link_id, ?string $text, Claim_Fence $fence ): bool {
		return $this->update_fenced(
			$link_id,
			[
				'card_state'      => Link_Record::STATE_ARCHIVED,
				'last_error_text' => $text,
				'updated_at'      => $this->format_time( $this->now() ),
			],
			$fence
		);
	}

	/**
	 * Updates columns of one link only while the fence's claim is held; an SQL error throws instead of reading as a lost claim.
	 *
	 * @param int                 $link_id Link id.
	 * @param array<string,mixed> $columns Column => value (null writes NULL).
	 * @param Claim_Fence         $fence   Account claim.
	 * @return bool False when the claim was lost or the link does not exist.
	 * @throws \RuntimeException When the database refuses the write.
	 */
	private function update_fenced( int $link_id, array $columns, Claim_Fence $fence ): bool {
		$set    = [];
		$values = [ $this->table ];

		foreach ( $columns as $name => $value ) {
			$set[]    = null === $value ? '%i = NULL' : ( is_int( $value ) ? '%i = %d' : '%i = %s' );
			$values[] = $name;

			if ( null !== $value ) {
				$values[] = $value;
			}
		}

		$values[] = $link_id;

		list( $fence_sql, $fence_args ) = $this->fence_clause( $fence );

		$changed = $this->db->query( $this->db->prepare( 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE link_id = %d' . $fence_sql, array_merge( $values, $fence_args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Only fixed fragments and placeholders are concatenated.

		if ( false === $changed ) {
			throw new Persistence_Exception( 'A link write was refused by the database: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		if ( 1 === $changed ) {
			return true;
		}

		// MySQL counts a row whose new values equal the old ones as unchanged: then the fenced row must still be visible.
		$held = $this->value( $this->db->prepare( 'SELECT 1 FROM %i WHERE link_id = %d' . $fence_sql, array_merge( [ $this->table, $link_id ], $fence_args ) ), 'the account claim' ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.NotPrepared -- Only fixed fragments and placeholders are concatenated.

		return null !== $held;
	}

	/**
	 * Moves a row of a task to a new state, only while the task still owns it and, when given, while the run still holds the
	 * account's claim and the row is still in the state the run read.
	 *
	 * @param int                 $link_id    Link id.
	 * @param int                 $task_id    Task that must own the row.
	 * @param string              $state      New card state.
	 * @param array<string,mixed> $columns    Other columns to write (`is_created`, `last_error_code`, `last_error_text`, `last_task_id`) and, under `remote_ids`, identifiers to set (name => id) and, under `barcodes`, the whole barcode list the marketplace reports.
	 * @param Claim_Fence|null    $fence      The account claim the run must still hold, or null.
	 * @param string|null         $from_state The state the run read; the write happens only if the row still has it.
	 * @return bool False when another task owns the row now, a reset took it back, the claim was lost or the state moved on.
	 */
	public function advance( int $link_id, int $task_id, string $state, array $columns = [], ?Claim_Fence $fence = null, ?string $from_state = null ): bool {
		$remote_ids = (array) ( $columns['remote_ids'] ?? [] );
		$barcodes   = (array) ( $columns['barcodes'] ?? [] );
		unset( $columns['remote_ids'], $columns['barcodes'] );

		$columns['card_state'] = $state;
		$columns['updated_at'] = $this->format_time( $this->now() );
		$set                   = [];
		$values                = [ $this->table ];

		foreach ( $columns as $name => $value ) {
			$set[]    = null === $value ? '%i = NULL' : ( is_int( $value ) ? '%i = %d' : '%i = %s' );
			$values[] = $name;

			if ( null !== $value ) {
				$values[] = $value;
			}
		}

		$where    = 'link_id = %d AND last_task_id = %d AND card_state <> %s';
		$values[] = $link_id;
		$values[] = $task_id;
		$values[] = Link_Record::STATE_UNLINKED;

		if ( null !== $from_state ) {
			$where   .= ' AND card_state = %s';
			$values[] = $from_state;
		}

		list( $fence_sql, $fence_args ) = $this->fence_clause( $fence );

		$sql = $this->db->prepare( 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE ' . $where . $fence_sql, array_merge( $values, $fence_args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.

		return $this->atomically(
			function () use ( $sql, $link_id, $remote_ids, $barcodes ): bool {
				$changed = $this->affected( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				if ( $this->local_feed && '' !== $this->db->last_error ) {
					throw Persistence_Exception::database( 'the local feed link', (string) $this->db->last_error );
				}
				if ( 1 !== $changed ) {
					return false;
				}

				$this->write_values( $link_id, $remote_ids, $barcodes );

				return true;
			}
		);
	}

	/**
	 * Returns every barcode of a link, byte for byte, in the marketplace's order.
	 *
	 * @since 2.1.23
	 *
	 * @param int $link_id Link id.
	 * @return string[]
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function barcodes_of( int $link_id ): array {
		if ( '' === $this->barcodes_table ) {
			return [];
		}

		$barcodes = (array) $this->db->get_col( $this->db->prepare( 'SELECT barcode FROM %i WHERE link_id = %d ORDER BY position ASC', $this->barcodes_table, $link_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.

		$this->require_lookup_read( 'the barcodes of a link' );

		return array_map( 'strval', $barcodes );
	}

	/**
	 * Names the tables that hold a link's values besides its own row.
	 *
	 * @return string[]
	 */
	private function link_value_tables(): array {
		return '' === $this->barcodes_table ? [ $this->ids_table ] : [ $this->ids_table, $this->barcodes_table ];
	}

	/**
	 * Replaces the barcode list of a link. An empty list is «the answer carries none» and keeps what is stored. A barcode longer
	 * than the column is left out whole, never cut; one another link of the account holds stays with that link.
	 *
	 * @param int              $link_id    Link id.
	 * @param int              $account_id Account id of the link.
	 * @param array<int,mixed> $barcodes   Barcodes, in the marketplace's order.
	 * @return void
	 * @throws Persistence_Exception When the database refuses a write.
	 */
	private function write_barcodes( int $link_id, int $account_id, array $barcodes ): void {
		$kept = [];

		foreach ( $barcodes as $barcode ) {
			if ( is_string( $barcode ) && '' !== $barcode && mb_strlen( $barcode, 'UTF-8' ) <= self::ID_VALUE_LENGTH && ! in_array( $barcode, $kept, true ) ) {
				$kept[] = $barcode;
			}
		}

		if ( [] === $kept || '' === $this->barcodes_table ) {
			return;
		}

		$done = $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE link_id = %d', $this->barcodes_table, $link_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.

		foreach ( $kept as $position => $barcode ) {
			if ( false === $done ) {
				break;
			}

			$done = $this->db->query( $this->db->prepare( 'INSERT IGNORE INTO %i (link_id, account_id, barcode, position) VALUES (%d, %d, %s, %d)', $this->barcodes_table, $link_id, $account_id, $barcode, $position ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		}

		if ( false === $done ) {
			throw Persistence_Exception::database( 'the barcodes of link ' . $link_id, (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}
	}

	/**
	 * Writes what a link holds besides its row: its identifiers and barcodes, under the link's account. With nothing to write
	 * nothing is read, so a move of the state alone never depends on that read.
	 *
	 * @param int                      $link_id    Link id.
	 * @param array<string,int|string> $remote_ids Identifiers to set.
	 * @param array<int,mixed>         $barcodes   Barcodes that replace the link's list; an empty list keeps it.
	 * @return void
	 * @throws Persistence_Exception When the database refuses the account read or a write.
	 */
	private function write_values( int $link_id, array $remote_ids, array $barcodes ): void {
		if ( [] === $remote_ids && [] === $barcodes ) {
			return;
		}

		$account_id = $this->account_of( $link_id );

		$this->write_ids( $link_id, $account_id, $remote_ids, false );
		$this->write_barcodes( $link_id, $account_id, $barcodes );
	}

	/**
	 * Builds the `AND EXISTS (…)` clause that makes a write depend on the account claim (the form of {@see self::fill_remote_state()}).
	 *
	 * @param Claim_Fence|null $fence Claim, or null for none.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private function fence_clause( ?Claim_Fence $fence ): array {
		if ( null === $fence ) {
			return [ '', [] ];
		}

		return [
			' AND EXISTS (SELECT 1 FROM %i AS claim_owner WHERE claim_owner.account_id = %i.account_id AND claim_owner.claim_token = %s AND claim_owner.claim_until > %s)',
			[ $fence->table(), $this->table, $fence->token(), $this->format_time( $this->now() ) ],
		];
	}

	/**
	 * «Сбросить состояние» clears what a card is waiting for, without touching the marketplace. A card that was created there
	 * ({@see Link_Record::is_created()}) goes back to `created` with its article and remote ids, so every screen still reads it as
	 * linked and the next export updates the same card. Any other row goes to `unlinked`: its article and identifiers stay, so a
	 * later export looks the card up again. An archived card stays archived. Only
	 * {@see self::detach()} takes a link away. Either way the task fence and the error are cleared, so a poll still running for an
	 * old task changes nothing.
	 *
	 * With `$release`, it and the reset are one transaction: both land or neither does. It runs first, so a transaction lost with
	 * the connection leaves the card as it was before the release rather than a `submitted` row no task item speaks for.
	 *
	 * @since 2.1.26 Added `$release`.
	 * @since 2.1.49 A card that was created goes back to `created`, not to `unlinked`; an archived one stays archived.
	 *
	 * @param int           $account_id Account id.
	 * @param int[]         $link_ids   Link ids.
	 * @param callable|null $release    `function (): void`, the writes that must land together with the reset; throws on failure.
	 * @return int Rows reset.
	 * @throws Persistence_Exception With `$release`, when the database refuses the transaction, the reset or the commit.
	 */
	public function reset_state( int $account_id, array $link_ids, ?callable $release = null ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids ) {
			return 0;
		}

		$sql = $this->db->prepare(
			'UPDATE %i SET card_state = CASE WHEN card_state = %s THEN %s WHEN is_created = 1 THEN %s ELSE %s END, pending_offer_id = NULL, rename_error = NULL, rename_confirmed = 0, last_task_id = NULL, last_error_code = NULL, last_error_text = NULL, updated_at = %s WHERE account_id = %d AND kind = %s AND link_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge( [ $this->table, Link_Record::STATE_ARCHIVED, Link_Record::STATE_ARCHIVED, Link_Record::STATE_CREATED, Link_Record::STATE_UNLINKED, $this->format_time( $this->now() ), $account_id, Link_Record::KIND_OFFER ], $ids )
		);

		if ( null === $release ) {
			return $this->affected( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		}

		return $this->atomically(
			function () use ( $sql, $release ): int {
				$release();

				$reset = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.

				if ( false === $reset ) {
					throw Persistence_Exception::database( 'the reset of links', (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
				}

				return (int) $reset;
			},
			true
		);
	}

	/**
	 * Tells which of the links a reset would take to `unlinked`: the rows whose card was not created on the marketplace and that
	 * are not archived. The rest keep their link ({@see self::reset_state()}).
	 *
	 * @since 2.1.49
	 *
	 * @param int   $account_id Account id.
	 * @param int[] $link_ids   Link ids.
	 * @return int[] Link ids.
	 * @throws Persistence_Exception When the database refuses the read.
	 */
	public function unlinked_by_reset( int $account_id, array $link_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$found = $this->db->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
			$this->db->prepare(
				'SELECT link_id FROM %i WHERE account_id = %d AND kind = %s AND is_created = 0 AND card_state <> %s AND link_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->table, $account_id, Link_Record::KIND_OFFER, Link_Record::STATE_ARCHIVED ], $ids )
			)
		);

		if ( ! is_array( $found ) || '' !== (string) $this->db->last_error ) {
			throw Persistence_Exception::database( 'the links a reset takes off', (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return array_map( 'intval', $found );
	}

	/**
	 * Lists the offer rows of products: a simple product's own row, a variable product's variation rows.
	 *
	 * @param int   $account_id  Account id.
	 * @param int[] $product_ids Product or variation ids.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function offers_of( int $account_id, array $product_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		return $this->records(
			$this->db->prepare(
				'SELECT * FROM %i WHERE account_id = %d AND kind = %s AND (wc_product_id IN (' . $in . ') OR wc_parent_id IN (' . $in . ')) ORDER BY link_id ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->table, $account_id, Link_Record::KIND_OFFER ], $ids, $ids )
			)
		);
	}

	/**
	 * Lists the members of the price groups some links belong to. A price group is the offers of one account that hold the same
	 * value of one remote identifier; only an offer whose price the shop sends — a created card with price synchronisation on —
	 * is a member.
	 *
	 * A given link that is not a member, or holds no value of the identifier, brings nothing by itself. A lost read is not «these
	 * links stand alone»: a price would be sent over a card whose sizes differ.
	 *
	 * @since 2.1.26
	 *
	 * @param int    $account_id Account id.
	 * @param string $id_name    Remote identifier that ties a group.
	 * @param int[]  $link_ids   Links whose groups are wanted.
	 * @return Link_Record[] Every member of those groups, by link id.
	 * @throws Persistence_Exception When the members or their identifiers cannot be read (this class since 2.1.31).
	 */
	public function price_group_members( int $account_id, string $id_name, array $link_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( '' === $id_name || [] === $ids ) {
			return [];
		}

		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		return $this->records(
			$this->db->prepare(
				'SELECT * FROM %i WHERE account_id = %d AND kind = %s AND card_state = %s AND sync_price = 1 AND link_id IN ('
				. 'SELECT member.link_id FROM %i AS asked INNER JOIN %i AS member ON member.account_id = asked.account_id AND member.id_name = asked.id_name AND member.id_value = asked.id_value'
				. ' WHERE asked.account_id = %d AND asked.id_name = %s AND asked.id_value NOT IN (%s, %s) AND asked.link_id IN (' . $in . ')'
				. ') ORDER BY link_id ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge(
					[ $this->table, $account_id, Link_Record::KIND_OFFER, Link_Record::STATE_CREATED, $this->ids_table, $this->ids_table, $account_id, $id_name, '', '0' ],
					$ids
				)
			)
		);
	}

	/**
	 * Switches the stock or the price synchronisation of offer rows.
	 *
	 * @param int    $account_id Account id.
	 * @param int[]  $link_ids   Link ids.
	 * @param string $column     `sync_stock` or `sync_price`.
	 * @param bool   $enabled    New value.
	 * @return int Rows changed.
	 */
	public function set_sync_flag( int $account_id, array $link_ids, string $column, bool $enabled ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids || ! in_array( $column, [ 'sync_stock', 'sync_price' ], true ) ) {
			return 0;
		}

		$sql = $this->db->prepare(
			'UPDATE %i SET %i = %d, updated_at = %s WHERE account_id = %d AND kind = %s AND %i <> %d AND link_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge( [ $this->table, $column, $enabled ? 1 : 0, $this->format_time( $this->now() ), $account_id, Link_Record::KIND_OFFER, $column, $enabled ? 1 : 0 ], $ids )
		);

		$changed = $this->affected( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( $changed > 0 ) {
			do_action( 'woodev_marketplace_feed_link_changed', $this->table, $ids );
		}

		return $changed;
	}

	/**
	 * Sets the warehouse override of offer rows.
	 *
	 * @param int      $account_id   Account id.
	 * @param int[]    $link_ids     Link ids.
	 * @param int|null $warehouse_id Warehouse, or null for the account default.
	 * @return int Rows changed.
	 */
	public function set_warehouse( int $account_id, array $link_ids, ?int $warehouse_id ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids ) {
			return 0;
		}

		$value = null === $warehouse_id ? 'NULL' : '%d';
		$args  = [ $this->table ];

		if ( null !== $warehouse_id ) {
			$args[] = $warehouse_id;
		}

		$sql = $this->db->prepare(
			'UPDATE %i SET warehouse_id = ' . $value . ', updated_at = %s WHERE account_id = %d AND kind = %s AND link_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders and NULL are concatenated.
			array_merge( $args, [ $this->format_time( $this->now() ), $account_id, Link_Record::KIND_OFFER ], $ids )
		);

		$changed = $this->affected( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( $changed > 0 ) {
			do_action( 'woodev_marketplace_feed_link_changed', $this->table, $ids );
		}

		return $changed;
	}

	/**
	 * Counts offer rows by card state: the progress line of the products screen.
	 *
	 * @param int   $account_id Account id.
	 * @param int[] $link_ids   Link ids.
	 * @return array<string,int> State => rows.
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function state_counts( int $account_id, array $link_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$rows = $this->rows(
			$this->db->prepare(
				'SELECT card_state, COUNT(*) AS total FROM %i WHERE account_id = %d AND kind = %s AND link_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY card_state', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->table, $account_id, Link_Record::KIND_OFFER ], $ids )
			)
		);
		$counts = [];

		foreach ( $rows as $row ) {
			$counts[ (string) $row['card_state'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * «Снять связь» on the product tab: forgets the marketplace card of one offer row, locally. The row goes back to `unlinked` with no
	 * remote identifiers (their rows are deleted) and no article, so the product can be exported afresh or linked to another card; its switches, warehouse,
	 * price override and mapping stay. Nothing is sent to the marketplace and the card there is untouched.
	 *
	 * A row an export is submitting right now is left alone (the request carries its article).
	 *
	 * @param int           $account_id Account id.
	 * @param int           $link_id    Link id.
	 * @param callable|null $retire Receives the link and ids table before erasing the identifiers, inside the transaction.
	 * @return bool True when the row was detached.
	 */
	public function detach( int $account_id, int $link_id, ?callable $retire = null ): bool {
		$row = $this->get( $link_id );
		if ( $this->local_feed && ( null === $row || $account_id !== $row->account_id() || ! $this->can_detach( $row ) ) ) {
			return false;
		}
		$clear_admission = null !== $row && null !== $row->initial_offer_id_frozen() ? 'offer_id_frozen = 0, ' : '';
		$clear_feed = $this->local_feed ? 'feed_previous_state = NULL, ' : '';
		$sql = $this->db->prepare(
			'UPDATE %i SET card_state = %s, offer_id = NULL, ' . $clear_admission . $clear_feed . 'pending_offer_id = NULL, rename_error = NULL, rename_confirmed = 0, is_created = 0, last_task_id = NULL, last_error_code = NULL, last_error_text = NULL, updated_at = %s WHERE link_id = %d AND account_id = %d AND kind = %s AND card_state <> %s',
			$this->table,
			Link_Record::STATE_UNLINKED,
			$this->format_time( $this->now() ),
			$link_id,
			$account_id,
			Link_Record::KIND_OFFER,
			Link_Record::STATE_SUBMITTED
		);

		return $this->atomically(
			function () use ( $sql, $link_id, $retire ): bool {
				if ( 1 !== $this->affected( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
					return false;
				}

				if ( null !== $retire ) {
					$retire( $link_id, $this->ids_table );
				}

				foreach ( $this->link_value_tables() as $table ) {
					$deleted = $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE link_id = %d', $table, $link_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared here.
					if ( null !== $retire && false === $deleted ) {
						throw new Persistence_Exception( 'Could not erase the retired link identifiers.' );
					}
				}

				return true;
			},
			null !== $retire
		);
	}

	/**
	 * Deletes the rows of a product that is gone for good: its own rows in every account and, for a variable product, the rows of its
	 * variations (and the `parent` row of the group), together with their remote identifiers. The marketplace's card is untouched, so
	 * it can be imported or linked again.
	 *
	 * Two kinds of rows stay: one an export is submitting right now (its request carries the article, as for {@see self::detach()}),
	 * and a `created` card, whose archive intent the sender still needs. A managed feed position can release a created link
	 * immediately because the feed row takes over its closure and keeps its listing number.
	 *
	 * @since 2.1.8
	 *
	 * @param int           $wc_product_id Product or variation id.
	 * @param callable|null $retire        Feed adapter callback preserving listing identity within the link transaction.
	 * @param callable|null $feed_managed  Whether the feed takes over closure of a created offer.
	 * @return array<int,int> Account id by link id of every deleted row; empty when the product has no rows (one query).
	 * @throws \RuntimeException When the database refuses a write; a Persistence_Exception when it refuses the read (since 2.1.31).
	 */
	public function delete_product_rows( int $wc_product_id, ?callable $retire = null, ?callable $feed_managed = null ): array {
		$sql = $this->db->prepare(
			'SELECT link_id, account_id, card_state FROM %i WHERE (wc_product_id = %d OR wc_parent_id = %d) AND (kind = %s OR card_state NOT IN (%s, %s))',
			$this->table,
			$wc_product_id,
			$wc_product_id,
			Link_Record::KIND_PARENT,
			Link_Record::STATE_SUBMITTED,
			null === $feed_managed ? Link_Record::STATE_CREATED : Link_Record::STATE_SUBMITTED
		);
		if ( [] === $this->rows( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
			return [];
		}

		return $this->atomically(
			function () use ( $sql, $retire, $feed_managed ): array {
				// Check current state after acquiring the same row locks as the export claim.
				$rows     = $this->rows( $sql . ' FOR UPDATE' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				$released = [];
				foreach ( $rows as $row ) {
					$link_id = (int) $row['link_id'];
					if ( null !== $feed_managed && Link_Record::STATE_CREATED === $row['card_state'] && ! $feed_managed( $link_id ) ) {
						continue;
					}
					$released[ $link_id ] = (int) $row['account_id'];
				}

				if ( [] !== $released ) {
					$this->delete_locked_rows( array_keys( $released ), $retire );
				}
				return $released;
			},
			true
		);
	}

	/**
	 * Deletes one link row with its remote identifiers, whatever its state. For the sender that has just settled the archive of a
	 * card whose product is gone ({@see \Woodev\Framework\Marketplace\Flows\Link_Detacher::release_link()}).
	 *
	 * @since 2.1.8
	 *
	 * @param int           $link_id Link id.
	 * @param callable|null $retire  Feed adapter callback preserving listing identity within the link transaction.
	 * @return void
	 * @throws \RuntimeException When the database refuses a write.
	 */
	public function delete_link( int $link_id, ?callable $retire = null ): void {
		$this->atomically(
			function () use ( $link_id, $retire ): void {
				if ( null !== $retire ) {
					$this->rows( $this->db->prepare( 'SELECT link_id FROM %i WHERE link_id = %d FOR UPDATE', $this->table, $link_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
				}
				$this->delete_locked_rows( [ $link_id ], $retire );
			},
			null !== $retire
		);
	}

	/**
	 * Deletes link rows and their remote identifiers inside the caller's transaction.
	 *
	 * @param int[]         $link_ids Link ids.
	 * @param callable|null $retire   Called before erasing the identifiers.
	 * @return void
	 * @throws \RuntimeException When the database refuses a write.
	 */
	private function delete_locked_rows( array $link_ids, ?callable $retire ): void {
		$in = implode( ', ', array_fill( 0, count( $link_ids ), '%d' ) );
		if ( null !== $retire ) {
			foreach ( $link_ids as $link_id ) {
				$retire( $link_id, $this->ids_table );
			}
		}

		foreach ( array_merge( $this->link_value_tables(), [ $this->table ] ) as $table ) {
			$deleted = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
				$this->db->prepare( 'DELETE FROM %i WHERE link_id IN (' . $in . ')', array_merge( [ $table ], $link_ids ) ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			);
			if ( false === $deleted ) {
				throw new Persistence_Exception( 'The links of a deleted product could not be removed: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
			}
		}
	}

	/**
	 * Moves an offer row to another product, whole: its card, its identifiers, its switches and its overrides stay as they are.
	 * The import uses it when a simple product becomes a variable one and its card is from then on the product's first variation
	 * ({@see \Woodev\Framework\Marketplace\Flows\Group_Assembler}). Nothing is sent to the marketplace.
	 *
	 * @since 2.1.6
	 *
	 * @param int              $link_id       Link id of an offer row.
	 * @param int              $wc_product_id Product or variation the row belongs to from now on; it must have no row in that account.
	 * @param int              $wc_parent_id  Its parent product id, 0 for a simple product.
	 * @param Claim_Fence|null $fence         The account claim the run holds, or null for a row of an account the run does not hold.
	 * @return bool False when no row was moved: the claim was lost, or the row is gone or is not an offer row.
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function move_offer( int $link_id, int $wc_product_id, int $wc_parent_id, ?Claim_Fence $fence = null ): bool {
		list( $fence_sql, $fence_args ) = $this->fence_clause( $fence );

		$changed = $this->db->query(
			$this->db->prepare(
				'UPDATE %i SET wc_product_id = %d, wc_parent_id = %d, updated_at = %s WHERE link_id = %d AND kind = %s' . $fence_sql, // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->table, $wc_product_id, $wc_parent_id, $this->format_time( $this->now() ), $link_id, Link_Record::KIND_OFFER ], $fence_args )
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above; own table.

		if ( false === $changed ) {
			throw new Persistence_Exception( 'A link could not be moved to another product: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return 1 === $changed;
	}

	/**
	 * Stores the per-product settings of the product tab. Only these columns can be written here: the two switches, the oversize
	 * flag, the warehouse override and the explicit mapping. The price override has its own writer ({@see self::set_price_override()}).
	 *
	 * @param int                 $link_id Link id.
	 * @param array<string,mixed> $values  `sync_stock`, `sync_price`, `is_oversize` (bool), `warehouse_id`, `mapping_id` (int or null); absent keys stay.
	 * @return void
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function update_settings( int $link_id, array $values ): void {
		$columns = [];

		foreach ( [ 'sync_stock', 'sync_price', 'is_oversize' ] as $flag ) {
			if ( array_key_exists( $flag, $values ) ) {
				$columns[ $flag ] = $values[ $flag ] ? 1 : 0;
			}
		}

		foreach ( [ 'warehouse_id', 'mapping_id' ] as $nullable ) {
			if ( array_key_exists( $nullable, $values ) ) {
				$columns[ $nullable ] = null === $values[ $nullable ] || 0 === (int) $values[ $nullable ] ? null : (int) $values[ $nullable ];
			}
		}

		if ( [] === $columns ) {
			return;
		}

		$before = has_action( 'woodev_marketplace_feed_link_changed' ) ? $this->get( $link_id ) : null;
		$changed = false;
		if ( null !== $before ) {
			foreach ( $columns as $key => $value ) {
				$old = $before->{$key}();
				$changed = $changed || ( is_bool( $old ) ? (int) $old : $old ) !== $value;
			}
		}

		$columns['updated_at'] = $this->format_time( $this->now() );

		if ( false === $this->db->update( $this->table, $columns, [ 'link_id' => $link_id ] ) ) {
			throw new \RuntimeException( 'The product settings could not be saved.' );
		}

		if ( $changed ) {
			do_action( 'woodev_marketplace_feed_link_changed', $this->table, [ $link_id ] );
		}
	}

	/**
	 * Updates only the catalog attributes posted by a product form.
	 *
	 * @since 2.1.57
	 * @param int                                                   $link_id Link ID.
	 * @param array<string|int,array<int,array<string,mixed>>|null> $changes Attribute entries, or null to inherit.
	 * @return void
	 * @throws \RuntimeException When the link cannot be updated.
	 */
	public function update_attribute_overrides( int $link_id, array $changes ): void {
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE link_id = %d', $this->table, $link_id ), 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			if ( null === $row ) {
				break;
			}

			$old    = $row['attribute_overrides'] ?? null;
			$values = (array) Link_Record::from_row( $row )->attribute_overrides();
			$next   = $values;
			foreach ( $changes as $attribute => $entries ) {
				if ( null === $entries ) {
					unset( $next[ $attribute ] );
				} else {
					$next[ $attribute ] = $entries;
				}
			}

			if ( $next === $values ) {
				return;
			}

			$json = [] === $next ? '' : wp_json_encode( $next );
			if ( false === $json ) {
				break;
			}

			$updated = $this->format_time( $this->now() );
			// Compare the previous JSON byte-for-byte, even on a case-insensitive table.
			$sql = null === $old
				? $this->db->prepare( "UPDATE %i SET attribute_overrides = NULLIF( %s, '' ), updated_at = %s WHERE link_id = %d AND attribute_overrides IS NULL", $this->table, $json, $updated, $link_id )
				: $this->db->prepare( "UPDATE %i SET attribute_overrides = NULLIF( %s, '' ), updated_at = %s WHERE link_id = %d AND HEX( attribute_overrides ) = %s", $this->table, $json, $updated, $link_id, strtoupper( bin2hex( (string) $old ) ) );
			$saved = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both alternatives are prepared above.

			if ( 1 === $saved ) {
				do_action( 'woodev_marketplace_feed_link_changed', $this->table, [ $link_id ] );
				return;
			}
			if ( false === $saved ) {
				break;
			}
		}

		throw new \RuntimeException( 'The product catalog values could not be saved.' );
	}

	/**
	 * Tells whether another row of the account already owns an article or has been asked to change to it. A change that the marketplace
	 * refused (it carries its error) no longer holds the article.
	 *
	 * @since 2.1.13
	 *
	 * @param int    $account_id     Account id.
	 * @param string $offer_id       Article.
	 * @param int    $except_link_id The row that wants the article (0 for none).
	 * @return bool
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function offer_id_is_taken( int $account_id, string $offer_id, int $except_link_id ): bool {
		$found = $this->value(
			$this->db->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
				'SELECT link_id FROM %i WHERE account_id = %d AND link_id <> %d AND offer_id = %s LIMIT 1',
				$this->table,
				$account_id,
				$except_link_id,
				$offer_id
			)
		);

		return ( null !== $found && '' !== $found ) || $this->offer_id_is_reserved( $account_id, $offer_id, $except_link_id );
	}

	/**
	 * Records that the merchant changed the article of a card the marketplace knows. Nothing is sent here: the rename job does. A row whose
	 * card is not on the marketplace yet (or one that already carries this article) is left alone, and so is any row when another row of the
	 * account holds the article or waits for it ({@see self::offer_id_is_taken()}, asked under the account's article lock).
	 *
	 * @since 2.1.13
	 *
	 * @param int    $account_id Account id.
	 * @param int    $link_id    Link id.
	 * @param string $offer_id   The new article.
	 * @return bool True when the row now waits for the change.
	 * @throws \RuntimeException When the database refuses a read or the write, or the article lock is not granted.
	 */
	public function request_offer_id_rename( int $account_id, int $link_id, string $offer_id ): bool {
		$sql = $this->db->prepare(
			'UPDATE %i SET pending_offer_id = %s, rename_error = NULL, rename_confirmed = 0, updated_at = %s WHERE link_id = %d AND account_id = %d AND kind = %s AND offer_id IS NOT NULL AND offer_id <> %s AND card_state IN (' . $this->placeholders( Link_Record::RENAMEABLE_STATES ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge( [ $this->table, $offer_id, $this->format_time( $this->now() ), $link_id, $account_id, Link_Record::KIND_OFFER, $offer_id ], Link_Record::RENAMEABLE_STATES )
		);

		return $this->article_lock->run(
			$account_id,
			function () use ( $account_id, $link_id, $offer_id, $sql ): bool {
				if ( $this->offer_id_is_taken( $account_id, $offer_id, $link_id ) ) {
					return false;
				}

				return 1 === $this->affected_or_fail( $sql, 'The article change could not be saved.' );
			}
		);
	}

	/**
	 * Lists the rows of an account that wait for the marketplace to change their article (oldest first).
	 *
	 * @since 2.1.13
	 *
	 * @param int $account_id Account id.
	 * @param int $limit      Most rows.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function pending_offer_id_renames( int $account_id, int $limit ): array {
		return $this->records(
			$this->db->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
				'SELECT * FROM %i WHERE account_id = %d AND kind = %s AND offer_id IS NOT NULL AND pending_offer_id IS NOT NULL AND ( rename_error IS NULL OR rename_confirmed = 1 ) AND card_state IN (' . $this->placeholders( Link_Record::RENAMEABLE_STATES ) . ') ORDER BY link_id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->table, $account_id, Link_Record::KIND_OFFER ], Link_Record::RENAMEABLE_STATES, [ max( 1, $limit ) ] )
			)
		);
	}

	/**
	 * Tells whether an account has a row that waits for the marketplace to change its article, so a job is worth queueing.
	 *
	 * @since 2.1.13
	 *
	 * @param int $account_id Account id.
	 * @return bool
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function has_pending_offer_id_renames( int $account_id ): bool {
		return [] !== $this->pending_offer_id_renames( $account_id, 1 );
	}

	/**
	 * Moves a row to the article the marketplace confirmed. This is the one statement that changes `offer_id` after the export, so the
	 * unique `(account_id, offer_id)` index decides a clash and the row is never half-moved: the old article, the request waiting for it and its
	 * error are all replaced together.
	 *
	 * A request for yet another article that the merchant made while this one was on its way is kept.
	 *
	 * @since 2.1.13
	 *
	 * @param int    $link_id Link id.
	 * @param string $previous  The article the row carried when the request left.
	 * @param string $confirmed The article the marketplace now knows the card by.
	 * @return string `done`, `gone` (the row no longer carries `$previous`: it was detached or deleted), `taken` (another row of the account holds `$confirmed`) or `error` (the database refused; the row is unchanged).
	 */
	public function finish_offer_id_rename( int $link_id, string $previous, string $confirmed ): string {
		$sql = $this->db->prepare(
			'UPDATE %i SET offer_id = %s, rename_error = CASE WHEN pending_offer_id = %s THEN NULL ELSE rename_error END, rename_confirmed = CASE WHEN pending_offer_id = %s THEN 0 ELSE rename_confirmed END, pending_offer_id = CASE WHEN pending_offer_id = %s THEN NULL ELSE pending_offer_id END, updated_at = %s WHERE link_id = %d AND offer_id = %s',
			$this->table,
			$confirmed,
			$confirmed,
			$confirmed,
			$confirmed,
			$this->format_time( $this->now() ),
			$link_id,
			$previous
		);

		$changed = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.

		if ( false !== $changed ) {
			return 1 === (int) $changed ? 'done' : 'gone';
		}

		return $this->refused_rename_outcome( $link_id, $previous, $confirmed );
	}

	/**
	 * Asks the table why the statement of a rename failed, because a database error must never read as «the link is gone».
	 *
	 * @param int    $link_id   Link id.
	 * @param string $previous  The article the row carried when the request left.
	 * @param string $confirmed The article the marketplace now knows the card by.
	 * @return string `gone`, `taken` or `error`, as {@see self::finish_offer_id_rename()} answers; `error` too when the table cannot be read.
	 */
	private function refused_rename_outcome( int $link_id, string $previous, string $confirmed ): string {
		try {
			$row = $this->get( $link_id );

			if ( null === $row || $row->offer_id() !== $previous ) {
				return 'gone';
			}

			$holder = $this->find_by_offer_id( $row->account_id(), $confirmed );
		} catch ( Persistence_Exception $e ) {
			return 'error';
		}

		return null !== $holder && $holder->link_id() !== $link_id ? 'taken' : 'error';
	}

	/**
	 * Remembers that the marketplace already changed the card, when the shop's own move failed: the request is not sent again, the row keeps the
	 * destination and an error the merchant can read, and the move is retried.
	 *
	 * @since 2.1.13
	 *
	 * @param int    $link_id  Link id.
	 * @param string $offer_id The article the marketplace confirmed.
	 * @param string $text     What the merchant reads.
	 * @return bool False when the row no longer waits for that article.
	 */
	public function confirm_offer_id_rename( int $link_id, string $offer_id, string $text ): bool {
		$sql = $this->db->prepare(
			'UPDATE %i SET rename_confirmed = 1, rename_error = %s, updated_at = %s WHERE link_id = %d AND pending_offer_id = %s',
			$this->table,
			$text,
			$this->format_time( $this->now() ),
			$link_id,
			$offer_id
		);

		return 1 === $this->affected( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
	}

	/**
	 * Puts every change of an account that waits and has not been refused into the failed state with one text, when the job that would have sent
	 * them stops for good (a refused key, a lapsed licence, a put-off ceiling, a request that cannot be repeated). A change the marketplace already
	 * confirmed is left to its retry.
	 *
	 * @since 2.1.13
	 *
	 * @param int    $account_id Account id.
	 * @param string $text       What the merchant reads.
	 * @return int Rows changed.
	 */
	public function fail_waiting_offer_id_renames( int $account_id, string $text ): int {
		return $this->affected( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			$this->db->prepare(
				'UPDATE %i SET rename_error = %s, updated_at = %s WHERE account_id = %d AND pending_offer_id IS NOT NULL AND rename_error IS NULL',
				$this->table,
				'' === $text ? '-' : $text,
				$this->format_time( $this->now() ),
				$account_id
			)
		);
	}

	/**
	 * Lists the rows that wait for a change while their card is not in a state the marketplace can rename (an update is being exported, or the
	 * card was refused).
	 *
	 * @since 2.1.13
	 *
	 * @param int $account_id Account id.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function waiting_offer_id_renames_not_ready( int $account_id ): array {
		return $this->records(
			$this->db->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
				'SELECT * FROM %i WHERE account_id = %d AND kind = %s AND pending_offer_id IS NOT NULL AND rename_error IS NULL AND card_state NOT IN (' . $this->placeholders( Link_Record::RENAMEABLE_STATES ) . ') ORDER BY link_id ASC',
				array_merge( [ $this->table, $account_id, Link_Record::KIND_OFFER ], Link_Record::RENAMEABLE_STATES )
			)
		);
	}

	/**
	 * Finds the row an article belongs to: the one that carries it, else the one a change that waits for the marketplace has reserved it for.
	 * The export's «who holds this article» question and the linking of existing cards ask this, so a destination is never given away.
	 *
	 * @since 2.1.13
	 *
	 * @param int    $account_id Account id.
	 * @param string $offer_id   Article.
	 * @return Link_Record|null
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function owner_of_article( int $account_id, string $offer_id ): ?Link_Record {
		$carrier = $this->find_by_offer_id( $account_id, $offer_id );

		if ( null !== $carrier || '' === $offer_id ) {
			return $carrier;
		}

		return $this->one(
			$this->db->prepare( 'SELECT * FROM %i WHERE account_id = %d AND pending_offer_id = %s AND ( rename_error IS NULL OR rename_confirmed = 1 ) LIMIT 1', $this->table, $account_id, $offer_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		);
	}

	/**
	 * Tells whether another row has been asked to change to an article and the marketplace has not refused it: the article is spoken for, so no
	 * product may be given it. {@see self::offer_id_is_taken()} adds the rows that already carry it. Every statement that assigns an article asks this.
	 *
	 * @since 2.1.13
	 *
	 * @param int    $account_id     Account id.
	 * @param string $offer_id       Article.
	 * @param int    $except_link_id The row that wants the article (0 for none).
	 * @return bool
	 * @throws Persistence_Exception When the database refused a read (since 2.1.31).
	 */
	public function offer_id_is_reserved( int $account_id, string $offer_id, int $except_link_id = 0 ): bool {
		if ( '' === $offer_id ) {
			return false;
		}

		$found = $this->value(
			$this->db->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
				'SELECT link_id FROM %i WHERE account_id = %d AND link_id <> %d AND pending_offer_id = %s AND ( rename_error IS NULL OR rename_confirmed = 1 ) LIMIT 1',
				$this->table,
				$account_id,
				$except_link_id,
				$offer_id
			)
		);

		return null !== $found && '' !== $found;
	}

	/**
	 * Keeps what the marketplace answered when it refused a change. The row keeps its old article.
	 *
	 * @since 2.1.13
	 *
	 * @param int    $link_id Link id.
	 * @param string $offer_id The article that was refused.
	 * @param string $text     The marketplace's answer, as the merchant should read it.
	 * @return bool False when the row no longer waits for that article.
	 */
	public function fail_offer_id_rename( int $link_id, string $offer_id, string $text ): bool {
		$sql = $this->db->prepare(
			'UPDATE %i SET rename_error = %s, rename_confirmed = 0, updated_at = %s WHERE link_id = %d AND pending_offer_id = %s',
			$this->table,
			'' === $text ? '-' : $text,
			$this->format_time( $this->now() ),
			$link_id,
			$offer_id
		);

		return 1 === $this->affected( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
	}

	/**
	 * Drops a waiting or refused change of the article (the merchant typed the current article back).
	 *
	 * @since 2.1.13
	 *
	 * @param int $link_id Link id.
	 * @return void
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function clear_offer_id_rename( int $link_id ): void {
		$this->affected_or_fail(
			$this->db->prepare( 'UPDATE %i SET pending_offer_id = NULL, rename_error = NULL, rename_confirmed = 0, updated_at = %s WHERE link_id = %d', $this->table, $this->format_time( $this->now() ), $link_id ),
			'The article change could not be cleared.'
		);
	}

	/**
	 * Runs a write and returns the rows it changed.
	 *
	 * @param string $sql     Prepared statement.
	 * @param string $failure What to say when the database refuses it.
	 * @return int
	 * @throws \RuntimeException When the database refuses the write.
	 */
	private function affected_or_fail( string $sql, string $failure ): int {
		$changed = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared by the caller.

		if ( false === $changed ) {
			throw new Persistence_Exception( $failure . ' ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return (int) $changed;
	}

	/**
	 * Builds the placeholders of a list of strings.
	 *
	 * @param string[] $values Values.
	 * @return string
	 */
	private function placeholders( array $values ): string {
		return implode( ', ', array_fill( 0, count( $values ), '%s' ) );
	}

	/**
	 * Reads one row by link id.
	 *
	 * @param int $link_id Link id.
	 * @return Link_Record|null
	 * @throws Persistence_Exception When the database refused the read (since 2.1.31).
	 */
	public function get( int $link_id ): ?Link_Record {
		return $this->one( $this->db->prepare( 'SELECT * FROM %i WHERE link_id = %d', $this->table, $link_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
	}

	/**
	 * Stores the link's price rule override, in its canonical form. Nothing else of the row changes.
	 *
	 * @param int                      $link_id  Link id.
	 * @param array<string,mixed>|null $override `{ price: {kind, value}, old_price: {...}, min_price: {...} }`; null or empty clears it.
	 * @return void
	 * @throws \RuntimeException When the database refuses the write. A malformed override throws `InvalidArgumentException` first.
	 */
	public function set_price_override( int $link_id, ?array $override ): void {
		$canonical = Price_Override::from_array( $override )->to_array();
		$before    = has_action( 'woodev_marketplace_feed_link_changed' ) ? $this->get( $link_id ) : null;
		$updated   = $this->db->update(
			$this->table,
			[
				'price_rule_override' => null === $canonical ? null : (string) wp_json_encode( $canonical ),
				'updated_at'          => $this->format_time( $this->now() ),
			],
			[ 'link_id' => $link_id ]
		);

		if ( false === $updated ) {
			throw new \RuntimeException( 'The price override could not be saved.' );
		}

		if ( null !== $before && $canonical !== $before->price_rule_override() ) {
			do_action( 'woodev_marketplace_feed_link_changed', $this->table, [ $link_id ] );
		}
	}

	/**
	 * Reads the stored error of a row.
	 *
	 * @param int $link_id Link id.
	 * @return array{code:string,text:string}
	 */
	public function last_error( int $link_id ): array {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT last_error_code, last_error_text, offer_id FROM %i WHERE link_id = %d', $this->table, $link_id ), 'ARRAY_A' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.

		if ( null !== $this->feed && '' !== (string) ( $row['offer_id'] ?? '' ) ) {
			$errors = $this->feed->errors( [ $link_id => (string) $row['offer_id'] ] );
			if ( isset( $errors[ $link_id ] ) ) {
				return [
					'code' => 'feed_rebuild_failed',
					'text' => $errors[ $link_id ],
				];
			}
		}

		return [
			'code' => (string) ( is_array( $row ) ? $row['last_error_code'] : '' ),
			'text' => (string) ( is_array( $row ) ? $row['last_error_text'] : '' ),
		];
	}

	/**
	 * Columns {@see self::save()} writes for a shared link value.
	 *
	 * @param Product_Link $link Link.
	 * @return array<string,mixed>
	 */
	private function shared_columns( Product_Link $link ): array {
		$columns = [
			'offer_id'        => $link->seller_sku(),
			'wc_parent_id'    => $link->wc_parent_id(),
			'card_state'      => $link->state(),
			'is_created'      => $link->is_created() ? 1 : 0,
			'warehouse_id'    => $link->warehouse_id(),
		];

		foreach ( self::FLAG_COLUMNS as $flag ) {
			$columns[ $flag ] = $link->flag( $flag ) ? 1 : 0;
		}

		return $columns;
	}

	/**
	 * Projects a record onto the shared link value.
	 *
	 * @param Link_Record $record Row.
	 * @return Product_Link
	 */
	public function to_product_link( Link_Record $record ): Product_Link {
		return new Product_Link(
			$record->account_id(),
			$record->wc_product_id(),
			$record->wc_parent_id(),
			(string) $record->offer_id(),
			$record->remote_ids(),
			$record->card_state(),
			[
				'sync_stock'  => $record->sync_stock(),
				'sync_price'  => $record->sync_price(),
				'is_oversize' => $record->is_oversize(),
			],
			$record->warehouse_id(),
			$record->link_id()
		);
	}

	/**
	 * Longest identifier name and value the `link_ids` columns hold.
	 *
	 * @var int
	 */
	private const ID_NAME_LENGTH  = 32;
	private const ID_VALUE_LENGTH = 191;

	/**
	 * Runs a write that touches the link and its identifiers as one unit: both land or neither does.
	 *
	 * A refused `START TRANSACTION` is ignored and the writes go on one by one: the jobs that move a link from state to state must
	 * not stop half way for it. A caller whose writes are only safe together passes `$must_begin`.
	 *
	 * @param callable $work       The writes; whatever it returns is returned. An exception rolls back and goes up.
	 * @param bool     $must_begin Whether a transaction that cannot begin stops the writes.
	 * @return mixed
	 * @throws Persistence_Exception When the commit fails, or with `$must_begin` when the transaction cannot begin.
	 */
	private function atomically( callable $work, bool $must_begin = false ) {
		if ( false === $this->db->query( 'START TRANSACTION' ) && $must_begin ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables.
			throw Persistence_Exception::database( 'a link in a transaction', (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		try {
			$result = $work();
		} catch ( \Throwable $exception ) {
			$this->db->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables.

			throw $exception;
		}

		if ( false === $this->db->query( 'COMMIT' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables.
			throw Persistence_Exception::database( 'the identifiers of a link', (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return $result;
	}

	/**
	 * Writes the identifiers of a link.
	 *
	 * @param int                      $link_id    Link id.
	 * @param int                      $account_id Account id of the link.
	 * @param array<string,int|string> $ids        Name => identifier; an empty one is «not known yet» and is skipped.
	 * @param bool                     $keep_known True keeps an identifier the link already has; false sets it.
	 * @return void
	 * @throws \InvalidArgumentException When a name or value does not fit its column.
	 * @throws Persistence_Exception     When the database refuses a write.
	 */
	private function write_ids( int $link_id, int $account_id, array $ids, bool $keep_known ): void {
		foreach ( Link_Record::clean_ids( $ids ) as $name => $value ) {
			if ( strlen( (string) $name ) > self::ID_NAME_LENGTH || strlen( (string) $value ) > self::ID_VALUE_LENGTH ) {
				throw new \InvalidArgumentException( 'A remote identifier does not fit its column.' );
			}

			$type = is_int( $value ) ? 'i' : 's';

			if ( $keep_known ) {
				$done = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
					$this->db->prepare( 'INSERT IGNORE INTO %i (link_id, account_id, id_name, id_value, id_type) VALUES (%d, %d, %s, %s, %s)', $this->ids_table, $link_id, $account_id, (string) $name, (string) $value, $type )
				);
			} else {
				$done = $this->db->replace(
					$this->ids_table,
					[
						'link_id'    => $link_id,
						'account_id' => $account_id,
						'id_name'    => (string) $name,
						'id_value'   => (string) $value,
						'id_type'    => $type,
					]
				);
			}

			if ( false === $done ) {
				throw Persistence_Exception::database( 'the identifier ' . $name . ' of link ' . $link_id, (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
			}
		}
	}

	/**
	 * Reads the account of a link.
	 *
	 * @param int $link_id Link id.
	 * @return int 0 when the link does not exist.
	 * @throws Persistence_Exception When the database refused the read: account 0 would pass the reservation check and own the identifiers.
	 */
	private function account_of( int $link_id ): int {
		return (int) $this->value( $this->db->prepare( 'SELECT account_id FROM %i WHERE link_id = %d', $this->table, $link_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
	}

	/**
	 * Builds the records of rows of the links table, with their identifiers read in one query.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows of the links table (with `link_id`).
	 * @return Link_Record[] The identifiers of a record are in the order of their names.
	 * @throws Persistence_Exception When the database refused to read the identifiers.
	 */
	private function with_ids( array $rows ): array {
		if ( [] === $rows ) {
			return [];
		}

		$link_ids = array_map( 'intval', array_column( $rows, 'link_id' ) );
		$found    = $this->db->get_results(
			$this->db->prepare(
				'SELECT link_id, id_name, id_value, id_type FROM %i WHERE link_id IN (' . implode( ', ', array_fill( 0, count( $link_ids ), '%d' ) ) . ') ORDER BY link_id ASC, id_name ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->ids_table ], $link_ids )
			),
			'ARRAY_A'
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.

		$this->require_lookup_read();

		$by_link = [];

		foreach ( is_array( $found ) ? $found : [] as $id ) {
			$by_link[ (int) $id['link_id'] ][ (string) $id['id_name'] ] = 'i' === $id['id_type'] ? (int) $id['id_value'] : (string) $id['id_value'];
		}

		return array_map(
			static function ( array $row ) use ( $by_link ): Link_Record {
				$row['remote_ids'] = $by_link[ (int) $row['link_id'] ] ?? [];

				return Link_Record::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Reads one row.
	 *
	 * @param string $sql Prepared statement.
	 * @return Link_Record|null Null when there is no such row.
	 * @throws Persistence_Exception When the database refused to read the row or its identifiers.
	 */
	private function one( string $sql ): ?Link_Record {
		$row = $this->db->get_row( $sql, 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared by the caller.

		$this->require_lookup_read();

		if ( ! is_array( $row ) ) {
			return null;
		}

		return $this->with_ids( [ $row ] )[0];
	}

	/**
	 * Reads rows.
	 *
	 * @param string $sql Prepared statement.
	 * @return array<int,array<string,mixed>>
	 * @throws Persistence_Exception When the database refused the read.
	 */
	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared by the caller.

		$this->require_lookup_read();

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Reads rows of the links table as records with their identifiers.
	 *
	 * @param string $sql Prepared statement.
	 * @return Link_Record[]
	 * @throws Persistence_Exception When the database refused to read the rows or their identifiers.
	 */
	private function records( string $sql ): array {
		return $this->with_ids( $this->rows( $sql ) );
	}

	/**
	 * Reads one value.
	 *
	 * @param string $sql  Prepared statement.
	 * @param string $what What is being read, for the log.
	 * @return string|null Null when there is no row.
	 * @throws Persistence_Exception When the database refused the read.
	 */
	private function value( string $sql, string $what = 'a product link' ) {
		$value = $this->db->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared by the caller.

		$this->require_lookup_read( $what );

		return $value;
	}

	/**
	 * Stops when the last read of the store failed. A failed read answers with nothing, as a missing link does; only the error
	 * tells them apart, and «no link» would finish a marketplace order that took no stock (#2088).
	 *
	 * @param string $what What was being read, for the log.
	 * @return void
	 * @throws Persistence_Exception When the read failed.
	 */
	private function require_lookup_read( string $what = 'a product link' ): void {
		if ( '' !== (string) $this->db->last_error ) {
			throw Persistence_Exception::read( $what, (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}
	}

	/**
	 * Runs a write and returns the number of rows it changed.
	 *
	 * @param string $sql Prepared statement.
	 * @return int
	 */
	private function affected( string $sql ): int {
		$changed = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared by the caller.

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Current Unix time.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}

	/**
	 * Formats a Unix time for a datetime column (UTC).
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private function format_time( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}
}
