<?php
/**
 * Reads the rows of the «Товары сайта» table.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Products;

use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce products joined to the links of one account. It reads only our tables and WooCommerce's, never the marketplace: the
 * marketplace side of stock and price is what the last readback and the last push stored.
 *
 * A listed product is a simple or a variable one. A simple product has one offer (itself); a variable product has one offer per
 * published variation, so a filter on state or errors finds a variable product when any of its variations matches. Grouped and
 * external products are not listed: a marketplace sells goods that ship, and they have no card to send.
 *
 * Offer shape: `product_id`, `label`, `sku`, `offer_id`, `link_id`, `card_state`, `group` ({@see State_Groups}), `error`,
 * `site_stock`, `stock_pool` (the parent's id when the variation shares the parent's stock, else null), `remote_stock`,
 * `remote_stock_at`, `site_price`, `remote_price`, `warehouse_id`, `sync_stock`, `sync_price` (the last three null when there is no
 * link row).
 *
 * @since 2.1.4
 */
final class Site_Products_Reader {
	/**
	 * Post statuses a merchant sees.
	 */
	private const LISTED_STATUSES = "'publish', 'draft', 'pending', 'private'";

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @var string
	 */
	private $links_table;

	/**
	 * @var string
	 */
	private $sync_table;

	/**
	 * Gives the category and its descendants: `function ( int $term_id ): int[]`.
	 *
	 * @var callable
	 */
	private $category_tree;

	private ?Feed_Item_Store $feed;

	/** @var string Prepared condition for an existing listing outside the local feed. */
	private string $takeover_condition;

	/**
	 * Creates the reader.
	 *
	 * @since 2.1.4
	 *
	 * @param \wpdb                $db            Database.
	 * @param string               $links_table   Full name of the links table.
	 * @param string               $sync_table    Full name of the sync state table.
	 * @param callable|null        $category_tree `function ( int $term_id ): int[]`; the term and its `product_cat` descendants when null.
	 * @param Feed_Item_Store|null $feed Catalogue item errors for file adapters.
	 * @param string               $takeover_condition Prepared candidate condition for opted-in feeds.
	 */
	public function __construct( \wpdb $db, string $links_table, string $sync_table, ?callable $category_tree = null, ?Feed_Item_Store $feed = null, string $takeover_condition = '' ) {
		$this->takeover_condition = $takeover_condition;
		$this->db            = $db;
		$this->links_table   = $links_table;
		$this->sync_table    = $sync_table;
		$this->feed          = $feed;
		$this->category_tree = $category_tree ?? static function ( int $term_id ): array {
			$children = get_term_children( $term_id, 'product_cat' );

			return array_merge( [ $term_id ], is_array( $children ) ? array_map( 'intval', $children ) : [] );
		};
	}

	/**
	 * Reads one page of product ids, sorted and filtered in SQL: the whole result is ordered, not the page.
	 *
	 * @since 2.1.4
	 *
	 * @param Site_Products_Filter $filter   Filters and sort.
	 * @param int                  $page     Page number, from 1.
	 * @param int                  $per_page Rows per page.
	 * @return array{ids:int[],total:int}
	 */
	public function page( Site_Products_Filter $filter, int $page, int $per_page ): array {
		$where = $this->where( $filter );
		$total = $this->count_matching( $where );

		if ( 0 === $total ) {
			return [
				'ids'   => [],
				'total' => 0,
			];
		}

		$ids = $this->db->get_col(
			'SELECT p.ID FROM ' . $this->db->prepare( '%i AS p LEFT JOIN %i AS lk ON lk.product_id = p.ID', $this->db->posts, $this->lookup_table() ) . ' WHERE ' . $where // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Every fragment is prepared.
			. ' ORDER BY ' . $filter->order_by( $this->shown_stock_sql() ) . $this->db->prepare( ' LIMIT %d OFFSET %d', $per_page, max( 0, $page - 1 ) * $per_page )
		);

		return [
			'ids'   => array_map( 'intval', $ids ),
			'total' => $total,
		];
	}

