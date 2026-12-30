<?php
/**
 * The definition of the «Товары сайта» table.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Products;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;

use Woodev\Framework\Admin\Records\Records_Definition;
use Woodev\Framework\Admin\Records\Standard_Messages;
use Woodev\Framework\Marketplace\Admin\Shared\Detach_Warning_Text;

defined( 'ABSPATH' ) || exit;

/**
 * Declares the table for the records engine: columns, filters, sorts, the 12 bulk actions and every sentence the page shows. The
 * engine validates the result ({@see \Woodev\Framework\Admin\Records\Records_Definition::from_array()}), so a typo here is a developer
 * error caught on the first request.
 *
 * @since 2.1.4
 */
final class Site_Products_Definition {
	/**
	 * Product capability the write actions ask for.
	 *
	 * @since 2.1.8 Public: a bulk run checks it for the user who started it.
	 */
	public const EDIT = 'edit_products';

	/**
	 * Builds the definition.
	 *
	 * @since 2.1.4
	 *
	 * @param array<int,array{value:string,label:string}> $accounts    Accounts the user may open: the account selector's options.
	 * @param string                                      $marketplace Merchant-facing marketplace name.
	 * @param array<int,array{value:string,label:string}> $categories  Product categories for the filter.
	 * @param string[]                                    $withheld    Action ids the adapter cannot serve (for example linking without the import capability).
	 * @param bool                                        $has_feed       Whether unlinking withdraws the listing from a feed.
	 * @param Listing_Noun|null                           $listing        Custom listing noun.
	 * @param string                                      $detach_warning The adapter's warning of taking a link off ({@see Detach_Warning_Text}), '' for the framework's. Added in 2.1.44.
	 * @param bool                                        $waiting_reset Whether a row that waits for the marketplace may carry its own
	 *                                                              «Сбросить состояние» (since 2.1.45).
	 * @return array<string,mixed>
	 */
	public static function build( array $accounts, string $marketplace, array $categories, array $withheld = [], string $detach_warning = '', bool $waiting_reset = false, bool $has_feed = false, ?Listing_Noun $listing = null ): array {
		$state_options = [];

		foreach ( State_Groups::labels() as $group => $label ) {
			$state_options[] = [
				'value' => $group,
				'label' => $label,
			];
		}

		$filters = [
			[
				'id'    => 'q',
				'label' => __( 'Поиск по названию, артикулу', 'woodev-plugin-framework' ),
				'type'  => 'search',
			],
			[
				'id'      => 'state',
				'label'   => __( 'Состояние', 'woodev-plugin-framework' ),
				'type'    => 'select',
				'options' => $state_options,
				'views'   => true,
			],
			[
				'id'    => 'only_errors',
				'label' => __( 'Только с ошибками', 'woodev-plugin-framework' ),
				'type'  => 'boolean',
			],
		];

		if ( [] !== $categories ) {
			$filters[] = [
				'id'      => 'category',
				'label'   => __( 'Категория', 'woodev-plugin-framework' ),
				'type'    => 'select',
				'options' => $categories,
			];
		}

		return [
			'context'      => [
				'label'   => __( 'Аккаунт', 'woodev-plugin-framework' ),
				'options' => $accounts,
				'default' => (string) ( $accounts[0]['value'] ?? '' ),
			],
			'columns'      => self::columns( $marketplace ),
			'filters'      => $filters,
			'sorts'        => [
				'keys'    => array_keys( Site_Products_Filter::SORTS ),
				'default' => [
					'key'       => 'name',
					'direction' => 'asc',
				],
			],
			'pagination'   => [
				'default_per_page' => 20,
				'per_page_options' => [ 20, 50, 100 ],
				'max_per_page'     => 100,
				'max_selection'    => 200,
			],
			'row_actions'  => array_merge(
				[
					[
						'id'          => 'edit',
						'label'       => __( 'Изменить товар', 'woodev-plugin-framework' ),
						'icon'        => 'edit',
						'effect'      => 'read',
						'interaction' => 'link',
					],
				],
				$waiting_reset ? [ self::waiting_reset( $listing ) ] : []
			),
			'bulk_actions' => self::bulk_actions( $marketplace, $withheld, Detach_Warning_Text::table_scope( Detach_Warning_Text::text( $detach_warning, $marketplace, $listing ), $has_feed, $listing ), $listing ),
			'children'     => [
				'default_per_page' => 20,
				'max_per_page'     => 100,
			],
			'activity'     => [
				'refresh_ms'     => 5000,
				'max_refresh_ms' => 60000,
				'stale_after_ms' => 30000,
				'id_limit'       => 100,
			],
			'messages'     => self::messages( $marketplace, $listing ),
			'analytics'    => null,
		];
	}

