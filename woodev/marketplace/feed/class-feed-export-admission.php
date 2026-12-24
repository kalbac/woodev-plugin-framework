<?php

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;

/**
 * Applies the adapter's decision only to offers without a stored admission.
 *
 * @internal
 * @since 2.1.67
 */
final class Feed_Export_Admission {
	public const CODE = 'feed_admission_refused';

	private Feed_Admission $adapter;

	private Feed_Item_Store $items;

	/**
	 * @param Feed_Admission  $adapter Selected adapter.
	 * @param Feed_Item_Store $items   Local feed store.
	 */
	private function __construct( Feed_Admission $adapter, Feed_Item_Store $items ) {
		$this->adapter = $adapter;
		$this->items   = $items;
	}

	/**
	 * @since 2.1.67
	 *
	 * @param Marketplace_Adapter $adapter Selected adapter.
	 * @param \wpdb               $db      Database.
	 * @param string              $table   Local feed table name.
	 * @return self|null
	 */
	public static function for_adapter( Marketplace_Adapter $adapter, \wpdb $db, string $table ): ?self {
		return $adapter instanceof Feed_Admission ? new self( $adapter, new Feed_Item_Store( $db, $table ) ) : null;
	}

	/**
	 * @since 2.1.67
	 *
	 * @param Account $account Current account.
	 * @return string|null Refusal for an offer that has no stored admission.
	 */
	public function refusal( Account $account ): ?string {
		return $this->adapter->feed_admission_refusal( $account );
	}

	/**
	 * @since 2.1.67
	 *
	 * @param Account          $account Selected account.
	 * @param Link_Record|null $link    The offer's existing link.
	 * @return bool Whether a snapshot has already been stored for this link and article.
	 */
	public function was_admitted( Account $account, ?Link_Record $link ): bool {
		return null !== $link && $account->id() === $link->account_id() && $this->items->has_admission( $link );
	}
}
