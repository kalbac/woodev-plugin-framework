<?php
/**
 * The «Карточки на маркетплейсе» table of the records engine.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Products;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;

use Woodev\Framework\Admin\Records\Action_State_Exception;
use Woodev\Framework\Admin\Records\Activity_Normalizer;
use Woodev\Framework\Admin\Records\Applies_To_Matching;
use Woodev\Framework\Admin\Records\Provides_Field_Options;
use Woodev\Framework\Admin\Records\Records_Provider;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Pages\Mappings\Shop_Categories;
use Woodev\Framework\Marketplace\Admin\Shared\Date_Text;
use Woodev\Framework\Marketplace\Admin\Shared\Link_Notes;
use Woodev\Framework\Marketplace\Admin\Shared\Russian_Plural;
use Woodev\Framework\Marketplace\Data\Link_Report_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Card_Store;
use Woodev\Framework\Marketplace\Jobs\Import_Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * The cards the marketplace has in the cabinet, as a records provider: the list the «Обновить список» job stored, each card marked with
 * the product that carries its article. It is the small coordinator: filtering and paging are in {@see Remote_Cards_Query}, rows in
 * {@see Remote_Cards_Rows}, the product picker in {@see Remote_Cards_Products} and the actions in {@see Remote_Cards_Actions}. The «Показать → Похожие артикулы» view lists the
 * near-match report of the last «Связать по артикулу» run instead of the cards ({@see Link_Report_Store}).
 *
 * For a marketplace that sells units a card with several of them is one row that expands into its units
 * ({@see Remote_Cards_Units}); filtering, paging and the counts then go by card.
 *
 * **A read of this table never calls the marketplace.** It reads the stored list ({@see Wpdb_Card_Store}, which the refresh job, the
 * daily run and the card notifications fill) and our link table, one SQL page at a time; the way to a fresh list is the guarded job
 * «Обновить список».
 *
 * @since 2.1.5
 */
final class Remote_Cards_Provider implements Records_Provider, Provides_Field_Options, Applies_To_Matching {
	/**
	 * Table id: the products page declares `tables => [ 'products', 'remote_cards' ]`.
	 */
	public const TABLE = 'remote_cards';

	/**
	 * @var Wpdb_Account_Store
	 */
	private $accounts;

	/**
	 * The cabinet currency by account id, read once per request.
	 *
	 * @var array<int,string>
	 */
	private $currencies = [];

	/**
	 * @var Wpdb_Card_Store
	 */
	private $cards;

	/**
	 * @var Link_Report_Store
	 */
	private $reports;

	/**
	 * @var Remote_Cards_Rows
	 */
	private $rows;

	/**
	 * @var Remote_Cards_Products
	 */
	private $products;

	/**
	 * @var Remote_Cards_Actions
	 */
	private $actions;

	/**
	 * `adapter_id`, `marketplace` (merchant-facing name) and `detach_warning` (the adapter's warning of taking a link off, else '').
	 *
	 * @var array{adapter_id:string,marketplace:string,detach_warning:string,has_feed:bool,listing:Listing_Noun|null}
	 */
	private $config;

	/**
	 * Reads the articles being imported; null when the adapter cannot import cards.
	 *
	 * @var Import_Scheduler|null
	 */
	private $importer;

	/**
	 * Returns the Unix time: the account line shows a finished run for a day.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Builds the card rows of a marketplace that sells units; null for any other.
	 *
	 * @var Remote_Cards_Units|null
	 */
	private $units;

	/**
	 * What the plugin says about a link; null when it keeps no notes.
	 *
	 * @var Link_Notes|null
	 */
	private $notes;

