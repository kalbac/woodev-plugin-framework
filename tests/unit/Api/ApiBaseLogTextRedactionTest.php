<?php
/**
 * Unit tests for Woodev_API_Base::redact_secret_log_text() — #585.
 *
 * #451 closed the HTTP reason phrase at its point of assignment inside
 * Woodev_API_Base, which covers everything that class itself derives from a
 * response. It does NOT cover the text of an arbitrary `\Throwable` thrown by
 * code that may never pass through Woodev_API_Base at all — a plugin's
 * `Point_Source` / carrier client is an extension seam free to throw its own
 * exception, built from a live third-party SDK this class never sees.
 *
 * {@see \Woodev_API_Base::redact_secret_log_text()} is the seam these
 * boundaries route through instead of each hand-redacting the same free text
 * independently — an OPEN list, not an exhaustive one (see the method's own
 * docblock and issue #594 for known sinks that do not route through it yet):
 *
 * - {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller::log_carrier_failure()}
 *   (covered functionally in PickupControllerTest.php);
 * - {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler::log_carrier_failure()}
 *   (covered functionally in PickupHandlerTest.php);
 * - {@see \Woodev_Plugin_Updater::get_version_from_remote()}'s catch block
 *   (covered functionally in UpdaterLogRedactionTest.php);
 * - {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::log_failure()}
 *   (covered functionally in LocationControllerTest.php — #593).
 *
 * This file tests the seam itself: reuse of the existing
 * {@see \Woodev_API_Base::redact_secret_query_params()} scan, the
 * $extra_secret_names parameter, the
 * `woodev_api_log_text_secret_param_names` filter, the fatal-safety fix for a
 * malformed filter return (#585 critic round 2), and the scan's actual
 * name-based (not shape-based) coverage — both what it catches and what it
 * deliberately does not.
 *
 * @package Woodev\Tests\Unit\Api
 */

namespace Woodev\Tests\Unit\Api;

use Brain\Monkey\Functions;
use Woodev\Tests\Unit\TestCase;

require_once dirname( __DIR__, 3 ) . '/woodev/api/interface-api-request.php';
require_once dirname( __DIR__, 3 ) . '/woodev/api/class-api-base.php';

/**
 * Class ApiBaseLogTextRedactionTest.
 */
final class ApiBaseLogTextRedactionTest extends TestCase {

