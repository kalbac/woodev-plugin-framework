<?php
/**
 * One row of the `links` table.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Data;

defined( 'ABSPATH' ) || exit;

/**
 * The whole link row, as the migration, the card builder and the validator read it.
 *
 * The marketplace layer's `Product_Link` carries only what every marketplace shares; this value adds the columns only the store
 * needs (the two per-link overrides, the mapping). The marketplace's own identifiers are the `remote_ids` bag of `Product_Link`,
 * kept whole: any names (`product_id`, `nmID`, …), integer or string values. A row is one of two kinds:
 *
 * - `offer`: a sellable marketplace card (a simple product or a variation) with an `offer_id` as long as the adapter's article
 *   policy allows;
 * - `parent`: the configuration row of a variable product. It has **no** `offer_id` (NULL: the unique index allows many), never
 *   exports and never pushes stock or price; its variations read its overrides and mapping through the builder precedence.
 *
 * Built through {@see self::offer()} / {@see self::parent_row()}; every `with_*` returns a copy.
 */
final class Link_Record {
	public const KIND_OFFER  = 'offer';
	public const KIND_PARENT = 'parent';

	/**
	 * Card states.
	 *
	 * @var string
	 */
	public const STATE_UNLINKED             = 'unlinked';
	public const STATE_QUEUED               = 'queued';
	public const STATE_SUBMITTED            = 'submitted';
	public const STATE_IMPORTED_WITH_ERRORS = 'imported_with_errors';
	public const STATE_OFFER_VALIDATED      = 'offer_validated';
	public const STATE_PICS_DELIVERED       = 'pics_delivered';
	public const STATE_SKU_CREATED          = 'sku_created';
	public const STATE_PRICE_SENT           = 'price_sent';
	public const STATE_CREATED              = 'created';
	public const STATE_ARCHIVED             = 'archived';
	public const STATE_FAILED               = 'failed';

	/**
	 * States between a successful import and `created`: the card exists on the marketplace but cannot sell yet.
	 *
	 * @var string[]
	 */
	public const LIFECYCLE_STATES = [ self::STATE_OFFER_VALIDATED, self::STATE_PICS_DELIVERED, self::STATE_SKU_CREATED, self::STATE_PRICE_SENT ];

	/**
	 * States in which the article has already reached the marketplace and must not change any more.
	 *
	 * @var string[]
	 */
	private const SENT_STATES = [
		self::STATE_SUBMITTED,
		self::STATE_IMPORTED_WITH_ERRORS,
		self::STATE_OFFER_VALIDATED,
		self::STATE_PICS_DELIVERED,
		self::STATE_SKU_CREATED,
		self::STATE_PRICE_SENT,
		self::STATE_CREATED,
		self::STATE_ARCHIVED,
	];

	/**
	 * States in which the marketplace knows the card, so a change of its article can be sent: the lifecycle states after the import, `created`
	 * and `archived` (an archived card keeps its article, and the marketplace counts it for uniqueness). Before that the article has only been
	 * submitted, and a card the import refused is not one.
	 *
	 * @since 2.1.13
	 *
	 * @var string[]
	 */
	public const RENAMEABLE_STATES = [
		self::STATE_OFFER_VALIDATED,
		self::STATE_PICS_DELIVERED,
		self::STATE_SKU_CREATED,
		self::STATE_PRICE_SENT,
		self::STATE_CREATED,
		self::STATE_ARCHIVED,
	];

	/**
	 * Column => value.
	 *
	 * @var array<string,mixed>
	 */
	private $fields;

	/**
	 * Use {@see self::offer()}, {@see self::parent_row()} or {@see self::from_row()}.
	 *
	 * @param array<string,mixed> $fields Normalised columns.
	 */
	private function __construct( array $fields ) {
		$this->fields = $fields;
	}

