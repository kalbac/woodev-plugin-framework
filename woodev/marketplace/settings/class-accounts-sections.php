<?php
/**
 * Multi-account connection and parameter sections for a marketplace plugin.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Settings;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Account\Health_Result;
use Woodev\Framework\Marketplace\Account\Part_State;
use Woodev\Framework\Marketplace\Admin\Diagnostics\Report_Redactor;
use Woodev\Framework\Marketplace\Admin\Pages\Mappings\Shop_Categories;
use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Deletion\Account_Deletion_Controller;
use Woodev\Framework\Marketplace\Deletion\Account_Deletion_Progress;
use Woodev\Framework\Marketplace\Flows\Export_Price_Policy;
use Woodev\Framework\Marketplace\Feed\Feed_Document;
use Woodev\Framework\Marketplace\Feed\Feed_Lifecycle;
use Woodev\Framework\Marketplace\Feed\Feed_Publication;
use Woodev\Framework\Marketplace\Jobs\Job_Names;
use Woodev\Framework\Marketplace\Jobs\Part_Check;
use Woodev\Framework\Marketplace\Jobs\Posting_Jobs;
use Woodev\Framework\Marketplace\Jobs\Reseed_Stock_Runner;
use Woodev\Framework\Marketplace\Sync\Stock_Model;
use Woodev\Framework\Marketplace\Price\Money;
use Woodev\Framework\Marketplace\Price\Price_Calculator;
use Woodev\Framework\Marketplace\Price\Price_Rule;
use Woodev\Framework\Settings\Settings_Group;
use Woodev\Framework\Settings\Settings_Section;

defined( 'ABSPATH' ) || exit;

/**
 * Renders and persists every seller account of a marketplace plugin over {@see Wpdb_Account_Store}:
 *
 * - Credential fields come dynamically from {@see Marketplace_Adapter::credential_fields()} (`identifier()` + all
 *   `secrets()`) and {@see Settings_Descriptor::field_spec()}, never hardcoded to one marketplace's field names.
 * - Every secret field is registered with `sensitive => true` and `Woodev_Control::TYPE_PASSWORD`, so `Field_Schema`
 *   never emits the plaintext value to the browser and an untouched blank submission preserves the stored secret.
 * - Optional capabilities (`INBOUND_STOCK`, `IMPORT_PRODUCTS`, `price_pusher()`, `price_reader()`, `posting_handler()`)
 *   are gated by D2: unsupported features are omitted from the UI rather than greyed out.
 * - Price-rule changes run inside `Wpdb_Account_Store::update_settings()` compare-and-swap and fire
 *   `woodev_{plugin_id}_account_price_rules_changed`, which `Flow_Wiring` listens to and queues a recompute for.
 * - A changed default or oversize warehouse fires `woodev_{plugin_id}_account_warehouse_changed`
 *   ({@see Reseed_Stock_Runner}).
 *
 * @since 2.1.2
 */
final class Accounts_Sections implements Connection_Section_Provider, Table_Backed_Settings {
	public const NEW_KEY = 'new';

	/**
	 * The optional note that tells accounts apart. It lives in the account's `settings` JSON (additive: an account saved
	 * before it existed simply has none), capped at {@see self::DESCRIPTION_LIMIT} characters.
	 */
	public const DESCRIPTION       = 'description';
	public const DESCRIPTION_LIMIT = 200;

	/**
	 * Fields that choose, per group, between the «Общие» defaults and the account's own values.
	 */
	public const OVERRIDE_PRICES   = 'override_prices';
	public const OVERRIDE_EXCHANGE = 'override_exchange';

	/**
	 * Values of an override field.
	 */
	public const SOURCE_DEFAULTS = 'defaults';
	public const SOURCE_OWN      = 'own';

	private const CONNECTION_PREFIX = 'account_connection_';
	private const PARAMS_PREFIX     = 'account_params_';

	/**
	 * Override field => the {@see Effective_Settings} group it decides.
	 */
	private const OVERRIDE_GROUPS = [
		self::OVERRIDE_PRICES   => Effective_Settings::GROUP_PRICES,
		self::OVERRIDE_EXCHANGE => Effective_Settings::GROUP_EXCHANGE,
	];

	/**
	 * Table-backed account store.
	 *
	 * @var Wpdb_Account_Store
	 */
	private $store;

	/**
	 * Marketplace adapter.
	 *
	 * @var Marketplace_Adapter
	 */
	private $adapter;

	/**
	 * Prefix for catalog fields within an existing account's parameters.
	 */
	private const CATALOG_VALUE_PREFIX = 'catalog_value_';

	/**
	 * Declared catalog fields.
	 *
	 * @var Catalog_Value_Fields
	 */
	private $catalog_values;

	/**
	 * Stored connection status builder.
	 *
	 * @var Account_Status
	 */
	private $status;

	/**
	 * Cached warehouse choices reader.
	 *
	 * @var Warehouse_Options
	 */
	private $warehouses;

	/**
	 * Action hook fired when an account's price rule or price direction changes.
	 *
	 * @var string
	 */
	private $price_rules_changed_hook;

	/**
	 * Optional callback (`function ( int $account_id ): void`) invoked after a `Health_Result::OK` connection test.
	 *
	 * @var callable|null
	 */
	private $on_connected;

	/**
	 * Action fired with the account id after an `ok` connection test (`Job_Names::hook( 'account_connected' )`).
	 *
	 * @var string
	 */
	private $account_connected_hook;

	/**
	 * Action fired with the account id when an account was created, or switched on, or its orders or stock mode were saved
	 * (`Job_Names::hook( 'account_saved' )`); the recurring poll of postings is created from it.
	 *
	 * @var string
	 */
	private $account_saved_hook;

	/**
	 * Action fired with an account id after its default or oversize warehouse changed (`Reseed_Stock_Runner::CHANGE`).
	 *
	 * @var string
	 */
	private $warehouse_changed_hook;

	/**
	 * Plugin id, the owner in the deletion route.
	 *
	 * @var string
	 */
	private $plugin_id;

	/**
	 * Progress of account deletions, or null when the screen does not offer deleting.
	 *
	 * @var Account_Deletion_Progress|null
	 */
	private $deletion;

	/**
	 * Loaded accounts keyed by account id (`null` before first load).
	 *
	 * @var array<int,Account>|null
	 */
	private $accounts = null;

	/**
	 * Pending field values for the `new` account block within the current save pass.
	 *
	 * @var array<string,mixed>
	 */
	private $pending = [];

	/**
	 * Account id created from the `new` block during the current save pass (`null` before creation).
	 *
	 * @var int|null
	 */
	private $created_id = null;

	/**
	 * Creates the accounts sections provider.
	 *
	 * @since 2.1.2
	 *
	 * @param Wpdb_Account_Store             $store        Account store.
	 * @param Marketplace_Adapter            $adapter      Marketplace adapter.
	 * @param Account_Status                 $status       Connection status formatter.
	 * @param Warehouse_Options              $warehouses   Cached warehouses reader.
	 * @param string                         $plugin_id    Plugin id (drives `Job_Names` hooks).
	 * @param callable|null                  $on_connected Optional `function ( int $account_id ): void` called after an `ok` connection test.
	 * @param Account_Deletion_Progress|null $deletion Progress of account deletions; with it the card offers «Удалить» for a switched-off account.
	 */
	public function __construct(
		Wpdb_Account_Store $store,
		Marketplace_Adapter $adapter,
		Account_Status $status,
		Warehouse_Options $warehouses,
		string $plugin_id,
		?callable $on_connected = null,
		?Account_Deletion_Progress $deletion = null
	) {
		$this->plugin_id                = $plugin_id;
		$this->deletion                 = $deletion;
		$this->store                    = $store;
		$this->adapter                  = $adapter;
		$this->catalog_values           = new Catalog_Value_Fields(
			$adapter instanceof Catalog_Value_Settings ? $adapter : null,
			$adapter instanceof Account_Catalog_Settings ? $adapter->account_catalog_fields() : []
		);
		$this->status                   = $status;
		$this->warehouses               = $warehouses;
		$this->price_rules_changed_hook = ( new Job_Names( $plugin_id ) )->hook( 'account_price_rules_changed' );
		$this->on_connected             = $on_connected;
		$this->account_connected_hook   = ( new Job_Names( $plugin_id ) )->hook( 'account_connected' );
		$this->account_saved_hook       = ( new Job_Names( $plugin_id ) )->hook( Posting_Jobs::ACCOUNT_SAVED );
		$this->warehouse_changed_hook   = ( new Job_Names( $plugin_id ) )->hook( Reseed_Stock_Runner::CHANGE );
	}

	/**
	 * Builds a field id (`account_{id|new}_{field}`).
	 *
	 * @since 2.1.2
	 *
	 * @param string $key   Account id or `self::NEW_KEY`.
	 * @param string $field Field name.
	 * @return string
	 */
	public static function setting_id( string $key, string $field ): string {
		return 'account_' . $key . '_' . $field;
	}

	/**
	 * Builds the connection section id (`account_connection_{id|new}`).
	 *
	 * @since 2.1.2
	 *
	 * @param string $key Account id or `self::NEW_KEY`.
	 * @return string
	 */
	public static function connection_section_id( string $key ): string {
		return self::CONNECTION_PREFIX . $key;
	}

	/**
	 * Builds the parameters section id (`account_params_{id}`).
	 *
	 * @since 2.1.2
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	public static function params_section_id( int $account_id ): string {
		return self::PARAMS_PREFIX . $account_id;
	}

	/**
	 * Registers connection and parameter fields for every saved account plus the `new` account block.
	 *
	 * @since 2.1.2
	 *
	 * @param Settings_Handler $handler Settings handler.
	 * @return void
	 */
	public function register_settings( Settings_Handler $handler ): void {
		foreach ( $this->accounts() as $account ) {
			$key = (string) $account->id();
			$this->register_connection_fields( $handler, $key );
			$this->register_parameter_fields( $handler, $key, $account->id() );
			if ( $this->adapter instanceof Feed_Document ) {
				$this->register_feed_fields( $handler, $key );
			}
			Part_Fields::apply( $handler, $key, $account );
		}

		$this->register_connection_fields( $handler, self::NEW_KEY );
	}

	public function sections(): array {
		return array_merge( $this->connection_sections(), $this->parameter_sections() );
	}

	/**
	 * Builds the «Подключение» sections: one per saved account, then the block that adds a new one.
	 *
	 * Each carries the card the screen draws for it ({@see Settings_Section::with_card()}).
	 *
	 * @since 2.1.5
	 *
	 * @return Settings_Section[]
	 */
	public function connection_sections(): array {
		$accounts = $this->accounts();
		$sections = [];

		foreach ( $accounts as $account ) {
			$sections[] = $this->connection_section( (string) $account->id(), $this->account_title( $account ) )->with_card( $this->card_of( $account ) );
		}

		$marketplace = $this->adapter->settings_descriptor()->marketplace_name();
		$new_title   = [] === $accounts
			/* translators: %s: marketplace name. */
			? sprintf( __( 'Подключение к %s', 'woodev-plugin-framework' ), $marketplace )
			: __( 'Добавить ещё один аккаунт', 'woodev-plugin-framework' );

		$sections[] = $this->connection_section( self::NEW_KEY, $new_title )->with_card( [ 'new' => true ] );

		return $sections;
	}

	/**
	 * What the «Подключение» tab is for, as escaped HTML: where the account's credentials come from and what to do with them.
	 * The cabinet name is a link when the adapter's descriptor supplies the address ({@see Credentials_Cabinet_Link}).
	 *
	 * @since 2.1.13
	 *
	 * @return string
	 */
	public function connection_description(): string {
		$descriptor = $this->adapter->settings_descriptor();
		$labels     = array_map(
			static function ( string $field ) use ( $descriptor ): string {
				return $descriptor->field_spec( $field )->label();
			},
			$this->credential_field_names()
		);
		$url        = $this->cabinet_url();
		/* translators: %s: marketplace name, for example «Ozon». */
		$cabinet = esc_html( sprintf( __( 'личном кабинете %s', 'woodev-plugin-framework' ), $descriptor->marketplace_name() ) );

		if ( '' !== $url ) {
			$cabinet = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . $cabinet . '</a>';
		}

		if ( 1 === count( $labels ) ) {
			/* translators: 1: marketplace name, 2: the name of the only credential field, «API-токен», 3: «личном кабинете …» (a link when the address is known). */
			$text = esc_html__( 'Здесь подключаются аккаунты %1$s. Для каждого нужен %2$s — он выдаётся в %3$s. Добавьте аккаунт и сохраните: плагин проверит подключение и начнёт с ним работать. Несколько аккаунтов работают независимо друг от друга.', 'woodev-plugin-framework' );
		} else {
			/* translators: 1: marketplace name, 2: comma-separated credential field names, 3: «личном кабинете …» (a link when the address is known). */
			$text = esc_html__( 'Здесь подключаются аккаунты %1$s. Для каждого нужны: %2$s — они выдаются в %3$s. Добавьте аккаунт и сохраните: плагин проверит подключение и начнёт с ним работать. Несколько аккаунтов работают независимо друг от друга.', 'woodev-plugin-framework' );
		}

		return sprintf(
			$text,
			esc_html( $descriptor->marketplace_name() ),
			esc_html( implode( ', ', $labels ) ),
			$cabinet
		);
	}

