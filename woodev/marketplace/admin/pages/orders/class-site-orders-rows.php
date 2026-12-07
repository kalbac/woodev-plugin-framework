<?php
/**
 * The rows of the «Заказы» table.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Orders;

use Woodev\Framework\Marketplace\Admin\Order\Order_Deadlines;
use Woodev\Framework\Marketplace\Admin\Shared\Plain_Price;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Action_Gate;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Numbers;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Status_Names;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Status_Text;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a registry item and its WooCommerce order into a row of the records engine: the cells of
 * {@see Site_Orders_Definition}, the row actions and the activity. The engine escapes and checks every cell, so the cells here are
 * plain values.
 *
 * @since 2.1.5
 */
final class Site_Orders_Rows {
	/**
	 * Order status (without `wc-`) => badge tone, for an order the marketplace has sent no status for. A status of another plugin is
	 * neutral.
	 */
	private const TONES = [
		'pending'    => 'warning',
		'on-hold'    => 'warning',
		'processing' => 'info',
		'completed'  => 'success',
		'cancelled'  => 'danger',
		'failed'     => 'danger',
		'refunded'   => 'neutral',
	];

	/**
	 * The row action ids the table declares.
	 *
	 * @var string[]
	 */
	private $offered;

	/**
	 * Whether the user may edit an order: `function ( int $order_id ): bool`.
	 *
	 * @var callable
	 */
	private $can_edit;

	/**
	 * Whether the marketplace has finished with the posting of an order: `function ( \WC_Order $order ): bool`.
	 *
	 * @var callable
	 */
	private $is_finished;

	/**
	 * The adapter's own names of posting statuses; null when it has none.
	 *
	 * @var Posting_Status_Names|null
	 */
	private $status_names;

	/**
	 * Whether the write actions are on offer for a posting; null when the table asks nothing beyond the user's right and the finished state.
	 *
	 * @var Posting_Action_Gate|null
	 */
	private $gate;

	/**
	 * Names of the delivery schemes by code, when the table has a scheme column; empty otherwise.
	 *
	 * @var array<string,string>
	 */
	private $schemes;

	/**
	 * The delivery service's link and notice of a seller-delivered order; null for a marketplace that has none.
	 *
	 * @var Site_Orders_Carrier|null
	 */
	private $carrier;

	/**
	 * What the posting column shows; null for the registry key.
	 *
	 * @var Posting_Numbers|null
	 */
	private $numbers;

	/**
	 * The deadlines of orders; null for a marketplace that reports none.
	 *
	 * @var Order_Deadlines|null
	 */
	private $deadlines;

	/**
	 * Creates the builder.
	 *
	 * @since 2.1.5
	 *
	 * @param string[]                  $offered     Row action ids the table declares.
	 * @param callable                  $can_edit    `function ( int $order_id ): bool`, the object right to edit an order.
	 * @param callable                  $is_finished `function ( \WC_Order $order ): bool`, whether the posting can no longer be cancelled.
	 * @param Posting_Status_Names|null $status_names The adapter's own names of posting statuses, when it has them.
	 * @param Posting_Action_Gate|null  $gate        Whether «Отменить» and «Этикетки» are on offer for a posting (since 2.1.17); null offers them to everyone who may edit the order.
	 * @param array<string,string>      $schemes     Names of the delivery schemes by code, when the table shows them (since 2.1.29, {@see Site_Orders_Definition::has_scheme_choice()}).
	 * @param Site_Orders_Carrier|null  $carrier     The delivery service's link and notice (since 2.1.29).
	 * @param Posting_Numbers|null      $numbers     What the posting column shows (since 2.1.34); null shows the registry key.
	 * @param Order_Deadlines|null      $deadlines   The deadlines shown under the status (since 2.1.36).
	 */
	public function __construct( array $offered, callable $can_edit, callable $is_finished, ?Posting_Status_Names $status_names = null, ?Posting_Action_Gate $gate = null, array $schemes = [], ?Site_Orders_Carrier $carrier = null, ?Posting_Numbers $numbers = null, ?Order_Deadlines $deadlines = null ) {
		$this->deadlines    = $deadlines;
		$this->numbers      = $numbers;
		$this->carrier      = $carrier;
		$this->schemes      = Site_Orders_Definition::has_scheme_choice( $schemes ) ? $schemes : [];
		$this->offered      = $offered;
		$this->can_edit     = $can_edit;
		$this->is_finished  = $is_finished;
		$this->status_names = $status_names;
		$this->gate         = $gate;
	}

