<?php
/**
 * Resolves the complete export context of a linked product.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Mapping;
use Woodev\Framework\Marketplace\Catalog\Source;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Mapping_Store;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Fields;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Settings;

defined( 'ABSPATH' ) || exit;

/**
 * What the validator and the card builder need to know about one product: its remote category, and the value of each
 * attribute. Four layers decide, most specific first (`attribute_overrides`):
 *
 * 1. the product's own link row (a variation's own overrides),
 * 2. its parent row (a variable product's overrides),
 * 3. the mapping: the link's explicit `mapping_id`, else the parent row's, else the mapping of the product's categories.
 * 4. the account defaults declared by an opt-in adapter.
 *
 * The result is an **effective mapping**: the mapping's own sources with each override laid over them as a fixed source. A product
 * migrated with a category, type and attribute values and no mapping instance therefore validates and builds from its
 * own link row alone.
 *
 * @since 2.1.0
 */
final class Link_Context_Resolver {
	/**
	 * Links.
	 *
	 * @var Wpdb_Link_Store
	 */
	private $links;

	/**
	 * Mappings.
	 *
	 * @var Wpdb_Mapping_Store
	 */
	private $mappings;

	/**
	 * Catalog fields supplied by the adapter.
	 *
	 * @var Catalog_Value_Fields
	 */
	private $fields;

	/**
	 * Creates the resolver.
	 *
	 * @since 2.1.0
	 *
	 * @param Wpdb_Link_Store             $links    Links.
	 * @param Wpdb_Mapping_Store          $mappings Mappings.
	 * @param Catalog_Value_Settings|null $adapter Adapter opt-in (since 2.1.57).
	 */
	public function __construct( Wpdb_Link_Store $links, Wpdb_Mapping_Store $mappings, ?Catalog_Value_Settings $adapter = null ) {
		$this->links    = $links;
		$this->mappings = $mappings;
		$this->fields   = new Catalog_Value_Fields( $adapter );
	}

	/**
	 * Returns the declared controls keyed by catalog attribute ID.
	 *
	 * @since 2.1.71
	 * @return array<string|int,\Woodev\Framework\Marketplace\Settings\Extension_Field>
	 */
	public function catalog_fields(): array {
		return $this->fields->fields();
	}

	/**
	 * Resolves the mapping and all override entries from the same link rows.
	 *
	 * @since 2.1.57
	 * @param Account  $account       Account.
	 * @param int      $wc_product_id Product or variation ID.
	 * @param int[]    $term_ids       Category term IDs, closest first.
	 * @param int      $wc_parent_id   WooCommerce parent ID when known.
	 * @param string[] $inherit_empty  Fields where an empty override inherits the next value.
	 * @return array{Mapping|null,array<string,array<int,array<string,mixed>>>}
	 */
	public function resolve( Account $account, int $wc_product_id, array $term_ids, int $wc_parent_id = 0, array $inherit_empty = [] ): array {
		list( $own, $parent_row ) = $this->rows( $account->id(), $wc_product_id, $wc_parent_id );
		$base      = $this->base_mapping( $own, $parent_row, $term_ids );
		$overrides = $this->override_layers( $own, $parent_row, $inherit_empty );

		if ( null === $base ) {
			return [ null, $overrides ];
		}

		$sources = $base->sources();
		$saved   = (array) $account->setting( Catalog_Value_Fields::ACCOUNT_KEY, [] );

		foreach ( $this->fields->fields() as $attribute => $field ) {
			if ( array_key_exists( $attribute, $overrides ) || array_key_exists( $attribute, $sources ) ) {
				continue;
			}

			$value = Catalog_Value_Fields::account_value( $account, $field );
			if ( $field->accepts( $saved[ $field->id() ] ?? null ) || ( '' !== $value && [] !== $value ) ) {
				$entries = Catalog_Value_Fields::entries( $value );
				if ( ! in_array( (string) $attribute, $inherit_empty, true ) || self::has_override_value( $entries ) ) {
					$overrides[ (string) $attribute ] = $entries;
				}
			}
		}

		return [ self::apply_overrides( $base, $overrides ), $overrides ];
	}

