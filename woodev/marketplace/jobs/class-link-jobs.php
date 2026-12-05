<?php
/**
 * The `link_cards` and `refresh_cards` jobs.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Catalog\Article_Policy;
use Woodev\Framework\Marketplace\Data\Wpdb_Card_Store;
use Woodev\Framework\Marketplace\Data\Claim_Fence;
use Woodev\Framework\Marketplace\Data\Claimed_Writes;
use Woodev\Framework\Marketplace\Data\Link_Progress_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Link_Report_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Diagnostics\Api_Error_Ring;
use Woodev\Framework\Marketplace\Flows\Card_Identity;
use Woodev\Framework\Marketplace\Flows\Card_Linker;
use Woodev\Framework\Marketplace\Flows\Card_List_Source;
use Woodev\Framework\Marketplace\Flows\Card_Matcher;
use Woodev\Framework\Marketplace\Flows\Link_Resolve_Exception;
use Woodev\Framework\Marketplace\Flows\Link_Resolver;
use Woodev\Framework\Marketplace\Flows\Sellable_Units;
use Woodev\Framework\Marketplace\Flows\Unit_Matcher;

defined( 'ABSPATH' ) || exit;

/**
 * Both jobs read the marketplace and write only our tables.
 *
 * **`link_cards( account_id, category_id, attempt )`**
 *
 * 1. The job gate (account enabled, licence, account pause) and the account claim, as for every account-wide run. No write gate:
 *    nothing is sent to the marketplace.
 * 2. The cabinet's cards by the adapter's {@see Link_Resolver}, then the shop's products with an article, then {@see Card_Matcher}.
 * 3. The details of the matched cards; every **exact** pair is linked through {@see Card_Linker}; the **near** pairs go to the report
 *    the merchant confirms one by one ({@see Link_Report_Store}).
 * 4. A summary of the run is stored.
 *
 * For a marketplace that sells units ({@see Sellable_Units}) step 2 reads the products with their barcodes and {@see Unit_Matcher}
 * pairs them by the adapter's match keys; there are no near pairs, and every card the keys do not settle is stored as a conflict
 * for the cards list to show ({@see Link_Report_Store::replace_conflicts()}).
 *
 * **`refresh_cards( account_id, attempt )`** refreshes the stored list of the tab that lists the marketplace's cards
 * ({@see Wpdb_Card_Store}). A resolver that is a {@see Card_List_Source} is read page by page: each page is written before the next is
 * asked for and the cursor is kept after it, and a run stops after {@see self::PAGES_PER_RUN} pages and queues its continuation, so
 * neither memory nor one request's time grows with the cabinet. Any other resolver is read in one piece ({@see Link_Resolver::snapshot()})
 * and written in batches. Only after the last page are the cards the refresh did not see swept.
 *
 * **`refresh_card_rows( account_id, offer_ids, attempt )`** rewrites the rows of the cards a notification named, from
 * {@see Card_List_Source::list_cards()}; a card the marketplace no longer knows is left to the next full refresh.
 *
 * **`refresh_cards_daily()`** queues `refresh_cards` for every enabled account whose list was loaded once.
 *
 * Failures follow the adapter's {@see Error_Classifier}: a refused credential pauses the account, a wait is not an attempt, a
 * server error retries on the {@see Backoff} ladder up to {@see self::MAX_ATTEMPTS}; any other refusal ends the run with its text
 * shown to the merchant. Nothing is thrown out of the job.
 *
 * @since 2.1.0
 */
final class Link_Jobs {
	public const MAX_ATTEMPTS = Account_Job::MAX_ATTEMPTS;

	/**
	 * Pages one `refresh_cards` run reads before it queues its continuation: with Ozon's 1000 cards a page, two requests each, a run
	 * stays well inside a request's time limit.
	 *
	 * @since 2.1.13
	 */
	public const PAGES_PER_RUN = 5;

	private const FAILURE_CODE = 'link_cards_failed';
	private const RENEW_EVERY  = 100;

	/**
	 * The gate → claim → work → classify skeleton.
	 *
	 * @var Account_Job
	 */
	private $job;

	/**
	 * Links.
	 *
	 * @var Wpdb_Link_Store
	 */
	private $links;

	/**
	 * Linker.
	 *
	 * @var Card_Linker
	 */
	private $linker;

	/**
	 * Lists the shop's products with an article: `function ( ?int $category_id ): array`, see `Shop_Sku_Source::products()`.
	 *
	 * @var callable
	 */
	private $shop_products;

	/**
	 * Reports.
	 *
	 * @var Link_Report_Store
	 */
	private $reports;

