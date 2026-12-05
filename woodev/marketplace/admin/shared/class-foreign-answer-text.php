<?php
/**
 * What a marketplace screen writes about an answer that is not the plugin's.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * A proxy or a bot filter in front of the shop may replace an answer with a body of its own. Every refusal of the plugin
 * carries a message, so an answer without one was replaced, and its HTTP status is all there is to show — except WordPress's
 * own bare `0` (400) and `-1` (403), which mean a stale session. The admin scripts get both sentences from here; the React screens write the same one (`src/components/foreign-answer.ts`).
 *
 * @since 2.1.29
 */
final class Foreign_Answer_Text {
	/**
	 * The sentence with `%d` where the script puts the HTTP status.
	 *
	 * @since 2.1.29
	 *
	 * @return string
	 */
	public static function template(): string {
		/* translators: %d: the HTTP status code of the answer. */
		return __( 'Ответ пришёл не от плагина (HTTP %d) — возможно, его подменила защита или другой сервис перед сайтом.', 'woodev-plugin-framework' );
	}

	/**
	 * The sentence for WordPress's own bare refusal in `admin-ajax.php`: `0` with 400 (a signed-out session), `-1` with 403
	 * (an expired nonce). It is not a replaced answer, so the scripts do not write {@see self::template()} for it.
	 *
	 * @since 2.1.39
	 *
	 * @return string
	 */
	public static function stale_session(): string {
		return __( 'Сессия или ссылка устарели — обновите страницу и повторите. Если не поможет, войдите на сайт заново.', 'woodev-plugin-framework' );
	}
}
