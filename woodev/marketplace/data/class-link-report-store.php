<?php
/**
 * What the last «link by article» run found, per account.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Data;

defined( 'ABSPATH' ) || exit;

/**
 * A run writes its records through the account claim (`$writes`, {@see Claimed_Writes}): a run whose claim was taken over changes
 * none of them. Writes of a request (the merchant's «нет», a settled pair) carry no claim.
 *
 * Two small records per account, kept as options (no autoload), named under the plugin's option family ({@see Uninstaller::option_prefix()}) so that the
 * uninstaller removes them with everything else:
 *
 * - the **near-match report** pairs of a shop product and a marketplace card whose articles differ only in case or in
 *   look-alike letters, waiting for the merchant to confirm each one. An entry carries the card as the run read it, so
 *   confirming it is a local write — a request never calls the marketplace;
 * - the **summary of the last run**, for the line the tools page and the tab show.
 *
 * A new run replaces the report: it is recomputed from the current state of both sides. A pair the merchant answered «no» to
 * ({@see self::dismiss_near_match()}) is remembered, so the next run does not offer it again; the memory is by the product, the
 * product's article and the card's article, so a pair whose article changed on either side is offered again. A run that does
 * not find the pair (it covered one category, or a card detail did not come back) does not forget the answer; the memory is
 * bounded by {@see self::MAX_ENTRIES}, oldest first.
 */
final class Link_Report_Store {
	public const NEAR_OPTION         = 'near_matches_';
	public const DISMISSED_OPTION    = 'near_dismissed_';
	public const RUN_OPTION          = 'link_run_';
	public const IMPORT_NOTES_OPTION = 'import_notes_';
	public const CONFLICTS_OPTION    = 'link_conflicts_';

	/**
	 * Most entries a report keeps. A shop with more look-alike pairs than this has a systematic problem a list cannot fix; the
	 * summary says how many were left out.
	 */
	public const MAX_ENTRIES = 500;

	/**
	 * Option family of the plugin.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Creates the store.
	 *
	 * @since 2.0.29
	 *
	 * @param string $option_prefix The plugin's option family, from {@see Uninstaller::option_prefix()}.
	 */
	public function __construct( string $option_prefix ) {
		$this->prefix = $option_prefix;
	}

	/**
	 * Removes the near-match report, the dismissed pairs, the import notes and the last run summary of an account: the account is being deleted.
	 *
	 * @since 2.1.5
	 *
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function forget_account( int $account_id ): void {
		delete_option( $this->near_option( $account_id ) );
		delete_option( $this->prefix . self::RUN_OPTION . $account_id );
		delete_option( $this->prefix . self::DISMISSED_OPTION . $account_id );
		delete_option( $this->prefix . self::IMPORT_NOTES_OPTION . $account_id );
		delete_option( $this->prefix . self::CONFLICTS_OPTION . $account_id );
	}

	/**
	 * Replaces the conflicts of the last «link by article» run: the cards whose match keys did not name one product. A run that
	 * covered part of the shop keeps the conflicts it did not look at — those that name no product of the part and no card the
	 * run decided.
	 *
	 * @since 2.1.23
	 * @since 2.1.39 `$writes`.
	 *
	 * @param int                                                               $account_id Account id.
	 * @param array<int,array{offer_id:string,reason:string,product_ids:int[]}> $entries    Conflicts of the run.
	 * @param int[]|null                                                        $covered    Products the run looked at, or null for the whole shop.
	 * @param Claimed_Writes|null                                               $writes     The claimed writes of the run, or null.
	 * @return void
	 */
	public function replace_conflicts( int $account_id, array $entries, ?array $covered = null, ?Claimed_Writes $writes = null ): void {
		if ( null !== $covered ) {
			$decided = array_column( $entries, 'offer_id' );

			foreach ( $this->conflicts( $account_id ) as $old ) {
				if ( ! in_array( $old['offer_id'], $decided, true ) && [] === array_intersect( $old['product_ids'], $covered ) ) {
					$entries[] = $old;
				}
			}
		}

		$this->store_list( $this->prefix . self::CONFLICTS_OPTION . $account_id, array_slice( array_values( $entries ), 0, self::MAX_ENTRIES ), $writes );
	}

