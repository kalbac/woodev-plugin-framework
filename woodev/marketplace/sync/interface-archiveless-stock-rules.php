<?php
/**
 * The stock rules of a marketplace that has no archive.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: the {@see Stock_Rules} of a marketplace whose cards cannot be archived implement it, and no screen offers
 * «Архивировать»: not the product tab, not the variations, not the bulk actions of the products table. It adds no method.
 *
 * {@see Stock_Rules::archive()} is still called after the zero stock of a removed product, and answers true. Since 2.1.36 no
 * link is marked archived then: a product taken out of the trash sells again, and a permanently deleted one lets go of its link.
 * The products table offers no empty «В архиве» view either.
 *
 * @since 2.1.28
 */
interface Archiveless_Stock_Rules extends Stock_Rules {
}
