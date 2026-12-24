<?php
/**
 * Eligibility and removal of catalogue file positions.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Export_Validator;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Flows\Export_Context_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Reconciles only previously submitted positions with current shop state.
 *
 * @since 2.1.57
 */
final class Feed_Lifecycle {
	/** @since 2.1.58 */
	public const AUTO_ADD = 'feed_auto_add';

	/** @since 2.1.58 */
	public const EXCLUDED_CATEGORIES = 'feed_excluded_categories';

	private Feed_Item_Store $items;

	private Wpdb_Link_Store $links;

	/** @var string[] */
	private array $link_source;

	private Export_Context_Builder $contexts;

	private Export_Validator $validator;

	private Feed_Export_Gateway $gateway;

	/**
	 * @since 2.1.57
	 *
	 * @param Feed_Item_Store        $items     Stored positions.
	 * @param Wpdb_Link_Store        $links       Offer links.
	 * @param string[]               $link_source Links table, ids table and the adapter's listing id name.
	 * @param Export_Context_Builder $contexts  Export contexts for a return after cleanup.
	 * @param Export_Validator       $validator Export rules.
	 * @param Feed_Export_Gateway    $gateway   Snapshot builder.
	 */
	public function __construct( Feed_Item_Store $items, Wpdb_Link_Store $links, array $link_source, Export_Context_Builder $contexts, Export_Validator $validator, Feed_Export_Gateway $gateway ) {
		$this->items     = $items;
		$this->links     = $links;
		$this->link_source = $link_source;
		$this->contexts  = $contexts;
		$this->validator = $validator;
		$this->gateway   = $gateway;
	}

	/**
	 * Determines whether the shop can publish an offer. Variations use the parent's product categories.
	 *
	 * @since 2.1.57
	 *
	 * @param Account $account   Account settings.
	 * @param int     $product   Product or variation id.
	 * @param int     $parent    Variable product id, or 0.
	 * @return string Removal reason, or empty when eligible.
	 */
	public static function refusal( Account $account, int $product, int $parent ): string {
		$status        = get_post_status( $product );
		$parent_status = $parent > 0 ? get_post_status( $parent ) : 'publish';
		if ( false === $status || false === $parent_status ) {
			return 'deleted';
		}
		if ( 'publish' !== $status || 'publish' !== $parent_status ) {
			return 'unpublished';
		}

		return self::category_excluded( $account, $product, $parent ) ? 'category_excluded' : '';
	}

