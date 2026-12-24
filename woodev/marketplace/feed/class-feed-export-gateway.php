<?php
/**
 * Local gateway for file publication.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Mapping;
use Woodev\Framework\Marketplace\Catalog\Profile;
use Woodev\Framework\Marketplace\Catalog\Validation_Context;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Flows\Export_Gateway;
use Woodev\Framework\Marketplace\Flows\Export_Price_Policy;
use Woodev\Framework\Marketplace\Flows\Receives_Export_Claim;
use Woodev\Framework\Marketplace\Jobs\Import_Report_Observations;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the marketplace's snapshot and submits it to the local catalogue.
 *
 * @since 2.1.56
 */
abstract class Feed_Export_Gateway implements Export_Gateway, Receives_Export_Claim {
	private ?Feed_Publication $publication = null;

	private ?Import_Report_Observations $reports = null;

	private ?Feed_Price_Reconciliation $price_reconciliation = null;

	private ?int $account_id = null;

	private ?int $item_account_id = null;

	/** @var callable|null */
	private $hold;

	/**
	 * Connects this gateway to the framework's publication service.
	 *
	 * @internal
	 * @since 2.1.56
	 * @since 2.1.63 Optional report observations and price reconciliation.
	 * @param Feed_Publication                $publication          Publication service.
	 * @param Import_Report_Observations|null $reports              Normalized report observations.
	 * @param Feed_Price_Reconciliation|null  $price_reconciliation Corrective price queue admission.
	 * @return void
	 */
	final public function connect( Feed_Publication $publication, ?Import_Report_Observations $reports = null, ?Feed_Price_Reconciliation $price_reconciliation = null ): void {
		$this->publication          = $publication;
		$this->reports              = $reports;
		$this->price_reconciliation = $price_reconciliation;
	}

	/**
	 * Requests a rebuild after saving the account's `feed_excluded_categories` setting.
	 *
	 * @since 2.1.57
	 *
	 * @param int $account_id Account id.
	 * @return void
	 */
	final public function feed_categories_changed( int $account_id ): void {
		if ( null !== $this->publication ) {
			$this->publication->categories_changed( $account_id );
		}
	}

	/**
	 * Resolves a removed or cleaned-up listing for reconciliation, listing number first.
	 *
	 * @since 2.1.57
	 *
	 * @param int    $account_id Account id.
	 * @param string $listing_id Remote listing number.
	 * @param string $article    File Id.
	 * @return array{article:string,listing_id:string,reason:string,removed_at:int,tombstone:bool}|null
	 */
	final public function feed_removed_listing( int $account_id, string $listing_id = '', string $article = '' ): ?array {
		return null === $this->publication ? null : $this->publication->removed( $account_id, $listing_id, $article );
	}

	/**
	 * Reads the current published closure for an exact account and file Id.
	 * Keep the returned values with the report correlation record. The publication
	 * time is UTC Unix seconds and records completion of the local XML build.
	 *
	 * @since 2.1.69
	 * @param int    $account_id Account id.
	 * @param string $article    Exact file Id.
	 * @return array{account_id:int,article:string,listing_id:string,offer_version:int,published_at:int}|null
	 */
	final public function feed_published_closure( int $account_id, string $article ): ?array {
		return null === $this->publication ? null : $this->publication->published_closure( $account_id, $article );
	}

	/**
	 * Passes an inactive listing observation correlated to an exact published closure.
	 * Both identifiers must match the same position when supplied together.
	 *
	 * @since 2.1.57
	 *
	 * @param int      $account_id    Account id.
	 * @param string   $article       Exact file Id, or empty when using the listing number alone.
	 * @param string   $listing_id    Exact listing number, or empty when using the file Id alone.
	 * @param int      $observed_at   Inactive observation time in Unix seconds.
	 * @param int|null $offer_version Exact published closure version from the evidence. Omission leaves the row unchanged.
	 * @return void
	 */
	final public function confirm_feed_closure( int $account_id, string $article, string $listing_id, int $observed_at, ?int $offer_version = null ): void {
		if ( null !== $this->publication ) {
			$this->publication->confirm_closed( $account_id, $article, $listing_id, $observed_at, $offer_version );
		}
	}