	/**
	 * Builds an offer row.
	 *
	 * @param int                 $account_id    Account id.
	 * @param int                 $wc_product_id Product or variation id.
	 * @param int                 $wc_parent_id  Parent product id, 0 for a simple product.
	 * @param string              $offer_id      Seller article.
	 * @param array<string,mixed> $columns       Any other column of the table, by name.
	 * @return self
	 */
	public static function offer( int $account_id, int $wc_product_id, int $wc_parent_id, string $offer_id, array $columns = [] ): self {
		return self::from_row(
			array_merge(
				$columns,
				[
					'account_id'    => $account_id,
					'wc_product_id' => $wc_product_id,
					'wc_parent_id'  => $wc_parent_id,
					'kind'          => self::KIND_OFFER,
					'offer_id'      => $offer_id,
				]
			)
		);
	}

	/**
	 * Builds a parent (configuration) row; its `offer_id` is NULL.
	 *
	 * @param int                 $account_id    Account id.
	 * @param int                 $wc_product_id Variable product id.
	 * @param array<string,mixed> $columns       Any other column of the table, by name.
	 * @return self
	 */
	public static function parent_row( int $account_id, int $wc_product_id, array $columns = [] ): self {
		return self::from_row(
			array_merge(
				$columns,
				[
					'account_id'    => $account_id,
					'wc_product_id' => $wc_product_id,
					'wc_parent_id'  => 0,
					'kind'          => self::KIND_PARENT,
					'offer_id'      => null,
				]
			)
		);
	}

	/**
	 * Builds a record from table columns (database strings or typed values).
	 *
	 * @param array<string,mixed> $row Columns.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$offer_id = $row['offer_id'] ?? null;

		return new self(
			[
				'link_id'             => isset( $row['link_id'] ) ? (int) $row['link_id'] : null,
				'account_id'          => (int) ( $row['account_id'] ?? 0 ),
				'wc_product_id'       => (int) ( $row['wc_product_id'] ?? 0 ),
				'wc_parent_id'        => (int) ( $row['wc_parent_id'] ?? 0 ),
				'kind'                => self::KIND_PARENT === ( $row['kind'] ?? self::KIND_OFFER ) ? self::KIND_PARENT : self::KIND_OFFER,
				'offer_id'            => null === $offer_id || '' === $offer_id ? null : (string) $offer_id,
				'offer_id_frozen'     => isset( $row['offer_id_frozen'] ) ? (bool) $row['offer_id_frozen'] : null,
				'pending_offer_id'    => self::nullable_text( $row['pending_offer_id'] ?? null ),
				'rename_error'        => self::nullable_text( $row['rename_error'] ?? null ),
				'rename_confirmed'    => (int) ( $row['rename_confirmed'] ?? 0 ),
				'remote_ids'          => self::clean_ids( (array) ( $row['remote_ids'] ?? [] ) ),
				'last_task_id'        => self::nullable_int( $row['last_task_id'] ?? null ),
				'feed_previous_state' => self::nullable_text( $row['feed_previous_state'] ?? null ),
				'card_state'          => (string) ( $row['card_state'] ?? self::STATE_UNLINKED ),
				'is_created'          => (int) ( $row['is_created'] ?? 0 ),
				'sync_stock'          => (int) ( $row['sync_stock'] ?? 0 ),
				'sync_price'          => (int) ( $row['sync_price'] ?? 0 ),
				'warehouse_id'        => self::nullable_int( $row['warehouse_id'] ?? null ),
				'is_oversize'         => (int) ( $row['is_oversize'] ?? 0 ),
				'price_rule_override' => self::decoded( $row['price_rule_override'] ?? null ),
				'attribute_overrides' => self::decoded( $row['attribute_overrides'] ?? null ),
				'mapping_id'          => self::nullable_int( $row['mapping_id'] ?? null ),
			]
		);
	}

	/**
	 * Card state saved before local feed admission.
	 *
	 * @internal
	 * @since 2.1.66
	 *
	 * @return string|null
	 */
	public function feed_previous_state(): ?string {
		return $this->fields['feed_previous_state'] ?? null;
	}

	/**
	 * Task that owns the link's queued work.
	 *
	 * @internal
	 * @since 2.1.66
	 *
	 * @return int|null
	 */
	public function last_task_id(): ?int {
		return $this->fields['last_task_id'] ?? null;
	}

	/**
	 * Returns a copy with some columns replaced.
	 *
	 * @param array<string,mixed> $columns Column => value.
	 * @return self
	 */
	public function with( array $columns ): self {
		return self::from_row( array_merge( $this->fields, $columns ) );
	}

