<?php
/**
 * Rows of the «Карточки на маркетплейсе» table.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Products;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;

use Woodev\Framework\Admin\Records\Activity_Normalizer;
use Woodev\Framework\Admin\Records\Row_Normalizer;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Diagnostics\Logging;
use Woodev\Framework\Marketplace\Admin\Product\Card_State_Badge;
use Woodev\Framework\Marketplace\Admin\Shared\Link_Note_Badge;
use Woodev\Framework\Marketplace\Catalog\Offer_Id_Likeness;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Flows\Article_Display;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a snapshot card (with the product that carries its article, if any) into a row of the records engine. Plain values only: the
 * engine escapes and types every cell.
 *
 * @since 2.1.5
 */
final class Remote_Cards_Rows {
	/** @var Listing_Noun|null Custom listing noun. */
	private $listing;

	/**
	 * Card tone => the tone of the records engine.
	 *
	 * @var array<string,string>
	 */
	private const TONES = [
		Card_State_Badge::TONE_NEUTRAL => 'neutral',
		Card_State_Badge::TONE_WAIT    => 'info',
		Card_State_Badge::TONE_OK      => 'success',
		Card_State_Badge::TONE_ERROR   => 'danger',
	];

	/**
	 * Names a product for the «На сайте» cell: `function ( int $product_id ): array{title:string,url:string}`; the address is empty when
	 * the product is gone or the user may not edit it.
	 *
	 * @var callable
	 */
	private $describe;

	/**
	 * Decides whether an import note's technical tail is shown. Null: the tail is never shown.
	 *
	 * @var Logging|null
	 */
	private $logging;

	/**
	 * Whether the table offers «Импортировать» (the adapter can import cards): rows are then selectable and carry the action.
	 *
	 * @var bool
	 */
	private $importable;

	/**
	 * The cells that come straight from a card's fields: photo, name (a link to the cabinet), price, stock.
	 *
	 * @var Remote_Cards_Cells
	 */
	private $cells;

	/**
	 * Turns an article into the text of the «Артикул» cell.
	 *
	 * @var Article_Display
	 */
	private $articles;

	/**
	 * Reads an account: `function ( int $account_id ): ?Account`. Null: no action is closed by the account's access.
	 *
	 * @var callable|null
	 */
	private $accounts;

	/**
	 * Accounts read for the rows of this request, by id.
	 *
	 * @var array<int,Account|null>
	 */
	private $read = [];

	/**
	 * Creates the builder.
	 *
	 * @since 2.1.5
	 * @since 2.1.23 `$articles`.
	 * @since 2.1.38 `$accounts`.
	 *
	 * @param callable             $describe   `function ( int $product_id ): array{title:string,url:string}`.
	 * @param Logging|null         $logging    The «Логирование» switch, read when a row is built, so the technical tail of an import note follows it as it is now.
	 * @param bool                 $importable Whether the table offers «Импортировать».
	 * @param callable|null        $card_url  {@see Remote_Card_Address::remote_card_url()}: the address of a card in the seller's cabinet; null when the adapter gives none.
	 * @param Article_Display|null $articles How an article is shown; as it is when null.
	 * @param callable|null        $accounts `function ( int $account_id ): ?Account`: a row action of a closed access part is off.
	 * @param Listing_Noun|null    $listing Custom listing noun.
	 */
	public function __construct( callable $describe, ?Logging $logging = null, bool $importable = false, ?callable $card_url = null, ?Article_Display $articles = null, ?callable $accounts = null, ?Listing_Noun $listing = null ) {
		$this->listing = $listing;
		$this->accounts   = $accounts;
		$this->articles   = $articles ?? new Article_Display();
		$this->describe   = $describe;
		$this->logging    = $logging;
		$this->importable = $importable;
		$this->cells      = new Remote_Cards_Cells( $card_url );
	}