	/**
	 * The cabinet page where credentials are issued, '' when the adapter's descriptor does not say ({@see Credentials_Cabinet_Link}).
	 *
	 * @return string
	 */
	private function cabinet_url(): string {
		$descriptor = $this->adapter->settings_descriptor();

		return $descriptor instanceof Credentials_Cabinet_Link ? trim( $descriptor->credentials_url() ) : '';
	}

	/**
	 * What the «Параметры аккаунта» tab is for, as escaped HTML.
	 *
	 * @since 2.1.13
	 *
	 * @return string
	 */
	public function parameters_description(): string {
		$listing = Listing_Noun::for_descriptor( $this->adapter->settings_descriptor() );
		if ( null !== $listing ) {
			/* translators: %s: plural listing noun. */
			$template = $this->model()->has_warehouses()
				? __( 'Здесь задаётся, как плагин работает с каждым аккаунтом по отдельности: склад и учёт остатков, цены, заказы и %s. Параметры появляются после того, как аккаунт добавлен на вкладке «Подключение».', 'woodev-plugin-framework' )
				: __( 'Здесь задаётся, как плагин работает с каждым аккаунтом по отдельности: учёт остатков, цены, заказы и %s. Параметры появляются после того, как аккаунт добавлен на вкладке «Подключение».', 'woodev-plugin-framework' );

			return esc_html( sprintf( $template, $listing->form( 'many' ) ) );
		}

		return $this->model()->has_warehouses()
			? esc_html__( 'Здесь задаётся, как плагин работает с каждым аккаунтом по отдельности: склад и учёт остатков, цены, заказы и карточки товаров. Параметры появляются после того, как аккаунт добавлен на вкладке «Подключение».', 'woodev-plugin-framework' )
			: esc_html__( 'Здесь задаётся, как плагин работает с каждым аккаунтом по отдельности: учёт остатков, цены, заказы и карточки товаров. Параметры появляются после того, как аккаунт добавлен на вкладке «Подключение».', 'woodev-plugin-framework' );
	}

	public function parameter_sections(): array {
		$sections = [];

		foreach ( $this->accounts() as $account ) {
			$params = $this->parameters_section( $account );

			if ( null !== $params ) {
				$sections[] = $params;
			}
		}

		if ( [] === $sections ) {
			$sections[] = Settings_Section::create(
				'account_params_none',
				__( 'Параметры', 'woodev-plugin-framework' ),
				[],
				'<p>' . esc_html__( 'Подключите аккаунт на вкладке «Подключение».', 'woodev-plugin-framework' ) . '</p>'
			);
		}

		return $sections;
	}

	/**
	 * Tells whether `$setting_id` belongs to an account block.
	 *
	 * @since 2.1.2
	 *
	 * @param string $setting_id Setting id.
	 * @return bool
	 */
	public function handles( string $setting_id ): bool {
		return null !== $this->parse( $setting_id );
	}

	/**
	 * Reads the current value of an account field.
	 *
	 * @since 2.1.2
	 *
	 * @param string $setting_id Setting id.
	 * @return mixed
	 */
	public function read( string $setting_id ) {
		$parsed = $this->parse( $setting_id );

		if ( null === $parsed || self::NEW_KEY === $parsed['key'] ) {
			// The add form starts blank, except that a new account is switched on (what `write_new_block()` saves when the switch is untouched).
			if ( null !== $parsed && 'enabled' === $parsed['field'] ) {
				return true;
			}

			return null !== $parsed && $this->is_boolean_field( $parsed['field'] ) ? false : '';
		}

		$account = $this->accounts()[ (int) $parsed['key'] ] ?? null;

		if ( null === $account ) {
			return $this->is_boolean_field( $parsed['field'] ) ? false : '';
		}

		$field = $this->catalog_field( $parsed['field'] );

		return null === $field ? $this->value_of( $account, $parsed['field'] ) : Catalog_Value_Fields::account_value( $account, $field );
	}

	/**
	 * Writes one account field using targeted store mutations (never overwriting sibling fields or untouched secrets).
	 *
	 * @since 2.1.2
	 *
	 * @param string $setting_id Setting id.
	 * @param mixed  $value      Submitted value.
	 * @return void
	 */
	public function write( string $setting_id, $value ): void {
		$parsed = $this->parse( $setting_id );

		if ( null === $parsed ) {
			return;
		}

		if ( self::NEW_KEY === $parsed['key'] ) {
			$this->write_new_block( $parsed['field'], $value );
			return;
		}

		$field = $this->catalog_field( $parsed['field'] );
		if ( null === $field ) {
			$this->write_account( (int) $parsed['key'], $parsed['field'], $value );
			return;
		}

		if ( ! $field->accepts( $value ) || ( is_array( $value ) && null !== $field->collection_error( $value ) ) ) {
			return;
		}

		$value = $field->normalize( $value );
		$id    = (int) $parsed['key'];
		if ( ! isset( $this->accounts()[ $id ] ) ) {
			return;
		}

		$changed = false;
		if ( ! $this->store->update_settings(
			$id,
			static function ( array $settings ) use ( $field, $value, &$changed ): array {
				$defaults = (array) ( $settings[ Catalog_Value_Fields::ACCOUNT_KEY ] ?? [] );
				$changed  = ( $defaults[ $field->id() ] ?? null ) !== $value;
				if ( $changed ) {
					$defaults[ $field->id() ]                      = $value;
					$settings[ Catalog_Value_Fields::ACCOUNT_KEY ] = $defaults;
				}

				return $settings;
			}
		) ) {
			throw new \RuntimeException( 'The catalog value could not be saved.' );
		}

		$this->refresh( $id );
		if ( $changed ) {
			do_action( ( new Job_Names( $this->plugin_id ) )->hook( 'account_catalog_values_changed' ), $id );
		}
	}

	/**
	 * Validates account credentials, coupled price rules and adapter-declared catalog values.
	 *
	 * @since 2.1.2
	 *
	 * @param array<string,mixed> $values Submitted `setting_id => value` map.
	 * @return array<string,string>
	 */
	public function validate( array $values ): array {
		$errors     = [];
		$descriptor = $this->adapter->settings_descriptor();
		$cred_all   = $this->credential_field_names();

		foreach ( $values as $setting_id => $raw_value ) {
			$parsed = $this->parse( (string) $setting_id );
			if ( null === $parsed ) {
				continue;
			}

			$catalog_field = $this->catalog_field( $parsed['field'] );
			if ( null !== $catalog_field ) {
				if ( ! $catalog_field->accepts( $raw_value ) ) {
					$errors[ (string) $setting_id ] = __( 'Некорректное значение.', 'woodev-plugin-framework' );
				} elseif ( is_array( $raw_value ) ) {
					$problem = $catalog_field->collection_error( $raw_value );
					if ( null !== $problem ) {
						$errors[ (string) $setting_id ] = $problem;
					}
				}
				continue;
			}

			if ( ! in_array( $parsed['field'], $cred_all, true ) ) {
				continue;
			}

			$trimmed = trim( (string) $raw_value );
			if ( '' === $trimmed ) {
				continue;
			}

			$field_error = $descriptor->field_spec( $parsed['field'] )->validate( $trimmed );
			if ( null !== $field_error ) {
				$errors[ (string) $setting_id ] = $field_error;
			}
		}

		$errors = array_merge(
			$errors,
			$this->validate_new_block( $values ),
			$this->validate_unique_identifiers( $values ),
			$this->validate_price_rules( $values )
		);

		return $errors;
	}

	/**
	 * Tells whether `$section_id` is one of our connection blocks.
	 *
	 * @since 2.1.2
	 *
	 * @param string $section_id Connection section id.
	 * @return bool
	 */
	public function handles_connection( string $section_id ): bool {
		return null !== $this->account_key_of( $section_id );
	}

	/**
	 * Runs the live connection check via `Marketplace_Adapter::credential_health()`, fencing health writes on the
	 * tested credentials and redacting any secrets from the returned message.
	 *
	 * @since 2.1.2
	 *
	 * @param string              $section_id Connection section id.
	 * @param array<string,mixed> $values     Submitted/merged block values.
	 * @return \Woodev_Connection_Result
	 */
	public function test_connection( string $section_id, array $values ): \Woodev_Connection_Result {
		$key = $this->account_key_of( $section_id );

		if ( null === $key ) {
			return \Woodev_Connection_Result::failure( __( 'Неизвестный блок аккаунта.', 'woodev-plugin-framework' ) );
		}

		$id       = self::NEW_KEY === $key ? 0 : (int) $key;
		$existing = $id > 0 ? $this->store->get( $id ) : null;
		$probe    = $this->connection_probe( $key, $values, $existing );
		if ( $probe instanceof \Woodev_Connection_Result ) {
			return $probe;
		}

		$tested_credentials = $probe->credentials();
		$secrets            = $this->adapter->credential_fields()->secrets_of( $tested_credentials );
		$secret_fields      = array_keys( $secrets );
		if ( $this->adapter->supports( Capability::CONFIRMED_SELLER_ID ) ) {
			return $this->test_confirmed_connection( $probe, $this->check_confirmed_credentials( $probe ), $existing );
		}

		$result = $this->adapter->credential_health()->check( $probe );

		if ( $id > 0 && null !== $existing ) {
			$currency = trim( (string) ( $result->extra()['currency'] ?? '' ) );
			if ( '' !== $currency ) {
				$this->store->update_fields( $id, [ 'currency' => $currency ] );
			}

			$this->store->set_health_for_credentials( $id, $tested_credentials, $result );

			if ( $result->is_ok() ) {
				$probe = $this->check_parts( $probe );
			}

			$this->refresh( $id );

			if ( $result->is_ok() ) {
				$this->announce_connected( $id );
			}
		}

		$safe_message = Report_Redactor::redact_text(
			$result->message(),
			$secret_fields,
			array_values( $secrets )
		);

		return $result->is_ok()
			? $this->status->connected( $probe, $safe_message )
			: \Woodev_Connection_Result::failure( '' !== $safe_message ? $safe_message : __( 'Проверка подключения не прошла.', 'woodev-plugin-framework' ) );
	}

	/**
	 * Builds the exact credential set to check, filling untouched secrets from the current row.
	 *
	 * @param string              $key      Account block key.
	 * @param array<string,mixed> $values   Submitted values.
	 * @param Account|null        $existing Current account.
	 * @return Account|\Woodev_Connection_Result
	 */
	private function connection_probe( string $key, array $values, ?Account $existing ) {
		$descriptor    = $this->adapter->settings_descriptor();
		$fields        = $this->adapter->credential_fields();
		$id_field      = $fields->identifier();
		$secret_fields = $fields->secrets();
		$id            = self::NEW_KEY === $key ? 0 : (int) $key;

		$external_id = trim( (string) ( $values[ self::setting_id( $key, $id_field ) ] ?? '' ) );
		if ( '' === $external_id && null !== $existing ) {
			$external_id = trim( (string) ( $existing->credentials()[ $id_field ] ?? '' ) );
		}

		$unreadable = null !== $existing && ! empty( $existing->credentials()[ Wpdb_Account_Store::CREDENTIAL_UNREADABLE ] );
		$secrets    = [];

		foreach ( $secret_fields as $secret_field ) {
			$submitted = trim( (string) ( $values[ self::setting_id( $key, $secret_field ) ] ?? '' ) );
			if ( '' === $submitted && null !== $existing && ! $unreadable ) {
				$submitted = trim( (string) ( $existing->credentials()[ $secret_field ] ?? '' ) );
			}
			$secrets[ $secret_field ] = $submitted;
		}

		if ( $unreadable && in_array( '', $secrets, true ) ) {
			return \Woodev_Connection_Result::failure( $descriptor->unreadable_secrets_message() );
		}

		if ( $fields->derives_identifier() && ! in_array( '', $secrets, true ) ) {
			$external_id = $fields->derive_identifier( $secrets );
			if ( '' === $external_id ) {
				return \Woodev_Connection_Result::failure( __( 'Не удалось определить идентификатор аккаунта по этому токену. Проверьте токен.', 'woodev-plugin-framework' ) );
			}
		}

		if ( '' === $external_id || in_array( '', $secrets, true ) ) {
			return \Woodev_Connection_Result::failure( __( 'Заполните все учётные данные аккаунта.', 'woodev-plugin-framework' ) );
		}

		$id_error = $descriptor->field_spec( $id_field )->validate( $external_id );
		if ( null !== $id_error ) {
			return \Woodev_Connection_Result::failure( $id_error );
		}

		foreach ( $secret_fields as $secret_field ) {
			$sec_error = $descriptor->field_spec( $secret_field )->validate( $secrets[ $secret_field ] );
			if ( null !== $sec_error ) {
				return \Woodev_Connection_Result::failure( $sec_error );
			}
		}

		$tested_credentials = array_merge( [ $id_field => $external_id ], $secrets );
		$name               = trim( (string) ( $values[ self::setting_id( $key, 'name' ) ] ?? '' ) );
		$enabled            = self::to_bool( $values[ self::setting_id( $key, 'enabled' ) ] ?? true );

		return new Account( $id, $this->adapter->id(), $name, $enabled, $tested_credentials );
	}