	/**
	 * The stored list of the cards.
	 *
	 * @var Wpdb_Card_Store
	 */
	private $cards;

	/**
	 * Ids of the enabled accounts: `function (): int[]`; the daily run refreshes their lists.
	 *
	 * @var callable
	 */
	private $account_ids;

	/**
	 * Scheduler.
	 *
	 * @var Link_Scheduler
	 */
	private $scheduler;

	/**
	 * The marketplace's side of the cabinet reads.
	 *
	 * @var Link_Resolver
	 */
	private $resolver;

	/**
	 * The marketplace's article rules.
	 *
	 * @var Article_Policy
	 */
	private $articles;

	/**
	 * Unix time: `function (): int`.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Where an interrupted run left off.
	 *
	 * @var Link_Progress_Store
	 */
	private $progress;

	/**
	 * The adapter's unit rules; null for a marketplace whose article is the SKU.
	 *
	 * @var Sellable_Units|null
	 */
	private $units;

	/**
	 * Creates the jobs.
	 *
	 * @since 2.1.0
	 * @since 2.1.23 `$units`.
	 *
	 * @param Job_Gate            $gate       Job gate.
	 * @param Wpdb_Link_Store     $links      Links.
	 * @param Card_Linker         $linker     Linker.
	 * @param callable            $shop       `function ( ?int $category_id, int $account_id ): array`, the shop's products with an article (`Shop_Sku_Source::products()`), for units `Unit_Product_Source::products()`.
	 * @param Link_Report_Store   $reports    Reports.
	 * @param Wpdb_Card_Store     $cards      The stored list of the cards.
	 * @param Link_Scheduler      $scheduler  Scheduler.
	 * @param Link_Resolver       $resolver   The adapter's cabinet reader.
	 * @param Article_Policy      $articles   The adapter's article rules.
	 * @param Error_Classifier    $classifier The adapter's error classifier.
	 * @param Api_Error_Ring      $ring       Error ring.
	 * @param callable            $log_error  `function ( string $line ): void`.
	 * @param Link_Progress_Store $progress   Progress of interrupted runs.
	 * @param callable|null       $clock      `function (): int`; the system clock when null.
	 * @param callable|null       $account_ids `function (): int[]`, the enabled accounts the daily run refreshes; none when null.
	 * @param Sellable_Units|null $units       The adapter, when it sells units.
	 */
	public function __construct( Job_Gate $gate, Wpdb_Link_Store $links, Card_Linker $linker, callable $shop, Link_Report_Store $reports, Wpdb_Card_Store $cards, Link_Scheduler $scheduler, Link_Resolver $resolver, Article_Policy $articles, Error_Classifier $classifier, Api_Error_Ring $ring, callable $log_error, Link_Progress_Store $progress, ?callable $clock = null, ?callable $account_ids = null, ?Sellable_Units $units = null ) {
		$this->units         = $units;
		$this->links         = $links;
		$this->linker        = $linker;
		$this->shop_products = $shop;
		$this->reports       = $reports;
		$this->cards         = $cards;
		$this->account_ids   = $account_ids ?? static function (): array {
			return [];
		};
		$this->scheduler     = $scheduler;
		$this->resolver      = $resolver;
		$this->articles      = $articles;
		$this->progress      = $progress;
		$this->clock         = $clock ?? 'time';
		$this->job           = new Account_Job( $gate, $classifier, $ring, $log_error, $resolver->list_path(), self::FAILURE_CODE, [ Link_Resolve_Exception::class ], Account_Job::MAX_PUT_OFFS, Account_Part::PRICES );
	}

	/**
	 * Hooks both jobs.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( $this->scheduler->link_hook(), [ $this, 'link_cards' ], 10, 4 );
		add_action( $this->scheduler->refresh_hook(), [ $this, 'refresh_cards' ], 10, 3 );
		add_action( $this->scheduler->rows_hook(), [ $this, 'refresh_card_rows' ], 10, 4 );
		add_action( $this->scheduler->daily_hook(), [ $this, 'refresh_daily' ] );
	}

	/**
	 * Runs `link_cards`.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $account_id  Account id.
	 * @param mixed $category_id Product category, 0 for the whole shop.
	 * @param mixed $attempt     Failed attempts so far.
	 * @param mixed $put_offs    Waits so far (2.1.12); absent on a job that has not waited.
	 * @return void
	 */
	public function link_cards( $account_id = 0, $category_id = 0, $attempt = 0, $put_offs = 0 ): void {
		$account_id  = (int) $account_id;
		$category_id = (int) $category_id;
		$attempt     = (int) $attempt;

		$this->job->run(
			$account_id,
			$this->scheduler->link_hook(),
			function ( int $delay, int $failures, int $waits ) use ( $account_id, $category_id ): bool {
				return $this->scheduler->retry_link( $account_id, $category_id, $failures, $delay, $waits );
			},
			function ( string $text, ?Claim_Fence $fence = null ) use ( $account_id ): void {
				$this->give_up_link( $account_id, $text, $fence );
			},
			$attempt,
			function ( Account $account, Claim_Fence $fence ) use ( $category_id ): void {
				$this->link_run( $account, $fence, $category_id > 0 ? $category_id : null );
			},
			max( 0, (int) $put_offs )
		);
	}