	/**
	 * Returns the conflicts of an account.
	 *
	 * @since 2.1.23
	 *
	 * @param int $account_id Account id.
	 * @return array<int,array{offer_id:string,reason:string,product_ids:int[]}>
	 */
	public function conflicts( int $account_id ): array {
		$stored = get_option( $this->prefix . self::CONFLICTS_OPTION . $account_id, [] );
		$found  = [];

		foreach ( is_array( $stored ) ? $stored : [] as $entry ) {
			if ( is_array( $entry ) && isset( $entry['offer_id'] ) ) {
				$found[] = [
					'offer_id'    => (string) $entry['offer_id'],
					'reason'      => (string) ( $entry['reason'] ?? '' ),
					'product_ids' => array_map( 'intval', (array) ( $entry['product_ids'] ?? [] ) ),
				];
			}
		}

		return $found;
	}

	/**
	 * Replaces the near-match report of an account with the pairs of a run, minus the pairs the merchant answered «no» to.
	 *
	 * @since 2.1.39 `$writes`.
	 *
	 * @param int                            $account_id Account id.
	 * @param array<int,array<string,mixed>> $entries    Entries: `wc_product_id`, `wc_parent_id`, `wc_sku`, `relation`, `card`.
	 * @param Claimed_Writes|null            $writes     The claimed writes of the run, or null.
	 * @return int Offered entries dropped for the limit.
	 */
	public function replace_near_matches( int $account_id, array $entries, ?Claimed_Writes $writes = null ): int {
		$dismissed = $this->dismissed( $account_id );
		$offered   = array_values(
			array_filter(
				$entries,
				static function ( array $entry ) use ( $dismissed ): bool {
					return ! in_array( self::fingerprint( $entry ), $dismissed, true );
				}
			)
		);
		$kept      = array_slice( $offered, 0, self::MAX_ENTRIES );

		$this->store_list( $this->near_option( $account_id ), $kept, $writes );

		return count( $offered ) - count( $kept );
	}

	/**
	 * Returns the near-match report of an account.
	 *
	 * @param int $account_id Account id.
	 * @return array<int,array<string,mixed>>
	 */
	public function near_matches( int $account_id ): array {
		$stored = get_option( $this->near_option( $account_id ), [] );

		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : [];
	}

