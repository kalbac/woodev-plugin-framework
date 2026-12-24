<?php
/**
 * «Снять связь»: ends a link's identity with its marketplace card.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Ledger\Task_Ledger;
use Woodev\Framework\Marketplace\Feed\Feed_Document;
use Woodev\Framework\Marketplace\Feed\Local_Feed_Publication;
use Woodev\Framework\Marketplace\Jobs\Job_Names;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Stock\Sync_State_Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Detaching a product from its card is more than clearing the row. Everything the plugin remembers **about the old card** is remote
 * identity state, not a setting, and must not leak into whatever card the product is tied to next:
 *
 * - the link row goes back to `unlinked` with no marketplace ids and no article ({@see Wpdb_Link_Store::detach()}); the switches, the
 *   warehouse, the price override and the mapping are the merchant's settings and stay;
 * - **the send history ends** ({@see Task_Ledger::forget_sent()}): an earlier export request no longer freezes the article, so a
 *   new article chosen after the detach is the one the next export sends, not the old card's;
 * - **the `sync_state` rows of the link are retired** ({@see Sync_State_Queue::forget_link()}): the accepted price and stock, the
 *   readback and the errors described the old card, and an unchanged desired price must be due again for the new one.
 *
 * The retirement is fenced by the account claim, the one the per-account flusher holds while it sends. The detacher takes the claim
 * for the call; when a sender holds it, nothing is changed and the caller is told to try again, so an in-flight sender can never
 * acknowledge its old card's value into the replacement's rows.
 *
 * «Сбросить состояние» of a {@see Releases_Reset_Imports} marketplace retires the same `sync_state` rows of the links it takes
 * back to `unlinked` and keeps the send history ({@see self::reset()}); a created card stays linked and keeps its rows.
 *
 * @since 2.1.0
 */
final class Link_Detacher {
	public const CLAIM_TTL = 60;

	/**
	 * Links.
	 *
	 * @var Wpdb_Link_Store
	 */
	private $links;

	/**
	 * Intents and readbacks.
	 *
	 * @var Sync_State_Queue
	 */
	private $queue;

	/**
	 * Task ledger.
	 *
	 * @var Task_Ledger
	 */
	private $ledger;

	/**
	 * Accounts, for the claim.
	 *
	 * @var Wpdb_Account_Store
	 */
	private $accounts;

	/** @var callable|null */
	private $feed_retire = null;

	/** @var callable|null */
	private $feed_changed = null;

	/** @var callable|null */
	private $feed_managed = null;

	/**
	 * Creates the detacher.
	 *
	 * @since 2.1.0
	 *
	 * @param Wpdb_Link_Store    $links    Links.
	 * @param Sync_State_Queue   $queue    Intents and readbacks.
	 * @param Task_Ledger        $ledger   Task ledger.
	 * @param Wpdb_Account_Store $accounts Accounts.
	 */
	public function __construct( Wpdb_Link_Store $links, Sync_State_Queue $queue, Task_Ledger $ledger, Wpdb_Account_Store $accounts ) {
		$this->links    = $links;
		$this->queue    = $queue;
		$this->ledger   = $ledger;
		$this->accounts = $accounts;
	}

