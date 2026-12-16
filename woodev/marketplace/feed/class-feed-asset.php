<?php
/**
 * An immutable generated feed asset.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the snapshot reference and the URL to render.
 *
 * @since 2.1.59
 */
final class Feed_Asset {
	private string $id;

	private string $url;

	/**
	 * Creates the result of a successful stage operation.
	 *
	 * @since 2.1.59
	 * @param string $id  Account-local asset id.
	 * @param string $url Public URL.
	 */
	public function __construct( string $id, string $url ) {
		$this->id  = $id;
		$this->url = $url;
	}

	/**
	 * Returns the reference to declare in the item.
	 *
	 * @since 2.1.59
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Returns the immutable URL to render.
	 *
	 * @since 2.1.59
	 * @return string
	 */
	public function url(): string {
		return $this->url;
	}
}
