<?php
/**
 * What deleting an account would remove, and what the merchant must know before agreeing.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Deletion;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Settings\Listing_Noun;
use Woodev\Framework\Marketplace\Settings\Posting_Noun;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only: four counts (links, tasks, postings, documents), the sentence that products and WooCommerce orders stay, the note that
 * an enabled account is switched off first, and the warnings that apply to this account. Changes nothing and calls no marketplace.
 *
 * @since 2.1.5
 */
final class Account_Deletion_Preview {
	private bool $has_feed;

	/** @var Listing_Noun|null Marketplace listing noun. */
	private $listing;

	/**
	 * Counters by what they count: `function ( int $account_id ): int`.
	 *
	 * @var array<string,callable>
	 */
	private $counters;

	/**
	 * Whether the marketplace has push notifications.
	 *
	 * @var bool
	 */
	private $has_push;

	/**
	 * The marketplace's word for a posting.
	 *
	 * @var Posting_Noun
	 */
	private $noun;

	/**
	 * Whether the marketplace's orders may keep the buyer's data, which the deletion removes.
	 *
	 * @var bool
	 */
	private $keeps_buyer_data;

	/**
	 * Whether the marketplace holds stock in warehouses, so the warnings speak of one.
	 *
	 * @var bool
	 */
	private $has_warehouses;

	/**
	 * Creates the preview.
	 *
	 * @since 2.1.5
	 * @since 2.1.23 Takes the posting noun.
	 * @since 2.1.29 Takes whether the orders keep the buyer's data.
	 * @since 2.1.36 Takes whether the marketplace has warehouses.
	 * @since 2.1.38 Reads no account switch: the `stock_postings` counter decides the stock warning.
	 *
	 * @param array<string,callable> $counters         Keys `links`, `tasks`, `postings`, `documents` and `stock_postings` (postings without a WooCommerce order that hold
	 *                                                 written-off stock), each `function ( int $account_id ): int`.
	 * @param bool                   $has_push         Whether the marketplace has push notifications.
	 * @param Posting_Noun|null      $noun             The marketplace's word for a posting; null for «отправление».
	 * @param bool                   $keeps_buyer_data Whether the marketplace's orders may keep the buyer's data (an adapter with delivery schemes).
	 * @param bool                   $has_warehouses   Whether the marketplace holds stock in warehouses.
	 * @param bool                   $has_feed         Whether to warn that the catalogue file address will stop working.
	 * @param Listing_Noun|null      $listing          Custom listing noun.
	 */
	public function __construct( array $counters, bool $has_push, ?Posting_Noun $noun = null, bool $keeps_buyer_data = false, bool $has_warehouses = true, bool $has_feed = false, ?Listing_Noun $listing = null ) {
		$this->has_feed = $has_feed;
		$this->listing  = $listing;
		$this->counters         = $counters;
		$this->has_push         = $has_push;
		$this->noun             = $noun ?? Posting_Noun::shipment();
		$this->keeps_buyer_data = $keeps_buyer_data;
		$this->has_warehouses   = $has_warehouses;
	}

	/**
	 * Describes the deletion of an account.
	 *
	 * @since 2.1.5
	 *
	 * @param Account $account Account.
	 * @return array{counts:array<int,array{key:string,label:string,count:int}>,kept:string,enabled_note:string,warnings:string[]}
	 */
	public function describe( Account $account ): array {
		$numbers = $this->numbers( $account->id() );
		$counts  = [];

		foreach ( $this->labels() as $key => $label ) {
			$counts[] = [
				'key'   => $key,
				'label' => $label,
				'count' => $numbers[ $key ],
			];
		}

		return [
			'counts'       => $counts,
			'kept'         => $this->kept(),
			'enabled_note' => $account->is_enabled() ? $this->enabled_note() : '',
			'warnings'     => $this->warnings( $this->count( 'stock_postings', $account->id() ) ),
		];
	}

	/**
	 * What stays in the shop, and what the deletion removes from the orders that stay.
	 *
	 * @return string
	 */
	private function kept(): string {
		$kept = __( 'Товары и заказы WooCommerce остаются в магазине: заказы удаляются отдельно.', 'woodev-plugin-framework' );

		if ( ! $this->keeps_buyer_data ) {
			return $kept;
		}

		return $kept . ' ' . __( 'Сохранённые в этих заказах данные покупателей от маркетплейса будут удалены; получатель, телефон и адрес в самом заказе останутся.', 'woodev-plugin-framework' );
	}

