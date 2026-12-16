<?php
/**
 * The order writer on the registry and its claim.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Writes remote orders into WooCommerce idempotently (spec 5.5 step 3, 7.2), for one-order-per-remote-order marketplaces
 * (Ozon, {@see self::upsert()}) and for grouped ones (Wildberries carts, {@see self::upsert_member()}). A poll that
 * reads a whole cart at once writes it in one call ({@see self::upsert_members()}): a new cart takes its first real
 * status — and WooCommerce's «New order» e-mail — after every line is in it, not the first member's alone (#2081).
 *
 * Every write goes through the registry row of the group and its claim (spec 3.5):
 *
 * 1. reserve the row (`INSERT IGNORE`), claim it; no claim → {@see Order_Claim_Exception::busy()};
 * 2. find the order: the one the row registered, else one with the group's identity meta (left by a writer that died
 *    between creating it and registering it), else create one — right after `holds()` — in an inert status that takes no
 *    stock;
 * 3. register it with the token-fenced `UPDATE … WHERE wc_order_id IS NULL AND claim_token = …`; zero rows → the claim was
 *    lost or another writer registered first: an order this writer created is discarded **before it ever took stock**, the
 *    loss is reported, and {@see Order_Claim_Exception::lost()} is thrown — the current holder completes the work;
 * 4. after `holds()`, give the order its data and — for a new order, or when the marketplace status really changed since the
 *    last refresh (#1920) — its mapped status (this is when WooCommerce reduces stock), then record the refresh
 *    in the row, fenced by the token. When that record loses, the order may hold this writer's older view:
 *    {@see Order_Claim_Exception::stale()} tells the caller to refresh again.
 *
 * @since 2.0.29
 */
final class Registry_Order_Writer implements Order_Writer, Group_Order_Writer {
	/**
	 * Registry.
	 *
	 * @var Order_Registry
	 */
	private $registry;

	/**
	 * WooCommerce side.
	 *
	 * @var Order_Store
	 */
	private $store;

	/**
	 * Returns the default WooCommerce status of an account's new orders: `function ( int $account_id ): string`.
	 *
	 * @var callable
	 */
	private $default_status;

	/**
	 * Tells whether a remote order is finished: `function ( Order_DTO $order ): bool`.
	 *
	 * @var callable
	 */
	private $is_terminal;

	/**
	 * Reports a lost claim: `function ( int $account_id, string $key, string $stage ): void`.
	 *
	 * @var callable|null
	 */
	private $on_claim_lost;

	/**
	 * Called at named points of a write: `function ( string $point ): void`. A test seam for interleavings; a no-op otherwise.
	 *
	 * @var callable|null
	 */
	private $checkpoint;

	/**
	 * Creates the writer.
	 *
	 * @since 2.0.29
	 *
	 * @param Order_Registry $registry       Registry.
	 * @param Order_Store    $store          WooCommerce side.
	 * @param callable       $default_status `function ( int $account_id ): string`; `wc-` prefixes are accepted.
	 * @param callable|null  $is_terminal    `function ( Order_DTO $order ): bool`; delivered or cancelled when null.
	 * @param callable|null  $on_claim_lost  `function ( int $account_id, string $key, string $stage ): void`.
	 * @param callable|null  $checkpoint     `function ( string $point ): void`, for tests.
	 */
	public function __construct( Order_Registry $registry, Order_Store $store, callable $default_status, ?callable $is_terminal = null, ?callable $on_claim_lost = null, ?callable $checkpoint = null ) {
		$this->registry       = $registry;
		$this->store          = $store;
		$this->default_status = $default_status;
		$this->is_terminal    = $is_terminal ?? static function ( Order_DTO $order ): bool {
			return in_array( $order->status_canonical(), [ Status_Map::DELIVERED, Status_Map::CANCELLED ], true );
		};
		$this->on_claim_lost  = $on_claim_lost;
		$this->checkpoint     = $checkpoint;
	}