	/**
	 * Runs `refresh_cards`.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $account_id Account id.
	 * @param mixed $attempt    Failed attempts so far.
	 * @param mixed $put_offs   Waits so far (2.1.12); absent on a job that has not waited.
	 * @return void
	 */
	public function refresh_cards( $account_id = 0, $attempt = 0, $put_offs = 0 ): void {
		$account_id = (int) $account_id;
		$attempt    = (int) $attempt;

		$this->job->run(
			$account_id,
			$this->scheduler->refresh_hook(),
			function ( int $delay, int $failures, int $waits ) use ( $account_id ): bool {
				return $this->scheduler->retry_refresh( $account_id, $failures, $delay, $waits );
			},
			function ( string $text, ?Claim_Fence $fence = null ) use ( $account_id ): void {
				$this->give_up_refresh( $account_id, $text, $fence );
			},
			$attempt,
			function ( Account $account, Claim_Fence $fence ): void {
				$this->refresh_run( $account, $fence );
			},
			max( 0, (int) $put_offs )
		);
	}

	/**
	 * Runs `refresh_card_rows`: rewrites the rows of the cards a notification named. Does nothing for a resolver that cannot read single
	 * cards. A failure is only logged: the merchant's screen keeps the row as it was, and the daily refresh brings it up to date.
	 *
	 * @since 2.1.13
	 *
	 * @param mixed $account_id Account id.
	 * @param mixed $offer_ids  Articles.
	 * @param mixed $attempt    Failed attempts so far.
	 * @param mixed $put_offs   Waits so far.
	 * @return void
	 */
	public function refresh_card_rows( $account_id = 0, $offer_ids = [], $attempt = 0, $put_offs = 0 ): void {
		$account_id = (int) $account_id;
		$offer_ids  = array_values( array_filter( array_map( 'strval', (array) $offer_ids ), 'strlen' ) );
		$source     = $this->resolver;

		if ( ! $source instanceof Card_List_Source || [] === $offer_ids ) {
			return;
		}

		$this->job->run(
			$account_id,
			$this->scheduler->rows_hook(),
			function ( int $delay, int $failures, int $waits ) use ( $account_id, $offer_ids ): bool {
				return $this->scheduler->retry_rows( $account_id, $offer_ids, $failures, $delay, $waits );
			},
			static function (): void {
				// The account job has logged it; the row stays as the last refresh left it.
			},
			(int) $attempt,
			function ( Account $account, Claim_Fence $fence ) use ( $source, $offer_ids ): void {
				$cards = $source->list_cards( $account, $this->scheduler->rows_hook(), $offer_ids );

				$this->write_held(
					$account->id(),
					$fence,
					function ( Claimed_Writes $writes ) use ( $account, $cards ): void {
						$this->cards->forget_cached( $account->id() );
						$this->cards->upsert( $account->id(), $cards, $this->cards->current_run( $account->id() ), 0, (int) call_user_func( $this->clock ), $writes );
					}
				);
			},
			max( 0, (int) $put_offs )
		);
	}

	/**
	 * Runs `refresh_cards_daily`: queues the refresh of every enabled account whose list was loaded once and is not being refreshed.
	 * An account whose merchant never opened the list costs the marketplace nothing.
	 *
	 * @since 2.1.13
	 *
	 * @return void
	 */
	public function refresh_daily(): void {
		foreach ( (array) call_user_func( $this->account_ids ) as $account_id ) {
			$account_id = (int) $account_id;

			if ( $account_id <= 0 || ! $this->cards->has_list( $account_id ) || $this->cards->is_refreshing( $account_id ) ) {
				continue;
			}

			$this->cards->mark_refreshing( $account_id );

			if ( ! $this->scheduler->refresh_cards( $account_id ) ) {
				$this->cards->fail( $account_id, __( 'Не удалось поставить ежедневное обновление списка в очередь. Проверьте, что в WooCommerce работает планировщик задач (Action Scheduler).', 'woodev-plugin-framework' ) );
			}
		}
	}

