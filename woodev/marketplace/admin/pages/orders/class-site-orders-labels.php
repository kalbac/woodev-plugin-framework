<?php
/**
 * What the «Заказы» table knows about the labels of its rows, and the way it asks for them.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Orders;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Data\Wpdb_Label_Store;
use Woodev\Framework\Marketplace\Flows\Label_Bundle;
use Woodev\Framework\Marketplace\Ledger\Async_Task;

defined( 'ABSPATH' ) || exit;

/**
 * A local, read-only look at the label tasks and documents of an account (the tables {@see Wpdb_Label_Store} writes), keyed by the
 * posting number a label was made for; and the one write the table makes, which is asking for a set of labels.
 *
 * Only the recent past is read, and only the documents and tasks that name one of the asked posting numbers: a busy account's own
 * newest rows say nothing about the page on screen. A document is kept {@see Wpdb_Label_Store::KEEP_DAYS} days and a task that is
 * still open after a day is expired, so older rows are either gone or not news. The read is bounded ({@see self::LIMIT} rows of each)
 * and never calls the marketplace. A download can walk older batches of documents until its exact set is found.
 *
 * A document counts only for precisely the set it was made for: one order's label is a document of that order alone, never a
 * file of a batch that also holds it (since 2.1.51). A batch file is downloaded by asking for the same set again.
 *
 * The state of a posting number is `document_id` (the newest ready document of that number alone, 0 for none), `open_task` (the id of the
 * label task that is being made now, 0 for none) and `failure` (what the merchant is told when the newest task for it ended without
 * a document, empty for none).
 *
 * @since 2.1.5
 */
final class Site_Orders_Labels {
	/**
	 * Most documents and most tasks one read looks at.
	 */
	private const LIMIT = 300;

	/**
	 * How long an unsuccessful task is still worth telling about, in seconds.
	 */
	private const FAILURE_WINDOW = DAY_IN_SECONDS;

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Full name of the tasks table.
	 *
	 * @var string
	 */
	private $tasks;

	/**
	 * Full name of the documents table.
	 *
	 * @var string
	 */
	private $documents;

	/**
	 * The download address of a document: `function ( int $document_id ): string`.
	 *
	 * @var callable
	 */
	private $url;

	/**
	 * Asks the marketplace for labels and queues the poll: `function ( Account $account, string[] $keys ): int`, the local task id (0
	 * when the labels came at once).
	 *
	 * @var callable
	 */
	private $request;

	/**
	 * Returns the Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * The label format of an account: `function ( int $account_id ): string`; null for a marketplace with one format.
	 *
	 * @var callable|null
	 */
	private $format_of;

	/**
	 * Creates the labels part.
	 *
	 * @since 2.1.5
	 *
	 * @param \wpdb         $db        Database.
	 * @param string        $tasks     Full name of the tasks table.
	 * @param string        $documents Full name of the documents table.
	 * @param callable      $url       `function ( int $document_id ): string`, the address a document is downloaded from.
	 * @param callable      $request   `function ( Account $account, string[] $keys ): int`, asks for labels and returns the task id.
	 * @param callable|null $clock     Returns the Unix time; the system clock when null.
	 * @param callable|null $format_of `function ( int $account_id ): string`, the format the account's labels are made in now (since
	 *                                 2.1.28): a document of another one does not count. Null counts every document.
	 */
	public function __construct( \wpdb $db, string $tasks, string $documents, callable $url, callable $request, ?callable $clock = null, ?callable $format_of = null ) {
		$this->db        = $db;
		$this->tasks     = $tasks;
		$this->documents = $documents;
		$this->url       = $url;
		$this->request   = $request;
		$this->clock     = $clock ?? 'time';
		$this->format_of = $format_of;
	}

	/**
	 * The state of each posting number: the state of a number nobody made labels for is all empty.
	 *
	 * @since 2.1.5
	 * @since 2.1.51 `document_id` is a document of that number alone; a batch file that also holds it does not count.
	 *
	 * @param int      $account_id Account.
	 * @param string[] $keys       Posting numbers.
	 * @return array<string,array{document_id:int,open_task:int,failure:string}> By posting number, for every number asked.
	 */
	public function states( int $account_id, array $keys ): array {
		$states = [];
		$wanted = array_flip( $keys );

		foreach ( $keys as $key ) {
			$states[ $key ] = self::none();
		}

		foreach ( $this->recent_documents( $account_id, $this->singles( $keys ) ) as $document ) {
			$key = $document['keys'][0] ?? '';

			if ( isset( $wanted[ $key ] ) && 0 === $states[ $key ]['document_id'] ) {
				$states[ $key ]['document_id'] = $document['id'];
			}
		}

		return $this->with_tasks( $account_id, $keys, $states );
	}

	/**
	 * Open label tasks by posting number, without reading any stored documents.
	 *
	 * @since 2.1.50
	 *
	 * @param int      $account_id Account.
	 * @param string[] $keys       Posting numbers.
	 * @return array<string,int> Local task id; 0 when the newest task is not open.
	 */
	public function open_tasks( int $account_id, array $keys ): array {
		$states = $this->with_tasks( $account_id, $keys, array_fill_keys( $keys, self::none() ) );

		return array_map(
			static function ( array $state ): int {
				return $state['open_task'];
			},
			$states
		);
	}

