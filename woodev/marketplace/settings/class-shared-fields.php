<?php
/**
 * Fields an account and the «Общие» defaults have in common: the price rule and the exchange switches.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Settings;

use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Flows\Card_Importer;
use Woodev\Framework\Marketplace\Price\Price_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and validates the two groups of fields that exist twice on the screen: once per account and once as defaults.
 *
 * The caller decides the setting ids (`id_for( $field )`) and passes `$setting_extra` (a `show_if` that hides the group's fields
 * while an account follows the defaults), so the labels, options and tooltips are written once.
 *
 * @since 2.1.5
 */
final class Shared_Fields {
	/**
	 * Field name => `Price_Rule::from_array()` key.
	 *
	 * @var array<string,string>
	 */
	public const PRICE_RULE_FIELDS = [
		'price_base'           => 'base',
		'price_markup_kind'    => 'markup_kind',
		'price_markup'         => 'markup',
		'price_rounding'       => 'rounding',
		'price_old_price_rule' => 'old_price_rule',
		'price_min_percent'    => 'min_percent',
	];

	/**
	 * Names of the price-rule fields an adapter's screen shows: a rule with a price pusher has all six (five when the adapter
	 * declares {@see Capability::NO_MIN_PRICE}), one that only reads prices has the first three.
	 *
	 * @since 2.1.5
	 * @since 2.1.49 Omits `price_min_percent` when the adapter reports {@see Capability::NO_MIN_PRICE}.
	 *
	 * @param Marketplace_Adapter $adapter Adapter.
	 * @return string[] Field names, in screen order.
	 */
	public static function price_rule_field_names( Marketplace_Adapter $adapter ): array {
		$names = array_keys( self::PRICE_RULE_FIELDS );

		if ( null === $adapter->price_pusher() ) {
			return array_slice( $names, 0, 3 );
		}

		if ( $adapter->supports( Capability::NO_MIN_PRICE ) ) {
			return array_values( array_diff( $names, [ 'price_min_percent' ] ) );
		}

		return $names;
	}

	/**
	 * Names of the exchange switches the adapter supports.
	 *
	 * @since 2.1.5
	 *
	 * @param Marketplace_Adapter $adapter Adapter.
	 * @return string[] `orders_enabled` when supported, `import_enabled` when a new card of the marketplace is announced, then
	 *                  `sync_on_link` (every adapter pushes stock).
	 */
	public static function exchange_field_names( Marketplace_Adapter $adapter ): array {
		$names = [];

		if ( null !== $adapter->posting_handler() ) {
			$names[] = 'orders_enabled';
		}

		if ( self::announces_new_cards( $adapter ) ) {
			$names[] = 'import_enabled';
		}

		$names[] = Effective_Settings::KEY_SYNC_ON_LINK;

		return $names;
	}

	/**
	 * Tells whether a new card of the marketplace can reach the shop by itself: the adapter imports cards and, when it is a
	 * {@see Card_Importer}, names the events that announce one. Wildberries announces none.
	 *
	 * @param Marketplace_Adapter $adapter Adapter.
	 * @return bool
	 */
	private static function announces_new_cards( Marketplace_Adapter $adapter ): bool {
		if ( ! $adapter->supports( Capability::IMPORT_PRODUCTS ) ) {
			return false;
		}

		return ! $adapter instanceof Card_Importer || [] !== $adapter->import_event_types();
	}