	/**
	 * What the merchant is told about an account that is still switched on: it is switched off, and what that stops.
	 *
	 * @return string
	 */
	private function enabled_note(): string {
		if ( null !== $this->listing ) {
			/* translators: 1: plural listing noun (genitive), 2: «about several postings», including the preposition. */
			return sprintf( __( 'Аккаунт включён. Выключить и удалить? Перед удалением плагин выключит аккаунт: остатки, цены и заказы по нему перестанут синхронизироваться. Связи товаров и %1$s, а также записи %2$s будут удалены.', 'woodev-plugin-framework' ), $this->listing->form( 'of_many' ), $this->noun->about_many() );
		}

		/* translators: %s: «about several postings», preposition included: «об отправлениях». */
		return sprintf( __( 'Аккаунт включён. Выключить и удалить? Перед удалением плагин выключит аккаунт: остатки, цены и заказы по нему перестанут синхронизироваться. Связи товаров с карточками и записи %s будут удалены.', 'woodev-plugin-framework' ), $this->noun->about_many() );
	}

	/**
	 * What each count is called on the screen.
	 *
	 * @return array<string,string>
	 */
	private function labels(): array {
		return [
			'links'     => null === $this->listing ? __( 'Связи товаров с карточками', 'woodev-plugin-framework' ) : sprintf( __( 'Связи товаров и %s', 'woodev-plugin-framework' ), $this->listing->form( 'of_many' ) ),
			'tasks'     => __( 'Задачи на отправку и проверку', 'woodev-plugin-framework' ),
			'postings'  => Posting_Noun::capitalised( $this->noun->many() ),
			'documents' => __( 'Документы и этикетки', 'woodev-plugin-framework' ),
		];
	}

	/**
	 * Counts what the account owns.
	 *
	 * @param int $account_id Account id.
	 * @return array<string,int>
	 */
	private function numbers( int $account_id ): array {
		$numbers = [];

		foreach ( array_keys( $this->labels() ) as $key ) {
			$numbers[ $key ] = $this->count( $key, $account_id );
		}

		return $numbers;
	}

	/**
	 * Asks one counter; 0 when the preview was given none for the key.
	 *
	 * @param string $key        Counter key.
	 * @param int    $account_id Account id.
	 * @return int
	 */
	private function count( string $key, int $account_id ): int {
		return isset( $this->counters[ $key ] ) ? max( 0, (int) call_user_func( $this->counters[ $key ], $account_id ) ) : 0;
	}

	/**
	 * The warnings that apply to the account.
	 *
	 * @param int $stock_postings Postings without a WooCommerce order that hold written-off stock.
	 * @return string[]
	 */
	private function warnings( int $stock_postings ): array {
		$warnings = [];

		if ( $stock_postings > 0 ) {
			$warnings[] = sprintf( $this->unrecorded_stock_warning(), $this->noun->many(), $this->noun->of_one() );
		}

		if ( $this->has_push ) {
			$warnings[] = __( 'Адрес уведомлений, зарегистрированный на стороне маркетплейса, может остаться в его личном кабинете. Если плагин не сможет снять его сам, мы скажем об этом после удаления.', 'woodev-plugin-framework' );
		}

		if ( $this->has_feed ) {
			$warnings[] = __( 'Ссылка на файл перестанет работать. Перед удалением аккаунта уберите её в личном кабинете маркетплейса.', 'woodev-plugin-framework' );
		}

		return $warnings;
	}

	/**
	 * The warning that postings without a WooCommerce order are the only record of the written-off stock, with the marketplace's words still to fill in.
	 *
	 * @return string
	 */
	private function unrecorded_stock_warning(): string {
		if ( ! $this->has_warehouses ) {
			/* translators: 1: the marketplace's word for several postings, «отправления», 2: the word for one in the genitive, «отправления». */
			return __( 'У аккаунта есть %1$s без заказа WooCommerce со списанными остатками: другого учёта этих списаний нет. После удаления отмена старого %2$s не вернёт остаток на сайте.', 'woodev-plugin-framework' );
		}

		/* translators: 1: the marketplace's word for several postings, «отправления», 2: the word for one in the genitive, «отправления». */
		return __( 'У аккаунта есть %1$s без заказа WooCommerce со списанными остатками: другого учёта этих списаний нет. После удаления отмена старого %2$s не вернёт остаток на склад.', 'woodev-plugin-framework' );
	}
}
