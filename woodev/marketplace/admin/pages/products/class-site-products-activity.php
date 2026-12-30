<?php
/**
 * What is going on with the rows of the «Товары сайта» table.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Products;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;

use Woodev\Framework\Admin\Records\Activity_Normalizer;
use Woodev\Framework\Marketplace\Admin\Shared\Sync_Reason_Text;
use Woodev\Framework\Marketplace\Data\Bulk_Run_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Diagnostics\Sync_Reason;
use Woodev\Framework\Marketplace\Price\Price_Refusal;
use Woodev\Framework\Marketplace\Ledger\Task_Ledger;
use Woodev\Framework\Marketplace\Stock\Sync_State_Store;

defined( 'ABSPATH' ) || exit;

/**
 * The local read behind the table's locks and processes. It reads our own tables once for all the rows asked about, claims
 * nothing, queues nothing and calls no marketplace.
 *
 * | Source | Projection |
 * |---|---|
 * | the link's card state | `submitted`: the card is being exported, so «Экспортировать» and «Снять связь» are blocked; `queued` and the lifecycle states: a process, nothing blocked |
 * | open items of export tasks | a waiting process; «Экспортировать» and «Снять связь» are blocked even when no run holds the task now |
 * | stock and price revisions of the sync state | one process per active send (in flight, waiting, or the last one failed); no lock — a product action only sets a flag or seeds an intent |
 * | the account row's claim | the account line; «Снять связь» takes the claim itself, so it is blocked while another holder has it |
 *
 * @since 2.1.4
 * @since 2.1.47 With `waiting_rows_open`, a send that waits for its next try is a waiting process of a usable row, not «Отправляется».
 */
final class Site_Products_Activity {
	/** @var Listing_Noun|null Custom listing noun. */
	private $listing;
	/**
	 * Actions that conflict with a card being exported.
	 */
	private const EXPORT_LOCKED = [ Site_Products_Bulk::EXPORT, Site_Products_Bulk::DETACH ];

	/**
	 * @var Task_Ledger
	 */
	private $ledger;

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @var string
	 */
	private $sync_table;

	/**
	 * @var string
	 */
	private $accounts_table;

	/**
	 * Returns the Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * The bulk runs of the accounts; none for a table that has no «все по фильтру» mode.
	 *
	 * @var Bulk_Run_Store|null
	 */
	private $runs;

	/**
	 * Queues the tick of a run that lost its next one: `function ( int $account_id ): void`.
	 *
	 * @var callable|null
	 */
	private $recover;

	/**
	 * Whether a row that only waits for the marketplace stays usable ({@see \Woodev\Framework\Marketplace\Flows\Releases_Reset_Imports}).
	 *
	 * @var bool
	 */
	private $waiting_rows_open;

	/**
	 * The attempt caps of the adapter by send kind (`stock`, `price`): a send that failed that often is not tried again.
	 *
	 * @var array<string,int>
	 */
	private $max_attempts;

	/**
	 * Creates the reader.
	 *
	 * @since 2.1.4
	 *
	 * @param Task_Ledger         $ledger         Task ledger.
	 * @param \wpdb               $db             Database.
	 * @param string              $sync_table     Full name of the sync state table.
	 * @param string              $accounts_table Full name of the accounts table.
	 * @param callable|null       $clock          Returns the Unix time; the system clock when null.
	 * @param Bulk_Run_Store|null $runs     The bulk runs; the account line says nothing about them when null.
	 * @param callable|null       $recover        `function ( int $account_id ): void` — the recovery check the line's read makes for a run in progress.
	 * @param bool                $waiting_rows_open Whether the processes that only wait for the marketplace leave their row usable, since 2.1.45.
	 * @param Listing_Noun|null   $listing Custom listing noun.
	 * @param array<string,int>   $max_attempts `stock` and `price` attempt caps of the adapter, since 2.1.47; a kind without one never counts as exhausted.
	 */
	public function __construct( Task_Ledger $ledger, \wpdb $db, string $sync_table, string $accounts_table, ?callable $clock = null, ?Bulk_Run_Store $runs = null, ?callable $recover = null, bool $waiting_rows_open = false, array $max_attempts = [], ?Listing_Noun $listing = null ) {
		$this->listing = $listing;
		$this->ledger         = $ledger;
		$this->db             = $db;
		$this->sync_table     = $sync_table;
		$this->accounts_table = $accounts_table;
		$this->clock          = $clock ?? 'time';
		$this->runs           = $runs;
		$this->recover        = $recover;
		$this->waiting_rows_open = $waiting_rows_open;
		$this->max_attempts      = $max_attempts;
	}

