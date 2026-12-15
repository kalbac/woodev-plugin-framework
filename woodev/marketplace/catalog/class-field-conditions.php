<?php
/**
 * Conditional marketplace category fields.
 *
 * @package woodev-plugin-framework
 */

namespace Woodev\Framework\Marketplace\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates category rules against the effective values of one product.
 *
 * @since 2.1.57
 *
 * @phpstan-import-type Catalog_Rules from Conditional_Catalog_Schema
 * @phpstan-import-type Field_Group from Conditional_Catalog_Schema
 */
final class Field_Conditions {
	/**
	 * Resolves field states. A hidden source is empty for downstream predicates.
	 *
	 * @since 2.1.57
	 * @param Catalog_Rules             $rules Category rules.
	 * @param callable(string):string[] $read  Resolves the values of a field.
	 * @return array<string,array{visible:bool, required:bool}>
	 */
	public static function evaluate( array $rules, callable $read ): array {
		$visibility = [];
		$visiting   = [];
		$is_visible = static function ( string $id ) use ( &$is_visible, &$visibility, &$visiting, $rules, $read ): bool {
			if ( isset( $visibility[ $id ] ) ) {
				return $visibility[ $id ];
			}
			if ( isset( $visiting[ $id ] ) ) {
				return false;
			}

			$visiting[ $id ] = true;
			$rule            = $rules[ $id ] ?? [];
			$values          = static function ( string $source ) use ( $is_visible, $read ): array {
				return $is_visible( $source ) ? $read( $source ) : [];
			};

			$visible = ( ! isset( $rule['hidden'] ) || ! self::matches( $rule['hidden'], $values ) )
				&& ( ! isset( $rule['visible'] ) || self::matches( $rule['visible'], $values ) );
			unset( $visiting[ $id ] );

			return $visibility[ $id ] = $visible;
		};

		$values = static function ( string $source ) use ( $is_visible, $read ): array {
			return $is_visible( $source ) ? $read( $source ) : [];
		};
		$states = [];

		foreach ( $rules as $id => $rule ) {
			$visible       = $is_visible( (string) $id );
			$states[ $id ] = [
				'visible'  => $visible,
				'required' => $visible && isset( $rule['required'] ) && self::matches( $rule['required'], $values ),
			];
		}

		return $states;
	}

	/**
	 * Resolves rules using mapping sources and all values of any explicit override.
	 *
	 * @since 2.1.57
	 * @param Catalog_Rules                                $rules     Category rules.
	 * @param Mapping                                      $mapping   Effective mapping.
	 * @param \WC_Product                                  $product   Product or variation.
	 * @param \WC_Product|null                             $parent    Parent of a variation.
	 * @param array<string,array<int,array<string,mixed>>> $overrides Override values.
	 * @return array<string,array{visible:bool, required:bool}>
	 */
	public static function for_product( array $rules, Mapping $mapping, \WC_Product $product, ?\WC_Product $parent, array $overrides = [] ): array {
		return self::evaluate(
			$rules,
			static function ( string $id ) use ( $mapping, $product, $parent, $overrides ): array {
				if ( isset( $overrides[ $id ] ) ) {
					$values = [];

					foreach ( $overrides[ $id ] as $entry ) {
						$value = trim( (string) ( $entry['value'] ?? '' ) );
						if ( '' !== $value ) {
							$values[] = $value;
						}
					}

					return $values;
				}

				$source = $mapping->source_for( $id );

				return null !== $source ? Source_Resolver::values( $source, $product, $parent ) : [];
			}
		);
	}

	/**
	 * Tests the predicates of an AND or OR group.
	 *
	 * @param Field_Group               $group Rule group.
	 * @param callable(string):string[] $read  Resolves visible source values.
	 * @return bool
	 */
	private static function matches( array $group, callable $read ): bool {
		$all = 'and' === $group['operator'];

		foreach ( $group['pairs'] as $pair ) {
			$values = $read( $pair['field'] );
			switch ( $pair['operator'] ) {
				case 'filled':
					$matches = [] !== $values;
					break;
				case 'empty':
					$matches = [] === $values;
					break;
				default:
					$matches = [] !== array_intersect( $values, $pair['values'] ?? [] );
			}

			if ( $all !== $matches ) {
				return $matches;
			}
		}

		return $all;
	}
}