	/**
	 * Builds a row.
	 *
	 * @since 2.1.5
	 *
	 * @param int                                                   $account_id Account id.
	 * @param array<string,mixed>                                   $card       Snapshot card with `wc_product_id` (0 when no product carries it).
	 * @param array{offer_id:string,text:string,detail:string}|null $note       The card's import note, if it has one.
	 * @param bool                                                  $importing  Whether an import of the card is pending or running: the row is then locked.
	 * @return array<string,mixed>
	 */
	public function row( int $account_id, array $card, ?array $note = null, bool $importing = false ): array {
		$offer_id = (string) ( $card['offer_id'] ?? '' );

		return [
			'id'           => Remote_Cards_Ids::row_id( $account_id, $offer_id ),
			'revision'     => '',
			'cells'        => [
				'image'    => $this->cells->image( $card ),
				'name'     => $this->unit_name( $card, $offer_id, $card ),
				'offer_id' => $this->articles->text( $offer_id, $card ),
				'state'    => $this->state( $card, $this->note_lines( $note ) ),
				'price'    => $this->cells->price( $card ),
				'stock'    => $this->cells->stock( $card ),
				'on_site'  => $this->on_site( (int) ( $card['wc_product_id'] ?? 0 ) ),
			],
			'actions'      => $this->within_access( $account_id, $this->actions( $card, $importing ) ),
			'selectable'   => $this->importable,
			'has_children' => false,
			'activity'     => $importing ? self::importing_activity( $this->listing ) : Activity_Normalizer::idle(),
		];
	}

	/**
	 * Switches off, with the reason, the row actions that need a part of the account's access which is closed.
	 *
	 * @since 2.1.38
	 *
	 * @param int                            $account_id Account id.
	 * @param array<int,array<string,mixed>> $actions    Row actions.
	 * @return array<int,array<string,mixed>>
	 */
	public function within_access( int $account_id, array $actions ): array {
		$account = $this->account( $account_id );

		if ( null === $account ) {
			return $actions;
		}

		foreach ( $actions as $index => $action ) {
			$refusal = Product_Action_Parts::refusal( $account, (string) $action['id'] );

			if ( null !== $refusal ) {
				$actions[ $index ]['enabled'] = false;
				$actions[ $index ]['reason']  = $refusal;
			}
		}

		return $actions;
	}

	/**
	 * The name cell of a unit's row: the card's name and, under it, what tells this unit from the card's others — their names are the same.
	 *
	 * @param array<string,mixed> $card     Card.
	 * @param string              $offer_id The unit's article.
	 * @param array<string,mixed> $stored   The card the article is read from, [] to read it from the article alone.
	 * @return array<int,array<string,mixed>>|null Null when there is neither.
	 */
	private function unit_name( array $card, string $offer_id, array $stored = [] ): ?array {
		$lines = array_merge(
			$this->cells->name( $card ) ?? [],
			Remote_Cards_Cells::unit_lines( $this->articles->shown( $offer_id, $stored )->unit() )
		);

		return [] === $lines ? null : $lines;
	}

	/**
	 * The activity of a row whose card is being imported: it is locked, and neither the row's «Импортировать» nor «Связать с…» may run. The bulk
	 * action is not blocked: it would go grey for a whole selection because of one locked row, and the plan already skips such a card with its own reason.
	 *
	 * @param Listing_Noun|null $listing Custom listing noun.
	 * @return array<string,mixed> Shape of {@see Activity_Normalizer::row()}.
	 */
	public static function importing_activity( ?Listing_Noun $listing = null ): array {
		return [
			'locked'          => true,
			'reason'          => self::locked_reason( $listing ),
			'blocked_actions' => [ Remote_Cards_Definition::IMPORT, Remote_Cards_Definition::LINK_TO ],
			'processes'       => [
				[
					'id'    => 'import',
					'state' => 'running',
					'label' => __( 'Импортируется', 'woodev-plugin-framework' ),
				],
			],
			'observed_at'     => Activity_Normalizer::now(),
		];
	}

