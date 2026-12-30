<?php
/**
 * Everything the mappings view shows that is not a record: its sentences and the options of its selects.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Mappings;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;

use Woodev\Framework\Marketplace\Price\Price_Rule;
use Woodev\Framework\Marketplace\Price\Price_Source;

defined( 'ABSPATH' ) || exit;

/**
 * The view reads every word and every option from here (Rule 9): it holds no copy and no domain list of its own, so a
 * missing key renders blank instead of falling back to a hidden default.
 *
 * @since 2.1.0
 */
final class View_Config {
	/**
	 * The sentences of the view, by key.
	 *
	 * @since 2.1.0
	 * @param Listing_Noun|null $listing Custom marketplace listing noun.
	 * @return array<string,string>
	 */
	public static function messages( ?Listing_Noun $listing = null ): array {
		return array_merge( self::list_messages(), self::mapping_messages( $listing ), self::profile_messages() );
	}

	/**
	 * The options of the profile form.
	 *
	 * @since 2.1.0
	 *
	 * @param Profile_Choices   $choices      What the form offers.
	 * @param Price_Source|null $price_source Price source of the marketplace, whose own currency rule the form may
	 *   offer.
	 * @return array<string,mixed>
	 */
	public static function profile_form( Profile_Choices $choices, ?Price_Source $price_source ): array {
		$sources = [];
		foreach ( $choices->sources() as $setting => $kinds ) {
			$sources[] = [
				'setting' => $setting,
				'title'   => $choices->titles()[ $setting ] ?? $setting,
				'kinds'   => self::options( $kinds ),
				'default' => $choices->default_for( $setting ),
				'custom'  => Profile_Choices::KIND_META,
			];
		}

		return [
			'sources'        => $sources,
			'vat_rates'      => self::options( $choices->vat_rates() ),
			'weight_units'   => self::options(
				[
					'g'  => __( 'граммы', 'woodev-plugin-framework' ),
					'kg' => __( 'килограммы', 'woodev-plugin-framework' ),
				]
			),
			'dimension_units' => self::options(
				[
					'mm' => __( 'миллиметры', 'woodev-plugin-framework' ),
					'cm' => __( 'сантиметры', 'woodev-plugin-framework' ),
					'm'  => __( 'метры', 'woodev-plugin-framework' ),
				]
			),
			'currency_field' => null === $price_source ? null : $price_source->label(),
			'has_min_price'  => $choices->has_min_price(),
			'price'          => self::price_options(),
		];
	}

	/**
	 * Turns a `value => label` map into the list the selects take.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string,string> $map Map.
	 * @return array<int,array{value:string,label:string}>
	 */
	public static function options( array $map ): array {
		$options = [];

		foreach ( $map as $value => $label ) {
			$options[] = [
				'value' => (string) $value,
				'label' => (string) $label,
			];
		}

		return $options;
	}

	/**
	 * The shop's global product attributes by their names: the value is the taxonomy the source stores (`pa_color`), the label is the
	 * name the merchant gave it in WooCommerce.
	 *
	 * @since 2.1.34
	 *
	 * @return array<int,array{value:string,label:string}>
	 */
	public static function wc_attributes(): array {
		$map = [];

		foreach ( function_exists( 'wc_get_attribute_taxonomies' ) ? (array) wc_get_attribute_taxonomies() : [] as $taxonomy ) {
			$map[ wc_attribute_taxonomy_name( (string) $taxonomy->attribute_name ) ] = (string) $taxonomy->attribute_label;
		}

		return self::options( $map );
	}

	/**
	 * The choices of the price-rule fields.
	 *
	 * @return array<string,array<int,array{value:string,label:string}>>
	 */
	private static function price_options(): array {
		return [
			'base'           => self::options(
				[
					Price_Rule::BASE_ACTIVE  => __( 'Текущая цена (с учётом скидки)', 'woodev-plugin-framework' ),
					Price_Rule::BASE_REGULAR => __( 'Обычная цена', 'woodev-plugin-framework' ),
				]
			),
			'markup_kind'    => self::options(
				[
					Price_Rule::MARKUP_NONE    => __( 'Без наценки', 'woodev-plugin-framework' ),
					Price_Rule::MARKUP_FIXED   => __( 'Фиксированная сумма', 'woodev-plugin-framework' ),
					Price_Rule::MARKUP_PERCENT => __( 'Процент', 'woodev-plugin-framework' ),
				]
			),
			'rounding'       => self::options(
				[
					Price_Rule::ROUND_NONE    => __( 'Не округлять', 'woodev-plugin-framework' ),
					Price_Rule::ROUND_TO_1    => __( 'До рубля', 'woodev-plugin-framework' ),
					Price_Rule::ROUND_TO_10   => __( 'До десяти рублей', 'woodev-plugin-framework' ),
					Price_Rule::ROUND_ENDS_99 => __( 'До цены на 99', 'woodev-plugin-framework' ),
				]
			),
			'old_price_rule' => self::options(
				[
					Price_Rule::OLD_PRICE_ON_SALE => __( 'Показывать старую цену при скидке', 'woodev-plugin-framework' ),
					Price_Rule::OLD_PRICE_OFF     => __( 'Не показывать старую цену', 'woodev-plugin-framework' ),
				]
			),
		];
	}