	/**
	 * Registers the price-rule fields.
	 *
	 * @since 2.1.5
	 *
	 * @param Settings_Handler    $handler       Handler.
	 * @param callable            $id_for        `function ( string $field ): string` — the setting id of a field name.
	 * @param Marketplace_Adapter $adapter       Adapter.
	 * @param array<string,mixed> $setting_extra Extra setting args (`show_if`).
	 * @return void
	 */
	public static function register_price_rule( Settings_Handler $handler, callable $id_for, Marketplace_Adapter $adapter, array $setting_extra = [] ): void {
		$marketplace = $adapter->settings_descriptor()->marketplace_name();

		Field_Kit::add_select(
			$handler,
			$id_for( 'price_base' ),
			__( 'От какой цены считать', 'woodev-plugin-framework' ),
			[
				Field_Kit::option( Price_Rule::BASE_ACTIVE, __( 'От цены на сайте (со скидкой, если она есть)', 'woodev-plugin-framework' ) ),
				Field_Kit::option( Price_Rule::BASE_REGULAR, __( 'От обычной цены (скидки сайта не учитывать)', 'woodev-plugin-framework' ) ),
			],
			/* translators: %s: marketplace name. */
			sprintf( __( 'Какую цену сайта брать за основу. Со скидкой — %s получит цену со скидкой и зачёркнутую обычную цену.', 'woodev-plugin-framework' ), $marketplace ),
			$setting_extra
		);

		Field_Kit::add_select(
			$handler,
			$id_for( 'price_markup_kind' ),
			__( 'Наценка', 'woodev-plugin-framework' ),
			[
				Field_Kit::option( Price_Rule::MARKUP_NONE, __( 'Без наценки', 'woodev-plugin-framework' ) ),
				Field_Kit::option( Price_Rule::MARKUP_FIXED, __( 'Фиксированная сумма', 'woodev-plugin-framework' ) ),
				Field_Kit::option( Price_Rule::MARKUP_PERCENT, __( 'Процент от цены', 'woodev-plugin-framework' ) ),
			],
			/* translators: %s: marketplace name. */
			sprintf( __( 'Насколько цена на %s отличается от цены на сайте (например, на величину комиссии).', 'woodev-plugin-framework' ), $marketplace ),
			$setting_extra
		);

		Field_Kit::add_text(
			$handler,
			$id_for( 'price_markup' ),
			__( 'Размер наценки', 'woodev-plugin-framework' ),
			'0',
			__( 'Сумма в валюте кабинета или процент — как выбрано выше. Например, 150 или 15.', 'woodev-plugin-framework' ),
			'0',
			$setting_extra
		);

		if ( null === $adapter->price_pusher() ) {
			return;
		}

		Field_Kit::add_select(
			$handler,
			$id_for( 'price_rounding' ),
			__( 'Округление', 'woodev-plugin-framework' ),
			[
				Field_Kit::option( Price_Rule::ROUND_NONE, __( 'Не округлять', 'woodev-plugin-framework' ) ),
				Field_Kit::option( Price_Rule::ROUND_TO_1, __( 'До целой единицы валюты', 'woodev-plugin-framework' ) ),
				Field_Kit::option( Price_Rule::ROUND_TO_10, __( 'До десятков', 'woodev-plugin-framework' ) ),
				Field_Kit::option( Price_Rule::ROUND_ENDS_99, __( 'Чтобы цена заканчивалась на 99', 'woodev-plugin-framework' ) ),
			],
			__( 'Как округлять цену после наценки.', 'woodev-plugin-framework' ),
			$setting_extra
		);

		Field_Kit::add_select(
			$handler,
			$id_for( 'price_old_price_rule' ),
			__( 'Старая цена', 'woodev-plugin-framework' ),
			[
				Field_Kit::option( Price_Rule::OLD_PRICE_ON_SALE, __( 'Показывать зачёркнутую цену, пока на сайте скидка', 'woodev-plugin-framework' ) ),
				Field_Kit::option( Price_Rule::OLD_PRICE_OFF, __( 'Не отправлять старую цену', 'woodev-plugin-framework' ) ),
			],
			/* translators: %s: marketplace name. */
			sprintf( __( 'Нужна ли на %s зачёркнутая цена, когда на сайте действует скидка.', 'woodev-plugin-framework' ), $marketplace ),
			$setting_extra
		);

		if ( ! $adapter->supports( Capability::NO_MIN_PRICE ) ) {
			Field_Kit::add_text(
				$handler,
				$id_for( 'price_min_percent' ),
				// The default (empty: no minimum price is sent) is said in the label: a grey number in the box read as a value.
				__( 'Минимальная цена, % (по умолчанию не отправляется)', 'woodev-plugin-framework' ),
				'',
				/* translators: %s: marketplace name. */
				sprintf( __( 'Процент от цены, ниже которого %s не опустит цену в акциях. Пусто — минимальная цена не отправляется.', 'woodev-plugin-framework' ), $marketplace ),
				'',
				$setting_extra
			);
		}
	}

	/**
	 * Returns the heading of the shared exchange settings.
	 *
	 * @since 2.1.72
	 * @param Settings_Descriptor $descriptor Marketplace descriptor.
	 * @return string
	 */
	public static function exchange_title( Settings_Descriptor $descriptor ): string {
		$listing = Listing_Noun::for_descriptor( $descriptor );
		/* translators: %s: plural listing noun. */
		return null === $listing ? __( 'Заказы и карточки', 'woodev-plugin-framework' ) : sprintf( __( 'Заказы и %s', 'woodev-plugin-framework' ), $listing->form( 'many' ) );
	}