	/**
	 * Builds the effective mapping of a product for an account.
	 *
	 * @since 2.1.0
	 *
	 * @param int   $account_id    Account id.
	 * @param int   $wc_product_id Product or variation id.
	 * @param int[] $term_ids      The product's category term ids, closest first (ancestors after their children).
	 * @param int   $wc_parent_id  WooCommerce parent of a variation, for one that has no row yet; 0 otherwise.
	 * @return Mapping|null Null when no layer names a mapping.
	 */
	public function effective_mapping( int $account_id, int $wc_product_id, array $term_ids, int $wc_parent_id = 0 ): ?Mapping {
		list( $own, $parent_row ) = $this->rows( $account_id, $wc_product_id, $wc_parent_id );

		return $this->mapping_of_rows( $own, $parent_row, $term_ids );
	}

	/**
	 * Builds the effective mapping from rows the caller has already read, for a screen that resolves many products at once. Of the
	 * rows only {@see Link_Record::mapping_id()} and {@see Link_Record::attribute_overrides()} take part: the first two choose the
	 * mapping ({@see self::mapping_id_of_rows()}), the others are laid over it ({@see self::with_overrides()}).
	 *
	 * @since 2.1.27
	 *
	 * @param Link_Record|null $own        The product's row.
	 * @param Link_Record|null $parent_row Its parent row.
	 * @param int[]            $term_ids   The product's category term ids, closest first.
	 * @return Mapping|null Null when no layer names a mapping.
	 */
	public function mapping_of_rows( ?Link_Record $own, ?Link_Record $parent_row, array $term_ids ): ?Mapping {
		$base = $this->base_mapping( $own, $parent_row, $term_ids );

		return null === $base ? null : $this->with_overrides( $base, $own, $parent_row );
	}

	/**
	 * Reads the selected mapping before any values are overlaid.
	 *
	 * @param Link_Record|null $own Product row.
	 * @param Link_Record|null $parent_row Parent row.
	 * @param int[]            $term_ids Category term IDs.
	 * @return Mapping|null
	 */
	private function base_mapping( ?Link_Record $own, ?Link_Record $parent_row, array $term_ids ): ?Mapping {
		$mapping_id = $this->mapping_id_of_rows( $own, $parent_row, $term_ids );

		return null === $mapping_id ? null : $this->mappings->get( $mapping_id );
	}