	/**
	 * Validates the authenticated identity against the saved connections.
	 *
	 * @param Account|null  $existing Existing connection.
	 * @param Health_Result $result   Successful credential check.
	 * @return string|null Safe merchant-facing error.
	 */
	private function seller_identity_error( ?Account $existing, Health_Result $result ): ?string {
		$seller_id = $result->seller_id();
		if ( null === $seller_id ) {
			return __( 'Не удалось подтвердить, к какому кабинету относятся эти учётные данные.', 'woodev-plugin-framework' );
		}

		$owner = $this->store->seller_owner( $seller_id, null === $existing ? 0 : $existing->id() );
		if ( null !== $owner ) {
			return __( 'Этот кабинет уже подключён. Чтобы сменить ключи, откройте существующее подключение.', 'woodev-plugin-framework' );
		}

		$prior_seller = null === $existing ? null : $existing->setting( 'seller_id' );
		if ( null !== $prior_seller && $seller_id !== $prior_seller ) {
			return __( 'Эти учётные данные относятся к другому кабинету. Добавьте его отдельным подключением.', 'woodev-plugin-framework' );
		}

		return null;
	}

	/**
	 * Checks credentials for an adapter that opted in to authenticated seller identity.
	 *
	 * @param Account $probe Account with proposed credentials.
	 * @return Health_Result
	 */
	private function check_confirmed_credentials( Account $probe ): Health_Result {
		try {
			return $this->adapter->credential_health()->check( $probe );
		} catch ( \Throwable $e ) {
			// Unexpected adapter failures can include submitted secrets.
			return new Health_Result( Health_Result::UNREACHABLE );
		}
	}

	/**
	 * Redacts the authenticated check message before either storage or display.
	 *
	 * @param Account       $probe  Account with the tested credentials.
	 * @param Health_Result $result Check result.
	 * @return string
	 */
	private function safe_connection_message( Account $probe, Health_Result $result ): string {
		$secrets = $this->adapter->credential_fields()->secrets_of( $probe->credentials() );
		$message = $result->message();
		foreach ( $secrets as $secret ) {
			// The shared redactor ignores short literals to avoid corrupting unrelated text.
			if ( '' !== $secret && strlen( $secret ) < 4 && false !== strpos( $message, $secret ) ) {
				return '';
			}
		}

		return Report_Redactor::redact_text( $message, array_keys( $secrets ), array_values( $secrets ) );
	}

	/**
	 * Checks a proposed connection. Writes health only for the exact saved credentials.
	 *
	 * @param Account       $probe    Account with the tested credentials.
	 * @param Health_Result $result   Check result.
	 * @param Account|null  $existing Existing connection.
	 * @return \Woodev_Connection_Result
	 */
	private function test_confirmed_connection( Account $probe, Health_Result $result, ?Account $existing ): \Woodev_Connection_Result {
		$message = $this->safe_connection_message( $probe, $result );
		$safe    = new Health_Result( $result->status(), $message, $result->expires_at(), $result->extra(), $result->seller_id() );
		if ( $result->is_ok() ) {
			$error = $this->seller_identity_error( $existing, $result );
			if ( null !== $error ) {
				return \Woodev_Connection_Result::failure( $error );
			}
		}

		if ( null !== $existing && $this->store->holds_credentials( $existing->id(), $probe->credentials() ) ) {
			$id = $existing->id();
			if ( $result->is_ok() && ! $existing->setting( 'seller_confirmed' ) ) {
				// Backfill an older row only when the check used its saved credentials.
				if ( null === $this->store->save_confirmed_connection( $probe, $safe, $existing ) ) {
					return \Woodev_Connection_Result::failure( $this->confirmed_save_error( $existing, $result )->get_error_message() );
				}
			} else {
				$this->store->set_health_for_credentials( $id, $probe->credentials(), $safe );
			}

			if ( $result->is_ok() ) {
				$probe = $this->check_parts( $probe );
				$this->announce_connected( $id );
			}
			$this->refresh( $id );
		}

		return $result->is_ok()
			? $this->status->connected( $probe, $message )
			: \Woodev_Connection_Result::failure( '' !== $message ? $message : __( 'Проверка подключения не прошла.', 'woodev-plugin-framework' ) );
	}

	/**
	 * Rechecks seller ownership after a refused write to distinguish a concurrent claim from a storage failure.
	 *
	 * @param Account|null  $existing Existing connection.
	 * @param Health_Result $result   Successful check.
	 * @return \WP_Error
	 */
	private function confirmed_save_error( ?Account $existing, Health_Result $result ): \WP_Error {
		if ( null !== $existing ) {
			$existing = $this->store->get( $existing->id() );
			if ( null === $existing ) {
				return new \WP_Error( 'woodev_settings_connection_save', __( 'Аккаунт не найден.', 'woodev-plugin-framework' ), [ 'status' => 404 ] );
			}
		}

		$error = $this->seller_identity_error( $existing, $result );

		return null !== $error
			? new \WP_Error( 'woodev_settings_seller_identity', $error, [ 'status' => 409 ] )
			: new \WP_Error( 'woodev_settings_connection_save', __( 'Не удалось сохранить подключение. Обновите страницу и попробуйте ещё раз.', 'woodev-plugin-framework' ), [ 'status' => 500 ] );
	}