	/**
	 * Writes one remote order as one WooCommerce order.
	 *
	 * @since 2.0.29
	 *
	 * @param Order_DTO  $dto Remote order.
	 * @param Status_Map $map Status mapping.
	 * @return \WC_Order
	 * @throws Order_Claim_Exception When another writer holds the row, or the claim was lost during the write.
	 */
	public function upsert( Order_DTO $dto, Status_Map $map ): \WC_Order {
		$token = $this->claim( $dto );

		try {
			$members = Order_Group::start( $dto->group_key() )->with_member( $dto )->member_registry();

			return $this->write( $dto, $map, $token, $members, null );
		} finally {
			$this->registry->release_claim( $dto->account_id(), $dto->group_key(), $token );
		}
	}

	/**
	 * Writes a single order whose adapter trusts the DTO's updated_at as its snapshot version.
	 *
	 * An equal or older instant returns the already registered order without refreshing it. An order
	 * with no recorded version takes the first versioned refresh through the ordinary single-order path.
	 *
	 * @since 2.1.61
	 *
	 * @param Order_DTO  $dto Whole order, with a marketplace version in dates['updated_at'].
	 * @param Status_Map $map Status mapping.
	 * @return \WC_Order
	 * @throws \InvalidArgumentException When the version is missing.
	 * @throws \LogicException When the store cannot fence versioned writes.
	 * @throws Order_Claim_Exception When another writer holds the row, or this writer must retry.
	 */
	public function upsert_versioned( Order_DTO $dto, Status_Map $map ): \WC_Order {
		if ( null === $dto->updated_at_instant() ) {
			throw new \InvalidArgumentException( 'A versioned order needs a marketplace updated_at instant.' );
		}

		$store = $this->store;
		if ( ! ( $store instanceof Versioned_Order_Store ) ) {
			throw new \LogicException( 'The order store does not support versioned writes.' );
		}

		return $this->registry->with_versioned_claim(
			$dto->account_id(),
			$dto->group_key(),
			$store,
			function ( string $token, callable $holds_lock ) use ( $dto, $map ): \WC_Order {
				$members = Order_Group::start( $dto->group_key() )->with_member( $dto )->member_registry();

				return $this->write( $dto, $map, $token, $members, null, $holds_lock );
			}
		);
	}

	/**
	 * Writes one member of a grouped order. The member snapshots live in the registry row, so the claim holder always folds
	 * the newest state of every member; a writer whose claim was taken over cannot overwrite what the new holder wrote.
	 *
	 * The delivery data of an order the seller delivers ({@see Order_DTO::delivery()}) travels with the member being written,
	 * and only while its snapshot is not older than the stored one.
	 *
	 * One member is a batch of one ({@see self::upsert_members()}). A poll that reads a whole cart at once writes it
	 * in one call: member by member, a new cart takes its first real status on the first member, and the «New order»
	 * e-mail lists one item of many (#2081).
	 *
	 * @since 2.0.29
	 *
	 * @param Order_DTO  $member One member.
	 * @param Status_Map $map    Status mapping.
	 * @return \WC_Order
	 * @throws Order_Claim_Exception When another writer holds the row, or the claim was lost during the write.
	 */
	public function upsert_member( Order_DTO $member, Status_Map $map ): \WC_Order {
		return $this->upsert_members( [ $member ], $map );
	}

