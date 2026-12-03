<?php
/**
 * Stock model file.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Sync;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Link_Record;

defined( 'ABSPATH' ) || exit;

/**
 * How one marketplace holds stock, in the two points where marketplaces differ:
 *
 * - **where it goes**: a warehouse the merchant chose ({@see Stock_Warehouse}), or, for an adapter that reports
 *   {@see Capability::NO_WAREHOUSES}, {@see self::LISTING}: the listing itself, a destination like any other that needs no
 *   choice and is never switched off;
 * - **what a product without stock management sends**: nothing, or for an adapter that implements {@see Unmanaged_Stock} the
 *   account's number while the product is in stock and 0 when it is not.
 *
 * The default instance is a marketplace with warehouses whose unmanaged products send nothing.
 *
 * @since 2.1.36
 */
final class Stock_Model {
	/**
	 * The warehouse id of a marketplace without warehouses.
	 */
	public const LISTING = 0;

	/**
	 * Account setting that holds the number sent for an unmanaged product in stock.
	 */
	public const UNMANAGED_SETTING = 'unmanaged_stock_quantity';

	/**
	 * Whether stock goes to a chosen warehouse.
	 *
	 * @var bool
	 */
	private $has_warehouses;

	/**
	 * The adapter's default number for an unmanaged product, null when such a product sends nothing.
	 *
	 * @var int|null
	 */
	private $unmanaged_default;

	/**
	 * Creates the model.
	 *
	 * @since 2.1.36
	 *
	 * @param bool     $has_warehouses    Whether stock goes to a chosen warehouse.
	 * @param int|null $unmanaged_default Default number for an unmanaged product in stock; null when it sends nothing.
	 */
	public function __construct( bool $has_warehouses = true, ?int $unmanaged_default = null ) {
		$this->has_warehouses    = $has_warehouses;
		$this->unmanaged_default = null === $unmanaged_default ? null : max( 0, $unmanaged_default );
	}

	/**
	 * The model an adapter declares.
	 *
	 * @since 2.1.36
	 *
	 * @param Marketplace_Adapter $adapter The marketplace's adapter.
	 * @return self
	 */
	public static function of( Marketplace_Adapter $adapter ): self {
		return new self(
			! $adapter->supports( Capability::NO_WAREHOUSES ),
			$adapter instanceof Unmanaged_Stock ? $adapter->default_unmanaged_quantity() : null
		);
	}

	/**
	 * Tells whether stock goes to a chosen warehouse, so the screens speak of one.
	 *
	 * @since 2.1.36
	 *
	 * @return bool
	 */
	public function has_warehouses(): bool {
		return $this->has_warehouses;
	}

	/**
	 * Tells whether a product without stock management is a stock source.
	 *
	 * @since 2.1.36
	 *
	 * @return bool
	 */
	public function sends_unmanaged(): bool {
		return null !== $this->unmanaged_default;
	}

	/**
	 * The destination the merchant chose for a link, whether or not the marketplace still offers it
	 * ({@see Stock_Warehouse::chosen()}).
	 *
	 * @since 2.1.36
	 *
	 * @param Account     $account Account.
	 * @param Link_Record $link    Link.
	 * @return int|null Null when a warehouse is needed and none is chosen.
	 */
	public function chosen_warehouse( Account $account, Link_Record $link ): ?int {
		return $this->has_warehouses ? Stock_Warehouse::chosen( $account, $link ) : self::LISTING;
	}

	/**
	 * The destination a link's stock can be sent to now ({@see Stock_Warehouse::for_link()}).
	 *
	 * @since 2.1.36
	 *
	 * @param Account     $account Account.
	 * @param Link_Record $link    Link.
	 * @return int|null Null when a warehouse is needed and none is chosen or the chosen one is not available.
	 */
	public function warehouse_for_link( Account $account, Link_Record $link ): ?int {
		return $this->has_warehouses ? Stock_Warehouse::for_link( $account, $link ) : self::LISTING;
	}

	/**
	 * Tells whether a pair has no destination to send the zero of an archive to: warehouse 0 where warehouses exist.
	 *
	 * @since 2.1.36
	 *
	 * @param int $warehouse_id The pair's warehouse.
	 * @return bool
	 */
	public function is_without_destination( int $warehouse_id ): bool {
		return $this->has_warehouses && 0 === $warehouse_id;
	}

	/**
	 * The number an account sends for an unmanaged product in stock.
	 *
	 * @since 2.1.36
	 *
	 * @param Account $account Account.
	 * @return int
	 */
	public function unmanaged_number( Account $account ): int {
		$stored = $account->setting( self::UNMANAGED_SETTING );

		return is_numeric( $stored ) ? max( 0, (int) $stored ) : (int) $this->unmanaged_default;
	}

	/**
	 * What a product without stock management sends.
	 *
	 * @since 2.1.36
	 *
	 * @param Account     $account Account.
	 * @param \WC_Product $product Product or variation.
	 * @return int|null Null for a product whose stock is managed, and where unmanaged products send nothing.
	 */
	public function unmanaged_quantity( Account $account, \WC_Product $product ): ?int {
		if ( ! $this->sends_unmanaged() || self::is_managed( $product ) ) {
			return null;
		}

		return $product->is_in_stock() ? $this->unmanaged_number( $account ) : 0;
	}

	/**
	 * Tells whether a product's stock is counted: by itself, or by the variable parent that manages it.
	 *
	 * @since 2.1.36
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return bool
	 */
	public static function is_managed( \WC_Product $product ): bool {
		return $product->managing_stock() || (int) $product->get_stock_managed_by_id() !== $product->get_id();
	}
}