	/**
	 * Builds a row of the near-match report: the card, the product it looks like, and the two answers.
	 *
	 * @since 2.1.5
	 *
	 * @param int                 $account_id Account id.
	 * @param array<string,mixed> $entry      Report entry: `wc_product_id`, `wc_sku`, `relation`, `card`.
	 * @return array<string,mixed>
	 */
	public function near_row( int $account_id, array $entry ): array {
		$card       = (array) ( $entry['card'] ?? [] );
		$offer_id   = (string) ( $card['offer_id'] ?? '' );
		$product_id = (int) ( $entry['wc_product_id'] ?? 0 );

		return [
			'id'           => Remote_Cards_Ids::near_row_id( $account_id, $offer_id, $product_id ),
			'revision'     => '',
			'cells'        => [
				'image'    => $this->cells->image( $card ),
				'name'     => $this->unit_name( $card, $offer_id ),
				'offer_id' => $this->articles->text( $offer_id ),
				'state'    => $this->state( array_merge( $card, [ 'details_ok' => true ] ) ),
				'price'    => $this->cells->price( $card ),
				'stock'    => $this->cells->stock( $card ),
				'on_site'  => array_merge(
					$this->on_site( $product_id ),
					[
						[
							'type'  => 'text',
							/* translators: %s: the article of the shop product. */
							'value' => sprintf( __( 'Артикул на сайте: %s', 'woodev-plugin-framework' ), (string) ( $entry['wc_sku'] ?? '' ) ),
						],
						[
							'type'  => 'text',
							'value' => self::relation_label( (string) ( $entry['relation'] ?? '' ) ),
						],
					]
				),
			],
			'actions'      => [
				[
					'id'      => Remote_Cards_Definition::NEAR_CONFIRM,
					'enabled' => true,
					'reason'  => '',
				],
				[
					'id'      => Remote_Cards_Definition::NEAR_DISMISS,
					'enabled' => true,
					'reason'  => '',
				],
			],
			'selectable'   => false,
			'has_children' => false,
		];
	}