	/**
	 * The options of the «Статус на маркетплейсе» filter: one per name a status badge shows, so the filter and the column say
	 * the same words, with the count of every code under it. The value is one of those codes: the selected one when its name is
	 * this one, so the select keeps showing it.
	 *
	 * @since 2.1.13
	 * @since 2.1.44 One option per name, and the selected code.
	 *
	 * @param array<string,int> $counts   Orders by stored posting status.
	 * @param string            $selected The stored posting status the table is filtered by, or ''.
	 * @return array<int,array{value:string,label:string,count:int}> The records engine's facet shape.
	 */
	public function posting_status_options( array $counts, string $selected = '' ): array {
		$chosen  = '' === $selected ? '' : $this->posting_status_label( $selected );
		$options = [];

		foreach ( $counts as $code => $count ) {
			$label = $this->posting_status_label( (string) $code );

			if ( ! isset( $options[ $label ] ) ) {
				$options[ $label ] = [
					'value' => Site_Orders_Filter::posting_status_value( $label === $chosen ? $selected : (string) $code ),
					'label' => $label,
					'count' => 0,
				];
			}

			$options[ $label ]['count'] += (int) $count;
		}

		return array_values( $options );
	}

	/**
	 * The codes among the given ones that are shown under the same name as a code.
	 *
	 * @since 2.1.44
	 *
	 * @param string   $code  A stored posting status.
	 * @param string[] $codes Stored posting statuses.
	 * @return string[] The code itself first.
	 */
	public function same_named_statuses( string $code, array $codes ): array {
		$label = $this->posting_status_label( $code );
		$same  = [ $code ];

		foreach ( $codes as $other ) {
			if ( (string) $other !== $code && $this->posting_status_label( (string) $other ) === $label ) {
				$same[] = (string) $other;
			}
		}

		return $same;
	}

	/**
	 * Names a stored posting status the way its badge does.
	 *
	 * @param string $code Stored posting status.
	 * @return string
	 */
	private function posting_status_label( string $code ): string {
		return Posting_Status_Text::label( $code, $this->status_names );
	}

	/**
	 * Tells whether the posting column shows the adapter's text, which the SQL cannot sort by.
	 *
	 * @since 2.1.34
	 *
	 * @return bool
	 */
	public function has_posting_numbers(): bool {
		return null !== $this->numbers;
	}

	/**
	 * Adds to the table's definition what the rows can carry beyond it: the delivery service's links.
	 *
	 * @since 2.1.29
	 *
	 * @param array<string,mixed> $definition The table's definition.
	 * @return array<string,mixed>
	 */
	public function extend_definition( array $definition ): array {
		return null === $this->carrier ? $definition : $this->carrier->extend_definition( $definition );
	}

	/**
	 * Builds a row.
	 *
	 * @since 2.1.5
	 *
	 * @param int                                                    $account_id Account.
	 * @param array<string,mixed>                                    $item       The registry item.
	 * @param \WC_Order                                              $order      Its WooCommerce order.
	 * @param array<string,mixed>                                    $activity   Activity of the row.
	 * @param string                                                 $write_refusal Why the account cannot write to the marketplace (since 2.1.17); empty when it can.
	 * @param bool                                                   $label_stored  Whether a ready label of this posting alone is stored (since 2.1.17; a batch file does not count since 2.1.51): its download is a read, so the label action stays on.
	 * @param array<int,array{id:string,enabled:bool,reason:string}> $seller_actions The states of the order's seller actions (since 2.1.27).
	 * @param bool                                                   $bulk          Whether the table has bulk actions (since 2.1.27): the row of an order the user may edit can then be ticked.
	 * @param bool                                                   $has_units     Whether the row can be opened into the order's units (since 2.1.28).
	 * @return array<string,mixed>
	 */
	public function row( int $account_id, array $item, \WC_Order $order, array $activity, string $write_refusal = '', bool $label_stored = false, array $seller_actions = [], bool $bulk = false, bool $has_units = false ): array {
		$editable = true === call_user_func( $this->can_edit, $item['order_id'] );
		$url      = $editable ? (string) $order->get_edit_order_url() : '';
		$cells    = $this->cells( $item, $order, $url );
		$actions  = $this->with_seller_actions( $this->actions( $item, $order, $editable, $url, $write_refusal, $label_stored ), $seller_actions, $editable );

		if ( null !== $this->carrier ) {
			$actions         = $this->carrier->with_link( $actions, $order );
			$cells['status'] = $this->carrier->with_notice( $cells['status'], $order );
		}

		return [
			'id'           => Site_Orders_Ids::row_id( $account_id, $item['order_id'] ),
			'revision'     => substr( md5( (string) wp_json_encode( [ $cells, $activity['processes'], $actions ] ) ), 0, 16 ), // The actions count: a posting the marketplace stops allowing a cancel for must redraw its row.
			'cells'        => $cells,
			'actions'      => $actions,
			'selectable'   => $bulk && $editable,
			'has_children' => $has_units,
			'activity'     => $activity,
		];
	}

