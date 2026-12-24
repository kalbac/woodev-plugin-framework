<?php
/**
 * Resumable catalogue file assembly.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Writes bounded pages and publishes only a completed document.
 *
 * @since 2.1.56
 */
final class Feed_Builder {

	private const PAGE_SIZE = 200;

	// A consumer that just downloaded the previous XML can still request its media.
	private const RETIREMENT_GRACE = 86400;

	private const MAX_PAGES = 32;

	private const STEP_SECONDS = 4;

	private const HOLD_REMOVED_FRACTION = 0.5;

	private const HOLD_MIN_REMOVED = 20;

	private Feed_Item_Store $items;

	private Feed_Document $document;

	private ?Feed_References $refs;

	private ?Feed_References $exposure;

	private ?Feed_References $offer_membership;

	private bool $generational;

	/**
	 * Creates the builder for one adapter.
	 *
	 * @since 2.1.56
	 *
	 * @param Feed_Item_Store      $items     Stored snapshots.
	 * @param Feed_Document        $document  Marketplace format.
	 * @param Feed_References|null $refs     Optional generation references.
	 */
	public function __construct( Feed_Item_Store $items, Feed_Document $document, ?Feed_References $refs = null ) {
		$this->items    = $items;
		$this->document = $document;
		$this->refs     = $refs;
		$this->exposure = $document instanceof Tracks_Feed_Exposure ? $refs : null;
		$this->offer_membership = $document instanceof Local_Feed_Publication ? $refs : $this->exposure;
		$this->generational = null !== $refs && ( $document instanceof Feed_Item_Assets || null !== $this->offer_membership );
	}