	/**
	 * Records that a link run gave up: its cursor goes, the summary says why.
	 *
	 * @param int              $account_id Account id.
	 * @param string           $text       Text for the merchant.
	 * @param Claim_Fence|null $fence      The claim of the failed run; null when the job gave up before taking one.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over: nothing was recorded.
	 */
	private function give_up_link( int $account_id, string $text, ?Claim_Fence $fence ): void {
		$this->write_outcome(
			$account_id,
			$fence,
			function ( ?Claimed_Writes $writes ) use ( $account_id, $text ): void {
				$this->progress->clear( $account_id, Link_Progress_Store::KIND_LINK, $writes );
				$this->reports->save_run(
					$account_id,
					[
						'finished_at' => (int) call_user_func( $this->clock ),
						'error'       => $text,
					],
					$writes
				);
			}
		);
	}

	/**
	 * Records that a refresh gave up: its cursor goes, the list keeps the reason.
	 *
	 * @param int              $account_id Account id.
	 * @param string           $text       Text for the merchant.
	 * @param Claim_Fence|null $fence      The claim of the failed run; null when the job gave up before taking one.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over: nothing was recorded.
	 */
	private function give_up_refresh( int $account_id, string $text, ?Claim_Fence $fence ): void {
		$this->write_outcome(
			$account_id,
			$fence,
			function ( ?Claimed_Writes $writes ) use ( $account_id, $text ): void {
				$this->progress->clear( $account_id, Link_Progress_Store::KIND_REFRESH, $writes );
				$this->cards->forget_cached( $account_id );
				$this->cards->fail( $account_id, $text, $writes );
			}
		);
	}

	/**
	 * Writes the outcome of a job that gave up: under the claim of the run that failed, or plainly when none was taken.
	 *
	 * @param int              $account_id Account id.
	 * @param Claim_Fence|null $fence      The run's claim, or null.
	 * @param callable         $write      `function ( ?Claimed_Writes ): void`.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over.
	 */
	private function write_outcome( int $account_id, ?Claim_Fence $fence, callable $write ): void {
		if ( null === $fence ) {
			$write( null );

			return;
		}

		$this->write_held( $account_id, $fence, $write );
	}

	/**
	 * Tells the job when an interrupted run kept more than it started with, so a long walk with now and then a wait is not cut off.
	 *
	 * @param array<string,mixed> $before The saved state the run started from.
	 * @param array<string,mixed> $after  The state it kept.
	 * @return void
	 */
	private function note_progress( array $before, array $after ): void {
		if ( $before !== $after ) {
			$this->job->made_progress();
		}
	}

	/**
	 * Links the cards of the cabinet that match the shop's products.
	 *
	 * @param Account     $account     Account.
	 * @param Claim_Fence $fence       The run's claim.
	 * @param int|null    $category_id Product category to link, or null for the whole shop.
	 * @return void
	 * @throws \Throwable Whatever interrupted the run (a governor wait, a lost claim), after its progress was kept.
	 */
	private function link_run( Account $account, Claim_Fence $fence, ?int $category_id ): void {
		$account_id = $account->id();
		$context    = $this->scheduler->link_hook();
		$renew      = function () use ( $account_id, $fence ): void {
			$this->job->hold( $account_id, $fence );
		};

		$this->progress->forget_cached( $account_id, Link_Progress_Store::KIND_LINK );
		$record = $this->progress->load( $account_id, Link_Progress_Store::KIND_LINK, (int) $category_id, (int) call_user_func( $this->clock ) );

		$state  = $record['state'] + [
			'catalogue' => [],
			'details'   => [],
		];
		$before = $state;

		try {
			$cards    = $this->resolver->catalogue( $account, $context, $renew, $state['catalogue'] );
			$products = call_user_func( $this->shop_products, $category_id, $account_id );
			$matched  = $this->match( $account_id, $cards, $products );

			$renew();
			$details = $this->resolver->details(
				$account,
				$context,
				array_merge( array_column( $matched['exact'], 'card' ), array_column( $matched['near'], 'card' ) ),
				$renew,
				$state['details']
			);

			$tally = $this->link_exact( $account_id, $matched, $details, $fence, $renew );
		} catch ( \Throwable $e ) {
			// A governor wait comes back later: keep the pages and detail requests already answered.
			$this->note_progress( $before, $state );
			$record['state'] = $state;
			$this->keep_progress( $account_id, $fence, Link_Progress_Store::KIND_LINK, $record );

			throw $e;
		}

		$summary = [
			'cards'          => count( $cards ),
			'linked'         => $tally['linked'],
			'already_linked' => $tally['already_linked'],
			'busy'           => $tally['busy'],
			'near_matches'   => count( $matched['near'] ),
			'ambiguous'      => $matched['ambiguous'],
			'category_id'    => (int) $category_id,
			'error'          => '',
		];

		$this->write_report( $account_id, $fence, $category_id, $products, $matched, $details, $summary );
	}