	/**
	 * Writes every member of one grouped order in a single claim, so the order takes its first real status — and
	 * WooCommerce's «New order» e-mail — once, after every line of the batch is in it (#2081).
	 *
	 * The members are applied in the given order under the same rules as {@see self::upsert_member()}: a snapshot
	 * older than the stored one is ignored, a cancelled member stays cancelled and contributes no line. The delivery
	 * data of the last accepted member that carries any travels with the order.
	 *
	 * @since 2.1.30
	 *
	 * @param Order_DTO[] $members Members of one group of one account, in arrival order; at least one.
	 * @param Status_Map  $map     Status mapping.
	 * @return \WC_Order
	 * @throws \InvalidArgumentException When the batch is empty or mixes accounts or groups.
	 * @throws Order_Claim_Exception When another writer holds the row, or the claim was lost during the write.
	 */
	public function upsert_members( array $members, Status_Map $map ): \WC_Order {
		$first = null;

		foreach ( $members as $member ) {
			if ( null === $first ) {
				$first = $member;
				continue;
			}

			if ( $member->account_id() !== $first->account_id() || $member->group_key() !== $first->group_key() ) {
				throw new \InvalidArgumentException( 'A member batch belongs to one group of one account.' );
			}
		}

		if ( null === $first ) {
			throw new \InvalidArgumentException( 'A member batch is empty.' );
		}

		$token = $this->claim( $first );

		try {
			$row   = $this->registry->find( $first->account_id(), $first->group_key() );
			$group = Order_Group::from_snapshots( $first->account_id(), $first->group_key(), null === $row ? [] : $row['members'] );

			$delivery = null;
			$last     = $first;

			foreach ( $members as $member ) {
				$next     = $group->with_member( $member );
				$accepted = $next !== $group; // The same object: the snapshot is older than the stored one, so its delivery data is too.

				if ( $accepted && null !== $member->delivery() ) {
					$delivery = $member->delivery();
				}

				$group = $next;
				$last  = $member;
			}

			$order = self::fold( $group, $last );

			if ( null !== $delivery ) {
				$order = $order->with_delivery( $delivery );
			}

			return $this->write( $order, $map, $token, $group->member_registry(), $group->snapshots() );
		} finally {
			$this->registry->release_claim( $first->account_id(), $first->group_key(), $token );
		}
	}