	/**
	 * Adds feed retirement to every normal detachment entry point for an opted-in adapter.
	 *
	 * @since 2.1.57
	 *
	 * @param Marketplace_Adapter $adapter Adapter.
	 * @param \wpdb               $db      Database.
	 * @param Job_Names           $names   Plugin hooks.
	 * @return self
	 */
	public function with_feed( Marketplace_Adapter $adapter, \wpdb $db, Job_Names $names ): self {
		if ( $adapter instanceof Feed_Document ) {
			$schema = new Schema( $adapter->id(), true );
			$store  = new Feed_Item_Store( $db, $schema->table_name( 'feed_items', $db->prefix ) );
			$name   = $adapter instanceof Local_Feed_Publication ? $adapter->feed_listing_id_name() : $adapter->card_lifecycle()->card_id_name();
			$hook   = $names->hook( 'feed_changed' );

			$this->feed_retire  = static function ( int $link_id, string $table, string $reason ) use ( $store, $name ): void {
				$store->disconnect( $link_id, $table, $name, $reason );
			};
			$this->feed_managed = [ $store, 'is_managed' ];
			$this->feed_changed = static function ( int $account_id ) use ( $hook ): void {
				do_action( $hook, $account_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Job_Names applies the plugin prefix.
			};
		}

		return $this;
	}

	/**
	 * Binds the reason that the link-store transaction must record.
	 *
	 * @param string $reason Permanent removal reason.
	 * @return callable|null
	 */
	private function retire_feed( string $reason ): ?callable {
		$retire = $this->feed_retire;
		return null === $retire ? null : static function ( int $id, string $table ) use ( $retire, $reason ): void {
			$retire( $id, $table, $reason );
		};
	}

	/**
	 * Detaches offer rows of one account.
	 *
	 * @since 2.1.0
	 *
	 * @since 2.1.8 `$guard`.
	 *
	 * @param int           $account_id Account id.
	 * @param Link_Record[] $rows       Rows to detach (offer rows with a card).
	 * @param callable|null $guard      `function (): void`, called before every write (the detach, the send history, the queued intents), each one
	 *                                  on its own; it throws to stop. A bulk run passes the check that its tick still owns the run. The claim is
	 *                                  released either way.
	 * @return array{detached:int,kept:int,busy:bool} `busy` is true when the account's sender holds the claim: nothing was changed.
	 * @throws \RuntimeException When the database refuses a write.
	 */
	public function detach( int $account_id, array $rows, ?callable $guard = null ): array {
		$token = $this->accounts->claim( $account_id, self::CLAIM_TTL );

		if ( null === $token ) {
			return [
				'detached' => 0,
				'kept'     => 0,
				'busy'     => true,
			];
		}

		$detached = 0;
		$kept     = 0;

		try {
			foreach ( $rows as $row ) {
				$link_id = (int) $row->link_id();

				$this->guard( $guard );

				if ( ! $this->links->detach( $account_id, $link_id, $this->retire_feed( 'unlinked' ) ) ) {
					++$kept; // Being submitted right now: the request carries its article.
					continue;
				}

				if ( null !== $this->feed_changed ) {
					( $this->feed_changed )( $account_id );
				}

				$this->guard( $guard );
				$this->ledger->forget_sent( $link_id );

				$this->guard( $guard );
				$this->queue->forget_link( $account_id, $link_id, $token );
				++$detached;
			}
		} finally {
			$this->accounts->release_claim( $account_id, $token );
		}

		return [
			'detached' => $detached,
			'kept'     => $kept,
			'busy'     => false,
		];
	}

	/**
	 * Runs a reset of links that retires the `sync_state` rows of `$link_ids`, as a detach does, under the account claim.
	 *
	 * The caller names only the links the reset takes to `unlinked`; a created card stays linked and keeps its rows. The send
	 * history stays, unlike after a detach: the links keep their article, and the next export still has to know that an
	 * earlier request may have created the card ({@see Task_Ledger::sent_offer_id()}).
	 *
	 * @since 2.1.46
	 *
	 * @param int      $account_id Account id.
	 * @param int[]    $link_ids   Link ids whose rows are retired.
	 * @param callable $reset      `function ( callable $retire ): int`, resets the links and calls `$retire()` inside the same transaction.
	 * @return int|null What `$reset` returns; null when the account's sender holds the claim and nothing was changed.
	 * @throws \RuntimeException When the database refuses a write.
	 */
	public function reset( int $account_id, array $link_ids, callable $reset ): ?int {
		$token = $this->accounts->claim( $account_id, self::CLAIM_TTL );

		if ( null === $token ) {
			return null;
		}

		try {
			return $reset(
				function () use ( $account_id, $link_ids, $token ): void {
					foreach ( $link_ids as $link_id ) {
						$this->queue->forget_link( $account_id, (int) $link_id, $token );
					}
				}
			);
		} finally {
			$this->accounts->release_claim( $account_id, $token );
		}
	}

	/**
	 * @param callable|null $guard The caller's check; it throws when the caller may not write any more.
	 * @return void
	 */
	private function guard( ?callable $guard ): void {
		if ( null !== $guard ) {
			call_user_func( $guard );
		}
	}

	/**
	 * Releases the links of a product that was deleted for good: the rows go (see {@see Wpdb_Link_Store::delete_product_rows()}), and
	 * the send history and the `sync_state` rows end the way a detach ends them. Nothing is sent to the marketplace.
	 *
	 * The rows are deleted whether or not an account's sender is running: a sender that still holds a deleted link's queued value
	 * finds no link and drops it. The `sync_state` rows are retired at once only for an account whose claim could be taken.
	 *
	 * @since 2.1.8
	 *
	 * @param int $wc_product_id Product or variation id.
	 * @return int Rows released.
	 * @throws \RuntimeException When the database refuses a write.
	 */
	public function release_deleted( int $wc_product_id ): int {
		$released = $this->links->delete_product_rows( $wc_product_id, $this->retire_feed( 'deleted' ), $this->feed_managed );

		foreach ( $released as $link_id => $account_id ) {
			$this->ledger->forget_sent( $link_id );
		}

		foreach ( array_unique( $released ) as $account_id ) {
			if ( null !== $this->feed_changed ) {
				( $this->feed_changed )( $account_id );
			}
			$token = $this->accounts->claim( $account_id, self::CLAIM_TTL );

			if ( null === $token ) {
				continue;
			}

			try {
				foreach ( array_keys( $released, $account_id, true ) as $link_id ) {
					$this->queue->forget_link( $account_id, $link_id, $token );
				}
			} finally {
				$this->accounts->release_claim( $account_id, $token );
			}
		}

		return count( $released );
	}

	/**
	 * Releases one link whose card the sender has just archived because its product was deleted: the row and its remote identifiers
	 * go, the send history ends, and the link's `sync_state` rows are retired under the claim the caller holds.
	 *
	 * @since 2.1.8
	 *
	 * @param Link_Record $link  The link.
	 * @param string      $token The account claim the sender holds.
	 * @return void
	 * @throws \RuntimeException When the database refuses a write.
	 */
	public function release_link( Link_Record $link, string $token ): void {
		$link_id = (int) $link->link_id();

		$this->links->delete_link( $link_id, $this->retire_feed( 'deleted' ) );
		if ( null !== $this->feed_changed ) {
			( $this->feed_changed )( $link->account_id() );
		}
		$this->ledger->forget_sent( $link_id );
		$this->queue->forget_link( $link->account_id(), $link_id, $token );
	}
}