	/**
	 * @param array<string,mixed> $item  Item.
	 * @param \WC_Order           $order Order.
	 * @param string              $url   Edit address; empty without the right.
	 * @return array<string,mixed>
	 */
	private function cells( array $item, \WC_Order $order, string $url ): array {
		$cells = [
			'order'    => [ $this->order_number( $order, $url ) ],
			'posting'  => $this->posting_text( $item ),
			'status'   => $this->with_deadline( $this->status_items( $order, $item['status_raw'] ), $order ),
			'date'     => $this->date( $order ),
			'customer' => $this->customer( $order ),
			'total'    => $this->total( $order ),
			'actions'  => null,
		];

		if ( [] !== $this->schemes ) {
			$code            = (string) ( $item['scheme'] ?? '' );
			$cells['scheme'] = '' === $code ? null : ( $this->schemes[ $code ] ?? $code );
		}

		return $cells;
	}

	/**
	 * What the posting column shows: the adapter's number when it names one, else the registry key.
	 *
	 * @param array<string,mixed> $item The registry item.
	 * @return string
	 */
	private function posting_text( array $item ): string {
		$number = null === $this->numbers ? '' : trim( $this->numbers->posting_column_text( $item['external_key'], $item['member_ids'] ?? [] ) );

		return '' === $number ? $item['external_key'] : $number;
	}

	/**
	 * «№ 123», a link to the order when the user may open it.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $url   Edit address; empty without the right.
	 * @return array{type:string,value:mixed}
	 */
	private function order_number( \WC_Order $order, string $url ): array {
		$label = '№ ' . $order->get_order_number();

		if ( '' === $url ) {
			return [
				'type'  => 'text',
				'value' => $label,
			];
		}

		return [
			'type'  => 'link',
			'value' => [
				'label' => $label,
				'url'   => $url,
			],
		];
	}

	/**
	 * One badge: the marketplace's own status in Russian. An order the marketplace has sent no status for shows the WooCommerce one.
	 *
	 * @param \WC_Order $order      Order.
	 * @param string    $status_raw The marketplace's status.
	 * @return array<int,array{type:string,value:mixed}>
	 */
	private function status_items( \WC_Order $order, string $status_raw ): array {
		if ( '' !== $status_raw ) {
			return [
				[
					'type'  => 'badge',
					'value' => [
						'label' => Posting_Status_Text::label( $status_raw, $this->status_names ),
						'tone'  => Posting_Status_Text::tone( $status_raw, $this->status_names ),
					],
				],
			];
		}

		$status = (string) $order->get_status();

		return [
			[
				'type'  => 'badge',
				'value' => [
					'label' => html_entity_decode( (string) wc_get_order_status_name( $status ), ENT_QUOTES, 'UTF-8' ),
					'tone'  => self::TONES[ $status ] ?? 'neutral',
				],
			],
		];
	}

	/**
	 * Puts under a row's status the deadline the order waits for, when the adapter reports one.
	 *
	 * @param array<int,array{type:string,value:mixed}> $status The items of the status cell.
	 * @param \WC_Order                                 $order  Order.
	 * @return array<int,array{type:string,value:mixed}>
	 */
	private function with_deadline( array $status, \WC_Order $order ): array {
		$deadline = null === $this->deadlines ? null : $this->deadlines->order_deadline( $order );

		if ( null !== $deadline ) {
			$status[] = [
				'type'  => 'text',
				'value' => $deadline->label() . ' ' . $deadline->due_text(),
			];
		}

		return $status;
	}

	/**
	 * @param \WC_Order $order Order.
	 * @return string|null The buyer's name; null when the order has none.
	 */
	private function customer( \WC_Order $order ): ?string {
		$name = trim( (string) $order->get_formatted_billing_full_name() );

		return '' === $name ? null : $name;
	}

	/**
	 * @param \WC_Order $order Order.
	 * @return string|null ISO 8601 time in UTC; null for an order with no date.
	 */
	private function date( \WC_Order $order ): ?string {
		$created = $order->get_date_created();

		return null === $created ? null : gmdate( 'Y-m-d\TH:i:s\Z', $created->getTimestamp() );
	}