	/**
	 * Sentences shared by both tabs and the lists.
	 *
	 * @return array<string,string>
	 */
	private static function list_messages(): array {
		return [
			'tabMappings'    => __( 'Сопоставления', 'woodev-plugin-framework' ),
			'tabProfiles'    => __( 'Профили', 'woodev-plugin-framework' ),
			'loading'        => __( 'Загрузка…', 'woodev-plugin-framework' ),
			'requestFailed'  => __( 'Не удалось выполнить запрос. Обновите страницу и повторите.', 'woodev-plugin-framework' ),
			'addMapping'     => __( 'Добавить сопоставление', 'woodev-plugin-framework' ),
			'addProfile'     => __( 'Добавить профиль', 'woodev-plugin-framework' ),
			'createFirstMapping' => __( 'Создать первое сопоставление', 'woodev-plugin-framework' ),
			'createShopCategory' => __( 'Создать категорию товаров', 'woodev-plugin-framework' ),
			'shopCategoriesUrl' => 'edit-tags.php?taxonomy=product_cat&post_type=product',
			'createFirstProfile' => __( 'Создать первый профиль', 'woodev-plugin-framework' ),
			'close'          => __( 'Закрыть', 'woodev-plugin-framework' ),
			'deleteMappingTitle' => __( 'Удалить сопоставление?', 'woodev-plugin-framework' ),
			/* translators: {name} is replaced by the view: the mapping's name. */
			'deleteMappingText' => __( 'Сопоставление «{name}» будет удалено. Товары и категории магазина не изменятся.', 'woodev-plugin-framework' ),
			'deleteProfileTitle' => __( 'Удалить профиль?', 'woodev-plugin-framework' ),
			/* translators: {name} is replaced by the view: the profile's name. */
			'deleteProfileText' => __( 'Профиль «{name}» будет удалён. Сопоставления, где его нет, не изменятся.', 'woodev-plugin-framework' ),
			/* translators: {name} is replaced by the view: the profile's name. */
			'profileInUseTitle' => __( 'Профиль «{name}» используется', 'woodev-plugin-framework' ),
			'profileInUseText' => __( 'Он выбран в этих сопоставлениях. Удалить его можно, когда в них будет выбран другой профиль:', 'woodev-plugin-framework' ),
			'backToMappings' => __( '← Все сопоставления', 'woodev-plugin-framework' ),
			'backToProfiles' => __( '← Все профили', 'woodev-plugin-framework' ),
			'newMapping'     => __( 'Новое сопоставление', 'woodev-plugin-framework' ),
			'newProfile'     => __( 'Новый профиль', 'woodev-plugin-framework' ),
			'save'           => __( 'Сохранить', 'woodev-plugin-framework' ),
			'saving'         => __( 'Сохраняем…', 'woodev-plugin-framework' ),
			'delete'         => __( 'Удалить', 'woodev-plugin-framework' ),
			'confirmDelete'  => __( 'Да, удалить', 'woodev-plugin-framework' ),
			'cancel'         => __( 'Отмена', 'woodev-plugin-framework' ),
			'retry'          => __( 'Повторить', 'woodev-plugin-framework' ),
			'savedMapping'   => __( 'Сопоставление сохранено.', 'woodev-plugin-framework' ),
			'savedProfile'   => __( 'Профиль сохранён.', 'woodev-plugin-framework' ),
			'deletedMapping' => __( 'Сопоставление удалено.', 'woodev-plugin-framework' ),
			'deletedProfile' => __( 'Профиль удалён.', 'woodev-plugin-framework' ),
			'copiedMapping'  => __( 'Копия создана. Выберите для неё категории магазина — одна категория не может быть в двух сопоставлениях.', 'woodev-plugin-framework' ),
		];
	}