	/**
	 * The button of a row that only waits for the marketplace's answer: the same «Сбросить состояние» as the bulk action, for
	 * that one row, with the same window.
	 *
	 * @return array<string,mixed>
	 */
	private static function waiting_reset( ?Listing_Noun $listing ): array {
		return [
			'id'             => Site_Products_Bulk::RESET_ROW,
			'label'          => self::label_of( Site_Products_Bulk::RESET ),
			'icon'           => 'image-rotate',
			'effect'         => 'mutate',
			'interaction'    => 'dialog',
			'scope'          => 'selection',
			'capability'     => self::EDIT,
			'scope_sentence' => ( null === $listing ? __( 'Сбросятся ожидание ответа маркетплейса и ошибка. Если карточка уже создана, товар останется связанным с ней; иначе станет «Не связан». На маркетплейсе ничего не меняется. Забыть карточку можно только через «Снять связь».', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Сбросятся ожидание ответа маркетплейса и ошибка. Если связь %s уже есть, она сохранится. Иначе товар получит статус «Не связан». На маркетплейсе ничего не меняется.', 'woodev-plugin-framework' ), $listing->form( 'with_one' ) ) ),
		];
	}

	/**
	 * «Связать по артикулу»: the account-wide job that matches the cabinet's cards to the shop's products by article. It reaches the
	 * whole shop or, when the table lets the merchant choose, one category with its subcategories — never the ticked rows.
	 *
	 * @since 2.1.5
	 * @since 2.1.8 `$by_category` adds the choice «весь магазин / одна категория».
	 *
	 * @param string|null       $scope_sentence The sentence that names the reach of the job, for a table whose rows cannot be selected. The
	 *                                          products table's own wording (which speaks of the marked products) when omitted.
	 * @param Listing_Noun|null $listing Custom listing noun.
	 * @param bool              $by_category    Whether the dialog asks «весь магазин / одна категория». Only the products table does: the
	 *                                          category list is served by its provider.
	 * @return array<string,mixed>
	 */
	public static function link_by_article( ?string $scope_sentence = null, bool $by_category = false, ?Listing_Noun $listing = null ): array {
		$action = [
			'id'             => Site_Products_Bulk::LINK_BY_ARTICLE,
			'label'          => __( 'Связать по артикулу', 'woodev-plugin-framework' ),
			'preview_label'  => __( 'Проверить связи', 'woodev-plugin-framework' ),
			'confirm_label'  => __( 'Связать', 'woodev-plugin-framework' ),
			'effect'         => 'mutate',
			'interaction'    => 'dialog',
			'scope'          => 'account',
			'capability'     => 'manage_woocommerce',
			'scope_sentence' => $scope_sentence ?? ( null === $listing ? __( 'Связывание идёт по всему магазину или по одной категории, не только по отмеченным товарам. По артикулу сопоставляются все карточки аккаунта.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Связывание идёт по всему магазину или по одной категории, не только по отмеченным товарам. По артикулу сопоставляются все %s аккаунта.', 'woodev-plugin-framework' ), $listing->form( 'many' ) ) ),
		];

		if ( $by_category ) {
			$action['fields'] = self::link_scope_fields();
		}

		return $action;
	}

	/**
	 * The two fields of «Связать по артикулу»: the switch «Весь магазин» (off by default) and, while it is off, the required category.
	 *
	 * @since 2.1.8
	 * @since 2.1.13 A switch and a required category replaced the select «Где связывать».
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function link_scope_fields(): array {
		return [
			[
				'id'     => Site_Products_Bulk::LINK_WHOLE_SHOP,
				'label'  => __( 'Весь магазин', 'woodev-plugin-framework' ),
				'type'   => 'boolean',
				'toggle' => true,
			],
			[
				'id'             => Site_Products_Bulk::LINK_CATEGORY,
				'label'          => __( 'Категория', 'woodev-plugin-framework' ),
				'type'           => 'select',
				'required'       => true,
				'options_source' => true,
				'searchable'     => true,
				'hidden_when'    => Site_Products_Bulk::LINK_WHOLE_SHOP,
				'placeholder'    => __( 'Начните вводить название категории', 'woodev-plugin-framework' ),
			],
		];
	}

	/**
	 * @param string $marketplace Marketplace name.
	 * @return array<int,array<string,mixed>>
	 */
	private static function columns( string $marketplace ): array {
		return [
			[
				'id'        => 'image',
				'label'     => __( 'Фото', 'woodev-plugin-framework' ),
				'cell_type' => 'stack',
			],
			[
				'id'        => 'name',
				'label'     => __( 'Товар', 'woodev-plugin-framework' ),
				'cell_type' => 'text',
				'sort_key'  => 'name',
				'required'  => true,
			],
			[
				'id'        => 'sku',
				'label'     => __( 'Артикул', 'woodev-plugin-framework' ),
				'cell_type' => 'stack',
				'sort_key'  => 'sku',
			],
			[
				'id'        => 'state',
				'label'     => __( 'Состояние', 'woodev-plugin-framework' ),
				'cell_type' => 'stack',
			],
			[
				'id'        => 'stock',
				'label'     => __( 'Остатки', 'woodev-plugin-framework' ),
				'cell_type' => 'text',
				'sort_key'  => 'stock',
				/* translators: %s: marketplace name. */
				'help'      => sprintf( __( 'Остаток на сайте / остаток на %s. «—» значит, что значения нет: например, товар ещё не выгружен.', 'woodev-plugin-framework' ), $marketplace ),
			],
			[
				'id'        => 'price',
				'label'     => __( 'Цены', 'woodev-plugin-framework' ),
				'cell_type' => 'text',
				'sort_key'  => 'price',
				/* translators: %s: marketplace name. */
				'help'      => sprintf( __( 'Цена на сайте / цена на %s. «—» значит, что значения нет: например, товар ещё не выгружен.', 'woodev-plugin-framework' ), $marketplace ),
			],
			[
				'id'        => 'actions',
				'label'     => __( 'Действия', 'woodev-plugin-framework' ),
				'cell_type' => 'actions',
			],
		];
	}

	/**
	 * The fourteen bulk actions. Each asks for a preview and a confirmation; the preview is the validation report.
	 *
	 * @param string   $marketplace Marketplace name.
	 * @param string[] $withheld    Action ids to leave out.
	 * @param string   $detach_warning What «Снять связь» warns of.
	 * @return array<int,array<string,mixed>>
	 */
	private static function bulk_actions( string $marketplace, array $withheld, string $detach_warning, ?Listing_Noun $listing ): array {
		$export = __( 'Выгрузка', 'woodev-plugin-framework' );
		$sync   = __( 'Синхронизация', 'woodev-plugin-framework' );
		$links  = in_array( Site_Products_Bulk::ARCHIVE, $withheld, true ) ? __( 'Связи', 'woodev-plugin-framework' ) : __( 'Связи и архив', 'woodev-plugin-framework' );
		$actions = [
			self::action( Site_Products_Bulk::EXPORT, self::label_of( Site_Products_Bulk::EXPORT, $listing ), __( 'Товары, прошедшие проверку, уйдут в очередь на отправку. Остальные останутся как есть — исправьте причину и повторите.', 'woodev-plugin-framework' ), $export ),
			self::link_by_article( null, true, $listing ),
			self::action( Site_Products_Bulk::SEND_STOCK, self::label_of( Site_Products_Bulk::SEND_STOCK ), __( 'Текущий остаток с сайта будет отправлен на маркетплейс в ближайшее время.', 'woodev-plugin-framework' ), $export ),
			self::action( Site_Products_Bulk::SEND_PRICE, self::label_of( Site_Products_Bulk::SEND_PRICE ), __( 'Текущая цена с сайта будет отправлена на маркетплейс в ближайшее время.', 'woodev-plugin-framework' ), $export ),
			self::action( Site_Products_Bulk::SYNC_STOCK_ON, self::label_of( Site_Products_Bulk::SYNC_STOCK_ON ), '', $sync ),
			self::action( Site_Products_Bulk::SYNC_STOCK_OFF, self::label_of( Site_Products_Bulk::SYNC_STOCK_OFF ), '', $sync ),
			self::action( Site_Products_Bulk::SYNC_PRICE_ON, self::label_of( Site_Products_Bulk::SYNC_PRICE_ON ), '', $sync ),
			self::action( Site_Products_Bulk::SYNC_PRICE_OFF, self::label_of( Site_Products_Bulk::SYNC_PRICE_OFF ), '', $sync ),
			array_merge(
				self::action( Site_Products_Bulk::SET_WAREHOUSE, self::label_of( Site_Products_Bulk::SET_WAREHOUSE ), __( 'Остатки этих товаров будут отправляться на выбранный склад.', 'woodev-plugin-framework' ), $sync ),
				[
					'fields' => [
						[
							'id'             => 'warehouse',
							'label'          => __( 'Склад', 'woodev-plugin-framework' ),
							'type'           => 'select',
							'required'       => true,
							'options_source' => true,
						],
					],
				]
			),
			self::action(
				Site_Products_Bulk::PULL_PRICES,
				self::label_of( Site_Products_Bulk::PULL_PRICES ),
				/* translators: %s: marketplace name. */
				( null === $listing ? sprintf( __( 'Цены созданных карточек будут прочитаны с %s и записаны в товары сайта: цена на сайте заменится ценой с маркетплейса. Действие разовое, настройка направления цен не меняется.', 'woodev-plugin-framework' ), $marketplace ) : sprintf( /* translators: 1: listing noun, 2: marketplace name. */ __( 'Цены %1$s будут прочитаны с %2$s и заменят цены товаров на сайте. Действие разовое, настройка направления цен не меняется.', 'woodev-plugin-framework' ), $listing->form( 'of_many' ), $marketplace ) ),
				$sync
			),
			array_merge(
				self::action(
					Site_Products_Bulk::ARCHIVE,
					self::label_of( Site_Products_Bulk::ARCHIVE ),
					/* translators: %s: marketplace name. */
					( null === $listing ? sprintf( __( 'Остаток на маркетплейсе станет нулевым, затем карточка уйдёт в архив %s. Товар на сайте не меняется.', 'woodev-plugin-framework' ), $marketplace ) : sprintf( /* translators: 1: listing noun, 2: marketplace name. */ __( 'Остаток на маркетплейсе станет нулевым, затем %1$s уйдёт в архив %2$s. Товар на сайте не меняется.', 'woodev-plugin-framework' ), $listing->form( 'one' ), $marketplace ) ),
					$links
				),
				[ 'tone' => 'danger' ]
			),
			array_merge(
				self::action( Site_Products_Bulk::DETACH, self::label_of( Site_Products_Bulk::DETACH ), mb_substr( $detach_warning, 0, Records_Definition::MAX_STRING_LENGTH ), $links ),
				[ 'tone' => 'danger' ]
			),
			self::action( Site_Products_Bulk::RESET, self::label_of( Site_Products_Bulk::RESET ), ( null === $listing ? __( 'Сбросятся ожидание ответа маркетплейса и ошибка. Товар с уже созданной карточкой останется в «Создан» или вернётся в него, остальные станут «Не связан». На маркетплейсе ничего не меняется. Забыть карточку можно только через «Снять связь».', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Сбросятся ожидание ответа маркетплейса и ошибка. Товары %s на маркетплейсе получат статус «Создан», остальные — «Не связан». На маркетплейсе ничего не меняется.', 'woodev-plugin-framework' ), $listing->form( 'with_one' ) ) ), $links ),
			self::action( Site_Products_Bulk::RESET_PRICE, self::label_of( Site_Products_Bulk::RESET_PRICE ), __( 'У товаров своя цена для маркетплейса будет удалена: цена снова считается по правилу аккаунта. Цены на сайте не меняются.', 'woodev-plugin-framework' ), $links ),
		];

		$actions = array_merge( $actions, self::run_actions() );

		return array_values(
			array_filter(
				$actions,
				static function ( array $action ) use ( $withheld ): bool {
					return ! in_array( $action['id'], $withheld, true );
				}
			)
		);
	}

	/**
	 * A selection action that previews and then confirms.
	 *
	 * @param string $id       Action id.
	 * @param string $label    Label.
	 * @param string $sentence Sentence under the title of the confirmation window, empty for none.
	 * @param string $group    Heading the action is listed under in the toolbar's select, empty for none.
	 * @return array<string,mixed>
	 */
	private static function action( string $id, string $label, string $sentence = '', string $group = '' ): array {
		return [
			'id'             => $id,
			'label'          => $label,
			'group'          => $group,
			'effect'         => 'mutate',
			'interaction'    => 'dialog',
			'scope'          => 'selection',
			'capability'     => self::EDIT,
			'scope_sentence' => $sentence,
			'all_matching'   => true,
		];
	}

	/**
	 * The merchant's name of a bulk action: the toolbar's label, and the name the account line gives a run.
	 *
	 * @since 2.1.8
	 *
	 * @param Listing_Noun|null $listing Custom listing noun.
	 * @param string            $action Action id.
	 * @return string The id itself for an action with no label here.
	 */
	public static function label_of( string $action, ?Listing_Noun $listing = null ): string {
		$labels = [
			Site_Products_Bulk::EXPORT        => ( null === $listing ? __( 'Экспортировать / Обновить карточку', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Экспортировать / Обновить %s', 'woodev-plugin-framework' ), $listing->form( 'acc' ) ) ),
			Site_Products_Bulk::SEND_STOCK    => __( 'Отправить остатки', 'woodev-plugin-framework' ),
			Site_Products_Bulk::SEND_PRICE    => __( 'Отправить цены', 'woodev-plugin-framework' ),
			Site_Products_Bulk::SYNC_STOCK_ON => __( 'Включить синхронизацию остатков', 'woodev-plugin-framework' ),
			Site_Products_Bulk::SYNC_STOCK_OFF => __( 'Выключить синхронизацию остатков', 'woodev-plugin-framework' ),
			Site_Products_Bulk::SYNC_PRICE_ON => __( 'Включить синхронизацию цен', 'woodev-plugin-framework' ),
			Site_Products_Bulk::SYNC_PRICE_OFF => __( 'Выключить синхронизацию цен', 'woodev-plugin-framework' ),
			Site_Products_Bulk::SET_WAREHOUSE => __( 'Выбрать склад', 'woodev-plugin-framework' ),
			Site_Products_Bulk::ARCHIVE       => __( 'Архивировать', 'woodev-plugin-framework' ),
			Site_Products_Bulk::DETACH        => __( 'Снять связь', 'woodev-plugin-framework' ),
			Site_Products_Bulk::RESET         => __( 'Сбросить состояние', 'woodev-plugin-framework' ),
			Site_Products_Bulk::RESET_PRICE   => __( 'Сбросить свою цену', 'woodev-plugin-framework' ),
			Site_Products_Bulk::PULL_PRICES   => __( 'Загрузить цены', 'woodev-plugin-framework' ),
			// The run of «Импортировать» on the «Карточки на маркетплейсе» table shares the account's one run slot, so a refusal on this
			// table names it too (an action of the other table, which this definition does not declare).
			Remote_Cards_Definition::IMPORT_SELECTED => __( 'Импортировать', 'woodev-plugin-framework' ),
		];

		return $labels[ $action ] ?? $action;
	}

	/**
	 * The two buttons of a bulk run's account line, declared as account actions the line runs with the id of the run it shows: they
	 * carry a required `hidden` field, so the toolbar never draws them on their own (#1795).
	 *
	 * «Остановить» stops the run; «Подробнее» is read-only and shows the stored report through the preview contract.
	 *
	 * @since 2.1.8
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function run_actions(): array {
		$run = [
			[
				'id'       => Site_Products_Bulk::RUN_FIELD,
				'label'    => __( 'Запуск', 'woodev-plugin-framework' ),
				'type'     => 'hidden',
				'required' => true,
			],
		];

		return [
			[
				'id'             => Site_Products_Bulk::RUN_STOP,
				'label'          => __( 'Остановить', 'woodev-plugin-framework' ),
				'effect'         => 'mutate',
				'interaction'    => 'dialog',
				'scope'          => 'account',
				'capability'     => self::EDIT,
				'scope_sentence' => __( 'Обработка остановится после текущей части. То, что уже поставлено в очередь, будет отправлено.', 'woodev-plugin-framework' ),
				'fields'         => $run,
			],
			[
				'id'             => Site_Products_Bulk::RUN_REPORT,
				'label'          => __( 'Подробнее', 'woodev-plugin-framework' ),
				'effect'         => 'read',
				'interaction'    => 'dialog',
				'scope'          => 'account',
				'capability'     => self::EDIT,
				'scope_sentence' => __( 'Итог действия по фильтру: что сделано и что пропущено.', 'woodev-plugin-framework' ),
				'fields'         => $run,
			],
			[
				'id'             => Site_Products_Bulk::RUN_HIDE,
				'label'          => __( 'Скрыть', 'woodev-plugin-framework' ),
				'effect'         => 'mutate',
				'interaction'    => 'dialog',
				'scope'          => 'account',
				'capability'     => self::EDIT,
				'skip_preview'   => true,
				'scope_sentence' => __( 'Строка о законченном действии исчезнет с обеих вкладок товаров.', 'woodev-plugin-framework' ),
				'fields'         => $run,
			],
		];
	}

	/**
	 * Every sentence the page shows. The shell, the action dialog and the activity part read their strings from here.
	 *
	 * @param string $marketplace Marketplace name.
	 * @return array<string,string>
	 */
	private static function messages( string $marketplace, ?Listing_Noun $listing ): array {
		return array_merge(
			self::shell_messages( $marketplace, $listing ),
			Standard_Messages::bulk(),
			Standard_Messages::matching( __( 'товары', 'woodev-plugin-framework' ) ),
			Standard_Messages::views(),
			Standard_Messages::pager(),
			self::action_messages(),
			[
				// A ticked variable product is counted as all its variations.
				'action_requested' => __( 'Всего с вариациями', 'woodev-plugin-framework' ),
			]
		);
	}

	/**
	 * The sentences of the table itself.
	 *
	 * @param string $marketplace Marketplace name.
	 * @return array<string,string>
	 */
	private static function shell_messages( string $marketplace, ?Listing_Noun $listing ): array {
		return [
			/* translators: %s: marketplace name. */
			'description'           => null === $listing
				? sprintf( __( 'На этой странице отображаются товары вашего магазина и их состояние на %s. Отсюда товары можно выгрузить на маркетплейс, обновить остатки и цены или связать с уже существующими карточками.', 'woodev-plugin-framework' ), $marketplace )
				: sprintf( /* translators: 1: marketplace name, 2: plural listing noun. */ __( 'На этой странице отображаются товары вашего магазина и их состояние на %1$s. Отсюда товары можно выгрузить на маркетплейс, обновить остатки и цены или связать с записями на маркетплейсе. Здесь также показаны %2$s по каждому товару.', 'woodev-plugin-framework' ), $marketplace, $listing->form( 'many', true ) ),
			'empty'                 => __( 'Товаров не найдено. Добавьте аккаунт в настройках или измените фильтры.', 'woodev-plugin-framework' ),
			'empty_filtered'        => __( 'По этим фильтрам товаров нет.', 'woodev-plugin-framework' ),
			'error'                 => __( 'Не удалось загрузить товары. Повторите чуть позже.', 'woodev-plugin-framework' ),
			'retry'                 => __( 'Повторить', 'woodev-plugin-framework' ),
			'reset_filters'         => __( 'Сбросить фильтры', 'woodev-plugin-framework' ),
			'expand_column'         => __( 'Варианты', 'woodev-plugin-framework' ),
			'expand'                => __( 'Показать варианты', 'woodev-plugin-framework' ),
			'collapse'              => __( 'Скрыть варианты', 'woodev-plugin-framework' ),
			'children_loading'      => __( 'Загружаем варианты…', 'woodev-plugin-framework' ),
			'children_more'         => __( 'Показать ещё варианты', 'woodev-plugin-framework' ),
			'actions_column'        => __( 'Действия', 'woodev-plugin-framework' ),
			'select_all'            => __( 'Выбрать все товары на странице', 'woodev-plugin-framework' ),
			'select_row'            => __( 'Выбрать', 'woodev-plugin-framework' ),
			'selection_limit'       => __( 'Выбрано предельное число товаров. Выполните действие и выберите остальные.', 'woodev-plugin-framework' ),
			'filter_any'            => __( 'Любое', 'woodev-plugin-framework' ),
			'per_page'              => __( 'Товаров на странице', 'woodev-plugin-framework' ),
			'activity_stale'        => __( 'Данные о ходе работы устарели: обновляем.', 'woodev-plugin-framework' ),
			'activity_failed'       => __( 'Не удаётся получить ход работы. Попробуем ещё раз.', 'woodev-plugin-framework' ),
		];
	}

	/**
	 * The sentences of the action dialog (the preview, the confirmation, the result), the same on every table of the page.
	 *
	 * @since 2.1.5
	 *
	 * @return array<string,string>
	 */
	public static function action_messages(): array {
		return [
			'action_cancel'         => __( 'Отмена', 'woodev-plugin-framework' ),
			'action_close'          => __( 'Закрыть', 'woodev-plugin-framework' ),
			'action_preview'        => __( 'Проверить', 'woodev-plugin-framework' ),
			'action_planning'       => __( 'Проверяем товары…', 'woodev-plugin-framework' ),
			'action_applying'       => __( 'Выполняем…', 'woodev-plugin-framework' ),
			'action_retry'          => __( 'Повторить', 'woodev-plugin-framework' ),
			'action_requested'      => __( 'Выбрано', 'woodev-plugin-framework' ),
			'action_eligible'       => __( 'Будет обработано', 'woodev-plugin-framework' ),
			'action_skipped'        => __( 'Пропущено', 'woodev-plugin-framework' ),
			'action_accepted'       => __( 'Принято', 'woodev-plugin-framework' ),
			'action_failed'         => __( 'Не удалось', 'woodev-plugin-framework' ),
			'action_status_done'    => __( 'Готово.', 'woodev-plugin-framework' ),
			'action_status_partial' => __( 'Выполнено частично: причины перечислены ниже.', 'woodev-plugin-framework' ),
			'action_status_queued'  => __( 'Принято в работу. Ход работы виден в столбце «Состояние».', 'woodev-plugin-framework' ),
			'action_status_failed'  => __( 'Ничего не выполнено: причины перечислены ниже.', 'woodev-plugin-framework' ),
			'action_group_skipped'  => __( 'Пропущено', 'woodev-plugin-framework' ),
			'action_group_failed'   => __( 'Не удалось', 'woodev-plugin-framework' ),
			'action_group_warning'  => __( 'С предупреждением', 'woodev-plugin-framework' ),
			'action_warnings'       => __( 'Предупреждения', 'woodev-plugin-framework' ),
			'action_recovery'       => __( 'Ответа нет: действие могло выполниться. Мы обновили таблицу — проверьте состояние товаров.', 'woodev-plugin-framework' ),
			'action_error'          => __( 'Не удалось выполнить запрос. Повторите чуть позже.', 'woodev-plugin-framework' ),
			'action_choose'         => __( 'Не выбрано', 'woodev-plugin-framework' ),
			'action_options_more'   => __( 'Показать ещё', 'woodev-plugin-framework' ),
			'action_options_error'  => __( 'Не удалось загрузить список.', 'woodev-plugin-framework' ),
			'action_options_loading' => __( 'Загружаем список…', 'woodev-plugin-framework' ),
			'action_options_empty'   => __( 'Ничего не найдено', 'woodev-plugin-framework' ),
		];
	}
}
