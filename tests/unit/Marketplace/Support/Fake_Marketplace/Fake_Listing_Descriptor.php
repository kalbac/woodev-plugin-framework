<?php
/**
 * Descriptor for a marketplace that calls its listings announcements.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace;

use Woodev\Framework\Marketplace\Settings\Listing_Noun;
use Woodev\Framework\Marketplace\Settings\Listing_Wording;

final class Fake_Listing_Descriptor extends Fake_Settings_Descriptor implements Listing_Wording {

	public function listing_noun(): Listing_Noun {
		return new Listing_Noun(
			[
				'one'       => 'объявление',
				'of_one'    => 'объявления',
				'to_one'    => 'объявлению',
				'acc'       => 'объявление',
				'with_one'  => 'с объявлением',
				'about_one' => 'об объявлении',
				'many'      => 'объявления',
				'of_many'   => 'объявлений',
			]
		);
	}
}