	/**
	 * Announces a connection after its credential check has been persisted.
	 *
	 * @param int $id Saved account id.
	 * @return void
	 */
	private function announce_connected( int $id ): void {
		if ( null !== $this->on_connected ) {
			call_user_func( $this->on_connected, $id );
		}
		do_action( $this->account_connected_hook, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Built by Job_Names.
	}

	/**
	 * Drops no-op credential edits so that masked fields do not need validation or a live check.
	 *
	 * @since 2.1.56
	 *
	 * @param array<string,mixed> $values Submitted settings.
	 * @return array<string,mixed> Settings that still need processing.
	 */
	public function without_unchanged_confirmed_credentials( array $values ): array {
		if ( ! $this->adapter->supports( Capability::CONFIRMED_SELLER_ID ) ) {
			return $values;
		}

		$fields = $this->credential_field_names();
		foreach ( $values as $setting_id => $value ) {
			$parsed = $this->parse( $setting_id );
			if ( null === $parsed || self::NEW_KEY === $parsed['key'] || ! in_array( $parsed['field'], $fields, true ) ) {
				continue;
			}

			$existing = $this->accounts()[ (int) $parsed['key'] ] ?? null;
			if ( null !== $existing && true === $existing->setting( 'seller_confirmed' ) && $this->is_unchanged( $existing, $parsed['field'], $value ) ) {
				unset( $values[ $setting_id ] );
			}
		}

		return $values;
	}

	/**
	 * Handles a submitted credential set as a unit for marketplaces that require confirmed seller identity.
	 *
	 * @since 2.1.56
	 *
	 * @param array<string,mixed> $values Validated submitted values.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function save_coupled_values( array $values ) {
		if ( ! $this->adapter->supports( Capability::CONFIRMED_SELLER_ID ) ) {
			return $values;
		}

		$key         = null;
		$credentials = [];
		$remaining   = $this->without_unchanged_confirmed_credentials( $values );
		$fields      = $this->credential_field_names();
		foreach ( $remaining as $setting_id => $value ) {
			$parsed = $this->parse( $setting_id );
			if ( null === $parsed || ! in_array( $parsed['field'], $fields, true ) ) {
				continue;
			}

			if ( null !== $key && $key !== $parsed['key'] ) {
				return new \WP_Error( 'woodev_settings_connection_save', __( 'Сохраняйте учётные данные одного кабинета за раз.', 'woodev-plugin-framework' ), [ 'status' => 400 ] );
			}
			$key = $parsed['key'];
			$credentials[ $setting_id ] = $value;
		}

		if ( null === $key ) {
			return $remaining;
		}

		$id = $this->save_confirmed_block( $key, $values );
		if ( $id instanceof \WP_Error ) {
			return $id;
		}

		// An insert includes its label, description and enabled switch as well as credentials.
		if ( self::NEW_KEY === $key ) {
			foreach ( [ 'name', self::DESCRIPTION, 'enabled' ] as $field ) {
				unset( $remaining[ self::setting_id( $key, $field ) ] );
			}
		}

		return array_diff_key( $remaining, $credentials );
	}

	/**
	 * Authenticates the complete connection before writing the seller and credentials.
	 *
	 * @param string              $key    Account block key.
	 * @param array<string,mixed> $values Submitted settings.
	 * @return int|\WP_Error
	 */
	private function save_confirmed_block( string $key, array $values ) {
		$is_new   = self::NEW_KEY === $key;
		$existing = $is_new ? null : $this->store->get( (int) $key );
		if ( ! $is_new && null === $existing ) {
			return new \WP_Error( 'woodev_settings_connection_save', __( 'Аккаунт не найден.', 'woodev-plugin-framework' ), [ 'status' => 404 ] );
		}

		$probe = $this->connection_probe( $key, $values, $existing );
		if ( $probe instanceof \Woodev_Connection_Result ) {
			return new \WP_Error( 'woodev_settings_credentials', $probe->get_message(), [ 'status' => 400 ] );
		}

		$result  = $this->check_confirmed_credentials( $probe );
		$message = $this->safe_connection_message( $probe, $result );
		if ( ! $result->is_ok() ) {
			return new \WP_Error( 'woodev_settings_credentials', '' !== $message ? $message : __( 'Проверка подключения не прошла.', 'woodev-plugin-framework' ), [ 'status' => 400 ] );
		}

		$error = $this->seller_identity_error( $existing, $result );
		if ( null !== $error ) {
			return new \WP_Error( 'woodev_settings_seller_identity', $error, [ 'status' => 409 ] );
		}

		if ( $is_new ) {
			$settings = [ Effective_Settings::OVERRIDES_KEY => Effective_Settings::default_overrides() ];
			$note     = self::clean_description( $values[ self::setting_id( $key, self::DESCRIPTION ) ] ?? '' );
			if ( '' !== $note ) {
				$settings[ self::DESCRIPTION ] = $note;
			}

			$probe = new Account( 0, $probe->adapter_id(), $probe->name(), $probe->is_enabled(), $probe->credentials(), null, $settings );
		}

		$safe = new Health_Result( $result->status(), $message, $result->expires_at(), $result->extra(), $result->seller_id() );
		$id   = $this->store->save_confirmed_connection( $probe, $safe, $existing );

		if ( null === $id ) {
			return $this->confirmed_save_error( $existing, $result );
		}

		$saved = $this->store->get( $id );
		if ( null !== $saved ) {
			$this->check_parts( $saved );
		}
		$this->refresh( $id );
		$this->announce_saved( $id );
		$this->announce_connected( $id );

		return $id;
	}

	/**
	 * Asks the marketplace about the parts of the account's access after a connection that passed. A question that failed, said
	 * nothing or is held back does not undo the passed check: the stored states stay and the daily job asks again.
	 *
	 * @param Account $probe The account as tested.
	 * @return Account The stored account with the answers when they could be stored, else the tested one — with the stored states
	 *                 when it was tested with the stored credentials.
	 */
	private function check_parts( Account $probe ): Account {
		$tested = $this->with_stored_parts( $probe );

		try {
			if ( [] === ( new Part_Check( $this->store, $this->adapter ) )->run( $tested ) ) {
				return $tested;
			}
		} catch ( \Throwable $e ) {
			return $tested;
		}

		return $this->store->get( $probe->id() ) ?? $tested;
	}

	/**
	 * Completes the tested account with what is stored about it. The part states describe one set of credentials, so another set
	 * gets none of them.
	 *
	 * @param Account $probe The account as tested.
	 * @return Account
	 */
	private function with_stored_parts( Account $probe ): Account {
		$stored = $this->store->get( $probe->id() );

		if ( null === $stored ) {
			return $probe;
		}

		$states = $this->store->holds_credentials( $probe->id(), $probe->credentials() ) ? $stored->part_states() : [];

		return new Account( $probe->id(), $probe->adapter_id(), $probe->name(), $probe->is_enabled(), $probe->credentials(), $stored->expires_at(), $stored->settings(), $states );
	}

	/**
	 * Returns the stored connection status of `$section_id` without making remote HTTP calls.
	 *
	 * @since 2.1.2
	 *
	 * @param string $section_id Connection section id.
	 * @return \Woodev_Connection_Result|null
	 */
	public function connection_status( string $section_id ): ?\Woodev_Connection_Result {
		$key = $this->account_key_of( $section_id );

		if ( null === $key || self::NEW_KEY === $key ) {
			return $this->status->empty_block();
		}

		$account = $this->store->get( (int) $key );

		return null === $account ? $this->status->empty_block() : $this->status->for_account( $account );
	}

	/**
	 * Loads and memoizes saved accounts of this adapter, recording an `auth_failed` health when salts rotated.
	 *
	 * @return array<int,Account>
	 */
	private function accounts(): array {
		if ( null !== $this->accounts ) {
			return $this->accounts;
		}

		$this->accounts = [];

		foreach ( $this->store->all( $this->adapter->id(), false ) as $account ) {
			$this->record_unreadable_secrets( $account );
			$this->accounts[ $account->id() ] = $account;
		}

		return $this->accounts;
	}

	/**
	 * The resolver of the values in force for this adapter's accounts.
	 *
	 * @return Effective_Settings
	 */
	private function resolver(): Effective_Settings {
		return Effective_Settings::for_adapter( $this->adapter->id() );
	}

	/**
	 * Records a fenced `auth_failed` health when stored secrets fail decryption (after WordPress salt rotation).
	 *
	 * @param Account $account Account.
	 * @return void
	 */
	private function record_unreadable_secrets( Account $account ): void {
		$credentials = $account->credentials();
		if ( empty( $credentials[ Wpdb_Account_Store::CREDENTIAL_UNREADABLE ] ) ) {
			return;
		}

		$message = $this->adapter->settings_descriptor()->unreadable_secrets_message();
		$current = $this->store->health( $account->id() );

		if ( null !== $current && Health_Result::AUTH_FAILED === $current->status() && $message === $current->message() ) {
			return;
		}

		$ciphertext = (string) ( $credentials[ Wpdb_Account_Store::CREDENTIAL_UNREADABLE_ENC ] ?? '' );
		if ( '' === $ciphertext ) {
			return;
		}

		$this->store->set_health_for_ciphertext(
			$account->id(),
			$ciphertext,
			new Health_Result( Health_Result::AUTH_FAILED, $message, $account->expires_at() )
		);
	}

	/**
	 * Registers the connection fields (`name`, adapter `identifier`, adapter `secrets`, `enabled`) for `$key`.
	 *
	 * The credentials (identifier and secrets) are required settings, for a saved account and for the add form alike: the screen
	 * draws the required marker, gates «Проверить подключение» on them and names an empty one in the hint. A saved secret still
	 * counts as filled (its masked input is empty), and a blank add form saves nothing because only edited fields are submitted.
	 *
	 * @param Settings_Handler $handler Handler.
	 * @param string           $key     Account id or `new`.
	 * @return void
	 */
	private function register_connection_fields( Settings_Handler $handler, string $key ): void {
		$descriptor = $this->adapter->settings_descriptor();
		$fields     = $this->adapter->credential_fields();
		$id_field   = $fields->identifier();
		$id_spec    = $descriptor->field_spec( $id_field );

		Field_Kit::add(
			$handler,
			self::setting_id( $key, 'name' ),
			\Woodev_Setting::TYPE_STRING,
			[
				'name'    => __( 'Название', 'woodev-plugin-framework' ),
				'default' => '',
			],
			\Woodev_Control::TYPE_TEXT,
			[
				'tooltip'     => __( 'Произвольная подпись кабинета в админке, чтобы различать несколько аккаунтов.', 'woodev-plugin-framework' ),
				'placeholder' => __( 'Основной магазин', 'woodev-plugin-framework' ),
			]
		);

		Field_Kit::add(
			$handler,
			self::setting_id( $key, self::DESCRIPTION ),
			\Woodev_Setting::TYPE_STRING,
			[
				'name'    => __( 'Описание', 'woodev-plugin-framework' ),
				'default' => '',
			],
			\Woodev_Control::TYPE_TEXT,
			[
				'tooltip'     => null === Listing_Noun::for_descriptor( $this->adapter->settings_descriptor() )
					? __( 'Необязательно. Короткая заметка, которая видна на карточке аккаунта и помогает отличить его от других.', 'woodev-plugin-framework' )
					: __( 'Необязательно. Короткая заметка рядом с названием аккаунта помогает отличить его от других.', 'woodev-plugin-framework' ),
				'placeholder' => __( 'Например, одежда и обувь', 'woodev-plugin-framework' ),
			]
		);

		// A derived identifier (WF5) is not asked for: the form shows the secrets only.
		if ( ! $fields->derives_identifier() ) {
			Field_Kit::add(
				$handler,
				self::setting_id( $key, $id_field ),
				\Woodev_Setting::TYPE_STRING,
				[
					'name'     => $id_spec->label(),
					'default'  => '',
					'required' => true,
				],
				\Woodev_Control::TYPE_TEXT,
				array_filter(
					[
						'tooltip'     => $id_spec->tooltip(),
						'placeholder' => $id_spec->placeholder(),
					],
					'strlen'
				)
			);
		}

		foreach ( $fields->secrets() as $secret_field ) {
			$secret_spec = $descriptor->field_spec( $secret_field );
			Field_Kit::add(
				$handler,
				self::setting_id( $key, $secret_field ),
				\Woodev_Setting::TYPE_STRING,
				[
					'name'      => $secret_spec->label(),
					'default'   => '',
					'sensitive' => true,
					'required'  => true,
				],
				\Woodev_Control::TYPE_PASSWORD,
				array_filter(
					[
						'tooltip'     => $secret_spec->tooltip(),
						'placeholder' => $secret_spec->placeholder(),
					],
					'strlen'
				)
			);
		}

		Field_Kit::add_toggle(
			$handler,
			self::setting_id( $key, 'enabled' ),
			__( 'Аккаунт включён', 'woodev-plugin-framework' ),
			true,
			__( 'Выключенный аккаунт не отправляет изменения и не принимает новые заказы.', 'woodev-plugin-framework' )
		);
	}

	private function register_feed_fields( Settings_Handler $handler, string $key ): void {
		Field_Kit::add_toggle(
			$handler,
			self::setting_id( $key, Feed_Lifecycle::AUTO_ADD ),
			__( 'Добавлять в файл новые товары сопоставленных категорий', 'woodev-plugin-framework' ),
			false,
			__( 'Новые товары публикуются автоматически. За публикацию может взиматься плата по вашему тарифу.', 'woodev-plugin-framework' )
		);

		$options = [];
		foreach ( Shop_Categories::all() as $category ) {
			$options[] = Field_Kit::option( (string) $category['id'], html_entity_decode( $category['label'], ENT_QUOTES, 'UTF-8' ) );
		}

		Field_Kit::add(
			$handler,
			self::setting_id( $key, Feed_Lifecycle::EXCLUDED_CATEGORIES ),
			\Woodev_Setting::TYPE_STRING,
			[
				'name'     => __( 'Исключённые категории', 'woodev-plugin-framework' ),
				'default'  => [],
				'options'  => $options,
				'is_multi' => true,
			],
			\Woodev_Control::TYPE_MULTISELECT,
			[
				'options' => $options,
				'tooltip' => __( 'Если хотя бы одна категория товара исключена, товар не выгружается. Ранее выгруженные товары убираются из файла и возвращаются после снятия исключения.', 'woodev-plugin-framework' ),
			]
		);
	}

	private function register_parameter_fields( Settings_Handler $handler, string $key, int $account_id ): void {
		foreach ( $this->catalog_values->account_fields() as $field ) {
			Extension_Defaults::register_field( $handler, self::setting_id( $key, self::CATALOG_VALUE_PREFIX . $field->id() ), $field );
		}

		$marketplace = $this->adapter->settings_descriptor()->marketplace_name();
		$id_for      = static function ( string $field ) use ( $key ): string {
			return self::setting_id( $key, $field );
		};

		if ( $this->model()->has_warehouses() ) {
			$this->register_warehouse_fields( $handler, $key, $account_id );
		}

		Field_Kit::add_select(
			$handler,
			self::setting_id( $key, 'stock_mode' ),
			__( 'Остатки', 'woodev-plugin-framework' ),
			$this->stock_mode_options( $marketplace ),
			__( 'Где ведётся учёт остатков.', 'woodev-plugin-framework' )
		);

		if ( $this->model()->sends_unmanaged() ) {
			$this->register_unmanaged_field( $handler, $key );
		}

		$price_options = $this->price_direction_options( $marketplace );
		if ( [] !== $price_options ) {
			Field_Kit::add_select(
				$handler,
				self::setting_id( $key, 'price_direction' ),
				__( 'Цены', 'woodev-plugin-framework' ),
				$price_options,
				$this->price_direction_tooltip( $marketplace )
			);
			$this->register_override_switch( $handler, $key, self::OVERRIDE_PRICES, __( 'Правило для этого аккаунта', 'woodev-plugin-framework' ) );
			Shared_Fields::register_price_rule( $handler, $id_for, $this->adapter, $this->shown_when_own( $key, self::OVERRIDE_PRICES ) );
		}

		if ( [] !== Shared_Fields::exchange_field_names( $this->adapter ) ) {
			$this->register_override_switch( $handler, $key, self::OVERRIDE_EXCHANGE, __( 'Правило для этого аккаунта', 'woodev-plugin-framework' ) );
			Shared_Fields::register_exchange( $handler, $id_for, $this->adapter, $this->shown_when_own( $key, self::OVERRIDE_EXCHANGE ) );
		}

		if ( $this->has_order_status_field() ) {
			Field_Kit::add_select(
				$handler,
				self::setting_id( $key, Order_Status_Options::FIELD ),
				__( 'Статус нового заказа', 'woodev-plugin-framework' ),
				Order_Status_Options::choices(),
				sprintf(
					/* translators: 1: marketplace name, 2: «with a posting», preposition included: «с отправлением». */
					__( 'В каком статусе WooCommerce создаётся заказ, пришедший с %1$s. Дальше статус меняется вместе %2$s.', 'woodev-plugin-framework' ),
					$marketplace,
					Posting_Noun::for_descriptor( $this->adapter->settings_descriptor() )->with_one()
				)
			);
		}
	}

	/**
	 * Registers the account's warehouse selects.
	 *
	 * @param Settings_Handler $handler    Handler.
	 * @param string           $key        Account id string.
	 * @param int              $account_id Account id.
	 * @return void
	 */
	private function register_warehouse_fields( Settings_Handler $handler, string $key, int $account_id ): void {
		$marketplace = $this->adapter->settings_descriptor()->marketplace_name();

		Field_Kit::add_select(
			$handler,
			self::setting_id( $key, 'warehouse_id' ),
			__( 'Склад по умолчанию', 'woodev-plugin-framework' ),
			$this->warehouse_options( $account_id ),
			sprintf(
				/* translators: %s: marketplace name. */
				__( 'Склад кабинета %s, на который уходят остатки с сайта. Список складов подгружается после проверки подключения.', 'woodev-plugin-framework' ),
				$marketplace
			)
		);

		if ( $this->adapter->supports( Capability::OVERSIZE_WAREHOUSE ) ) {
			Field_Kit::add_select(
				$handler,
				self::setting_id( $key, 'oversize_warehouse_id' ),
				__( 'Склад для крупногабаритных товаров', 'woodev-plugin-framework' ),
				$this->warehouse_options( $account_id, 'oversize_warehouse_id' ),
				sprintf(
					/* translators: %s: marketplace name. */
					__( 'Склад кабинета %s для крупногабаритных товаров без своего склада. Если не выбран, у такого товара остатки не отправляются: подставлять обычный склад нельзя.', 'woodev-plugin-framework' ),
					$marketplace
				)
			);
		}
	}

	/**
	 * Registers the number an account sends for a product without stock management, shown while the shop's stock goes out.
	 *
	 * @param Settings_Handler $handler Handler.
	 * @param string           $key     Account id string.
	 * @return void
	 */
	private function register_unmanaged_field( Settings_Handler $handler, string $key ): void {
		Field_Kit::add(
			$handler,
			self::setting_id( $key, Stock_Model::UNMANAGED_SETTING ),
			\Woodev_Setting::TYPE_INTEGER,
			[
				'name'    => __( 'Количество для товаров без учёта остатков', 'woodev-plugin-framework' ),
				'default' => 0,
				'show_if' => [
					'setting'  => self::setting_id( $key, 'stock_mode' ),
					'operator' => '=',
					'value'    => Wpdb_Account_Store::STOCK_SITE,
				],
			],
			\Woodev_Control::TYPE_NUMBER,
			[
				'min'     => 0,
				'tooltip' => sprintf(
					/* translators: %s: marketplace name. */
					__( 'Сколько штук отправлять на %s для товара в наличии, у которого на сайте не ведётся учёт остатков. Если товара нет в наличии, отправляется 0.', 'woodev-plugin-framework' ),
					$this->adapter->settings_descriptor()->marketplace_name()
				),
			]
		);
	}

	/**
	 * How the marketplace holds stock.
	 *
	 * @return Stock_Model
	 */
	private function model(): Stock_Model {
		return Stock_Model::of( $this->adapter );
	}

	/**
	 * The ids of an account's stock fields, in the order of the card.
	 *
	 * @param string $key Account id string.
	 * @return string[]
	 */
	private function stock_field_ids( string $key ): array {
		$fields = [];

		if ( $this->model()->has_warehouses() ) {
			$fields[] = 'warehouse_id';

			if ( $this->adapter->supports( Capability::OVERSIZE_WAREHOUSE ) ) {
				$fields[] = 'oversize_warehouse_id';
			}
		}

		$fields[] = 'stock_mode';

		if ( $this->model()->sends_unmanaged() ) {
			$fields[] = Stock_Model::UNMANAGED_SETTING;
		}

		return $this->ids_of( $key, $fields );
	}

	/**
	 * Tells whether the account blocks offer «Статус нового заказа»: only an adapter that brings orders has one to choose.
	 *
	 * @return bool
	 */
	private function has_order_status_field(): bool {
		return null !== $this->adapter->posting_handler();
	}

	/**
	 * Registers the «как в Общих / свои» switch of one group for an account.
	 *
	 * @param Settings_Handler $handler Handler.
	 * @param string           $key     Account id string.
	 * @param string           $field   `override_prices` or `override_exchange`.
	 * @param string           $label   Label.
	 * @return void
	 */
	private function register_override_switch( Settings_Handler $handler, string $key, string $field, string $label ): void {
		Field_Kit::add_select(
			$handler,
			self::setting_id( $key, $field ),
			$label,
			[
				Field_Kit::option( self::SOURCE_DEFAULTS, __( 'Как на вкладке «Значения по умолчанию»', 'woodev-plugin-framework' ) ),
				Field_Kit::option( self::SOURCE_OWN, __( 'Свои значения для этого аккаунта', 'woodev-plugin-framework' ) ),
			],
			__( 'Значения берутся с вкладки «Значения по умолчанию» или задаются для этого аккаунта отдельно.', 'woodev-plugin-framework' )
		);
	}

	/**
	 * Setting args that show a field only while the account's switch says «свои».
	 *
	 * @param string $key   Account id string.
	 * @param string $field `override_prices` or `override_exchange`.
	 * @return array<string,mixed>
	 */
	private function shown_when_own( string $key, string $field ): array {
		return [
			'show_if' => [
				'setting'  => self::setting_id( $key, $field ),
				'operator' => '=',
				'value'    => self::SOURCE_OWN,
			],
		];
	}

	/**
	 * Builds the connection `Settings_Section` card for `$key`.
	 *
	 * @param string $key   Account id or `new`.
	 * @param string $title Section title.
	 * @return Settings_Section
	 */
	private function connection_section( string $key, string $title ): Settings_Section {
		$descriptor = $this->adapter->settings_descriptor();
		$field_ids  = [ self::setting_id( $key, 'name' ), self::setting_id( $key, self::DESCRIPTION ) ];

		foreach ( $this->credential_field_names() as $cred_field ) {
			$field_ids[] = self::setting_id( $key, $cred_field );
		}

		$field_ids[] = self::setting_id( $key, 'enabled' );

		$help        = trim( $descriptor->credentials_help() );
		$link        = $this->cabinet_url();
		$open        = '' !== $link
			? '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Открыть личный кабинет', 'woodev-plugin-framework' ) . '</a>'
			: '';
		$description = '' !== $help || '' !== $open ? '<p>' . trim( esc_html( $help ) . ' ' . $open ) . '</p>' : '';

		return Settings_Section::create_connection(
			self::connection_section_id( $key ),
			$title,
			$field_ids,
			__( 'Проверить подключение', 'woodev-plugin-framework' ),
			$description
		);
	}