	/**
	 * Reserves and claims the group's row.
	 *
	 * @param Order_DTO $dto Remote order or member.
	 * @return string Claim token.
	 * @throws Order_Claim_Exception When another writer holds the row.
	 */
	private function claim( Order_DTO $dto ): string {
		$this->registry->reserve( $dto->account_id(), $dto->group_key() );

		$token = $this->registry->claim( $dto->account_id(), $dto->group_key() );

		if ( null === $token ) {
			throw Order_Claim_Exception::busy( $dto->group_key() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return $token;
	}

	/**
	 * Writes the whole order under a held claim.
	 *
	 * @param Order_DTO                                                 $order     Whole order.
	 * @param Status_Map                                                $map       Status mapping.
	 * @param string                                                    $token     Claim token.
	 * @param array<string,array{status_canonical:string,quantity:int}> $members  Member registry.
	 * @param array<string,mixed>|null                                  $snapshots Member snapshots of a grouped order.
	 * @param callable|null                                             $holds_lock Whether the versioned write still owns its connection lock.
	 * @return \WC_Order
	 * @throws \RuntimeException When the registered order no longer exists, or (as Order_Claim_Exception) when the claim was lost.
	 */
	private function write( Order_DTO $order, Status_Map $map, string $token, array $members, ?array $snapshots, ?callable $holds_lock = null ): \WC_Order {
		$row     = $this->registry->find( $order->account_id(), $order->group_key() );
		$version = null === $holds_lock ? null : $order->updated_at_instant();

		if ( null !== $row && null !== $row['wc_order_id'] ) {
			$wc_order = $this->store->get( $row['wc_order_id'] );

			if ( null === $wc_order ) {
				throw new \RuntimeException( 'The order registered for ' . $order->group_key() . ' no longer exists.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
			}

			$known = $row['snapshot_version'];
			if ( null !== $version && null !== $known && $version <= new \DateTimeImmutable( $known ) ) {
				return $wc_order;
			}

			$created = $this->store->is_provisional( $wc_order );
		} else {
			list( $wc_order, $created ) = $this->register( $order, $token, $holds_lock );
		}

		if ( null === $holds_lock ) {
			$this->ensure_holds( $order, $token, 'update' );
		}
		$this->checkpoint( 'before_update' );

		// Spec 5.5 step 3: everything but delivered / cancelled takes the configured default. A new order takes it from the
		// map; an existing one only when the marketplace's own status really changed (#1920), so a status the merchant set by
		// hand lives until the next real transition. Handing the store the order's current status leaves it untouched.
		$wc_status = $wc_order->get_status();

		if ( $created || self::status_changed( $row, $order ) ) {
			$default   = self::bare_status( (string) call_user_func( $this->default_status, $order->account_id() ) );
			$wc_status = $map->wc_status( $order->status_canonical(), $default );
		}

		if ( null !== $holds_lock && ! $holds_lock() ) {
			throw Order_Claim_Exception::busy( $order->group_key() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$this->store->update( $wc_order, $order, $wc_status, $members, $created );

		if ( null !== $holds_lock && ! $holds_lock() ) {
			$this->lost( $order, 'record', true );
		}

		$recorded = $this->registry->record(
			$order->account_id(),
			$order->group_key(),
			$token,
			$order->status_raw(),
			(bool) call_user_func( $this->is_terminal, $order ),
			self::registry_lines( $order ),
			$snapshots,
			$order->processing_since(),
			$order->scheme(),
			$version
		);

		if ( ! $recorded ) {
			// The WooCommerce order was already written from this writer's view, which may be older than the new holder's: the
			// caller must refresh again so a fresh read repairs it (critic PR #41 finding 1).
			$this->lost( $order, 'record', true );
		}

		return $wc_order;
	}

	/**
	 * Finds or creates the order and registers it in the row.
	 *
	 * @param Order_DTO     $order Whole order.
	 * @param string        $token Claim token.
	 * @param callable|null $holds_lock Whether the versioned write still owns its connection lock.
	 * @return array{0:\WC_Order,1:bool} The order, and whether it still needs its first real status.
	 * @throws Order_Claim_Exception When the registration lost.
	 */
	private function register( Order_DTO $order, string $token, ?callable $holds_lock ): array {
		$wc_order = $this->store->find( $order );
		$created  = false;

		if ( null === $wc_order ) {
			if ( null === $holds_lock ) {
				$this->ensure_holds( $order, $token, 'create' );
			}
			$this->checkpoint( 'before_create' );
			if ( null !== $holds_lock && ! $holds_lock() ) {
				throw Order_Claim_Exception::busy( $order->group_key() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
			}

			$wc_order = $this->store->create( $order );
			$created  = true;
		}

		if ( $this->registry->attach_order( $order->account_id(), $order->group_key(), $token, $wc_order->get_id(), null !== $holds_lock ) ) {
			return [ $wc_order, $created || $this->store->is_provisional( $wc_order ) ];
		}

		$row = $this->registry->find( $order->account_id(), $order->group_key() );

		// Discard only an order this writer made and nobody adopted: a found order may be the winner's own.
		if ( $created && ( null === $row || $row['wc_order_id'] !== $wc_order->get_id() ) ) {
			$this->store->discard( $wc_order );
		}

		if ( null !== $holds_lock ) {
			throw Order_Claim_Exception::busy( $order->group_key() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$this->lost( $order, 'register' );
	}

	/**
	 * Stops the write when the claim is gone (spec 3.5 rule 2).
	 *
	 * @param Order_DTO $order Whole order.
	 * @param string    $token Claim token.
	 * @param string    $stage Where the check ran.
	 * @return void
	 * @throws Order_Claim_Exception When the token no longer owns the row.
	 */
	private function ensure_holds( Order_DTO $order, string $token, string $stage ): void {
		if ( ! $this->registry->holds_claim( $order->account_id(), $order->group_key(), $token ) ) {
			$this->lost( $order, $stage );
		}
	}

	/**
	 * Reports a lost claim and stops.
	 *
	 * @param Order_DTO $order Whole order.
	 * @param string    $stage Where the loss was seen.
	 * @param bool      $after_write True when the WooCommerce order was already written: the loss is then `stale`, not `lost`.
	 * @return never
	 * @throws Order_Claim_Exception Always.
	 */
	private function lost( Order_DTO $order, string $stage, bool $after_write = false ) {
		if ( null !== $this->on_claim_lost ) {
			call_user_func( $this->on_claim_lost, $order->account_id(), $order->group_key(), $stage );
		}

		throw $after_write ? Order_Claim_Exception::stale( $order->group_key() ) : Order_Claim_Exception::lost( $order->group_key() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
	}

	/**
	 * Runs the test seam.
	 *
	 * @param string $point Point name.
	 * @return void
	 */
	private function checkpoint( string $point ): void {
		if ( null !== $this->checkpoint ) {
			call_user_func( $this->checkpoint, $point );
		}
	}

	/**
	 * Lines in the registry's shape.
	 *
	 * @param Order_DTO $order Whole order.
	 * @return array<int,array{offer_id:string,sku:string,qty_seen:int}>
	 */
	private static function registry_lines( Order_DTO $order ): array {
		$lines = [];
		foreach ( $order->lines() as $line ) {
			$remote  = $line->remote_ids();
			$lines[] = [
				'offer_id' => $line->seller_sku(),
				'sku'      => isset( $remote['sku'] ) ? (string) $remote['sku'] : '',
				'qty_seen' => $line->quantity(),
			];
		}

		return $lines;
	}

	/**
	 * Folds the live members of a group into the one DTO of the WooCommerce order. A cancelled member contributes no line; every
	 * line names the member (unit) it belongs to, and the DTO lists all members for the unit records of the order.
	 *
	 * @param Order_Group $group  Group after the member was applied.
	 * @param Order_DTO   $member The member being written.
	 * @return Order_DTO
	 */
	private static function fold( Order_Group $group, Order_DTO $member ): Order_DTO {
		$members = $group->members();
		ksort( $members, SORT_STRING );

		$status = (string) $group->status();
		$raw    = $member->status_raw();
		$lines  = [];

		foreach ( $members as $one ) {
			if ( $one->status_canonical() === $status ) {
				$raw = $one->status_raw();
			}

			if ( $one->is_cancelled() ) {
				continue;
			}

			foreach ( $one->lines() as $line ) {
				$lines[] = $line->with_unit( $one->external_id() );
			}
		}

		$totals = [];
		if ( [] !== $lines ) {
			$totals['items'] = $group->total( $lines[0]->unit_price()->currency() );
		}

		$first = reset( $members );
		$dates = $first instanceof Order_DTO && isset( $first->dates()['created_at'] ) ? [ 'created_at' => $first->dates()['created_at'] ] : [];

		// The member being written says when its assembly order entered processing; the registry keeps the last date it was told.
		if ( isset( $member->dates()['processing_since'] ) ) {
			$dates['processing_since'] = $member->dates()['processing_since'];
		}

		$order = new Order_DTO(
			$member->account_id(),
			$group->group_key(),
			$group->group_key(),
			$raw,
			$status,
			$lines,
			$totals,
			$member->buyer(),
			$dates,
			$member->shipment(),
			[ 'members' => array_keys( $members ) ]
		);

		return $order->with_units( $members )->with_scheme( $member->scheme() );
	}

	/**
	 * Tells whether the marketplace's status differs from the one the registry row saw at the previous refresh.
	 *
	 * The row is read before this write records the new status, so `status_raw` is the last-seen one. A row that saw no status
	 * yet (an empty `status_raw`: a first write that died before recording) differs from any real status, so it counts as a change.
	 * The column keeps 32 characters, so the new status is cut the same way before the comparison.
	 *
	 * @param array{status_raw:string}|null $row   Registry row as it was before this write.
	 * @param Order_DTO                     $order Whole order.
	 * @return bool
	 */
	private static function status_changed( ?array $row, Order_DTO $order ): bool {
		$last_seen = null === $row ? '' : $row['status_raw'];

		return substr( $order->status_raw(), 0, 32 ) !== $last_seen;
	}

	/**
	 * Drops the `wc-` prefix of a stored status setting.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function bare_status( string $status ): string {
		$status = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;

		return '' === $status ? 'processing' : $status;
	}
}
