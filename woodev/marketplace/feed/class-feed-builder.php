<?php
/**
 * Resumable catalogue file assembly.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Writes bounded pages and publishes only a completed document.
 *
 * @since 2.1.56
 */
final class Feed_Builder {

	private const PAGE_SIZE = 200;

	private const MAX_PAGES = 32;

	private const STEP_SECONDS = 4;

	private Feed_Item_Store $items;

	private Feed_Document $document;

	private Wpdb_Link_Store $links;

	private Feed_Lifecycle $lifecycle;

	/**
	 * Creates the builder for one adapter.
	 *
	 * @since 2.1.56
	 *
	 * @param Feed_Item_Store $items     Stored snapshots.
	 * @param Feed_Document   $document  Marketplace format.
	 * @param Wpdb_Link_Store $links     Offer identities.
	 * @param Feed_Lifecycle  $lifecycle Shop eligibility.
	 */
	public function __construct( Feed_Item_Store $items, Feed_Document $document, Wpdb_Link_Store $links, Feed_Lifecycle $lifecycle ) {
		$this->items    = $items;
		$this->document = $document;
		$this->links    = $links;
		$this->lifecycle = $lifecycle;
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
	public function step( Account $account, Feed_Files $files, array $state ): bool {
		$draft = $files->path( 'building' );
		clearstatcache( true, $draft );
		$resume = is_file( $draft );
		$offset = $resume ? (int) ( $state['bytes'] ?? 0 ) : 0;
		$cursor = $resume ? (int) ( $state['cursor'] ?? 0 ) : 0;
		$count  = $resume ? (int) ( $state['count'] ?? 0 ) : 0;
		$marker = ( $resume ? (int) ( $state['closure_marker'] ?? 0 ) : 0 ) ?: -random_int( 1, PHP_INT_MAX );
		$rows   = $this->items->page( $account->id(), $cursor, self::PAGE_SIZE );

		if ( 0 === $cursor && [] === $rows ) {
			$files->write( 'build.json', [] );
			return true;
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
				$links = $this->links->by_ids( $account->id(), array_map( 'intval', array_column( $rows, 'link_id' ) ) );
				$posts = [];
				foreach ( $links as $link ) {
					$posts[] = $link->wc_product_id();
					$posts[] = $link->wc_parent_id();
				}
				_prime_post_caches( array_unique( array_filter( $posts ) ), [] !== (array) $account->setting( 'feed_excluded_categories', [] ), false );

				foreach ( $rows as $row ) {
					$cursor   = (int) $row['id'];
					$position = $this->lifecycle->reconcile( $account, $row, $links[ (int) $row['link_id'] ] ?? null, $marker );
					if ( '' !== $position['item'] ) {
						if ( ++$count > $limits['items'] ) {
							throw new \LengthException( 'The catalogue exceeds the document item limit.' );
						}
						$item = json_decode( (string) $position['item'], true, 512, JSON_THROW_ON_ERROR );
						if ( ! is_array( $item ) ) {
							throw new \InvalidArgumentException( 'Invalid stored catalogue item.' );
						}
						$fragment = 0 === (int) $position['removed_at']
							? $this->document->feed_item( $item, (string) $position['price'] )
							: $this->document->feed_closed_item( $item, (string) $position['price'] );
						if ( '' === $fragment ) {
							throw new \InvalidArgumentException( 'The catalogue position rendered no content.' );
						}
						self::append( $stream, $fragment, $limits['bytes'] );
					}

					if ( microtime( true ) >= $deadline ) {
						break 2;
					}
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
			if ( false === $bytes || ! fflush( $stream ) || ( $complete && 0 === $bytes ) ) {
				throw new \RuntimeException( 'Cannot finish writing the catalogue file.' );
			}
		} finally {
			fclose( $stream );
		}

		if ( $complete ) {
			$published = $files->path( 'published' );
			if ( 0 === $count ) {
				// Every closure has settled. Stop serving the dated closures without publishing a blank document.
				if ( is_file( $published ) && ! @unlink( $published ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Failure must keep the existing file and retry.
					throw new \RuntimeException( 'Cannot retire the completed catalogue file.' );
				}
			} elseif ( ! @rename( $draft, $published ) ) {
				throw new \RuntimeException( 'Cannot publish the completed catalogue file.' );
			} else {
				$this->items->closures_published( $account->id(), $marker );
			}

			$files->write( 'build.json', [] );
			return true;
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged

		$files->write(
			'build.json',
			[
				'due'    => $state['due'],
				'cursor' => $cursor,
				'count'  => $count,
				'bytes'  => $bytes,
				'error'  => $state['error'] ?? '',
				'closure_marker' => $marker,
			]
		);
		return false;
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