	private function parameters_section( Account $account ): ?Settings_Section {
		$key       = (string) $account->id();
		$stock_ids = $this->stock_field_ids( $key );
		$title     = $this->model()->has_warehouses() ? __( 'Остатки и склад', 'woodev-plugin-framework' ) : __( 'Остатки', 'woodev-plugin-framework' );

		$all_ids  = $stock_ids;
		$groups   = [ Settings_Group::create( 'stock_' . $key, $title )->with_fields( $stock_ids ) ];
		$has_push = null !== $this->adapter->price_pusher();

		$switch_ids = Part_Fields::switch_ids( $key, $account );
		if ( [] !== $switch_ids ) {
			$all_ids = array_merge( $all_ids, $switch_ids );
			array_unshift( $groups, Settings_Group::create( 'access_' . $key, __( 'Доступ', 'woodev-plugin-framework' ) )->with_fields( $switch_ids ) );
		}

		if ( [] !== $this->price_direction_options( '' ) ) {
			$price_ids = array_merge(
				[ self::setting_id( $key, 'price_direction' ), self::setting_id( $key, self::OVERRIDE_PRICES ) ],
				$this->ids_of( $key, Shared_Fields::price_rule_field_names( $this->adapter ) )
			);

			$all_ids  = array_merge( $all_ids, $price_ids );
			$prices = Settings_Group::create( 'prices_' . $key, __( 'Цены и наценка', 'woodev-plugin-framework' ) )->with_fields( $price_ids );

			// The worked example closes the price card, under the rule it explains (it used to head the whole tab).
			$groups[] = $has_push ? $prices->with_footnote( $this->price_example_html( $account ) ) : $prices;
		}

		$exchange_names = Shared_Fields::exchange_field_names( $this->adapter );
		if ( [] !== $exchange_names ) {
			$exchange_ids = array_merge( [ self::setting_id( $key, self::OVERRIDE_EXCHANGE ) ], $this->ids_of( $key, $exchange_names ) );

			$all_ids  = array_merge( $all_ids, $exchange_ids );
			$groups[] = Settings_Group::create( 'exchange_' . $key, Shared_Fields::exchange_title( $this->adapter->settings_descriptor() ) )->with_fields( $exchange_ids );
		}

		if ( $this->has_order_status_field() ) {
			$status_ids = [ self::setting_id( $key, Order_Status_Options::FIELD ) ];

			$all_ids  = array_merge( $all_ids, $status_ids );
			$groups[] = Settings_Group::create( 'order_status_' . $key, __( 'Новые заказы', 'woodev-plugin-framework' ) )->with_fields( $status_ids );
		}

		$catalog_ids = [];
		foreach ( $this->catalog_values->account_fields() as $field ) {
			$catalog_ids[] = self::setting_id( $key, self::CATALOG_VALUE_PREFIX . $field->id() );
		}

		if ( [] !== $catalog_ids ) {
			$all_ids  = array_merge( $all_ids, $catalog_ids );
			$groups[] = Settings_Group::create( 'catalog_values_' . $key, __( 'Значения полей товаров', 'woodev-plugin-framework' ) )->with_fields( $catalog_ids );
		}

		if ( $this->adapter instanceof Feed_Document ) {
			$feed_ids = $this->ids_of( $key, [ Feed_Lifecycle::AUTO_ADD, Feed_Lifecycle::EXCLUDED_CATEGORIES ] );
			$all_ids  = array_merge( $all_ids, $feed_ids );
			$groups[] = Settings_Group::create( 'feed_' . $key, __( 'Файл товаров', 'woodev-plugin-framework' ) )
				->with_fields( $feed_ids )
				->with_notice( Feed_Publication::settings_warning( $this->account_saved_hook, $account->id() ) );
		}

		return Settings_Section::create(
			self::params_section_id( $account->id() ),
			$this->account_title( $account ),
			$all_ids
		)->with_groups( $groups )->account_tab();
	}

	/**
	 * Setting ids of some of an account's fields.
	 *
	 * @param string   $key    Account id string.
	 * @param string[] $fields Field names.
	 * @return string[]
	 */
	private function ids_of( string $key, array $fields ): array {
		return array_map(
			static function ( string $field ) use ( $key ): string {
				return self::setting_id( $key, $field );
			},
			$fields
		);
	}

	/**
	 * What the «Подключение» tab draws for a saved account: its title, identifier, switch and «Удалить».
	 *
	 * «Удалить» is offered for every account, switched on or off: the deletion dialog says that an enabled account is switched off
	 * first. `delete_url` is the deletion route the screen asks for the preview and posts the confirmation to; `deletion` is the
	 * state of a deletion already under way (`running` / `failed`), so a reloaded screen goes on showing it.
	 *
	 * @param Account $account Account.
	 * @return array<string,mixed>
	 */
	private function card_of( Account $account ): array {
		$id_field = $this->adapter->credential_fields()->identifier();
		$spec     = $this->adapter->settings_descriptor()->field_spec( $id_field );
		$card     = [
			'new'              => false,
			'title'            => $this->account_title( $account ),
			'description'      => self::description_of( $account ),
			'identifier_label' => $spec->label(),
			'identifier'       => (string) ( $account->credentials()[ $id_field ] ?? '' ),
			'enabled'          => $account->is_enabled(),
			'enabled_field'    => self::setting_id( (string) $account->id(), 'enabled' ),
			'delete_hint'      => null === $this->deletion ? __( 'Удаление аккаунта недоступно.', 'woodev-plugin-framework' ) : '',
		];

		if ( null === $this->deletion ) {
			return $card;
		}

		$state = $this->deletion->get( $account->id() );

		return $card + [
			'delete_url' => rest_url( \Woodev_REST_V1_Registrar::ROUTE_NAMESPACE . Account_Deletion_Controller::path( $this->plugin_id, $account->id() ) ),
			'deletion'   => null === $state ? '' : (string) $state['state'],
		];
	}

	/**
	 * Tells whether an account's data is being deleted now.
	 *
	 * @param int $id Account id.
	 * @return bool
	 */
	private function is_being_deleted( int $id ): bool {
		$state = null === $this->deletion ? null : $this->deletion->get( $id );

		return null !== $state && Account_Deletion_Progress::RUNNING === $state['state'];
	}

	private function price_example_html( Account $account ): string {
		$currency = trim( (string) $account->setting( 'currency', '' ) );
		$currency = '' !== $currency ? $currency : 'RUB';

		$has_min_price = ! $this->adapter->supports( Capability::NO_MIN_PRICE );

		try {
			$rule = Price_Rule::from_array(
				array_merge(
					self::default_price_rule_array(),
					Export_Price_Policy::normalised( $this->resolver()->price_rule( $account ), $has_min_price )
				)
			);
			$pair = Price_Calculator::calculate(
				Money::from_string( '1000', $currency ),
				Money::from_string( '1200', $currency ),
				$rule,
				$this->adapter->supports( Capability::CEIL_PRICE_TO_UNIT )
			);
		} catch ( \Throwable $e ) {
			return '';
		}

		$parts = [
			sprintf(
				/* translators: %s: calculated marketplace price, formatted. */
				__( 'цена %s', 'woodev-plugin-framework' ),
				self::format_money( $pair->price() )
			),
		];

		if ( null !== $pair->old_price() ) {
			$parts[] = sprintf(
				/* translators: %s: calculated old price, formatted. */
				__( 'старая цена %s', 'woodev-plugin-framework' ),
				self::format_money( $pair->old_price() )
			);
		}

		if ( null !== $pair->min_price() && ! $this->adapter->supports( Capability::NO_MIN_PRICE ) ) {
			$parts[] = sprintf(
				/* translators: %s: calculated minimum price, formatted. */
				__( 'минимальная цена %s', 'woodev-plugin-framework' ),
				self::format_money( $pair->min_price() )
			);
		}

		$summary = sprintf(
			/* translators: 1: price on the site, formatted, 2: regular price on the site, formatted, 3: marketplace name, 4: comma-separated calculated prices. */
			__( 'Например: на сайте товар за %1$s (было %2$s) → на %3$s %4$s.', 'woodev-plugin-framework' ),
			self::format_money( Money::from_string( '1000', $currency ) ),
			self::format_money( Money::from_string( '1200', $currency ) ),
			$this->adapter->settings_descriptor()->marketplace_name(),
			implode( ', ', $parts )
		);

		return '<p>' . esc_html( $summary ) . '</p>';
	}

	/**
	 * An amount as the shop writes prices («1 000 ₽»): WooCommerce's own formatting, as plain text, with no decimals when the amount is whole.
	 *
	 * @param Money $money Amount.
	 * @return string
	 */
	private static function format_money( Money $money ): string {
		$amount = (float) $money->to_string();

		return html_entity_decode(
			wp_strip_all_tags(
				(string) wc_price(
					$amount,
					[
						'currency' => $money->currency(),
						'decimals' => floor( $amount ) === $amount ? 0 : 2,
					]
				)
			),
			ENT_QUOTES,
			'UTF-8'
		);
	}

