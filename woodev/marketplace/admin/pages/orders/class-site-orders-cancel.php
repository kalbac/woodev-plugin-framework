<?php
/**
 * Cancelling a posting from the «Заказы» table.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Orders;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Order\Cancel_Note;
use Woodev\Framework\Marketplace\Admin\Order\Cancel_Refused;
use Woodev\Framework\Marketplace\Admin\Order\Order_Canceller;
use Woodev\Framework\Marketplace\Admin\Order\Reasonless_Canceller;
use Woodev\Framework\Marketplace\Admin\Order\Reasonless_Cancellation;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Settings\Effective_Settings;
use Woodev\Framework\Marketplace\Settings\Posting_Noun;

defined( 'ABSPATH' ) || exit;

/**
 * The same cancellation as the order screen's metabox ({@see \Woodev\Framework\Marketplace\Admin\Order\Cancel_Ajax}), for a table row:
 * the marketplace's {@see Order_Canceller} does the remote half, and the order gets a note and a queued refresh. The WooCommerce order
 * is not changed here; the order writer moves it to `cancelled` once the marketplace reports the cancellation.
 *
 * The checks run in the order the metabox runs them — the account must be switched on and receive orders, the licence must be in force,
 * the posting must not be finished — and carry the metabox's sentences, so a merchant reads the same words on both screens.
 *
 * @since 2.1.5
 */
final class Site_Orders_Cancel {
	/**
	 * How long the reasons of one posting are kept, in seconds: the dialog is open for a moment, the list does not change under it.
	 */
	private const REASONS_KEEP = 5 * MINUTE_IN_SECONDS;

	/**
	 * @var Order_Canceller
	 */
	private $canceller;

	/**
	 * @var License_Gate
	 */
	private $license;

	/**
	 * Merchant-facing name of the marketplace.
	 *
	 * @var string
	 */
	private $marketplace;

	/**
	 * The marketplace's word for a posting.
	 *
	 * @var Posting_Noun
	 */
	private $noun;

	/**
	 * Creates the cancellation.
	 *
	 * @since 2.1.5
	 * @since 2.1.23 Takes the posting noun.
	 *
	 * @param Order_Canceller   $canceller   The marketplace's cancellation.
	 * @param License_Gate      $license     Licence: no licence in force, no remote call.
	 * @param string            $marketplace Merchant-facing marketplace name.
	 * @param Posting_Noun|null $noun        The marketplace's word for a posting; null for «отправление».
	 */
	public function __construct( Order_Canceller $canceller, License_Gate $license, string $marketplace, ?Posting_Noun $noun = null ) {
		$this->canceller   = $canceller;
		$this->license     = $license;
		$this->marketplace = $marketplace;
		$this->noun        = $noun ?? Posting_Noun::shipment();
	}

	/**
	 * Tells whether the marketplace has finished with the posting of an order.
	 *
	 * @since 2.1.5
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public function is_finished( \WC_Order $order ): bool {
		return $this->canceller->is_finished( $order );
	}

	/**
	 * The sentence that says why the account cannot cancel now, or null when it can.
	 *
	 * @since 2.1.5
	 *
	 * @param Account $account Account of the order.
	 * @return string|null
	 */
	public function refusal( Account $account ): ?string {
		if ( ! $account->is_enabled() ) {
			return __( 'Подключение к маркетплейсу для этого заказа выключено в настройках плагина. Включите его и повторите.', 'woodev-plugin-framework' );
		}

		if ( ! Effective_Settings::for_adapter( $account->adapter_id() )->orders_enabled( $account ) ) {
			return __( 'Приём заказов с маркетплейса выключен в настройках плагина, поэтому заказ не обновится после отмены. Включите приём заказов в настройках и повторите.', 'woodev-plugin-framework' );
		}

		/* translators: %s: the marketplace's word for a posting, «отправление». */
		return $this->license->refusal_for( sprintf( __( 'отменить %s на маркетплейсе', 'woodev-plugin-framework' ), $this->noun->one() ) );
	}