	/**
	 * How many products each state group holds under every other filter of the read (the state itself is not applied): the counts of
	 * the view row. One `COUNT` per group.
	 *
	 * @since 2.1.6
	 *
	 * @param Site_Products_Filter $filter Filters; the state is ignored.
	 * @return array<string,int> Count by group.
	 */
	public function state_counts( Site_Products_Filter $filter ): array {
		$counts = [];

		foreach ( array_keys( State_Groups::labels() ) as $group ) {
			$counts[ $group ] = $this->count_matching( $this->where( $filter->with_state( $group ) ) );
		}

		return $counts;
	}

	/**
	 * How many products pass every filter of the read except the state. A variable product can sit in several state groups, so the
	 * groups may add up to more than this.
	 *
	 * @since 2.1.6
	 *
	 * @param Site_Products_Filter $filter Filters; the state is ignored.
	 * @return int
	 */
	public function count_without_state( Site_Products_Filter $filter ): int {
		return $this->count_matching( $this->where( $filter->with_state( '' ) ) );
	}

	/**
	 * @param string $where Prepared WHERE clause over the alias `p`.
	 * @return int
	 */
	private function count_matching( string $where ): int {
		return (int) $this->db->get_var( 'SELECT COUNT(*) FROM ' . $this->db->prepare( '%i AS p', $this->db->posts ) . ' WHERE ' . $where ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Every fragment is prepared.
	}

	/**
	 * Builds the rows of listed products, each with all its offers.
	 *
	 * @since 2.1.4
	 *
	 * @param int   $account_id Account.
	 * @param int[] $ids        Product ids, in display order.
	 * @return array<int,array<string,mixed>> `id`, `title`, `status`, `sku`, `is_variable`, `offers`.
	 */
	public function rows( int $account_id, array $ids ): array {
		if ( [] === $ids ) {
			return [];
		}

		$products   = $this->products( $ids );
		$variations = $this->with_inherited_stock( $this->variations( $ids ), $products );
		$offers     = $this->offers( $account_id, $products, $variations );
		$rows       = [];

		foreach ( $ids as $id ) {
			if ( ! isset( $products[ $id ] ) ) {
				continue;
			}

			$members = array_filter(
				$variations,
				static function ( array $variation ) use ( $id ): bool {
					return $variation['parent'] === $id;
				}
			);
			$own     = [] === $members ? [ $offers[ $id ] ] : array_values( array_intersect_key( $offers, $members ) );

			$rows[] = [
				'id'          => $id,
				'title'       => $products[ $id ]['title'],
				'status'      => $products[ $id ]['status'],
				'sku'         => $products[ $id ]['sku'],
				'is_variable' => [] !== $members,
				'offers'      => $own,
			];
		}

		return $rows;
	}

	/**
	 * Reads one page of the variations of a variable product, as offers.
	 *
	 * @since 2.1.4
	 *
	 * @param int $account_id Account.
	 * @param int $parent_id  Variable product.
	 * @param int $page       Page number, from 1.
	 * @param int $per_page   Variations per page.
	 * @return array{offers:array<int,array<string,mixed>>,total:int}
	 */
	public function variation_page( int $account_id, int $parent_id, int $page, int $per_page ): array {
		$scope = $this->db->prepare( "p.post_parent = %d AND p.post_type = 'product_variation' AND p.post_status IN ('publish', 'private')", $parent_id ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		$total = (int) $this->db->get_var( 'SELECT COUNT(*) FROM ' . $this->db->prepare( '%i AS p', $this->db->posts ) . ' WHERE ' . $scope ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared here.
		$ids   = $this->db->get_col(
			'SELECT p.ID FROM ' . $this->db->prepare( '%i AS p', $this->db->posts ) . ' WHERE ' . $scope // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared here.
			. $this->db->prepare( ' ORDER BY p.menu_order ASC, p.ID ASC LIMIT %d OFFSET %d', $per_page, max( 0, $page - 1 ) * $per_page )
		);
		$ids   = array_map( 'intval', $ids );

		if ( [] === $ids ) {
			return [
				'offers' => [],
				'total'  => $total,
			];
		}

		return [
			'offers' => array_values( $this->variation_offers( $account_id, $ids ) ),
			'total'  => $total,
		];
	}

	/**
	 * Builds the offers of variations named by their own ids.
	 *
	 * @since 2.1.4
	 *
	 * @param int   $account_id Account.
	 * @param int[] $ids        Variation ids.
	 * @return array<int,array<string,mixed>> Offers by variation id, in the order of the ids; an id that is not a variation is absent.
	 */
	public function variation_offers( int $account_id, array $ids ): array {
		$rows    = array_filter(
			$this->lookup_rows_for( $ids ),
			static function ( array $row ): bool {
				return $row['parent'] > 0;
			}
		);
		$parents = [] === $rows ? [] : $this->products( array_values( array_unique( array_column( $rows, 'parent' ) ) ) );

		return $this->offers( $account_id, [], $this->with_inherited_stock( $rows, $parents ) );
	}

	/**
	 * Tells which of the ids are listed products or published variations, and what each is.
	 *
	 * @since 2.1.4
	 *
	 * @param int[] $ids Product or variation ids.
	 * @return array<int,array{parent:int,is_variation:bool}> Keyed by id; an id that is neither is absent.
	 */
	public function kinds( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$found = $this->db->get_results(
			$this->db->prepare(
				"SELECT p.ID AS id, p.post_parent AS parent, p.post_type AS type FROM %i AS p WHERE (p.post_type = 'product' AND p.post_status IN (" . self::LISTED_STATUSES . ") OR p.post_type = 'product_variation' AND p.post_status IN ('publish', 'private')) AND p.ID IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->db->posts ], $ids )
			),
			'ARRAY_A'
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.
		$kinds = [];

		foreach ( is_array( $found ) ? $found : [] as $row ) {
			$kinds[ (int) $row['id'] ] = [
				'parent'       => (int) $row['parent'],
				'is_variation' => 'product_variation' === $row['type'],
			];
		}

		return $kinds;
	}

	/**
	 * Lists the published variations of variable products.
	 *
	 * @since 2.1.4
	 *
	 * @param int[] $parent_ids Product ids.
	 * @return array<int,int[]> Parent id => its variation ids, in display order; a parent with none is absent.
	 */
	public function variation_ids( array $parent_ids ): array {
		$ids = [];

		foreach ( $this->variations( $parent_ids ) as $id => $variation ) {
			$ids[ $variation['parent'] ][] = $id;
		}

		return $ids;
	}

	/**
	 * How many products pass every filter of the read: the table's own total, and the estimate a bulk run starts with.
	 *
	 * @since 2.1.8
	 *
	 * @param Site_Products_Filter $filter Filters; the sort is not part of a count.
	 * @return int
	 */
	public function count_filtered( Site_Products_Filter $filter ): int {
		return $this->count_matching( $this->where( $filter ) );
	}

	/**
	 * Checks whether a matching run could maintain any previously admitted offers.
	 *
	 * @internal
	 * @since 2.1.67
	 *
	 * @param Site_Products_Filter $filter Current account and product selection.
	 * @return bool
	 */
	public function has_admitted_offers( Site_Products_Filter $filter ): bool {
		return null !== $this->feed && $this->has_matching_offer( $filter, $this->feed->offer_has_admission() );
	}

	/**
	 * Checks whether a filtered export can reach an existing listing outside the feed.
	 *
	 * @internal
	 * @since 2.1.73
	 * @param Site_Products_Filter $filter Current account and product selection.
	 * @return bool
	 */
	public function has_takeover_candidates( Site_Products_Filter $filter ): bool {
		return '' !== $this->takeover_condition && $this->has_matching_offer( $filter, $this->takeover_condition );
	}

	private function has_matching_offer( Site_Products_Filter $filter, string $condition ): bool {
		$where = $this->where( $filter ) . ' AND ' . $this->member( $filter->account_id(), 'AND ' . $condition );
		return '1' === (string) $this->db->get_var( 'SELECT 1 FROM ' . $this->db->prepare( '%i AS p', $this->db->posts ) . ' WHERE ' . $where . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Every fragment is prepared.
	}

	/**
	 * Reads the next listed products under the filter, by id: the parents of a bulk run's cursor.
	 *
	 * It is the list's own `where()` plus `p.ID > after ORDER BY p.ID ASC LIMIT n`, so a product is taken as it is when its turn comes:
	 * one that left the filter is not read, one that entered above the cursor is, and an action that moves a product out of the filter
	 * cannot make the run repeat it — the cursor is an id, not an offset.
	 *
	 * @since 2.1.8
	 *
	 * @param Site_Products_Filter $filter Filters.
	 * @param int                  $after  Last product id the run entered; 0 at the start.
	 * @param int                  $limit  Most products to read.
	 * @return array<int,bool> Product id => whether it has published variations (a variable product to expand), in id order.
	 */
	public function ids_after( Site_Products_Filter $filter, int $after, int $limit ): array {
		$children = $this->db->prepare( "SELECT 1 FROM %i AS v WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status IN ('publish', 'private')", $this->db->posts ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		$rows     = $this->db->get_results(
			'SELECT p.ID AS id, EXISTS (' . $children . ') AS has_variations FROM ' . $this->db->prepare( '%i AS p', $this->db->posts ) . ' WHERE ' . $this->where( $filter ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Every fragment is prepared.
			. $this->db->prepare( ' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d', $after, max( 1, $limit ) ),
			'ARRAY_A'
		);
		$ids      = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$ids[ (int) $row['id'] ] = 1 === (int) $row['has_variations'];
		}

		return $ids;
	}

	/**
	 * Reads the next published variations of one variable product, by id: the child half of a bulk run's cursor.
	 *
	 * @since 2.1.8
	 *
	 * @param int $parent_id Variable product.
	 * @param int $after     Last variation id read; 0 to start.
	 * @param int $limit     Most variations to read.
	 * @return int[] Variation ids, ascending.
	 */
	public function variation_ids_after( int $parent_id, int $after, int $limit ): array {
		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT p.ID FROM %i AS p WHERE p.post_parent = %d AND p.post_type = 'product_variation' AND p.post_status IN ('publish', 'private') AND p.ID > %d ORDER BY p.ID ASC LIMIT %d",
				$this->db->posts,
				$parent_id,
				$after,
				max( 1, $limit )
			) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Prepared here.
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Builds the WHERE clause (without the keyword) of the product list.
	 *
	 * @param Site_Products_Filter $filter Filters.
	 * @return string Prepared SQL over the alias `p`.
	 */
	private function where( Site_Products_Filter $filter ): string {
		$account = $filter->account_id();
		$parts   = [
			"p.post_type = 'product' AND p.post_status IN (" . self::LISTED_STATUSES . ')',
			$this->db->prepare(
				"p.ID IN (SELECT tr.object_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tt.taxonomy = 'product_type' AND t.slug IN ('simple', 'variable'))",
				$this->db->term_relationships,
				$this->db->term_taxonomy,
				$this->db->terms
			),
		];

		$state = $filter->state();

		if ( State_Groups::UNLINKED === $state ) {
			$parts[] = $this->unlinked_clause( $account );
		} elseif ( '' !== $state ) {
			$states  = State_Groups::states_of( $state );
			$parts[] = $this->member( $account, $this->db->prepare( 'AND l.card_state IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ')', $states ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
		}

		if ( $filter->only_errors() ) {
			// Use the same error sources as the product rows.
			$price   = $this->db->prepare( "EXISTS (SELECT 1 FROM %i AS s WHERE s.account_id = l.account_id AND s.link_id = l.link_id AND s.kind = 'price' AND s.error_code IS NOT NULL)", $this->sync_table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			$feed    = null === $this->feed ? '' : ' OR ' . $this->feed->offer_has_error();
			$parts[] = $this->member( $account, "AND ((l.last_error_text IS NOT NULL AND l.last_error_text <> '') OR " . $price . $feed . ')' );
		}

		if ( $filter->category() > 0 ) {
			$parts[] = $this->category_clause( $filter->category() );
		}

		if ( '' !== $filter->search() ) {
			$parts[] = $this->search_clause( $account, $filter->search() );
		}

		return implode( ' AND ', $parts );
	}

	/**
	 * Builds the «Не связан» condition over the offers the row displays: a variable product matches when **any** published
	 * variation has no live link (no row, or a row still `unlinked`); a simple product, when its own row is missing or `unlinked`.
	 *
	 * @param int $account_id Account.
	 * @return string
	 */
	private function unlinked_clause( int $account_id ): string {
		$children = $this->db->prepare( "SELECT 1 FROM %i AS v WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status IN ('publish', 'private')", $this->db->posts ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		$live     = function ( string $product ) use ( $account_id ): string {
			return $this->db->prepare( 'EXISTS (SELECT 1 FROM %i AS l WHERE l.account_id = %d AND l.kind = %s AND l.wc_product_id = ' . $product . ' AND l.card_state <> %s)', $this->links_table, $account_id, Link_Record::KIND_OFFER, Link_Record::STATE_UNLINKED ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only a column name of this query is concatenated.
		};

		return '(EXISTS (' . $children . ' AND NOT ' . $live( 'v.ID' ) . ') OR (NOT EXISTS (' . $children . ') AND NOT ' . $live( 'p.ID' ) . '))';
	}

	/**
	 * Builds `EXISTS (an offer row of the product in the account that also satisfies the extra condition)`.
	 *
	 * @param int    $account_id Account.
	 * @param string $extra      Prepared extra condition starting with AND, or empty.
	 * @return string
	 */
	private function member( int $account_id, string $extra ): string {
		return $this->db->prepare( 'EXISTS (SELECT 1 FROM %i AS l WHERE l.account_id = %d AND l.kind = %s AND (l.wc_product_id = p.ID OR l.wc_parent_id = p.ID) ', $this->links_table, $account_id, Link_Record::KIND_OFFER ) . $extra . ')'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
	}

	/**
	 * Builds the category condition: the category or any of its descendants.
	 *
	 * @param int $term_id Category term id.
	 * @return string
	 */
	private function category_clause( int $term_id ): string {
		$terms = array_values( array_unique( array_map( 'intval', (array) call_user_func( $this->category_tree, $term_id ) ) ) );

		return $this->db->prepare(
			"p.ID IN (SELECT tr.object_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'product_cat' AND tt.term_id IN (" . implode( ', ', array_fill( 0, count( $terms ), '%d' ) ) . '))', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			array_merge( [ $this->db->term_relationships, $this->db->term_taxonomy ], $terms )
		);
	}

	/**
	 * Builds the search condition: the title, the product's or a variation's SKU, or the article on the marketplace.
	 *
	 * @param int    $account_id Account.
	 * @param string $text       Search text.
	 * @return string
	 */
	private function search_clause( int $account_id, string $text ): string {
		$like = '%' . $this->db->esc_like( $text ) . '%';

		return '(' . implode(
			' OR ',
			[
				$this->db->prepare( 'p.post_title LIKE %s', $like ),
				$this->db->prepare( "EXISTS (SELECT 1 FROM %i AS pm WHERE pm.post_id = p.ID AND pm.meta_key = '_sku' AND pm.meta_value LIKE %s)", $this->db->postmeta, $like ),
				$this->db->prepare( "EXISTS (SELECT 1 FROM %i AS v INNER JOIN %i AS vm ON vm.post_id = v.ID AND vm.meta_key = '_sku' WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND vm.meta_value LIKE %s)", $this->db->posts, $this->db->postmeta, $like ),
				$this->member( $account_id, $this->db->prepare( 'AND l.offer_id LIKE %s', $like ) ),
			]
		) . ')';
	}

	/**
	 * The stock a row shows, as SQL: the product's own quantity, or for a variable product (which keeps none) the sum over its
	 * published variations, so sorting by stock orders what the cell displays.
	 *
	 * @return string Prepared SQL over the aliases `p` and `lk`.
	 */
	private function shown_stock_sql(): string {
		return $this->db->prepare( "COALESCE(lk.stock_quantity, (SELECT SUM(vl.stock_quantity) FROM %i AS vl INNER JOIN %i AS v ON v.ID = vl.product_id WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status IN ('publish', 'private')))", $this->lookup_table(), $this->db->posts ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
	}

	/**
	 * Full name of WooCommerce's product lookup table.
	 *
	 * @return string
	 */
	private function lookup_table(): string {
		return $this->db->prefix . 'wc_product_meta_lookup';
	}

	/**
	 * Reads titles, SKUs, stock and price of products.
	 *
	 * @param int[] $ids Product ids.
	 * @return array<int,array<string,mixed>> Keyed by id.
	 */
	private function products( array $ids ): array {
		return $this->lookup_rows(
			'SELECT p.ID AS id, p.post_parent AS parent, p.post_title AS title, p.post_status AS status, lk.sku AS sku, lk.stock_quantity AS stock, lk.min_price AS price FROM %i AS p LEFT JOIN %i AS lk ON lk.product_id = p.ID WHERE p.ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			$ids
		);
	}

	/**
	 * Reads the published variations of variable products.
	 *
	 * @param int[] $parent_ids Product ids.
	 * @return array<int,array<string,mixed>> Keyed by variation id, in display order.
	 */
	private function variations( array $parent_ids ): array {
		return $this->lookup_rows(
			"SELECT p.ID AS id, p.post_parent AS parent, p.post_title AS title, p.post_status AS status, lk.sku AS sku, lk.stock_quantity AS stock, lk.min_price AS price FROM %i AS p LEFT JOIN %i AS lk ON lk.product_id = p.ID WHERE p.post_type = 'product_variation' AND p.post_status IN ('publish', 'private') AND p.post_parent IN (" . implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) ) . ') ORDER BY p.post_parent ASC, p.menu_order ASC, p.ID ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
			$parent_ids
		);
	}

	/**
	 * Reads variations by their own ids, in the order of the ids.
	 *
	 * @param int[] $ids Variation ids.
	 * @return array<int,array<string,mixed>>
	 */
	private function lookup_rows_for( array $ids ): array {
		$found = $this->products( $ids );
		$rows  = [];

		foreach ( $ids as $id ) {
			if ( isset( $found[ $id ] ) ) {
				$rows[ $id ] = $found[ $id ];
			}
		}

		return $rows;
	}

	/**
	 * Runs one of the product queries.
	 *
	 * @param string $sql Statement with `%i` for the posts and the lookup table, then one `%d` per id.
	 * @param int[]  $ids Ids.
	 * @return array<int,array<string,mixed>> Keyed by id, in query order.
	 */
	private function lookup_rows( string $sql, array $ids ): array {
		$found = $this->db->get_results( $this->db->prepare( $sql, array_merge( [ $this->db->posts, $this->lookup_table() ], $ids ) ), 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared here.
		$rows  = [];

		foreach ( is_array( $found ) ? $found : [] as $row ) {
			$rows[ (int) $row['id'] ] = [
				'id'     => (int) $row['id'],
				'parent' => (int) $row['parent'],
				'title'  => (string) $row['title'],
				'status' => (string) $row['status'],
				'sku'    => (string) $row['sku'],
				'stock'  => null === $row['stock'] ? null : (int) $row['stock'],
				'price'  => null === $row['price'] || '' === $row['price'] ? null : (string) $row['price'],
			];
		}

		return $rows;
	}

	/**
	 * Gives a variation the stock WooCommerce gives it. A variation that does not manage stock itself but sits under a parent that
	 * does has no quantity in the lookup table; WooCommerce answers with the parent's pool, which is the parent's own lookup row
	 * already read here, so no product is loaded. The offer then carries `stock_pool` (the parent's id), so a sum over the
	 * variations counts that pool once.
	 *
	 * @param array<int,array<string,mixed>> $variations Variations by id.
	 * @param array<int,array<string,mixed>> $products   Products by id.
	 * @return array<int,array<string,mixed>>
	 */
	private function with_inherited_stock( array $variations, array $products ): array {
		foreach ( $variations as $id => $variation ) {
			$parent = $products[ $variation['parent'] ] ?? null;

			if ( null !== $variation['stock'] || null === $parent || null === $parent['stock'] ) {
				continue;
			}

			$variations[ $id ]['stock']      = $parent['stock'];
			$variations[ $id ]['stock_pool'] = (int) $variation['parent'];
		}

		return $variations;
	}

	/**
	 * Joins products and variations to their links and readbacks.
	 *
	 * @param int                            $account_id Account.
	 * @param array<int,array<string,mixed>> $products   Listed products by id.
	 * @param array<int,array<string,mixed>> $variations Variations by id.
	 * @return array<int,array<string,mixed>> Offers by product id: every variation, and every product that has none.
	 */
	private function offers( int $account_id, array $products, array $variations ): array {
		$parents = array_unique( array_column( $variations, 'parent' ) );
		$simple  = array_diff_key( $products, array_flip( $parents ) );
		$members = $variations + $simple;
		$labels  = $this->variation_labels( array_keys( $variations ) );
		$links   = $this->links( $account_id, array_keys( $members ) );
		$stock   = $this->stock_readbacks( $account_id, array_column( $links, 'link_id' ) );
		$prices  = $this->price_issues( $account_id, array_column( $links, 'link_id' ) );
		$offers  = [];

		foreach ( $members as $id => $member ) {
			$offer         = $this->offer( $member, $links[ $id ] ?? null, $stock, $labels[ $id ] ?? '' );
			$offers[ $id ] = array_merge( $offer, $prices[ (int) $offer['link_id'] ] ?? [] );
		}

		return $offers;
	}

	/**
	 * Reads the offer rows of the products, keyed by product id.
	 *
	 * @param int   $account_id  Account.
	 * @param int[] $product_ids Product and variation ids.
	 * @return array<int,array<string,mixed>>
	 */
	private function links( int $account_id, array $product_ids ): array {
		$ids   = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
		$takeover = '' === $this->takeover_condition ? '' : ', (' . $this->takeover_condition . ') AS takeover_candidate';
		$found = $this->db->get_results(
			$this->db->prepare(
				'SELECT link_id, wc_product_id, offer_id, card_state, last_error_text, last_pushed_price, warehouse_id, sync_stock, sync_price' . $takeover . ' FROM %i AS l WHERE account_id = %d AND kind = %s AND wc_product_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->links_table, $account_id, Link_Record::KIND_OFFER ], $ids )
			),
			'ARRAY_A'
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.
		$links  = [];
		$rows   = is_array( $found ) ? $found : [];
		$errors = null === $this->feed ? [] : $this->feed->errors( array_map( 'strval', array_column( $rows, 'offer_id', 'link_id' ) ) );

		foreach ( $rows as $row ) {
			$row['last_error_text'] = $errors[ (int) $row['link_id'] ] ?? $row['last_error_text'];
			$links[ (int) $row['wc_product_id'] ] = $row;
		}

		return $links;
	}

	/**
	 * Reads the last stock readback of links.
	 *
	 * @param int   $account_id Account.
	 * @param int[] $link_ids   Link ids.
	 * @return array<int,array{present:?int,reserved:?int,read_at:?string}> Keyed by link id; the newest readback when a link has several warehouses.
	 */
	private function stock_readbacks( int $account_id, array $link_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$found = $this->db->get_results(
			$this->db->prepare(
				'SELECT link_id, remote_present, remote_reserved, remote_read_at FROM %i WHERE account_id = %d AND kind = %s AND remote_present IS NOT NULL AND link_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY remote_read_at ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->sync_table, $account_id, 'stock' ], $ids )
			),
			'ARRAY_A'
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.
		$reads = [];

		foreach ( is_array( $found ) ? $found : [] as $row ) {
			$reads[ (int) $row['link_id'] ] = [
				'present'  => (int) $row['remote_present'],
				'reserved' => null === $row['remote_reserved'] ? null : (int) $row['remote_reserved'],
				'read_at'  => null === $row['remote_read_at'] ? null : (string) $row['remote_read_at'],
			];
		}

		return $reads;
	}

	/**
	 * Reads why the new price of links did not take effect, from the stored price rows.
	 *
	 * @param int   $account_id Account.
	 * @param int[] $link_ids   Link ids.
	 * @return array<int,array{price_error_code:string,price_error:string}> By link id; a link with nothing to say is absent.
	 */
	private function price_issues( int $account_id, array $link_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $link_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$found = $this->db->get_results(
			$this->db->prepare(
				'SELECT link_id, error_code, last_error FROM %i WHERE account_id = %d AND kind = %s AND error_code IS NOT NULL AND link_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->sync_table, $account_id, 'price' ], $ids )
			),
			'ARRAY_A'
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.
		$issues = [];

		foreach ( is_array( $found ) ? $found : [] as $row ) {
			$issues[ (int) $row['link_id'] ] = [
				'price_error_code' => (string) $row['error_code'],
				'price_error'      => (string) $row['last_error'],
			];
		}

		return $issues;
	}

	/**
	 * Joins one product to its link and readbacks.
	 *
	 * @param array<string,mixed>                                          $product Product or variation.
	 * @param array<string,mixed>|null                                     $link    Its link row, or null.
	 * @param array<int,array{present:?int,reserved:?int,read_at:?string}> $stock   Readbacks by link id.
	 * @param string                                                       $label   Variation label, empty for a simple product.
	 * @return array<string,mixed>
	 */
	private function offer( array $product, ?array $link, array $stock, string $label ): array {
		$link_id = null === $link ? null : (int) $link['link_id'];
		$read    = null === $link_id ? null : ( $stock[ $link_id ] ?? null );
		$state   = null === $link ? '' : (string) $link['card_state'];

		return [
			'product_id'       => (int) $product['id'],
			'label'            => $label,
			'sku'              => (string) $product['sku'],
			'offer_id'         => null === $link ? '' : (string) $link['offer_id'],
			'link_id'          => $link_id,
			'card_state'       => $state,
			'group'            => State_Groups::group_of( $state ),
			'error'            => null === $link ? '' : trim( (string) $link['last_error_text'] ),
			// Filled from the price row when it says why a new price did not take effect.
			'price_error_code' => '',
			'price_error'      => '',
			'site_stock'       => $product['stock'],
			'stock_pool'       => $product['stock_pool'] ?? null,
			'remote_stock'     => null === $read ? null : (int) $read['present'] - (int) $read['reserved'],
			'remote_stock_at'  => null === $read ? null : $read['read_at'],
			'site_price'       => $product['price'],
			'remote_price'     => null === $link || null === $link['last_pushed_price'] ? null : (string) $link['last_pushed_price'],
			'warehouse_id'     => null === $link || null === $link['warehouse_id'] ? null : (int) $link['warehouse_id'],
			'sync_stock'       => null === $link ? null : 1 === (int) $link['sync_stock'],
			'sync_price'       => null === $link ? null : 1 === (int) $link['sync_price'],
		] + ( ! empty( $link['takeover_candidate'] ) ? [ 'takeover_candidate' => true ] : [] );
	}

	/**
	 * Names variations by their attribute values: «Красный, M». WooCommerce stores a taxonomy attribute as the term slug and a custom
	 * one as the text; an empty value means «any».
	 *
	 * @param int[] $variation_ids Variation ids.
	 * @return array<int,string> Label by variation id.
	 */
	private function variation_labels( array $variation_ids ): array {
		if ( [] === $variation_ids ) {
			return [];
		}

		$found = $this->db->get_results(
			$this->db->prepare(
				'SELECT post_id, meta_key, meta_value FROM %i WHERE meta_key LIKE %s AND post_id IN (' . implode( ', ', array_fill( 0, count( $variation_ids ), '%d' ) ) . ') ORDER BY meta_id ASC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
				array_merge( [ $this->db->postmeta, $this->db->esc_like( 'attribute_' ) . '%' ], $variation_ids )
			),
			'ARRAY_A'
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.
		$found = is_array( $found ) ? $found : [];
		$names = $this->term_names( $found );
		$parts = [];

		foreach ( $found as $row ) {
			$taxonomy = substr( (string) $row['meta_key'], strlen( 'attribute_' ) );
			$value    = (string) $row['meta_value'];

			$parts[ (int) $row['post_id'] ][] = '' === $value ? __( 'любой', 'woodev-plugin-framework' ) : ( $names[ $taxonomy ][ $value ] ?? $value );
		}

		return array_map(
			static function ( array $values ): string {
				return implode( ', ', $values );
			},
			$parts
		);
	}

	/**
	 * Looks up the names of the terms that taxonomy attributes of variations point at.
	 *
	 * @param array<int,array<string,mixed>> $meta Attribute meta rows.
	 * @return array<string,array<string,string>> Taxonomy => slug => name.
	 */
	private function term_names( array $meta ): array {
		$slugs = [];

		foreach ( $meta as $row ) {
			$taxonomy = substr( (string) $row['meta_key'], strlen( 'attribute_' ) );

			if ( 0 === strpos( $taxonomy, 'pa_' ) && '' !== (string) $row['meta_value'] ) {
				$slugs[ $taxonomy ][ (string) $row['meta_value'] ] = true;
			}
		}

		$names = [];

		foreach ( $slugs as $taxonomy => $values ) {
			$slug_list = array_keys( $values );
			$terms     = $this->db->get_results(
				$this->db->prepare(
					'SELECT t.slug, t.name FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.slug IN (' . implode( ', ', array_fill( 0, count( $slug_list ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are concatenated.
					array_merge( [ $this->db->terms, $this->db->term_taxonomy, $taxonomy ], $slug_list )
				),
				'ARRAY_A'
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.

			foreach ( is_array( $terms ) ? $terms : [] as $term ) {
				$names[ $taxonomy ][ (string) $term['slug'] ] = (string) $term['name'];
			}
		}

		return $names;
	}
}