	/**
	 * Reads one field from a loaded `Account`: for the price rule and the exchange switches the value **in force**, so an account that
	 * follows «Общие» shows (and compares an edit against) the defaults, not the values it kept from before.
	 *
	 * @param Account $account Account.
	 * @param string  $field   Field name.
	 * @return mixed
	 */
	private function value_of( Account $account, string $field ) {
		$cred_fields = $this->adapter->credential_fields();

		if ( $field === $cred_fields->identifier() || in_array( $field, $cred_fields->secrets(), true ) ) {
			return (string) ( $account->credentials()[ $field ] ?? '' );
		}

		if ( null !== Part_Fields::part_of_switch( $field ) ) {
			return ! empty( $account->setting( $field ) );
		}

		switch ( $field ) {
			case Feed_Lifecycle::AUTO_ADD:
				return true === $account->setting( $field, false );
			case Feed_Lifecycle::EXCLUDED_CATEGORIES:
				$ids = array_map( 'intval', (array) $account->setting( $field, [] ) );
				return array_values( array_map( 'strval', array_filter( $ids, [ Shop_Categories::class, 'exists' ] ) ) );
			case 'name':
				return $account->name();
			case self::DESCRIPTION:
				return self::description_of( $account );
			case 'enabled':
				return $account->is_enabled();
			case 'warehouse_id':
				$id = (int) $account->setting( 'warehouse_id', 0 );
				return $id > 0 ? (string) $id : '0';
			case 'oversize_warehouse_id':
				return (string) max( 0, (int) $account->setting( 'oversize_warehouse_id', 0 ) );
			case 'stock_mode':
				return (string) $account->setting( 'stock_mode', Wpdb_Account_Store::STOCK_SITE );
			case Stock_Model::UNMANAGED_SETTING:
				return $this->model()->unmanaged_number( $account );
			case 'price_direction':
				$default = null !== $this->adapter->price_pusher()
					? Wpdb_Account_Store::PRICE_TO_MARKETPLACE
					: Wpdb_Account_Store::PRICE_OFF;
				return (string) $account->setting( 'price_direction', $default );
			case self::OVERRIDE_PRICES:
			case self::OVERRIDE_EXCHANGE:
				return Effective_Settings::uses_own( $account->settings(), self::OVERRIDE_GROUPS[ $field ] ) ? self::SOURCE_OWN : self::SOURCE_DEFAULTS;
			case 'orders_enabled':
				return $this->resolver()->orders_enabled( $account );
			case 'import_enabled':
				return $this->resolver()->import_enabled( $account );
			case Effective_Settings::KEY_SYNC_ON_LINK:
				return $this->resolver()->sync_on_link( $account );
			case Order_Status_Options::FIELD:
				return $this->order_status_of( $account );
		}

		if ( isset( Shared_Fields::PRICE_RULE_FIELDS[ $field ] ) ) {
			$rule_key = Shared_Fields::PRICE_RULE_FIELDS[ $field ];
			$rule     = array_merge( self::default_price_rule_array(), $this->resolver()->price_rule( $account ) );

			return (string) ( $rule[ $rule_key ] ?? '' );
		}

		return '';
	}

	/**
	 * Default `Price_Rule::from_array()` map when an account has no stored `price_rule` yet.
	 *
	 * @return array<string,mixed>
	 */
	private static function default_price_rule_array(): array {
		return array_intersect_key( Effective_Settings::builtin_defaults(), array_flip( Effective_Settings::PRICE_KEYS ) );
	}