	/**
	 * Returns the columns of the `links` table as the database stores them (JSON columns encoded, NULLs kept), without `link_id` and
	 * without the remote ids, which live in their own table.
	 *
	 * @return array<string,mixed>
	 */
	public function to_columns(): array {
		$columns = $this->fields;
		// Admission and rename write their own columns. Inserts must also work before those schema revisions are installed.
		unset( $columns['link_id'], $columns['remote_ids'], $columns['offer_id_frozen'], $columns['pending_offer_id'], $columns['rename_error'], $columns['rename_confirmed'], $columns['feed_previous_state'], $columns['last_task_id'] );

		foreach ( [ 'price_rule_override', 'attribute_overrides' ] as $json ) {
			$columns[ $json ] = null === $columns[ $json ] ? null : (string) wp_json_encode( $columns[ $json ] );
		}

		return $columns;
	}

	/**
	 * Link id, null before the row is stored.
	 *
	 * @return int|null
	 */
	public function link_id(): ?int {
		return $this->fields['link_id'];
	}

	/**
	 * Account id.
	 *
	 * @return int
	 */
	public function account_id(): int {
		return $this->fields['account_id'];
	}

	/**
	 * Product or variation id.
	 *
	 * @return int
	 */
	public function wc_product_id(): int {
		return $this->fields['wc_product_id'];
	}

	/**
	 * Parent product id, 0 for a simple product and for a parent row.
	 *
	 * @return int
	 */
	public function wc_parent_id(): int {
		return $this->fields['wc_parent_id'];
	}

	/**
	 * Tells whether this is a sellable card.
	 *
	 * @return bool
	 */
	public function is_offer(): bool {
		return self::KIND_OFFER === $this->fields['kind'];
	}

	/**
	 * Seller article; null for a parent row.
	 *
	 * @return string|null
	 */
	public function offer_id(): ?string {
		return $this->fields['offer_id'];
	}

	/**
	 * Tells whether the card was created on the marketplace at some point. A reset or a failed update keeps this; a detach clears it.
	 *
	 * The remote identifiers do not say the same: a marketplace may hand them out for a card it then refuses to create.
	 *
	 * @since 2.1.46
	 *
	 * @return bool
	 */
	public function is_created(): bool {
		return 1 === $this->fields['is_created'];
	}

	/**
	 * Tells whether a card that already exists on the marketplace is being sent again and has not come back to `created` yet: an update
	 * in flight. Such a card is not "not created yet", and nothing can be sent to it until the update is confirmed.
	 *
	 * @since 2.1.48
	 *
	 * @return bool
	 */
	public function is_being_updated(): bool {
		return $this->is_created() && in_array( $this->card_state(), array_merge( [ self::STATE_QUEUED, self::STATE_SUBMITTED ], self::LIFECYCLE_STATES ), true );
	}

	/**
	 * Tells whether the marketplace knows this card, so its article could be changed there.
	 *
	 * @since 2.1.13
	 *
	 * @return bool
	 */
	public function can_rename_offer_id(): bool {
		return $this->is_offer() && null !== $this->offer_id() && in_array( $this->card_state(), self::RENAMEABLE_STATES, true );
	}

	/**
	 * The article the merchant changed the sent card to, until the marketplace confirms it. While it is set the card is still known to the
	 * marketplace as {@see self::offer_id()}.
	 *
	 * @since 2.1.13
	 *
	 * @return string|null
	 */
	public function pending_offer_id(): ?string {
		return $this->fields['pending_offer_id'];
	}

	/**
	 * What the marketplace answered when it refused {@see self::pending_offer_id()}; null while the change is waiting or was never asked for.
	 *
	 * @since 2.1.13
	 *
	 * @return string|null
	 */
	public function rename_error(): ?string {
		return $this->fields['rename_error'];
	}

	/**
	 * Whether the marketplace already changed the card to {@see self::pending_offer_id()} and only the shop's own move is left.
	 *
	 * @since 2.1.13
	 *
	 * @return bool
	 */
	public function rename_confirmed(): bool {
		return 1 === $this->fields['rename_confirmed'];
	}

