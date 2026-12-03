<?php
/**
 * What a marketplace says about one part of an account's access.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Account;

defined( 'ABSPATH' ) || exit;

/**
 * One part of an account ({@see Account_Part}) and how the marketplace stands on it:
 *
 * - `available` — the part works;
 * - `refused` — the marketplace refuses it. The state carries the marketplace's own sentence and the plugin's, which tells the
 *   merchant what usually causes such a refusal;
 * - `unknown` — whether the account has the part cannot be read. The plugin's sentence states the requirement in words, and the
 *   merchant switches the part on himself (the switch is off until he does).
 *
 * @since 2.1.36
 */
final class Part_State {
	public const AVAILABLE = 'available';
	public const REFUSED   = 'refused';
	public const UNKNOWN   = 'unknown';

	/**
	 * Part name.
	 *
	 * @var string
	 */
	private $part;

	/**
	 * State.
	 *
	 * @var string
	 */
	private $state;

	/**
	 * The marketplace's own sentence.
	 *
	 * @var string
	 */
	private $marketplace_message;

	/**
	 * The plugin's sentence.
	 *
	 * @var string
	 */
	private $note;

	/**
	 * When the state was learned, null for a state not stored yet.
	 *
	 * @var \DateTimeImmutable|null
	 */
	private $checked_at;

	/**
	 * Creates the state.
	 *
	 * @param string                  $part                Part name.
	 * @param string                  $state               State.
	 * @param string                  $marketplace_message The marketplace's sentence.
	 * @param string                  $note                The plugin's sentence.
	 * @param \DateTimeImmutable|null $checked_at          When it was learned.
	 * @throws \InvalidArgumentException When the part or the state is not one the layer knows.
	 */
	private function __construct( string $part, string $state, string $marketplace_message, string $note, ?\DateTimeImmutable $checked_at ) {
		if ( ! in_array( $part, Account_Part::all(), true ) ) {
			throw new \InvalidArgumentException( 'Unknown account part: ' . $part ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		if ( ! in_array( $state, [ self::AVAILABLE, self::REFUSED, self::UNKNOWN ], true ) ) {
			throw new \InvalidArgumentException( 'Unknown part state: ' . $state ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$this->part                = $part;
		$this->state               = $state;
		$this->marketplace_message = trim( $marketplace_message );
		$this->note                = trim( $note );
		$this->checked_at          = $checked_at;
	}

	/**
	 * A part that works.
	 *
	 * @since 2.1.36
	 *
	 * @param string $part One of {@see Account_Part}.
	 * @return self
	 */
	public static function available( string $part ): self {
		return new self( $part, self::AVAILABLE, '', '', null );
	}

	/**
	 * A part the marketplace refuses.
	 *
	 * @since 2.1.36
	 *
	 * @param string $part                One of {@see Account_Part}.
	 * @param string $marketplace_message The marketplace's own sentence; empty when it said nothing.
	 * @param string $note                The plugin's sentence: what usually causes such a refusal.
	 * @return self
	 */
	public static function refused( string $part, string $marketplace_message, string $note = '' ): self {
		return new self( $part, self::REFUSED, $marketplace_message, $note, null );
	}

	/**
	 * A part whose access cannot be read.
	 *
	 * @since 2.1.36
	 *
	 * @param string $part        One of {@see Account_Part}.
	 * @param string $requirement What the seller needs for the part, in words.
	 * @return self
	 */
	public static function unknown( string $part, string $requirement ): self {
		return new self( $part, self::UNKNOWN, '', $requirement, null );
	}

	/**
	 * Reads a stored state back; null for a stored value the layer no longer understands.
	 *
	 * @since 2.1.36
	 *
	 * @param string              $part Part name.
	 * @param array<string,mixed> $data What {@see self::to_array()} returned.
	 * @return self|null
	 */
	public static function from_array( string $part, array $data ): ?self {
		$checked = (int) ( $data['checked_at'] ?? 0 );

		try {
			return new self(
				$part,
				(string) ( $data['state'] ?? '' ),
				(string) ( $data['message'] ?? '' ),
				(string) ( $data['note'] ?? '' ),
				$checked > 0 ? new \DateTimeImmutable( '@' . $checked ) : null
			);
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * The stored form of the state, without the part name (it is the key).
	 *
	 * @since 2.1.36
	 *
	 * @return array{state:string,message:string,note:string,checked_at:int}
	 */
	public function to_array(): array {
		return [
			'state'      => $this->state,
			'message'    => $this->marketplace_message,
			'note'       => $this->note,
			'checked_at' => null === $this->checked_at ? 0 : $this->checked_at->getTimestamp(),
		];
	}

	/**
	 * Returns the same state learned at a time, with the marketplace's sentence replaced (the caller redacts it).
	 *
	 * @since 2.1.36
	 *
	 * @param \DateTimeImmutable $checked_at          When it was learned.
	 * @param string             $marketplace_message The sentence to keep.
	 * @return self
	 */
	public function learned( \DateTimeImmutable $checked_at, string $marketplace_message ): self {
		return new self( $this->part, $this->state, $marketplace_message, $this->note, $checked_at );
	}

	/**
	 * Returns the part name.
	 *
	 * @since 2.1.36
	 *
	 * @return string
	 */
	public function part(): string {
		return $this->part;
	}

	/**
	 * Returns the state.
	 *
	 * @since 2.1.36
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Returns the marketplace's own sentence, empty when there is none.
	 *
	 * @since 2.1.36
	 *
	 * @return string
	 */
	public function marketplace_message(): string {
		return $this->marketplace_message;
	}

	/**
	 * Returns the plugin's sentence: the usual causes of a refusal, or the requirement of an unknown part.
	 *
	 * @since 2.1.36
	 *
	 * @return string
	 */
	public function note(): string {
		return $this->note;
	}

	/**
	 * Returns when the state was learned, or null when it was not stored.
	 *
	 * @since 2.1.36
	 *
	 * @return \DateTimeImmutable|null
	 */
	public function checked_at(): ?\DateTimeImmutable {
		return $this->checked_at;
	}
}
