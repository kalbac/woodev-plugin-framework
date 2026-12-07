<?php
/**
 * The «Заказы» table of the records engine.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Orders;

use Woodev\Framework\Admin\Records\Action_Input_Exception;
use Woodev\Framework\Admin\Records\Action_State_Exception;
use Woodev\Framework\Admin\Records\Activity_Normalizer;
use Woodev\Framework\Admin\Records\Provides_Field_Options;
use Woodev\Framework\Admin\Records\Records_Provider;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Order\Cancel_Refused;
use Woodev\Framework\Marketplace\Admin\Shared\Label_Availability;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Action_Gate;
use Woodev\Framework\Marketplace\Admin\Shared\Russian_Plural;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Flows\Label_Exception;
use Woodev\Framework\Marketplace\Flows\Order_Meta_Contract;
use Woodev\Framework\Marketplace\Flows\Order_Units;
use Woodev\Framework\Marketplace\Settings\Posting_Noun;

defined( 'ABSPATH' ) || exit;

/**
 * The orders a marketplace account brought to the shop, as a records provider: one row per remote order group that has a WooCommerce
 * order, on either order storage. It is the small coordinator: SQL is in {@see Site_Orders_Reader}, cells in {@see Site_Orders_Rows},
 * processes and locks in {@see Site_Orders_Activity}, labels in {@see Site_Orders_Labels}, the cancellation in
 * {@see Site_Orders_Cancel}, the adapter's seller actions in {@see Site_Orders_Seller}, «add to a shipment» in
 * {@see Site_Orders_Shipments} and the rows a grouped order opens into in {@see Site_Orders_Units}.
 *
 * Sorting, filtering and paging are done in SQL over the whole table, never over one page. Reading never calls the marketplace; it
 * is called only for the cancellation reasons of one order, when the merchant opens the cancel window, and by an applied action.
 *
 * Every order row is `{account id}:{order id}`, and a unit's row below it adds a digest of the unit ({@see Site_Orders_Ids}). An action may touch an order only when it is a registry row of the account, carries the
 * account's owner stamp (the check the label download makes too) and the user may edit it.
 *
 * @since 2.1.5
 */
final class Site_Orders_Provider implements Records_Provider, Provides_Field_Options {
	/**
	 * Table id: the page declares `tables => [ 'orders' ]`.
	 */
	public const TABLE = 'orders';

	/**
	 * Most reasons the cancel window lists.
	 */
	private const MAX_REASONS = 100;

	/**
	 * @var Wpdb_Account_Store
	 */
	private $accounts;

	/**
	 * @var Site_Orders_Reader
	 */
	private $reader;

	/**
	 * @var Site_Orders_Rows
	 */
	private $rows;

	/**
	 * @var Site_Orders_Activity
	 */
	private $activity;

	/**
	 * Null when the adapter has no label calls.
	 *
	 * @var Site_Orders_Labels|null
	 */
	private $labels;

	/**
	 * Null when the adapter cannot cancel postings.
	 *
	 * @var Site_Orders_Cancel|null
	 */
	private $cancel;

	/**
	 * @var Order_Meta_Contract
	 */
	private $meta;

	/**
	 * Whether the user may edit an order: `function ( int $order_id ): bool`.
	 *
	 * @var callable
	 */
	private $can_edit;

	/**
	 * The marketplace's id (the adapter's `id()`).
	 *
	 * @var string
	 */
	private $adapter_id;

	/**
	 * Writes a line to the plugin's log: `function ( string $line ): void`.
	 *
	 * @var callable|null
	 */
	private $log_error;

	/**
	 * The «Статус данных» block; null when the marketplace has no order polls.
	 *
	 * @var Site_Orders_Data_Status|null
	 */
	private $data_status;

	/**
	 * Whether «Отменить» and «Этикетки» are on offer for a posting: the account's write right, what the marketplace allows and, for a
	 * label, whether the posting is ready for one. No remote call is made for a posting that cannot take the action.
	 *
	 * @var Posting_Action_Gate
	 */
	private $gate;

	/**
	 * The marketplace's word for a posting.
	 *
	 * @var Posting_Noun
	 */
	private $noun;

	/**
	 * Null when the adapter declares no seller actions.
	 *
	 * @var Site_Orders_Seller|null
	 */
	private $seller;

	/**
	 * Null when the marketplace does not ship in shipments the screens manage.
	 *
	 * @var Site_Orders_Shipments|null
	 */
	private $shipments;

	/**
	 * Null for a marketplace whose orders hold no units.
	 *
	 * @var Site_Orders_Units|null
	 */
	private $units;

	/**
	 * Names of the marketplace's delivery schemes by code; empty for a marketplace that declares none.
	 *
	 * @var array<string,string>
	 */
	private $schemes;

