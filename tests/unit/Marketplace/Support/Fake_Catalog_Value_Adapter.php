<?php
/**
 * An adapter with all the catalog value field types.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Support;

use Woodev\Framework\Marketplace\Admin\Product\Product_Tab_Facts;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Settings;
use Woodev\Framework\Marketplace\Settings\Extension_Field;

final class Fake_Catalog_Value_Adapter extends Fake_Marketplace_Adapter implements Catalog_Value_Settings, Product_Tab_Facts {
	public function catalog_value_fields(): array {
		return [
			'Address' => Extension_Field::text( 'address', 'Адрес' ),
			'Condition' => Extension_Field::select( 'condition', 'Состояние', [ '0' => 'Б/у', 'new' => 'Новое' ], 'new' ),
			'Delivery' => Extension_Field::multiselect( 'delivery', 'Способы доставки', [ 'pickup' => 'Самовывоз', 'courier' => 'Курьер' ] ),
		];
	}

	public function card_url( Link_Record $link ): string {
		return '';
	}

	public function identifier_summary( Link_Record $link ): string {
		return '';
	}

	public function supports_oversize(): bool {
		return false;
	}
}