	/**
	 * Sentences of the mapping editor.
	 *
	 * @return array<string,string>
	 */
	private static function mapping_messages( ?Listing_Noun $listing ): array {
		return [
			'mappingName'         => __( 'Название сопоставления', 'woodev-plugin-framework' ),
			'groupCategories'     => __( 'Категории', 'woodev-plugin-framework' ),
			'shopCategories'      => __( 'Категории вашего магазина', 'woodev-plugin-framework' ),
			'shopCategoriesHelp'  => __( 'Сопоставление действует и на вложенные категории, если у них нет своего. Одна категория может входить только в одно сопоставление.', 'woodev-plugin-framework' ),
			'shopCategoryTaken'   => __( 'Уже входит в сопоставление', 'woodev-plugin-framework' ),
			'marketplaceCategory' => __( 'Категория маркетплейса', 'woodev-plugin-framework' ),
			'categorySearch'      => __( 'Начните вводить название категории', 'woodev-plugin-framework' ),
			'categoryChange'      => __( 'Выбрать другую', 'woodev-plugin-framework' ),
			'categoryUnavailable' => __( 'Этой категории больше нет в каталоге маркетплейса. Выберите другую.', 'woodev-plugin-framework' ),
			'noResults'           => __( 'Ничего не найдено', 'woodev-plugin-framework' ),
			'searching'           => __( 'Поиск…', 'woodev-plugin-framework' ),
			'profile'             => __( 'Профиль выгрузки', 'woodev-plugin-framework' ),
			'profileNone'         => __( 'Не выбрано', 'woodev-plugin-framework' ),
			'attributes'          => __( 'Характеристики', 'woodev-plugin-framework' ),
			'attributesLoading'   => __( 'Загружаем характеристики…', 'woodev-plugin-framework' ),
			'attributesEmpty'     => __( 'Выберите категорию маркетплейса — здесь появятся её характеристики.', 'woodev-plugin-framework' ),
			'columnAttribute'     => __( 'Характеристика', 'woodev-plugin-framework' ),
			'columnSource'        => __( 'Откуда брать', 'woodev-plugin-framework' ),
			'columnValue'         => __( 'Значение', 'woodev-plugin-framework' ),
			'required'            => __( 'обязательная', 'woodev-plugin-framework' ),
			'attributeFilter'     => __( 'Найти характеристику по названию', 'woodev-plugin-framework' ),
			'sourceNone'          => __( 'Не заполнять', 'woodev-plugin-framework' ),
			'sourceFixed'         => __( 'Одно значение для всех', 'woodev-plugin-framework' ),
			'sourceAttribute'     => __( 'Атрибут товара', 'woodev-plugin-framework' ),
			'sourceMeta'          => __( 'Произвольное поле товара', 'woodev-plugin-framework' ),
			'sourceField'         => ( null === $listing ? __( 'Поле карточки товара', 'woodev-plugin-framework' ) : __( 'Поле товара на сайте', 'woodev-plugin-framework' ) ),
			'attributeKey'        => ( null === $listing ? __( 'Название атрибута, как в карточке товара', 'woodev-plugin-framework' ) : __( 'Название атрибута, как на странице товара', 'woodev-plugin-framework' ) ),
			'attributeChoose'     => __( 'Выберите атрибут', 'woodev-plugin-framework' ),
			'attributeCustom'     => __( 'Другой атрибут товара…', 'woodev-plugin-framework' ),
			'metaKey'             => __( 'Название поля', 'woodev-plugin-framework' ),
			'fixedValue'          => __( 'Значение', 'woodev-plugin-framework' ),
			'dictionarySearch'    => __( 'Введите не меньше двух букв и выберите значение', 'woodev-plugin-framework' ),
			'copy'                => __( 'Сделать копию', 'woodev-plugin-framework' ),
			'checkHeading'        => __( 'Проверка товаров', 'woodev-plugin-framework' ),
			'check'               => __( 'Проверить товары этой категории', 'woodev-plugin-framework' ),
			'checking'            => __( 'Проверяем товары…', 'woodev-plugin-framework' ),
			'checkHelp'           => __( 'Проверка сохранённого сопоставления: что помешает выгрузке его товаров.', 'woodev-plugin-framework' ),
			'articlesHeading'     => ( null === $listing ? __( 'Артикулы новых карточек', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Артикулы новых %s', 'woodev-plugin-framework' ), $listing->form( 'of_many' ) ) ),
			'articlesHelp'        => ( null === $listing ? __( 'Какой артикул получит товар, когда для него будет создана карточка. Показано по сохранённому сопоставлению; если у товара есть своя настройка, показан артикул с ней и причина. Товаров, у которых карточка уже есть или отправлялась на маркетплейс, здесь нет.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Какой артикул получит товар при создании %s. Показано по сохранённому сопоставлению. Если у товара есть своя настройка, показан артикул с ней и причина. Здесь только товары, которые ещё не отправлялись на маркетплейс.', 'woodev-plugin-framework' ), $listing->form( 'of_one' ) ) ),
			'articlesMissing'     => __( 'Прочерк — артикул пока не получается. Что мешает, покажет проверка товаров.', 'woodev-plugin-framework' ),
			'articlesLoading'     => __( 'Считаем артикулы…', 'woodev-plugin-framework' ),
			'articlesEmpty'       => ( null === $listing ? __( 'В этом сопоставлении нет товаров, которым нужна новая карточка.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'В этом сопоставлении нет товаров, для которых нужно создать %s.', 'woodev-plugin-framework' ), $listing->form( 'acc' ) ) ),
			'articlesMore'        => __( 'Показать ещё', 'woodev-plugin-framework' ),
			'articlesNoneYet'     => ( null === $listing ? __( 'Среди уже проверенных товаров новые карточки не нужны. Нажмите «Показать ещё», чтобы проверить следующие.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Для уже проверенных товаров не нужно создавать %s. Нажмите «Показать ещё», чтобы проверить следующие.', 'woodev-plugin-framework' ), $listing->form( 'many' ) ) ),
			'columnProduct'       => __( 'Товар', 'woodev-plugin-framework' ),
			'columnVariations'    => __( 'Вариации', 'woodev-plugin-framework' ),
			'columnArticle'       => __( 'Артикул', 'woodev-plugin-framework' ),
		];
	}

	/**
	 * Sentences of the profile editor.
	 *
	 * @return array<string,string>
	 */
	private static function profile_messages(): array {
		return [
			'profileName'          => __( 'Название профиля', 'woodev-plugin-framework' ),
			'sourcesHeading'       => __( 'Откуда брать данные', 'woodev-plugin-framework' ),
			'customFieldKey'       => __( 'Название поля', 'woodev-plugin-framework' ),
			'fallbacksHeading'     => __( 'Запасные размеры и вес', 'woodev-plugin-framework' ),
			'fallbacksHelp'        => __( 'Применяются к товарам, у которых размеры или вес не заполнены. Оставьте пустым, если запасного значения не нужно.', 'woodev-plugin-framework' ),
			'fallbackDimensions'   => __( 'Размеры (Ш × В × Г)', 'woodev-plugin-framework' ),
			'fallbackWidth'        => __( 'Ширина', 'woodev-plugin-framework' ),
			'fallbackHeight'       => __( 'Высота', 'woodev-plugin-framework' ),
			'fallbackDepth'        => __( 'Глубина', 'woodev-plugin-framework' ),
			'fallbackWeight'       => __( 'Вес', 'woodev-plugin-framework' ),
			'unitWeight'           => __( 'Единица веса', 'woodev-plugin-framework' ),
			'unitDimension'        => __( 'Единица размеров', 'woodev-plugin-framework' ),
			'unitDefaultDimension' => self::shop_unit_label( 'woocommerce_dimension_unit', 'cm' ),
			'unitDefaultWeight'    => self::shop_unit_label( 'woocommerce_weight_unit', 'kg' ),
			'groupPrice'           => __( 'Цена', 'woodev-plugin-framework' ),
			'vatRate'              => __( 'Ставка НДС', 'woodev-plugin-framework' ),
			'currencyHeading'      => __( 'Валюта цены', 'woodev-plugin-framework' ),
			'currencyAccount'      => __( 'Как в личном кабинете', 'woodev-plugin-framework' ),
			'currencyRate'         => __( 'Пересчитать по курсу', 'woodev-plugin-framework' ),
			'currencyRateInput'    => __( 'Курс', 'woodev-plugin-framework' ),
			'currencyFixed'        => __( 'Фиксированная валюта (сохранена раньше, форма её не меняет)', 'woodev-plugin-framework' ),
			'currencyFieldKey'     => __( 'Название поля товара', 'woodev-plugin-framework' ),
			'priceOverride'        => __( 'Своё правило цены для этого профиля', 'woodev-plugin-framework' ),
			'priceBase'            => __( 'Какую цену брать', 'woodev-plugin-framework' ),
			'priceMarkupKind'      => __( 'Наценка', 'woodev-plugin-framework' ),
			'priceMarkup'          => __( 'Размер наценки', 'woodev-plugin-framework' ),
			'priceRounding'        => __( 'Округление', 'woodev-plugin-framework' ),
			'priceOldPrice'        => __( 'Старая цена', 'woodev-plugin-framework' ),
			'priceMinPercent'      => __( 'Минимальная цена, % от обычной', 'woodev-plugin-framework' ),
		];
	}

	/**
	 * The «use the shop's unit» choice of a size or weight select, naming the unit the shop has.
	 *
	 * @param string $option   WooCommerce option that holds the unit.
	 * @param string $fallback Unit to name when the option is empty.
	 * @return string E.g. «как в магазине (см)».
	 */
	private static function shop_unit_label( string $option, string $fallback ): string {
		$unit  = (string) get_option( $option, $fallback );

		/* translators: %s: unit of measure the shop uses, e.g. «см» or «кг». */
		return sprintf( __( 'как в магазине (%s)', 'woodev-plugin-framework' ), Profile_Properties::unit_name( $unit ) );
	}
}