	/**
	 * Checks direct category assignments, using the parent's categories for a variation.
	 *
	 * @since 2.1.58
	 * @param Account $account Account settings.
	 * @param int     $product Product id.
	 * @param int     $parent  Variable parent id or 0.
	 * @return bool
	 */
	public static function category_excluded( Account $account, int $product, int $parent ): bool {
		$excluded = array_map( 'intval', (array) $account->setting( self::EXCLUDED_CATEGORIES, [] ) );
		if ( [] === $excluded ) {
			return false;
		}

		$terms = get_the_terms( $parent > 0 ? $parent : $product, 'product_cat' );
		if ( is_wp_error( $terms ) ) {
			throw new \RuntimeException( $terms->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Taken to the build error logger.
		}

		return is_array( $terms ) && [] !== array_intersect( $excluded, wp_list_pluck( $terms, 'term_id' ) );
	}

	/**
	 * Reconciles bounded pages ahead of assembly. Only a cleaned-up return loads a product.
	 *
	 * @since 2.1.57
	 *
	 * @param Account       $account Feed account.
	 * @param int           $cursor  Last reconciled row.
	 * @param callable|null $before_return Queues a refresh before committing restored asset references.
	 * @return int|null Next cursor, or null when assembly can start.
	 */
	public function prepare( Account $account, int $cursor, ?callable $before_return = null ): ?int {
		$deadline = microtime( true ) + 4;
		$returns  = 0;
		for ( $page = 0; $page < 64; ++$page ) {
			$rows = $this->items->shop_page( $account, $cursor, 200, $this->link_source );
			foreach ( $rows as $row ) {
				$this->reconcile( $account, $row, true, $before_return );
				$cursor = (int) $row['id'];
				if ( '' === $row['reason'] && 0 < (int) $row['removed_at'] && $this->needs_return_snapshot( $row ) ) {
					++$returns;
				}
				if ( $returns >= 50 || microtime( true ) >= $deadline ) {
					return $cursor;
				}
			}
			if ( count( $rows ) < 200 ) {
				return null;
			}
		}
		return $cursor;
	}

	/**
	 * Compacts withdrawals with positive local-only evidence before assembling a candidate.
	 *
	 * @internal
	 * @since 2.1.67
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function discard_withdrawn_drafts( int $account_id ): void {
		$this->items->discard_withdrawn_drafts( $account_id, $this->link_source );
	}

	/**
	 * Updates affected positions when WordPress changes a product, parent or category.
	 *
	 * @since 2.1.57
	 *
	 * @param Account $account    Feed account.
	 * @param int     $product_id Product or parent.
	 * @return bool Whether a previously included position became excluded by category.
	 */
	public function product_changed( Account $account, int $product_id ): bool {
		$excluded = false;
		$cursor   = 0;
		do {
			$rows = $this->items->shop_page( $account, $cursor, 200, $this->link_source, $product_id );
			foreach ( $rows as $row ) {
				$this->reconcile( $account, $row, false );
				$cursor   = (int) $row['id'];
				$excluded = $excluded || ( 'category_excluded' === $row['reason'] && 0 === (int) $row['removed_at'] );
			}
			$has_more = count( $rows ) === 200;
		} while ( $has_more );
		return $excluded;
	}

	/**
	 * Checks whether a saved exclusion list withdraws any included position.
	 *
	 * @since 2.1.57
	 *
	 * @param Account $account Feed account.
	 * @return bool
	 */
	public function has_new_exclusions( Account $account ): bool {
		return [] !== $this->items->shop_page( $account, 0, 1, $this->link_source, 0, true );
	}

	/**
	 * Applies the observed shop state while the account's build lock is held.
	 *
	 * @param Account                   $account   Feed account.
	 * @param array<string,string|null> $row       Observed state.
	 * @param bool                      $rehydrate Whether a cleaned-up snapshot may be rebuilt now.
	 * @param callable|null             $before_return Queues a refresh before committing restored asset references.
	 * @return void
	 */
	private function reconcile( Account $account, array $row, bool $rehydrate, ?callable $before_return = null ): void {
		$reason  = $row['reason'] ?? ( $row['removed_reason'] ?: 'unlinked' );
		$listing = (string) $row['remote_listing'];
		$changes = [];

		if ( '' !== $listing && $listing !== $row['listing_id'] ) {
			$changes['listing_id'] = $listing;
		}

		if ( '' !== $reason ) {
			if ( 0 === (int) $row['removed_at'] ) {
				$changes['removed_at'] = time();
			}
			if ( $row['removed_reason'] !== $reason ) {
				$changes['removed_reason'] = $reason;
			}
			if ( null === $row['owned_link'] ) {
				$changes['link_id'] = 0;
			}
		} elseif ( 0 < (int) $row['removed_at'] ) {
			$returned = [
				'removed_at'     => 0,
				'removed_reason' => '',
				'closed_at'      => 0,
			];
			if ( ! $this->needs_return_snapshot( $row ) ) {
				$changes += $returned;
			} elseif ( $rehydrate ) {
				try {
					$link = $this->links->get( (int) $row['link_id'] );
					if ( null !== $link ) {
						$changes += $this->return_snapshot( $account, $link );
						$changes += $returned + [
							'return_error'  => '',
							'refresh_error' => null,
						];
					}
				} catch ( Persistence_Exception $error ) {
					throw $error;
				} catch ( \Throwable $error ) {
					$message = '' !== $error->getMessage() ? $error->getMessage() : get_class( $error );
					if ( (bool) $row['tombstone'] ) {
						if ( $row['return_error'] !== $message ) {
							$changes['return_error'] = $message;
						}
					} else {
						$changes += $returned + [ 'refresh_error' => $message ];
					}
				}
			}
		}

		if ( isset( $changes['asset_revision'] ) && null !== $before_return ) {
			// A source edited while the row was removed cannot have queued this account itself.
			$before_return();
		}
		if ( [] !== $changes && ! $this->items->change( $row, $changes ) ) {
			throw new \RuntimeException( 'A link was retired during catalogue reconciliation.' );
		}
	}

	/**
	 * @param array<string,string|null> $row Observed state.
	 * @return bool Whether return needs the current shop data.
	 */
	private function needs_return_snapshot( array $row ): bool {
		return $this->gateway->tracks_feed_assets() || (bool) $row['tombstone'] || 'category_excluded' === $row['removed_reason'];
	}

	/**
	 * Recreates a snapshot under the same article without queueing an export or changing the link.
	 *
	 * @param Account     $account Account.
	 * @param Link_Record $link    Existing offer.
	 * @return array{item:string,price:string,asset_revision?:string}
	 */
	private function return_snapshot( Account $account, Link_Record $link ): array {
		$product = $this->contexts->product( $link->wc_product_id() );
		if ( null === $product ) {
			throw new \InvalidArgumentException( 'The returning product is unavailable.' );
		}

		$context = $this->contexts->build( $account, $product, $link );
		$report  = $this->validator->validate( $product, $context->mapping(), $context->profile(), $context->raw_context() );
		if ( ! $report->is_valid() ) {
			throw new \InvalidArgumentException( implode( "\\n", array_column( $report->errors(), 'message' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored in the item's diagnostic column.
		}

		$row = $this->gateway->build_item( $link, $product, $context->mapping(), $context->overrides(), $context->profile(), $context->context() );
		$snapshot = [
			'item'  => Feed_Item_Store::encode_item( $row ),
			'price' => $row['price'],
		];
		$revision = $this->gateway->prepare_feed_asset_snapshot( $account->id(), $row );
		if ( null !== $revision ) {
			$snapshot['asset_revision'] = $revision;
		}
		return $snapshot;
	}
}