	/**
	 * The order total as the shop writes a price, as plain text.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private function total( \WC_Order $order ): string {
		return Plain_Price::format( $order->get_total(), (string) $order->get_currency() );
	}

	/**
	 * The actions of a row, each with a reason when it is off. The cancel action is left out of a finished posting's row; a write action
	 * the account cannot make, or the marketplace does not allow for this posting, stays on the row but off, with the reason — the way
	 * «Заказы доставки» shows an action it cannot run.
	 *
	 * @param array<string,mixed> $item          The registry item.
	 * @param \WC_Order           $order         Order.
	 * @param bool                $editable      Whether the user may edit the order.
	 * @param string              $url           Edit address; empty without the right.
	 * @param string              $write_refusal Why the account cannot write to the marketplace; empty when it can.
	 * @param bool                $label_stored  Whether a ready label of this posting alone is stored.
	 * @return array<int,array<string,mixed>>
	 */
	private function actions( array $item, \WC_Order $order, bool $editable, string $url, string $write_refusal, bool $label_stored ): array {
		$actions = [];

		foreach ( $this->offered as $id ) {
			// A finished posting cannot be cancelled: the row does not offer the action at all.
			if ( Site_Orders_Definition::CANCEL === $id && $editable && true === call_user_func( $this->is_finished, $order ) ) {
				continue;
			}

			$actions[] = $this->action( $id, $item, $order, $editable, $url, $write_refusal, $label_stored );
		}

		return $actions;
	}

	/**
	 * @param string              $id            Action id.
	 * @param array<string,mixed> $item          The registry item.
	 * @param \WC_Order           $order         Order.
	 * @param bool                $editable      Whether the user may edit the order.
	 * @param string              $url           Edit address.
	 * @param string              $write_refusal Why the account cannot write to the marketplace; empty when it can.
	 * @param bool                $label_stored  Whether a ready label of this posting alone is stored.
	 * @return array<string,mixed>
	 */
	private function action( string $id, array $item, \WC_Order $order, bool $editable, string $url, string $write_refusal, bool $label_stored ): array {
		if ( Site_Orders_Definition::OPEN === $id ) {
			return [
				'id'      => $id,
				'enabled' => '' !== $url,
				'reason'  => '' !== $url ? '' : __( 'Нет права открывать этот заказ.', 'woodev-plugin-framework' ),
			] + ( '' === $url ? [] : [ 'url' => $url ] );
		}

		if ( ! $editable ) {
			return [
				'id'      => $id,
				'enabled' => false,
				'reason'  => __( 'Нет права изменять этот заказ.', 'woodev-plugin-framework' ),
			];
		}

		$reason = $this->unavailable_reason( $id, $item, $order, $write_refusal, $label_stored );

		return [
			'id'      => $id,
			'enabled' => '' === $reason,
			'reason'  => $reason,
		];
	}

	/**
	 * Puts the seller actions before the cancellation. A user who may not edit the order sees them off, like the built-in ones.
	 *
	 * @param array<int,array<string,mixed>>                         $actions  Built-in actions of the row.
	 * @param array<int,array{id:string,enabled:bool,reason:string}> $seller   Seller action states.
	 * @param bool                                                   $editable Whether the user may edit the order.
	 * @return array<int,array<string,mixed>>
	 */
	private function with_seller_actions( array $actions, array $seller, bool $editable ): array {
		if ( ! $editable ) {
			$seller = array_map(
				static function ( array $state ): array {
					return [
						'id'      => $state['id'],
						'enabled' => false,
						'reason'  => __( 'Нет права изменять этот заказ.', 'woodev-plugin-framework' ),
					];
				},
				$seller
			);
		}

		$at = array_search( Site_Orders_Definition::CANCEL, array_column( $actions, 'id' ), true );

		array_splice( $actions, false === $at ? count( $actions ) : $at, 0, $seller );

		return $actions;
	}

	/**
	 * Why a write action is off for this posting: the account cannot write, the marketplace does not allow the action now, or (for a
	 * label) the posting is not ready for one.
	 *
	 * @param string              $id            Action id, `label` or `cancel`.
	 * @param array<string,mixed> $item          The registry item.
	 * @param \WC_Order           $order         Order.
	 * @param string              $write_refusal Why the account cannot write to the marketplace; empty when it can.
	 * @param bool                $label_stored  Whether a ready label of this posting alone is stored.
	 * @return string The sentence for the merchant; empty when the action is on.
	 */
	private function unavailable_reason( string $id, array $item, \WC_Order $order, string $write_refusal, bool $label_stored ): string {
		if ( $label_stored && Site_Orders_Definition::LABEL === $id ) {
			return ''; // A label that is already made is downloaded, not asked for: that is a read, whatever the marketplace allows now.
		}

		if ( '' !== $write_refusal ) {
			return $write_refusal;
		}

		if ( null === $this->gate ) {
			return '';
		}

		if ( Site_Orders_Definition::CANCEL === $id ) {
			return $this->gate->cancel_reason( $order );
		}

		return $this->gate->label_reason( $order, (string) $item['status_raw'], true === $item['is_terminal'] );
	}
}