	/**
	 * Accumulates fields of the `new` block and inserts the account once identifier and all secrets are provided.
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Submitted value.
	 * @return void
	 */
	private function write_new_block( string $field, $value ): void {
		$this->pending[ $field ] = $value;

		if ( null !== $this->created_id ) {
			if ( $this->adapter->supports( Capability::CONFIRMED_SELLER_ID ) ) {
				$this->write_account( $this->created_id, $field, $value );
				return;
			}
			$this->persist_field( $this->created_id, $field, $value );
			$this->refresh( $this->created_id );
			return;
		}

		$credentials = [];

		foreach ( $this->credential_field_names() as $cred_field ) {
			$val = trim( (string) ( $this->pending[ $cred_field ] ?? '' ) );
			if ( '' === $val ) {
				return;
			}
			$credentials[ $cred_field ] = $val;
		}

		$fields = $this->adapter->credential_fields();
		if ( $fields->derives_identifier() ) {
			$credentials[ $fields->identifier() ] = $fields->derive_identifier( $credentials );
			if ( '' === $credentials[ $fields->identifier() ] ) {
				return;
			}
		}

		$name    = trim( (string) ( $this->pending['name'] ?? '' ) );
		$enabled = array_key_exists( 'enabled', $this->pending ) ? self::to_bool( $this->pending['enabled'] ) : true;

		$settings = [ Effective_Settings::OVERRIDES_KEY => Effective_Settings::default_overrides() ];
		$note     = self::clean_description( $this->pending[ self::DESCRIPTION ] ?? '' );

		if ( '' !== $note ) {
			$settings[ self::DESCRIPTION ] = $note;
		}

		if ( $this->adapter->supports( Capability::CONFIRMED_SELLER_ID ) ) {
			$values = [];
			foreach ( $this->pending as $pending_field => $pending_value ) {
				$values[ self::setting_id( self::NEW_KEY, $pending_field ) ] = $pending_value;
			}
			$id = $this->save_confirmed_block( self::NEW_KEY, $values );
			if ( $id instanceof \WP_Error ) {
				throw new \RuntimeException( $id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe connection message.
			}

			$this->created_id = $id;
			return;
		}

		$this->created_id = $this->store->save( new Account( 0, $this->adapter->id(), $name, $enabled, $credentials, null, $settings ) );
		$this->refresh( $this->created_id );
		$this->announce_saved( $this->created_id );
	}

	/**
	 * Tells the plugin that an account was created or changed in a way that decides whether it needs its recurring poll.
	 *
	 * @param int $id Account id.
	 * @return void
	 */
	private function announce_saved( int $id ): void {
		do_action( $this->account_saved_hook, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Built by Job_Names (`woodev_{plugin_id}_account_saved`).
	}

	/**
	 * Tells the plugin that an account sells from another warehouse now, so the stock of its cards has to be recorded again.
	 *
	 * @param int $id Account id.
	 * @return void
	 */
	private function announce_warehouse_changed( int $id ): void {
		do_action( $this->warehouse_changed_hook, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Built by Job_Names (`woodev_{plugin_id}_account_warehouse_changed`).
	}

	/**
	 * Persists a single changed field of an existing account.
	 *
	 * @param int    $id    Account id.
	 * @param string $field Field name.
	 * @param mixed  $value Submitted value.
	 * @return void
	 */
	private function write_account( int $id, string $field, $value ): void {
		$account = $this->accounts()[ $id ] ?? null;

		if ( null === $account ) {
			return;
		}

		if ( in_array( $field, [ Feed_Lifecycle::AUTO_ADD, Feed_Lifecycle::EXCLUDED_CATEGORIES ], true ) ) {
			$this->save_feed_setting( $account, $field, $value );
			return;
		}

		if ( $this->is_unchanged( $account, $field, $value ) ) {
			return;
		}

		if ( $this->adapter->supports( Capability::CONFIRMED_SELLER_ID ) && in_array( $field, $this->credential_field_names(), true ) ) {
			$result = $this->save_confirmed_block( (string) $id, [ self::setting_id( (string) $id, $field ) => $value ] );
			if ( $result instanceof \WP_Error ) {
				throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe connection message.
			}
			return;
		}

		$this->persist_field( $id, $field, $value );
		$this->refresh( $id );
	}

	private function save_feed_setting( Account $account, string $field, $value ): void {
		$part = $account->part_state( Account_Part::PUBLICATION );
		if ( null !== $part && Part_State::REFUSED === $part->state() ) {
			return;
		}

		$id = $account->id();
		if ( Feed_Lifecycle::AUTO_ADD === $field ) {
			$value = self::to_bool( $value );
		} elseif ( is_array( $value ) ) {
			$value = wp_parse_id_list( $value );
			sort( $value, SORT_NUMERIC );
		} else {
			return;
		}

		$changed = false;
		if ( ! $this->store->update_settings(
			$id,
			static function ( array $settings ) use ( $field, $value, &$changed ): array {
				$changed = ( $settings[ $field ] ?? ( is_bool( $value ) ? false : [] ) ) !== $value;
				if ( $changed ) {
					$settings[ $field ] = $value;
				}
				return $settings;
			}
		) ) {
			throw new \RuntimeException( 'The catalogue file setting could not be saved.' );
		}

		$this->refresh( $id );
		if ( $changed && Feed_Lifecycle::EXCLUDED_CATEGORIES === $field ) {
			$this->announce_saved( $id );
		}
	}

	/**
	 * Tells whether a submitted value equals what the account already holds (and treats empty masked secret inputs as unchanged).
	 *
	 * @param Account $account Account.
	 * @param string  $field   Field name.
	 * @param mixed   $value   Submitted value.
	 * @return bool
	 */
	private function is_unchanged( Account $account, string $field, $value ): bool {
		if ( in_array( $field, $this->adapter->credential_fields()->secrets(), true ) ) {
			$trimmed = trim( (string) $value );
			return '' === $trimmed || $trimmed === (string) $this->value_of( $account, $field );
		}

		if ( $this->is_boolean_field( $field ) ) {
			return self::to_bool( $value ) === (bool) $this->value_of( $account, $field );
		}

		return trim( (string) $value ) === (string) $this->value_of( $account, $field );
	}

	/**
	 * Dispatches one field write to the appropriate targeted `Wpdb_Account_Store` method.
	 *
	 * @param int    $id    Account id.
	 * @param string $field Field name.
	 * @param mixed  $value Submitted value.
	 * @return void
	 */
	private function persist_field( int $id, string $field, $value ): void {
		$cred_fields = $this->adapter->credential_fields();
		$text        = trim( (string) $value );

		if ( $field === $cred_fields->identifier() ) {
			if ( '' !== $text ) {
				$this->store->replace_identifier( $id, $text );
			}
			return;
		}

		if ( in_array( $field, $cred_fields->secrets(), true ) ) {
			if ( '' !== $text ) {
				$this->store->replace_secrets( $id, [ $field => $text ] );
				$this->rederive_identifier( $id );
			}
			return;
		}

		if ( isset( Shared_Fields::PRICE_RULE_FIELDS[ $field ] ) ) {
			$has_min_price = ! $this->adapter->supports( Capability::NO_MIN_PRICE );

			if ( ! $has_min_price && 'price_min_percent' === $field ) {
				return;
			}

			$rule_key = Shared_Fields::PRICE_RULE_FIELDS[ $field ];
			$defaults = self::default_price_rule_array();
			$updated  = $this->store->update_settings(
				$id,
				static function ( array $current ) use ( $rule_key, $text, $defaults, $has_min_price ): array {
					$stored            = isset( $current['price_rule'] ) && is_array( $current['price_rule'] ) ? $current['price_rule'] : [];
					$rule              = array_merge( $defaults, Export_Price_Policy::normalised( $stored, $has_min_price ) );
					$rule[ $rule_key ] = '' === $text && 'min_percent' === $rule_key ? null : $text;
					Price_Rule::from_array( $rule );
					$current['price_rule'] = $rule;

					return $current;
				}
			);

			if ( $updated ) {
				do_action( $this->price_rules_changed_hook, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Built by Job_Names (`woodev_{plugin_id}_account_price_rules_changed`).
			}
			return;
		}

		if ( null !== Part_Fields::part_of_switch( $field ) ) {
			$this->save_part_switch( $id, $field, self::to_bool( $value ) );
			return;
		}

		switch ( $field ) {
			case 'name':
				$this->store->update_fields( $id, [ 'name' => $text ] );
				return;
			case self::DESCRIPTION:
				$this->save_description( $id, $text );
				return;
			case 'enabled':
				// An account whose data is being deleted stays off: switching it on would put work back on a half-deleted account.
				if ( ! self::to_bool( $value ) || ! $this->is_being_deleted( $id ) ) {
					$this->store->set_enabled( $id, self::to_bool( $value ) );
					$this->announce_saved( $id );
				}
				return;
			case 'warehouse_id':
				$wh = (int) $text;
				$this->store->update_fields( $id, [ 'warehouse_id' => $wh > 0 ? $wh : null ] );
				$this->announce_warehouse_changed( $id );
				return;
			case 'oversize_warehouse_id':
				$this->save_oversize_warehouse( $id, (int) $text );
				$this->announce_warehouse_changed( $id );
				return;
			case 'stock_mode':
				if ( $this->accepts_stock_mode( $text ) ) {
					$this->store->update_fields( $id, [ 'stock_mode' => $text ] );
					$this->announce_saved( $id );
				}
				return;
			case Stock_Model::UNMANAGED_SETTING:
				if ( is_numeric( $text ) ) {
					$this->save_unmanaged_number( $id, (int) $text );
					$this->announce_warehouse_changed( $id ); // Its reseed records every card's stock again.
				}
				return;
			case 'price_direction':
				$this->store->update_fields( $id, [ 'price_direction' => $text ] );
				do_action( $this->price_rules_changed_hook, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Built by Job_Names.
				return;
			case self::OVERRIDE_PRICES:
			case self::OVERRIDE_EXCHANGE:
				$this->save_override( $id, self::OVERRIDE_GROUPS[ $field ], self::SOURCE_OWN === $text );
				return;
			case 'orders_enabled':
				$this->store->update_fields( $id, [ 'orders_enabled' => self::to_bool( $value ) ] );
				$this->announce_saved( $id );
				return;
			case 'import_enabled':
				$this->store->update_fields( $id, [ 'import_enabled' => self::to_bool( $value ) ] );
				return;
			case Effective_Settings::KEY_SYNC_ON_LINK:
				$this->save_sync_on_link( $id, self::to_bool( $value ) );
				return;
			case Order_Status_Options::FIELD:
				if ( Order_Status_Options::accepts( $text ) ) {
					$this->save_order_status( $id, $text );
				}
				return;
		}
	}

	/**
	 * Saves one group's «как в Общих / свои» choice into the account's `settings` JSON.
	 *
	 * Switching a group from «как в Общих» to «свои» first copies the defaults in force into the account: «свои» starts from the
	 * values the account was working with a second earlier, and the fields the merchant leaves alone keep them. (The UI flips the
	 * switch before it reveals the group's fields, so the switch is always written before any edit of the group.) Switching the
	 * price group queues the account's recompute: the rule in force changes with it.
	 *
	 * @param int    $id    Account id.
	 * @param string $group `Effective_Settings::GROUP_*`.
	 * @param bool   $own   True for «свои».
	 * @return void
	 */
	private function save_override( int $id, string $group, bool $own ): void {
		$account = $this->accounts()[ $id ] ?? null;

		if ( $own && null !== $account && ! Effective_Settings::uses_own( $account->settings(), $group ) ) {
			$this->copy_defaults_into( $id, $group );
		}

		$updated = $this->store->update_settings(
			$id,
			static function ( array $current ) use ( $group, $own ): array {
				$flags                                        = isset( $current[ Effective_Settings::OVERRIDES_KEY ] ) && is_array( $current[ Effective_Settings::OVERRIDES_KEY ] ) ? $current[ Effective_Settings::OVERRIDES_KEY ] : [];
				$flags[ $group ]                              = $own;
				$current[ Effective_Settings::OVERRIDES_KEY ] = $flags;

				return $current;
			}
		);

		if ( $updated && Effective_Settings::GROUP_PRICES === $group ) {
			do_action( $this->price_rules_changed_hook, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Built by Job_Names.
		}

		// The exchange group decides whether the orders in force are the account's own or the shared ones.
		if ( $updated && Effective_Settings::GROUP_EXCHANGE === $group ) {
			$this->announce_saved( $id );
		}
	}

	/**
	 * Copies the «Общие» values of a group into an account as its own.
	 *
	 * @param int    $id    Account id.
	 * @param string $group `Effective_Settings::GROUP_*`.
	 * @return void
	 */
	private function copy_defaults_into( int $id, string $group ): void {
		$defaults = $this->resolver()->defaults();

		if ( Effective_Settings::GROUP_EXCHANGE === $group ) {
			$this->store->update_fields(
				$id,
				[
					'orders_enabled' => (bool) $defaults['orders_enabled'],
					'import_enabled' => (bool) $defaults['import_enabled'],
				]
			);
			$this->save_sync_on_link( $id, (bool) $defaults[ Effective_Settings::KEY_SYNC_ON_LINK ] );
			return;
		}

		$rule = array_intersect_key( $defaults, array_flip( Effective_Settings::PRICE_KEYS ) );

		$this->store->update_settings(
			$id,
			static function ( array $current ) use ( $rule ): array {
				$current['price_rule'] = $rule;

				return $current;
			}
		);
	}

	/**
	 * Saves the account's own «sync on link» value into its `settings` JSON (the switch has no column).
	 *
	 * @param int  $id    Account id.
	 * @param bool $value New value.
	 * @return void
	 */
	private function save_sync_on_link( int $id, bool $value ): void {
		$this->store->update_settings(
			$id,
			static function ( array $current ) use ( $value ): array {
				$current[ Effective_Settings::KEY_SYNC_ON_LINK ] = $value;

				return $current;
			}
		);
	}

	/**
	 * Saves the merchant's switch of a part whose access cannot be read, and lets the schedules look at the account again.
	 *
	 * @param int    $id    Account id.
	 * @param string $field Switch field name.
	 * @param bool   $value New value.
	 * @return void
	 */
	private function save_part_switch( int $id, string $field, bool $value ): void {
		$this->store->update_settings(
			$id,
			static function ( array $current ) use ( $field, $value ): array {
				$current[ $field ] = $value;

				return $current;
			}
		);
		$this->announce_saved( $id );
	}

	/**
	 * Saves the status the account's new orders are created with into the `settings` JSON, where the plugin's order writer reads it.
	 *
	 * @param int    $id     Account id.
	 * @param string $status Status with the `wc-` prefix.
	 * @return void
	 */
	private function save_order_status( int $id, string $status ): void {
		$this->store->update_settings(
			$id,
			static function ( array $current ) use ( $status ): array {
				$current[ Order_Status_Options::FIELD ] = $status;

				return $current;
			}
		);
	}

	/**
	 * The status the account's new orders get: its own choice, else the shop's default (the value a migration left, else «В обработке»).
	 *
	 * @param Account $account Account.
	 * @return string
	 */
	private function order_status_of( Account $account ): string {
		$own = (string) $account->setting( Order_Status_Options::FIELD, '' );

		return Order_Status_Options::accepts( $own ) ? $own : Order_Status_Options::shop_default( $this->plugin_id );
	}

	/**
	 * Saves the account's description into the `settings` JSON; an empty one removes the entry.
	 *
	 * @param int    $id   Account id.
	 * @param string $text Submitted text.
	 * @return void
	 */
	private function save_description( int $id, string $text ): void {
		$note = self::clean_description( $text );

		$this->store->update_settings(
			$id,
			static function ( array $current ) use ( $note ): array {
				if ( '' !== $note ) {
					$current[ self::DESCRIPTION ] = $note;
				} else {
					unset( $current[ self::DESCRIPTION ] );
				}

				return $current;
			}
		);
	}

	/**
	 * The description of an account, '' when it has none.
	 *
	 * @param Account $account Account.
	 * @return string
	 */
	private static function description_of( Account $account ): string {
		return self::clean_description( $account->setting( self::DESCRIPTION, '' ) );
	}

	/**
	 * A description as it is stored: plain text, trimmed, at most {@see self::DESCRIPTION_LIMIT} characters.
	 *
	 * @param mixed $value Submitted or stored value.
	 * @return string
	 */
	private static function clean_description( $value ): string {
		// Plain text the screen shows escaped, so the tags only have to go; there is no markup to keep or script to unwrap.
		$text = trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $value ) ) ?? '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags

		return mb_substr( $text, 0, self::DESCRIPTION_LIMIT );
	}

	/**
	 * Saves the account's oversize warehouse into the `settings` JSON (it has no column); none removes the entry.
	 *
	 * @param int $id        Account id.
	 * @param int $warehouse Marketplace warehouse id, 0 for none.
	 * @return void
	 */
	private function save_oversize_warehouse( int $id, int $warehouse ): void {
		$this->store->update_settings(
			$id,
			static function ( array $current ) use ( $warehouse ): array {
				if ( $warehouse > 0 ) {
					$current['oversize_warehouse_id'] = $warehouse;
				} else {
					unset( $current['oversize_warehouse_id'] );
				}

				return $current;
			}
		);
	}

	/**
	 * Saves the number sent for a product without stock management into the `settings` JSON.
	 *
	 * @param int $id     Account id.
	 * @param int $number Units; a negative one is stored as 0.
	 * @return void
	 */
	private function save_unmanaged_number( int $id, int $number ): void {
		$this->store->update_settings(
			$id,
			static function ( array $current ) use ( $number ): array {
				$current[ Stock_Model::UNMANAGED_SETTING ] = max( 0, $number );

				return $current;
			}
		);
	}

	/**
	 * Re-reads an account into the in-memory cache after a write.
	 *
	 * @param int $id Account id.
	 * @return void
	 */
	private function refresh( int $id ): void {
		$fresh = $this->store->get( $id );
		if ( null !== $fresh ) {
			$this->accounts();
			$this->accounts[ $id ] = $fresh;
		}
	}

	/**
	 * Rejects a half-filled `new` account block (when at least one credential or name is filled, all credentials are required).
	 *
	 * @param array<string,mixed> $values Submitted map.
	 * @return array<string,string>
	 */
	private function validate_new_block( array $values ): array {
		$cred_fields = $this->credential_field_names();
		$descriptor  = $this->adapter->settings_descriptor();
		$filled      = '' !== trim( (string) ( $values[ self::setting_id( self::NEW_KEY, 'name' ) ] ?? '' ) );
		$missing     = [];

		foreach ( $cred_fields as $field ) {
			$id  = self::setting_id( self::NEW_KEY, $field );
			$val = trim( (string) ( $values[ $id ] ?? '' ) );
			if ( '' !== $val ) {
				$filled = true;
			} else {
				$missing[ $id ] = $descriptor->field_spec( $field )->label();
			}
		}

		if ( ! $filled || [] === $missing ) {
			return [];
		}

		$errors = [];
		foreach ( $missing as $id => $label ) {
			/* translators: %s: credential field label. */
			$errors[ $id ] = sprintf( __( 'Заполните поле «%s» для нового аккаунта.', 'woodev-plugin-framework' ), $label );
		}

		return $errors;
	}

	/**
	 * Rejects duplicate account identifiers across saved accounts and the `new` block.
	 *
	 * @param array<string,mixed> $values Submitted map.
	 * @return array<string,string>
	 */
	private function validate_unique_identifiers( array $values ): array {
		$fields   = $this->adapter->credential_fields();
		$id_field = $fields->identifier();
		$label    = $this->adapter->settings_descriptor()->field_spec( $id_field )->label();
		$seen     = [];
		$errors   = [];

		foreach ( $this->accounts() as $account ) {
			$key       = (string) $account->id();
			$field_id  = self::setting_id( $key, $id_field );
			$effective = array_key_exists( $field_id, $values )
				? trim( (string) $values[ $field_id ] )
				: trim( (string) ( $account->credentials()[ $id_field ] ?? '' ) );

			if ( $fields->derives_identifier() && $this->token_submitted( $account, $values ) ) {
				// An edited token moves the identifier with it. The form has no identifier field, so the error goes on the token.
				$field_id  = self::setting_id( $key, $fields->secrets()[0] );
				$effective = $fields->derive_identifier( $this->submitted_credentials( $account, $values ) );
				if ( '' === $effective ) {
					$errors[ $field_id ] = __( 'Не удалось определить идентификатор аккаунта по этому токену. Проверьте токен.', 'woodev-plugin-framework' );
					continue;
				}
				if ( $this->identifier_held_by_other( $effective, $account ) ) {
					$errors[ $field_id ] = sprintf(
						/* translators: %s: identifier field label. */
						__( 'Аккаунт с таким «%s» уже добавлен.', 'woodev-plugin-framework' ),
						$label
					);
					continue;
				}
			}

			if ( '' === $effective ) {
				$errors[ $field_id ] = sprintf(
					/* translators: %s: identifier field label. */
					__( 'Поле «%s» не может быть пустым.', 'woodev-plugin-framework' ),
					$label
				);
				continue;
			}

			if ( isset( $seen[ $effective ] ) ) {
				$errors[ $field_id ] = sprintf(
					/* translators: %s: identifier field label. */
					__( 'Аккаунт с таким «%s» уже добавлен.', 'woodev-plugin-framework' ),
					$label
				);
			} else {
				$seen[ $effective ] = $key;
			}
		}

		$new_id  = self::setting_id( self::NEW_KEY, $id_field );
		$new_val = trim( (string) ( $values[ $new_id ] ?? '' ) );
		if ( $fields->derives_identifier() ) {
			// The form has no identifier field: the duplicate is the one the new block's secrets would derive.
			$new_id      = self::setting_id( self::NEW_KEY, $fields->secrets()[0] );
			$credentials = $this->new_block_credentials( $values );
			$new_val     = $fields->derive_identifier( $credentials );
			if ( '' === $new_val && ! in_array( '', $credentials, true ) ) {
				$errors[ $new_id ] = __( 'Не удалось определить идентификатор аккаунта по этому токену. Проверьте токен.', 'woodev-plugin-framework' );
			}
		}
		if ( '' !== $new_val && isset( $seen[ $new_val ] ) ) {
			$errors[ $new_id ] = sprintf(
				/* translators: %s: identifier field label. */
				__( 'Аккаунт с таким «%s» уже добавлен.', 'woodev-plugin-framework' ),
				$label
			);
		}

		return $errors;
	}

	/**
	 * Validates coupled `Price_Rule` fields per account via `Price_Rule::from_array()`.
	 *
	 * @param array<string,mixed> $values Submitted map.
	 * @return array<string,string>
	 */
	private function validate_price_rules( array $values ): array {
		$errors = [];

		foreach ( $this->accounts() as $account ) {
			$key    = (string) $account->id();
			$stored = $this->resolver()->price_rule( $account );
			$id_for = static function ( string $field ) use ( $key ): string {
				return self::setting_id( $key, $field );
			};

			$errors = array_merge( $errors, Shared_Fields::validate_price_rule( $stored, $values, $id_for, ! $this->adapter->supports( Capability::NO_MIN_PRICE ) ) );
		}

		return $errors;
	}

	/**
	 * Builds warehouse select pairs for an account, preserving a stored warehouse id even before the cache is populated.
	 *
	 * A stored warehouse that the current cached list no longer contains is kept and noted as switched off in the marketplace (#1801).
	 *
	 * @param int    $account_id Account id.
	 * @param string $setting    Account setting that holds the stored warehouse (`warehouse_id` or `oversize_warehouse_id`).
	 * @return array<int,array{value:string,label:string}>
	 */
	private function warehouse_options( int $account_id, string $setting = 'warehouse_id' ): array {
		$pairs   = [ Field_Kit::option( '0', __( 'Не выбрано', 'woodev-plugin-framework' ) ) ];
		$cached  = $this->warehouses->for_account( $account_id, 'oversize_warehouse_id' === $setting );
		$account = $this->accounts()[ $account_id ] ?? null;
		$stored  = null !== $account ? (int) $account->setting( $setting, 0 ) : 0;

		if ( $stored > 0 && ! isset( $cached[ (string) $stored ] ) ) {
			// A current list without the id means the marketplace switched the warehouse off; a missing or stale list says nothing.
			$label   = $this->warehouses->is_unavailable( $account_id, $stored )
				? sprintf( '#%d (%s)', $stored, Warehouse_Options::unavailable_note() )
				: '#' . $stored;
			$pairs[] = Field_Kit::option( (string) $stored, $label );
		}

		foreach ( $cached as $id => $name ) {
			$pairs[] = Field_Kit::option( (string) $id, $name );
		}

		return $pairs;
	}

	/**
	 * Builds the capability-gated `price_direction` option list.
	 *
	 * @param string $marketplace Marketplace name.
	 * @return array<int,array{value:string,label:string}>
	 */
	private function price_direction_options( string $marketplace ): array {
		$has_pusher = null !== $this->adapter->price_pusher();
		$has_reader = null !== $this->adapter->price_reader();

		if ( ! $has_pusher && ! $has_reader ) {
			return [];
		}

		// Short labels: a long one is cut off in the select. What each direction means is in the field's tooltip.
		$options = [];
		if ( $has_pusher ) {
			$options[] = Field_Kit::option(
				Wpdb_Account_Store::PRICE_TO_MARKETPLACE,
				/* translators: %s: marketplace name. */
				sprintf( __( 'С сайта на %s', 'woodev-plugin-framework' ), $marketplace )
			);
		}
		if ( $has_reader ) {
			$options[] = Field_Kit::option(
				Wpdb_Account_Store::PRICE_FROM_MARKETPLACE,
				/* translators: %s: marketplace name. */
				sprintf( __( 'С %s на сайт', 'woodev-plugin-framework' ), $marketplace )
			);
		}
		$options[] = Field_Kit::option(
			Wpdb_Account_Store::PRICE_OFF,
			__( 'Не синхронизировать цены', 'woodev-plugin-framework' )
		);

		return $options;
	}

	/**
	 * The tooltip of the price direction: the general line, then what each offered direction does.
	 *
	 * @param string $marketplace Marketplace name.
	 * @return string
	 */
	private function price_direction_tooltip( string $marketplace ): string {
		$lines = [ __( 'В какую сторону передаются цены.', 'woodev-plugin-framework' ) ];

		if ( null !== $this->adapter->price_pusher() ) {
			/* translators: %s: marketplace name. */
			$lines[] = sprintf( __( 'С сайта на %1$s: цены на %1$s считаются от цен сайта.', 'woodev-plugin-framework' ), $marketplace );
		}
		if ( null !== $this->adapter->price_reader() ) {
			/* translators: %s: marketplace name. */
			$lines[] = sprintf( __( 'С %1$s на сайт: цены сайта берутся с %1$s.', 'woodev-plugin-framework' ), $marketplace );
		}

		return implode( ' ', $lines );
	}

	/**
	 * Builds the `stock_mode` option list: `marketplace` is offered only when the adapter receives stock inbound.
	 *
	 * @param string $marketplace Marketplace name.
	 * @return array<int,array{value:string,label:string}>
	 */
	private function stock_mode_options( string $marketplace ): array {
		$options = [
			Field_Kit::option(
				Wpdb_Account_Store::STOCK_SITE,
				/* translators: %s: marketplace name. */
				sprintf( __( 'Главный — сайт: остатки уходят с сайта на %s', 'woodev-plugin-framework' ), $marketplace )
			),
		];

		if ( $this->adapter->supports( Capability::INBOUND_STOCK ) ) {
			$options[] = Field_Kit::option(
				Wpdb_Account_Store::STOCK_MARKETPLACE,
				/* translators: %s: marketplace name. */
				sprintf( __( 'Главный — %1$s: остатки приходят с %2$s на сайт', 'woodev-plugin-framework' ), $marketplace, $marketplace )
			);
		}

		$options[] = Field_Kit::option(
			Wpdb_Account_Store::STOCK_OFF,
			__( 'Не синхронизировать: остатки не отправляются и не приходят', 'woodev-plugin-framework' )
		);

		return $options;
	}

	/**
	 * Tells whether a submitted `stock_mode` may be saved: `site` and `off` always, `marketplace` only with `INBOUND_STOCK`.
	 *
	 * @param string $mode Submitted value.
	 * @return bool
	 */
	private function accepts_stock_mode( string $mode ): bool {
		if ( Wpdb_Account_Store::STOCK_MARKETPLACE === $mode ) {
			return $this->adapter->supports( Capability::INBOUND_STOCK );
		}

		return in_array( $mode, [ Wpdb_Account_Store::STOCK_SITE, Wpdb_Account_Store::STOCK_OFF ], true );
	}

	/**
	 * Parses `account_{id|new}_{field}` when `$field` is a known field of this adapter.
	 *
	 * @param string $setting_id Setting id.
	 * @return array{key:string,field:string}|null
	 */
	private function parse( string $setting_id ): ?array {
		if ( 1 !== preg_match( '/^account_(\d+|new)_([a-z0-9_]+)$/', $setting_id, $m ) ) {
			return null;
		}

		if ( in_array( $m[2], [ Feed_Lifecycle::AUTO_ADD, Feed_Lifecycle::EXCLUDED_CATEGORIES ], true ) ) {
			return '0' !== $m[1] && self::NEW_KEY !== $m[1] && $this->adapter instanceof Feed_Document
				? [
					'key'   => $m[1],
					'field' => $m[2],
				]
				: null;
		}

		if ( '0' === $m[1] || ( ! in_array( $m[2], $this->known_fields(), true ) && ( self::NEW_KEY === $m[1] || null === $this->catalog_field( $m[2] ) ) ) ) {
			return null;
		}

		return [
			'key'   => $m[1],
			'field' => $m[2],
		];
	}

	/**
	 * Looks up a catalog field by its account setting suffix.
	 *
	 * @param string $suffix Account setting suffix.
	 * @return Extension_Field|null
	 */
	private function catalog_field( string $suffix ): ?Extension_Field {
		return 0 === strpos( $suffix, self::CATALOG_VALUE_PREFIX )
			? $this->catalog_values->field( substr( $suffix, strlen( self::CATALOG_VALUE_PREFIX ) ) )
			: null;
	}

	/**
	 * Lists the adapter's credential field names (`identifier` followed by `secrets`).
	 *
	 * @return string[]
	 */
	private function credential_field_names(): array {
		$fields = $this->adapter->credential_fields();

		return $fields->derives_identifier() ? $fields->secrets() : array_merge( [ $fields->identifier() ], $fields->secrets() );
	}

	/**
	 * Re-derives a derived identifier from the stored secrets after a secret was replaced (WF5), so the card, the diagnostics
	 * and the health fence name the cabinet the token really opens. Writes nothing when the derivation is empty or unchanged.
	 *
	 * @param int $id Account id.
	 * @return void
	 */
	private function rederive_identifier( int $id ): void {
		$fields  = $this->adapter->credential_fields();
		$account = $this->store->get( $id );

		if ( null === $account || ! $fields->derives_identifier() ) {
			return;
		}

		$derived = $fields->derive_identifier( $account->credentials() );
		if ( '' !== $derived && $derived !== trim( (string) ( $account->credentials()[ $fields->identifier() ] ?? '' ) ) ) {
			$this->store->replace_identifier( $id, $derived );
		}
	}

	/**
	 * Tells whether another saved account already stores this identifier.
	 *
	 * @param string  $identifier Identifier the account would have.
	 * @param Account $account    The account being saved.
	 * @return bool
	 */
	private function identifier_held_by_other( string $identifier, Account $account ): bool {
		$id_field = $this->adapter->credential_fields()->identifier();

		foreach ( $this->accounts() as $other ) {
			if ( $other->id() !== $account->id() && trim( (string) ( $other->credentials()[ $id_field ] ?? '' ) ) === $identifier ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tells whether the submitted values carry a new value for one of the account's secrets.
	 *
	 * @param Account             $account Saved account.
	 * @param array<string,mixed> $values  Submitted map.
	 * @return bool
	 */
	private function token_submitted( Account $account, array $values ): bool {
		foreach ( $this->adapter->credential_fields()->secrets() as $secret ) {
			if ( '' !== trim( (string) ( $values[ self::setting_id( (string) $account->id(), $secret ) ] ?? '' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The account's credentials as this submit would leave them: each secret the form sent, otherwise the stored one.
	 *
	 * @param Account             $account Saved account.
	 * @param array<string,mixed> $values  Submitted map.
	 * @return array<string,string>
	 */
	private function submitted_credentials( Account $account, array $values ): array {
		$credentials = $account->credentials();

		foreach ( $this->adapter->credential_fields()->secrets() as $secret ) {
			$submitted = trim( (string) ( $values[ self::setting_id( (string) $account->id(), $secret ) ] ?? '' ) );
			if ( '' !== $submitted ) {
				$credentials[ $secret ] = $submitted;
			}
		}

		return $credentials;
	}

	/**
	 * Builds the credentials of the `new` block from its submitted values: the secrets, keyed by field name.
	 *
	 * @param array<string,mixed> $values Submitted map.
	 * @return array<string,string>
	 */
	private function new_block_credentials( array $values ): array {
		$credentials = [];

		foreach ( $this->adapter->credential_fields()->secrets() as $secret ) {
			$credentials[ $secret ] = trim( (string) ( $values[ self::setting_id( self::NEW_KEY, $secret ) ] ?? '' ) );
		}

		return $credentials;
	}

	/**
	 * Lists every valid field suffix for this adapter.
	 *
	 * @return string[]
	 */
	private function known_fields(): array {
		return array_values(
			array_unique(
				array_merge(
					[ 'name', self::DESCRIPTION, 'enabled', 'warehouse_id', 'oversize_warehouse_id', 'stock_mode', Stock_Model::UNMANAGED_SETTING, 'price_direction', 'orders_enabled', 'import_enabled', Effective_Settings::KEY_SYNC_ON_LINK, Order_Status_Options::FIELD, self::OVERRIDE_PRICES, self::OVERRIDE_EXCHANGE ],
					$this->credential_field_names(),
					array_keys( Shared_Fields::PRICE_RULE_FIELDS ),
					array_map( [ Account_Part::class, 'switch_key' ], Account_Part::all() )
				)
			)
		);
	}

	/**
	 * Extracts the account key (`new` or positive integer string) from `account_connection_{key}`.
	 *
	 * @param string $section_id Section id.
	 * @return string|null
	 */
	private function account_key_of( string $section_id ): ?string {
		if ( 0 !== strpos( $section_id, self::CONNECTION_PREFIX ) ) {
			return null;
		}

		$key = substr( $section_id, strlen( self::CONNECTION_PREFIX ) );
		if ( self::NEW_KEY === $key ) {
			return self::NEW_KEY;
		}

		return ctype_digit( $key ) && '0' !== $key ? $key : null;
	}

	/**
	 * Display title of a saved account.
	 *
	 * @param Account $account Account.
	 * @return string
	 */
	private function account_title( Account $account ): string {
		if ( '' !== trim( $account->name() ) ) {
			return trim( $account->name() );
		}

		$id_field    = $this->adapter->credential_fields()->identifier();
		$external_id = trim( (string) ( $account->credentials()[ $id_field ] ?? '' ) );

		return '' !== $external_id ? $external_id : ( '#' . $account->id() );
	}

	/**
	 * Tells whether `$field` is a boolean toggle field.
	 *
	 * @param string $field Field name.
	 * @return bool
	 */
	private function is_boolean_field( string $field ): bool {
		return in_array( $field, [ 'enabled', 'orders_enabled', 'import_enabled', Effective_Settings::KEY_SYNC_ON_LINK ], true ) || null !== Part_Fields::part_of_switch( $field );
	}

	/**
	 * Coerces a mixed form value into a boolean.
	 *
	 * @param mixed $value Input value.
	 * @return bool
	 */
	private static function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		return in_array( strtolower( trim( (string) $value ) ), [ '1', 'true', 'yes', 'on' ], true );
	}
}
