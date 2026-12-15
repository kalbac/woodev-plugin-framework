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
use Woodev\Framework\Marketplace\Flows\Export_Context_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Reconciles only previously submitted positions with current shop state.
 *
 * @since 2.1.57
 */
final class Feed_Lifecycle {
	private Feed_Item_Store $items;

	private string $id_name;

	private Export_Context_Builder $contexts;

	private Export_Validator $validator;

	private Feed_Export_Gateway $gateway;

	/**
	 * @since 2.1.57
	 *
	 * @param Feed_Item_Store        $items     Stored positions.
	 * @param string                 $id_name   Adapter's listing identifier.
	 * @param Export_Context_Builder $contexts  Export contexts for a return after cleanup.
	 * @param Export_Validator       $validator Export rules.
	 * @param Feed_Export_Gateway    $gateway   Snapshot builder.
	 */
	public function __construct( Feed_Item_Store $items, string $id_name, Export_Context_Builder $contexts, Export_Validator $validator, Feed_Export_Gateway $gateway ) {
		$this->items     = $items;
		$this->id_name   = $id_name;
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

		$excluded = array_map( 'intval', (array) $account->setting( 'feed_excluded_categories', [] ) );
		if ( [] === $excluded ) {
			return '';
		}

		$terms = get_the_terms( $parent > 0 ? $parent : $product, 'product_cat' );
		if ( is_wp_error( $terms ) ) {
			throw new \RuntimeException( $terms->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Taken to the build error logger.
		}

		return is_array( $terms ) && array_intersect( $excluded, wp_list_pluck( $terms, 'term_id' ) ) ? 'category_excluded' : '';
	}

	/**
	 * Applies shop state to one position and returns its current snapshot for assembly.
	 *
	 * @since 2.1.57
	 *
	 * @param Account                   $account Account whose file is being built.
	 * @param array<string,string|null> $row     Stored position.
	 * @param Link_Record|null          $link    The position's current offer link.
	 * @param int                       $marker Build marker used until the closure is published.
	 * @return array<string,string|null>
	 */
	public function reconcile( Account $account, array $row, ?Link_Record $link, int $marker ): array {
		$has_link = null !== $link && $link->offer_id() === $row['article'];
		$reason   = $has_link ? self::refusal( $account, $link->wc_product_id(), $link->wc_parent_id() ) : ( $row['removed_reason'] ?: 'unlinked' );
		$listing  = $has_link ? (string) $link->remote_id( $this->id_name ) : '';
		$changes  = [];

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
			if ( ! $has_link && 0 !== (int) $row['link_id'] ) {
				$changes['link_id'] = 0;
			}
			if ( '' !== $row['item'] ) {
				$closed_at = (int) $row['closed_at'];
				if ( 0 < $closed_at && $closed_at <= time() - 30 * DAY_IN_SECONDS ) {
					$changes['item']  = '';
					$changes['price'] = '';
				} elseif ( $closed_at <= 0 && $closed_at !== $marker ) {
					$changes['closed_at'] = $marker;
				}
			}
		} elseif ( null !== $link && 0 < (int) $row['removed_at'] ) {
			if ( '' === $row['item'] ) {
				$snapshot = $this->return_snapshot( $account, $link );
				if ( null === $snapshot ) {
					return $row; // A later daily build can retry when the product validates again.
				}
				$changes += $snapshot;
			}
			$changes['removed_at']     = 0;
			$changes['removed_reason'] = '';
			$changes['closed_at']      = 0;
		}

		if ( [] !== $changes && ! $this->items->change( $row, $changes ) ) {
			throw new \RuntimeException( 'A link was retired during catalogue assembly.' );
		}

		return array_map( 'strval', $changes ) + $row;
	}

	/**
	 * Recreates a discarded snapshot under the same article without queueing an export or changing the link.
	 *
	 * @param Account     $account Account.
	 * @param Link_Record $link    Existing offer.
	 * @return array{item:string,price:string}|null
	 */
	private function return_snapshot( Account $account, Link_Record $link ): ?array {
		$product = $this->contexts->product( $link->wc_product_id() );
		if ( null === $product ) {
			return null;
		}

		$context = $this->contexts->build( $account, $product, $link );
		if ( ! $this->validator->validate( $product, $context->mapping(), $context->profile(), $context->raw_context() )->is_valid() ) {
			return null;
		}

		try {
			$row = $this->gateway->build_item( $link, $product, $context->mapping(), $context->overrides(), $context->profile(), $context->context() );
			return [
				'item' => Feed_Item_Store::encode_item( $row ),
				'price' => $row['price'],
			];
		} catch ( \InvalidArgumentException $error ) {
			return null;
		}
	}
}
