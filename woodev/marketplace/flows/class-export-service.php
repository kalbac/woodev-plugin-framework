<?php
/**
 * Request-time side of the card export.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Bulk_Validation_Report;
use Woodev\Framework\Marketplace\Catalog\Export_Validator;
use Woodev\Framework\Marketplace\Catalog\Rules\Offer_Id_Rule;
use Woodev\Framework\Marketplace\Catalog\Validation_Report;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Feed\Feed_Export_Admission;
use Woodev\Framework\Marketplace\Jobs\Export_Not_Scheduled;
use Woodev\Framework\Marketplace\Jobs\Export_Scheduler;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Ledger\Wpdb_Task_Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * What the products screen, the product tab and the auto-export rule call. It never calls the marketplace: it writes link rows
 * and queues `export_batch` actions.
 *
 * - {@see self::queue()}: expands variable products into their variations (those the marketplace does not sell, as
 *   {@see Export_Facts::is_exportable()} says, are skipped), finds or creates each offer row, validates it with the same inputs
 *   the job will build from, stores the report on a blocked link and queues the valid ones (`unlinked` → `queued`) in batches; a
 *   group the adapter names ({@see Export_Grouping}) is never split between two batches.
 * - {@see self::reset()}: «Сбросить состояние», what a card waits for is cleared without touching the marketplace: a card that was
 *   created there stays linked (`created`), any other goes back to `unlinked`; for a {@see Releases_Reset_Imports} marketplace its
 *   open import items are closed too.
 *
 * @since 2.1.0
 */
final class Export_Service {
	/**
	 * Links.
	 *
	 * @var Wpdb_Link_Store
	 */
	private $links;

	/**
	 * Export inputs.
	 *
	 * @var Export_Context_Builder
	 */
	private $contexts;

	/**
	 * Scheduler.
	 *
	 * @var Export_Scheduler
	 */
	private $scheduler;

	/**
	 * The marketplace's facts, for the question which products become cards.
	 *
	 * @var Export_Facts
	 */
	private $facts;

	/**
	 * Validator with the marketplace's rules.
	 *
	 * @var Export_Validator
	 */
	private $validator;

	/**
	 * Retires the `sync_state` rows of a reset card; null when they stay.
	 *
	 * @var Link_Detacher|null
	 */
	private $detacher;

	/**
	 * Closes the open import items of a reset card; null when the marketplace keeps them ({@see Releases_Reset_Imports}).
	 *
	 * @var Wpdb_Task_Ledger|null
	 */
	private $released;

	/** @var Job_Gate|null Gate for local feed admissions. */
	private ?Job_Gate $local_gate;

	private ?Feed_Export_Admission $admission;

	/**
	 * Creates the service.
	 *
	 * @since 2.1.0
	 * @since 2.1.26 Added `$released`.
	 * @since 2.1.46 Added `$detacher`.
	 *
	 * @param Wpdb_Link_Store            $links     Links.
	 * @param Export_Context_Builder     $contexts  Export inputs.
	 * @param Export_Scheduler           $scheduler Scheduler.
	 * @param Export_Facts               $facts     The marketplace's facts.
	 * @param Export_Validator           $validator Validator with the marketplace's rules.
	 * @param Wpdb_Task_Ledger|null      $released  The task ledger, when a reset also closes the card's open import items
	 *                                              ({@see Releases_Reset_Imports}); null when they stay open.
	 * @param Link_Detacher|null         $detacher  With `$released`, retires the reset links' `sync_state` rows too; null leaves them.
	 * @param Job_Gate|null              $local_gate Account gate for local feed writes.
	 * @param Feed_Export_Admission|null $admission Optional first admission decision.
	 */
	public function __construct( Wpdb_Link_Store $links, Export_Context_Builder $contexts, Export_Scheduler $scheduler, Export_Facts $facts, Export_Validator $validator, ?Wpdb_Task_Ledger $released = null, ?Link_Detacher $detacher = null, ?Job_Gate $local_gate = null, ?Feed_Export_Admission $admission = null ) {
		$this->local_gate = $local_gate;
		$this->admission  = $admission;
		$this->links     = $links;
		$this->contexts  = $contexts;
		$this->scheduler = $scheduler;
		$this->facts     = $facts;
		$this->validator = $validator;
		$this->released  = $released;
		$this->detacher  = $detacher;
	}

