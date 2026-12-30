<?php
/**
 * The warning of every confirmation that takes a card's link off.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;

use Woodev\Framework\Marketplace\Feed\Feed_Document;

defined( 'ABSPATH' ) || exit;

/**
 * Chooses between the adapter's warning ({@see Detach_Warning}) and the framework's.
 *
 * @since 2.1.44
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
		$own = $adapter instanceof Detach_Warning ? trim( $adapter->detach_warning() ) : '';
		if ( '' === $own && $adapter instanceof Feed_Document ) {
			return __( 'При следующей загрузке объявление уйдёт в архив.', 'woodev-plugin-framework' );
		}

		return $own;
	}

	/**
	 * Returns the scope and warning for unlinking a product from the catalogue table.
	 *
	 * @since 2.1.57
	 *
	 * @param string            $warning  Adapter-specific warning.
	 * @param bool              $has_feed Whether unlinking withdraws the listing from a feed.
	 * @param Listing_Noun|null $listing Custom listing noun.
	 * @return string
	 */
	public static function table_scope( string $warning, bool $has_feed, ?Listing_Noun $listing = null ): string {
		if ( null !== $listing ) {
			/* translators: %s: listing noun with its preposition («с объявлением»). */
			$scope = sprintf( __( 'Сайт забудет связь %s. Товар можно будет выгрузить заново или связать с другой записью на маркетплейсе.', 'woodev-plugin-framework' ), $listing->form( 'with_one' ) );
			if ( ! $has_feed ) {
				/* translators: %s: marketplace listing noun. */
				$scope .= ' ' . sprintf( __( '%s на маркетплейсе не меняется.', 'woodev-plugin-framework' ), $listing->form( 'one', true ) );
			}

			return $scope . ' ' . $warning;
		}

		$scope = $has_feed
			? __( 'Сайт забудет карточку: товар можно будет выгрузить заново или связать с другой карточкой.', 'woodev-plugin-framework' )
			: __( 'Сайт забудет карточку: товар можно будет выгрузить заново или связать с другой карточкой. Карточка на маркетплейсе не меняется.', 'woodev-plugin-framework' );
		return $scope . ' ' . $warning;
	}

	/**
	 * Gives the warning to show.
	 *
	 * @since 2.1.44
	 *
	 * @param string            $own         The adapter's warning, or ''.
	 * @param string            $marketplace Merchant-facing marketplace name.
	 * @param Listing_Noun|null $listing Custom listing noun.
	 * @return string
	 */
	public static function text( string $own, string $marketplace, ?Listing_Noun $listing = null ): string {
		if ( '' !== $own ) {
			return $own;
		}

		/* translators: %1$s: marketplace name. */
		return null === $listing
			? sprintf( __( 'Остаток на %1$s останется прежним: сайт перестанет его обновлять, а карточка продолжит продаваться. Если это не нужно, обнулите остаток в кабинете %1$s.', 'woodev-plugin-framework' ), $marketplace )
			: sprintf( /* translators: 1: marketplace name, 2: singular listing noun. */ __( 'Остаток на %1$s останется прежним: сайт перестанет его обновлять, а %2$s продолжит продаваться. Если это не нужно, обнулите остаток в кабинете %1$s.', 'woodev-plugin-framework' ), $marketplace, $listing->form( 'one' ) );
	}
}
