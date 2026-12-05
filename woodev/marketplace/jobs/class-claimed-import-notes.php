<?php
/**
 * The import notes as a run writes them.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Data\Claim_Fence;
use Woodev\Framework\Marketplace\Data\Claimed_Writes;
use Woodev\Framework\Marketplace\Data\Link_Report_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Card_Store;

defined( 'ABSPATH' ) || exit;

/**
 * All notes of an account are one option, read and written whole, so a run that stalled past its claim would put the notes it
 * read back over a newer run's. Here a run extends its claim, reads the notes from the database and writes them by a statement
 * that carries the claim ({@see Claimed_Writes}); a run whose claim was taken over changes nothing and ends as {@see Claim_Lost}.
 *
 * @since 2.1.39
 */
final class Claimed_Import_Notes {
	/**
	 * The notes.
	 *
	 * @var Link_Report_Store
	 */
	private $reports;

	/**
	 * Extends the run's claim.
	 *
	 * @var Job_Gate
	 */
	private $gate;

	/**
	 * Makes the claimed writes of a run.
	 *
	 * @var Wpdb_Card_Store
	 */
	private $cards;

	/**
	 * Creates the writer.
	 *
	 * @since 2.1.39
	 *
	 * @param Link_Report_Store $reports The notes.
	 * @param Job_Gate          $gate    Job gate.
	 * @param Wpdb_Card_Store   $cards   Makes the claimed writes of a run.
	 */
	public function __construct( Link_Report_Store $reports, Job_Gate $gate, Wpdb_Card_Store $cards ) {
		$this->reports = $reports;
		$this->gate    = $gate;
		$this->cards   = $cards;
	}

	/**
	 * Records the note of a card ({@see Link_Report_Store::set_import_note()}).
	 *
	 * @since 2.1.39
	 *
	 * @param int              $account_id Account id.
	 * @param Claim_Fence|null $fence      The run's claim; null for a job that gives up before taking one.
	 * @param string           $offer_id   Article of the card.
	 * @param string           $text       The sentence the merchant reads.
	 * @param string           $detail     Technical tail, or ''.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over.
	 * @throws \Woodev\Framework\Marketplace\Data\Persistence_Exception When the database refuses a claimed write.
	 */
	public function set( int $account_id, ?Claim_Fence $fence, string $offer_id, string $text, string $detail = '' ): void {
		if ( null === $fence ) {
			$this->reports->set_import_note( $account_id, $offer_id, $text, $detail );

			return;
		}

		$this->write_held(
			$account_id,
			$fence,
			function ( Claimed_Writes $writes ) use ( $account_id, $offer_id, $text, $detail ): void {
				$this->reports->set_import_note( $account_id, $offer_id, $text, $detail, $writes );
			}
		);
	}

	/**
	 * Removes the note of a card ({@see Link_Report_Store::clear_import_note()}).
	 *
	 * @since 2.1.39
	 *
	 * @param int         $account_id Account id.
	 * @param Claim_Fence $fence      The run's claim.
	 * @param string      $offer_id   Article of the card.
	 * @return void
	 * @throws Claim_Lost When the claim was taken over.
	 * @throws \Woodev\Framework\Marketplace\Data\Persistence_Exception When the database refuses the write.
	 */
	public function clear( int $account_id, Claim_Fence $fence, string $offer_id ): void {
		$this->write_held(
			$account_id,
			$fence,
			function ( Claimed_Writes $writes ) use ( $account_id, $offer_id ): void {
				$this->reports->clear_import_note( $account_id, $offer_id, $writes );
			}
		);
	}

	/**
	 * Extends the claim, rewrites the notes as the database holds them, and checks that the run still holds the claim.
	 *
	 * @param int         $account_id Account id.
	 * @param Claim_Fence $fence      The run's claim.
	 * @param callable    $write      `function ( Claimed_Writes ): void`.
	 * @return void
	 * @throws Claim_Lost When the claim is not the run's: what it wrote after losing it changed nothing.
	 */
	private function write_held( int $account_id, Claim_Fence $fence, callable $write ): void {
		if ( ! $this->gate->still_holds( $account_id, $fence ) ) {
			throw new Claim_Lost( 'The account claim was taken over before an import note was written.' );
		}

		$writes = $this->cards->claimed_writes( $account_id, $fence );

		$this->reports->forget_cached( $account_id );
		$write( $writes );

		if ( ! $writes->held() ) {
			throw new Claim_Lost( 'The account claim was taken over during a write of an import note.' );
		}
	}
}