	/**
	 * Creates the provider.
	 *
	 * @since 2.1.5
	 *
	 * @param Wpdb_Account_Store           $accounts   Accounts.
	 * @param Site_Orders_Reader           $reader     Reader.
	 * @param Site_Orders_Rows             $rows       Row builder.
	 * @param Site_Orders_Activity         $activity   Activity reader.
	 * @param Site_Orders_Labels|null      $labels     Labels, when the adapter has label calls.
	 * @param Site_Orders_Cancel|null      $cancel     Cancellation, when the adapter can cancel.
	 * @param Order_Meta_Contract          $meta       The marketplace's order meta (owner stamps).
	 * @param callable                     $can_edit   `function ( int $order_id ): bool`, the object right to edit an order.
	 * @param string                       $adapter_id The marketplace's id.
	 * @param callable|null                $log_error  `function ( string $line ): void`, for failures that are not a refusal.
	 * @param Site_Orders_Data_Status|null $data_status The «Статус данных» block (since 2.1.13); null shows none.
	 * @param Label_Availability|null      $availability Whether a label can be asked for a posting (since 2.1.13); null for an adapter that says nothing.
	 * @param Posting_Action_Gate|null     $gate         Whether the write actions are on offer for a posting (since 2.1.17); when given it is used instead of `$availability`, and null offers every action to every account.
	 * @param Posting_Noun|null            $noun         The marketplace's word for a posting (since 2.1.23); null for «отправление».
	 * @param Site_Orders_Seller|null      $seller       The adapter's seller actions (since 2.1.27); null for an adapter that declares none.
	 * @param Site_Orders_Shipments|null   $shipments    «Add to a shipment» (since 2.1.28); null for a marketplace without shipments.
	 * @param Site_Orders_Units|null       $units        The unit rows of a grouped order (since 2.1.28); null for a marketplace whose orders hold none.
	 * @param array<string,string>         $schemes      Names of the delivery schemes by code (since 2.1.29); empty for a marketplace that declares none.
	 */
	public function __construct( Wpdb_Account_Store $accounts, Site_Orders_Reader $reader, Site_Orders_Rows $rows, Site_Orders_Activity $activity, ?Site_Orders_Labels $labels, ?Site_Orders_Cancel $cancel, Order_Meta_Contract $meta, callable $can_edit, string $adapter_id, ?callable $log_error = null, ?Site_Orders_Data_Status $data_status = null, ?Label_Availability $availability = null, ?Posting_Action_Gate $gate = null, ?Posting_Noun $noun = null, ?Site_Orders_Seller $seller = null, ?Site_Orders_Shipments $shipments = null, ?Site_Orders_Units $units = null, array $schemes = [] ) {
		$this->schemes     = $schemes;
		$this->units       = $units;
		$this->shipments   = $shipments;
		$this->seller      = $seller;
		$this->noun        = $noun ?? Posting_Noun::shipment();
		$this->data_status = $data_status;
		$this->gate        = $gate ?? new Posting_Action_Gate( $availability ?? new Label_Availability( null, $this->noun ), null, null, $this->noun );
		$this->accounts   = $accounts;
		$this->reader     = $reader;
		$this->rows       = $rows;
		$this->activity   = $activity;
		$this->labels     = $labels;
		$this->cancel     = $cancel;
		$this->meta       = $meta;
		$this->can_edit   = $can_edit;
		$this->adapter_id = $adapter_id;
		$this->log_error  = $log_error;
	}

	/**
	 * The row actions a plugin's adapter earns: the order link, and the label and cancel actions when it has them.
	 *
	 * @since 2.1.5
	 *
	 * @param bool $with_labels Whether the adapter has label calls.
	 * @param bool $with_cancel Whether the adapter can cancel postings.
	 * @return string[]
	 */
	public static function offered_actions( bool $with_labels, bool $with_cancel ): array {
		return array_values(
			array_filter(
				[
					Site_Orders_Definition::OPEN,
					$with_labels ? Site_Orders_Definition::LABEL : '',
					$with_cancel ? Site_Orders_Definition::CANCEL : '',
				]
			)
		);
	}

	/**
	 * @since 2.1.5
	 *
	 * @return string
	 */
	public function get_id(): string {
		return self::TABLE;
	}

	/**
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Requested context.
	 * @return array<string,mixed>
	 */
	public function get_definition( array $context ): array {
		$warning = null === $this->cancel || $this->cancel->needs_reason() ? null : $this->cancel->warning();

		$definition = Site_Orders_Definition::build( $this->account_options(), $this->status_options(), $this->offered(), $this->noun, $this->seller, $warning, null !== $this->units, $this->schemes, ! $this->rows->has_posting_numbers() );

		$definition = $this->rows->extend_definition( $definition );

		return null === $this->shipments ? $definition : $this->shipments->extend_definition( $definition );
	}

	/**
	 * Every id must be a row of this account's table: an order's, or a unit's below it. For an action (and for the cancel window's
	 * reasons) its order must also be an order of the account — registered for it and carrying its owner stamp — that the user may
	 * edit; anything else is refused like an unknown id. Opening a row into its units is a read of a listed order. The activity
	 * refresh asks about rows that were on screen, so a vanished one is answered in `removed_ids`, not refused.
	 *
	 * @since 2.1.5
	 * @since 2.1.28 Answers for the rows of units.
	 *
	 * @param string               $operation `definition`, `list`, `children`, `options`, `activity` or an action id.
	 * @param array<string,string> $context   Resolved context.
	 * @param string[]             $ids       Row ids.
	 * @return bool
	 */
	public function authorize( string $operation, array $context, array $ids ): bool {
		if ( [] === $ids ) {
			return true;
		}

		$account_id = $this->account_id( $context );

		if ( 'children' === $operation ) {
			return null !== $this->units && 1 === count( $ids ) && null !== $this->listed_order_id( $account_id, (string) $ids[0] );
		}

		$order_ids = $this->named_order_ids( $account_id, $ids );

		if ( null === $order_ids ) {
			return false;
		}

		if ( 'activity' === $operation ) {
			return true;
		}

		$account = $this->account( $context );

		return null !== $account && null !== $this->targets( $account, $order_ids );
	}

	/**
	 * Reads one page, sorted and filtered over the whole table.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param array<string,mixed>  $query   Validated query.
	 * @return array<string,mixed>
	 */
	public function query( array $context, array $query ): array {
		$account = $this->account( $context );

		if ( null === $account ) {
			return [
				'rows'  => [],
				'total' => 0,
			];
		}

		$filter   = Site_Orders_Filter::from_query( $account->id(), $query );
		$selected = $filter->posting_status();

		if ( '' !== $selected ) {
			// The merchant picks a name, and several codes may be shown under it.
			$codes  = array_keys( $this->reader->posting_status_counts( new Site_Orders_Filter( $account->id() ) ) );
			$filter = $filter->with_posting_statuses( $this->rows->same_named_statuses( $selected, $codes ) );
		}

		$page   = $this->reader->page( $filter, (int) $query['page'], (int) $query['per_page'] );
		$result = [
			'rows'     => $this->build_rows( $account, $page['items'] ),
			'total'    => $page['total'],
			'facets'   => [
				'state'          => $this->state_facets( $filter ),
				'posting_status' => $this->rows->posting_status_options( $this->reader->posting_status_counts( $filter ), $selected ),
			],
			'messages' => [ 'summary_label' => Russian_Plural::pick( $page['total'], __( 'заказ', 'woodev-plugin-framework' ), __( 'заказа', 'woodev-plugin-framework' ), __( 'заказов', 'woodev-plugin-framework' ) ) ],
		];

		if ( null !== $this->data_status ) {
			$result['data_status'] = $this->data_status->for_account( $account->id() );
		}

		return $result;
	}