	/**
	 * The secret a hostile/foreign exception embeds in its message.
	 *
	 * @var string
	 */
	private const SECRET = 'LIVESECRET';

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->returnArg( 2 );
	}

	// -------------------------------------------------------------------------
	// The default list already redacts a known secret name.
	// -------------------------------------------------------------------------

	public function test_a_default_secret_name_is_redacted(): void {
		$result = \Woodev_API_Base::redact_secret_log_text( 'carrier rejected api_key=' . self::SECRET );

		$this->assertStringNotContainsString( self::SECRET, $result );
		$this->assertStringContainsString( \Woodev_API_Base::mask_secret( self::SECRET ), $result );
	}

	// -------------------------------------------------------------------------
	// Control — no control here and a redactor that blanked the string would
	// pass every other test in this file too.
	// -------------------------------------------------------------------------

	public function test_a_message_without_a_secret_passes_through_unchanged(): void {
		$this->assertSame(
			'carrier unreachable, retry later',
			\Woodev_API_Base::redact_secret_log_text( 'carrier unreachable, retry later' )
		);
	}

	public function test_an_empty_message_stays_empty(): void {
		$this->assertSame( '', \Woodev_API_Base::redact_secret_log_text( '' ) );
	}

	// -------------------------------------------------------------------------
	// $extra_secret_names — a caller can widen the list for its own call.
	// -------------------------------------------------------------------------

	public function test_extra_secret_names_param_extends_the_default_list(): void {
		$result = \Woodev_API_Base::redact_secret_log_text(
			'carrier rejected dadata_key=' . self::SECRET,
			[ 'dadata_key' ]
		);

		$this->assertStringNotContainsString( self::SECRET, $result );
	}

	public function test_a_name_not_in_the_default_or_extra_list_is_left_alone(): void {
		$result = \Woodev_API_Base::redact_secret_log_text(
			'carrier said dadata_key=' . self::SECRET,
			[ 'some_other_name' ]
		);

		// dadata_key was never added to the checked list, so its value survives.
		$this->assertStringContainsString( self::SECRET, $result );
	}

	// -------------------------------------------------------------------------
	// woodev_api_log_text_secret_param_names — the framework hook a plugin
	// author extends once, for every call site, instead of passing
	// $extra_secret_names at each one (#585's own point 3).
	// -------------------------------------------------------------------------

	public function test_the_filter_actually_extends_the_name_list(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null ) {
				if ( 'woodev_api_log_text_secret_param_names' === $tag ) {
					$value[] = 'dadata_key';
				}
				return $value;
			}
		);

		$result = \Woodev_API_Base::redact_secret_log_text( 'carrier rejected dadata_key=' . self::SECRET );

		$this->assertStringNotContainsString( self::SECRET, $result );
	}

	public function test_the_filter_receives_the_default_list_and_the_text(): void {
		$captured_names = null;
		$captured_text  = null;

		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null, $text = null ) use ( &$captured_names, &$captured_text ) {
				if ( 'woodev_api_log_text_secret_param_names' === $tag ) {
					$captured_names = $value;
					$captured_text  = $text;
				}
				return $value;
			}
		);

		\Woodev_API_Base::redact_secret_log_text( 'plain message' );

		$this->assertSame( \Woodev_API_Base::get_default_secret_param_names(), $captured_names );
		$this->assertSame( 'plain message', $captured_text );
	}

	/**
	 * Without the filter running at all, a NON-default name is left alone —
	 * proves the filter test above is actually exercising the filter, not a
	 * default list that already happened to contain 'dadata_key'.
	 */
	public function test_dadata_key_is_not_redacted_by_default(): void {
		$this->assertStringContainsString(
			self::SECRET,
			\Woodev_API_Base::redact_secret_log_text( 'carrier rejected dadata_key=' . self::SECRET )
		);
	}

	// -------------------------------------------------------------------------
	// BLOCKING (#585 critic round 2) — a malformed filter return or a
	// malformed $extra_secret_names member must never throw, and must never
	// silently disable redaction entirely. Reproduced by the critic with
	// exactly `[ new stdClass() ]` reaching canonicalize_secret_param_name().
	// -------------------------------------------------------------------------

	public function test_a_filter_returning_an_unstringable_member_does_not_throw_and_falls_back_to_defaults(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null ) {
				if ( 'woodev_api_log_text_secret_param_names' === $tag ) {
					return [ new \stdClass() ];
				}
				return $value;
			}
		);

		$result = \Woodev_API_Base::redact_secret_log_text( 'carrier rejected api_key=' . self::SECRET );

		$this->assertSame(
			'carrier rejected api_key=' . \Woodev_API_Base::mask_secret( self::SECRET ),
			$result,
			'a filter returning an unusable member must fall back to the default list and still redact, never fatal'
		);
	}

	public function test_a_filter_returning_a_non_array_falls_back_to_defaults_and_still_redacts(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null ) {
				if ( 'woodev_api_log_text_secret_param_names' === $tag ) {
					return false; // a misbehaving filter, e.g. `return false;` by mistake.
				}
				return $value;
			}
		);

		$result = \Woodev_API_Base::redact_secret_log_text( 'carrier rejected api_key=' . self::SECRET );

		$this->assertSame( 'carrier rejected api_key=' . \Woodev_API_Base::mask_secret( self::SECRET ), $result );
	}

	public function test_extra_secret_names_with_malformed_members_does_not_throw(): void {
		$result = \Woodev_API_Base::redact_secret_log_text(
			'carrier rejected api_key=' . self::SECRET,
			[ 'dadata_key', new \stdClass(), null, [ 'nested' ] ]
		);

		$this->assertSame(
			'carrier rejected api_key=' . \Woodev_API_Base::mask_secret( self::SECRET ),
			$result,
			'a malformed $extra_secret_names member must be dropped, never thrown on — the default list still applies'
		);
	}

	// -------------------------------------------------------------------------
	// BLOCKING (#585 critic round 3) — a canonically-empty name ('', '   ',
	// '---') survives `is_string` and made the filter's return NON-empty,
	// which meant the `[] === $secret_names` fallback to the default list
	// never fired: the filter's own `['']` "won" over the defaults, and
	// nothing in that list could ever match a real param name, so the
	// secret went to the log raw. Usability is now decided AFTER
	// canonicalization, not before.
	// -------------------------------------------------------------------------

	public function test_a_filter_returning_only_an_empty_string_falls_back_to_defaults_and_still_redacts(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null ) {
				if ( 'woodev_api_log_text_secret_param_names' === $tag ) {
					return [ '' ];
				}
				return $value;
			}
		);

		$result = \Woodev_API_Base::redact_secret_log_text( 'carrier rejected api_key=' . self::SECRET );

		$this->assertSame(
			'carrier rejected api_key=' . \Woodev_API_Base::mask_secret( self::SECRET ),
			$result,
			'a filter returning only a canonically-empty name must fall back to the default list, never leak raw'
		);
	}

	public function test_a_filter_returning_only_a_whitespace_only_string_falls_back_to_defaults_and_still_redacts(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null ) {
				if ( 'woodev_api_log_text_secret_param_names' === $tag ) {
					return [ '   ' ];
				}
				return $value;
			}
		);

		$result = \Woodev_API_Base::redact_secret_log_text( 'carrier rejected api_key=' . self::SECRET );

		$this->assertSame( 'carrier rejected api_key=' . \Woodev_API_Base::mask_secret( self::SECRET ), $result );
	}

	public function test_a_filter_returning_only_a_separators_only_string_falls_back_to_defaults_and_still_redacts(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null ) {
				if ( 'woodev_api_log_text_secret_param_names' === $tag ) {
					return [ '---' ];
				}
				return $value;
			}
		);

		$result = \Woodev_API_Base::redact_secret_log_text( 'carrier rejected api_key=' . self::SECRET );

		$this->assertSame( 'carrier rejected api_key=' . \Woodev_API_Base::mask_secret( self::SECRET ), $result );
	}

	/**
	 * The over-correction guard: a filter mixing a canonically-empty member
	 * WITH a real extra name must still apply that real name — dropping
	 * unusable members must not turn into ignoring the whole filter return.
	 */
	public function test_a_filter_mixing_an_empty_name_with_a_real_extra_name_still_applies_the_real_name(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null ) {
				if ( 'woodev_api_log_text_secret_param_names' === $tag ) {
					return [ '', 'dadata_key' ];
				}
				return $value;
			}
		);

		$result = \Woodev_API_Base::redact_secret_log_text( 'carrier rejected dadata_key=' . self::SECRET );

		$this->assertSame( 'carrier rejected dadata_key=' . \Woodev_API_Base::mask_secret( self::SECRET ), $result );
	}

	// -------------------------------------------------------------------------
	// Pinned COVERAGE — the two shapes the scan DOES catch, exact rendered
	// output. Both cases the critic confirmed ARE redacted.
	// -------------------------------------------------------------------------

	public function test_a_secret_in_a_query_string_is_redacted_exactly(): void {
		$result = \Woodev_API_Base::redact_secret_log_text( 'https://x.test/?token=' . self::SECRET . '&next=1' );

		$this->assertSame( 'https://x.test/?token=' . \Woodev_API_Base::mask_secret( self::SECRET ) . '&next=1', $result );
	}

	public function test_a_name_equals_value_secret_is_redacted_exactly(): void {
		$result = \Woodev_API_Base::redact_secret_log_text( 'api_key=' . self::SECRET );

		$this->assertSame( 'api_key=' . \Woodev_API_Base::mask_secret( self::SECRET ), $result );
	}

	// -------------------------------------------------------------------------
	// Credential headers and scheme tokens embedded in a transport error
	// (#1906): redacted by header name or by the scheme word in front.
	// -------------------------------------------------------------------------

	/**
	 * @dataProvider header_credential_cases
	 * @param string $text Input text.
	 * @param string $expected Expected redacted text.
	 * @return void
	 */
	public function test_credential_headers_and_scheme_tokens_are_redacted( string $text, string $expected ): void {
		$this->assertSame( $expected, \Woodev_API_Base::redact_secret_log_text( $text ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function header_credential_cases(): array {
		return [
			'token header'         => [ 'failed; Authorization: Token abc123def456', 'failed; Authorization: Token [REDACTED]' ],
			'bearer header'        => [ 'Authorization: Bearer xyz', 'Authorization: Bearer [REDACTED]' ],
			'two headers'          => [ 'Authorization: Token abc123def456, X-Secret: s3cr3tvalue', 'Authorization: Token [REDACTED], X-Secret: [REDACTED]' ],
			'no scheme'            => [ 'X-Secret: s3cr3t value', 'X-Secret: [REDACTED]' ],
			'unknown scheme'       => [ 'Authorization: Custom s3cr3tvalue', 'Authorization: [REDACTED]' ],
			'lower case'           => [ 'authorization: token abc123def456.', 'authorization: token [REDACTED].' ],
			'json pair'            => [ '{"Authorization":"Token abc123def456","q":"a"}', '{"Authorization":"Token [REDACTED]","q":"a"}' ],
			'print_r entry'        => [ "[Authorization] => Bearer abc123def456\n[q] => a", "[Authorization] => Bearer [REDACTED]\n[q] => a" ],
			'cookie'               => [ 'Cookie: a=1; session=2', 'Cookie: [REDACTED]' ],
			'bare bearer'          => [ 'rejected Bearer eyJhbGciOiJIUzI1NiJ9.e30.sig', 'rejected Bearer [REDACTED]' ],
			'bare token'           => [ 'rejected Token abc123def456, retry', 'rejected Token [REDACTED], retry' ],
			'already masked'       => [ 'Authorization: Bearer [REDACTED]', 'Authorization: Bearer [REDACTED]' ],
			'already masked value' => [ 'X-Secret: [REDACTED]', 'X-Secret: [REDACTED]' ],
			'prose after scheme'   => [ 'token authentication-required for Basic access', 'token authentication-required for Basic access' ],
		];
	}

	public function test_a_header_credential_is_partially_masked_only_for_a_log(): void {
		$this->assertSame(
			'Authorization: Token ab****op',
			\Woodev_API_Base::redact_secret_log_text( 'Authorization: Token abcdefghijklmnop', [], true )
		);
	}

	// -------------------------------------------------------------------------
	// Secret-named JSON fields, bare or quoted inside prose (#2158).
	// -------------------------------------------------------------------------

	/**
	 * @dataProvider json_secret_cases
	 * @param string $text Input text.
	 * @param string $expected Expected redacted text.
	 * @return void
	 */
	public function test_secret_named_json_fields_are_redacted( string $text, string $expected ): void {
		$this->assertSame( $expected, \Woodev_API_Base::redact_secret_log_text( $text ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function json_secret_cases(): array {
		return [
			'api_key'           => [ '{"api_key":"LIVE"}', '{"api_key":"[REDACTED]"}' ],
			'in prose'          => [ 'rejected: {"token": "LIVE", "q": "a"} (403)', 'rejected: {"token": "[REDACTED]", "q": "a"} (403)' ],
			'every listed name' => [
				'{"access_token":"a1","secret":"b2","password":"c3","client_secret":"d4"}',
				'{"access_token":"[REDACTED]","secret":"[REDACTED]","password":"[REDACTED]","client_secret":"[REDACTED]"}',
			],
			'spelling variant'  => [ '{"apiKey":"LIVE"}', '{"apiKey":"[REDACTED]"}' ],
			'nested'            => [ '{"auth":{"token":"LIVE"}}', '{"auth":{"token":"[REDACTED]"}}' ],
			'escaped quote'     => [ '{"password":"ab\\"cd ef","q":"a"}', '{"password":"[REDACTED]","q":"a"}' ],
			'number'            => [ '{"password":123456}', '{"password":[REDACTED]}' ],
			'single quotes'     => [ "{'token': 'LIVE'}", "{'token': '[REDACTED]'}" ],
			'cut off'           => [ 'body: {"client_secret":"LIVE and mo', 'body: {"client_secret":"[REDACTED]' ],
			'cut off at escape' => [ '{"token":"LIVE\\', '{"token":"[REDACTED]\\' ],
			'already masked'    => [ '{"token":"[REDACTED]"}', '{"token":"[REDACTED]"}' ],
			'empty'             => [ '{"token":""}', '{"token":""}' ],
			'other names'       => [ '{"mytoken_count":"3","q":"token"}', '{"mytoken_count":"3","q":"token"}' ],
		];
	}

	public function test_a_json_field_is_partially_masked_only_for_a_log(): void {
		$this->assertSame(
			'{"api_key":"ab****op"}',
			\Woodev_API_Base::redact_secret_log_text( '{"api_key":"abcdefghijklmnop"}', [], true )
		);
	}

	/**
	 * The `name=value` scan reads compact JSON on to its end, and its partial
	 * mask keeps the last characters: they must not be those of a later secret.
	 */
	public function test_a_json_secret_after_a_query_secret_leaves_no_tail(): void {
		$this->assertStringNotContainsString(
			'WXYZ',
			\Woodev_API_Base::redact_secret_log_text( '{"url":"x?token=abc","password":"abcdefghijklWXYZ"}', [], true )
		);
	}

	public function test_an_extra_secret_name_also_covers_a_json_field(): void {
		$this->assertSame(
			'{"dadata_key":"[REDACTED]"}',
			\Woodev_API_Base::redact_secret_log_text( '{"dadata_key":"LIVE"}', [ 'dadata_key' ] )
		);
	}

	// -------------------------------------------------------------------------
	// Pinned LIMITATION — these carry a real secret and are NOT redacted,
	// because the scan is a NAME-based `name=value` / `<name>value</name>`
	// scan, not a shape-based one — see the method's own docblock. Pinned
	// here so a future strengthening of the routine has a test telling it
	// exactly what changed, per the critic's explicit ask.
	// -------------------------------------------------------------------------

	public function test_a_colon_separated_name_value_pair_is_not_redacted(): void {
		$text = 'api_key: LIVE';
		$this->assertSame( $text, \Woodev_API_Base::redact_secret_log_text( $text ) );
	}

	public function test_a_secret_named_only_in_prose_is_not_redacted(): void {
		$text = 'the key ' . self::SECRET . ' was rejected';
		$this->assertSame( $text, \Woodev_API_Base::redact_secret_log_text( $text ) );
	}

	public function test_a_bare_token_with_no_name_attached_at_all_is_not_redacted(): void {
		$text = self::SECRET . 'TOKENVALUE';
		$this->assertSame( $text, \Woodev_API_Base::redact_secret_log_text( $text ) );
	}

	// -------------------------------------------------------------------------
	// Pinned OVER-REDACTION — the scan runs over the WHOLE message, so
	// harmless prose matching the `name=value` shape is masked too, and
	// adjacent trailing prose punctuation stays outside the masked value. This
	// is the accepted trade for a diagnostic log line, but it is a real,
	// visible behaviour — pinned so it is not discovered only while
	// debugging.
	// -------------------------------------------------------------------------

	public function test_harmless_prose_matching_the_name_equals_value_shape_is_over_redacted(): void {
		$result = \Woodev_API_Base::redact_secret_log_text( 'the retry token=next is enabled' );

		$this->assertSame( 'the retry token=' . \Woodev_API_Base::mask_secret( 'next' ) . ' is enabled', $result );
	}

	public function test_trailing_punctuation_adjacent_to_a_redacted_value_is_preserved(): void {
		$result = \Woodev_API_Base::redact_secret_log_text( 'api_key=abc,' );

		$this->assertSame( 'api_key=[REDACTED],', $result );
	}

	/**
	 * @dataProvider free_text_secret_cases
	 * @param string $text Input text.
	 * @param string $expected Expected log text.
	 * @return void
	 */
	public function test_free_text_secret_boundaries( string $text, string $expected ): void {
		$this->assertSame( $expected, \Woodev_API_Base::redact_secret_log_text( $text, [], true ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function free_text_secret_cases(): array {
		return [
			'double quotes' => [ 'token="abcdefghijklmnop" rejected', 'token="ab****op" rejected' ],
			'single quotes' => [ "token='abcdefghijklmnop' rejected", "token='ab****op' rejected" ],
			'angle brackets' => [ 'token=<abcdefghijklmnop> rejected', 'token=<ab****op> rejected' ],
			'double quoted spaces' => [ 'token="abc defgh ijklmnop" rejected', 'token="ab****op" rejected' ],
			'single quoted ampersand' => [ "token='abcd&efghijklmnop' rejected", "token='ab****op' rejected" ],
			'angle bracket spaces' => [ 'token=<abc defgh ijklmnop> rejected', 'token=<ab****op> rejected' ],
			'escaped quote and spaces' => [ 'token="abcd\\"efgh ijklmnop" rejected', 'token="ab****op" rejected' ],
			'full mask survives' => [ 'token=[REDACTED],', 'token=[REDACTED],' ],
			'parentheses' => [ '(token=abcdefghijklmnop)', '(token=ab****op)' ],
			'trailing comma' => [ 'token=abcdefghijklmnop,', 'token=ab****op,' ],
			'interior comma' => [ 'password=ab,cd1234567890', 'password=a****0' ],
			'interior semicolon' => [ 'password=ab;cd1234567890', 'password=a****0' ],
			'interior parenthesis' => [ 'password=ab)cd1234567890', 'password=a****0' ],
			'interior square bracket' => [ 'password=ab]cd1234567890', 'password=a****0' ],
			'interior brace' => [ 'password=ab}cd1234567890', 'password=a****0' ],
			'interior quote' => [ 'password=ab"cd1234567890', 'password=a****0' ],
			'interior angle bracket' => [ 'password=ab<cd1234567890', 'password=a****0' ],
			'quoted punctuation' => [ 'token="abcdefghijklmno,"', 'token="ab****o,"' ],
			'twice' => [ 'token=abcdefghijklmnop and token=abcdefghijklmnop', 'token=ab****op and token=ab****op' ],
			'xml' => [ '<token>abcdefghijklmnop</token>', '<token>ab****op</token>' ],
		];
	}

	public function test_full_mask_is_the_default_for_text_and_secret_values(): void {
		$this->assertSame( '[REDACTED]', \Woodev_API_Base::mask_secret( 'abcdefghijklmnop' ) );
		$this->assertSame( '[REDACTED]', \Woodev_API_Base::mask_secret( '' ) );
		$this->assertSame( 'token=[REDACTED]', \Woodev_API_Base::redact_secret_log_text( 'token=[REDACTED]' ) );
		$this->assertSame( 'token="[REDACTED]"', \Woodev_API_Base::redact_secret_log_text( 'token="abcdefghijklmnop"' ) );
		$this->assertSame( '<token>[REDACTED]</token>', \Woodev_API_Base::redact_secret_log_text( '<token>abcdefghijklmnop</token>' ) );
	}

	/**
	 * Pins each transition in the partial-mask length bands, plus UTF-8 and empty values.
	 *
	 * @dataProvider secret_mask_cases
	 *
	 * @param string $value Secret value.
	 * @param string $expected Expected masked value.
	 * @return void
	 */
	public function test_secret_mask_length_bands( string $value, string $expected ): void {
		$this->assertSame( $expected, \Woodev_API_Base::mask_secret( $value, true ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function secret_mask_cases(): array {
		return [
			'length 8'       => [ 'abcdefgh', '****' ],
			'length 9'       => [ 'abcdefghi', 'a****i' ],
			'length 15'      => [ 'abcdefghijklmno', 'a****o' ],
			'length 16'      => [ 'abcdefghijklmnop', 'ab****op' ],
			'length 23'      => [ 'abcdefghijklmnopqrstuvw', 'ab****vw' ],
			'length 24'      => [ 'abcdefghijklmnopqrstuvwx', 'abc****vwx' ],
			'length 39'      => [ 'abcdefghijklmnopqrstuvwxyzabcdefghijklm', 'abc****klm' ],
			'length 40'      => [ 'abcdefghijklmnopqrstuvwxyzabcdefghijklmn', 'abcd****klmn' ],
			'multibyte'      => [ 'я1234567я', 'я****я' ],
			'multibyte 8'    => [ 'абвгдежз', '****' ],
			'emoji 16'       => [ str_repeat( '😀', 16 ), '😀😀****😀😀' ],
			'empty'          => [ '', '****' ],
		];
	}
}