	/**
	 * Returns the article once frozen by opt-in admission, a remote identifier or a submit state.
	 *
	 * @return string|null
	 */
	public function frozen_offer_id(): ?string {
		$frozen = true === $this->initial_offer_id_frozen() || [] !== $this->remote_ids() || in_array( $this->card_state(), self::SENT_STATES, true );

		return $frozen ? $this->offer_id() : null;
	}

	/**
	 * Reads the admission flag independently of states or remote identities.
	 *
	 * @since 2.1.59
	 *
	 * @return bool|null Null on a row from a schema that does not track admission.
	 */
	public function initial_offer_id_frozen(): ?bool {
		return $this->fields['offer_id_frozen'];
	}

	/**
	 * The marketplace's identifiers of the card: name => integer or string. An identifier that is not known yet is absent.
	 *
	 * @return array<string,int|string>
	 */
	public function remote_ids(): array {
		return $this->fields['remote_ids'];
	}

	/**
	 * One identifier of the card.
	 *
	 * @param string $name Identifier name.
	 * @return int|string|null Null when it is not known yet.
	 */
	public function remote_id( string $name ) {
		return $this->fields['remote_ids'][ $name ] ?? null;
	}

	/**
	 * Drops the identifiers that mean «not known yet» (null, '', 0, '0') and keeps the others with their names and types.
	 *
	 * @param array<mixed> $ids Identifiers as a caller or the database gave them.
	 * @return array<string,int|string>
	 */
	public static function clean_ids( array $ids ): array {
		$clean = [];

		foreach ( $ids as $name => $value ) {
			if ( ! is_int( $value ) && ! is_string( $value ) ) {
				continue;
			}

			if ( '' === (string) $name || '' === (string) $value || '0' === (string) $value ) {
				continue;
			}

			$clean[ (string) $name ] = $value;
		}

		return $clean;
	}

	/**
	 * Card state.
	 *
	 * @return string
	 */
	public function card_state(): string {
		return $this->fields['card_state'];
	}

	/**
	 * Per-product stock switch.
	 *
	 * @return bool
	 */
	public function sync_stock(): bool {
		return 1 === $this->fields['sync_stock'];
	}

	/**
	 * Per-product price switch.
	 *
	 * @return bool
	 */
	public function sync_price(): bool {
		return 1 === $this->fields['sync_price'];
	}

	/**
	 * Per-product warehouse override.
	 *
	 * @return int|null
	 */
	public function warehouse_id(): ?int {
		return $this->fields['warehouse_id'];
	}

	/**
	 * Oversize flag.
	 *
	 * @return bool
	 */
	public function is_oversize(): bool {
		return 1 === $this->fields['is_oversize'];
	}

	/**
	 * Per-link price rule override, field by field, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function price_rule_override(): ?array {
		return $this->fields['price_rule_override'];
	}

	/**
	 * Per-link remote attribute values: `attribute_id => [ { dictionary_value_id, value } ]`, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function attribute_overrides(): ?array {
		return $this->fields['attribute_overrides'];
	}

	/**
	 * Explicit mapping id, or null to resolve from the product's categories.
	 *
	 * @return int|null
	 */
	public function mapping_id(): ?int {
		return $this->fields['mapping_id'];
	}

	/**
	 * Converts a nullable text column; '' is NULL.
	 *
	 * @param mixed $value Column value.
	 * @return string|null
	 */
	private static function nullable_text( $value ): ?string {
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Converts a nullable integer column; 0 and '' are NULL (a warehouse or mapping id of 0 means «none»).
	 *
	 * @param mixed $value Column value.
	 * @return int|null
	 */
	private static function nullable_int( $value ): ?int {
		return null === $value || '' === $value || 0 === (int) $value ? null : (int) $value;
	}

	/**
	 * Decodes a JSON column; an empty array is NULL so «no override» has one shape.
	 *
	 * @param mixed $value Column value (JSON string or already decoded).
	 * @return array<string,mixed>|null
	 */
	private static function decoded( $value ): ?array {
		if ( is_string( $value ) ) {
			$value = '' === $value ? null : json_decode( $value, true );
		}

		return is_array( $value ) && [] !== $value ? $value : null;
	}
}
