<?php
namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Feed\Feed_Export_Admission;
use Woodev\Framework\Marketplace\Settings\Listing_Noun;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only presentation of the takeover warning and the existing first-admission refusal.
 *
 * @internal
 * @since 2.1.73
 */
final class Takeover_Notice {
	/** @var Listing_Takeover Adapter that opts into the notice. */
	private Listing_Takeover $adapter;

	/** @var Feed_Item_Store Local admission history. */
	private Feed_Item_Store $items;

	/** @var Feed_Export_Admission|null Existing first-admission gate. */
	private ?Feed_Export_Admission $admission;

	/** @var Listing_Noun|null Marketplace wording. */
	private ?Listing_Noun $listing;

	/** @var string Local identifier of a known listing. */
	private string $id_name;

	private function __construct( Listing_Takeover $adapter, Feed_Item_Store $items, ?Feed_Export_Admission $admission, ?Listing_Noun $listing ) {
		$this->adapter   = $adapter;
		$this->items     = $items;
		$this->admission = $admission;
		$this->listing   = $listing;
		$this->id_name   = $adapter->feed_listing_id_name();
	}

	/**
	 * Builds the notice only for a local feed adapter that opts in.
	 *
	 * @since 2.1.73
	 * @param Marketplace_Adapter $adapter Selected adapter.
	 * @param \wpdb               $db      Database.
	 * @param string              $table   Local feed items table.
	 * @return self|null
	 */
	public static function for_adapter( Marketplace_Adapter $adapter, \wpdb $db, string $table ): ?self {
		return $adapter instanceof Listing_Takeover
			? new self( $adapter, new Feed_Item_Store( $db, $table ), Feed_Export_Admission::for_adapter( $adapter, $db, $table ), Listing_Noun::for_descriptor( $adapter->settings_descriptor() ) )
			: null;
	}

	/**
	 * Identifies an existing remote listing that has yet to enter this account's feed.
	 *
	 * @since 2.1.73
	 * @param Link_Record|null $link Current offer link.
	 * @return bool
	 */
	public function applies( ?Link_Record $link ): bool {
		return null !== $link && null !== $link->offer_id() && '' !== $this->id_name
			&& '' !== (string) $link->remote_id( $this->id_name ) && ! $this->items->has_admission( $link );
	}

	/**
	 * Prepared equivalent of applies() for the table's offer rows (alias l).
	 *
	 * @since 2.1.73
	 * @param \wpdb  $db        Database.
	 * @param string $ids_table Remote link identifiers table.
	 * @return string
	 */
	public function condition( \wpdb $db, string $ids_table ): string {
		if ( '' === $this->id_name ) {
			return '0 = 1';
		}

		return $db->prepare(
			"l.offer_id <> '' AND EXISTS (SELECT 1 FROM %i AS remote WHERE remote.account_id = l.account_id AND remote.link_id = l.link_id AND remote.id_name = %s AND remote.id_value <> '')",
			$ids_table,
			$this->id_name
		) . ' AND NOT ' . $this->items->offer_has_admission();
	}

	/**
	 * Shows the current first-admission refusal when present, otherwise the warning.
	 *
	 * @since 2.1.73
	 * @param Account $account Selected publication account.
	 * @return array{message:string,refused:bool}
	 */
	public function message( Account $account ): array {
		$refusal = null === $this->admission ? null : $this->admission->refusal( $account );

		return [
			'message' => $refusal ?? $this->warning( $account ),
			'refused' => null !== $refusal,
		];
	}

	/**
	 * Describes what taking over an existing listing changes.
	 *
	 * @since 2.1.73
	 * @param Account $account Selected publication account.
	 * @return string
	 */
	public function warning( Account $account ): string {
		$custom = $this->adapter->listing_takeover_warning( $account );
		if ( null !== $custom && '' !== trim( $custom ) ) {
			return $custom;
		}

		$listing = null === $this->listing ? __( 'карточку', 'woodev-plugin-framework' ) : $this->listing->form( 'acc' );

		/* translators: %s: marketplace listing noun (accusative singular). */
		return sprintf( __( 'При экспорте товара, который уже есть на маркетплейсе, описание, фотографии и поля будут заменены данными магазина. После перехода удалите %s из прежнего файла. Если удалить ссылку на прежний файл до переноса остальных позиций, они уйдут в архив.', 'woodev-plugin-framework' ), $listing );
	}
}