	/**
	 * Validates products and queues the valid ones for export.
	 *
	 * @since 2.1.0
	 *
	 * @param Account $account     Account the cards go to.
	 * @param int[]   $product_ids Products or variations; a variable product stands for its variations.
	 * @return Bulk_Validation_Report Keyed by the product or variation id. A valid product is not always queued: the store refuses a
	 *                                card that is being submitted or is archived; {@see self::enqueue()} says which ones were.
	 * @throws \RuntimeException When a link cannot be stored or Action Scheduler refuses a batch.
	 */
	public function queue( Account $account, array $product_ids ): Bulk_Validation_Report {
		return $this->enqueue( $account, $product_ids )['report'];
	}

	/**
	 * Validates products, queues the valid ones and reports what the queue really accepted.
	 *
	 * The link store decides (`queue()` refuses a card that is `submitted` or `archived`), so «valid» and «queued» are different
	 * sets: the products screen must count the second.
	 *
	 * @since 2.1.0
	 *
	 * @since 2.1.8 `$guard`.
	 * @since 2.1.58 `$select`.
	 *
	 * @param Account       $account     Account the cards go to.
	 * @param int[]         $product_ids Products or variations; a variable product stands for its variations.
	 * @param callable|null $guard       `function (): void`, called before every product write, each one on its own (a link created, blocked
	 *                                   or queued, and each rollback after a refused batch); it throws to stop the export. A bulk run passes the check that its
	 *                                   tick still owns the run. Links queued before it throws are replayed by the tick that owns the run now,
	 *                                   which re-plans the part from its saved cursor.
	 * @param callable|null $select      Optional eligibility check for each offer and its existing link.
	 * @return array{report:Bulk_Validation_Report,queued:int[],refused:array<int,string>} `queued`: product ids whose link is now
	 *         `queued`; `refused`: valid product id => the card state that kept it out.
	 * @throws \RuntimeException When a link cannot be stored; {@see Export_Not_Scheduled} when Action Scheduler refuses a batch (its
	 *                           links are put back to the state they had).
	 */
	public function enqueue( Account $account, array $product_ids, ?callable $guard = null, ?callable $select = null ): array {
		if ( null !== $this->local_gate ) {
			[ $current, $wait ] = $this->local_gate->check( $account->id(), Account_Part::PUBLICATION );
			if ( null === $current || $current->adapter_id() !== $account->adapter_id() || $wait > 0 || ! $this->local_gate->allows_writes( $current ) ) {
				throw new \RuntimeException( 'The account cannot change its local catalogue now.' );
			}
			$account = $current;
		}

		$candidates = $this->candidates( $account, $product_ids, $select );
		if ( ! $this->contexts->uses_initial_offer_id() && ! $this->links->stages_local_feed() ) {
			return $this->admit( $account, $candidates, $guard, null );
		}

		// Validate outside the article lock. Keep it through admission and scheduling so a rollback
		// can restore a provisional article before any other export of the account reserves it.
		$checked = iterator_to_array( $candidates, false );
		if ( [] === $checked ) {
			return $this->admit( $account, $checked, $guard, null );
		}

		return $this->links->with_article_admission(
			$account->id(),
			function ( callable $admit_article ) use ( $account, $checked, $guard ): array {
				return $this->admit( $account, $checked, $guard, $admit_article );
			}
		);
	}

	/**
	 * @param Account       $account     Target account.
	 * @param int[]         $product_ids Products or variations.
	 * @param callable|null $select      The caller's eligibility check.
	 * @return \Generator<int,array{\WC_Product,Link_Record|null,Export_Context,Validation_Report}>
	 */
	private function candidates( Account $account, array $product_ids, ?callable $select ): \Generator {
		foreach ( $this->offers( $product_ids ) as $product ) {
			$link = $this->links->find( $account->id(), (int) $product->get_id() );
			if ( null !== $select && ! $select( $product, $link ) ) {
				continue;
			}

			[ $context, $report ] = $this->validate_offer( $account, $product, $link );
			yield [ $product, $link, $context, $report ];
		}
	}

