<?php
/**
 * Shipping orders — admin order wizard service: create / update / load
 *
 * @since 2.0.2
 *
 * @package Woodev\Framework\Shipping
 */

namespace Woodev\Framework\Shipping\Admin\Orders;

use Woodev\Framework\Shipping\Delivery_On_Receipt;
use Woodev\Framework\Shipping\Order\{Order_Currency, Order_Lock, Order_Marker};
use Woodev\Framework\Shipping\Location\Location_Record;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Admin\\Orders\\Order_Editor' ) ) :

	/**
	 * Creates, updates and loads the WooCommerce orders the admin order wizard works on
	 * (#710 spec D4 / D5, card #968).
	 *
	 * **One writer.** An order made here is written exactly like a checkout one: the carrier's
	 * own checkout handler persists the managed fields
	 * ({@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::persist_values()}), and the
	 * carrier marker goes through {@see Order_Marker} inside that same call — so a manager's
	 * order appears on the orders page by the very rule a customer's does. The checkout hooks
	 * (`…_checkout_field_saved` / `…_checkout_data_saved` / `…_checkout_processed`) stay
	 * CHECKOUT-ONLY; this path announces itself with `…_admin_order_saved`
	 * ({@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::announce_admin_order_saved()}).
	 *
	 * **Sequence** (create): `wc_create_order()` → addresses → lines at the edited prices → ONE
	 * shipping line from the chosen rate (cost as the manager left it, rate meta copied as
	 * `WC_Checkout` does) → payment method → persistence + marker → `calculate_totals()` → the
	 * status. WooCommerce's own status transition does stock and e-mail (spec C2/C4).
	 *
	 * **E-mail — measured, #962 I0 contradiction 1.** `set_status( 'processing' | 'on-hold' |
	 * 'completed' )` on a fresh order already sends «New order» (and the customer's mail) through
	 * WooCommerce's own `pending_to_*_notification` actions. An explicit extra
	 * `WC_Email_New_Order::trigger()` would DOUBLE-SEND, so none is issued; a `pending` order sends
	 * nothing, exactly like a checkout order awaiting payment. An EDIT sends no «New order»: the
	 * same transition runs on an allowed pending→processing update, so {@see self::apply_status()}
	 * arms the order against that one e-mail and {@see self::mute_new_order_email()} — hooked for
	 * the whole process by {@see Orders_Registry::add_hooks()} — answers «disabled» when WooCommerce
	 * dispatches that transition's notification, synchronously or from its deferred queue (C4, #981).
	 *
	 * **Errors are returned, not thrown**: every public method answers with its result or a
	 * `\WP_Error` whose `data['status']` is the HTTP status of the transport contract — 404 unknown
	 * order or not a row of the orders page, 409 not editable (D5) or being saved by another
	 * request at this moment ({@see self::update()}, #981 round 4), 422 validation errors as data
	 * (`data['errors']`, see {@see Order_Payload_Validator}), 500 anything the service did not foresee.
	 *
	 * @since 2.0.2
	 */
	class Order_Editor {

		/**
		 * Order meta an EDIT arms before its status transition runs: the list of «New order»
		 * notifications that must not go out for this order, one entry per edit whose transition
		 * WooCommerce announces — `[ [ 'transition' => 'woocommerce_order_status_{from}_to_{to}',
		 * 'created_at' => <unix time> ], … ]`, oldest first. {@see self::mute_new_order_email()}
		 * consumes ONE entry the moment WooCommerce asks whether that e-mail is enabled while
		 * dispatching exactly that entry's notification — inside the edit when WooCommerce sends
		 * synchronously, in a later request when it defers (#981). Entries are independent, so two
		 * edits whose notifications are both still queued each mute their own; an entry older than
		 * {@see self::NEW_ORDER_EMAIL_MUTE_TTL} is dropped on every read that writes, and the key is
		 * deleted when nothing is left (#981 round 3). A value of any other shape — round 2's single
		 * string, a foreign write — is treated as no entry at all.
		 *
		 * Installed-site data contract (a meta key of the framework's own): keep byte-for-byte.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 #981 round 3: a list of independent, expiring entries instead of one transition.
		 *
		 * @var string
		 */
		public const NEW_ORDER_EMAIL_MUTE_META = '_woodev_new_order_email_mute';

		/**
		 * How long an entry of {@see self::NEW_ORDER_EMAIL_MUTE_META} keeps muting, in seconds.
		 *
		 * WooCommerce schedules the deferred send for NOW: since 10.8 one Action Scheduler action
		 * per notification at `time()` (`DeferredEmailQueue::dispatch()` → `WC_Action_Queue::add()`
		 * → `as_schedule_single_action( time(), … )`), run by the next queue runner — WP-Cron every
		 * minute or the async runner on shutdown; up to 10.7 a non-blocking loopback request on
		 * `shutdown` with a WP-Cron health check every 5 minutes (`WC_Background_Emailer`). Both are
		 * built to finish within seconds and to retry within minutes. The one bound WooCommerce's
		 * own stack puts on «this should have run by now» is Action Scheduler's past-due threshold,
		 * `action_scheduler_pastdue_actions_seconds` = `DAY_IN_SECONDS` (11.1's bundled Action
		 * Scheduler, `ActionScheduler_AdminView`), so an entry lives exactly that long: a queue that
		 * is merely slow (a backlog, a store whose cron only fires on page views) still meets its
		 * mute, and a queue that is LOST (the action deleted, the loopback never served) stops
		 * muting after a day instead of waiting for the next repeat of that very transition. A
		 * shorter value would only trade the second residual for the first — a real «New order» on
		 * an edit, the thing spec C4 forbids.
		 *
		 * @since 2.0.2 #981 round 3.
		 *
		 * @var int
		 */
		public const NEW_ORDER_EMAIL_MUTE_TTL = DAY_IN_SECONDS;

		/**
		 * How long {@see self::update()} waits for the order's edit lock, in seconds.
		 *
		 * Two admin saves of ONE order are serialised through a MySQL named lock (`GET_LOCK`,
		 * {@see self::update_lock_name()}): the second waits for the first, then reads the order
		 * afresh and acts on the first save's result — a pending→processing edit already made is
		 * not made again, so the «New order» mute {@see self::apply_status()} writes cannot be lost
		 * to a last-write-wins race on the order's meta (#981 round 4: a double submit, two tabs).
		 *
		 * The holder is one admin save: a handful of datastore writes, the carrier's writer and
		 * WooCommerce's own status transition — which, when the store sends its e-mails
		 * synchronously, includes up to two SMTP deliveries, each usually well under a second and
		 * seldom more than a few. Ten seconds covers the slowest realistic holder with margin. It
		 * also stays well under PHP's default `max_execution_time` (30 s) and the usual proxy
		 * timeouts (60 s), so a waiting request that times out answers a clean 409 the wizard can
		 * show instead of dying as a gateway error — and a manager who double-clicked has the first
		 * click's answer long before. A lock held by a request that crashed is freed by MySQL the
		 * moment that connection closes: no wait outlives its holder.
		 *
		 * @since 2.0.2 #981 round 4.
		 *
		 * @var int
		 */
		public const UPDATE_LOCK_TIMEOUT = 10;

		/**
		 * Item meta of a carrier's shipping line added for an order a {@see Delivery_Entry} claims: the carrier's price of the
		 * delivery, the shop's own cost. The line's total is 0, since the buyer does not pay the shop for this delivery.
		 *
		 * Installed-site data contract (a meta key of the framework's own): keep byte-for-byte.
		 *
		 * @since 2.1.29
		 *
		 * @var string
		 */
		public const SELLER_COST_ITEM_META = '_woodev_shipping_seller_cost';

		/**
		 * Carrier registry.
		 *
		 * @since 2.0.2
		 *
		 * @var Orders_Registry
		 */
		private $registry;

		/**
		 * Payload validator.
		 *
		 * @since 2.0.2
		 *
		 * @var Order_Payload_Validator
		 */
		private $validator;

		/**
		 * Seconds an update waits for the order's edit lock ({@see self::UPDATE_LOCK_TIMEOUT}).
		 *
		 * @since 2.0.2 #981 round 4.
		 *
		 * @var int
		 */
		private $lock_timeout;

		/**
		 * The action gate and performer of the orders page — the immediate export (D6) goes
		 * through the very object the row action does.
		 *
		 * @since 2.0.2
		 *
		 * @var Order_Actions
		 */
		private $actions;

		/**
		 * Constructor.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 #981 round 4: `$lock_timeout`.
		 * @since 2.0.2 Card #974: added `$actions`.
		 *
		 * @param Orders_Registry|null         $registry     carrier registry; defaults to the shared singleton.
		 * @param Order_Payload_Validator|null $validator    payload validator; defaults to one over `$registry`.
		 * @param int                          $lock_timeout seconds an update waits for the order's edit lock;
		 *                                                   defaults to {@see self::UPDATE_LOCK_TIMEOUT}.
		 * @param Order_Actions|null           $actions      action gate and performer; defaults to one over `$registry`.
		 */
		public function __construct( ?Orders_Registry $registry = null, ?Order_Payload_Validator $validator = null, int $lock_timeout = self::UPDATE_LOCK_TIMEOUT, ?Order_Actions $actions = null ) {
			$this->registry     = $registry ?? Orders_Registry::instance();
			$this->validator    = $validator ?? new Order_Payload_Validator( $this->registry );
			$this->lock_timeout = max( 0, $lock_timeout );
			$this->actions      = $actions ?? new Order_Actions( $this->registry );
		}

		/**
		 * Creates an order.
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $payload the request body ({@see Order_Payload_Validator} for its shape).
		 * @return \WC_Order|\WP_Error the saved order, or the transport-contract error.
		 */
		public function create( array $payload ) {
			$checked = $this->validator->validate( $payload, false );

			if ( [] !== $checked['errors'] ) {
				return self::validation_error( $checked['errors'] );
			}

			$data        = $checked['data'];
			$customer_id = $this->resolve_customer( $data );

			if ( $customer_id instanceof \WP_Error ) {
				return $customer_id;
			}

			$order = wc_create_order(
				[
					'status'      => 'pending',
					'customer_id' => $customer_id,
					'created_via' => 'admin',
				]
			);

			if ( ! $order instanceof \WC_Order ) {
				return self::error( 'woodev_shipping_order_create_failed', __( 'Не удалось создать заказ.', 'woodev-plugin-framework' ), 500 );
			}

			try {
				$this->write( $order, $data, false );
			} catch ( \DomainException $exception ) {
				$order->delete( true );

				return self::validation_error(
					[
						[
							'field'   => 'shipping_line.cost',
							'code'    => 'delivery_on_receipt_refused',
							'message' => $exception->getMessage(),
						],
					]
				);
			} catch ( \Throwable $exception ) {
				self::log( sprintf( 'creating an order failed: %s', $exception->getMessage() ) );

				// A half-written order would show on the page and confuse the manager: it never existed.
				$order->delete( true );

				return self::error( 'woodev_shipping_order_create_failed', __( 'Не удалось создать заказ.', 'woodev-plugin-framework' ), 500 );
			}

			return self::fresh( $order );
		}

		/**
		 * Updates an order, in place — one save of an order at a time.
		 *
		 * The whole update runs under the order's edit lock ({@see self::lock_order()}): a second
		 * request saving the SAME order waits for the first to finish, then reads the order afresh
		 * — nothing here reads the order before the lock is held, and the REST controller reads
		 * nothing either — so it acts on the first save's result rather than on the state both
		 * requests started from. Without it two simultaneous pending→processing saves (a double
		 * submit, two tabs) each armed and ran the transition, the later meta write dropped the
		 * first save's «New order» mute, and WooCommerce's deferred queue sent one «New order»
		 * (#981 round 4). A lock not granted within {@see self::UPDATE_LOCK_TIMEOUT} — or refused
		 * by the database — is answered 409, the transport contract's «try again» (spec D5), and
		 * nothing is read or written. The lock is released whatever the outcome.
		 *
		 * Refuses unless {@see Order_Actions::is_editable()} holds — checked TWICE: first for the
		 * 404 / 409 answers ahead of the 422 ones, then again on a fresh read right before the
		 * writes, because the row can have been exported while the manager typed (spec D5, the
		 * stale-row race; an export does not take this lock).
		 *
		 * For an order a {@see Delivery_Entry} claims, only the delivery is written ({@see self::write_delivery()}), whether the
		 * order has a carrier yet or not; the rest of the body is ignored.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 #981 round 4: serialised per order through a MySQL named lock.
		 * @since 2.1.29 Card #2010: saves the delivery of an order a {@see Delivery_Entry} claims.
		 *
		 * @param int                  $order_id the order.
		 * @param array<string, mixed> $payload  the request body.
		 * @return \WC_Order|\WP_Error the saved order, or the transport-contract error.
		 */
		public function update( int $order_id, array $payload ) {
			if ( ! $this->lock_order( $order_id ) ) {
				return self::error( 'woodev_shipping_order_busy', __( 'Заказ сейчас сохраняется в другом окне или вкладке. Дождитесь окончания и обновите страницу.', 'woodev-plugin-framework' ), 409 );
			}

			try {
				return $this->update_locked( $order_id, $payload );
			} finally {
				$this->unlock_order( $order_id );
			}
		}

		/**
		 * The update itself, under the order's edit lock ({@see self::update()}).
		 *
		 * @since 2.0.2 #981 round 4 (the body of `update()` up to then).
		 *
		 * @param int                  $order_id the order.
		 * @param array<string, mixed> $payload  the request body.
		 * @return \WC_Order|\WP_Error the saved order, or the transport-contract error.
		 */
		private function update_locked( int $order_id, array $payload ) {
			$row = $this->find_editable_row( $order_id );

			if ( $row instanceof \WP_Error ) {
				return $row;
			}

			$lock_owner = Order_Actions::edit_lock_owner( $row['order'] );

			if ( null !== $lock_owner ) {
				return self::edit_locked_error( $lock_owner['display_name'] );
			}

			Order_Actions::refresh_edit_lock( $row['order'] );

			$checked = null === $row['entry']
				? $this->validator->validate( $payload, true )
				: $this->validator->validate_delivery( $payload );

			if ( [] !== $checked['errors'] ) {
				return self::validation_error( $checked['errors'] );
			}

			$row = $this->find_editable_row( $order_id );

			if ( $row instanceof \WP_Error ) {
				return $row;
			}

			$data  = $checked['data'];
			$order = $row['order'];

			if ( null === $row['entry'] ) {
				$unpriceable = $this->unpriceable_lines( $order, $data['items'] );

				if ( [] !== $unpriceable ) {
					return self::validation_error( $unpriceable );
				}

				$refusal = Delivery_On_Receipt::edit_refusal( $order, $data['shipping_line'], (string) $data['payment_method'] );

				if ( null !== $refusal ) {
					return self::validation_error(
						[
							[
								'field'   => 'payment_method',
								'code'    => 'delivery_on_receipt_lost',
								'message' => $refusal,
							],
						]
					);
				}

				$customer_id = $this->resolve_customer( $data );

				if ( $customer_id instanceof \WP_Error ) {
					return $customer_id;
				}

				$order->set_customer_id( $customer_id );
			}

			try {
				if ( null === $row['entry'] ) {
					$this->write( $order, $data, true );
				} else {
					$this->write_delivery( $order, $data );
				}
			} catch ( \DomainException $exception ) {
				// a refusal with its own sentence for the manager (the delivery paid on receipt), nothing was saved
				return self::validation_error(
					[
						[
							'field'   => 'shipping_line.cost',
							'code'    => 'delivery_on_receipt_refused',
							'message' => $exception->getMessage(),
						],
					]
				);
			} catch ( \Throwable $exception ) {
				self::log( sprintf( 'updating order %1$d failed: %2$s', $order_id, $exception->getMessage() ) );

				return self::error( 'woodev_shipping_order_update_failed', __( 'Не удалось сохранить заказ. Проверьте его в списке — часть изменений могла примениться.', 'woodev-plugin-framework' ), 500 );
			}

			return self::fresh( $order );
		}

		/**
		 * The name of the MySQL named lock that serialises admin saves of one order.
		 *
		 * `woodev_order_edit_{id}_{site}` — see {@see Order_Lock::name()} for the site digest and
		 * the length bound.
		 *
		 * @since 2.0.2 #981 round 4.
		 * @since 2.0.2 #945: built by {@see Order_Lock}, the helper the carrier export shares.
		 *
		 * @param int $order_id the order.
		 * @return string
		 */
		public static function update_lock_name( int $order_id ): string {
			return Order_Lock::name( 'edit', $order_id );
		}

		/**
		 * Takes the order's edit lock, waiting up to the constructor's `$lock_timeout` seconds.
		 *
		 * Protected as the seam the integration tests use to run a concurrent save right before
		 * the lock is taken.
		 *
		 * @since 2.0.2 #981 round 4.
		 *
		 * @param int $order_id the order.
		 * @return bool whether the lock is held; false on a timeout or a database error.
		 */
		protected function lock_order( int $order_id ): bool {
			return Order_Lock::acquire( 'edit', $order_id, $this->lock_timeout );
		}

		/**
		 * Releases the order's edit lock taken by {@see self::lock_order()}.
		 *
		 * @since 2.0.2 #981 round 4.
		 *
		 * @param int $order_id the order.
		 * @return void
		 */
		private function unlock_order( int $order_id ): void {
			Order_Lock::release( 'edit', $order_id );
		}

		/**
		 * The wizard's prefill for one order — everything the steps hold, read back.
		 *
		 * Gated exactly like {@see self::update()}: an order that cannot be edited has nothing to
		 * prefill. For an order a {@see Delivery_Entry} claims, the answer carries `entry: 'delivery'` and `notices`
		 * ({@see self::build_delivery_prefill()}), which opens the wizard on the delivery alone.
		 *
		 * @since 2.0.2
		 * @since 2.1.29 Card #2010: prefills the delivery of an order a {@see Delivery_Entry} claims.
		 *
		 * @param int $order_id the order.
		 * @return array<string, mixed>|\WP_Error the prefill, or the transport-contract error.
		 */
		public function load( int $order_id ) {
			$row = $this->find_editable_row( $order_id );

			if ( $row instanceof \WP_Error ) {
				return $row;
			}

			$lock_owner = Order_Actions::edit_lock_owner( $row['order'] );

			if ( null !== $lock_owner ) {
				return self::edit_locked_error( $lock_owner['display_name'] );
			}

			Order_Actions::refresh_edit_lock( $row['order'] );

			return null === $row['entry']
				? $this->build_prefill( $row['order'], $row['provider'] )
				: $this->build_delivery_prefill( $row['order'], $row['provider'], $row['entry'] );
		}

		/**
		 * The transport error for an order held by another manager's live WooCommerce lock.
		 *
		 * @since 2.0.2
		 *
		 * @param string $display_name current lock holder's display name.
		 * @return \WP_Error the REST 409 response.
		 */
		private static function edit_locked_error( string $display_name ): \WP_Error {
			return self::error(
				'woodev_shipping_order_locked',
				Order_Actions::locked_by_message( $display_name ),
				409
			);
		}

		/**
		 * «Сразу выгрузить перевозчику» — exports an order this service has just created (#710 D6,
		 * card #974; create only — an edit never exports, O4).
		 *
		 * Goes through {@see Order_Actions} exactly as the row action does: the SAME gate
		 * ({@see Order_Actions::is_offered()}, so a status the export is not offered in is refused
		 * with the framework's own reason) and the SAME performer ({@see Order_Actions::perform()}).
		 * The order is never touched on failure — **an export failure does not roll the order
		 * back**; it was created and stays, and the manager can export it from the list later.
		 *
		 * ⚠ The text is the CARRIER's, for the MERCHANT only (the action result's own rule, #608/#610): it
		 * is returned to the caller for the response and is not written to the order, a note or an
		 * e-mail. Nothing here throws — a carrier call that throws is logged and answered with a
		 * generic sentence (the handler has already queued the retry).
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the order {@see self::create()} just returned.
		 * @return array{success: bool, message: string} the outcome, and one merchant-readable
		 *         sentence: the carrier's own text prefixed with its name («СДЭК: …»), or the
		 *         framework's own words when the carrier gave none.
		 */
		public function export_created( \WC_Order $order ): array {
			$order->read_meta_data( true );

			$provider = $this->registry->resolve_provider_for_order( $order );

			if ( ! $this->actions->is_offered( $order, $provider, Order_Actions::EXPORT ) ) {
				return [
					'success' => false,
					'message' => $this->actions->unavailable_reason( $order, $provider, Order_Actions::EXPORT ),
				];
			}

			$handler = null !== $provider ? $this->registry->get_shipment_handler( $provider->get_id() ) : null;

			if ( null === $provider || null === $handler ) {
				// `is_offered()` answers true only when both resolved; guarded anyway, not trusted.
				return [
					'success' => false,
					'message' => $this->actions->unavailable_reason( $order, $provider, Order_Actions::EXPORT ),
				];
			}

			try {
				$result = $this->actions->perform( $handler, $order, Order_Actions::EXPORT, $provider );
			} catch ( \Throwable $exception ) {
				self::log( sprintf( 'exporting the created order %1$d failed: %2$s', $order->get_id(), \Woodev_API_Base::redact_secret_log_text( $exception->getMessage(), [], true ) ) );

				return [
					'success' => false,
					'message' => __( 'Сервис перевозчика временно недоступен. Выгрузите заказ позже кнопкой «Экспорт» в списке заказов.', 'woodev-plugin-framework' ),
				];
			}

			if ( $result->is_success() ) {
				return [
					'success' => true,
					'message' => $result->merchant_message( $provider->get_label(), __( 'Заказ выгружен перевозчику.', 'woodev-plugin-framework' ) ),
				];
			}

			return [
				'success' => false,
				'message' => $result->merchant_message( $provider->get_label(), __( 'Перевозчик не принял заказ и не назвал причину. Повторите выгрузку кнопкой «Экспорт» в списке заказов.', 'woodev-plugin-framework' ) ),
			];
		}

		/**
		 * Finds an order of the orders page and applies the editable-state policy (spec D5).
		 *
		 * Reads through {@see \WC_Order::read_meta_data()} with `$force_read`, so a marker or an
		 * export id written a moment ago by another request is seen.
		 *
		 * An order a {@see Delivery_Entry} claims is open before it is a row: it has no carrier until the wizard gives it one.
		 *
		 * @since 2.0.2
		 * @since 2.1.29 Card #2010: answers the claiming entry, and then possibly no provider.
		 *
		 * @param int $order_id the order id.
		 * @return array{order: \WC_Order, provider: Orders_Provider|null, entry: Delivery_Entry|null}|\WP_Error 404 when the order does
		 *         not exist or is neither a row of the page nor claimed by an entry (a shop order of any other kind is not this
		 *         page's to reveal), 409 when the policy refuses it.
		 */
		private function find_editable_row( int $order_id ) {
			$order = $order_id > 0 ? wc_get_order( $order_id ) : false;

			if ( ! $order instanceof \WC_Order ) {
				return self::unknown_order();
			}

			$order->read_meta_data( true );

			$provider = $this->registry->resolve_provider_for_order( $order );

			$entry = $this->registry->get_delivery_entry( $order );

			if ( null === $provider && null === $entry ) {
				return self::unknown_order();
			}

			$reason = null === $entry
				? Order_Actions::not_editable_reason( $order, $provider )
				: Order_Actions::delivery_refusal_reason( $order, $provider, $entry );

			if ( '' !== $reason ) {
				return self::error( 'woodev_shipping_order_not_editable', $reason, 409 );
			}

			return [
				'order'    => $order,
				'provider' => $provider,
				'entry'    => $entry,
			];
		}

		/**
		 * The customer id to put on the order — creating the account when the manager asked
		 * (spec O11: WooCommerce creates the user and sends its own e-mail).
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $data the validated payload.
		 * @return int|\WP_Error
		 */
		private function resolve_customer( array $data ) {
			if ( ! $data['customer']['create_account'] ) {
				return (int) $data['customer']['id'];
			}

			$created = wc_create_new_customer(
				(string) $data['billing']['email'],
				'',
				'',
				[
					'first_name' => (string) $data['billing']['first_name'],
					'last_name'  => (string) $data['billing']['last_name'],
				]
			);

			if ( is_wp_error( $created ) ) {
				return self::validation_error(
					[
						[
							'field'   => 'billing.email',
							'code'    => 'account_failed',
							'message' => wp_strip_all_tags( $created->get_error_message() ),
						],
					]
				);
			}

			return (int) $created;
		}

		/**
		 * Writes the validated payload onto an order — the create and the update share every step.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order            $order     the order.
		 * @param array<string, mixed> $data      the validated payload.
		 * @param bool                 $is_update whether the order already existed.
		 * @return void
		 *
		 * @throws \Exception When something below fails; the caller decides what the failure means.
		 */
		private function write( \WC_Order $order, array $data, bool $is_update ): void {
			$total_before = (float) $order->get_total();
			$was_paid     = $is_update && $order->is_paid();

			$order->set_address( $data['billing'], 'billing' );
			// An order with no shipping address of its own delivers to its billing one, and the wizard shows (and
			// sends back) that copy in step ②. Writing the copy would turn an untouched «Сохранить» into an edit.
			if ( ! ( $is_update && self::is_billing_copy_of_no_shipping( $order, $data ) ) ) {
				$order->set_address( $data['shipping'], 'shipping' );
			}

			$this->apply_payment_method( $order, (string) $data['payment_method'] );

			$repriced = false;
			$touched  = $this->apply_items( $order, $data['items'], $is_update, $repriced );

			// The tariff about to be replaced may have asked for fields the new one does not (D7).
			$previous_fields = $is_update ? $this->current_field_set( $order ) : null;

			$this->apply_shipping_line( $order, $data['shipping_line'] );

			$order->save();

			if ( $is_update ) {
				foreach ( $touched as $item ) {
					// WooCommerce's own stock follow-up for an edited line of an order whose stock
					// was already reduced (what its order screen calls after saving items).
					wc_maybe_adjust_line_item_product_stock( $item );
				}
			}

			$written = $this->persist( $order, $data, $is_update, $previous_fields );

			$this->refresh_discounts( $order, $repriced, $is_update );

			$order->calculate_totals( true );

			$this->apply_status( $order, $data['status'], $is_update );

			if ( $was_paid && abs( (float) $order->get_total() - $total_before ) > 0.0001 ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: the order total before the edit, 2: the total after it. */
						__( 'Заказ изменён из админки: сумма была %1$s, стала %2$s. Возврат или доплата делаются штатными средствами WooCommerce.', 'woodev-plugin-framework' ),
						self::money( $total_before, $order ),
						self::money( (float) $order->get_total(), $order )
					)
				);
			}

			$this->announce_saved( $order, $data, $written, $is_update );
		}

		/**
		 * Writes the delivery of an order a {@see Delivery_Entry} claims: the recipient, the phone, the shipping address and the
		 * carrier's shipping line. Items, prices, totals, payment, status and the other shipping lines are not written, and no
		 * total is recalculated — the carrier's line adds 0.
		 *
		 * @since 2.1.29
		 *
		 * @param \WC_Order            $order the order.
		 * @param array<string, mixed> $data  the payload {@see Order_Payload_Validator::validate_delivery()} checked.
		 * @return void
		 *
		 * @throws \Exception When something below fails; the caller decides what the failure means.
		 */
		private function write_delivery( \WC_Order $order, array $data ): void {
			// The tariff about to be replaced may have asked for fields the new one does not (D7).
			$previous_fields = $this->current_field_set( $order );

			$this->apply_recipient( $order, $data['shipping'] );
			$this->replace_carrier_line( $order, $data['shipping_line'] );

			$order->save();

			$written = $this->persist( $order, $data, true, $previous_fields );

			$order->save();

			$this->announce_saved( $order, $data, $written, true );
		}

		/**
		 * Tells the carrier plugin the editor saved an order of its.
		 *
		 * @since 2.1.29 Extracted from {@see self::write()}.
		 *
		 * @param \WC_Order            $order     the saved order.
		 * @param array<string, mixed> $data      the validated payload.
		 * @param array<string, mixed> $written   the managed field values that were written.
		 * @param bool                 $is_update whether the order already existed.
		 * @return void
		 */
		private function announce_saved( \WC_Order $order, array $data, array $written, bool $is_update ): void {
			$plugin  = $this->registry->get_provider_plugin( $data['shipping_line']['provider']->get_id() );
			$handler = null !== $plugin ? $plugin->get_checkout_handler() : null;

			if ( null !== $handler ) {
				$handler->announce_admin_order_saved(
					$order,
					$written,
					[
						'rate'           => self::rate_context( $data['shipping_line'] ),
						'pickup_point'   => $data['pickup_point'],
						'carrier_fields' => $data['carrier_fields'],
						'is_update'      => $is_update,
					]
				);
			}
		}

		/**
		 * Writes the delivery address with its recipient and phone. A name or a phone the manager changed goes to the billing
		 * side too: the orders table and some carriers read it there.
		 *
		 * @since 2.1.29
		 *
		 * @param \WC_Order             $order    the order.
		 * @param array<string, string> $shipping the checked delivery address.
		 * @return void
		 */
		private function apply_recipient( \WC_Order $order, array $shipping ): void {
			$before = $this->read_recipient( $order );

			$order->set_address( $shipping, 'shipping' );

			foreach ( $before as $key => $value ) {
				if ( $shipping[ $key ] !== $value ) {
					$order->{"set_billing_$key"}( $shipping[ $key ] );
				}
			}
		}

		/**
		 * Who receives the order and on what phone: the shipping value, else the billing one.
		 *
		 * @since 2.1.29
		 *
		 * @param \WC_Order $order the order.
		 * @return array{first_name: string, last_name: string, phone: string}
		 */
		private function read_recipient( \WC_Order $order ): array {
			$shipping  = $this->read_address( $order, 'shipping' );
			$billing   = $this->read_address( $order, 'billing' );
			$recipient = [];

			foreach ( [ 'first_name', 'last_name', 'phone' ] as $key ) {
				$recipient[ $key ] = '' !== $shipping[ $key ] ? $shipping[ $key ] : $billing[ $key ];
			}

			return $recipient;
		}

		/**
		 * Puts the chosen rate on an order beside the shipping lines that are not a carrier's: the previous carrier line goes, the
		 * new one totals 0 and keeps the carrier's price as the shop's cost.
		 *
		 * @since 2.1.29
		 *
		 * @param \WC_Order            $order the order.
		 * @param array<string, mixed> $line  the validated shipping line.
		 * @return void
		 */
		private function replace_carrier_line( \WC_Order $order, array $line ): void {
			foreach ( $order->get_shipping_methods() as $existing_id => $existing ) {
				foreach ( $this->registry->get_providers() as $provider ) {
					if ( in_array( $existing->get_method_id(), $provider->get_method_ids(), true ) ) {
						$order->remove_item( (int) $existing_id );

						break;
					}
				}
			}

			$item = self::new_shipping_item( $line, '0' );
			$item->add_meta_data( self::SELLER_COST_ITEM_META, (string) $line['cost'], true );

			$order->add_item( $item );
		}

		/**
		 * Names the seller's delivery cost on the order screen.
		 *
		 * @internal Hooked to `woocommerce_order_item_display_meta_key`.
		 *
		 * @since 2.1.29
		 *
		 * @param mixed $display_key what WooCommerce shows for the key.
		 * @param mixed $meta        the item meta entry.
		 * @return mixed
		 */
		public static function seller_cost_meta_label( $display_key, $meta = null ) {
			return is_object( $meta ) && self::SELLER_COST_ITEM_META === ( $meta->key ?? '' )
				? __( 'Ваш расход на доставку', 'woodev-plugin-framework' )
				: $display_key;
		}

		/**
		 * Shows the seller's delivery cost as money in the order's currency.
		 *
		 * @internal Hooked to `woocommerce_order_item_display_meta_value`.
		 *
		 * @since 2.1.29
		 *
		 * @param mixed $display_value what WooCommerce shows for the value.
		 * @param mixed $meta          the item meta entry.
		 * @param mixed $item          the order item.
		 * @return mixed
		 */
		public static function seller_cost_meta_value( $display_value, $meta = null, $item = null ) {
			if ( ! is_object( $meta ) || self::SELLER_COST_ITEM_META !== ( $meta->key ?? '' ) || ! $item instanceof \WC_Order_Item ) {
				return $display_value;
			}

			$order = $item->get_order();

			return $order instanceof \WC_Order ? wc_price( (float) $meta->value, [ 'currency' => $order->get_currency() ] ) : $display_value;
		}

		/**
		 * Whether an update's `shipping` block is nothing but the billing address handed back for an order that has
		 * no shipping address of its own — the case where storing it would change the order (m4, #972).
		 *
		 * Only the delivery PLACE counts: names and phone are filled from billing by the wizard at send time, and an
		 * order that carries none of a place has nothing of its own to keep.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order            $order the order, before the edit.
		 * @param array<string, mixed> $data  the validated payload.
		 * @return bool
		 */
		private static function is_billing_copy_of_no_shipping( \WC_Order $order, array $data ): bool {
			$place = [ 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ];
			$own   = $order->get_address( 'shipping' );

			foreach ( $place as $key ) {
				if ( '' !== trim( (string) ( $own[ $key ] ?? '' ) ) ) {
					return false;
				}

				if ( trim( (string) ( $data['shipping'][ $key ] ?? '' ) ) !== trim( (string) ( $data['billing'][ $key ] ?? '' ) ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Sets the payment method — its id and its title — from a registered gateway.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order   the order.
		 * @param string    $gateway gateway id, '' for none.
		 * @return void
		 */
		private function apply_payment_method( \WC_Order $order, string $gateway ): void {
			if ( '' === $gateway ) {
				$order->set_payment_method( '' );
				$order->set_payment_method_title( '' );

				return;
			}

			$gateways = WC()->payment_gateways()->payment_gateways();

			if ( isset( $gateways[ $gateway ] ) ) {
				$order->set_payment_method( $gateways[ $gateway ] );

				return;
			}

			$order->set_payment_method( $gateway );
		}

		/**
		 * Reconciles the order's product lines with the wanted ones.
		 *
		 * A wanted line naming an existing `item_id` of the SAME product is edited in place
		 * (quantity and price), so the line keeps its identity, its meta and its stock bookkeeping;
		 * anything else is a new line, and an existing line nobody asked for is removed — after the
		 * stock it holds is released, the way WooCommerce's own order screen removes one.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order                        $order     the order.
		 * @param array<int, array<string, mixed>> $wanted    validated lines.
		 * @param bool                             $is_update whether the order already existed.
		 * @param bool                             $repriced  set to true when a line was added, removed or given a new
		 *                                                    quantity or price — the order's coupons then need re-applying.
		 * @return \WC_Order_Item_Product[] the lines that were added or edited.
		 */
		private function apply_items( \WC_Order $order, array $wanted, bool $is_update, bool &$repriced = false ): array {
			/** @var array<int, \WC_Order_Item_Product> $existing */
			$existing = $is_update ? $order->get_items( 'line_item' ) : [];
			$kept     = [];
			$touched  = [];

			foreach ( $wanted as $line ) {
				$item = self::edited_item( $existing, $line );

				if ( null !== $item ) {
					$kept[ (int) $item->get_id() ] = true;
				} else {
					$item = new \WC_Order_Item_Product();
					$item->set_product( $line['product'] );

					if ( $line['variation_id'] > 0 ) {
						$item->set_variation( $line['product']->get_variation_attributes() );
					}

					$order->add_item( $item );

					$repriced = true;
				}

				if ( $this->price_line( $order, $item, $line ) ) {
					$repriced = true;
				}

				$touched[] = $item;
			}

			foreach ( $existing as $item_id => $old ) {
				if ( isset( $kept[ (int) $item_id ] ) ) {
					continue;
				}

				wc_maybe_adjust_line_item_product_stock( $old, 0 );
				$order->remove_item( (int) $item_id );

				$repriced = true;
			}

			return $touched;
		}

		/**
		 * The order's own line a wanted line edits: the one it names, while it still holds the same product.
		 *
		 * @param array<int, \WC_Order_Item_Product> $existing the order's product lines by item id.
		 * @param array<string, mixed>               $line     a validated wanted line.
		 * @return \WC_Order_Item_Product|null null for a line that will be new.
		 */
		private static function edited_item( array $existing, array $line ): ?\WC_Order_Item_Product {
			$item = $line['item_id'] > 0 ? ( $existing[ $line['item_id'] ] ?? null ) : null;

			if ( null === $item || (int) $item->get_product_id() !== $line['product_id'] || (int) $item->get_variation_id() !== $line['variation_id'] ) {
				return null;
			}

			return $item;
		}

		/**
		 * The wanted lines whose price cannot be known: no price came, the order has none to keep, and the product's own
		 * is in the shop currency while the order, placed in another, keeps no rate (#2209).
		 *
		 * @param \WC_Order                        $order  the order, before the edit.
		 * @param array<int, array<string, mixed>> $wanted validated lines.
		 * @return array<int, array{field: string, code: string, message: string}> field errors.
		 */
		private function unpriceable_lines( \WC_Order $order, array $wanted ): array {

			if ( ! Order_Currency::is_foreign( $order ) || null !== Order_Currency::rate( $order ) ) {
				return [];
			}

			$existing = $order->get_items( 'line_item' );
			$errors   = [];

			foreach ( $wanted as $index => $line ) {
				$item = self::edited_item( $existing, $line );

				if ( null !== $line['price'] || ( null !== $item && (int) $item->get_quantity() > 0 ) ) {
					continue;
				}

				$errors[] = [
					'field'   => 'items.' . $index . '.price',
					'code'    => 'price_required',
					'message' => sprintf(
						/* translators: 1: the order currency code, 2: the shop currency code. */
						__( 'Укажите цену в валюте заказа (%1$s): курс к валюте магазина (%2$s) в заказе не сохранён, и цену из каталога перевести нельзя.', 'woodev-plugin-framework' ),
						(string) $order->get_currency(),
						Order_Currency::shop()
					),
				];
			}

			return $errors;
		}

		/**
		 * Quantity and price of one line. The price is per unit, before tax; absent, an edited line
		 * keeps the unit price it had and a new one takes the product's own (spec O8).
		 *
		 * A saved line whose quantity and unit price are what the prefill showed is left exactly as it is: its
		 * subtotal and total may differ by a coupon, and rewriting both from `price × quantity` would silently
		 * drop that discount on an address-only save (#1327).
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order              $order the order, for its currency.
		 * @param \WC_Order_Item_Product $item  the line.
		 * @param array<string, mixed>   $line  the validated wanted line.
		 * @return bool whether the line's quantity or price was changed.
		 */
		private function price_line( \WC_Order $order, \WC_Order_Item_Product $item, array $line ): bool {
			$quantity = (int) $line['quantity'];
			$saved    = $item->get_id() > 0 && (int) $item->get_quantity() > 0;

			if ( null !== $line['price'] ) {
				$unit = (float) $line['price'];
			} elseif ( $saved ) {
				$unit = (float) $item->get_subtotal() / (int) $item->get_quantity();
			} else {
				$unit = (float) wc_get_price_excluding_tax( $line['product'] );

				// the product's price is in the shop currency; the order may be stored in another (#2209). An update that
				// would need a rate the order does not keep was refused before any write ({@see self::unpriceable_lines()}).
				if ( null !== Order_Currency::rate( $order ) ) {
					$unit = Order_Currency::from_shop( $order, $unit );
				}
			}

			if ( $saved && $quantity === (int) $item->get_quantity() ) {
				// The same rounding build_prefill() applies to the unit price it sends to the wizard.
				$saved_unit = round( (float) $item->get_subtotal() / $quantity, wc_get_rounding_precision() );

				if ( abs( $saved_unit - round( $unit, wc_get_rounding_precision() ) ) < 0.000001 ) {
					return false;
				}
			}

			$total = wc_format_decimal( round( $unit * $quantity, wc_get_rounding_precision() ) );

			$item->set_quantity( $quantity );
			$item->set_subtotal( $total );
			$item->set_total( $total );

			return true;
		}

		/**
		 * Re-applies the order's coupons after an edit changed its lines.
		 *
		 * A repriced line is written at its full subtotal, so the discount it carried has to come back through
		 * WooCommerce's own coupon recalculation (what the «Recalculate» button runs), which also recomputes the
		 * totals. An order whose lines nobody touched keeps its discounts as they were saved (#1327).
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order     the saved order.
		 * @param bool      $repriced  whether apply_items() changed, added or removed a line.
		 * @param bool      $is_update whether the order already existed.
		 * @return void
		 */
		private function refresh_discounts( \WC_Order $order, bool $repriced, bool $is_update ): void {
			if ( ! $repriced || ! $is_update || [] === $order->get_items( 'coupon' ) ) {
				return;
			}

			$order->recalculate_coupons();
		}

		/**
		 * Replaces the order's shipping line with the chosen rate — cost as the manager left it, the
		 * rate's meta copied onto the line the way `WC_Checkout` copies it.
		 *
		 * @since 2.0.2
		 * @since 2.1.55 The amount of a delivery paid on receipt is kept or recomputed ({@see Delivery_On_Receipt::apply_to_edited_line()}).
		 *
		 * @param \WC_Order            $order the order.
		 * @param array<string, mixed> $line  the validated shipping line.
		 * @return void
		 */
		private function apply_shipping_line( \WC_Order $order, array $line ): void {
			$before = Delivery_On_Receipt::due( $order )['lines'];

			foreach ( array_keys( $order->get_shipping_methods() ) as $existing_id ) {
				$order->remove_item( (int) $existing_id );
			}

			$item = self::new_shipping_item( $line, (string) $line['cost'] );

			$order->add_item( $item );

			// the delivery paid on receipt: the amount is decided by the rule the checkout applies, never by the request
			Delivery_On_Receipt::apply_to_edited_line( $order, $item, $before, $this->carrier_package( $order ) );
		}

		/**
		 * The package a carrier is asked about for the order as it stands: the destination and the lines that need
		 * shipping at their stored totals — what the checkout's package holds, built by the admin rate calculator.
		 *
		 * @since 2.1.55
		 *
		 * @param \WC_Order $order the order, its address, payment method and items already set.
		 * @return array<string, mixed>
		 */
		private function carrier_package( \WC_Order $order ): array {
			$lines = [];

			/** @var \WC_Order_Item_Product $product_line */
			foreach ( $order->get_items() as $product_line ) {
				$product = $product_line->get_product();

				if ( $product instanceof \WC_Product ) {
					$quantity = max( 1, (int) $product_line->get_quantity() );
					$lines[]  = [
						'product'  => $product,
						'quantity' => $quantity,
						'price'    => (float) $product_line->get_total() / $quantity,
					];
				}
			}

			// the shipping address, else the billing one the order delivers to
			$address = (array) $order->get_address( '' === (string) $order->get_shipping_country() ? 'billing' : 'shipping' );

			return ( new Admin_Rate_Calculator( $this->registry ) )->build_package(
				$lines,
				[
					'country'   => (string) ( $address['country'] ?? '' ),
					'state'     => (string) ( $address['state'] ?? '' ),
					'postcode'  => (string) ( $address['postcode'] ?? '' ),
					'city'      => (string) ( $address['city'] ?? '' ),
					'address'   => (string) ( $address['address_1'] ?? '' ),
					'address_1' => (string) ( $address['address_1'] ?? '' ),
					'address_2' => (string) ( $address['address_2'] ?? '' ),
				],
				(int) $order->get_customer_id(),
				(string) $order->get_payment_method()
			);
		}

		/**
		 * A shipping line of the chosen rate, with the rate's meta.
		 *
		 * @since 2.1.29 Extracted from {@see self::apply_shipping_line()}.
		 *
		 * @param array<string, mixed> $line  the validated shipping line.
		 * @param string               $total what the line adds to the order.
		 * @return \WC_Order_Item_Shipping
		 */
		private static function new_shipping_item( array $line, string $total ): \WC_Order_Item_Shipping {
			$item = new \WC_Order_Item_Shipping();
			$item->set_method_title( (string) $line['label'] );
			$item->set_method_id( (string) $line['method_id'] );
			$item->set_instance_id( (int) $line['instance_id'] );
			$item->set_total( $total );

			foreach ( $line['meta'] as $key => $value ) {
				$item->add_meta_data( (string) $key, $value, true );
			}

			return $item;
		}

		/**
		 * The framework's own writes for the carrier — managed fields, carrier marker, full pickup
		 * point — through the SAME core checkout uses.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order              $order     the saved order, already carrying its shipping line.
		 * @param array<string, mixed>   $data      the validated payload.
		 * @param bool                   $is_update whether the order already existed.
		 * @param Carrier_Field_Set|null $previous_fields the carrier fields of the tariff an edit replaced, so the ones the new
		 *                                              tariff does not ask for are removed.
		 * @return array<string, mixed> the field values that were written (after the stale-pickup drop).
		 */
		private function persist( \WC_Order $order, array $data, bool $is_update, ?Carrier_Field_Set $previous_fields = null ): array {
			$line     = $data['shipping_line'];
			$provider = $line['provider'];
			$point    = $data['pickup_point'];
			$plugin   = $this->registry->get_provider_plugin( $provider->get_id() );
			$handler  = null !== $plugin ? $plugin->get_checkout_handler() : null;
			$chosen   = $line['instance_id'] > 0 ? $line['method_id'] . ':' . $line['instance_id'] : $line['method_id'];

			$context = [
				'rate'           => self::rate_context( $line ),
				'pickup_point'   => $point,
				'carrier_fields' => $data['carrier_fields'],
				// A re-saved order re-runs the marker writers: a marker derived from the rate must follow the edit.
				'refresh'        => $is_update,
			];

			if ( $is_update ) {
				$this->drop_other_markers( $order, $provider );
			}

			$written = [];

			if ( null !== $handler ) {
				$raw = $data['fields'];

				if ( null !== $point ) {
					foreach ( $handler->pickup_field_ids() as $slot ) {
						$raw[ $slot ] = $point['id'];
					}
				}

				$written = $handler->persist_values( $order, $handler->sanitize_posted_data( $raw ), $chosen, null, $context );

				if ( $is_update ) {
					foreach ( $handler->pickup_field_ids() as $slot ) {
						if ( ! isset( $written[ $slot ] ) || '' === (string) $written[ $slot ] ) {
							\Woodev_Order_Compatibility::delete_order_meta( $order, $slot );
						}
					}
				}
			} else {
				// A carrier plugin with no checkout handler still gets its marker — through the same class.
				( new Order_Marker( $this->registry ) )->mark_order( $order, $context, $is_update );
			}

			$point_meta_key = $provider->get_pickup_point_meta_key();

			if ( null === $point && $is_update && null !== $point_meta_key ) {
				\Woodev_Order_Compatibility::delete_order_meta( $order, $point_meta_key );
			}

			$record = $data['location'] ?? null;
			$this->persist_checkout_location( $order, $record, $is_update );

			$pickup_handler = null !== $plugin ? $plugin->get_pickup_handler() : null;

			if ( null !== $point && null !== $plugin && null !== $pickup_handler ) {
				$plugin->get_location_service()->with_explicit_record(
					$record,
					static fn() => $pickup_handler->persist_full_point( $order, $point['id'] )
				);
			}

			// The carrier's own export fields (D7): one meta key per declared field, after the marker
			// (a writer may read them) and through the same order-meta compatibility layer.
			$carrier_fields = Carrier_Field_Set::for_rate( $provider, $line['method_id'], $line['instance_id'] );
			$carrier_fields->persist( $order, $data['carrier_fields'] );

			if ( null !== $previous_fields ) {
				$previous_fields->forget_except( $order, $carrier_fields->meta_keys() );
			}

			return $written;
		}

		/**
		 * On an edit that moves an order to ANOTHER carrier, removes the previous carrier's marker —
		 * an order carries the marker of at most one carrier (#928).
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order       $order    the order.
		 * @param Orders_Provider $provider the carrier the order now belongs to.
		 * @return void
		 */
		private function drop_other_markers( \WC_Order $order, Orders_Provider $provider ): void {
			foreach ( $this->registry->get_providers() as $other ) {
				if ( $other->get_id() === $provider->get_id() || $other->get_marker_meta_key() === $provider->get_marker_meta_key() ) {
					continue;
				}

				if ( '' !== (string) \Woodev_Order_Compatibility::get_order_meta( $order, $other->get_marker_meta_key() ) ) {
					\Woodev_Order_Compatibility::delete_order_meta( $order, $other->get_marker_meta_key() );
				}
			}
		}

		/**
		 * Persists the settlement selected while editing, or removes a stale saved record.
		 *
		 * @since 2.0.2
		 * @param \WC_Order            $order The edited order.
		 * @param Location_Record|null $record The selected settlement, if any.
		 * @param bool                 $is_update Whether this is an existing order edit.
		 * @return void
		 */
		private function persist_checkout_location( \WC_Order $order, ?Location_Record $record, bool $is_update ): void {
			$key = \Woodev\Framework\Shipping\Checkout\Checkout_Handler::ORDER_LOCATION_META_KEY;

			if ( null === $record ) {
				if ( $is_update ) {
					\Woodev_Order_Compatibility::delete_order_meta( $order, $key );
				}

				return;
			}

			$data        = $record->to_array();
			$data['raw'] = null;
			\Woodev_Order_Compatibility::update_order_meta( $order, $key, $data );
		}

		/**
		 * The carrier fields the order's CURRENT shipping line asks for — what an edit that changes the
		 * tariff has to clean up after. The line's own carrier is resolved from the line, not from the
		 * carrier the edit moves the order TO: an edit that switches carrier has no line of the new one yet,
		 * and the old carrier's field metas are exactly what must go.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the order, before the edit replaces its shipping line.
		 * @return Carrier_Field_Set|null null when no shipping line of the order belongs to a registered carrier.
		 */
		private function current_field_set( \WC_Order $order ): ?Carrier_Field_Set {
			foreach ( $order->get_shipping_methods() as $line ) {
				foreach ( $this->registry->get_providers() as $provider ) {
					if ( in_array( $line->get_method_id(), $provider->get_method_ids(), true ) ) {
						return Carrier_Field_Set::for_rate( $provider, (string) $line->get_method_id(), (int) $line->get_instance_id() );
					}
				}
			}

			return null;
		}

		/**
		 * Moves the order to the requested status, through WooCommerce's own transition.
		 *
		 * On create the transition itself sends «New order» (and the customer's mail) through the
		 * `pending_to_*_notification` actions. On an edit spec C4 says no «New order» goes out — an
		 * allowed pending→processing update runs that very transition — so the order is ARMED before
		 * it runs: an entry naming the transition is appended to {@see self::NEW_ORDER_EMAIL_MUTE_META},
		 * and {@see self::mute_new_order_email()} answers «disabled» to WooCommerce for THIS order
		 * while THAT transition's notification is being dispatched, consuming the entry. The entry
		 * is persisted together with the status because WooCommerce may DEFER its transactional
		 * e-mails (`woocommerce_defer_transactional_emails`): the notification is then only queued
		 * and is dispatched in a later request — `WC_Background_Emailer` up to 10.7, an Action
		 * Scheduler action since 10.8 — where nothing of this call survives but what the order
		 * carries (#981 round 2). When WooCommerce dispatched synchronously and nothing consumed the
		 * entry (the e-mail is not listening), it is dropped here: an entry never outlives an edit
		 * that did not need it. Entries of EARLIER edits are left alone — their notifications may
		 * still be queued, and each mutes its own (#981 round 3: an edit processing→pending between
		 * a queued pending→processing and its dispatch no longer un-arms the order). Any other
		 * plugin's hooks, other orders and the customer's own e-mails (which follow WooCommerce's
		 * status transitions, C4) are untouched.
		 *
		 * Write races between two admin saves of one order are closed upstream: {@see self::update()}
		 * holds the order's edit lock for the whole save, so the second save reads the list — and
		 * the status — only after the first has written them (#981 round 4). What can still race
		 * with the list is the deferred dispatch's own consumption in another request
		 * ({@see self::mute_new_order_email()}), which re-reads the meta before it writes.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 #981 round 2: a persisted, self-consuming marker instead of a filter scoped to
		 *              this call, so WooCommerce's deferred dispatch honours the mute too.
		 * @since 2.0.2 #981 round 3: one entry per edit, appended to a list, so interleaved edits
		 *              cannot overwrite a mute whose notification is still queued.
		 *
		 * @param \WC_Order   $order     the order.
		 * @param string|null $status    the requested status; null keeps the current one.
		 * @param bool        $is_update whether this is an edit of an existing order.
		 * @return void
		 */
		private function apply_status( \WC_Order $order, ?string $status, bool $is_update ): void {
			if ( null === $status || $status === $order->get_status() ) {
				return;
			}

			// The transactional-mail hooks are registered when the mailer is first built, which a REST
			// request does not do by itself — and the transition below is what sends «New order».
			WC()->mailer();

			$transition = 'woocommerce_order_status_' . $order->get_status() . '_to_' . $status;
			$armed      = 0;

			if ( $is_update ) {
				$entries   = self::pending_mutes( $order );
				$armed     = count( self::matching_mutes( $entries, $transition ) );
				$entries[] = [
					'transition' => $transition,
					'created_at' => time(),
				];
				self::store_mutes( $order, $entries );
			}

			$order->set_status( $status, '', true );
			$order->save();

			if ( ! $is_update ) {
				return;
			}

			$entries = self::pending_mutes( $order );
			$indices = self::matching_mutes( $entries, $transition );

			if ( count( $indices ) <= $armed ) {
				return; // WooCommerce dispatched synchronously and the mute consumed this edit's entry.
			}

			// Still armed. Either WooCommerce queued the notification for a later request — its queue
			// sits on the transition action, and the entry must wait for it — or it dispatched
			// synchronously and nothing consumed the entry, in which case nothing ever will.
			if ( false === has_action( $transition, [ 'WC_Emails', 'queue_transactional_email' ] ) ) {
				unset( $entries[ (int) end( $indices ) ] ); // This edit's own entry: the newest one.
				self::store_mutes( $order, array_values( $entries ) );
				$order->save();
			}
		}

		/**
		 * Answers WooCommerce's `woocommerce_email_enabled_new_order` for an order an edit ARMED
		 * ({@see self::apply_status()}): «disabled», once per entry, while the notification of
		 * exactly the transition an edit ran is being dispatched — synchronously inside the edit, or
		 * from WooCommerce's deferred queue in a later request. The oldest matching entry is consumed
		 * on the spot (the queue dispatches in order), so it cannot silence a later «New order» of
		 * the same order: one WooCommerce sends for a different transition is not matched; one sent
		 * by hand («Resend new order notification») runs under no `_notification` action; and a
		 * repeat of the very same transition meets an entry only if WooCommerce never ran the
		 * deferred dispatch that would have consumed it, and only within
		 * {@see self::NEW_ORDER_EMAIL_MUTE_TTL} of the edit — expired entries are dropped here on
		 * every call that finds the order marked, and the key with them once nothing is left. A
		 * marked order's meta is re-read from the datastore first, because the object WooCommerce
		 * hands over can predate an earlier dispatch's consumption (the legacy background emailer
		 * unserialises its whole batch before running it). Anything that is not a marked order
		 * passes through untouched: other orders, other e-mails, the settings screen's
		 * `is_enabled()` with no order at all.
		 *
		 * Hooked at `PHP_INT_MAX` by {@see Orders_Registry::add_hooks()} — the last word, after the
		 * store's own setting and any other plugin.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 * @since 2.0.2 #981 round 3: consumes one entry of a list, prunes expired ones.
		 *
		 * @param mixed $enabled what WooCommerce and the filters before this one decided.
		 * @param mixed $order   the order the e-mail is about (`WC_Email::$object`), if any.
		 * @return mixed
		 */
		public static function mute_new_order_email( $enabled, $order = null ) {
			if ( ! $order instanceof \WC_Order ) {
				return $enabled;
			}

			$stored = $order->get_meta( self::NEW_ORDER_EMAIL_MUTE_META );

			if ( '' === $stored || null === $stored || [] === $stored ) {
				return $enabled;
			}

			// The object in hand may be STALE: WooCommerce's legacy background emailer (up to 10.7)
			// unserialises a whole batch of queued notifications at once, so the second notification
			// of the same order arrives with the meta the first one has already consumed and saved.
			// Only what the datastore holds now can say which entries are still unconsumed.
			$order->read_meta_data( true );
			$stored = $order->get_meta( self::NEW_ORDER_EMAIL_MUTE_META );

			if ( '' === $stored || null === $stored || [] === $stored ) {
				return $enabled; // Consumed — or dropped — by an earlier dispatch since this object was read.
			}

			$entries  = self::pending_mutes( $order );
			$consumed = null;

			foreach ( $entries as $index => $entry ) {
				if ( doing_action( $entry['transition'] . '_notification' ) ) {
					$consumed = $index;
					break;
				}
			}

			if ( null === $consumed && count( $entries ) === count( (array) $stored ) ) {
				return $enabled; // Nothing to consume, nothing expired: leave the order as it is.
			}

			if ( null !== $consumed ) {
				unset( $entries[ $consumed ] );
			}

			self::store_mutes( $order, array_values( $entries ) );
			$order->save();

			return null === $consumed ? $enabled : false;
		}

		/**
		 * The mute entries an order carries that can still mute: well-formed and younger than
		 * {@see self::NEW_ORDER_EMAIL_MUTE_TTL}, in stored order (oldest first).
		 *
		 * @since 2.0.2 #981 round 3.
		 *
		 * @param \WC_Order $order the order.
		 * @return array<int, array{transition: string, created_at: int}>
		 */
		private static function pending_mutes( \WC_Order $order ): array {
			$stored = $order->get_meta( self::NEW_ORDER_EMAIL_MUTE_META );
			$alive  = [];
			$oldest = time() - self::NEW_ORDER_EMAIL_MUTE_TTL;

			foreach ( is_array( $stored ) ? $stored : [] as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['transition'], $entry['created_at'] ) ) {
					continue;
				}

				if ( ! is_string( $entry['transition'] ) || '' === $entry['transition'] || ! is_numeric( $entry['created_at'] ) ) {
					continue;
				}

				if ( (int) $entry['created_at'] < $oldest ) {
					continue;
				}

				$alive[] = [
					'transition' => $entry['transition'],
					'created_at' => (int) $entry['created_at'],
				];
			}

			return $alive;
		}

		/**
		 * The indices of the entries armed against one transition, oldest first.
		 *
		 * @since 2.0.2 #981 round 3.
		 *
		 * @param array<int, array{transition: string, created_at: int}> $entries    {@see self::pending_mutes()}.
		 * @param string                                                 $transition the transition action.
		 * @return int[]
		 */
		private static function matching_mutes( array $entries, string $transition ): array {
			$indices = [];

			foreach ( $entries as $index => $entry ) {
				if ( $entry['transition'] === $transition ) {
					$indices[] = $index;
				}
			}

			return $indices;
		}

		/**
		 * Writes the mute entries onto the order object — the list, or no key at all when nothing
		 * is left. Does not save; the caller's `save()` carries it.
		 *
		 * @since 2.0.2 #981 round 3.
		 *
		 * @param \WC_Order                                              $order   the order.
		 * @param array<int, array{transition: string, created_at: int}> $entries the entries to keep.
		 * @return void
		 */
		private static function store_mutes( \WC_Order $order, array $entries ): void {
			if ( [] === $entries ) {
				$order->delete_meta_data( self::NEW_ORDER_EMAIL_MUTE_META );

				return;
			}

			$order->update_meta_data( self::NEW_ORDER_EMAIL_MUTE_META, $entries );
		}

		/**
		 * What the wizard needs to work on an order stored in another currency (#2209).
		 *
		 * @param \WC_Order $order the order.
		 * @return array{rate: float, symbol: string}|null `null` for an order in the shop currency; `rate` 0 when the order keeps none.
		 */
		private static function foreign_currency( \WC_Order $order ): ?array {

			if ( ! Order_Currency::is_foreign( $order ) ) {
				return null;
			}

			return [
				'rate'   => (float) Order_Currency::rate( $order ),
				'symbol' => html_entity_decode( (string) get_woocommerce_currency_symbol( (string) $order->get_currency() ), ENT_QUOTES, 'UTF-8' ),
			];
		}

		/**
		 * The prefill the wizard opens an edit with.
		 *
		 * @since 2.0.2
		 * @since 2.1.29 `$provider` may be null — an order with no carrier yet ({@see self::build_delivery_prefill()}).
		 *
		 * @param \WC_Order            $order    the order.
		 * @param Orders_Provider|null $provider the order's carrier.
		 * @return array<string, mixed>
		 */
		private function build_prefill( \WC_Order $order, ?Orders_Provider $provider ): array {
			$plugin  = null !== $provider ? $this->registry->get_provider_plugin( $provider->get_id() ) : null;
			$handler = null !== $plugin ? $plugin->get_checkout_handler() : null;
			$fields  = null !== $handler ? $handler->read_values( $order ) : [];
			$shipping_address = $this->read_address( $order, 'shipping' );
			$billing_address  = $this->read_address( $order, 'billing' );
			$has_shipping_place = false;

			foreach ( [ 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ] as $place_key ) {
				if ( '' !== trim( $shipping_address[ $place_key ] ) ) {
					$has_shipping_place = true;

					break;
				}
			}

			$delivery_city = $has_shipping_place ? $shipping_address['city'] : $billing_address['city'];
			$delivery_country = $has_shipping_place ? $shipping_address['country'] : $billing_address['country'];
			$location_record = $this->read_checkout_location( $order, $plugin, $delivery_city, $delivery_country );

			$items = [];

			foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
				/** @var \WC_Order_Item_Product $item */
				$quantity = max( 1, (int) $item->get_quantity() );

				$items[] = [
					'item_id'      => (int) $item_id,
					'product_id'   => (int) $item->get_product_id(),
					'variation_id' => (int) $item->get_variation_id(),
					'name'         => (string) $item->get_name(),
					'quantity'     => (int) $item->get_quantity(),
					'price'        => wc_format_decimal( round( (float) $item->get_subtotal() / $quantity, wc_get_rounding_precision() ) ),
				];
			}

			$shipping_line = null;
			$method_ids    = null !== $provider ? $provider->get_method_ids() : [];

			foreach ( $order->get_shipping_methods() as $line ) {
				if ( ! in_array( $line->get_method_id(), $method_ids, true ) ) {
					continue;
				}

				$meta = [];

				foreach ( $line->get_meta_data() as $entry ) {
					if ( is_scalar( $entry->value ) ) {
						$meta[ (string) $entry->key ] = $entry->value;
					}
				}

				$instance_id   = (int) $line->get_instance_id();
				$shipping_line = [
					'method_id'   => (string) $line->get_method_id(),
					'instance_id' => $instance_id,
					'rate_id'     => $instance_id > 0 ? $line->get_method_id() . ':' . $instance_id : (string) $line->get_method_id(),
					'label'       => (string) $line->get_name(),
					'cost'        => (string) $line->get_total(),
					'meta'        => $meta,
				];

				break;
			}

			$location = null !== $location_record ? $location_record->to_array() : null;

			if ( null !== $location ) {
				$location['raw'] = null;
			}

			return [
				'order'          => [
					'id'          => (int) $order->get_id(),
					'number'      => (string) $order->get_order_number(),
					'status'      => (string) $order->get_status(),
					'status_name' => (string) wc_get_order_status_name( $order->get_status() ),
					'is_paid'     => (bool) $order->is_paid(),
					'total'       => (string) $order->get_total(),
					'currency'    => (string) $order->get_currency(),
					'foreign'     => self::foreign_currency( $order ),
				],
				'carrier'        => null !== $provider ? $provider->get_id() : '',
				'customer'       => [
					'id'             => (int) $order->get_customer_id(),
					'create_account' => false,
				],
				'billing'        => $billing_address + [ 'email' => (string) $order->get_billing_email() ],
				'shipping'       => $shipping_address,
				'items'          => $items,
				'shipping_line'  => $shipping_line,
				'pickup_point'   => null !== $provider ? $this->read_pickup_point( $order, $provider, $handler, $fields ) : null,
				'location'       => $location,
				'requires_settlement_selection' => '' !== trim( $delivery_city ) && null === $location_record,
				'fields'         => $fields,
				// The carrier's own export fields (spec D7), read back from the meta keys the carrier declared.
				'carrier_fields' => null === $shipping_line
					? []
					: Carrier_Field_Set::for_rate( $provider, $shipping_line['method_id'], $shipping_line['instance_id'] )->read( $order ),
				'payment_method' => (string) $order->get_payment_method(),
				'status'         => (string) $order->get_status(),
			];
		}

		/**
		 * The prefill of an order a {@see Delivery_Entry} claims: {@see self::build_prefill()} with the recipient and the phone
		 * on the delivery address, `entry: 'delivery'` and the `notices` the wizard shows above the address. The delivery price
		 * of a carrier line is the shop's cost kept on it, not the line's total of 0; a product that no longer exists is sent
		 * as none, so the rates are asked for the rest.
		 *
		 * @since 2.1.29
		 *
		 * @param \WC_Order            $order    the order.
		 * @param Orders_Provider|null $provider the order's carrier, null before the delivery is first arranged.
		 * @param Delivery_Entry       $entry    the entry that claims the order.
		 * @return array<string, mixed>
		 */
		private function build_delivery_prefill( \WC_Order $order, ?Orders_Provider $provider, Delivery_Entry $entry ): array {
			$prefill             = $this->build_prefill( $order, $provider );
			$prefill['shipping'] = array_merge( $prefill['shipping'], $this->read_recipient( $order ) );
			$notices             = array_values( $entry->notices( $order ) );
			$unlinked            = false;

			foreach ( $prefill['items'] as $index => $item ) {
				$product_id = $item['variation_id'] > 0 ? $item['variation_id'] : $item['product_id'];

				if ( $product_id < 1 || ! wc_get_product( $product_id ) ) {
					$prefill['items'][ $index ]['product_id']   = 0;
					$prefill['items'][ $index ]['variation_id'] = 0;
					$unlinked                                   = true;
				}
			}

			if ( $unlinked ) {
				$notices[] = __( 'Не все товары заказа есть в магазине — тарифы считаются без их веса и размеров.', 'woodev-plugin-framework' );
			}

			if ( null !== $prefill['shipping_line'] && isset( $prefill['shipping_line']['meta'][ self::SELLER_COST_ITEM_META ] ) ) {
				$prefill['shipping_line']['cost'] = (string) $prefill['shipping_line']['meta'][ self::SELLER_COST_ITEM_META ];
				unset( $prefill['shipping_line']['meta'][ self::SELLER_COST_ITEM_META ] );
			}

			$prefill['entry']   = 'delivery';
			$prefill['notices'] = $notices;

			return $prefill;
		}

		/**
		 * Reads the saved checkout settlement only when it still belongs to the active provider
		 * and names the address the order currently carries.
		 *
		 * @since 2.0.2
		 * @param \WC_Order                                       $order The order.
		 * @param \Woodev\Framework\Shipping\Shipping_Plugin|null $plugin Carrier plugin.
		 * @param string                                          $city Delivery city.
		 * @param string                                          $country Delivery country.
		 * @return Location_Record|null
		 */
		private function read_checkout_location( \WC_Order $order, ?\Woodev\Framework\Shipping\Shipping_Plugin $plugin, string $city, string $country ): ?Location_Record {
			if ( '' === trim( $city ) || '' === trim( $country ) || null === $plugin ) {
				return null;
			}

			$stored = \Woodev_Order_Compatibility::get_order_meta( $order, \Woodev\Framework\Shipping\Checkout\Checkout_Handler::ORDER_LOCATION_META_KEY );

			if ( is_string( $stored ) ) {
				$stored = json_decode( $stored, true );
			}

			if ( ! is_array( $stored ) ) {
				return null;
			}

			try {
				$record = Location_Record::from_array( $stored );
			} catch ( \InvalidArgumentException $exception ) {
				return null;
			}

			$active = $plugin->get_location_service()->provider_for_level( Location_Record::LEVEL_SETTLEMENT, strtoupper( $country ) );

			if ( Location_Record::LEVEL_SETTLEMENT !== $record->level()
				|| $record->country() !== strtoupper( $country )
				|| null === $active
				|| $active->get_id() !== $record->provider_id()
				// A nested record («рп Черкизово») names both its own locality and its parent.
				|| ! $record->names_locality( $city )
			) {
				return null;
			}

			return $record;
		}

		/**
		 * One address block, read from the order's own getters.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order   the order.
		 * @param string    $section `billing` or `shipping`.
		 * @return array<string, string>
		 */
		private function read_address( \WC_Order $order, string $section ): array {
			$address = [];

			foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' ] as $key ) {
				$getter          = 'get_' . $section . '_' . $key;
				$address[ $key ] = is_callable( [ $order, $getter ] ) ? (string) $order->$getter() : '';
			}

			return $address;
		}

		/**
		 * The pickup point the order carries: the full record the carrier's key map stored, else the
		 * bare id kept in the handler's pickup-slot field, else none.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order                                                 $order    the order.
		 * @param Orders_Provider                                           $provider the order's carrier.
		 * @param \Woodev\Framework\Shipping\Checkout\Checkout_Handler|null $handler  the carrier's checkout handler.
		 * @param array<string, mixed>                                      $fields   the order's managed field values.
		 * @return array<string, mixed>|null
		 */
		private function read_pickup_point( \WC_Order $order, Orders_Provider $provider, $handler, array $fields ): ?array {
			$key = $provider->get_pickup_point_meta_key();

			if ( null !== $key ) {
				$stored = \Woodev_Order_Compatibility::get_order_meta( $order, $key );

				if ( is_array( $stored ) && isset( $stored['id'] ) && '' !== (string) $stored['id'] ) {
					return $stored;
				}
			}

			if ( null !== $handler ) {
				foreach ( $handler->pickup_field_ids() as $slot ) {
					if ( isset( $fields[ $slot ] ) && '' !== (string) $fields[ $slot ] ) {
						return [ 'id' => (string) $fields[ $slot ] ];
					}
				}
			}

			return null;
		}

		/**
		 * A money amount as plain text for an order note.
		 *
		 * @since 2.0.2
		 *
		 * @param float     $amount the amount.
		 * @param \WC_Order $order  the order, for its currency.
		 * @return string
		 */
		private static function money( float $amount, \WC_Order $order ): string {
			return html_entity_decode( wp_strip_all_tags( wc_price( $amount, [ 'currency' => $order->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' );
		}

		/**
		 * The chosen rate in the shape a carrier's marker writer reads it
		 * ({@see Orders_Provider::mark_order()}, context key `rate`) — the validated shipping line
		 * without the provider object.
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $line the validated shipping line.
		 * @return array<string, mixed>
		 */
		private static function rate_context( array $line ): array {
			return [
				'id'          => $line['rate_id'],
				'method_id'   => $line['method_id'],
				'instance_id' => $line['instance_id'],
				'label'       => $line['label'],
				'cost'        => $line['cost'],
				'meta'        => $line['meta'],
			];
		}

		/**
		 * Re-reads a saved order, so the caller sees what the datastore really holds.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the order just written.
		 * @return \WC_Order
		 */
		private static function fresh( \WC_Order $order ): \WC_Order {
			$reread = wc_get_order( $order->get_id() );

			return $reread instanceof \WC_Order ? $reread : $order;
		}

		/**
		 * The 404 answer: no such order, or not one of this page's.
		 *
		 * @since 2.0.2
		 *
		 * @return \WP_Error
		 */
		private static function unknown_order(): \WP_Error {
			return self::error( 'woodev_shipping_orders_unknown_order', __( 'Заказ не найден.', 'woodev-plugin-framework' ), 404 );
		}

		/**
		 * The 422 answer: the problems as data, one entry per offending request field.
		 *
		 * @since 2.0.2
		 *
		 * @param array<int, array{field: string, code: string, message: string}> $errors the problems.
		 * @return \WP_Error
		 */
		private static function validation_error( array $errors ): \WP_Error {
			return new \WP_Error(
				'woodev_shipping_order_invalid',
				__( 'Заказ не сохранён: проверьте отмеченные поля.', 'woodev-plugin-framework' ),
				[
					'status' => 422,
					'errors' => $errors,
				]
			);
		}

		/**
		 * A transport-contract error.
		 *
		 * @since 2.0.2
		 *
		 * @param string $code    machine code.
		 * @param string $message sentence for the manager.
		 * @param int    $status  HTTP status.
		 * @return \WP_Error
		 */
		private static function error( string $code, string $message, int $status ): \WP_Error {
			return new \WP_Error( $code, $message, [ 'status' => $status ] );
		}

		/**
		 * Diagnostic line — what broke is a plugin problem the manager can do nothing about.
		 *
		 * @since 2.0.2
		 *
		 * @param string $message what went wrong.
		 * @return void
		 */
		private static function log( string $message ): void {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostic for the admin order editor; the manager only sees a generic failure.
			error_log( '[woodev] ' . $message );
		}
	}

endif;
