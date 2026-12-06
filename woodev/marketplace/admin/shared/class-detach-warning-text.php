<?php
/**
 * The warning of every confirmation that takes a card's link off or resets its state.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * Chooses between the adapter's warning ({@see Detach_Warning}) and the framework's. The same words serve «Снять связь» and
 * «Сбросить состояние».
 *
 * @since 2.1.44
 * @since 2.1.46 Used by the confirmations of a reset too.
 */
final class Detach_Warning_Text {
	/**
	 * Reads the adapter's own warning.
	 *
	 * @since 2.1.44
	 *
	 * @param object $adapter The marketplace adapter.
	 * @return string Empty when the adapter words none.
	 */
	public static function own( object $adapter ): string {
		return $adapter instanceof Detach_Warning ? trim( $adapter->detach_warning() ) : '';
	}

	/**
	 * Gives the warning to show.
	 *
	 * @since 2.1.44
	 *
	 * @param string $own         The adapter's warning, or ''.
	 * @param string $marketplace Merchant-facing marketplace name.
	 * @return string
	 */
	public static function text( string $own, string $marketplace ): string {
		if ( '' !== $own ) {
			return $own;
		}

		/* translators: %1$s: marketplace name. */
		return sprintf( __( 'Остаток на %1$s останется прежним: сайт перестанет его обновлять, а карточка продолжит продаваться. Если это не нужно, обнулите остаток в кабинете %1$s.', 'woodev-plugin-framework' ), $marketplace );
	}
}