	/**
	 * Registers the orders, card-import and «sync on link» switches the adapter supports.
	 *
	 * @since 2.1.5
	 *
	 * @param Settings_Handler    $handler       Handler.
	 * @param callable            $id_for        `function ( string $field ): string` — the setting id of a field name.
	 * @param Marketplace_Adapter $adapter       Adapter.
	 * @param array<string,mixed> $setting_extra Extra setting args (`show_if`).
	 * @return void
	 */
	public static function register_exchange( Settings_Handler $handler, callable $id_for, Marketplace_Adapter $adapter, array $setting_extra = [] ): void {
		$descriptor  = $adapter->settings_descriptor();
		$marketplace = $descriptor->marketplace_name();
		$listing     = Listing_Noun::for_descriptor( $descriptor );
		$names       = self::exchange_field_names( $adapter );

		if ( in_array( 'orders_enabled', $names, true ) ) {
			Field_Kit::add_toggle(
				$handler,
				$id_for( 'orders_enabled' ),
				/* translators: %s: marketplace name. */
				sprintf( __( 'Заказы %s → WooCommerce', 'woodev-plugin-framework' ), $marketplace ),
				true,
				/* translators: %s: marketplace name. */
				sprintf( __( 'Заказы с %s появляются в WooCommerce как обычные заказы.', 'woodev-plugin-framework' ), $marketplace ),
				$setting_extra
			);
		}

		if ( in_array( 'import_enabled', $names, true ) ) {
			Field_Kit::add_toggle(
				$handler,
				$id_for( 'import_enabled' ),
				null === $listing ? __( 'Импортировать новые карточки автоматически', 'woodev-plugin-framework' ) : sprintf( __( 'Импортировать %s автоматически', 'woodev-plugin-framework' ), $listing->form( 'many' ) ),
				false,
				/* translators: %s: marketplace name. */
				( null === $listing
					? sprintf( __( 'Когда в кабинете %s появляется новая карточка, плагин создаёт для неё товар на сайте. По умолчанию выключено.', 'woodev-plugin-framework' ), $marketplace )
					: sprintf( __( 'Когда в кабинете %1$s появляются новые %2$s, плагин создаёт для них товары на сайте. По умолчанию выключено.', 'woodev-plugin-framework' ), $marketplace, $listing->form( 'many' ) ) ) . ' ' . __( 'В обратную сторону товары попадают на маркетплейс, только когда вы добавляете их вручную на экране «Товары».', 'woodev-plugin-framework' ),
				$setting_extra
			);
		}

		Field_Kit::add_toggle(
			$handler,
			$id_for( Effective_Settings::KEY_SYNC_ON_LINK ),
			__( 'Включать синхронизацию остатков и цен сразу после связывания', 'woodev-plugin-framework' ),
			true,
			/* translators: %s: marketplace name. */
			null === $listing
				? sprintf( __( 'Когда товар связывается с карточкой — по артикулу, вручную, при импорте или подтверждении похожего артикула, — у него сразу включается синхронизация. Если в настройках аккаунта остатки и цены отправляются с сайта, текущие остаток и цена сразу уйдут на %s и заменят те, что там сейчас. Выключите, если хотите сначала проверить связанные товары и включать синхронизацию сами.', 'woodev-plugin-framework' ), $marketplace )
				: sprintf( __( 'Когда товар связывается %1$s — по артикулу, вручную, при импорте или подтверждении похожего артикула, — у него сразу включается синхронизация. Если в настройках аккаунта остатки и цены отправляются с сайта, текущие остаток и цена сразу уйдут на %2$s и заменят те, что там сейчас. Выключите, если хотите сначала проверить связанные товары и включать синхронизацию сами.', 'woodev-plugin-framework' ), $listing->form( 'with_one' ), $marketplace ),
			$setting_extra
		);
	}

	/**
	 * Checks the price-rule fields together through `Price_Rule::from_array()`.
	 *
	 * @since 2.1.5
	 * @since 2.1.49 Added `$with_min_price` so hidden minimum-price fields are neither validated nor failed by stored values.
	 *
	 * @param array<string,mixed> $stored         Rule stored so far (may be empty); missing keys come from the built-in defaults.
	 * @param array<string,mixed> $values         Submitted `setting id => value` map.
	 * @param callable            $id_for         `function ( string $field ): string`.
	 * @param bool                $with_min_price Whether the marketplace uses a minimum price floor.
	 * @return array<string,string> `setting id => message`; empty when nothing was submitted or the rule is valid.
	 */
	public static function validate_price_rule( array $stored, array $values, callable $id_for, bool $with_min_price = true ): array {
		$merged  = array_merge( Effective_Settings::builtin_defaults(), $stored );
		$touched = false;

		if ( ! $with_min_price ) {
			$merged['min_percent'] = null;
		}

		foreach ( self::PRICE_RULE_FIELDS as $field => $rule_key ) {
			if ( ! $with_min_price && 'min_percent' === $rule_key ) {
				continue;
			}

			$id = $id_for( $field );

			if ( array_key_exists( $id, $values ) ) {
				$touched             = true;
				$value               = trim( (string) $values[ $id ] );
				$merged[ $rule_key ] = '' === $value && 'min_percent' === $rule_key ? null : $value;
			}
		}

		if ( ! $touched ) {
			return [];
		}

		try {
			Price_Rule::from_array( self::rule_part( $merged ) );
		} catch ( \InvalidArgumentException $e ) {
			$min_id    = $id_for( 'price_min_percent' );
			$markup_id = $id_for( 'price_markup' );
			$target    = false !== stripos( $e->getMessage(), 'min' ) ? $min_id : $markup_id;

			return [
				$target => $target === $min_id
					? __( 'Укажите процент больше 0 и не больше 100 (например, 80) или оставьте поле пустым.', 'woodev-plugin-framework' )
					: __( 'Укажите корректное число для наценки (например, 150 или 15.5; скидка в процентах должна быть строго больше -100).', 'woodev-plugin-framework' ),
			];
		}

		return [];
	}

	/**
	 * The `Price_Rule` keys of a map that may also carry other defaults.
	 *
	 * @param array<string,mixed> $map Map.
	 * @return array<string,mixed>
	 */
	private static function rule_part( array $map ): array {
		return array_intersect_key( $map, array_flip( Effective_Settings::PRICE_KEYS ) );
	}
}