	/**
	 * One count per posting state under every other filter: the numbers of the view row.
	 *
	 * @param Site_Orders_Filter $filter The filters of the read.
	 * @return array<int,array{value:string,label:string,count:int}>
	 */
	private function state_facets( Site_Orders_Filter $filter ): array {
		$counts = $this->reader->state_counts( $filter );

		return [
			[
				'value' => Site_Orders_Filter::STATE_OPEN,
				'label' => __( 'В работе', 'woodev-plugin-framework' ),
				'count' => $counts[ Site_Orders_Filter::STATE_OPEN ],
			],
			[
				'value' => Site_Orders_Filter::STATE_FINISHED,
				'label' => __( 'Завершены', 'woodev-plugin-framework' ),
				'count' => $counts[ Site_Orders_Filter::STATE_FINISHED ],
			],
		];
	}

	/**
	 * The units of a grouped order, one row each, live or cancelled. A local read.
	 *
	 * @since 2.1.5
	 * @since 2.1.28 Lists the units of a grouped order.
	 *
	 * @param array<string,string> $context   Resolved context.
	 * @param string               $parent_id Row id.
	 * @param array<string,mixed>  $query     Validated query.
	 * @return array<string,mixed>
	 */
	public function get_children( array $context, string $parent_id, array $query ): array {
		$account  = $this->account( $context );
		$order_id = null === $account || null === $this->units ? null : $this->listed_order_id( $account->id(), $parent_id );
		$order    = null === $order_id ? null : $this->order( $order_id );

		if ( null === $order ) {
			return [
				'rows'  => [],
				'total' => 0,
			];
		}

		$units    = Order_Units::of( $order );
		$per_page = (int) $query['per_page'];
		$page     = array_slice( $units, ( (int) $query['page'] - 1 ) * $per_page, $per_page );

		return [
			'rows'  => $this->units->rows( $account, $order, $page, true === call_user_func( $this->can_edit, $order_id ) ),
			'total' => count( $units ),
		];
	}

	/**
	 * The plan of an action. Writes nothing and calls no marketplace.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param string               $action  Action id.
	 * @param string[]             $ids     Selected row ids.
	 * @param array<string,mixed>  $payload Validated fields.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the order, the account or the licence does not allow the action.
	 */
	public function preview( array $context, string $action, array $ids, array $payload ): array {
		if ( $this->is_unit_action( $action ) ) {
			$call = $this->prepare_unit( $context, $ids );

			return $this->seller->preview( $call['account'], $action, [ $call['order'] ], $payload, $call['unit_id'] );
		}

		$call = $this->prepare( $context, $action, $ids );

		if ( $this->is_seller_action( $action ) ) {
			return $this->seller->preview( $call['account'], $action, $this->orders_of_call( $call ), $payload );
		}

		if ( $this->is_shipment_action( $action ) ) {
			return $this->shipments->preview( $call['account'], $this->orders_of_call( $call ), $payload, $action );
		}

		if ( Site_Orders_Definition::BULK_LABEL === $action ) {
			return $this->bulk_label_plan( $call );
		}

		// A cancellation and a row label request concern one order.
		if ( Site_Orders_Definition::CANCEL === $action ) {
			return $this->cancel_plan( $call ) + [ 'hide_counts' => true ];
		}

		return $this->label_plan( $call ) + [ 'hide_counts' => true ];
	}

	/**
	 * Replans from current state and applies an action.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param string               $action  Action id.
	 * @param string[]             $ids     Selected row ids.
	 * @param array<string,mixed>  $payload Validated fields.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the order, the account or the licence does not allow the action, or the marketplace fails.
	 * @throws Action_Input_Exception When the cancel reason is missing.
	 */
	public function apply( array $context, string $action, array $ids, array $payload ): array {
		if ( $this->is_unit_action( $action ) ) {
			return $this->unit_apply( $this->prepare_unit( $context, $ids ), $action, $payload );
		}

		$call = $this->prepare( $context, $action, $ids );

		if ( $this->is_seller_action( $action ) ) {
			$result = $this->seller->apply( $call['account'], $action, $this->orders_of_call( $call ), $payload );

			return $result + [ 'rows' => $this->build_rows( $call['account'], $call['targets'] ) ];
		}

		if ( $this->is_shipment_action( $action ) ) {
			$result = $this->shipments->apply( $call['account'], $this->orders_of_call( $call ), $payload, $action );

			return $result + [ 'rows' => $this->build_rows( $call['account'], $call['targets'] ) ];
		}

		if ( Site_Orders_Definition::BULK_LABEL === $action ) {
			return $this->bulk_label_apply( $call );
		}

		if ( Site_Orders_Definition::CANCEL === $action ) {
			return $this->cancel_apply( $call, $payload ) + [ 'hide_counts' => true ];
		}

		return $this->label_apply( $call ) + [ 'hide_counts' => true ];
	}

	/**
	 * The current rows of the asked ids. A local read.
	 *
	 * @since 2.1.5
	 * @since 2.1.28 Answers the rows of units.
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param string[]             $ids     Visible row ids.
	 * @return array<string,mixed>
	 */
	public function get_activity( array $context, array $ids ): array {
		$account = $this->account( $context );

		if ( null === $account ) {
			return [ 'removed_ids' => $ids ];
		}

		$order_ids = [];
		$digests   = [];

		foreach ( $ids as $id ) {
			$order_id = Site_Orders_Ids::order_id( (string) $id, $account->id() );
			$unit     = null === $order_id ? Site_Orders_Ids::unit( (string) $id, $account->id() ) : null;

			if ( null !== $order_id ) {
				$order_ids[] = $order_id;
			} elseif ( null !== $unit ) {
				$digests[ $unit['order_id'] ][] = $unit['digest'];
			}
		}

		$rows = array_merge( $this->build_rows( $account, $this->listed_items( $account->id(), $order_ids ) ), $this->unit_rows( $account, $digests ) );

		return [
			'rows'             => $rows,
			'removed_ids'      => array_values( array_diff( $ids, array_column( $rows, 'id' ) ) ),
			'account_activity' => Activity_Normalizer::idle_account(),
		];
	}