	/**
	 * Writes what a finished link run found, then its summary, and only then drops its cursor — each under the run's claim.
	 *
	 * @param int                               $account_id  Account id.
	 * @param Claim_Fence                       $fence       The run's claim.
	 * @param int|null                          $category_id Product category the run covered, or null for the whole shop.
	 * @param array<int,array<string,mixed>>    $products    The shop products the run covered.
	 * @param array<string,mixed>               $matched     Result of the matcher.
	 * @param array<string,array<string,mixed>> $details     Card details by `offer_id`.
	 * @param array<string,mixed>               $summary     The run's summary, without `finished_at` and `near_dropped`.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over.
	 */
	private function write_report( int $account_id, Claim_Fence $fence, ?int $category_id, array $products, array $matched, array $details, array $summary ): void {
		$this->write_held(
			$account_id,
			$fence,
			function ( Claimed_Writes $writes ) use ( $account_id, $category_id, $products, $matched, $details, $summary ): void {
				$this->reports->forget_cached( $account_id );

				$entries = $this->near_entries( $matched['near'], $details );

				if ( null !== $category_id ) {
					$entries = array_merge( $this->near_entries_outside( $account_id, $products ), $entries );
				}

				$summary['near_dropped'] = $this->reports->replace_near_matches( $account_id, $entries, $writes );

				if ( null !== $this->units ) {
					$covered = null === $category_id ? null : array_map( 'intval', array_column( $products, 'id' ) );
					$this->reports->replace_conflicts( $account_id, self::conflict_entries( $matched['conflicts'] ), $covered, $writes );
				}

				$summary['finished_at'] = (int) call_user_func( $this->clock );

				$this->reports->save_run( $account_id, $summary, $writes );
				$this->progress->clear( $account_id, Link_Progress_Store::KIND_LINK, $writes );
			}
		);
	}

	/**
	 * Keeps the cursor of an interrupted run, under its claim.
	 *
	 * @param int                                                       $account_id Account id.
	 * @param Claim_Fence                                               $fence      The run's claim.
	 * @param string                                                    $kind       {@see Link_Progress_Store::KIND_LINK} or {@see Link_Progress_Store::KIND_REFRESH}.
	 * @param array{started_at:int,scope:int,state:array<string,mixed>} $record     The progress record.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over: the cursor is the new owner's.
	 */
	private function keep_progress( int $account_id, Claim_Fence $fence, string $kind, array $record ): void {
		$this->write_held(
			$account_id,
			$fence,
			function ( Claimed_Writes $writes ) use ( $account_id, $kind, $record ): void {
				$this->progress->save( $account_id, $kind, $record, $writes );
			}
		);
	}

	/**
	 * Pairs the cabinet's cards with the shop's products, by article or, for units, by the adapter's match keys.
	 *
	 * @param int                            $account_id Account id.
	 * @param array<int,array<string,mixed>> $cards      Cards.
	 * @param array<int,array<string,mixed>> $products   Products.
	 * @return array<string,mixed> The result of {@see Card_Matcher::match()}; for units also `conflicts`.
	 */
	private function match( int $account_id, array $cards, array $products ): array {
		$linked = $this->links->identity_map( $account_id );

		if ( null === $this->units ) {
			return Card_Matcher::match( $cards, $products, $linked, $this->articles );
		}

		$matched = Unit_Matcher::match( $cards, $products, $linked, $this->units );

		return $matched + [
			'near'      => [],
			'ambiguous' => count( $matched['conflicts'] ),
		];
	}

	/**
	 * Reduces the matcher's conflicts to what the report stores.
	 *
	 * @param array<int,array{card:array<string,mixed>,reason:string,product_ids:int[]}> $conflicts Conflicts.
	 * @return array<int,array{offer_id:string,reason:string,product_ids:int[]}>
	 */
	private static function conflict_entries( array $conflicts ): array {
		return array_map(
			static function ( array $conflict ): array {
				return [
					'offer_id'    => (string) $conflict['card']['offer_id'],
					'reason'      => $conflict['reason'],
					'product_ids' => $conflict['product_ids'],
				];
			},
			$conflicts
		);
	}

