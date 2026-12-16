<?php
/**
 * Declared catalog value fields and their account storage.
 *
 * @package woodev-plugin-framework
 */

namespace Woodev\Framework\Marketplace\Settings;

use Woodev\Framework\Marketplace\Account\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Indexes field declarations and translates stored values to existing link override entries.
 *
 * @since 2.1.57
 */
final class Catalog_Value_Fields {
	public const ACCOUNT_KEY = 'catalog_value_defaults';

	/**
	 * Fields indexed by catalog attribute ID.
	 *
	 * @var array<string|int,Extension_Field>
	 */
	private $fields = [];

	/**
	 * Account fields indexed by form field ID.
	 *
	 * @var array<string,Extension_Field>
	 */
	private $account_fields = [];

	/**
	 * Indexes an adapter's fields. The first declaration for each form ID wins.
	 *
	 * @since 2.1.57
	 * @since 2.1.58 Added account-only controls.
	 * @param Catalog_Value_Settings|null $adapter      Adapter opt-in.
	 * @param Extension_Field[]           $account_only Account controls without product overrides.
	 */
	public function __construct( ?Catalog_Value_Settings $adapter = null, array $account_only = [] ) {
		foreach ( null === $adapter ? [] : $adapter->catalog_value_fields() as $attribute => $field ) {
			if ( '' === (string) $attribute || isset( $this->account_fields[ $field->id() ] ) || Extension_Field::TYPE_TOGGLE === $field->type() ) {
				continue;
			}

			$this->fields[ $attribute ]          = $field;
			$this->account_fields[ $field->id() ] = $field;
		}

		foreach ( $account_only as $field ) {
			$this->account_fields[ $field->id() ] = $this->account_fields[ $field->id() ] ?? $field;
		}
	}

	/**
	 * Returns fields keyed by catalog attribute ID.
	 *
	 * @since 2.1.57
	 * @return array<string|int,Extension_Field>
	 */
	public function fields(): array {
		return $this->fields;
	}

	/**
	 * Returns controls for the account screen, including account-only settings.
	 *
	 * @since 2.1.58
	 * @return array<string,Extension_Field>
	 */
	public function account_fields(): array {
		return $this->account_fields;
	}

	/**
	 * Finds an account control by its form ID.
	 *
	 * @since 2.1.57
	 * @param string $id Form field ID.
	 * @return Extension_Field|null
	 */
	public function field( string $id ): ?Extension_Field {
		return $this->account_fields[ $id ] ?? null;
	}

	/**
	 * Reads the current account value or its declared default.
	 *
	 * @since 2.1.57
	 * @param Account         $account Account.
	 * @param Extension_Field $field   Field.
	 * @return string|bool|string[]
	 */
	public static function account_value( Account $account, Extension_Field $field ) {
		$values = (array) $account->setting( self::ACCOUNT_KEY, [] );
		$value  = $values[ $field->id() ] ?? null;

		return $field->accepts( $value ) ? $value : $field->default();
	}

	/**
	 * Reads link override entries as values of the corresponding form control.
	 *
	 * @since 2.1.57
	 * @param Extension_Field $field   Field.
	 * @param array<mixed>    $entries Link override entries.
	 * @return string|string[]
	 */
	public static function form_value( Extension_Field $field, array $entries ) {
		$values = [];
		foreach ( $entries as $entry ) {
			$value    = is_array( $entry ) ? ( $entry['value'] ?? '' ) : '';
			$values[] = is_scalar( $value ) ? (string) $value : '';
		}

		return Extension_Field::TYPE_MULTISELECT === $field->type() ? $values : ( $values[0] ?? '' );
	}

	/**
	 * Turns a value into link override entries. Empty lists can be explicit values.
	 *
	 * @since 2.1.57
	 * @param string|bool|string[] $value Stored value.
	 * @return array<int,array{dictionary_value_id:int,value:string|bool}>
	 */
	public static function entries( $value ): array {
		return array_map(
			static function ( $entry ): array {
				return [
					'dictionary_value_id' => 0,
					'value'               => $entry,
				];
			},
			is_array( $value ) ? $value : [ $value ]
		);
	}
}