	/**
	 * The reasons of the cancel window: the marketplace's own list for the posting of the row, asked for only once the account and the
	 * licence allow cancelling (the same gate the preview and the metabox use) and kept for a few minutes per posting, so typing in the
	 * search box filters a list already at hand.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string>                             $context Resolved context.
	 * @param string                                           $action  Action id.
	 * @param string                                           $field   Field id.
	 * @param array{row_id:string,search:string,cursor:string} $query   Validated input.
	 * @return array{options:array<int,array{value:string,label:string}>,next_cursor:null}
	 * @throws Action_State_Exception When the marketplace refuses or does not answer: the window shows its sentence.
	 */
	public function get_field_options( array $context, string $action, string $field, array $query ): array {
		$none    = [
			'options'     => [],
			'next_cursor' => null,
		];
		$account = $this->account( $context );

		if ( null !== $account && $this->is_shipment_action( $action ) ) {
			return [
				'options'     => $this->shipments->field_options( $account, $field, $query['search'] ),
				'next_cursor' => null,
			];
		}

		if ( null !== $account && $this->is_seller_action( $action ) ) {
			return [
				'options'     => $this->seller->field_options( $account, $action, $field, $query['search'], $this->order_of_named_row( $account, $query['row_id'] ) ),
				'next_cursor' => null,
			];
		}

		$target  = null === $account || null === $this->cancel || Site_Orders_Definition::CANCEL !== $action || 'reason' !== $field ? null : $this->target_of_row( $account, $query['row_id'] );
		$order   = null === $target ? null : $this->order( $target['order_id'] );

		if ( null === $account || null === $order || null !== $this->cancel->refusal( $account ) ) {
			return $none; // No account, no order, or no licence in force: the preview says why; the marketplace is not asked.
		}

		try {
			$reasons = $this->cancel->reasons( $account, $order );
		} catch ( Cancel_Refused $e ) {
			throw new Action_State_Exception( $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$options = array_filter(
			$reasons,
			static function ( array $option ) use ( $query ): bool {
				return '' === $query['search'] || false !== mb_stripos( $option['label'], $query['search'] );
			}
		);

		return [
			'options'     => array_slice( array_values( $options ), 0, self::MAX_REASONS ),
			'next_cursor' => null,
		];
	}

	/**
	 * Checks a request for an action on one unit and resolves it: the account, the order's registry item, the order and the unit.
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param string[]             $ids     Selected row ids: the one unit row.
	 * @return array{account:Account,targets:array<int,array<string,mixed>>,order:\WC_Order,unit_id:string}
	 * @throws Action_State_Exception When the account is gone or the unit is not available.
	 */
	private function prepare_unit( array $context, array $ids ): array {
		$account = $this->account( $context );

		if ( null === $account ) {
			throw new Action_State_Exception( __( 'Аккаунт не найден или выключен.', 'woodev-plugin-framework' ) );
		}

		$asked   = null === $this->units || 1 !== count( $ids ) ? null : Site_Orders_Ids::unit( (string) $ids[0], $account->id() );
		$targets = null === $asked ? null : $this->targets( $account, [ $asked['order_id'] ] );
		$order   = null === $targets ? null : $this->order( $asked['order_id'] );
		$unit    = null === $order ? null : $this->units->find( $order, $asked['digest'] );

		if ( null === $unit ) {
			throw new Action_State_Exception( __( 'Заказ не найден. Обновите страницу.', 'woodev-plugin-framework' ) );
		}

		return [
			'account' => $account,
			'targets' => $targets,
			'order'   => $order,
			'unit_id' => $unit->id(),
		];
	}

	/**
	 * Applies an action to one unit and answers with the order's row and the unit's.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>,order:\WC_Order,unit_id:string} $call    Resolved call.
	 * @param string                                                                                       $action  Action id.
	 * @param array<string,mixed>                                                                          $payload Validated fields.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When nothing was done.
	 * @throws Action_Input_Exception When the input is refused.
	 */
	private function unit_apply( array $call, string $action, array $payload ): array {
		$result   = $this->seller->apply( $call['account'], $action, [ $call['order'] ], $payload, $call['unit_id'] );
		$digests  = [ $call['order']->get_id() => [ Site_Orders_Ids::unit_digest( $call['unit_id'] ) ] ];
		$new_rows = array_merge( $this->build_rows( $call['account'], $call['targets'] ), $this->unit_rows( $call['account'], $digests ) );

		return $result + [ 'rows' => $new_rows ];
	}

	/**
	 * Builds the asked unit rows of listed orders.
	 *
	 * @param Account             $account Account.
	 * @param array<int,string[]> $digests Unit digests by order id.
	 * @return array<int,array<string,mixed>>
	 */
	private function unit_rows( Account $account, array $digests ): array {
		if ( null === $this->units || [] === $digests ) {
			return [];
		}

		$items = $this->listed_items( $account->id(), array_keys( $digests ) );
		$rows  = [];

		foreach ( $items as $item ) {
			$order = $this->order( $item['order_id'] );

			if ( null === $order ) {
				continue;
			}

			$asked = array_filter(
				Order_Units::of( $order ),
				static function ( $unit ) use ( $digests, $item ): bool {
					return in_array( Site_Orders_Ids::unit_digest( $unit->id() ), $digests[ $item['order_id'] ], true );
				}
			);

			$rows = array_merge( $rows, $this->units->rows( $account, $order, array_values( $asked ), true === call_user_func( $this->can_edit, $item['order_id'] ) ) );
		}

		return $rows;
	}

	/**
	 * The registry items of the orders the table lists for the account, in the order asked.
	 *
	 * @param int   $account_id Account.
	 * @param int[] $order_ids  Order ids.
	 * @return array<int,array<string,mixed>>
	 */
	private function listed_items( int $account_id, array $order_ids ): array {
		$found = [] === $order_ids ? [] : $this->reader->find( $account_id, $order_ids );
		$items = [];

		foreach ( $order_ids as $order_id ) {
			if ( isset( $found[ $order_id ] ) ) {
				$items[] = $found[ $order_id ];
			}
		}

		return $items;
	}

	/**
	 * The order an order row id names, when the table lists it for the account.
	 *
	 * @param int    $account_id Account.
	 * @param string $row_id     Row id.
	 * @return int|null
	 */
	private function listed_order_id( int $account_id, string $row_id ): ?int {
		$order_id = Site_Orders_Ids::order_id( $row_id, $account_id );

		return null === $order_id || [] === $this->listed_items( $account_id, [ $order_id ] ) ? null : $order_id;
	}

	/**
	 * Checks an action request and resolves it: the account and the registry items of the asked rows.
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param string               $action  Action id.
	 * @param string[]             $ids     Selected row ids.
	 * @return array{account:Account,targets:array<int,array<string,mixed>>}
	 * @throws Action_State_Exception When the action is not one this table runs, the account is gone or the order is not available.
	 */
	private function prepare( array $context, string $action, array $ids ): array {
		$known = ( Site_Orders_Definition::BULK_LABEL === $action && null !== $this->labels )
			|| in_array( $action, $this->offered(), true )
			|| $this->is_seller_action( $action )
			|| $this->is_shipment_action( $action );

		if ( ! $known || Site_Orders_Definition::OPEN === $action ) {
			throw new Action_State_Exception( __( 'Это действие недоступно для заказов этого маркетплейса.', 'woodev-plugin-framework' ) );
		}

		$account = $this->account( $context );

		if ( null === $account ) {
			throw new Action_State_Exception( __( 'Аккаунт не найден или выключен.', 'woodev-plugin-framework' ) );
		}

		$targets = $this->targets( $account, $this->order_ids( $account->id(), $ids ) ?? [] );

		if ( null === $targets || [] === $targets ) {
			throw new Action_State_Exception( __( 'Заказ не найден. Обновите страницу.', 'woodev-plugin-framework' ) );
		}

		if ( Site_Orders_Definition::CANCEL === $action ) {
			$this->require_write( $account ); // A write the account cannot make is refused here, whatever the row showed. A label is checked only when it is asked for.
		}

		return [
			'account' => $account,
			'targets' => $targets,
		];
	}

	/**
	 * The plan of a cancellation: one order, which a finished posting cannot take.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the account or the licence does not allow cancelling.
	 */
	private function cancel_plan( array $call ): array {
		$order = $this->order_to_cancel( $call );

		if ( $this->cancel->is_finished( $order ) ) {
			return $this->refused_plan( $this->finished_refusal(), Site_Orders_Seller::example( $order ) );
		}

		$not_allowed = $this->gate->cancel_reason( $order );

		if ( '' !== $not_allowed ) {
			return $this->refused_plan( $not_allowed, Site_Orders_Seller::example( $order ) );
		}

		return [
			'requested' => 1,
			'eligible'  => 1,
			'skipped'   => 0,
		];
	}

	/**
	 * Cancels the posting of the order.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call    Resolved call.
	 * @param array<string,mixed>                                           $payload Validated fields.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the account, the licence or the marketplace does not allow it.
	 * @throws Action_Input_Exception When the reason or its explanation is missing.
	 */
	private function cancel_apply( array $call, array $payload ): array {
		$order = $this->order_to_cancel( $call );

		if ( $this->cancel->is_finished( $order ) ) {
			return $this->refused_result( $this->finished_refusal(), Site_Orders_Seller::example( $order ) );
		}

		$not_allowed = $this->gate->cancel_reason( $order );

		if ( '' !== $not_allowed ) {
			return $this->refused_result( $not_allowed, Site_Orders_Seller::example( $order ) ); // No remote call for a posting the marketplace does not let cancel.
		}

		list( $reason_id, $message ) = $this->cancel_reason_of( $payload );

		try {
			$this->cancel->cancel( $call['account'], $order, $reason_id, $message );
		} catch ( Cancel_Refused $e ) {
			throw new Action_State_Exception( $e->getMessage() );
		} catch ( \Throwable $e ) {
			throw $this->unexpected( 'Cancelling a posting failed', $e );
		}

		return [
			'requested' => 1,
			'accepted'  => 1,
			'skipped'   => 0,
			'failed'    => 0,
			'rows'      => $this->build_rows( $call['account'], $call['targets'] ),
			/* translators: %s: the marketplace's word for a posting, capitalised: «Отправление». */
			'messages'  => [ 'action_status_done' => sprintf( __( '%s отменено. Заказ обновится в течение нескольких минут.', 'woodev-plugin-framework' ), Posting_Noun::capitalised( $this->noun->one() ) ) ],
		];
	}

	/**
	 * The reason a cancellation request carries; none for a marketplace whose cancellation takes no reason.
	 *
	 * @param array<string,mixed> $payload Validated fields.
	 * @return array{0:int,1:string} Reason id and free text.
	 * @throws Action_Input_Exception When a required reason or its explanation is missing.
	 */
	private function cancel_reason_of( array $payload ): array {
		if ( ! $this->cancel->needs_reason() ) {
			return [ 0, '' ];
		}

		$reason_id = (int) ( $payload['reason'] ?? 0 );
		$message   = trim( (string) ( $payload['message'] ?? '' ) );

		if ( $reason_id < 1 ) {
			throw new Action_Input_Exception( [ 'reason' => __( 'Выберите причину отмены.', 'woodev-plugin-framework' ) ] );
		}

		if ( '' === $message && $this->cancel->needs_message( $reason_id ) ) {
			throw new Action_Input_Exception( [ 'message' => __( 'Опишите причину отмены.', 'woodev-plugin-framework' ) ] );
		}

		return [ $reason_id, $message ];
	}

	/**
	 * @param string $action Action id of a request.
	 * @return bool Whether it is one of the adapter's seller actions.
	 */
	private function is_seller_action( string $action ): bool {
		return null !== $this->seller && $this->seller->handles( $action );
	}

	/**
	 * @param string $action Action id of a request.
	 * @return bool Whether it is «add to a shipment».
	 */
	private function is_shipment_action( string $action ): bool {
		return null !== $this->shipments && $this->shipments->handles( $action );
	}

	/**
	 * @param string $action Action id of a request.
	 * @return bool Whether it is one of the adapter's actions on one unit.
	 */
	private function is_unit_action( string $action ): bool {
		return null !== $this->seller && $this->seller->handles_unit( $action );
	}

	/**
	 * The WooCommerce orders of the asked postings, in the order asked.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return \WC_Order[]
	 * @throws Action_State_Exception When one of them cannot be loaded.
	 */
	private function orders_of_call( array $call ): array {
		$found  = $this->orders( array_column( $call['targets'], 'order_id' ) );
		$orders = [];

		foreach ( $call['targets'] as $target ) {
			if ( ! isset( $found[ $target['order_id'] ] ) ) {
				throw new Action_State_Exception( __( 'Заказ не найден. Обновите страницу.', 'woodev-plugin-framework' ) );
			}

			$orders[] = $found[ $target['order_id'] ];
		}

		return $orders;
	}

	/**
	 * @return string Why a finished posting cannot be cancelled.
	 */
	private function finished_refusal(): string {
		/* translators: %s: the marketplace's word for a posting, «отправление». */
		return sprintf( __( 'Это %s уже завершено или отменено, отменить его нельзя.', 'woodev-plugin-framework' ), $this->noun->one() );
	}

	/**
	 * The WooCommerce order of a cancellation, once the account and the licence allow cancelling.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return \WC_Order
	 * @throws Action_State_Exception When they do not, or the order cannot be loaded.
	 */
	private function order_to_cancel( array $call ): \WC_Order {
		$refusal = $this->cancel->refusal( $call['account'] );

		if ( null !== $refusal ) {
			throw new Action_State_Exception( $refusal );
		}

		return $this->order_of_call( $call );
	}

	/**
	 * The WooCommerce order of the one asked posting.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return \WC_Order
	 * @throws Action_State_Exception When the order cannot be loaded.
	 */
	private function order_of_call( array $call ): \WC_Order {
		$order = $this->order( $call['targets'][0]['order_id'] );

		if ( null === $order ) {
			throw new Action_State_Exception( __( 'Заказ не найден. Обновите страницу.', 'woodev-plugin-framework' ) );
		}

		return $order;
	}

	/**
	 * Refuses a write the account cannot make.
	 *
	 * @param Account $account Account.
	 * @return void
	 * @throws Action_State_Exception When the plugin's write gate refuses the account.
	 */
	private function require_write( Account $account ): void {
		$refusal = $this->gate->write_refusal( $account );

		if ( '' !== $refusal ) {
			throw new Action_State_Exception( $refusal );
		}
	}

	/**
	 * Why a label cannot be asked for the one asked posting: it is finished, not ready, or the marketplace has not allowed it.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return string The sentence for the merchant; empty when the label can be asked for.
	 * @throws Action_State_Exception When the order cannot be loaded.
	 */
	private function label_unavailable( array $call ): string {
		return $this->gate->label_reason( $this->order_of_call( $call ), $call['targets'][0]['status_raw'], $call['targets'][0]['is_terminal'] );
	}

	/**
	 * The plan of a label request: one posting, which is not asked for twice while its labels are being made.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return array<string,mixed>
	 */
	private function label_plan( array $call ): array {
		$key = $call['targets'][0]['external_key'];

		if ( $this->labels->states( $call['account']->id(), [ $key ] )[ $key ]['open_task'] > 0 ) {
			return $this->refused_plan( __( 'Этикетки для этого заказа уже готовятся — дождитесь результата.', 'woodev-plugin-framework' ), $this->order_name( $call ) );
		}

		if ( $this->labels->covering( $call['account']->id(), [ $key ] ) < 1 ) { // A stored label of this order alone is only downloaded, which no gate stops.
			$this->require_write( $call['account'] );

			$unavailable = $this->label_unavailable( $call );

			if ( '' !== $unavailable ) {
				return $this->refused_plan( $unavailable, $this->order_name( $call ) );
			}
		}

		return [
			'requested' => 1,
			'eligible'  => 1,
			'skipped'   => 0,
		];
	}

	/**
	 * Answers with the ready label of this order alone, or asks the marketplace for one: a batch file that also holds the order is
	 * not handed over.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the licence or the marketplace does not allow the request.
	 */
	private function label_apply( array $call ): array {
		$account = $call['account'];
		$key     = $call['targets'][0]['external_key'];
		$state   = $this->labels->states( $account->id(), [ $key ] )[ $key ];

		if ( $state['open_task'] > 0 ) {
			return $this->refused_result( __( 'Этикетки для этого заказа уже готовятся — дождитесь результата.', 'woodev-plugin-framework' ), $this->order_name( $call ) );
		}

		$document = $this->labels->covering( $account->id(), [ $key ] );

		if ( $document > 0 ) {
			return $this->download_result( $document );
		}

		$this->require_write( $account );

		$unavailable = $this->label_unavailable( $call );

		if ( '' !== $unavailable ) {
			return $this->refused_result( $unavailable, $this->order_name( $call ) ); // No remote call for a posting that cannot have a label.
		}

		try {
			$this->labels->request( $account, [ $key ] );
		} catch ( Label_Exception $e ) {
			throw new Action_State_Exception( $e->getMessage() );
		} catch ( \Throwable $e ) {
			throw $this->unexpected( 'Asking for labels failed', $e );
		}

		$document = $this->labels->covering( $account->id(), [ $key ] );

		if ( $document > 0 ) {
			return $this->download_result( $document ); // The marketplace answered at once: nothing is queued.
		}

		return [
			'requested' => 1,
			'accepted'  => 1,
			'skipped'   => 0,
			'failed'    => 0,
			'queued'    => true,
			'rows'      => $this->build_rows( $account, $call['targets'] ),
		];
	}

	/**
	 * Resolves the labels that can share one file, with the same refusal sentences as a row request.
	 *
	 * Preparing orders are excluded before the exact document lookup. A ready file for the remainder is a read. Without one,
	 * every remaining order is checked before requesting a new file, even when it already has a single label. A skipped order is
	 * named by its number, as in the other bulk actions.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return array{keys:string[],document:int,groups:array<int,array<string,mixed>>}
	 */
	private function bulk_label_selection( array $call ): array {
		$account   = $call['account'];
		$orders    = $this->orders_of_call( $call );
		$tasks     = $this->labels->open_tasks( $account->id(), array_column( $call['targets'], 'external_key' ) );
		$remaining = [];
		$groups    = [];

		foreach ( $call['targets'] as $index => $target ) {
			if ( $tasks[ $target['external_key'] ] > 0 ) {
				$groups[] = [ 'skipped', __( 'Этикетки для этого заказа уже готовятся — дождитесь результата.', 'woodev-plugin-framework' ), Site_Orders_Seller::example( $orders[ $index ] ) ];
			} else {
				$remaining[ $index ] = $target;
			}
		}

		$keys     = array_column( $remaining, 'external_key' );
		$document = $this->labels->covering( $account->id(), $keys );

		if ( [] !== $keys && $document < 1 ) {
			$this->require_write( $account );
			$eligible = [];

			foreach ( $remaining as $index => $target ) {
				$reason = $this->gate->label_reason( $orders[ $index ], $target['status_raw'], $target['is_terminal'] );

				if ( '' === $reason ) {
					$eligible[] = $target['external_key'];
				} else {
					$groups[] = [ 'skipped', $reason, Site_Orders_Seller::example( $orders[ $index ] ) ];
				}
			}

			if ( $eligible !== $keys ) {
				$document = $this->labels->covering( $account->id(), $eligible );
			}

			$keys = $eligible;
		}

		return [
			'keys'     => $keys,
			'document' => $document,
			'groups'   => Site_Orders_Seller::report_groups( $groups ),
		];
	}

	/**
	 * Plans one file for the eligible ticked orders, like the other bulk actions skipping unavailable orders.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return array<string,mixed>
	 */
	private function bulk_label_plan( array $call ): array {
		$selection = $this->bulk_label_selection( $call );

		return [
			'requested' => count( $call['targets'] ),
			'eligible'  => count( $selection['keys'] ),
			'skipped'   => count( $call['targets'] ) - count( $selection['keys'] ),
			'groups'    => $selection['groups'],
		];
	}

	/**
	 * Downloads the exact set, or requests it through the same service and scheduler as a row action.
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the licence or the marketplace refuses the request.
	 */
	private function bulk_label_apply( array $call ): array {
		$selection = $this->bulk_label_selection( $call );
		$keys      = $selection['keys'];
		$account   = $call['account'];
		$result    = [
			'requested' => count( $call['targets'] ),
			'accepted'  => count( $keys ),
			'skipped'   => count( $call['targets'] ) - count( $keys ),
			'failed'    => 0,
			'groups'    => $selection['groups'],
		];

		if ( [] === $keys ) {
			return $result + [ 'rows' => $this->build_rows( $account, $call['targets'] ) ];
		}

		$document = $selection['document'];

		if ( $document < 1 ) {
			try {
				$this->labels->request( $account, $keys );
			} catch ( Label_Exception $e ) {
				throw new Action_State_Exception( $e->getMessage() );
			} catch ( \Throwable $e ) {
				throw $this->unexpected( 'Asking for labels failed', $e );
			}

			$document = $this->labels->covering( $account->id(), $keys );
		}

		$result['rows'] = $this->build_rows( $account, $call['targets'] );

		if ( $document > 0 ) {
			return $result + $this->download_result( $document );
		}

		return $result + [
			'queued'   => true,
			'messages' => [ 'action_status_queued' => __( 'Этикетки запрошены у маркетплейса. Когда они будут готовы, отметьте те же заказы и снова выберите «Этикетки».', 'woodev-plugin-framework' ) ],
		];
	}

	/**
	 * The result that hands a stored label document over.
	 *
	 * @param int $document_id Document id.
	 * @return array<string,mixed>
	 */
	private function download_result( int $document_id ): array {
		return [
			'requested' => 1,
			'accepted'  => 1,
			'skipped'   => 0,
			'failed'    => 0,
			'download'  => [
				'url'      => $this->labels->url( $document_id ),
				'filename' => '',
				'open'     => $this->labels->is_page( $document_id ),
			],
		];
	}

	/**
	 * The one asked order as the merchant knows it: «№ 123».
	 *
	 * @param array{account:Account,targets:array<int,array<string,mixed>>} $call Resolved call.
	 * @return string
	 * @throws Action_State_Exception When the order cannot be loaded.
	 */
	private function order_name( array $call ): string {
		return Site_Orders_Seller::example( $this->order_of_call( $call ) );
	}

	/**
	 * A plan in which the one asked order cannot go, with the reason.
	 *
	 * @param string $reason  What the merchant reads.
	 * @param string $example The order as the merchant knows it: «№ 123».
	 * @return array<string,mixed>
	 */
	private function refused_plan( string $reason, string $example ): array {
		return [
			'requested' => 1,
			'eligible'  => 0,
			'skipped'   => 1,
			'groups'    => $this->refusal_groups( $reason, $example ),
		];
	}

	/**
	 * An apply in which the one asked order was skipped, with the reason.
	 *
	 * @param string $reason  What the merchant reads.
	 * @param string $example The order as the merchant knows it: «№ 123».
	 * @return array<string,mixed>
	 */
	private function refused_result( string $reason, string $example ): array {
		return [
			'requested' => 1,
			'accepted'  => 0,
			'skipped'   => 1,
			'failed'    => 0,
			'groups'    => $this->refusal_groups( $reason, $example ),
		];
	}

	/**
	 * @param string $reason  Reason.
	 * @param string $example The order as the merchant knows it.
	 * @return array<int,array<string,mixed>>
	 */
	private function refusal_groups( string $reason, string $example ): array {
		return [
			[
				'kind'     => 'skipped',
				'reason'   => $reason,
				'count'    => 1,
				'examples' => [ $example ],
			],
		];
	}

	/**
	 * Logs a failure that is not a sentence for the merchant and turns it into one.
	 *
	 * @param string     $what What was being done.
	 * @param \Throwable $e    The failure.
	 * @return Action_State_Exception
	 */
	private function unexpected( string $what, \Throwable $e ): Action_State_Exception {
		if ( null !== $this->log_error ) {
			call_user_func( $this->log_error, sprintf( '%s: %s: %s', $what, get_class( $e ), $e->getMessage() ) );
		}

		return new Action_State_Exception( __( 'Маркетплейс не ответил. Повторите позже.', 'woodev-plugin-framework' ) );
	}

	/**
	 * Builds the rows of listed items, with the activity of each. An item whose order cannot be loaded (deleted
	 * between the query and now) is left out.
	 *
	 * @param Account                        $account Account.
	 * @param array<int,array<string,mixed>> $items   Items, in display order.
	 * @return array<int,array<string,mixed>>
	 */
	private function build_rows( Account $account, array $items ): array {
		if ( [] === $items ) {
			return [];
		}

		$orders   = $this->orders( array_column( $items, 'order_id' ) );
		$states   = null === $this->labels ? [] : $this->labels->states( $account->id(), array_column( $items, 'external_key' ) );
		$activity = $this->activity->for_items( $items, $states );
		$refusal  = $this->gate->write_refusal( $account );
		$rows     = [];

		foreach ( $items as $item ) {
			if ( ! isset( $orders[ $item['order_id'] ] ) ) {
				continue;
			}

			$order  = $orders[ $item['order_id'] ];
			$rows[] = $this->rows->row(
				$account->id(),
				$item,
				$order,
				$activity[ $item['order_id'] ],
				$refusal,
				( $states[ $item['external_key'] ]['document_id'] ?? 0 ) > 0,
				$this->extra_states( $account, $order ),
				null !== $this->labels || null !== $this->shipments || ( null !== $this->seller && $this->seller->has_bulk() ),
				null !== $this->units && $this->units->has_units( $order )
			);
		}

		return $rows;
	}

	/**
	 * @param Account   $account Account.
	 * @param \WC_Order $order   Order.
	 * @return array<int,array{id:string,enabled:bool,reason:string}> The states of the seller actions and of «add to a shipment».
	 */
	private function extra_states( Account $account, \WC_Order $order ): array {
		$states = null === $this->seller ? [] : $this->seller->row_states( $account, $order );

		return null === $this->shipments ? $states : array_merge( $states, $this->shipments->row_states( $account, $order ) );
	}

	/**
	 * The WooCommerce orders of a page, by id: one query on either storage.
	 *
	 * The ids go in `post__in`: `include` is not an argument of `wc_get_orders()` and HPOS ignores it silently, returning the newest
	 * orders instead — an account whose orders are not the newest ones then got no rows while the reader (SQL) counted them.
	 *
	 * @param int[] $order_ids Order ids.
	 * @return array<int,\WC_Order>
	 */
	private function orders( array $order_ids ): array {
		$found  = wc_get_orders(
			[
				'type'     => 'shop_order',
				'post__in' => $order_ids,
				'limit'    => count( $order_ids ),
			]
		);
		$orders = [];

		foreach ( is_array( $found ) ? $found : [] as $order ) {
			if ( $order instanceof \WC_Order ) {
				$orders[ (int) $order->get_id() ] = $order;
			}
		}

		return $orders;
	}

	/**
	 * @param int $order_id Order id.
	 * @return \WC_Order|null
	 */
	private function order( int $order_id ): ?\WC_Order {
		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * The order ids named by row ids of the account.
	 *
	 * @param int      $account_id Account.
	 * @param string[] $ids        Row ids.
	 * @return int[]|null Null when any id is malformed or names another account.
	 */
	private function order_ids( int $account_id, array $ids ): ?array {
		$order_ids = [];

		foreach ( $ids as $id ) {
			$order_id = Site_Orders_Ids::order_id( (string) $id, $account_id );

			if ( null === $order_id ) {
				return null;
			}

			$order_ids[] = $order_id;
		}

		return $order_ids;
	}

	/**
	 * The orders named by row ids of the account, a unit's row naming its order.
	 *
	 * @param int      $account_id Account.
	 * @param string[] $ids        Row ids.
	 * @return int[]|null Each order once; null when any id is malformed or names another account.
	 */
	private function named_order_ids( int $account_id, array $ids ): ?array {
		$order_ids = [];

		foreach ( $ids as $id ) {
			$unit     = null === $this->units ? null : Site_Orders_Ids::unit( (string) $id, $account_id );
			$order_id = null === $unit ? Site_Orders_Ids::order_id( (string) $id, $account_id ) : $unit['order_id'];

			if ( null === $order_id ) {
				return null;
			}

			$order_ids[ $order_id ] = $order_id;
		}

		return array_values( $order_ids );
	}

	/**
	 * Resolves orders for an action: every one must be a registry row of the account that carries its owner stamp and that the user
	 * may edit.
	 *
	 * @param Account $account   Account.
	 * @param int[]   $order_ids Order ids.
	 * @return array<int,array<string,mixed>>|null The items in the order asked; null when any is not available.
	 */
	private function targets( Account $account, array $order_ids ): ?array {
		$items   = $this->reader->find( $account->id(), $order_ids );
		$owner   = $this->meta->account_owner( $account );
		$targets = [];

		foreach ( $order_ids as $order_id ) {
			$allowed = isset( $items[ $order_id ] ) && '' !== $owner && $this->meta->order_owner( $order_id ) === $owner && true === call_user_func( $this->can_edit, $order_id );

			if ( ! $allowed ) {
				return null;
			}

			$targets[] = $items[ $order_id ];
		}

		return $targets;
	}

	/**
	 * The item of one row id, when it passes the action checks.
	 *
	 * @param Account $account Account.
	 * @param string  $row_id  Row id.
	 * @return array<string,mixed>|null
	 */
	private function target_of_row( Account $account, string $row_id ): ?array {
		$order_ids = '' === $row_id ? null : $this->order_ids( $account->id(), [ $row_id ] );
		$targets   = null === $order_ids ? null : $this->targets( $account, $order_ids );

		return $targets[0] ?? null;
	}

	/**
	 * The order of the row a dialog was opened for, a unit's row naming its order; under the same checks as an action.
	 *
	 * @param Account $account Account.
	 * @param string  $row_id  Row id; empty for a bulk dialog.
	 * @return \WC_Order|null
	 */
	private function order_of_named_row( Account $account, string $row_id ): ?\WC_Order {
		$order_ids = '' === $row_id ? null : $this->named_order_ids( $account->id(), [ $row_id ] );

		if ( null === $order_ids || null === $this->targets( $account, $order_ids ) ) {
			return null;
		}

		return $this->order( $order_ids[0] );
	}

	/**
	 * The row actions this provider declares.
	 *
	 * @return string[]
	 */
	private function offered(): array {
		return self::offered_actions( null !== $this->labels, null !== $this->cancel );
	}

	/**
	 * The account selector's options: the enabled accounts of the marketplace.
	 *
	 * @return array<int,array{value:string,label:string}>
	 */
	private function account_options(): array {
		$options = [];

		foreach ( $this->accounts->all( $this->adapter_id, true ) as $account ) {
			$options[] = [
				'value' => (string) $account->id(),
				'label' => '' === $account->name() ? '#' . $account->id() : $account->name(),
			];
		}

		return $options;
	}

	/**
	 * The WooCommerce order statuses of the filter.
	 *
	 * @return array<int,array{value:string,label:string}>
	 */
	private function status_options(): array {
		$options = [];

		foreach ( (array) wc_get_order_statuses() as $status => $label ) {
			$options[] = [
				'value' => (string) $status,
				'label' => html_entity_decode( (string) $label, ENT_QUOTES, 'UTF-8' ),
			];
		}

		return $options;
	}

	/**
	 * The account the table is open for: enabled, and of this marketplace.
	 *
	 * @param array<string,string> $context Resolved context.
	 * @return Account|null
	 */
	private function account( array $context ): ?Account {
		$id      = $this->account_id( $context );
		$account = $id > 0 ? $this->accounts->get( $id ) : null;

		return null !== $account && $account->is_enabled() && $account->adapter_id() === $this->adapter_id ? $account : null;
	}

	/**
	 * @param array<string,string> $context Resolved context.
	 * @return int 0 when the table has no account.
	 */
	private function account_id( array $context ): int {
		return (int) ( $context['account_id'] ?? 0 );
	}
}
