<?php
/**
 * Optional account defaults and product overrides for catalog fields.
 *
 * @package woodev-plugin-framework
 */

namespace Woodev\Framework\Marketplace\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an adapter expose the same catalog fields in account settings and in product account blocks.
 *
 * Use text, select or multiselect Extension_Field declarations. Choice keys are the values sent to
 * the marketplace. The keys of the returned array are catalog attribute IDs (case-sensitive).
 *
 * @since 2.1.57
 */
interface Catalog_Value_Settings {
	/**
	 * Catalog values the merchant may configure at account and product level.
	 *
	 * @since 2.1.57
	 * @return array<string|int,Extension_Field> Catalog attribute ID => field with a unique form ID.
	 */
	public function catalog_value_fields(): array;
}