	/**
	 * @param Account                                                                        $account    Target account.
	 * @param iterable<array{\WC_Product,Link_Record|null,Export_Context,Validation_Report}> $candidates Validated products.
	 * @param callable|null                                                                  $guard      The caller's write guard.
	 * @param callable|null                                                                  $admit_article Function to freeze and queue an opted-in article under its account lock.
	 * @phpstan-param (callable(int, string): bool)|null $admit_article
	 * @return array{report:Bulk_Validation_Report,queued:int[],refused:array<int,string>}
	 */
	private function admit( Account $account, iterable $candidates, ?callable $guard, ?callable $admit_article ): array {
		$freeze   = null !== $admit_article;
		$bulk     = new Bulk_Validation_Report();
		$link_ids = [];
		$queued   = [];
		$refused  = [];
		$previous = [];
		$groups   = [];
		$staged   = null;
		$refusal  = $this->admission_refusal( $account );

		try {
			foreach ( $candidates as [ $product, $link, $context, $report ] ) {
				$product_id = (int) $product->get_id();
				if ( $freeze ) {
					$link = $this->links->find( $account->id(), $product_id );
				}

				$article = (string) $context->raw_context()['frozen_offer_id'];
				if ( null !== $refusal && null !== $this->admission ) {
					if ( null === $link || ! $this->admission->was_admitted( $account, $link ) ) {
						$bulk->add( $product_id, self::admission_report( $refusal ) );
						continue;
					}

					// Maintenance under a refusal is for the stored Id, including links predating article freezing.
					if ( $article !== $link->offer_id() ) {
						$article = (string) $link->offer_id();
						[ $context, $report ] = $this->validate_offer( $account, $product, $link->with( [ 'offer_id_frozen' => 1 ] ) );
					}
				}

				$bulk->add( $product_id, $report );
				if ( ! empty( $context->raw_context()['feed_category_error'] )
					|| in_array( Export_Context_Builder::CATALOG_COLLECTION_ERROR, array_column( $report->errors(), 'code' ), true ) ) {
					// These settings can be corrected without creating a product link.
					continue;
				}

				if ( null === $link ) {
					$this->guard( $guard );
				}

				$link = $link ?? $this->create_link( $account, $product, $freeze ? '' : $article );

				if ( null === $link ) {
					continue;
				}

				if ( ! $report->is_valid() ) {
					$this->guard( $guard );

					$first = (array) $report->first_error();
					if ( ! $freeze || self::is_idle( $link ) ) {
						$this->links->record_blocked( (int) $link->link_id(), (string) ( $first['code'] ?? '' ), implode( "\n", array_column( $report->errors(), 'message' ) ), $freeze ? $link->card_state() : null );
					}
					continue;
				}

				$this->guard( $guard );

				$staged   = $link;
				$accepted = null === $admit_article ? $this->links->queue( (int) $link->link_id(), $article ) : $admit_article( (int) $link->link_id(), $article );
				$staged   = null;
				if ( $accepted ) {
					$link_ids[]                          = (int) $link->link_id();
					$queued[]                            = (int) $product->get_id();
					$previous[ (int) $link->link_id() ] = $link;

					if ( $this->facts instanceof Export_Grouping ) {
						$groups[ (int) $link->link_id() ] = $this->facts->export_group( $link, $product );
					}
				} else {
					$refused[ (int) $product->get_id() ] = $link->card_state();
					$current = $freeze ? $this->links->get( (int) $link->link_id() ) : null;
					if ( null !== $current && self::is_idle( $current ) ) {
						// A second export may have claimed the article between validation and the locked write.
						$report = ( new Offer_Id_Rule() )->check( $product, $context->mapping(), $context->profile(), $context->context(), $report );
						$bulk->add( (int) $product->get_id(), $report );

						if ( ! $report->is_valid() ) {
							$this->guard( $guard );
							$this->links->record_blocked( (int) $link->link_id(), Offer_Id_Rule::CODE, implode( "\n", array_column( $report->errors(), 'message' ) ), $current->card_state() );
						}
					}
				}
			}
		} catch ( \Throwable $e ) {
			if ( $freeze ) {
				if ( null !== $staged ) {
					$previous[ (int) $staged->link_id() ] = $staged;
				}

				foreach ( $previous as $before ) {
					$this->guard( $guard );
					$this->links->restore_unscheduled_article( $before, Persistence_Exception::reason_for_merchant( $e ) );
				}
			}

			throw $e;
		}

		if ( [] !== $link_ids ) {
			$this->guard( $guard );
			$this->schedule( $account, $link_ids, $groups, $previous, $guard, $freeze );
		}

		return [
			'report'  => $bulk,
			'queued'  => $queued,
			'refused' => $refused,
		];
	}