	/**
	 * Links every exact pair.
	 *
	 * @param int                               $account_id Account id.
	 * @param array<string,mixed>               $matched    Result of the matcher.
	 * @param array<string,array<string,mixed>> $details Card details by `offer_id`.
	 * @param Claim_Fence                       $fence      The run's claim.
	 * @param callable                          $renew      Extends the claim or throws.
	 * @return array{linked:int,already_linked:int,busy:int}
	 * @throws Claim_Lost When a write finds the claim taken over.
	 */
	private function link_exact( int $account_id, array $matched, array $details, Claim_Fence $fence, callable $renew ): array {
		$tally = [
			'linked'         => 0,
			'already_linked' => $matched['already_linked_cards'] + $matched['already_linked_products'],
			'busy'           => 0,
		];

		foreach ( $matched['exact'] as $index => $pair ) {
			if ( 0 === $index % self::RENEW_EVERY ) {
				$renew();
			}

			$this->link_pair( $account_id, $pair, $details, $fence, $tally );
		}

		return $tally;
	}

	/**
	 * Links one exact pair and counts the outcome.
	 *
	 * @param int                                           $account_id Account id.
	 * @param array<string,mixed>                           $pair       `product` and `card`.
	 * @param array<string,array<string,mixed>>             $details    Card details by `offer_id`.
	 * @param Claim_Fence                                   $fence      The run's claim.
	 * @param array{linked:int,already_linked:int,busy:int} $tally      Counters, updated.
	 * @return void
	 * @throws Claim_Lost When the write finds the claim taken over.
	 */
	private function link_pair( int $account_id, array $pair, array $details, Claim_Fence $fence, array &$tally ): void {
		$card = $this->confirm( $pair['card'], $details );

		// The marketplace did not return the card's detail, or returned another article for it: the next run tries again.
		if ( null === $card ) {
			++$tally['busy'];
			return;
		}

		if ( ! empty( $pair['card']['archived'] ) ) {
			$card['state'] = Link_Record::STATE_ARCHIVED;
		}

		$outcome = $this->linker->link( $account_id, (int) $pair['product']['id'], (int) $pair['product']['parent_id'], $card, $fence );

		if ( Card_Linker::CLAIM_LOST === $outcome ) {
			throw new Claim_Lost( 'The account claim was taken over before a link was written.' );
		}

		if ( Card_Linker::KEY_TOO_LONG === $outcome ) {
			$this->note_card( $account_id, $fence, (string) $card['offer_id'], Card_Linker::message( $outcome ) );
		}

		if ( Card_Linker::LINKED === $outcome ) {
			++$tally['linked'];
		} elseif ( Card_Linker::PRODUCT_LINKED === $outcome || Card_Linker::CARD_LINKED === $outcome ) {
			++$tally['already_linked'];
		} else {
			++$tally['busy'];
		}
	}

	/**
	 * Keeps what the merchant should know about a card that was not linked, under the run's claim.
	 *
	 * @param int         $account_id Account id.
	 * @param Claim_Fence $fence      The run's claim.
	 * @param string      $offer_id   Article of the card.
	 * @param string      $text       The sentence the merchant reads.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over.
	 */
	private function note_card( int $account_id, Claim_Fence $fence, string $offer_id, string $text ): void {
		$this->write_held(
			$account_id,
			$fence,
			function ( Claimed_Writes $writes ) use ( $account_id, $offer_id, $text ): void {
				$this->reports->forget_cached( $account_id );
				$this->reports->set_import_note( $account_id, $offer_id, $text, '', $writes );
			}
		);
	}

	/**
	 * Confirms a summary card with its detail: the adapter's answer, and the framework's own check that it is still the same remote
	 * card. A card replaced between the list and the detail by another one with the same article is refused here, whatever the
	 * adapter's {@see Link_Resolver::confirmed()} made of the article.
	 *
	 * @param array<string,mixed>               $summary Summary card.
	 * @param array<string,array<string,mixed>> $details Card details by `offer_id`.
	 * @return array<string,mixed>|null Null when there is no detail, it names another article, or it is another remote card.
	 */
	private function confirm( array $summary, array $details ): ?array {
		$card = $this->resolver->confirmed( $summary, $details[ (string) $summary['offer_id'] ] ?? null );

		return null !== $card && Card_Identity::same( $summary, $card ) ? $card : null;
	}

	/**
	 * The entries of the stored report that a run over some products did not look at: a run of one category must not wipe the
	 * pairs of the others.
	 *
	 * @param int                            $account_id Account id.
	 * @param array<int,array<string,mixed>> $products   The shop products the run covered.
	 * @return array<int,array<string,mixed>>
	 */
	private function near_entries_outside( int $account_id, array $products ): array {
		$covered = array_map( 'intval', array_column( $products, 'id' ) );

		return array_values(
			array_filter(
				$this->reports->near_matches( $account_id ),
				static function ( array $entry ) use ( $covered ): bool {
					return ! in_array( (int) ( $entry['wc_product_id'] ?? 0 ), $covered, true );
				}
			)
		);
	}