	/**
	 * Creates the provider.
	 *
	 * @since 2.1.5
	 * @since 2.1.23 `$units`.
	 * @since 2.1.24 `$notes`.
	 *
	 * @param Wpdb_Account_Store      $accounts  Accounts.
	 * @param Wpdb_Card_Store         $cards     The stored list of the cabinet's cards.
	 * @param Link_Report_Store       $reports   The last link run's summary and near-match report.
	 * @param Remote_Cards_Rows       $rows      Row builder.
	 * @param Remote_Cards_Products   $products  The shop's products.
	 * @param Remote_Cards_Actions    $actions   The table's actions.
	 * @param array<string,mixed>     $config    `adapter_id` and `marketplace`; `detach_warning` (since 2.1.44) for an adapter that words it.
	 * @param Import_Scheduler|null   $importer  Reads the import queue; null when the adapter cannot import cards, and the table then offers no «Импортировать».
	 * @param callable|null           $clock     Returns the Unix time; the system clock when null.
	 * @param Remote_Cards_Units|null $units   Card rows over units, for an adapter that sells them.
	 * @param Link_Notes|null         $notes   What the plugin says about a link, shown at the card's state badge.
	 */
	public function __construct( Wpdb_Account_Store $accounts, Wpdb_Card_Store $cards, Link_Report_Store $reports, Remote_Cards_Rows $rows, Remote_Cards_Products $products, Remote_Cards_Actions $actions, array $config, ?Import_Scheduler $importer = null, ?callable $clock = null, ?Remote_Cards_Units $units = null, ?Link_Notes $notes = null ) {
		$this->notes     = $notes;
		$this->units     = $units;
		$this->accounts  = $accounts;
		$this->cards     = $cards;
		$this->reports   = $reports;
		$this->rows      = $rows;
		$this->products  = $products;
		$this->actions   = $actions;
		$this->config    = [
			'adapter_id'  => (string) ( $config['adapter_id'] ?? '' ),
			'marketplace' => (string) ( $config['marketplace'] ?? '' ),
			'detach_warning' => (string) ( $config['detach_warning'] ?? '' ),
			'has_feed'       => (bool) ( $config['has_feed'] ?? false ),
			'listing'        => ( $config['listing'] ?? null ) instanceof Listing_Noun ? $config['listing'] : null,
		];
		$this->importer  = $importer;
		$this->clock     = $clock ?? 'time';
	}

	/**
	 * @since 2.1.5
	 *
	 * @return string
	 */
	public function get_id(): string {
		return self::TABLE;
	}

	/**
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Requested context.
	 * @return array<string,mixed>
	 */
	public function get_definition( array $context ): array {
		return Remote_Cards_Definition::build( $this->account_options(), $this->config['marketplace'], null !== $this->importer, null !== $this->units, $this->config['detach_warning'], $this->config['has_feed'], $this->config['listing'] );
	}

	/**
	 * Every row id must be well formed and name this account. Whether the card is still in the list is the action's business: a card
	 * that has left it is reported as a stale list, with the reason, rather than as an unknown id.
	 *
	 * @since 2.1.5
	 *
	 * @param string               $operation `definition`, `list`, `options`, `activity` or an action id.
	 * @param array<string,string> $context   Resolved context.
	 * @param string[]             $ids       Row ids.
	 * @return bool
	 */
	public function authorize( string $operation, array $context, array $ids ): bool {
		$account_id = $this->account_id( $context );

		foreach ( $ids as $id ) {
			if ( null !== $this->units && null !== Remote_Cards_Ids::card_of( (string) $id, $account_id ) ) {
				continue;
			}

			if ( 'children' === $operation || ( null === Remote_Cards_Ids::key_of( (string) $id, $account_id ) && null === Remote_Cards_Ids::near_of( (string) $id, $account_id ) ) ) {
				return false;
			}
		}

		return 'children' !== $operation || 1 === count( $ids );
	}