	/**
	 * The reasons the marketplace offers for cancelling the posting of an order: one remote read, then kept for
	 * {@see self::REASONS_KEEP} seconds per account and posting — the search box asks again with every keystroke.
	 *
	 * @since 2.1.5
	 *
	 * @param Account   $account Account of the order.
	 * @param \WC_Order $order   Order.
	 * @return array<int,array{value:string,label:string}> Empty when the order has no posting or the marketplace offers none.
	 * @throws Cancel_Refused When the marketplace refuses or does not answer.
	 */
	public function reasons( Account $account, \WC_Order $order ): array {
		$posting = $this->canceller->posting_number( $order );

		if ( '' === $posting ) {
			return [];
		}

		$key  = 'woodev_mp_cancel_reasons_' . md5( $account->id() . '|' . $posting );
		$kept = get_transient( $key );

		if ( is_array( $kept ) ) {
			return $kept;
		}

		$options = [];

		foreach ( $this->canceller->reasons( $account, $posting ) as $reason ) {
			$options[] = [
				'value' => (string) $reason['id'],
				'label' => (string) $reason['title'],
			];
		}

		if ( [] !== $options ) {
			set_transient( $key, $options, self::REASONS_KEEP ); // An empty answer is not kept: the next look asks again.
		}

		return $options;
	}

	/**
	 * Whether the marketplace's cancellation takes a reason; one that takes none is never asked for the list.
	 *
	 * @since 2.1.27
	 *
	 * @return bool
	 */
	public function needs_reason(): bool {
		return ! $this->canceller instanceof Reasonless_Canceller;
	}

	/**
	 * What the merchant should know before confirming a cancellation that takes no reason.
	 *
	 * @since 2.1.27
	 *
	 * @return string Empty for none.
	 */
	public function warning(): string {
		return $this->canceller instanceof Reasonless_Canceller ? $this->canceller->cancel_warning() : '';
	}

	/**
	 * Whether a reason asks the merchant for a free-text message.
	 *
	 * @since 2.1.5
	 *
	 * @param int $reason_id Reason id.
	 * @return bool
	 */
	public function needs_message( int $reason_id ): bool {
		return $reason_id === $this->canceller->other_reason_id();
	}

	/**
	 * Cancels the posting of an order and queues the refresh that brings the cancellation into it.
	 *
	 * @since 2.1.5
	 *
	 * @param Account   $account   Account of the order.
	 * @param \WC_Order $order     Order.
	 * @param int       $reason_id Chosen reason.
	 * @param string    $message   Free text for the reason that asks for it.
	 * @return void
	 * @throws Cancel_Refused When the order has no posting, the posting is finished, or the marketplace refuses or fails.
	 */
	public function cancel( Account $account, \WC_Order $order, int $reason_id, string $message ): void {
		$posting = $this->canceller->posting_number( $order );

		if ( '' === $posting ) {
			throw new Cancel_Refused( sprintf( /* translators: %s: marketplace name. */ __( 'Заказ не найден среди заказов «%s» этого сайта. Обновите страницу.', 'woodev-plugin-framework' ), $this->marketplace ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		if ( $this->canceller->is_finished( $order ) ) {
			/* translators: %s: the marketplace's word for a posting, «отправление». */
			$text = sprintf( __( 'Это %s уже завершено или отменено, отменить его нельзя.', 'woodev-plugin-framework' ), $this->noun->one() );

			throw new Cancel_Refused( $text, 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$reason = $this->canceller instanceof Reasonless_Canceller
			? Reasonless_Cancellation::send( $this->canceller, $account, $order, $posting, $reason_id, $message )
			: $this->canceller->cancel( $account, $posting, $reason_id, $message );

		$order->add_order_note( Cancel_Note::text( Posting_Noun::capitalised( $this->noun->one() ), $posting, $this->marketplace, (string) $reason['title'] ) );

		try {
			$this->canceller->queue_refresh( $account, $posting );
		} catch ( Persistence_Exception $e ) {
			return; // The cancellation is done remotely; the catch-up poll refreshes every open posting anyway.
		}
	}
}