	/**
	 * Builds the entries of the near-match report.
	 *
	 * @param array<int,array<string,mixed>>    $near    Near pairs of the matcher.
	 * @param array<string,array<string,mixed>> $details Card details by `offer_id`.
	 * @return array<int,array<string,mixed>>
	 */
	private function near_entries( array $near, array $details ): array {
		$entries = [];

		foreach ( $near as $pair ) {
			$card = $this->confirm( $pair['card'], $details );

			if ( null === $card ) {
				continue; // No detail, or a detail that names another article: the pair would store a card that is not one.
			}

			$entries[] = [
				'wc_product_id' => (int) $pair['product']['id'],
				'wc_parent_id'  => (int) $pair['product']['parent_id'],
				'wc_sku'        => (string) $pair['product']['sku'],
				'relation'      => (string) $pair['relation'],
				'card'          => $card,
			];
		}

		return $entries;
	}

	private function refresh_run( Account $account, Claim_Fence $fence ): void {
		$account_id = $account->id();
		$now        = (int) call_user_func( $this->clock );

		$this->cards->forget_cached( $account_id );
		$this->progress->forget_cached( $account_id, Link_Progress_Store::KIND_REFRESH );

		$record     = $this->progress->load( $account_id, Link_Progress_Store::KIND_REFRESH, 0, $now );
		$saved      = (int) ( $record['state']['run'] ?? 0 );
		$run        = 0;

		$this->write_held(
			$account_id,
			$fence,
			function ( Claimed_Writes $writes ) use ( $account_id, $now, $saved, &$run ): void {
				$run = $this->cards->begin_refresh( $account_id, $now, $saved, $writes );
			}
		);

		// Only the keys of this job: a record an older framework left holds the adapter's whole read, which must not be saved again.
		$state  = $run === $saved ? [
			'run'      => $run,
			'page'     => (array) ( $record['state']['page'] ?? [] ),
			'position' => max( 1, (int) ( $record['state']['position'] ?? 1 ) ),
		] : [
			'run'      => $run,
			'page'     => [],
			'position' => 1,
		];
		$before = $state;

		try {
			if ( $this->resolver instanceof Card_List_Source ) {
				if ( ! $this->refresh_pages( $account, $fence, $this->resolver, $state, $record ) ) {
					$this->continue_refresh( $account_id );
					return;
				}
			} else {
				$this->refresh_whole( $account, $fence, $state );
			}
		} catch ( Claim_Lost $e ) {
			throw $e; // The cursor is the new claim owner's now: a run that lost the claim must not write over it.
		} catch ( \Throwable $e ) {
			$this->note_progress( $before, $state );
			$record['state'] = $state;

			// A run that lost the claim meanwhile ends here as `Claim_Lost`: it comes back later and gives nothing up.
			$this->keep_progress( $account_id, $fence, Link_Progress_Store::KIND_REFRESH, $record );

			throw $e;
		}

		$this->job->hold( $account_id, $fence );

		// Null: a newer refresh finished meanwhile, or the claim was taken over; that run's list and cursor stand.
		if ( null !== $this->cards->finish_refresh( $account_id, $run, (int) call_user_func( $this->clock ), $fence ) ) {
			$this->progress->clear( $account_id, Link_Progress_Store::KIND_REFRESH, $this->cards->claimed_writes( $account_id, $fence ) );
		}
	}