	/**
	 * Returns the file address and build status after framework wiring.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return array{url:string,built_at:int,error:string,fetches:array<int,array<string,mixed>>,frozen:bool,hold:array{candidate_id:string,previous_count:int,candidate_count:int,removed:int}|null,pending_closures:array<int,array{article:string,removed_reason:string}>}|null
	 */
	final public function feed_status( int $account_id ): ?array {
		return null === $this->publication ? null : $this->publication->status( $account_id );
	}

	/**
	 * Releases the held file identified in feed_status() after caller authorization.
	 *
	 * @internal
	 * @since 2.1.61
	 * @param int    $account_id   Account id.
	 * @param string $candidate_id Identity from feed_status().
	 * @return bool Whether that candidate was released.
	 */
	final public function confirm_held_feed( int $account_id, string $candidate_id ): bool {
		return null !== $this->publication && $this->publication->confirm_held( $account_id, $candidate_id );
	}

	/**
	 * Reads the first complete server-side XML GET for the current stored offer version.
	 *
	 * @since 2.1.60
	 * @param int    $account_id Account id.
	 * @param string $offer_id   Exact offer id in the feed.
	 * @return int|null UTC Unix seconds, or null when tracking is disabled or this version is unconfirmed.
	 */
	final public function feed_first_served_at( int $account_id, string $offer_id ): ?int {
		return $this->publication ? $this->publication->first_served_at( $account_id, $offer_id ) : null;
	}

	/**
	 * Observes a verified normalized report after its rows are stored.
	 *
	 * Use an exact id and a stable, strictly increasing order per distinct report in this account.
	 * A new terminal success signals the ordinary import polls, even when its rows were unchanged.
	 * A successful replay can resume comparison without emitting another completion signal.
	 *
	 * @since 2.1.63
	 * @param int    $account_id Account id.
	 * @param string $report_id  Exact normalized report id, up to 191 bytes.
	 * @param int    $order      Positive order assigned to this report across all its observations.
	 * @param string $state      Processing, success or error (lowercase).
	 * @return bool Whether this is the current successful report, including on retry.
	 */
	final public function observe_import_report( int $account_id, string $report_id, int $order, string $state ): bool {
		return null !== $this->reports && $this->reports->observe( $account_id, $report_id, $order, $state );
	}

	/**
	 * Returns the optional admission API for corrective price sends on this tracked feed.
	 *
	 * @since 2.1.63
	 * @return Feed_Price_Reconciliation|null
	 */
	final public function price_reconciliation(): ?Feed_Price_Reconciliation {
		return $this->price_reconciliation;
	}

	/**
	 * Receives the running export's account guard.
	 *
	 * @since 2.1.56
	 *
	 * @param Account  $account Account receiving the export.
	 * @param callable $hold    Renews the export claim or throws.
	 * @return void
	 */
	final public function receive_export_claim( Account $account, callable $hold ): void {
		$this->account_id = $account->id();
		$this->hold       = $hold;
	}