	/**
	 * Reads the activity of offers.
	 *
	 * @since 2.1.4
	 *
	 * @param int                            $account_id Account.
	 * @param array<int,array<string,mixed>> $offers     Offers by product id, as {@see Site_Products_Reader} builds them.
	 * @return array<int,array<string,mixed>> Row activity by product id, in the shape {@see Activity_Normalizer::row()} accepts.
	 */
	public function for_offers( int $account_id, array $offers ): array {
		$link_ids = array_values( array_filter( array_map( 'intval', array_column( $offers, 'link_id' ) ) ) );
		$tasks    = [] === $link_ids ? [] : $this->ledger->open_items( $account_id, $link_ids );
		$sends    = $this->sends( $account_id, $link_ids );
		$now      = Activity_Normalizer::now();
		$out      = [];

		foreach ( $offers as $product_id => $offer ) {
			$link_id = (int) ( $offer['link_id'] ?? 0 );

			$out[ (int) $product_id ] = $this->row(
				$link_id,
				(string) ( $offer['card_state'] ?? '' ),
				$tasks[ $link_id ] ?? [],
				$sends[ $link_id ] ?? [],
				$now
			);
		}

		return $out;
	}

	/**
	 * Sums the activity of a variable product's variations into the parent row's.
	 *
	 * An action is blocked on the parent only when **every** variation blocks it — then nothing could go; when some can, the
	 * server skips the locked ones with a reason ({@see Site_Products_Bulk}: a card being submitted, or with an open export task). The processes are one line per kind with the number of variations, with no counts: the
	 * parts are not the same size, so no percentage is honest.
	 *
	 * @since 2.1.4
	 *
	 * @param array<int,array<string,mixed>> $children Activity of the variations.
	 * @return array<string,mixed>
	 */
	public function for_parent( array $children ): array {
		if ( [] === $children ) {
			return Activity_Normalizer::idle();
		}

		$blocked   = array_values(
			array_intersect(
				...array_map(
					static function ( array $child ): array {
						return $child['blocked_actions'];
					},
					array_values( $children )
				)
			)
		);
		$reasons   = array_values( array_unique( array_filter( array_column( $children, 'reason' ) ) ) );
		$processes = $this->parent_processes( $children );

		return [
			'locked'          => [] !== $blocked,
			'reason'          => [] === $blocked ? '' : (string) ( $reasons[0] ?? '' ),
			'blocked_actions' => $blocked,
			'processes'       => $processes,
			'observed_at'     => Activity_Normalizer::now(),
		];
	}

	/**
	 * The account line: work that belongs to the whole account, and the account actions that take its claim themselves.
	 *
	 * @since 2.1.4
	 *
	 * @param int $account_id Account.
	 * @return array<string,mixed> Shape of {@see Activity_Normalizer::account()}.
	 */
	public function account( int $account_id ): array {
		$claim = $this->claim_line( $account_id );
		$line  = $this->run_line( $account_id );

		if ( null === $line ) {
			return $claim ?? Activity_Normalizer::idle_account();
		}

		return [
			'active'          => $line['active'] || null !== $claim,
			'text'            => $line['text'],
			'blocked_actions' => null === $claim ? [] : $claim['blocked_actions'],
			'actions'         => $line['actions'],
			'observed_at'     => Activity_Normalizer::now(),
		];
	}

	/**
	 * The line of a bulk run (#1795): what it is doing or how it ended, with its buttons. A run that is going and has no tick waiting
	 * gets one queued here (the next tick was lost between a save and its enqueue); the read is made every few seconds while the page is open.
	 *
	 * @param int $account_id Account.
	 * @return array{active:bool,text:string,actions:array<int,array{action:string,label:string,payload:array<string,string>}>}|null
	 */
	private function run_line( int $account_id ): ?array {
		if ( null === $this->runs ) {
			return null;
		}

		$run = $this->runs->find( $account_id );

		if ( null !== $run && $run->is_running() && null !== $this->recover ) {
			call_user_func( $this->recover, $account_id );
		}

		return Site_Products_Run_Line::line( $run, (int) call_user_func( $this->clock ), $this->listing );
	}