	/**
	 * Adds each posting's newest task to the states already read.
	 *
	 * @param int                                                               $account_id Account.
	 * @param string[]                                                          $keys       Posting numbers.
	 * @param array<string,array{document_id:int,open_task:int,failure:string}> $states State before tasks.
	 * @return array<string,array{document_id:int,open_task:int,failure:string}>
	 */
	private function with_tasks( int $account_id, array $keys, array $states ): array {
		$wanted = array_flip( $keys );
		$seen   = [];

		foreach ( $this->recent_tasks( $account_id, $keys ) as $task ) {
			foreach ( array_intersect_key( array_flip( $task['keys'] ), $wanted ) as $key => $unused ) {
				if ( isset( $seen[ $key ] ) ) {
					continue; // Only the newest task of a number says anything.
				}

				$seen[ $key ] = true;
				$states[ $key ] = $this->task_state( $states[ $key ], $task );
			}
		}

		return $states;
	}

	/**
	 * The newest ready document made for precisely these posting numbers, in any order.
	 *
	 * @since 2.1.5
	 * @since 2.1.51 Only a document of exactly this set counts: a batch that also holds other numbers is not one order's label.
	 *
	 * @param int      $account_id Account.
	 * @param string[] $keys       Posting numbers.
	 * @return int Document id; 0 when there is none.
	 */
	public function covering( int $account_id, array $keys ): int {
		$before = 0;

		do {
			$documents = $this->recent_documents( $account_id, $this->naming( 'external_keys', $keys, true ), $before );

			foreach ( $documents as $document ) {
				$before = $document['id'];

				if ( [] === array_diff( $keys, $document['keys'] ) && [] === array_diff( $document['keys'], $keys ) ) {
					return $document['id'];
				}
			}

			$more = count( $documents ) === self::LIMIT;
		} while ( $more );

		return 0;
	}

	/**
	 * The address a document is downloaded from.
	 *
	 * @since 2.1.5
	 *
	 * @param int $document_id Document id.
	 * @return string
	 */
	public function url( int $document_id ): string {
		return (string) call_user_func( $this->url, $document_id );
	}

	/**
	 * Whether a document is a page the browser shows (a sheet of stickers to print) rather than a file it saves.
	 *
	 * @since 2.1.28
	 *
	 * @param int $document_id Document id.
	 * @return bool
	 */
	public function is_page( int $document_id ): bool {
		$type = (string) $this->db->get_var(
			$this->db->prepare( 'SELECT content_type FROM %i WHERE document_id = %d', $this->documents, $document_id ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table, read fresh.
		);

		return Label_Bundle::SHEET_TYPE === Wpdb_Label_Store::media_type( $type );
	}

	/**
	 * Asks the marketplace for the labels of postings and queues the poll that collects them.
	 *
	 * @since 2.1.5
	 *
	 * @param Account  $account Account the postings belong to.
	 * @param string[] $keys    Posting numbers.
	 * @return int Local task id; 0 when the labels came at once and their document is stored.
	 * @throws \Woodev\Framework\Marketplace\Flows\Label_Exception With a sentence for the merchant.
	 * @throws \Throwable When the marketplace failed in another way.
	 */
	public function request( Account $account, array $keys ): int {
		return (int) call_user_func( $this->request, $account, $keys );
	}

	/**
	 * The state of a number nobody made labels for.
	 *
	 * @since 2.1.5
	 *
	 * @return array{document_id:int,open_task:int,failure:string}
	 */
	public static function none(): array {
		return [
			'document_id' => 0,
			'open_task'   => 0,
			'failure'     => '',
		];
	}

	/**
	 * Applies the newest task of a number to its state.
	 *
	 * @param array{document_id:int,open_task:int,failure:string}      $state State so far.
	 * @param array{id:int,status:string,message:string,keys:string[]} $task  Newest task of the number.
	 * @return array{document_id:int,open_task:int,failure:string}
	 */
	private function task_state( array $state, array $task ): array {
		if ( in_array( $task['status'], [ Async_Task::STATUS_SUBMITTED, Async_Task::STATUS_POLLING ], true ) ) {
			$state['open_task'] = $task['id'];
		} elseif ( in_array( $task['status'], [ Async_Task::STATUS_FAILED, Async_Task::STATUS_EXPIRED ], true ) && 0 === $state['document_id'] ) {
			$state['failure'] = '' === $task['message'] ? __( 'Маркетплейс не смог подготовить этикетки.', 'woodev-plugin-framework' ) : $task['message'];
		}

		return $state;
	}

	/**
	 * Ready documents in the account's current format that match a `WHERE` part, newest first. A set lookup requires every key in
	 * SQL, so newer single labels cannot bury its document; if full supersets fill the batch, covering() continues before its last
	 * id. A state lookup asks for single-number documents only, so newer batches cannot bury a single label.
	 *
	 * @param int                             $account_id Account.
	 * @param array{sql:string,args:string[]} $names      From naming() or singles(); empty `args` read nothing.
	 * @param int                             $before     Read older documents; 0 starts at the newest.
	 * @return array<int,array{id:int,keys:string[]}>
	 */
	private function recent_documents( int $account_id, array $names, int $before = 0 ): array {
		if ( [] === $names['args'] ) {
			return [];
		}

		$suffix = null === $this->format_of ? '' : Wpdb_Label_Store::format_suffix( (string) call_user_func( $this->format_of, $account_id ) );
		$older  = $before > 0 ? ' AND document_id < %d' : '';
		$rows   = $this->db->get_results(
			$this->db->prepare(
				'SELECT document_id, external_keys FROM %i WHERE account_id = %d AND created_at >= %s AND content_type LIKE %s AND (' . $names['sql'] . ')' . $older . ' ORDER BY document_id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders only.
				...array_merge(
					[ $this->documents, $account_id, $this->stamp( $this->now() - Wpdb_Label_Store::KEEP_DAYS * DAY_IN_SECONDS ), '%' . $this->db->esc_like( $suffix ) ],
					$names['args'],
					$before > 0 ? [ $before ] : [],
					[ self::LIMIT ]
				)
			), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table, read fresh.
			'ARRAY_A'
		);
		$out    = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = [
				'id'   => (int) $row['document_id'],
				'keys' => self::keys( json_decode( (string) $row['external_keys'], true ) ),
			];
		}

		return $out;
	}