	/**
	 * Finds one entry of the report.
	 *
	 * @param int    $account_id    Account id.
	 * @param int    $wc_product_id Product id.
	 * @param string $offer_id      Article of the card.
	 * @return array<string,mixed>|null
	 */
	public function find_near_match( int $account_id, int $wc_product_id, string $offer_id ): ?array {
		foreach ( $this->near_matches( $account_id ) as $entry ) {
			if ( (int) ( $entry['wc_product_id'] ?? 0 ) === $wc_product_id && (string) ( $entry['card']['offer_id'] ?? '' ) === $offer_id ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Removes the entries a decision settles: the pair itself, and every other entry of the same product or the same card (a
	 * product can be linked to one card and a card to one product).
	 *
	 * @param int    $account_id    Account id.
	 * @param int    $wc_product_id Product id.
	 * @param string $offer_id      Article of the card.
	 * @param bool   $whole_pair    True after a link: the product's and the card's other entries go too. False after «нет»: only the pair.
	 * @return void
	 */
	public function settle_near_match( int $account_id, int $wc_product_id, string $offer_id, bool $whole_pair ): void {
		$left = [];

		foreach ( $this->near_matches( $account_id ) as $entry ) {
			$same_product = (int) ( $entry['wc_product_id'] ?? 0 ) === $wc_product_id;
			$same_card    = (string) ( $entry['card']['offer_id'] ?? '' ) === $offer_id;
			$settled      = $whole_pair ? ( $same_product || $same_card ) : ( $same_product && $same_card );

			if ( ! $settled ) {
				$left[] = $entry;
			}
		}

		$this->store_list( $this->near_option( $account_id ), $left );
	}

	/**
	 * «Нет, это разные»: takes the pair out of the report and remembers the answer, so that the next «link by article» run does not
	 * offer the same pair again. Only the pair goes: the product and the card keep their other look-alikes.
	 *
	 * @since 2.1.5
	 *
	 * @param int    $account_id    Account id.
	 * @param int    $wc_product_id Product id.
	 * @param string $offer_id      Article of the card.
	 * @return bool False when the report holds no such pair (it was settled already).
	 */
	public function dismiss_near_match( int $account_id, int $wc_product_id, string $offer_id ): bool {
		$entry = $this->find_near_match( $account_id, $wc_product_id, $offer_id );

		if ( null === $entry ) {
			return false;
		}

		$dismissed   = $this->dismissed( $account_id );
		$dismissed[] = self::fingerprint( $entry );
		$this->remember_dismissed( $account_id, array_slice( array_values( array_unique( $dismissed ) ), -self::MAX_ENTRIES ) );

		$this->settle_near_match( $account_id, $wc_product_id, $offer_id, false );

		return true;
	}

	/**
	 * Stores the summary of the last run.
	 *
	 * @since 2.1.39 `$writes`.
	 *
	 * @param int                 $account_id Account id.
	 * @param array<string,mixed> $summary    `finished_at`, `linked`, `already_linked`, `near_matches`, `ambiguous`, `busy`, `error`.
	 * @param Claimed_Writes|null $writes     The claimed writes of the run, or null.
	 * @return void
	 */
	public function save_run( int $account_id, array $summary, ?Claimed_Writes $writes = null ): void {
		$this->store( $this->prefix . self::RUN_OPTION . $account_id, $summary, $writes );
	}

	/**
	 * Returns the summary of the last run.
	 *
	 * @param int $account_id Account id.
	 * @return array<string,mixed>|null Null when no run has finished.
	 */
	public function last_run( int $account_id ): ?array {
		$stored = get_option( $this->prefix . self::RUN_OPTION . $account_id, null );

		return is_array( $stored ) ? $stored : null;
	}

	/**
	 * Records why a card was not imported, or what went wrong with it, for the merchant to read in the card's status cell. One note
	 * per article: a note for the same article replaces the earlier one and moves to the newest end. Past {@see self::MAX_ENTRIES}
	 * the oldest is dropped.
	 *
	 * The note keeps two fields apart: `text`, the sentence the merchant reads, and `detail`, the technical tail (exception class,
	 * HTTP status), which may be empty. The store stores both as given and never reads the logging switch: the caller shows the
	 * detail when it renders the row, so the switch decides what the merchant sees at that moment.
	 *
	 * @since 2.1.6
	 * @since 2.1.39 `$writes`.
	 *
	 * @param int                 $account_id Account id.
	 * @param string              $offer_id   Article of the card.
	 * @param string              $text       The sentence the merchant reads.
	 * @param string              $detail     Technical tail, or ''.
	 * @param Claimed_Writes|null $writes     The claimed writes of the run, or null.
	 * @return void
	 */
	public function set_import_note( int $account_id, string $offer_id, string $text, string $detail = '', ?Claimed_Writes $writes = null ): void {
		$notes = array_values(
			array_filter(
				$this->import_notes( $account_id ),
				static function ( array $note ) use ( $offer_id ): bool {
					return $note['offer_id'] !== $offer_id;
				}
			)
		);

		$notes[] = [
			'offer_id' => $offer_id,
			'text'     => $text,
			'detail'   => $detail,
		];

		$this->store( $this->import_notes_option( $account_id ), array_slice( $notes, -self::MAX_ENTRIES ), $writes );
	}

	/**
	 * Returns the import notes of an account, oldest first.
	 *
	 * @since 2.1.6
	 *
	 * @param int $account_id Account id.
	 * @return array<int,array{offer_id:string,text:string,detail:string}>
	 */
	public function import_notes( int $account_id ): array {
		$stored = get_option( $this->import_notes_option( $account_id ), [] );

		$notes = [];
		foreach ( is_array( $stored ) ? $stored : [] as $note ) {
			if ( is_array( $note ) && isset( $note['offer_id'] ) ) {
				$notes[] = [
					'offer_id' => (string) $note['offer_id'],
					'text'     => (string) ( $note['text'] ?? '' ),
					'detail'   => (string) ( $note['detail'] ?? '' ),
				];
			}
		}

		return $notes;
	}

	/**
	 * Removes the import note of one article, after a later import of it succeeded.
	 *
	 * @since 2.1.6
	 * @since 2.1.39 `$writes`.
	 *
	 * @param int                 $account_id Account id.
	 * @param string              $offer_id   Article of the card.
	 * @param Claimed_Writes|null $writes     The claimed writes of the run, or null.
	 * @return void
	 */
	public function clear_import_note( int $account_id, string $offer_id, ?Claimed_Writes $writes = null ): void {
		$notes = array_values(
			array_filter(
				$this->import_notes( $account_id ),
				static function ( array $note ) use ( $offer_id ): bool {
					return $note['offer_id'] !== $offer_id;
				}
			)
		);

		$this->store_list( $this->import_notes_option( $account_id ), $notes, $writes );
	}

	/**
	 * Drops the cached records a run reads before it rewrites them, so it reads the database.
	 *
	 * @since 2.1.39
	 *
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function forget_cached( int $account_id ): void {
		Claimed_Writes::forget_cached( $this->near_option( $account_id ) );
		Claimed_Writes::forget_cached( $this->prefix . self::DISMISSED_OPTION . $account_id );
		Claimed_Writes::forget_cached( $this->prefix . self::CONFLICTS_OPTION . $account_id );
		Claimed_Writes::forget_cached( $this->import_notes_option( $account_id ) );
	}

	/**
	 * Stores a list; an empty one removes the option.
	 *
	 * @param string              $name    Option name.
	 * @param array<int,mixed>    $entries Entries.
	 * @param Claimed_Writes|null $writes  The claimed writes of the run, or null.
	 * @return void
	 */
	private function store_list( string $name, array $entries, ?Claimed_Writes $writes = null ): void {
		if ( [] !== $entries ) {
			$this->store( $name, $entries, $writes );
		} elseif ( null === $writes ) {
			delete_option( $name );
		} else {
			$writes->delete_option( $name );
		}
	}

	/**
	 * Stores an option that is not autoloaded.
	 *
	 * @param string              $name   Option name.
	 * @param array<mixed>        $value  Value.
	 * @param Claimed_Writes|null $writes The claimed writes of the run: nothing is stored once the claim is not the run's.
	 * @return void
	 */
	private function store( string $name, array $value, ?Claimed_Writes $writes ): void {
		if ( null === $writes ) {
			update_option( $name, $value, false );
		} else {
			$writes->save_option( $name, $value );
		}
	}

	/**
	 * Names the option of an account's import notes.
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	private function import_notes_option( int $account_id ): string {
		return $this->prefix . self::IMPORT_NOTES_OPTION . $account_id;
	}

	/**
	 * Names the option of an account's near-match report.
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	private function near_option( int $account_id ): string {
		return $this->prefix . self::NEAR_OPTION . $account_id;
	}

	/**
	 * What identifies a pair for a «no»: the product, its article and the card's article.
	 *
	 * @param array<string,mixed> $entry Report entry.
	 * @return string
	 */
	private static function fingerprint( array $entry ): string {
		return (int) ( $entry['wc_product_id'] ?? 0 ) . '|' . (string) ( $entry['wc_sku'] ?? '' ) . '|' . (string) ( $entry['card']['offer_id'] ?? '' );
	}

	/**
	 * The pairs the merchant answered «no» to.
	 *
	 * @param int $account_id Account id.
	 * @return string[] Fingerprints.
	 */
	private function dismissed( int $account_id ): array {
		$stored = get_option( $this->prefix . self::DISMISSED_OPTION . $account_id, [] );

		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : [];
	}

	/**
	 * Stores the answered pairs; nothing to store removes the option.
	 *
	 * @param int      $account_id  Account id.
	 * @param string[] $fingerprints Fingerprints.
	 * @return void
	 */
	private function remember_dismissed( int $account_id, array $fingerprints ): void {
		if ( [] === $fingerprints ) {
			delete_option( $this->prefix . self::DISMISSED_OPTION . $account_id );
		} else {
			update_option( $this->prefix . self::DISMISSED_OPTION . $account_id, $fingerprints, false );
		}
	}
}
