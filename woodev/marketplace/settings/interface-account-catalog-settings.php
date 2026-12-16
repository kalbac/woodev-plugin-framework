<?php
/**
 * Optional account-only catalog settings.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an adapter add account controls for catalog rules without creating product fields or export values.
 *
 * @since 2.1.58
 */
interface Account_Catalog_Settings {
	/**
	 * Returns fields for the existing account catalog settings group.
	 *
	 * Read a field with Catalog_Value_Fields::account_value(). IDs share the catalog settings
	 * namespace; declare a distinct ID for each control.
	 *
	 * @since 2.1.58
	 * @return Extension_Field[] Account-only fields.
	 */
	public function account_catalog_fields(): array;
}
