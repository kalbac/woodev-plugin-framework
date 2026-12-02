<?php
/**
 * An article the merchant cannot type at the product.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Product;

defined( 'ABSPATH' ) || exit;

/**
 * An **optional** part of a marketplace adapter, for a marketplace that takes the article from somewhere else (Wildberries reads it from
 * the product profile). The product tab then shows the article as a plain line, with no «изменить», and the adapter's sentence beside it
 * that says where the article comes from. An adapter that does not implement it keeps the editable article.
 *
 * Only the tab changes: the article policy and the rest of the export are the adapter's, as before.
 *
 * @since 2.1.34
 */
interface Read_Only_Article {
	/**
	 * Returns the sentence that explains why the article cannot be typed at the product.
	 *
	 * @since 2.1.34
	 *
	 * @return string Plain text, already translated; '' keeps the article editable.
	 */
	public function read_only_article_text(): string;
}