	/**
	 * The line of the account's claim: «По аккаунту идёт фоновая работа», or null when nothing holds it.
	 *
	 * @param int $account_id Account.
	 * @return array<string,mixed>|null Shape of {@see Activity_Normalizer::account()}.
	 */
	private function claim_line( int $account_id ): ?array {
		$until = $this->db->get_var(
			$this->db->prepare( 'SELECT claim_until FROM %i WHERE account_id = %d AND claim_token IS NOT NULL', $this->accounts_table, $account_id ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table, read fresh.
		);

		if ( ! is_string( $until ) || '' === $until || strtotime( $until . ' UTC' ) <= (int) call_user_func( $this->clock ) ) {
			return null;
		}

		return [
			'active'          => true,
			'text'            => ( null === $this->listing ? __( 'По аккаунту идёт фоновая работа: отправка остатков, цен или карточек. «Снять связь» станет доступно, когда она закончится.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'По аккаунту идёт отправка остатков, цен или %s. «Снять связь» станет доступно после отправки.', 'woodev-plugin-framework' ), $this->listing->form( 'of_many' ) ) ),
			'blocked_actions' => [ Site_Products_Bulk::DETACH ],
			'observed_at'     => Activity_Normalizer::now(),
		];
	}

	/**
	 * Builds the activity of one offer.
	 *
	 * @param int                            $link_id Link id, 0 for a product with no link row.
	 * @param string                         $state   Card state.
	 * @param array<int,array<string,mixed>> $tasks   Open task items of the link.
	 * @param array<int,array<string,mixed>> $sends   Active stock and price sends of the link.
	 * @param string                         $now     `observed_at`.
	 * @return array<string,mixed>
	 */
	private function row( int $link_id, string $state, array $tasks, array $sends, string $now ): array {
		$processes = array_merge( $this->card_process( $link_id, $state ), $this->task_processes( $tasks ), $this->send_processes( $link_id, $sends ) );
		$exporting = Link_Record::STATE_SUBMITTED === $state || [] !== $tasks;

		if ( [] === $processes ) {
			return Activity_Normalizer::idle( $now );
		}

		return [
			'locked'          => $exporting,
			'reason'          => $exporting ? ( null === $this->listing ? __( 'Карточка сейчас отправляется на маркетплейс — дождитесь результата.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( '%s сейчас отправляется на маркетплейс — дождитесь результата.', 'woodev-plugin-framework' ), $this->listing->form( 'one', true ) ) ) : '',
			'blocked_actions' => $exporting ? self::EXPORT_LOCKED : [],
			'processes'       => array_slice( $processes, 0, Activity_Normalizer::MAX_PROCESSES ),
			'observed_at'     => $now,
		];
	}

	/**
	 * The process of a card that is queued, submitted or being created.
	 *
	 * @param int    $link_id Link id.
	 * @param string $state   Card state.
	 * @return array<int,array<string,mixed>>
	 */
	private function card_process( int $link_id, string $state ): array {
		$states = [
			Link_Record::STATE_QUEUED    => [ 'queued', __( 'В очереди на отправку', 'woodev-plugin-framework' ) ],
			Link_Record::STATE_SUBMITTED => [ 'waiting', __( 'Ожидаем ответ маркетплейса', 'woodev-plugin-framework' ) ],
		];

		foreach ( Link_Record::LIFECYCLE_STATES as $lifecycle ) {
			$states[ $lifecycle ] = [ 'running', ( null === $this->listing ? __( 'Маркетплейс создаёт карточку', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Маркетплейс создаёт %s', 'woodev-plugin-framework' ), $this->listing->form( 'acc' ) ) ) ];
		}

		if ( ! isset( $states[ $state ] ) ) {
			return [];
		}

		$process = $this->process( 'card-' . $link_id, $states[ $state ][0], ( null === $this->listing ? __( 'Карточка', 'woodev-plugin-framework' ) : $this->listing->form( 'one', true ) ), $states[ $state ][1] );

		// A queued card is about to be sent; only what was sent already waits for the marketplace.
		return [ Link_Record::STATE_QUEUED === $state ? $process : $this->waiting( $process ) ];
	}

	/**
	 * One waiting process per open export task of the link.
	 *
	 * @param array<int,array<string,mixed>> $tasks Open items.
	 * @return array<int,array<string,mixed>>
	 */
	private function task_processes( array $tasks ): array {
		$processes = [];

		foreach ( $tasks as $task ) {
			$processes[] = $this->waiting( $this->process( 'task-' . (int) $task['task_id'], 'waiting', __( 'Результат выгрузки', 'woodev-plugin-framework' ), __( 'Маркетплейс ещё не ответил по этому товару', 'woodev-plugin-framework' ) ) );
		}

		return $processes;
	}

	/**
	 * One process per active stock or price send.
	 *
	 * @param int                            $link_id Link id.
	 * @param array<int,array<string,mixed>> $sends   Rows of the sync state.
	 * @return array<int,array<string,mixed>>
	 */
	private function send_processes( int $link_id, array $sends ): array {
		$processes = [];

		foreach ( $sends as $send ) {
			$label = 'stock' === $send['kind'] ? __( 'Отправка остатков', 'woodev-plugin-framework' ) : __( 'Отправка цены', 'woodev-plugin-framework' );
			$id    = $send['kind'] . '-' . $link_id . '-' . (int) $send['warehouse_id'];

			// The queues clear the deadline when a send starts, so one that is set means the send waits for its next try (after a
			// rate limit, say) and is not being sent now: its row stays usable. A held or refused price keeps its own reason, and a
			// send that was tried as often as it may be is not tried again, whatever its deadline says.
			$exhausted = $this->waiting_rows_open && $send['exhausted'];
			$kept_open = $this->waiting_rows_open && ! $exhausted && $send['next_attempt_at'] > 0 && ( '' === $send['error_code'] || Price_Refusal::EXPIRED === $send['error_code'] );

			if ( $kept_open ) {
				$processes[] = $this->waiting( $this->process( $id, 'waiting', $label, __( 'Ждёт отправки, отправка отложена — повторим автоматически', 'woodev-plugin-framework' ) ) );
			} elseif ( null !== $send['in_flight_rev'] && ! $exhausted ) {
				$processes[] = $this->process( $id, 'running', $label, __( 'Отправляется', 'woodev-plugin-framework' ) );
			} elseif ( $exhausted || '' !== trim( (string) $send['last_error'] ) ) {
				$processes[] = $this->process( $id, 'failed', $label, self::failure_text( $send ) );
			} else {
				$processes[] = $this->process( $id, 'queued', $label, __( 'Ждёт отправки', 'woodev-plugin-framework' ) );
			}
		}

		return $processes;
	}

	/**
	 * Says why a send failed. A reason with a code of its own is part of the product's state, so the list names it, in the words of the
	 * product's dialog; a bare error of the marketplace stays among the diagnostics, which «Логирование» opens.
	 *
	 * @since 2.1.44
	 *
	 * @param array<string,mixed> $send Row of the sync state.
	 * @return string
	 */
	private static function failure_text( array $send ): string {
		$code = (string) ( $send['error_code'] ?? '' );

		if ( '' === $code ) {
			return __( 'Последняя попытка не удалась', 'woodev-plugin-framework' );
		}

		$text = wp_strip_all_tags( Sync_Reason_Text::sentence( new Sync_Reason( $code, [ 'message' => (string) $send['last_error'] ] ) ) );

		return self::fit( $text );
	}

	/**
	 * Cuts a process text to what the table accepts; the engine refuses a longer one and the whole list with it.
	 *
	 * @since 2.1.44
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function fit( string $text ): string {
		return mb_strlen( $text ) > Activity_Normalizer::MAX_TEXT_LENGTH ? mb_substr( $text, 0, Activity_Normalizer::MAX_TEXT_LENGTH - 1 ) . '…' : $text;
	}

	/**
	 * A process without a measurable size: the counts and the percent stay null.
	 *
	 * @param string $id    Observation id.
	 * @param string $state `Activity_Normalizer::STATES`.
	 * @param string $label Label.
	 * @param string $text  Detail.
	 * @return array<string,mixed>
	 */
	private function process( string $id, string $state, string $label, string $text ): array {
		return [
			'id'        => $id,
			'state'     => $state,
			'label'     => $label,
			'completed' => null,
			'total'     => null,
			'percent'   => null,
			'text'      => $text,
		];
	}

	/**
	 * Marks a process that only waits for the marketplace's answer, when this marketplace lets the row stay usable meanwhile.
	 *
	 * @since 2.1.45
	 *
	 * @param array<string,mixed> $process Process.
	 * @return array<string,mixed>
	 */
	private function waiting( array $process ): array {
		return $this->waiting_rows_open ? $process + [ 'keeps_row_open' => true ] : $process;
	}

	/**
	 * Groups the variations' processes by label and state. A group that failed also says why: the parent's row is closed over its
	 * variations, so the count alone would leave its badge without a reason.
	 *
	 * @param array<int,array<string,mixed>> $children Activity of the variations.
	 * @return array<int,array<string,mixed>>
	 */
	private function parent_processes( array $children ): array {
		$groups = [];

		foreach ( $children as $child ) {
			foreach ( $child['processes'] as $process ) {
				$open = ! empty( $process['keeps_row_open'] );
				$key  = $process['label'] . '|' . $process['state'] . '|' . (int) $open;

				$groups[ $key ] = $groups[ $key ] ?? [
					'label'   => $process['label'],
					'state'   => $process['state'],
					'open'    => $open,
					'count'   => 0,
					'reasons' => [],
				];
				++$groups[ $key ]['count'];

				if ( 'failed' === $process['state'] && '' !== $process['text'] ) {
					$groups[ $key ]['reasons'][ $process['text'] ] = $process['text'];
				}
			}
		}

		$processes = [];

		foreach ( array_values( $groups ) as $index => $group ) {
			/* translators: %d: number of variations. */
			$text = sprintf( _n( '%d вариант', '%d вариантов', $group['count'], 'woodev-plugin-framework' ), $group['count'] );

			if ( [] !== $group['reasons'] ) {
				// One reason to a line: the badge's tooltip keeps the breaks.
				$text = self::fit( $text . ': ' . implode( "\n", $group['reasons'] ) );
			}

			$process     = $this->process( 'group-' . $index, $group['state'], $group['label'], $text );
			$processes[] = $group['open'] ? $this->waiting( $process ) : $process;
		}

		return array_slice( $processes, 0, Activity_Normalizer::MAX_PROCESSES );
	}

	/**
	 * Reads the stock and price sends that are not finished, for links.
	 *
	 * @param int   $account_id Account.
	 * @param int[] $link_ids   Link ids.
	 * @return array<int,array<int,array<string,mixed>>> Link id => rows of the sync state.
	 */
	private function sends( int $account_id, array $link_ids ): array {
		if ( [] === $link_ids ) {
			return [];
		}

		$found = $this->db->get_results(
			$this->db->prepare(
				// A held price keeps the snapshot of an expired upload; nothing of it is being sent.
				'SELECT link_id, kind, warehouse_id, CASE WHEN error_code = %s THEN NULL ELSE in_flight_rev END AS in_flight_rev, error_code, last_error, next_attempt_at, attempts, pending_rev, in_flight_rev AS raw_in_flight_rev FROM %i WHERE account_id = %d AND pending_payload IS NOT NULL AND (sent_payload IS NULL OR pending_payload <> sent_payload OR in_flight_rev IS NOT NULL) AND (pending_payload <> %s OR last_error IS NOT NULL) AND link_id IN (' . implode( ', ', array_fill( 0, count( $link_ids ), '%d' ) ) . ') ORDER BY link_id ASC, kind ASC, warehouse_id ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				// A left warehouse's zero that has failed nothing is housekeeping, also while it waits for a switched-off warehouse.
				array_merge( [ Sync_Reason::PRICE_GROUP_DIFFERS, $this->sync_table, $account_id, (string) wp_json_encode( Sync_State_Store::VACATE_PAYLOAD ) ], $link_ids )
			),
			'ARRAY_A'
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.
		$sends = [];

		foreach ( is_array( $found ) ? $found : [] as $row ) {
			$sends[ (int) $row['link_id'] ][] = [
				'kind'          => (string) $row['kind'],
				'warehouse_id'  => (int) $row['warehouse_id'],
				'in_flight_rev' => null === $row['in_flight_rev'] ? null : (int) $row['in_flight_rev'],
				'error_code'    => (string) $row['error_code'],
				'last_error'    => (string) $row['last_error'],
				// Unix time of the next try, 0 when none is set.
				'next_attempt_at' => empty( $row['next_attempt_at'] ) ? 0 : (int) strtotime( $row['next_attempt_at'] . ' UTC' ),
				// Tried as often as the adapter allows: stock counts the attempts, a price only those of its current revision.
				'exhausted'       => (int) $row['attempts'] >= ( $this->max_attempts[ (string) $row['kind'] ] ?? PHP_INT_MAX ) && ( 'stock' === (string) $row['kind'] || (int) $row['pending_rev'] <= (int) $row['raw_in_flight_rev'] ),
			];
		}

		return $sends;
	}
}
