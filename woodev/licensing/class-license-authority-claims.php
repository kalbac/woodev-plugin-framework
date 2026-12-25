<?php
/**
 * §4 signed-claim store.
 *
 * One of the two consumers of the shared Ed25519 envelope verifier (the other is
 * the §3.4.1 command dispatcher). It owns the SEMANTICS the verifier deliberately
 * does not: site binding, plugin binding, and the 14-day outage-grace expiry. It is
 * the SOLE source of a non-default answer to Woodev_Plugins_License::is_license_required()
 * — and the safe default never flips: ANY doubt → license required (return null
 * from get_verified()).
 *
 * Invariants (release-blocking, anti-pirate):
 *   - never store an unverified envelope;
 *   - never delete a previously-stored valid claim on a failed refresh
 *     (absent/invalid `license_authority` is a no-op = last-known-good);
 *   - re-verify the stored claim AT REST on every read (tamper-at-rest → null);
 *   - a consumption Throwable must never escape (it must not break validate_license()
 *     or the update flow).
 *
 * The claim is persisted under woodev_{id_underscored}_license_required (autoload
 * false), value = the raw verified envelope array — never a bare boolean.
 *
 * @package Woodev\Framework\Licensing
 * @since 2.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Woodev_License_Authority_Claims' ) ) :

	/**
	 * Consumes, verifies, stores and reads back the §4 signed license-free claim.
	 *
	 * Not final: Woodev_Plugins_License resolves its store through the typed accessor
	 * get_authority_claims() and is unit-tested against a substitute store (the seam
	 * tests inject a double to exercise the enforcement branches in isolation), which
	 * requires this class to be sub-classable — the same rationale as the non-final
	 * Woodev_Plugins_License it backs.
	 *
	 * @since 2.0.0
	 */
	class Woodev_License_Authority_Claims {
		/**
		 * The owning plugin (supplies the option name + download id binding).
		 *
		 * @since 2.0.0
		 *
		 * @var Woodev_Plugin
		 */
		private $plugin;

		/**
		 * Per-request memo of the verified payload.
		 *
		 * Sentinel false = "not yet resolved this request"; null = "resolved to no
		 * valid claim"; array = "resolved to a verified payload". The sentinel keeps a
		 * resolved null from triggering a second option read + sodium verify.
		 *
		 * @since 2.0.0
		 *
		 * @var array<string, mixed>|null|false
		 */
		private $memoized = false;

		/**
		 * Constructor.
		 *
		 * @since 2.0.0
		 *
		 * @param Woodev_Plugin $plugin The owning plugin.
		 */
		public function __construct( Woodev_Plugin $plugin ) {
			$this->plugin = $plugin;
		}

		/**
		 * Extracts, verifies and (only if fully valid) stores a claim from a response.
		 *
		 * Reads the top-level `license_authority` field (object or array). An ABSENT
		 * key is a no-op — the previously stored claim is KEPT (last-known-good within
		 * the outage window). A present-but-failing envelope is also a no-op: an
		 * unverified envelope is NEVER stored and a previously valid claim is NEVER
		 * deleted. Only a fully verified, site-bound, plugin-bound, unexpired claim is
		 * persisted (raw envelope array, autoload false). Any Throwable is swallowed.
		 *
		 * @since 2.0.0
		 *
		 * @param mixed $response_data The parsed API response (object or array).
		 * @return void
		 */
		public function consume_from_response( $response_data ): void {

			try {

				$envelope = is_object( $response_data )
					? ( $response_data->license_authority ?? null )
					: ( is_array( $response_data ) ? ( $response_data['license_authority'] ?? null ) : null );

				// Normalize a JSON object to the array shape the verifier expects.
				if ( is_object( $envelope ) ) {
					$envelope = json_decode( (string) wp_json_encode( $envelope ), true );
				}

				if ( ! is_array( $envelope ) ) {
					// Absent / unusable → keep last-known-good (safe).
					return;
				}

				$incoming = $this->verify_claim( $envelope );

				if ( null === $incoming ) {
					// Present but invalid → keep last-known-good, never store (safe).
					return;
				}

				// Anti-rollback (#1270): a replayed OLD statement ("valid", signed last month) must not
				// replace a newer one that is still good. Equal or newer replaces; a stored claim that no
				// longer verifies (expired, tampered) is simply replaced.
				$current = $this->get_verified();

				if ( null !== $current && self::issued_at_of( $incoming ) < self::issued_at_of( $current ) ) {
					return;
				}

				update_option( $this->plugin->get_plugin_option_name( 'license_required' ), $envelope, false );

				// A fresh write supersedes any memoized read.
				$this->memoized = false;

			} catch ( \Throwable $throwable ) {
				// A consumption failure must never break validate_license()/the update
				// flow: swallow and keep last-known-good (safe default = license required).
				return;
			}
		}

		/**
		 * Discards the stored and memoized claim after the store confirms deactivation.
		 *
		 * @internal
		 * @since 2.1.70
		 * @return void
		 */
		public function discard_after_deactivation(): void {
			delete_option( $this->plugin->get_plugin_option_name( 'license_required' ) );
			$this->memoized = null;
		}

		/**
		 * Returns the verified payload of the stored claim, or null on any doubt.
		 *
		 * Reads the per-plugin option (array guard), re-verifies it AT REST (so a
		 * tampered-at-rest option yields null), and memoizes the result for the rest
		 * of the request so a second call performs zero option reads / sodium verifies.
		 *
		 * @since 2.0.0
		 *
		 * @return array<string, mixed>|null The verified payload, or null.
		 */
		public function get_verified(): ?array {

			if ( false !== $this->memoized ) {
				return $this->memoized;
			}

			try {

				$stored = get_option( $this->plugin->get_plugin_option_name( 'license_required' ) );

				$this->memoized = is_array( $stored ) ? $this->verify_claim( $stored ) : null;

			} catch ( \Throwable $throwable ) {
				// Any doubt → no valid claim (safe default = license required).
				$this->memoized = null;
			}

			return $this->memoized;
		}

		/**
		 * Verifies an envelope's signature THEN its §4 binding semantics.
		 *
		 * Order: Ed25519 signature (via the shared verifier) → site binding (normalized
		 * payload.site is non-null AND equals the normalized home_url()) → plugin
		 * binding (payload.plugin_id === this plugin's download id, string-compared) →
		 * expiry (expires_at is an int AND now <= expires_at, inclusive boundary) →
		 * license_required is a STRICT bool. The last gate is enforcement-critical: a
		 * signed payload carrying 0 / '' / null / [] would otherwise be cast to false
		 * downstream (= unlock); absent or non-bool rejects the WHOLE claim — it is
		 * never stored and enforcement stays locked. A claim for a PAID product
		 * (`license_required === true`) must also carry the licence statement (#1270):
		 * `license_status` a non-empty string, `license_expires` an int or null, `issued_at`
		 * an int — a malformed one is rejected whole, like a non-bool `license_required`.
		 * Any failure → null.
		 *
		 * @since 2.0.0
		 *
		 * @param array<string, mixed> $envelope The envelope { payload, signature, kid? }.
		 * @return array<string, mixed>|null The verified payload, or null.
		 */
		private function verify_claim( array $envelope ): ?array {

			$payload = Woodev_License_Envelope_Verifier::verify( $envelope, $this->get_public_key() );

			if ( null === $payload ) {
				return null;
			}

			$site = woodev_normalize_site( (string) ( $payload['site'] ?? '' ) );

			if ( null === $site || $site !== woodev_normalize_site( home_url() ) ) {
				return null;
			}

			if ( (string) ( $payload['plugin_id'] ?? '' ) !== (string) $this->plugin->get_download_id() ) {
				return null;
			}

			$expires_at = $payload['expires_at'] ?? null;

			if ( ! is_int( $expires_at ) || $this->now() > $expires_at ) {
				return null;
			}

			// Strict type gate: only a genuine boolean may drive the enforcement seam.
			if ( ! array_key_exists( 'license_required', $payload ) || ! is_bool( $payload['license_required'] ) ) {
				return null;
			}

			// A paid product's claim is the signed licence statement the gate rests on (#1270).
			if ( true === $payload['license_required'] ) {

				if ( ! is_string( $payload['license_status'] ?? null ) || '' === $payload['license_status'] ) {
					return null;
				}

				if ( ! array_key_exists( 'license_expires', $payload ) || ( null !== $payload['license_expires'] && ! is_int( $payload['license_expires'] ) ) ) {
					return null;
				}

				if ( ! is_int( $payload['issued_at'] ?? null ) ) {
					return null;
				}
			}

			return $payload;
		}

		/**
		 * The moment a verified payload was signed; 0 when it carries none (a licence-free claim from
		 * before the licence statement existed).
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $payload A verified payload.
		 * @return int
		 */
		private static function issued_at_of( array $payload ): int {
			return is_int( $payload['issued_at'] ?? null ) ? $payload['issued_at'] : 0;
		}

		/**
		 * Whether the server-signed statement says this plugin's licence is in force RIGHT NOW (#1270).
		 *
		 * True only when a VERIFIED stored claim exists for this site and plugin AND either the product
		 * needs no licence (`license_required === false`) or the licence is `valid` and not past its
		 * `license_expires` (`null` = lifetime). No claim, an unverifiable, tampered, expired, wrong-site
		 * or wrong-plugin claim → false. It reads NOTHING else: not the plain status option, not the
		 * local `is_need_license()` flag (gotcha `license-need-vs-required`) — those are one edit away
		 * from forged, the signed claim is not.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function is_license_in_force(): bool {

			$claim = $this->get_verified();

			if ( null === $claim ) {
				return false;
			}

			if ( false === $claim['license_required'] ) {
				return true;
			}

			if ( 'valid' !== ( $claim['license_status'] ?? null ) ) {
				return false;
			}

			$expires = $claim['license_expires'] ?? null;

			return null === $expires || $this->now() <= $expires;
		}

		/**
		 * The verified licence expiry (Unix time) of a paid product's claim, or null when there is none to
		 * report: no verified claim, a licence-free product, or a lifetime licence.
		 *
		 * @since 2.0.2
		 *
		 * @return int|null
		 */
		public function get_license_expires(): ?int {

			$claim = $this->get_verified();

			if ( null === $claim || true !== $claim['license_required'] ) {
				return null;
			}

			$expires = $claim['license_expires'] ?? null;

			return is_int( $expires ) ? $expires : null;
		}

		/**
		 * The current Unix time — a SEAM, not a bare `time()` at the comparison
		 * site.
		 *
		 * The expiry gate is INCLUSIVE (`now > expires_at` rejects, so
		 * `now === expires_at` is still valid), and that boundary is the whole
		 * point of the rule — a claim must not be refused during the last second
		 * of its life. A test proving it cannot race the wall clock: it has to
		 * build and Ed25519-sign an envelope first, and if the second ticks over
		 * during that work, `now` is already past `expires_at` and the assertion
		 * fails for a reason that has nothing to do with the rule. That is not
		 * hypothetical — `--order-by=reverse` (#606's gate) caught exactly that
		 * failure on its first run, in a test whose own comment assumed "both
		 * calls resolve within the same second".
		 *
		 * Overridable rather than stubbed for the reason the rest of this
		 * codebase uses seams: `time()` is a PHP internal, so mocking it means
		 * adding it to `patchwork.json` and instrumenting every call site in the
		 * project to make one test deterministic.
		 *
		 * @since 2.0.2
		 *
		 * @return int
		 */
		protected function now(): int {
			return time();
		}

		/**
		 * Resolves the base64 public key used to verify claims.
		 *
		 * Delegates to Woodev_License_Envelope_Verifier::resolve_public_key(): the
		 * embedded production key, overridable only in test environments. An
		 * empty/undecodable key makes every verification fail — the safe default
		 * (license required).
		 *
		 * @since 2.0.0
		 *
		 * @return string The base64 public key.
		 */
		private function get_public_key(): string {

			return Woodev_License_Envelope_Verifier::resolve_public_key();
		}
	}

endif;
