<?php
/**
 * A marketplace whose earlier identifiers are built from the SKU or from the WooCommerce id.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace;

use Woodev\Framework\Marketplace\Flows\Match_Key;
use Woodev\Framework\Marketplace\Flows\Product_Id_Matching;
use Woodev\Framework\Marketplace\Flows\Sellable_Units;
use Woodev\Framework\Marketplace\Flows\Shown_Article;

/**
 * The card's article is the old identifier without its prefix. The account's source says what it was built from, and only the key
 * of that kind carries it.
 */
final class Fake_Id_Units implements Sellable_Units, Product_Id_Matching {
	/**
	 * Whether the old identifiers are WooCommerce ids; SKUs otherwise.
	 *
	 * @var bool
	 */
	private $by_id;

	public function __construct( bool $by_id ) {
		$this->by_id = $by_id;
	}

	/**
	 * Builds a card.
	 *
	 * @param string $article Old identifier without the prefix.
	 * @return array<string,mixed>
	 */
	public static function card( string $article ): array {
		return [
			'offer_id'   => 'shop-' . $article,
			'remote_ids' => [],
			'barcodes'   => [],
			'unit'       => [
				'card'    => '',
				'article' => $article,
			],
		];
	}

	public function match_keys( array $card ): array {
		$article = [ $card['unit']['article'] ];

		return [
			Match_Key::sku( $this->by_id ? [] : $article ),
			Match_Key::product_id( $this->by_id ? $article : [] ),
		];
	}

	public function matches_by_product_id( int $account_id ): bool {
		return $this->by_id;
	}

	public function shown_article( string $offer_id, array $card = [] ): Shown_Article {
		return new Shown_Article( $offer_id );
	}

	public function import_sku( array $card ): string {
		return '';
	}
}
