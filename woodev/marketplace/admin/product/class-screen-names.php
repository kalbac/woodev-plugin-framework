<?php
/**
 * Names of the embedded classic screens of one marketplace.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Product;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;
use Woodev\Framework\Marketplace\Settings\Posting_Noun;

defined( 'ABSPATH' ) || exit;

/**
 * Derives every hook name, nonce action and form key of the product tab and of the order metabox from the adapter id, so two
 * marketplace plugins active on one shop never share an AJAX action or a posted field. The merchant-facing marketplace name comes
 * from the adapter's settings descriptor and is already translated.
 *
 * @since 2.1.2
 */
final class Screen_Names {
	/** @var Listing_Noun|null The marketplace's word for a listing. */
	private $listing_noun;

	/**
	 * Returns custom listing wording if the marketplace declares it.
	 *
	 * @since 2.1.72
	 * @return Listing_Noun|null
	 */
	public function listing_noun(): ?Listing_Noun {
		return $this->listing_noun;
	}

	/**
	 * Adapter id.
	 *
	 * @var string
	 */
	private $marketplace_id;

	/**
	 * Merchant-facing marketplace name.
	 *
	 * @var string
	 */
	private $marketplace_name;

	/**
	 * The marketplace's word for a posting; null for «отправление».
	 *
	 * @var Posting_Noun|null
	 */
	private $posting_noun;

	/**
	 * Creates the names.
	 *
	 * @since 2.1.2
	 * @since 2.1.23 Takes the posting noun.
	 *
	 * @param string            $marketplace_id   Adapter id (`ozon`).
	 * @param string            $marketplace_name Merchant-facing name, translated.
	 * @param Posting_Noun|null $posting_noun     The marketplace's word for a posting; null for «отправление».
	 * @param Listing_Noun|null $listing_noun     The marketplace's word for a listing.
	 */
	public function __construct( string $marketplace_id, string $marketplace_name, ?Posting_Noun $posting_noun = null, ?Listing_Noun $listing_noun = null ) {
		$this->listing_noun     = $listing_noun;
		$this->marketplace_id   = (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $marketplace_id ) );
		$this->marketplace_name = $marketplace_name;
		$this->posting_noun     = $posting_noun;
	}

	/**
	 * Returns the marketplace's word for a posting.
	 *
	 * @since 2.1.23
	 *
	 * @return Posting_Noun
	 */
	public function posting_noun(): Posting_Noun {
		return $this->posting_noun ?? Posting_Noun::shipment();
	}

	/**
	 * Returns the adapter id.
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->marketplace_id;
	}

	/**
	 * Returns the merchant-facing marketplace name.
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->marketplace_name;
	}

	/**
	 * Returns the `wp_ajax_` action of the product tab buttons.
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function product_action(): string {
		return 'woodev_' . $this->marketplace_id . '_product';
	}

	/**
	 * Returns the `wp_ajax_` action (and the nonce action) of the variations' actions on the tab: the table's bulk select and every variation's buttons.
	 *
	 * @since 2.1.13
	 *
	 * @return string
	 */
	public function variations_action(): string {
		return 'woodev_' . $this->marketplace_id . '_variations';
	}

	/**
	 * Returns the nonce action of the product tab saves (a button appends `_{op}`).
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function save_nonce(): string {
		return $this->product_action() . '_save';
	}

	/**
	 * Returns the name of the hidden field that carries the save nonce (the form's own `_wpnonce` belongs to WordPress).
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function nonce_field(): string {
		return 'woodev_' . $this->marketplace_id . '_nonce';
	}

	/**
	 * Returns the key of the product data tab.
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function tab_key(): string {
		return 'woodev_' . $this->marketplace_id;
	}

	/**
	 * Returns the posted array of the product tab (`ACCOUNT => fields`).
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function post_key(): string {
		return 'woodev_' . $this->marketplace_id;
	}

	/**
	 * Returns the posted array of the fields an adapter adds to the product tab (`FIELD ID => value`), apart from the per-account one.
	 *
	 * @since 2.1.7
	 *
	 * @return string
	 */
	public function extension_key(): string {
		return 'woodev_' . $this->marketplace_id . '_ext';
	}

	/**
	 * Returns the posted array of the fields an adapter adds to the variation panel (`LOOP => FIELD ID => value`).
	 *
	 * @since 2.1.7
	 *
	 * @return string
	 */
	public function extension_variation_key(): string {
		return 'woodev_' . $this->marketplace_id . '_ext_variation';
	}

	/**
	 * Returns the posted array of the variation panel (`LOOP => ACCOUNT => fields`).
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function variation_key(): string {
		return 'woodev_' . $this->marketplace_id . '_variation';
	}

	/**
	 * Returns the `wp_ajax_` action that lists the reasons an order can be cancelled with.
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function cancel_reasons_action(): string {
		return 'woodev_' . $this->marketplace_id . '_cancel_reasons';
	}

	/**
	 * Returns the `wp_ajax_` action that cancels an order's posting.
	 *
	 * @since 2.1.2
	 *
	 * @return string
	 */
	public function cancel_action(): string {
		return 'woodev_' . $this->marketplace_id . '_cancel_posting';
	}

	/**
	 * Returns the nonce action of one order's cancel buttons.
	 *
	 * @since 2.1.2
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	public function cancel_nonce( int $order_id ): string {
		return 'woodev_' . $this->marketplace_id . '_cancel_' . $order_id;
	}

	/**
	 * Returns the `wp_ajax_` action that runs a seller action from the order screen.
	 *
	 * @since 2.1.27
	 *
	 * @return string
	 */
	public function seller_action(): string {
		return 'woodev_' . $this->marketplace_id . '_seller_action';
	}

	/**
	 * Returns the `wp_ajax_` action that lists the choices of a seller action's field on the order screen.
	 *
	 * @since 2.1.27
	 *
	 * @return string
	 */
	public function seller_options_action(): string {
		return 'woodev_' . $this->marketplace_id . '_seller_options';
	}

	/**
	 * Returns the nonce action of one order's seller action buttons.
	 *
	 * @since 2.1.27
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	public function seller_nonce( int $order_id ): string {
		return 'woodev_' . $this->marketplace_id . '_seller_' . $order_id;
	}
}
