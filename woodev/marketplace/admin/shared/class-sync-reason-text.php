<?php
/**
 * Merchant-facing sentences for D7 sync-stop reasons.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;

use Woodev\Framework\Marketplace\Account\Part_State;
use Woodev\Framework\Marketplace\Diagnostics\Sync_Reason;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a {@see Sync_Reason} from {@see \Woodev\Framework\Marketplace\Diagnostics\Why_Not_Syncing} into the translated
 * Russian sentence shown on admin surfaces (product tab, settings, diagnostics).
 *
 * Kept small and stateless so every admin surface shares one set of localized D7 sentences while the domain layer stays
 * free of WordPress gettext functions.
 *
 * @since 2.1.2
 */
final class Sync_Reason_Text {
	/**
	 * Translates one sync-stop reason into a merchant-facing sentence.
	 *
	 * @since 2.1.2
	 *
	 * @param Listing_Noun|null $listing Custom listing noun.
	 * @param Sync_Reason       $reason Reason returned by `Why_Not_Syncing`.
	 * @return string Localized sentence; falls back to the reason code for unknown future codes.
	 */
	public static function sentence( Sync_Reason $reason, ?Listing_Noun $listing = null ): string {
		$params = $reason->params();

		switch ( $reason->code() ) {
			case Sync_Reason::LICENSE_INVALID:
				return __( 'Лицензия не действует — продлите её на странице лицензии Woodev.', 'woodev-plugin-framework' );
			case Sync_Reason::ACCOUNT_DISABLED:
				return __( 'Аккаунт выключен — включите его в настройках.', 'woodev-plugin-framework' );
			case Sync_Reason::KEY_ROLE_MISSING:
				return __( 'У ключа нет нужных прав — создайте ключ с полным доступом и введите его в настройках.', 'woodev-plugin-framework' );
			case Sync_Reason::KEY_INVALID:
				return __( 'Ключ недействителен или истёк — введите новый ключ в настройках аккаунта.', 'woodev-plugin-framework' );
			case Sync_Reason::NOT_LINKED:
				return ( null === $listing ? __( 'Товар не связан с карточкой маркетплейса — выгрузите товар или свяжите его с существующей карточкой.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'У товара нет связи %s на маркетплейсе. Выгрузите товар или свяжите его с уже размещённым товаром.', 'woodev-plugin-framework' ), $listing->form( 'with_one' ) ) );
			case Sync_Reason::CARD_PENDING:
				/* translators: %s: marketplace card state code. */
				return null === $listing
					? sprintf( __( 'Карточка ещё создаётся (статус: %s) — остатки и цены отправятся, когда она будет готова.', 'woodev-plugin-framework' ), (string) ( $params['state'] ?? '' ) )
					: sprintf( /* translators: 1: listing noun, 2: marketplace status. */ __( '%1$s ещё создаётся (статус: %2$s). Остатки и цены отправятся после создания.', 'woodev-plugin-framework' ), $listing->form( 'one', true ), (string) ( $params['state'] ?? '' ) );
			case Sync_Reason::STOCK_SYNC_OFF:
				return __( 'Синхронизация остатков выключена для товара — включите её на вкладке товара.', 'woodev-plugin-framework' );
			case Sync_Reason::NO_WAREHOUSE:
				return __( 'Не выбран склад — выберите склад в настройках аккаунта.', 'woodev-plugin-framework' );
			case Sync_Reason::WAREHOUSE_UNAVAILABLE:
				return __( 'Выбранный склад отключён в маркетплейсе — остатки не отправляются, на прежнем складе остаётся последнее отправленное количество. Выберите другой склад.', 'woodev-plugin-framework' );
			case Sync_Reason::RATE_LIMITED:
				/* translators: %d: seconds until the next retry. */
				return sprintf( __( 'Маркетплейс ограничил частоту запросов — следующая попытка через %d с.', 'woodev-plugin-framework' ), (int) ( $params['seconds'] ?? 0 ) );
			case Sync_Reason::RETRY_SCHEDULED:
				/* translators: %d: seconds until the next attempt. */
				return sprintf( __( 'Отправка отложена — следующая попытка через %d с.', 'woodev-plugin-framework' ), (int) ( $params['seconds'] ?? 0 ) );
			case Sync_Reason::PRICE_REFUSED:
				/* translators: %s: reason returned by the marketplace. */
				return sprintf( __( 'Маркетплейс не принял новую цену: %s', 'woodev-plugin-framework' ), (string) ( $params['message'] ?? '' ) );
			case Sync_Reason::PRICE_QUARANTINED:
			case Sync_Reason::PRICE_EXPIRED:
				// The stored text is already the whole sentence: it names the marketplace or says what happens next.
				return (string) ( $params['message'] ?? '' );
			case Sync_Reason::PRICE_GROUP_DIFFERS:
				return __( 'Цена не отправлена: у размеров разные цены, маркетплейс принимает одну. Задайте всем размерам одну цену.', 'woodev-plugin-framework' );
			case Sync_Reason::PART_CLOSED:
				return self::part_sentence( $params );
			case Sync_Reason::LAST_ERROR:
				/* translators: %s: error text returned by the marketplace. */
				return sprintf( __( 'Последняя ошибка маркетплейса: %s', 'woodev-plugin-framework' ), (string) ( $params['message'] ?? '' ) );
		}

		return $reason->code();
	}

	/**
	 * The sentence of a closed part of the account's access.
	 *
	 * @param array<string,scalar> $params Parameters of the reason.
	 * @return string
	 */
	private static function part_sentence( array $params ): string {
		$state = Part_State::from_array( (string) ( $params['part'] ?? '' ), $params );

		return null === $state ? Sync_Reason::PART_CLOSED : Part_Text::closed( $state );
	}

	/**
	 * Translates an ordered list of sync-stop reasons into sentences.
	 *
	 * @since 2.1.2
	 *
	 * @param Listing_Noun|null $listing Custom listing noun.
	 * @param Sync_Reason[]     $reasons Reasons returned by `Why_Not_Syncing::reasons()`.
	 * @return string[]
	 */
	public static function sentences( array $reasons, ?Listing_Noun $listing = null ): array {
		$result = [];

		foreach ( $reasons as $reason ) {
			if ( $reason instanceof Sync_Reason ) {
				$result[] = self::sentence( $reason, $listing );
			}
		}

		return $result;
	}
}