	/**
	 * @since 2.1.23 Public: the parent row of a card with several units says it too.
	 *
	 * @param Listing_Noun|null $listing Custom listing noun.
	 * @return string Why a card that is being imported takes no action.
	 */
	public static function locked_reason( ?Listing_Noun $listing = null ): string {
		return ( null === $listing ? __( 'Карточка сейчас импортируется — дождитесь результата.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( '%s сейчас импортируется — дождитесь результата.', 'woodev-plugin-framework' ), $listing->form( 'one', true ) ) );
	}

	/**
	 * Reads an account once per request.
	 *
	 * @param int $account_id Account id.
	 * @return Account|null
	 */
	private function account( int $account_id ): ?Account {
		if ( null === $this->accounts ) {
			return null;
		}

		if ( ! array_key_exists( $account_id, $this->read ) ) {
			$this->read[ $account_id ] = call_user_func( $this->accounts, $account_id );
		}

		return $this->read[ $account_id ];
	}

	/**
	 * The card's last import note, as lines of its state badge's tooltip. The sentence is stored whole; the technical tail is stored apart
	 * and asked from the «Логирование» switch only now, so turning the switch on or off changes this same note both ways.
	 *
	 * @param array{offer_id:string,text:string,detail:string}|null $note The note, if the card has one.
	 * @return string[]
	 */
	private function note_lines( ?array $note ): array {
		if ( null === $note || '' === $note['text'] ) {
			return [];
		}

		$lines  = [ $note['text'] ];
		$detail = null === $this->logging || '' === $note['detail'] ? '' : $this->logging->hint( $note['detail'] );

		if ( '' !== $detail ) {
			$lines[] = $detail;
		}

		return $lines;
	}

	/**
	 * Says how the two articles of a near match differ.
	 *
	 * @param string $relation {@see Offer_Id_Likeness::CASE} or {@see Offer_Id_Likeness::LOOK_ALIKE}.
	 * @return string
	 */
	private static function relation_label( string $relation ): string {
		return Offer_Id_Likeness::CASE === $relation
			? __( 'Артикулы отличаются регистром букв', 'woodev-plugin-framework' )
			: __( 'Артикулы отличаются похожими буквами или цифрами', 'woodev-plugin-framework' );
	}

	/**
	 * The state of the card on the marketplace as ONE badge, like the delivery page's. Everything else about the card's state is its
	 * tooltip: the note the plugin keeps about its link ({@see Link_Note_Badge}), the marketplace's reason for a declined card, the
	 * card's last import note and the marketplace's numbers of the card. A card whose details did not come with the list has no state
	 * to show.
	 *
	 * @param array<string,mixed> $card  Card, with `link_note` when the plugin keeps one.
	 * @param string[]            $notes Lines of the card's import note.
	 * @return array<int,array{type:string,value:mixed}>
	 */
	private function state( array $card, array $notes = [] ): array {
		$lines  = [];
		$reason = trim( (string) ( $card['status_text'] ?? '' ) );

		if ( '' !== $reason && ! empty( $card['details_ok'] ) ) {
			$lines[] = $reason;
		}

		$lines = array_merge( $lines, $notes, $this->cells->id_lines( (array) ( $card['remote_ids'] ?? [] ) ) );

		$badge   = $this->state_badge( $card );
		$tooltip = mb_substr( implode( "\n", $lines ), 0, Row_Normalizer::MAX_TOOLTIP_LENGTH );
		$badge   = '' === $tooltip ? $badge : $badge + [ 'tooltip' => $tooltip ];

		return [
			[
				'type'  => 'badge',
				'value' => Link_Note_Badge::add( $badge, array_filter( [ $card['link_note'] ?? null ] ) ),
			],
		];
	}

	/**
	 * The state of a card as a badge: «Неизвестно» for a card whose details did not come with the list.
	 *
	 * @since 2.1.23
	 *
	 * @param array<string,mixed> $card Card.
	 * @return array{label:string,tone:string}
	 */
	public function state_badge( array $card ): array {
		if ( empty( $card['details_ok'] ) ) {
			return [
				'label' => __( 'Неизвестно', 'woodev-plugin-framework' ),
				'tone'  => 'neutral',
			];
		}

		$state = ! empty( $card['archived'] ) ? Link_Record::STATE_ARCHIVED : (string) ( $card['state'] ?? '' );
		$known = Card_State_Badge::of( $state );

		return [
			'label' => $known['label'],
			'tone'  => self::TONES[ $known['tone'] ] ?? 'neutral',
		];
	}

	/**
	 * The product that carries the article: a link to its edit screen, its name when the user may not open it, or «—».
	 *
	 * @param int $product_id Product or variation id, 0 for none.
	 * @return array<int,array{type:string,value:mixed}>
	 */
	private function on_site( int $product_id ): array {
		if ( $product_id <= 0 ) {
			return [
				[
					'type'  => 'text',
					'value' => '—',
				],
			];
		}

		$product = call_user_func( $this->describe, $product_id );

		return [
			'' === $product['url']
				? [
					'type'  => 'text',
					'value' => $product['title'],
				]
				: [
					'type'  => 'link',
					'value' => [
						'label' => $product['title'],
						'url'   => $product['url'],
					],
				],
		];
	}

	/**
	 * The actions of a card's row, by state. A card a product carries: «Открыть на {marketplace}», «Открыть товар», «Отвязать». A card no
	 * product carries: «Открыть на {marketplace}», «Импортировать» (when the table offers it) and «Связать с товаром…».
	 *
	 * @param array<string,mixed> $card      Card.
	 * @param bool                $importing Whether the card is being imported.
	 * @return array<int,array{id:string,enabled:bool,reason:string,url?:string}>
	 */
	private function actions( array $card, bool $importing ): array {
		$remote = $this->open_remote_actions( $card );

		// A card a product already carries needs nothing done to it: no disabled «Импортировать» and «Связать с…» and no sentence
		// about why they are off.
		if ( (int) ( $card['wc_product_id'] ?? 0 ) > 0 ) {
			$open = $this->open_action( (int) $card['wc_product_id'] );

			return array_merge( $remote, [ $open, $this->unlink_action( $open ) ] );
		}

		$locked = $importing ? self::locked_reason( $this->listing ) : '';
		$link   = $this->link_action( $card );

		if ( $importing ) {
			$link['enabled'] = false;
			$link['reason']  = $locked;
		}

		return array_merge( $remote, $this->importable ? [ $this->import_action( $card, $locked ), $link ] : [ $link ] );
	}

	/**
	 * «Открыть на {marketplace}»: the card in the seller's cabinet. Not offered when the adapter gives no address.
	 *
	 * @since 2.1.23 Public: the parent row of a card with several units offers it too.
	 *
	 * @param array<string,mixed> $card Card.
	 * @return array<int,array{id:string,enabled:bool,reason:string,url:string}>
	 */
	public function open_remote_actions( array $card ): array {
		$url = $this->cells->card_address( $card );

		return '' === $url
			? []
			: [
				[
					'id'      => Remote_Cards_Definition::OPEN_REMOTE,
					'enabled' => true,
					'reason'  => '',
					'url'     => $url,
				],
			];
	}

	/**
	 * «Отвязать»: the site forgets the card. It is open for whoever may edit the product that carries the card.
	 *
	 * @param array{enabled:bool,reason:string} $open «Открыть товар» of the same row: the product's edit right decides both.
	 * @return array{id:string,enabled:bool,reason:string}
	 */
	private function unlink_action( array $open ): array {
		return [
			'id'      => Remote_Cards_Definition::UNLINK,
			'enabled' => $open['enabled'],
			'reason'  => $open['reason'],
		];
	}

	/**
	 * «Открыть товар»: the edit screen of the product that carries the card; off, with its reason, when the user may not edit it.
	 *
	 * @param int $product_id Product or variation id.
	 * @return array{id:string,enabled:bool,reason:string,url?:string}
	 */
	private function open_action( int $product_id ): array {
		$product = call_user_func( $this->describe, $product_id );
		$action  = [
			'id'      => Remote_Cards_Definition::OPEN_PRODUCT,
			'enabled' => '' !== $product['url'],
			'reason'  => '' !== $product['url'] ? '' : __( 'Нет права изменять этот товар.', 'woodev-plugin-framework' ),
		];

		return '' === $product['url'] ? $action : $action + [ 'url' => $product['url'] ];
	}

	/**
	 * «Импортировать» is open for a card no product carries whose details are known and that is not archived; the other cards say why it is not.
	 *
	 * @since 2.1.23 Public: the parent row of a card with several units asks it of each unit.
	 *
	 * @param array<string,mixed> $card   Card.
	 * @param string              $locked Why the card is locked, or '' when it is not.
	 * @return array{id:string,enabled:bool,reason:string}
	 */
	public function import_action( array $card, string $locked ): array {
		$action = [
			'id'      => Remote_Cards_Definition::IMPORT,
			'enabled' => false,
			'reason'  => $locked,
		];

		if ( '' !== $locked ) {
			return $action;
		}

		if ( empty( $card['details_ok'] ) ) {
			$action['reason'] = ( null === $this->listing ? __( 'О карточке нет полных данных. Обновите список.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Нет полных данных %s. Обновите список.', 'woodev-plugin-framework' ), $this->listing->form( 'about_one' ) ) );
		} elseif ( ! empty( $card['archived'] ) || Link_Record::STATE_ARCHIVED === (string) ( $card['state'] ?? '' ) ) {
			$action['reason'] = ( null === $this->listing ? __( 'Карточка в архиве — не импортируем.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( '%s в архиве — пропускаем при импорте.', 'woodev-plugin-framework' ), $this->listing->form( 'one', true ) ) );
		} else {
			$action['enabled'] = true;
		}

		return $action;
	}

	/**
	 * «Связать с…» is open for a card no product carries whose details are known; the other cards say why it is not.
	 *
	 * @param array<string,mixed> $card Card.
	 * @return array{id:string,enabled:bool,reason:string}
	 */
	private function link_action( array $card ): array {
		$action = [
			'id'      => Remote_Cards_Definition::LINK_TO,
			'enabled' => false,
			'reason'  => '',
		];

		if ( empty( $card['details_ok'] ) ) {
			$action['reason'] = ( null === $this->listing ? __( 'О карточке нет полных данных. Обновите список.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Нет полных данных %s. Обновите список.', 'woodev-plugin-framework' ), $this->listing->form( 'about_one' ) ) );
		} else {
			$action['enabled'] = true;
		}

		return $action;
	}
}