	/**
	 * Wraps the adapter's snapshot with the export article.
	 *
	 * @since 2.1.56
	 *
	 * @param Link_Record                                  $link      Offer link.
	 * @param \WC_Product                                  $product   Product or variation.
	 * @param Mapping                                      $mapping   Effective mapping.
	 * @param array<string,array<int,array<string,mixed>>> $overrides Link overrides.
	 * @param Profile                                      $profile   Export profile.
	 * @param Validation_Context                           $context   Validated export context.
	 * @return array{article:string,item:array<string,mixed>,price:string,asset_observed?:int}
	 */
	final public function build_item( Link_Record $link, \WC_Product $product, Mapping $mapping, array $overrides, Profile $profile, Validation_Context $context ): array {
		$article = $link->offer_id();

		if ( null === $article || '' === $article ) {
			throw new \InvalidArgumentException( 'A catalogue file item requires an article.' );
		}

		if ( null !== $context->price_error() ) {
			throw new \InvalidArgumentException( $context->price_error() );
		}

		$observed = null === $this->publication ? null : $this->publication->asset_observation();
		$previous = $this->item_account_id;
		$this->item_account_id = $link->account_id();
		try {
			$item = $this->build_feed_item( $link, $product, $mapping, $overrides, $profile, $context );
		} finally {
			$this->item_account_id = $previous;
		}
		$pair = $context->price_pair();
		$row  = [
			'article' => $article,
			'item'    => $item['item'] ?? null,
			'price'   => null === $pair ? ( $item['price'] ?? null ) : Export_Price_Policy::payload( $pair )['price'],
		];
		Feed_Item_Store::encode_item( $row );
		if ( null !== $observed ) {
			$row['asset_observed'] = $observed;
		}

		return $row;
	}

	/**
	 * Gives an opted-in item builder access to its account's asset staging store.
	 *
	 * @since 2.1.59
	 * @return Feed_Asset_Store
	 */
	final protected function feed_assets(): Feed_Asset_Store {
		if ( null === $this->publication || null === $this->item_account_id ) {
			throw new \LogicException( 'Catalogue assets can only be staged while building an item.' );
		}
		return $this->publication->assets( $this->item_account_id );
	}

	/**
	 * Prepares asset references for a returning snapshot under the account build lock.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param int                 $account_id Account id.
	 * @param array<string,mixed> $row       Item envelope.
	 * @return string|null
	 */
	final public function prepare_feed_asset_snapshot( int $account_id, array $row ): ?string {
		return null === $this->publication ? null : $this->publication->prepare_asset_snapshot( $account_id, $row );
	}

	/**
	 * Identifies a gateway whose document opts in to generated assets.
	 *
	 * @internal
	 * @since 2.1.59
	 * @return bool
	 */
	final public function tracks_feed_assets(): bool {
		return null !== $this->publication && $this->publication->tracks_assets();
	}

	/**
	 * Builds a JSON-serializable item. A legacy decimal price is used only when the export context has no price pair.
	 *
	 * @since 2.1.56
	 *
	 * @param Link_Record                                  $link      Offer link.
	 * @param \WC_Product                                  $product   Product or variation.
	 * @param Mapping                                      $mapping   Effective mapping.
	 * @param array<string,array<int,array<string,mixed>>> $overrides Link overrides.
	 * @param Profile                                      $profile   Export profile.
	 * @param Validation_Context                           $context   Validated export context.
	 * @return array{item:array<string,mixed>,price?:string}
	 */
	abstract protected function build_feed_item( Link_Record $link, \WC_Product $product, Mapping $mapping, array $overrides, Profile $profile, Validation_Context $context ): array;

	/**
	 * Stores the batch and leaves its result to article-keyed polling.
	 *
	 * @since 2.1.56
	 *
	 * @param Account                        $account Account.
	 * @param array<int,array<string,mixed>> $items   Built items by link id.
	 * @param string                         $context Calling job.
	 * @return string Empty remote task id for an accepted submission.
	 */
	final public function submit( Account $account, array $items, string $context ): string {
		$this->stage( $account, $items );

		return '';
	}

	/**
	 * Saves snapshots under the export claim.
	 *
	 * @internal
	 * @since 2.1.66
	 *
	 * @param Account                        $account Account.
	 * @param array<int,array<string,mixed>> $items   Built items by link ID.
	 * @return void
	 */
	final public function stage( Account $account, array $items ): void {
		if ( null === $this->publication || $this->account_id !== $account->id() || null === $this->hold ) {
			throw new \LogicException( 'Catalogue file publication requires a connected gateway and an export claim.' );
		}

		$this->publication->submit( $account, $items, $this->hold );
	}
}