	/**
	 * Label tasks of the account from the last day that name any of the posting numbers, newest first.
	 *
	 * @param int      $account_id Account.
	 * @param string[] $keys       Posting numbers.
	 * @return array<int,array{id:int,status:string,message:string,keys:string[]}>
	 */
	private function recent_tasks( int $account_id, array $keys ): array {
		if ( [] === $keys ) {
			return [];
		}

		$names = $this->naming( 'result', $keys );
		$rows  = $this->db->get_results(
			$this->db->prepare(
				'SELECT task_id, status, result FROM %i WHERE account_id = %d AND kind = %s AND submitted_at >= %s AND (' . $names['sql'] . ') ORDER BY task_id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders only.
				...array_merge(
					[ $this->tasks, $account_id, Async_Task::KIND_LABEL, $this->stamp( $this->now() - self::FAILURE_WINDOW ) ],
					$names['args'],
					[ self::LIMIT ]
				)
			), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table, read fresh.
			'ARRAY_A'
		);
		$out   = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$result = json_decode( (string) $row['result'], true );
			$result = is_array( $result ) ? $result : [];

			$out[] = [
				'id'      => (int) $row['task_id'],
				'status'  => (string) $row['status'],
				'message' => trim( (string) ( $result[ Wpdb_Label_Store::RESULT_MESSAGE ] ?? '' ) ),
				'keys'    => self::keys( $result[ Wpdb_Label_Store::RESULT_EXTERNAL_KEYS ] ?? [] ),
			];
		}

		return $out;
	}

	/**
	 * The `WHERE` part that finds the stored JSON lists (a column of posting numbers) that name any of the keys: one prepared `LIKE`
	 * per key over the key as the store wrote it, quotes included, so `P-1` never matches `P-10`.
	 *
	 * @param string   $column The column that holds the JSON.
	 * @param string[] $keys   Posting numbers, not empty.
	 * @param bool     $all    Require all keys rather than any one of them.
	 * @return array{sql:string,args:string[]}
	 */
	private function naming( string $column, array $keys, bool $all = false ): array {
		$args = [];

		foreach ( $keys as $key ) {
			$args[] = '%' . $this->db->esc_like( (string) wp_json_encode( (string) $key ) ) . '%';
		}

		return [
			'sql'  => implode( $all ? ' AND ' : ' OR ', array_fill( 0, count( $args ), $column . ' LIKE %s' ) ),
			'args' => $args,
		];
	}

	/**
	 * The `WHERE` part that finds the documents made for one of the keys alone: the stored list is compared whole, as the store
	 * wrote it ({@see Wpdb_Label_Store::add_document()}).
	 *
	 * @param string[] $keys Posting numbers.
	 * @return array{sql:string,args:string[]}
	 */
	private function singles( array $keys ): array {
		$args = [];

		foreach ( $keys as $key ) {
			$args[] = (string) wp_json_encode( [ (string) $key ] );
		}

		return [
			'sql'  => 'external_keys IN (' . implode( ', ', array_fill( 0, count( $args ), '%s' ) ) . ')',
			'args' => $args,
		];
	}

	/**
	 * A stored list of posting numbers, cleaned.
	 *
	 * @param mixed $keys The decoded list.
	 * @return string[]
	 */
	private static function keys( $keys ): array {
		return is_array( $keys ) ? array_values( array_map( 'strval', array_filter( $keys, 'is_scalar' ) ) ) : [];
	}

	/**
	 * @return int The Unix time.
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}

	/**
	 * @param int $time Unix time.
	 * @return string UTC `Y-m-d H:i:s`.
	 */
	private function stamp( int $time ): string {
		return gmdate( 'Y-m-d H:i:s', $time );
	}
}
