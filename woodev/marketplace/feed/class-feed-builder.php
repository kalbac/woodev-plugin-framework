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

	private Feed_Item_Store $items;

	private Feed_Document $document;

	private ?Feed_References $refs;

	private ?Feed_References $exposure;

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
		if ( null !== $this->refs ) {
			$served = $files->publication()['generation'] ?? '';
			if ( '' !== $generation && $served === $generation ) {
				// The pointer committed before the previous worker could clear its checkpoint.
				$files->write( 'build.json', [] );
				return true;
			}
			if ( '' === $generation || ( null !== $this->exposure ) !== (bool) ( $state['exposure'] ?? false )
				|| ( null !== $this->exposure && ! is_file( $draft ) && ! empty( $state['cursor'] ) ) ) {
				$generation = bin2hex( random_bytes( 16 ) );
				$this->refs->reserve( $account_id, 'generation', $generation, 0 );
				$state['generation'] = $generation;
				$state['exposure']   = null !== $this->exposure;
				unset( $state['cursor'], $state['bytes'], $state['count'] );
				$files->write( 'build.json', $state );
			}
		}

		$resume = is_file( $draft );
		$offset = $resume ? (int) ( $state['bytes'] ?? 0 ) : 0;
		$cursor = $resume ? (int) ( $state['cursor'] ?? 0 ) : 0;
		$count  = $resume ? (int) ( $state['count'] ?? 0 ) : 0;
		$rows   = $this->items->page( $account->id(), $cursor, self::PAGE_SIZE );

		if ( 0 === $cursor && [] === $rows ) {
			if ( '' !== $generation ) {
				$this->publish_generation( $files, $account_id, $generation, 0 );
			}
			$files->write( 'build.json', [] );
			return true;
		}

		if ( null !== $this->exposure ) {
			// A process can die after inserting membership but before checkpointing its XML bytes.
			$this->exposure->rewind_offers( $account_id, $generation, $cursor );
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
						$fragment = 0 === (int) $row['removed_at']
							? $this->document->feed_item( $item, (string) $row['price'] )
							: $this->document->feed_closed_item( $item, (string) $row['price'] );
						if ( '' === $fragment ) {
							throw new \InvalidArgumentException( 'The catalogue position rendered no content.' );
						}
						self::append( $stream, $fragment, $limits['bytes'] );
						if ( null !== $this->exposure ) {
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
				if ( null !== $this->exposure ) {
					$this->exposure->include_offers( $account_id, $generation, $versions );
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
			$published = $files->path( 'published' );
			if ( '' !== $generation ) {
				$this->publish_generation( $files, $account_id, $generation, 0 === $count ? 0 : $bytes );
			} elseif ( 0 === $count ) {
				// Every closure has settled. Stop serving the dated closures without publishing a blank document.
				if ( is_file( $draft ) && ! @unlink( $draft ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Retry when retiring the draft fails.
					throw new \RuntimeException( 'Cannot remove the empty catalogue draft.' );
				}
				if ( is_file( $published ) && ! @unlink( $published ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Failure must keep the existing file and retry.
					throw new \RuntimeException( 'Cannot retire the completed catalogue file.' );
				}
			} elseif ( ! @rename( $draft, $published ) ) {
				throw new \RuntimeException( 'Cannot publish the completed catalogue file.' );
			}

			$files->write( 'build.json', [] );
			return true;
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged

		$state['cursor'] = $cursor;
		$state['count']  = $count;
		$state['bytes']  = $bytes;
		unset( $state['retry'] );
		$files->write( 'build.json', $state );
		return false;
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
		foreach ( $refs->expired( $account_id, 'generation', $keep ) as $generation ) {
			if ( ! preg_match( '/^[a-f0-9]{32}$/D', $generation ) ) {
				throw new \RuntimeException( 'Invalid catalogue generation id.' );
			}
			Feed_Asset_Store::remove( $files->path( 'xml-' . $generation ) );
			$refs->forget( $account_id, 'generation', $generation );
		}
		foreach ( $refs->expired( $account_id, 'file' ) as $asset ) {
			if ( ! Feed_Asset_Store::valid_id( $asset ) ) {
				throw new \RuntimeException( 'Invalid generated catalogue file id.' );
			}
			Feed_Asset_Store::remove( $files->path( 'asset-' . $asset ) );
			$refs->forget( $account_id, 'file', $asset );
		}
	}

	private function publish_generation( Feed_Files $files, int $account_id, string $generation, int $bytes ): void {
		$retired = 0 === $bytes;
		$draft = $files->path( 'building' );
		if ( $retired ) {
			Feed_Asset_Store::remove( $draft );
		} elseif ( ! @rename( $draft, $files->path( 'xml-' . $generation ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- The immutable XML must exist before committing its pointer.
			throw new \RuntimeException( 'Cannot finish the catalogue XML generation.' );
		}

		if ( null !== $this->exposure && ! $retired ) {
			$this->exposure->reserve( $account_id, 'served', $generation, 0 );
		}

		$files->without_readers(
			function () use ( $files, $account_id, $generation, $retired, $bytes ): void {
				$previous = $files->publication()['generation'] ?? null;
				if ( null !== $previous && null !== $this->refs ) {
					$this->refs->reserve( $account_id, 'generation', $previous, time() + self::RETIREMENT_GRACE );
				}
				$pointer = [
					'generation' => $generation,
					'retired' => $retired,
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