	/**
	 * Appends bounded keyset pages until the document completes or the step budget expires.
	 *
	 * @since 2.1.56
	 *
	 * @param Account      $account Account whose file is being built.
	 * @param Feed_Files   $files   Its private files.
	 * @param array<mixed> $state   Last durable checkpoint.
	 * @return bool Whether the build has finished.
	 */
	public function step( Account $account, Feed_Files $files, array &$state ): bool {
		$account_id = $account->id();
		$generation = (string) ( $state['generation'] ?? '' );
		$draft      = $files->path( 'building' );
		clearstatcache( true, $draft );
		if ( ! empty( $state['cursor'] ) && ! isset( $state['active_count'] ) ) {
			// Checkpoints from before active counts cannot supply a count for their XML prefix.
			$generation = '';
			unset( $state['generation'], $state['cursor'], $state['count'], $state['bytes'] );
		}
		if ( ! $this->generational && '' !== $generation ) {
			// A legacy build cannot resume a checkpoint belonging to the former generation.
			$generation = '';
			unset( $state['generation'], $state['exposure'], $state['offer_membership'], $state['cursor'], $state['count'], $state['active_count'], $state['bytes'] );
			$files->write( 'build.json', $state );
		}
		if ( $this->generational && null !== $this->refs ) {
			$served = $files->publication()['generation'] ?? '';
			if ( '' !== $generation && $served === $generation ) {
				// The pointer committed before the previous worker could clear its checkpoint.
				$files->write( 'build.json', [] );
				return true;
			}
			if ( '' === $generation || ( null !== $this->exposure ) !== (bool) ( $state['exposure'] ?? false )
				|| ( null !== $this->offer_membership ) !== (bool) ( $state['offer_membership'] ?? $state['exposure'] ?? false )
				|| ( null !== $this->offer_membership && ! is_file( $draft ) && ! empty( $state['cursor'] ) ) ) {
				$generation = bin2hex( random_bytes( 16 ) );
				$this->refs->reserve( $account_id, 'generation', $generation, 0 );
				$state['generation'] = $generation;
				$state['exposure']   = null !== $this->exposure;
				$state['offer_membership'] = null !== $this->offer_membership;
				unset( $state['cursor'], $state['bytes'], $state['count'], $state['active_count'] );
				$files->write( 'build.json', $state );
			}
		}

		$resume = is_file( $draft );
		$offset = $resume ? (int) ( $state['bytes'] ?? 0 ) : 0;
		$cursor = $resume ? (int) ( $state['cursor'] ?? 0 ) : 0;
		$count  = $resume ? (int) ( $state['count'] ?? 0 ) : 0;
		$rows   = $this->items->page( $account->id(), $cursor, self::PAGE_SIZE );

		$active_count = $resume ? (int) ( $state['active_count'] ?? 0 ) : 0;
		if ( 0 === $cursor && [] === $rows ) {
			$this->finish( $account, $files, $state, $generation, 0, 0 );
			return true;
		}

		if ( null !== $this->offer_membership ) {
			// A process can die after inserting membership but before checkpointing its XML bytes.
			$this->offer_membership->rewind_offers( $account_id, $generation, $cursor );
		}

		$limits = $this->document->feed_limits();
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Direct local streams are needed for a bounded, seekable build. Every failure is handled.
		$stream = @fopen( $draft, 'c+b' );
		if ( false === $stream ) {
			throw new \RuntimeException( 'Cannot open the draft catalogue file.' );
		}

		try {
			Feed_Files::share_with_group( $draft );
			// Remove bytes written after the previous checkpoint, including a partial item after a crash.
			$stat = fstat( $stream );
			if ( false === $stat || $stat['size'] < $offset || ! ftruncate( $stream, $offset ) || 0 !== fseek( $stream, $offset ) ) {
				throw new \RuntimeException( 'Cannot resume the draft catalogue file.' );
			}

			if ( 0 === $cursor ) {
				self::append( $stream, $this->document->feed_head( $account ), $limits['bytes'] );
			}

			$deadline = microtime( true ) + self::STEP_SECONDS;
			$complete = false;
			for ( $page = 1; $page <= self::MAX_PAGES; ++$page ) {
				$revisions = [];
				$versions  = [];
				foreach ( $rows as $row ) {
					$cursor   = (int) $row['id'];
					if ( '' !== $row['item'] ) {
						if ( ++$count > $limits['items'] ) {
							throw new \LengthException( 'The catalogue exceeds the document item limit.' );
						}
						$item = json_decode( (string) $row['item'], true, 512, JSON_THROW_ON_ERROR );
						if ( ! is_array( $item ) ) {
							throw new \InvalidArgumentException( 'Invalid stored catalogue item.' );
						}
						$active = 0 === (int) $row['removed_at'];
						$fragment = $active
							? $this->document->feed_item( $item, (string) $row['price'] )
							: $this->document->feed_closed_item( $item, (string) $row['price'] );
						if ( '' === $fragment ) {
							throw new \InvalidArgumentException( 'The catalogue position rendered no content.' );
						}
						self::append( $stream, $fragment, $limits['bytes'] );
						$active_count += (int) $active;
						if ( null !== $this->offer_membership ) {
							$versions[ $cursor ] = $row['offer_version'];
						}
						if ( ! empty( $row['asset_revision'] ) ) {
							$revisions[] = $row['asset_revision'];
						}
					}

					if ( microtime( true ) >= $deadline ) {
						break;
					}
				}

				if ( null !== $this->refs ) {
					$this->refs->include_snapshots( $account_id, $generation, array_unique( $revisions ) );
				}
				if ( null !== $this->offer_membership ) {
					$this->offer_membership->include_offers( $account_id, $generation, $versions );
				}
				if ( microtime( true ) >= $deadline ) {
					break;
				}

				if ( count( $rows ) < self::PAGE_SIZE ) {
					$complete = true;
					break;
				}

				if ( $page < self::MAX_PAGES ) {
					$rows = $this->items->page( $account->id(), $cursor, self::PAGE_SIZE );
				}
			}

			if ( $complete ) {
				self::append( $stream, $this->document->feed_tail( $account ), $limits['bytes'] );
			}

			$bytes = ftell( $stream );
			if ( false === $bytes || ! fflush( $stream ) || ( $complete && $count > 0 && 0 === $bytes ) ) {
				throw new \RuntimeException( 'Cannot finish writing the catalogue file.' );
			}
		} finally {
			fclose( $stream );
		}

		if ( $complete ) {
			$this->finish( $account, $files, $state, $generation, 0 === $count ? 0 : $bytes, $active_count );
			return true;
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged

		$state['cursor'] = $cursor;
		$state['count']  = $count;
		$state['active_count'] = $active_count;
		$state['bytes']  = $bytes;
		unset( $state['retry'] );
		$files->write( 'build.json', $state );
		return false;
	}

	/**
	 * Commits a completed candidate previously held under the account build lock.
	 *
	 * @internal
	 * @since 2.1.61
	 * @param Feed_Files   $files      Account files.
	 * @param int          $account_id Account id.
	 * @param array<mixed> $state      Held checkpoint.
	 * @return void
	 */
	public function publish_held( Feed_Files $files, int $account_id, array $state ): void {
		$this->publish(
			$files,
			$account_id,
			(string) ( $state['generation'] ?? '' ),
			(int) $state['held_bytes'],
			(int) $state['hold']['candidate_count'],
			(int) $state['held_inode']
		);
	}

	/**
	 * Tests the completed XML against its last published active count.
	 *
	 * @param Account      $account      Feed account.
	 * @param Feed_Files   $files        Account files under the build lock.
	 * @param array<mixed> $state        Build checkpoint.
	 * @param string       $generation   Generation, or empty for legacy serving.
	 * @param int          $bytes        XML bytes, or zero when retiring the file.
	 * @param int          $active_count Active rows actually rendered.
	 * @return void
	 */
	private function finish( Account $account, Feed_Files $files, array &$state, string $generation, int $bytes, int $active_count ): void {
		$previous = $files->published_active_count();
		if ( null !== $previous ) {
			$removed = $previous - $active_count;
			$fraction = (float) apply_filters( 'woodev_marketplace_feed_hold_removed_fraction', self::HOLD_REMOVED_FRACTION, $account );
			$minimum = (int) apply_filters( 'woodev_marketplace_feed_hold_min_removed', self::HOLD_MIN_REMOVED, $account );
			if ( $removed > $previous * max( 0, $fraction ) && $removed >= max( 0, $minimum ) ) {
				$held = $state;
				$held['hold'] = [
					'candidate_id' => bin2hex( random_bytes( 16 ) ),
					'previous_count' => $previous,
					'candidate_count' => $active_count,
					'removed' => $removed,
				];
				$held['held_bytes'] = $bytes;
				$held['held_inode'] = '' === $generation && $bytes > 0 ? $files->xml_inode( 'building' ) : 0;
				if ( '' === $generation && $bytes > 0 && 0 === $held['held_inode'] ) {
					throw new \RuntimeException( 'Cannot identify the held catalogue file.' );
				}
				$held['due'] = 0;
				$held['error'] = '';
				$files->write( 'build.json', $held );
				$state = $held;
				return;
			}
		}

		$this->publish( $files, $account->id(), $generation, $bytes, $active_count );
		$files->write( 'build.json', [] );
	}

	private function publish( Feed_Files $files, int $account_id, string $generation, int $bytes, int $active_count, ?int $held_inode = null ): void {
		if ( '' !== $generation ) {
			$this->publish_generation( $files, $account_id, $generation, $bytes, $active_count, null !== $held_inode );
		} else {
			$this->publish_legacy( $files, $account_id, 0 === $bytes, $active_count, $held_inode );
		}
	}

	/**
	 * Collects expired files after reconciling the exact build and served generation pins.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param int        $account_id Account id.
	 * @param Feed_Files $files      Account files under the build lock.
	 * @return void
	 */
	public function collect_assets( int $account_id, Feed_Files $files ): void {
		$refs = $this->refs;
		if ( null === $refs ) {
			return;
		}

		$refs->prune_snapshots( $account_id );
		Feed_Asset_Store::clear_stage( $files );
		$published = $files->publication()['generation'] ?? '';
		if ( '' !== $published ) {
			Feed_Asset_Store::remove( $files->path( 'published' ) );
		}
		$keep = [
			$published,
			(string) ( $files->read( 'build.json' )['generation'] ?? '' ),
		];
		// Old readers drained before the pointer moved. Asset streams can finish on the opened file handle.
		foreach ( $refs->expired( $account_id, 'generation', $keep, 10 ) as $generation ) {
			if ( ! preg_match( '/^[a-f0-9]{32}$/D', $generation ) ) {
				throw new \RuntimeException( 'Invalid catalogue generation id.' );
			}
			if ( self::remove_expired_xml( $files->path( 'xml-' . $generation ) ) ) {
				$refs->retire_generation( $account_id, $generation );
			}
		}
		foreach ( $refs->expired( $account_id, 'retired', [], 4 ) as $generation ) {
			$refs->prune_generation( $account_id, $generation );
		}
		foreach ( $refs->expired( $account_id, 'file', [], 100 ) as $asset ) {
			if ( ! Feed_Asset_Store::valid_id( $asset ) ) {
				throw new \RuntimeException( 'Invalid generated catalogue file id.' );
			}
			Feed_Asset_Store::remove( $files->path( 'asset-' . $asset ) );
			$refs->forget( $account_id, 'file', $asset );
		}
	}

	/**
	 * Removes expired XML unless an already-streamed GET is still recording its receipt.
	 *
	 * @param string $path Retired XML path.
	 * @return bool Whether the file no longer exists.
	 */
	private static function remove_expired_xml( string $path ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- The XML inode lock fences late HTTP finalization.
		if ( ! is_file( $path ) || is_link( $path ) ) {
			Feed_Asset_Store::remove( $path );
			return true;
		}
		$stream = @fopen( $path, 'r+b' );
		if ( false === $stream ) {
			throw new \RuntimeException( 'Cannot open expired catalogue XML for cleanup.' );
		}
		try {
			if ( ! flock( $stream, LOCK_EX | LOCK_NB ) ) {
				return false;
			}
			Feed_Asset_Store::remove( $path );
			return true;
		} finally {
			fclose( $stream );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Publishes legacy XML before dropping the old generation pointer.
	 *
	 * @param Feed_Files $files        Account files under the build lock.
	 * @param int        $account_id   Account id.
	 * @param bool       $retired      Whether the file has no renderable positions.
	 * @param int        $active_count Active rows actually rendered.
	 * @param int|null   $held_inode   Held file identity, when confirming.
	 * @return void
	 */
	private function publish_legacy( Feed_Files $files, int $account_id, bool $retired, int $active_count, ?int $held_inode ): void {
		$draft = $files->path( 'building' );
		$published = $files->path( 'published' );
		$previous = $files->publication()['generation'] ?? null;
		if ( $retired ) {
			Feed_Asset_Store::remove( $draft );
			Feed_Asset_Store::remove( $published );
		} elseif ( null === $held_inode || $held_inode !== $files->xml_inode( 'published' ) ) {
			$inode = $files->xml_inode( 'building' );
			if ( 0 === $inode || ( null !== $held_inode && $held_inode !== $inode ) ) {
				throw new \RuntimeException( 'Cannot identify the completed catalogue file.' );
			}
			$files->record_legacy_count( $inode, $active_count );
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- The legacy XML must exist before removing the old pointer.
			if ( ! @rename( $draft, $published ) ) {
				throw new \RuntimeException( 'Cannot publish the completed catalogue file.' );
			}
		}

		if ( null !== $previous ) {
			$files->without_readers(
				function () use ( $files, $account_id, $previous ): void {
					if ( null !== $this->refs ) {
						$this->refs->reserve( $account_id, 'generation', $previous, time() + self::RETIREMENT_GRACE );
					}
					$files->write( 'published.json', [] );
				}
			);
		}
	}

	private function publish_generation( Feed_Files $files, int $account_id, string $generation, int $bytes, int $active_count, bool $resume ): void {
		if ( $generation === ( $files->publication()['generation'] ?? '' ) ) {
			return;
		}
		$retired = 0 === $bytes;
		$draft = $files->path( 'building' );
		$xml = $files->path( 'xml-' . $generation );
		clearstatcache( true, $draft );
		clearstatcache( true, $xml );
		if ( $retired ) {
			Feed_Asset_Store::remove( $draft );
		} else {
			// Confirmation can retry a failed pointer write after the held XML was already staged.
			$staged = $resume && ! is_file( $draft ) && is_file( $xml ) && $bytes === filesize( $xml );
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- The immutable XML must exist before committing its pointer.
			if ( ! $staged && ! @rename( $draft, $xml ) ) {
				throw new \RuntimeException( 'Cannot finish the catalogue XML generation.' );
			}
		}

		if ( null !== $this->exposure && ! $retired ) {
			$this->exposure->reserve( $account_id, 'served', $generation, 0 );
		}

		$files->without_readers(
			function () use ( $files, $account_id, $generation, $retired, $bytes, $active_count ): void {
				$previous = $files->publication()['generation'] ?? null;
				if ( null !== $previous && null !== $this->refs ) {
					$this->refs->reserve( $account_id, 'generation', $previous, time() + self::RETIREMENT_GRACE );
				}
				if ( ! $retired && $this->document instanceof Local_Feed_Publication && null !== $this->offer_membership ) {
					$this->offer_membership->mark_offers_available( $account_id, $generation );
				}
				$pointer = [
					'generation' => $generation,
					'retired' => $retired,
					'active_count' => $active_count,
				];
				if ( null !== $this->exposure ) {
					$pointer['exposure'] = true;
					$pointer['bytes'] = $bytes;
				}
				$files->write( 'published.json', $pointer );
			}
		);
	}

	/**
	 * Writes a fragment, enforcing the document byte limit including its head and tail.
	 *
	 * @param resource $stream Draft file.
	 * @param string   $data   Document fragment.
	 * @param int      $limit  Maximum whole document size.
	 * @return void
	 */
	private static function append( $stream, string $data, int $limit ): void {
		$offset = ftell( $stream );
		$length = strlen( $data );
		if ( false === $offset || $length > $limit - $offset ) {
			throw new \LengthException( 'The catalogue exceeds the document byte limit.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The raw local stream also supports checkpoint truncation.
		if ( 0 !== $length && fwrite( $stream, $data ) !== $length ) {
			throw new \RuntimeException( 'Cannot write the draft catalogue file.' );
		}
	}
}
