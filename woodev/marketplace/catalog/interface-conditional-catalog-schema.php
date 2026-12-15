<?php
/**
 * Conditional marketplace category fields.
 *
 * @package woodev-plugin-framework
 */

namespace Woodev\Framework\Marketplace\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Optional category rules in the framework's shape. The adapter parses provider data
 * into acyclic rules using the same ids and value labels as the mapping sources.
 * The rules must come from local catalog data so mapping summaries and export checks can read them.
 *
 * @since 2.1.57
 *
 * @phpstan-type Field_Pair array{field:string, operator:'value'|'filled'|'empty', values?:list<string>}
 * @phpstan-type Field_Group array{operator:'and'|'or', pairs:non-empty-list<Field_Pair>}
 * @phpstan-type Catalog_Rules array<string,array{visible?:Field_Group, hidden?:Field_Group, required?:Field_Group}>
 */
interface Conditional_Catalog_Schema extends Catalog_Schema {
	/**
	 * Describes category field visibility and requiredness. Unlisted fields use the base definitions.
	 *
	 * @since 2.1.57
	 * @param array<string,mixed> $remote_category Category descriptor.
	 * @return Catalog_Rules
	 */
	public function field_rules( array $remote_category ): array;
}