	/**
	 * @param Link_Record $link Current offer.
	 * @return bool Whether a pre-admission refusal can still be recorded against the row.
	 */
	private static function is_idle( Link_Record $link ): bool {
		return null === $link->frozen_offer_id() && in_array( $link->card_state(), [ Link_Record::STATE_UNLINKED, Link_Record::STATE_FAILED ], true );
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
	 * Schedules the batches of the links just queued. A link whose batch Action Scheduler refused is taken out of the queue again:
	 * `queued` with no task and no batch is found by nothing (the poll sweep follows tasks), so it would never be exported. It goes
	 * back to the state it was in, and an `unlinked` or `failed` row carries the reason where the merchant reads it.
	 *
	 * @param Account                $account  Account.
	 * @param int[]                  $link_ids Links just queued.
	 * @param array<int,string>      $groups   Link id => the group it is sent with.
	 * @param array<int,Link_Record> $previous Link id => the row before it was queued.
	 * @param callable|null          $guard    Called before every rollback write.
	 * @param bool                   $freeze   Whether admission froze the article.
	 * @return void
	 * @throws Export_Not_Scheduled After the rollback, when some batch was refused.
	 */
	private function schedule( Account $account, array $link_ids, array $groups, array $previous, ?callable $guard, bool $freeze ): void {
		try {
			$this->scheduler->queue_export( $account->id(), $link_ids, $groups );
		} catch ( Export_Not_Scheduled $e ) {
			foreach ( $e->link_ids() as $link_id ) {
				$this->guard( $guard );

				$before = $previous[ $link_id ] ?? null;
				$state  = null === $before ? Link_Record::STATE_UNLINKED : $before->card_state();
				$shown  = in_array( $state, [ Link_Record::STATE_UNLINKED, Link_Record::STATE_FAILED ], true );
				$error  = $shown ? __( 'Не удалось поставить товар в очередь выгрузки: планировщик задач не принял задание. Попробуйте ещё раз.', 'woodev-plugin-framework' ) : null;

				if ( $freeze && null !== $before ) {
					$this->links->restore_unscheduled_article( $before, $error );
				} else {
					$this->links->set_state( $link_id, $state, $error );
				}
			}

			throw $e;
		}
	}

	/**
	 * Builds the confirmation report on the products screen, including diagnostics for saved catalog controls.
	 *
	 * @since 2.1.0
	 *
	 * @param Account $account     Account the cards would go to.
	 * @param int[]   $product_ids Products or variations; a variable product stands for its variations.
	 * @return Bulk_Validation_Report Keyed by the product or variation id.
	 */
	public function preview( Account $account, array $product_ids ): Bulk_Validation_Report {
		$bulk    = new Bulk_Validation_Report();
		$refusal = $this->admission_refusal( $account );

		foreach ( $this->offers( $product_ids ) as $product ) {
			$product_id = (int) $product->get_id();
			$link       = $this->links->find( $account->id(), $product_id );
			if ( null !== $refusal && null !== $this->admission ) {
				if ( null === $link || ! $this->admission->was_admitted( $account, $link ) ) {
					$bulk->add( $product_id, self::admission_report( $refusal ) );
					continue;
				}

				$link = $link->with( [ 'offer_id_frozen' => 1 ] );
			}

			[ , $report ] = $this->validate_offer( $account, $product, $link );
			$bulk->add( $product_id, $report );
		}

		return $bulk;
	}

	/**
	 * Reads the current decision for offers that would enter the feed for the first time.
	 *
	 * @internal
	 * @since 2.1.67
	 *
	 * @param Account $account Selected account.
	 * @return string|null
	 */
	public function admission_refusal( Account $account ): ?string {
		return null === $this->admission ? null : $this->admission->refusal( $account );
	}

	private static function admission_report( string $refusal ): Validation_Report {
		return ( new Validation_Report() )->with_issue( Validation_Report::ERROR, Feed_Export_Admission::CODE, $refusal );
	}

	/**
	 * @param Account          $account Target account.
	 * @param \WC_Product      $product Sellable product or variation.
	 * @param Link_Record|null $link    The offer's existing link.
	 * @return array{Export_Context,Validation_Report}
	 */
	private function validate_offer( Account $account, \WC_Product $product, ?Link_Record $link ): array {
		return $this->contexts->validate( $account, $product, $link, $this->validator );
	}

	/**
	 * «Сбросить состояние»: clears what the products' cards wait for; nothing is sent to the marketplace. A card that was created
	 * there stays linked, any other goes back to `unlinked` ({@see Wpdb_Link_Store::reset_state()}).
	 *
	 * @since 2.1.0
	 *
	 * @param Account $account     Account.
	 * @param int[]   $product_ids Products or variations; a variable product stands for its variations.
	 * @return int|null As {@see self::reset_links()}.
	 * @throws \Woodev\Framework\Marketplace\Data\Persistence_Exception As {@see self::reset_links()}.
	 */
	public function reset( Account $account, array $product_ids ): ?int {
		$link_ids = [];

		foreach ( $this->offers( $product_ids, true ) as $product ) {
			$link = $this->links->find( $account->id(), (int) $product->get_id() );

			if ( null !== $link && $link->is_offer() ) {
				$link_ids[] = (int) $link->link_id();
			}
		}

		return $this->reset_links( $account, $link_ids );
	}

	/**
	 * «Сбросить состояние» for offer rows already known by their link id.
	 *
	 * A card that was created on the marketplace goes back to `created` and keeps its link, so its `sync_state` rows stay: they
	 * describe the card that is still there, and a stock or price waiting to be sent still goes. Any other card goes to `unlinked`.
	 *
	 * For a {@see Releases_Reset_Imports} marketplace the open import items of the links are skipped, and, with a detacher, the
	 * `sync_state` rows of the links that go to `unlinked` are retired ({@see Link_Detacher::reset()}), all in the transaction of
	 * the reset. The send history stays.
	 *
	 * @since 2.1.26
	 * @since 2.1.46 Such a marketplace also retires the `sync_state` rows, under the account claim.
	 * @since 2.1.49 Only the rows of the links that go to `unlinked`; a created card stays linked.
	 *
	 * @param Account $account  Account.
	 * @param int[]   $link_ids Link ids.
	 * @return int|null Links reset; null when the account's sender holds the claim the detacher needs and nothing was changed.
	 * @throws \Woodev\Framework\Marketplace\Data\Persistence_Exception For such a marketplace, when the database refuses a write:
	 *                                                                  nothing is changed then.
	 */
	public function reset_links( Account $account, array $link_ids ): ?int {
		$ledger = $this->released;

		if ( null === $ledger || [] === $link_ids ) {
			return $this->links->reset_state( $account->id(), $link_ids );
		}

		$reset = function ( ?callable $retire = null ) use ( $ledger, $account, $link_ids ): int {
			return $this->links->reset_state(
				$account->id(),
				$link_ids,
				static function () use ( $ledger, $account, $link_ids, $retire ): void {
					$ledger->skip_open_items( $account->id(), $link_ids );

					if ( null !== $retire ) {
						$retire();
					}
				}
			);
		};

		$unlinking = null === $this->detacher ? [] : $this->links->unlinked_by_reset( $account->id(), $link_ids );

		return [] === $unlinking ? $reset() : $this->detacher->reset( $account->id(), $unlinking, $reset );
	}

	/**
	 * Expands the selection into sellable products.
	 *
	 * @param int[] $product_ids Selected ids.
	 * @param bool  $keep_all    Keep the products the marketplace does not sell too (a reset must reach every link).
	 * @return \WC_Product[]
	 */
	private function offers( array $product_ids, bool $keep_all = false ): array {
		$offers = [];

		foreach ( array_unique( array_map( 'intval', $product_ids ) ) as $product_id ) {
			$product = $this->contexts->product( $product_id );

			if ( null === $product ) {
				continue;
			}

			$children = $product->is_type( 'variable' ) ? array_map( 'intval', (array) $product->get_children() ) : [];
			$members  = [] === $children ? [ $product ] : array_filter( array_map( [ $this->contexts, 'product' ], $children ) );

			foreach ( $members as $member ) {
				if ( $keep_all || $this->facts->is_exportable( $member ) ) {
					$offers[ (int) $member->get_id() ] = $member;
				}
			}
		}

		return array_values( $offers );
	}

	/**
	 * Creates the offer row with the adapter's initial sync settings, if supplied.
	 * An opt-in article is only assigned by the subsequent locked queue write.
	 *
	 * @param Account     $account  Account.
	 * @param \WC_Product $product  Product.
	 * @param string      $offer_id Initial legacy article, or empty before locked admission.
	 * @return Link_Record|null
	 * @throws \RuntimeException When the database refuses the insert.
	 */
	private function create_link( Account $account, \WC_Product $product, string $offer_id ): ?Link_Record {
		$flags  = $this->facts instanceof Initial_Link_Sync_Flags ? $this->facts->initial_link_sync_flags( $account, $product ) : [];
		$record = Link_Record::offer(
			$account->id(),
			(int) $product->get_id(),
			(int) $product->get_parent_id(),
			$offer_id,
			[
				'card_state' => Link_Record::STATE_UNLINKED,
				'sync_stock' => (int) ( $flags['sync_stock'] ?? true ),
				'sync_price' => (int) ( $flags['sync_price'] ?? true ),
			]
		);

		$this->links->insert_if_absent( $record );

		return $this->links->find( $account->id(), (int) $product->get_id() );
	}
}