	/**
	 * Reads up to {@see self::PAGES_PER_RUN} pages, writing each and keeping the cursor after it: a run cut off by the request's time
	 * limit goes on from the last page it wrote.
	 *
	 * @param Account                                                   $account Account.
	 * @param Claim_Fence                                               $fence   The run's claim.
	 * @param Card_List_Source                                          $source  The resolver, read by page.
	 * @param array<string,mixed>                                       $state   `run`, `page` (the adapter's cursor) and `position`; updated.
	 * @param array{started_at:int,scope:int,state:array<string,mixed>} $record  The progress record, saved with every page.
	 * @return bool True when the last page was read.
	 * @throws \Throwable Whatever interrupted the read.
	 */
	private function refresh_pages( Account $account, Claim_Fence $fence, Card_List_Source $source, array &$state, array $record ): bool {
		$renew = $this->renewal( $account->id(), $fence );

		for ( $read = 0; $read < self::PAGES_PER_RUN; $read++ ) {
			if ( $read > 0 ) {
				$renew();
			}

			$page  = $source->list_page( $account, $this->scheduler->refresh_hook(), $renew, $state['page'] );
			$cards = (array) ( $page['cards'] ?? [] );
			$next  = array_merge( $state, [ 'position' => $state['position'] + count( $cards ) ] );

			$record['state'] = $next;
			$this->write_page( $account->id(), $fence, $cards, (int) $state['position'], $record );
			$state = $next;

			if ( ! empty( $page['done'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Writes one page of the list, then the sign of life, then the cursor behind it: a run cut off between them reads the page again.
	 *
	 * @param int                                                       $account_id Account id.
	 * @param Claim_Fence                                               $fence      The run's claim.
	 * @param array<int,array<string,mixed>>                            $cards      The page's list rows.
	 * @param int                                                       $position   Place of the first of them in the marketplace's order.
	 * @param array{started_at:int,scope:int,state:array<string,mixed>} $record     The progress record as it is after this page.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over.
	 */
	private function write_page( int $account_id, Claim_Fence $fence, array $cards, int $position, array $record ): void {
		$this->write_held(
			$account_id,
			$fence,
			function ( Claimed_Writes $writes ) use ( $account_id, $cards, $position, $record ): void {
				$now = (int) call_user_func( $this->clock );

				$this->cards->upsert( $account_id, $cards, (int) $record['state']['run'], $position, $now, $writes );
				$this->cards->touch( $account_id, $now, $writes );
				$this->progress->save( $account_id, Link_Progress_Store::KIND_REFRESH, $record, $writes );
			}
		);
	}

	/**
	 * Reads the cabinet in one piece from a resolver that cannot page it, and writes it in batches.
	 *
	 * @param Account             $account Account.
	 * @param Claim_Fence         $fence   The run's claim.
	 * @param array<string,mixed> $state   `run`, and `page`, the resolver's cursor; updated.
	 * @return void
	 * @throws \Throwable Whatever interrupted the read.
	 */
	private function refresh_whole( Account $account, Claim_Fence $fence, array &$state ): void {
		$account_id = $account->id();
		$run        = (int) $state['run'];
		$cards      = $this->resolver->snapshot( $account, $this->scheduler->refresh_hook(), $this->renewal( $account_id, $fence ), $state['page'] );

		foreach ( array_chunk( $cards, Wpdb_Card_Store::BATCH ) as $index => $chunk ) {
			$this->write_held(
				$account_id,
				$fence,
				function ( Claimed_Writes $writes ) use ( $account_id, $chunk, $run, $index ): void {
					$this->cards->upsert( $account_id, $chunk, $run, 1 + $index * Wpdb_Card_Store::BATCH, (int) call_user_func( $this->clock ), $writes );
				}
			);
		}
	}

	/**
	 * What an adapter's read calls between its requests to keep the claim.
	 *
	 * @param int         $account_id Account id.
	 * @param Claim_Fence $fence      The run's claim.
	 * @return callable `function (): void`, extends the claim or throws.
	 */
	private function renewal( int $account_id, Claim_Fence $fence ): callable {
		return function () use ( $account_id, $fence ): void {
			$this->job->hold( $account_id, $fence );
		};
	}

	/**
	 * Extends the claim, makes writes of the jobs' records (the cards list, the cursors, the reports) that each carry the claim ({@see Claimed_Writes}), and checks that the run
	 * still holds it: the read before them may have outlasted the claim, and the process may stall at any point.
	 *
	 * @param int         $account_id Account id.
	 * @param Claim_Fence $fence      The run's claim.
	 * @param callable    $write      `function ( Claimed_Writes ): void`, writes rows, a record or a cursor.
	 * @return void
	 * @throws Claim_Lost When the claim is not the run's: what it wrote after losing it changed nothing.
	 */
	private function write_held( int $account_id, Claim_Fence $fence, callable $write ): void {
		$this->job->hold( $account_id, $fence );

		$writes = $this->cards->claimed_writes( $account_id, $fence );

		$write( $writes );

		if ( ! $writes->held() ) {
			throw new Claim_Lost( 'The account claim was taken over during a write of the job.' );
		}
	}

	/**
	 * Queues the next part of a refresh that spent its page budget. The part that ran made progress, so it starts with fresh counters.
	 *
	 * @param int $account_id Account id.
	 * @return void
	 * @throws \RuntimeException When Action Scheduler refuses it: the job then records the failure, and the button starts it again.
	 */
	private function continue_refresh( int $account_id ): void {
		if ( ! $this->scheduler->retry_refresh( $account_id, 0, 1 ) ) {
			throw new \RuntimeException( __( 'Не удалось поставить продолжение загрузки списка в очередь.', 'woodev-plugin-framework' ) );
		}
	}
}
