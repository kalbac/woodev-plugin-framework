<?php
/**
 * A marketplace whose cards can be sent again right after «Сбросить состояние».
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: a {@see Card_Lifecycle} implements it when the adapter itself forgets, at its next
 * {@see Export_Gateway::submit()}, whatever it still waited for of a card whose state was reset.
 *
 * «Сбросить состояние» then also closes the card's open items in its export tasks (as skipped) in the same transaction, so the
 * merchant can export the card again at once. The older task no longer asks for it, and finishes by itself.
 *
 * A card that was created on the marketplace stays linked after the reset (`created`) and keeps its `sync_state` rows. The rows of
 * a link that goes back to `unlinked` are retired, as «Снять связь» does, under the account claim: while the account's sender holds
 * it, nothing is reset. The send history stays, so a later export keeps the article and still looks the card up
 * ({@see Article_Keyed_Lifecycle::find_cards()}).
 *
 * Without it the items stay open until the task closes them, at the latest at its deadline, and «Экспортировать» of the products
 * tables refuses the card until then.
 *
 * Since 2.1.45 it also changes «Товары сайта»: a row that only waits for the marketplace's answer is not blocked there — no veil
 * over it, its checkbox works — and a product or variation row of that kind carries its own «Сбросить состояние» button.
 *
 * @since 2.1.26
 */
interface Releases_Reset_Imports {
}