	/**
	 * Reads one page of the stored list, filtered, in SQL. Local reads only: the list and the links.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param array<string,mixed>  $query   Validated query.
	 * @return array<string,mixed>
	 */
	public function query( array $context, array $query ): array {
		$account = $this->account( $context );

		if ( null === $account ) {
			return [
				'rows'  => [],
				'total' => 0,
			];
		}

		$filters = (array) ( $query['filters'] ?? [] );

		if ( Remote_Cards_Query::SHOW_NEAR === ( $filters[ Remote_Cards_Definition::SHOW_FILTER ] ?? '' ) ) {
			return $this->near_matches( $account, (string) ( $filters['q'] ?? $query['search'] ?? '' ), (int) $query['page'], (int) $query['per_page'] );
		}

		$loaded = $this->cards->has_list( $account->id() );
		$state  = $this->import_state( $account->id() );
		$search = (string) ( $filters['q'] ?? $query['search'] ?? '' );
		$page   = $loaded ? $this->list_page( $account->id(), Remote_Cards_Query::on_site_flag( (string) ( $filters['on_site'] ?? '' ) ), $search, (int) $query['page'], (int) $query['per_page'], $state ) : [
			'rows'  => [],
			'total' => 0,
		];
		$counts = [
			'on_site'     => 0,
			'not_on_site' => 0,
		];

		if ( $loaded ) {
			$counts = null === $this->units ? $this->cards->on_site_counts( $account->id(), $search ) : $this->cards->card_on_site_counts( $account->id(), $search );
		}

		return [
			'rows'             => $page['rows'],
			'total'            => $page['total'],
			'facets'           => [ 'on_site' => $this->on_site_facets( $counts ) ],
			'account_activity' => $this->account_activity( $account, $state['importing'] ),
			'messages'         => [
				'summary'       => $this->summary( $account->id(), $loaded ),
				'summary_label' => ( null === $this->config['listing'] ? Russian_Plural::pick( $page['total'], __( 'карточка', 'woodev-plugin-framework' ), __( 'карточки', 'woodev-plugin-framework' ), __( 'карточек', 'woodev-plugin-framework' ) ) : Russian_Plural::pick( $page['total'], $this->config['listing']->form( 'one' ), $this->config['listing']->form( 'of_one' ), $this->config['listing']->form( 'of_many' ) ) ),
			] + $this->refreshed_message( $account->id() ) + ( $loaded ? [ 'empty' => ( null === $this->config['listing'] ? __( 'В кабинете нет ни одной карточки.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'В кабинете пока нет %s.', 'woodev-plugin-framework' ), $this->config['listing']->form( 'of_many' ) ) ) ] : [] ),
		];
	}

	/**
	 * One page of the stored list as rows: by article, or by card for a marketplace that sells units.
	 *
	 * @param int                 $account_id Account id.
	 * @param bool|null           $on_site    The «on the site» filter.
	 * @param string              $search     Search text.
	 * @param int                 $page       Page.
	 * @param int                 $per_page   Rows per page.
	 * @param array<string,mixed> $state      {@see self::import_state()}.
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	private function list_page( int $account_id, ?bool $on_site, string $search, int $page, int $per_page, array $state ): array {
		$rows = [];

		if ( null === $this->units ) {
			$found = $this->cards->page( $account_id, $on_site, $search, $page, $per_page );

			foreach ( $this->with_notes( $account_id, $found['cards'] ) as $card ) {
				$rows[] = $this->card_row( $account_id, $card, $state );
			}
		} else {
			$found = $this->cards->card_page( $account_id, $on_site, $search, $page, $per_page );

			foreach ( $this->with_unit_notes( $account_id, $found['cards'] ) as $ref => $units ) {
				$rows[] = $this->unit_card_row( $account_id, (string) $ref, $units, $state );
			}
		}

		return [
			'rows'  => $rows,
			'total' => $found['total'],
		];
	}

	/**
	 * The row of a card of a marketplace that sells units: the unit's own row when the card has one, else the parent row.
	 *
	 * @param int                            $account_id Account id.
	 * @param string                         $ref        Card reference.
	 * @param array<int,array<string,mixed>> $units      Its units.
	 * @param array<string,mixed>            $state      {@see self::import_state()}.
	 * @return array<string,mixed>
	 */
	private function unit_card_row( int $account_id, string $ref, array $units, array $state ): array {
		if ( 1 === count( $units ) ) {
			return $this->card_row( $account_id, $units[0], $state );
		}

		$priced = [];

		foreach ( $units as $unit ) {
			$priced[] = $this->with_currency( $account_id, $unit );
		}

		return $this->units->parent_row( $account_id, $ref, $priced, $state['importing'] );
	}

	/**
	 * The numbers of the «На сайте» view row.
	 *
	 * @param array{on_site:int,not_on_site:int} $counts {@see Wpdb_Card_Store::on_site_counts()}.
	 * @return array<int,array{value:string,label:string,count:int}>
	 */
	private function on_site_facets( array $counts ): array {
		return [
			[
				'value' => Remote_Cards_Query::NOT_ON_SITE,
				'label' => __( 'Нет на сайте', 'woodev-plugin-framework' ),
				'count' => $counts['not_on_site'],
			],
			[
				'value' => Remote_Cards_Query::ON_SITE,
				'label' => __( 'Уже на сайте', 'woodev-plugin-framework' ),
				'count' => $counts['on_site'],
			],
		];
	}

	/**
	 * The units of a card, for a marketplace that sells them; the table of any other has no children.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context   Resolved context.
	 * @param string               $parent_id Row id.
	 * @param array<string,mixed>  $query     Validated query.
	 * @return array<string,mixed>
	 */
	public function get_children( array $context, string $parent_id, array $query ): array {
		$account = null === $this->units ? null : $this->account( $context );
		$ref     = null === $account ? null : Remote_Cards_Ids::card_of( $parent_id, $account->id() );
		$units   = null === $ref ? [] : ( $this->cards->units_of( $account->id(), [ $ref ] )[ $ref ] ?? [] );

		if ( [] === $units ) {
			return [
				'rows'  => [],
				'total' => 0,
			];
		}

		$per_page = max( 1, (int) $query['per_page'] );
		$state    = $this->import_state( $account->id() );
		$rows     = [];

		foreach ( $this->with_notes( $account->id(), array_slice( $units, ( max( 1, (int) $query['page'] ) - 1 ) * $per_page, $per_page ) ) as $unit ) {
			$rows[] = $this->card_row( $account->id(), $unit, $state );
		}

		return [
			'rows'  => $rows,
			'total' => count( $units ),
		];
	}

	/**
	 * The plan of an action. Writes nothing.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param string               $action  Action id.
	 * @param string[]             $ids     Row ids.
	 * @param array<string,mixed>  $payload Validated fields.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the account is gone or the licence is not in force.
	 */
	public function preview( array $context, string $action, array $ids, array $payload ): array {
		return $this->actions->preview( $this->require_account( $context ), $action, $ids, $payload );
	}

	/**
	 * Replans from the current state and does the action.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param string               $action  Action id.
	 * @param string[]             $ids     Row ids.
	 * @param array<string,mixed>  $payload Validated fields.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the account is gone, the licence is not in force or the queue refuses the job.
	 */
	public function apply( array $context, string $action, array $ids, array $payload ): array {
		return $this->actions->apply( $this->require_account( $context ), $action, $ids, $payload );
	}

	/**
	 * The plan of «Импортировать» over every card under the filter: one count and a sentence.
	 *
	 * @since 2.1.10
	 *
	 * @param array<string,string>                             $context Resolved context.
	 * @param string                                           $action  Action id.
	 * @param array{search:string,filters:array<string,mixed>} $query   Validated filter and search.
	 * @param array<string,mixed>                              $payload Validated fields.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the account is gone or the import may not start.
	 */
	public function preview_matching( array $context, string $action, array $query, array $payload ): array {
		return $this->actions->preview_matching( $this->require_account( $context ), $action, $query );
	}

	/**
	 * Starts the import of every card under the filter in the background.
	 *
	 * @since 2.1.10
	 *
	 * @param array<string,string>                             $context Resolved context.
	 * @param string                                           $action  Action id.
	 * @param array{search:string,filters:array<string,mixed>} $query   Validated filter and search.
	 * @param array<string,mixed>                              $payload Validated fields.
	 * @return array<string,mixed>
	 * @throws Action_State_Exception When the account is gone, the import may not start or the queue refuses the run.
	 */
	public function apply_matching( array $context, string $action, array $query, array $payload ): array {
		return $this->actions->apply_matching( $this->require_account( $context ), $action, $query );
	}

	/**
	 * The current rows of the asked ids and the account line: a row's import lock, its import note and where it now stands on the site.
	 * Local reads only: the stored list, the links, the notes and the import queue.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string> $context Resolved context.
	 * @param string[]             $ids     Visible row ids.
	 * @return array<string,mixed>
	 */
	public function get_activity( array $context, array $ids ): array {
		$account = $this->account( $context );

		if ( null === $account ) {
			return [
				'rows'             => [],
				'removed_ids'      => [],
				'account_activity' => Activity_Normalizer::idle_account(),
			];
		}

		$state = $this->import_state( $account->id() );

		return [
			'rows'             => $this->current_rows( $account, $ids, $state ),
			'removed_ids'      => [],
			'account_activity' => $this->account_activity( $account, $state['importing'] ),
		];
	}

	/**
	 * The options of a field the server lists: the categories of «Связать по артикулу», or the product field of «Связать с…» — the
	 * shop's products that match what the merchant typed.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string,string>                             $context Resolved context.
	 * @param string                                           $action  Action id.
	 * @param string                                           $field   Field id.
	 * @param array{row_id:string,search:string,cursor:string} $query   Validated input.
	 * @return array{options:array<int,array{value:string,label:string}>,next_cursor:string|null}
	 */
	public function get_field_options( array $context, string $action, string $field, array $query ): array {
		if ( Site_Products_Bulk::LINK_BY_ARTICLE === $action && Site_Products_Bulk::LINK_CATEGORY === $field ) {
			return Shop_Categories::page( $query['search'], $query['cursor'] );
		}

		return [
			'options'     => $this->products->options( $query['search'] ),
			'next_cursor' => null,
		];
	}

	/**
	 * The account line: «Обновить список» is blocked while its job runs, a pending import is announced, a bulk run says how far it got,
	 * and the actions of closed access parts are blocked.
	 *
	 * @param Account  $account       Account.
	 * @param string[] $importing_ids Articles being imported, read once per request by the caller ({@see self::import_state()}).
	 * @return array<string,mixed> Shape of {@see Activity_Normalizer::account()}.
	 */
	private function account_activity( Account $account, array $importing_ids ): array {
		$declared = [ Remote_Cards_Definition::REFRESH, Site_Products_Bulk::LINK_BY_ARTICLE ];

		if ( null !== $this->importer ) {
			$declared[] = Remote_Cards_Definition::IMPORT;
			$declared[] = Remote_Cards_Definition::IMPORT_SELECTED;
		}

		return Product_Action_Parts::account_line( $account, $this->work_line( $account->id(), $importing_ids ), $declared );
	}

	/**
	 * What is going on with the account's cards.
	 *
	 * @param int      $account_id    Account id.
	 * @param string[] $importing_ids Articles being imported.
	 * @return array<string,mixed> Shape of {@see Activity_Normalizer::account()}.
	 */
	private function work_line( int $account_id, array $importing_ids ): array {
		$line  = $this->actions->run_line( $account_id, (int) call_user_func( $this->clock ) );
		$other = $this->snapshot_and_import_line( $account_id, $this->actions->is_feeding_import( $account_id ) ? [] : $importing_ids ); // Only the feeding import's own line already says that cards are being imported.

		if ( null === $line ) {
			return $other;
		}

		return [
			'active'          => $line['active'] || $other['active'],
			'text'            => trim( $line['text'] . ' ' . $other['text'] ),
			'blocked_actions' => $other['blocked_actions'],
			'actions'         => $line['actions'],
			'observed_at'     => Activity_Normalizer::now(),
		];
	}

	/**
	 * What the account line says about the list's refresh and the imports queued by hand.
	 *
	 * @param int      $account_id    Account id.
	 * @param string[] $importing_ids Articles being imported.
	 * @return array<string,mixed> Shape of {@see Activity_Normalizer::account()}.
	 */
	private function snapshot_and_import_line( int $account_id, array $importing_ids ): array {
		$refreshing = $this->cards->is_refreshing( $account_id );
		$importing  = [] !== $importing_ids;

		if ( ! $refreshing && ! $importing ) {
			return Activity_Normalizer::idle_account();
		}

		$text = [];

		if ( $refreshing ) {
			$text[] = ( null === $this->config['listing'] ? __( 'Список карточек загружается с маркетплейса.', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Список %s загружается с маркетплейса.', 'woodev-plugin-framework' ), $this->config['listing']->form( 'of_many' ) ) );
		}

		if ( $importing ) {
			$text[] = ( null === $this->config['listing'] ? __( 'Импортируем карточки…', 'woodev-plugin-framework' ) : sprintf( /* translators: %s: marketplace listing noun. */ __( 'Импортируем %s…', 'woodev-plugin-framework' ), $this->config['listing']->form( 'many' ) ) );
		}

		return [
			'active'          => true,
			'text'            => implode( ' ', $text ),
			'blocked_actions' => $refreshing ? [ Remote_Cards_Definition::REFRESH ] : [],
			'observed_at'     => Activity_Normalizer::now(),
		];
	}

	/**
	 * What the rows need besides the card: the import notes of the account, by article, and the articles being imported.
	 *
	 * @param int $account_id Account id.
	 * @return array{notes:array<string,array{offer_id:string,text:string,detail:string}>,conflicts:array<string,array<string,mixed>>,importing:string[]}
	 */
	private function import_state( int $account_id ): array {
		$notes = [];

		foreach ( $this->reports->import_notes( $account_id ) as $note ) {
			$notes[ $note['offer_id'] ] = $note;
		}

		return [
			'notes'     => $notes,
			'conflicts' => null === $this->units ? [] : array_column( $this->reports->conflicts( $account_id ), null, 'offer_id' ),
			'importing' => null === $this->importer ? [] : $this->importer->pending_offer_ids( $account_id ),
		];
	}

	private function card_row( int $account_id, array $card, array $state ): array {
		$offer_id = (string) $card['offer_id'];
		$card     = $this->with_currency( $account_id, $card );

		$note     = $state['notes'][ $offer_id ] ?? null;

		// What the last «link by article» run could not settle is said at the card while no product carries it.
		if ( null === $note && isset( $state['conflicts'][ $offer_id ] ) && empty( $card['wc_product_id'] ) ) {
			$note = $this->units->conflict_note( $state['conflicts'][ $offer_id ] );
		}

		return $this->rows->row( $account_id, $card, $note, in_array( $offer_id, $state['importing'], true ) );
	}

	/**
	 * Adds to each card a product carries the note the plugin keeps about its link ({@see Link_Notes}), one question for all of them.
	 *
	 * @param int                                  $account_id Account id.
	 * @param array<array-key,array<string,mixed>> $cards Cards of the stored list.
	 * @return array<array-key,array<string,mixed>> The same cards under the same keys, with `link_note` where there is one.
	 */
	private function with_notes( int $account_id, array $cards ): array {
		$link_ids = array_values( array_filter( array_column( $cards, 'link_id' ) ) );

		if ( null === $this->notes || [] === $link_ids ) {
			return $cards;
		}

		$found = $this->notes->link_notes( $account_id, $link_ids );

		foreach ( $cards as $key => $card ) {
			$cards[ $key ]['link_note'] = $found[ (int) ( $card['link_id'] ?? 0 ) ] ?? null;
		}

		return $cards;
	}

	/**
	 * {@see self::with_notes()} for the units of several cards at once.
	 *
	 * @param int                                          $account_id Account id.
	 * @param array<string,array<int,array<string,mixed>>> $cards      Units by card reference.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function with_unit_notes( int $account_id, array $cards ): array {
		$units = $this->with_notes( $account_id, array_merge( [], ...array_values( $cards ) ) );

		foreach ( $cards as $ref => $own ) {
			$cards[ $ref ] = array_splice( $units, 0, count( $own ) );
		}

		return $cards;
	}

	private function with_currency( int $account_id, array $card ): array {
		if ( ! isset( $this->currencies[ $account_id ] ) ) {
			$health                          = $this->accounts->health( $account_id );
			$this->currencies[ $account_id ] = null === $health ? '' : (string) ( $health->extra()['currency'] ?? '' );
		}

		return '' === $this->currencies[ $account_id ] ? $card : array_merge( $card, [ 'currency' => $this->currencies[ $account_id ] ] );
	}

	/**
	 * The rows of the asked ids that are cards of the stored list, as the table would list them now: one indexed read for all of them.
	 *
	 * @param Account             $account Account.
	 * @param string[]            $ids     Row ids.
	 * @param array<string,mixed> $state   {@see self::import_state()}.
	 * @return array<int,array<string,mixed>> No row for the id of a near-match pair or of a card the list no longer holds.
	 */
	private function current_rows( Account $account, array $ids, array $state ): array {
		$keys = [];
		$refs = [];

		foreach ( $ids as $row_id ) {
			$key = Remote_Cards_Ids::key_of( (string) $row_id, $account->id() );
			$ref = null === $this->units ? null : Remote_Cards_Ids::card_of( (string) $row_id, $account->id() );

			if ( null !== $key ) {
				$keys[] = $key;
			}

			if ( null !== $ref ) {
				$refs[] = $ref;
			}
		}

		$found = $this->cards->find_many( $account->id(), $keys );
		$rows  = [];

		foreach ( [] === $refs ? [] : $this->with_unit_notes( $account->id(), $this->cards->units_of( $account->id(), $refs ) ) as $ref => $units ) {
			$rows[] = $this->unit_card_row( $account->id(), (string) $ref, $units, $state );
		}

		$found = $this->with_notes( $account->id(), $found );

		foreach ( $keys as $key ) {
			if ( isset( $found[ $key ] ) ) {
				$rows[] = $this->card_row( $account->id(), $found[ $key ], $state );
			}
		}

		return $rows;
	}

	/**
	 * The summary line: when the list was last refreshed and how many cards it holds, why the last refresh failed; then the summary
	 * of the last «link by article» run and the number of look-alike pairs that wait.
	 *
	 * @param int  $account_id Account id.
	 * @param bool $loaded     Whether the account has a list.
	 * @return string
	 */
	private function summary( int $account_id, bool $loaded ): string {
		$sentences = [];
		$error     = $this->cards->last_error( $account_id );

		if ( '' !== $error ) {
			/* translators: %s: the reason the list could not be loaded. */
			$sentences[] = sprintf( __( 'Не удалось обновить список: %s', 'woodev-plugin-framework' ), $error );
		}

		if ( $loaded ) {
			$totals      = null === $this->units ? null : $this->cards->card_totals( $account_id );
			$count       = null === $totals ? $this->cards->count( $account_id ) : $totals['cards'];
			$archived    = null === $totals ? $this->cards->archived_count( $account_id ) : $totals['archived'];
			$refreshed   = $this->refreshed_message( $account_id );
			$listing     = $this->config['listing'];
			if ( null !== $listing ) {
				$sentences[] = $archived > 0
					? sprintf( /* translators: 1: listing noun (genitive plural), 2: total, 3: archived count. */ __( 'В списке %1$s: %2$d, из них в архиве — %3$d.', 'woodev-plugin-framework' ), $listing->form( 'of_many' ), $count, $archived )
					: sprintf( /* translators: 1: listing noun (genitive plural), 2: total. */ __( 'В списке %1$s: %2$d.', 'woodev-plugin-framework' ), $listing->form( 'of_many' ), $count );
			} else {
				$sentences[] = $archived > 0
				? sprintf(
					/* translators: 1: number of cards in the list, 2: how many of them are in the marketplace's archive. */
					_n( 'В списке %1$d карточка, из них в архиве — %2$d.', 'В списке карточек: %1$d, из них в архиве — %2$d.', $count, 'woodev-plugin-framework' ),
					$count,
					$archived
				)
				: sprintf(
					/* translators: %d: number of cards in the list. */
					_n( 'В списке %d карточка.', 'В списке карточек: %d.', $count, 'woodev-plugin-framework' ),
					$count
				);
			}

			if ( [] !== $refreshed ) {
				array_unshift( $sentences, $refreshed['refreshed_at'] . '.' );
			}
		}

		$sentences[] = Remote_Cards_Summary::last_run( $this->reports->last_run( $account_id ), $this->config['listing'] );
		$sentences[] = Remote_Cards_Summary::waiting( count( $this->reports->near_matches( $account_id ) ) );

		return implode( ' ', array_filter( $sentences ) );
	}

	/**
	 * «Список обновлён в …»: when the last full refresh finished, for the screen's summary area. No entry before the first one.
	 *
	 * @param int $account_id Account id.
	 * @return array<string,string> `refreshed_at` => the sentence without a final stop, or nothing.
	 */
	private function refreshed_message( int $account_id ): array {
		$at = $this->cards->refreshed_at( $account_id );

		if ( $at <= 0 ) {
			return [];
		}

		return [
			/* translators: 1: date, 2: time the list was last refreshed. */
			'refreshed_at' => sprintf( __( 'Список обновлён %1$s в %2$s', 'woodev-plugin-framework' ), Date_Text::date( $at ), Date_Text::time( $at ) ),
		];
	}

	/**
	 * One page of the near-match report: the pairs of a shop product and a card whose articles look alike, each waiting for the
	 * merchant's answer. A local read of the report the last «Связать по артикулу» run stored.
	 *
	 * @param Account $account  The account the table is open for.
	 * @param string  $search   Search text.
	 * @param int     $page     Page number.
	 * @param int     $per_page Rows per page.
	 * @return array<string,mixed>
	 */
	private function near_matches( Account $account, string $search, int $page, int $per_page ): array {
		$found = Remote_Cards_Query::near_page( $this->reports->near_matches( $account->id() ), $search, $page, $per_page );

		return [
			'rows'             => array_map(
				function ( array $entry ) use ( $account ): array {
					$entry['card'] = $this->with_currency( $account->id(), (array) ( $entry['card'] ?? [] ) );

					return $this->rows->near_row( $account->id(), $entry );
				},
				$found['entries']
			),
			'total'            => $found['total'],
			'account_activity' => $this->account_activity( $account, $this->import_state( $account->id() )['importing'] ),
			'messages'         => [
				'summary'       => trim( Remote_Cards_Summary::near_explained() . ' ' . Remote_Cards_Summary::last_run( $this->reports->last_run( $account->id() ), $this->config['listing'] ) ),
				'summary_label' => ( null === $this->config['listing'] ? Russian_Plural::pick( $found['total'], __( 'карточка', 'woodev-plugin-framework' ), __( 'карточки', 'woodev-plugin-framework' ), __( 'карточек', 'woodev-plugin-framework' ) ) : Russian_Plural::pick( $found['total'], $this->config['listing']->form( 'one' ), $this->config['listing']->form( 'of_one' ), $this->config['listing']->form( 'of_many' ) ) ),
			],
		];
	}

	/**
	 * The account selector's options: the enabled accounts of the marketplace.
	 *
	 * @return array<int,array{value:string,label:string}>
	 */
	private function account_options(): array {
		$options = [];

		foreach ( $this->accounts->all( $this->config['adapter_id'], true ) as $account ) {
			$options[] = [
				'value' => (string) $account->id(),
				'label' => '' === $account->name() ? '#' . $account->id() : $account->name(),
			];
		}

		return $options;
	}

	/**
	 * @param array<string,string> $context Resolved context.
	 * @return Account
	 * @throws Action_State_Exception When the account is gone or switched off.
	 */
	private function require_account( array $context ): Account {
		$account = $this->account( $context );

		if ( null === $account ) {
			throw new Action_State_Exception( __( 'Аккаунт не найден или выключен.', 'woodev-plugin-framework' ) );
		}

		return $account;
	}

	/**
	 * The account the table is open for: enabled, and of this marketplace.
	 *
	 * @param array<string,string> $context Resolved context.
	 * @return Account|null
	 */
	private function account( array $context ): ?Account {
		$id      = $this->account_id( $context );
		$account = $id > 0 ? $this->accounts->get( $id ) : null;

		return null !== $account && $account->is_enabled() && $account->adapter_id() === $this->config['adapter_id'] ? $account : null;
	}

	/**
	 * @param array<string,string> $context Resolved context.
	 * @return int 0 when the table has no account.
	 */
	private function account_id( array $context ): int {
		return (int) ( $context['account_id'] ?? 0 );
	}
}