	/**
	 * Picks the mapping id: the row's own, the parent's, then the one the product's categories point at.
	 *
	 * @since 2.1.27
	 *
	 * @param Link_Record|null $own        The product's row.
	 * @param Link_Record|null $parent_row Its parent row.
	 * @param int[]            $term_ids   The product's category term ids, closest first.
	 * @return int|null Null when no layer names a mapping.
	 */
	public function mapping_id_of_rows( ?Link_Record $own, ?Link_Record $parent_row, array $term_ids ): ?int {
		$explicit = null !== $own ? $own->mapping_id() : null;
		$explicit = $explicit ?? ( null !== $parent_row ? $parent_row->mapping_id() : null );

		if ( null !== $explicit ) {
			return $explicit;
		}

		foreach ( $term_ids as $term_id ) {
			$found = $this->mappings->mapping_id_for_term( (int) $term_id );

			if ( null !== $found ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * Lays the values set at the product and its parent over a mapping, as fixed sources.
	 *
	 * @since 2.1.27
	 *
	 * @param Mapping          $base       The chosen mapping.
	 * @param Link_Record|null $own        The product's row.
	 * @param Link_Record|null $parent_row Its parent row.
	 * @return Mapping
	 */
	public function with_overrides( Mapping $base, ?Link_Record $own, ?Link_Record $parent_row ): Mapping {
		return self::apply_overrides( $base, $this->override_layers( $own, $parent_row ) );
	}

	/**
	 * Overlays fixed values while keeping the mapping's category and profile.
	 *
	 * @param Mapping                                      $base Chosen mapping.
	 * @param array<string,array<int,array<string,mixed>>> $overrides Override entries.
	 * @return Mapping
	 */
	private static function apply_overrides( Mapping $base, array $overrides ): Mapping {
		$sources = $base->sources();

		foreach ( $overrides as $attribute_id => $entries ) {
			$sources[ (string) $attribute_id ] = self::fixed_source( $entries );
		}

		return new Mapping( $base->id(), $base->remote_category(), $base->profile_id(), $sources );
	}

	/**
	 * Returns every value an override gives: `attribute_id => [ { dictionary_value_id, value } ]`, variation over parent.
	 *
	 * @since 2.1.0
	 *
	 * @param int $account_id    Account id.
	 * @param int $wc_product_id Product or variation id.
	 * @param int $wc_parent_id  WooCommerce parent of a variation, for one that has no row yet; 0 otherwise.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public function override_values( int $account_id, int $wc_product_id, int $wc_parent_id = 0 ): array {
		list( $own, $parent_row ) = $this->rows( $account_id, $wc_product_id, $wc_parent_id );

		return $this->override_layers( $own, $parent_row );
	}

	/**
	 * Returns the id of the mapping a product uses for an account: its row's, its parent row's, then its categories'.
	 *
	 * @since 2.1.0
	 *
	 * @param int   $account_id    Account id.
	 * @param int   $wc_product_id Product or variation id.
	 * @param int[] $term_ids      The product's category term ids, closest first (ancestors after their children).
	 * @return int|null Null when no layer names a mapping.
	 */
	public function mapping_id_for( int $account_id, int $wc_product_id, array $term_ids ): ?int {
		list( $own, $parent_row ) = $this->rows( $account_id, $wc_product_id );

		return $this->mapping_id_of_rows( $own, $parent_row, $term_ids );
	}

	/**
	 * Loads the product's own row and its parent row. A variation seen for the first time has no row of its own yet; its WooCommerce
	 * parent id still finds the parent's configuration row.
	 *
	 * @param int $account_id    Account id.
	 * @param int $wc_product_id Product or variation id.
	 * @param int $wc_parent_id  WooCommerce parent when the caller knows it; 0 otherwise.
	 * @return array{0:Link_Record|null,1:Link_Record|null}
	 */
	private function rows( int $account_id, int $wc_product_id, int $wc_parent_id = 0 ): array {
		$own        = $this->links->find( $account_id, $wc_product_id );
		$parent_id = null !== $own ? $own->wc_parent_id() : $wc_parent_id;

		if ( 0 === $parent_id && [] !== $this->fields->fields() ) {
			$parent_id = $wc_parent_id;
		}

		$parent_row = $parent_id > 0 ? $this->links->find( $account_id, $parent_id ) : null;

		return [ $own, $parent_row ];
	}

	/**
	 * Merges the override layers: the parent's first, the product's own laid over it, attribute by attribute.
	 *
	 * @param Link_Record|null $own    The product's row.
	 * @param Link_Record|null $parent_row    The parent row.
	 * @param string[]         $inherit_empty Fields where empty overrides inherit.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function override_layers( ?Link_Record $own, ?Link_Record $parent_row, array $inherit_empty = [] ): array {
		$merged = [];

		foreach ( [ $parent_row, $own ] as $row ) {
			foreach ( null === $row ? [] : (array) $row->attribute_overrides() as $attribute_id => $entries ) {
				$entries = (array) $entries;
				if ( ! in_array( (string) $attribute_id, $inherit_empty, true ) || self::has_override_value( $entries ) ) {
					$merged[ (string) $attribute_id ] = $entries;
				}
			}
		}

		return $merged;
	}

	/**
	 * Tells whether the override supplies a fixed value or a dictionary ID.
	 *
	 * @param array<int,array<string,mixed>> $entries Override entries.
	 * @return bool
	 */
	private static function has_override_value( array $entries ): bool {
		$source = self::fixed_source( $entries );

		return '' !== trim( $source->value() ) || null !== $source->dictionary_value_id();
	}

	/**
	 * Turns override entries into a fixed source holding the first entry (the rest travel through {@see self::override_values()}).
	 *
	 * @param array<int,array<string,mixed>> $entries Override entries.
	 * @return Source
	 */
	private static function fixed_source( array $entries ): Source {
		$first         = (array) reset( $entries );
		$dictionary_id = isset( $first['dictionary_value_id'] ) && 0 !== (int) $first['dictionary_value_id'] ? (string) $first['dictionary_value_id'] : null;

		return new Source( Source::FIXED, (string) ( $first['value'] ?? '' ), '', $dictionary_id );
	}
}
