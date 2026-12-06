<?php
namespace WCPOS\WooCommercePOS\SquareTerminal\Tests\Includes;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WCPOS\WooCommercePOS\SquareTerminal\Services\SquareClientFactory;
use WCPOS\WooCommercePOS\SquareTerminal\Services\SquareOAuth;
use WCPOS\WooCommercePOS\SquareTerminal\Settings;
use WCPOS\WooCommercePOS\SquareTerminal\Vendor\Square\Exceptions\SquareApiException;
use WCPOS\WooCommercePOS\SquareTerminal\Vendor\Square\Exceptions\SquareException;
use WCPOS\WooCommercePOS\SquareTerminal\Vendor\Square\Types\ObtainTokenResponse;

final class OAuthTestClientFactory {
	public static ?object $response = null;
	public static ?\Exception $exception = null;
	/** @var callable|null */
	public static $after_obtain_token = null;
	public static array $requests = array();
	public static array $environments = array();
	public static array $options = array();

	public function create( ?string $access_token = null, ?string $environment = null, array $options = array() ): object {
		unset( $access_token );
		self::$environments[] = $environment;
		self::$options[]      = $options;

		return (object) array( 'oAuth' => new OAuthTestApi() );
	}
}

final class OAuthTestApi {
	public function obtainToken( object $request ): object {
		OAuthTestClientFactory::$requests[] = $request;
		if ( OAuthTestClientFactory::$exception ) {
			throw OAuthTestClientFactory::$exception;
		}
		if ( is_callable( OAuthTestClientFactory::$after_obtain_token ) ) {
			call_user_func( OAuthTestClientFactory::$after_obtain_token );
		}

		return OAuthTestClientFactory::$response;
	}
}

final class SquareOAuthTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['sqtwc_options']    = array();
		$GLOBALS['sqtwc_transients'] = array();
		$GLOBALS['sqtwc_logs']       = array();
		OAuthTestClientFactory::$after_obtain_token = null;
	}

	/**
	 * Build a complete Square token response for OAuth tests.
	 *
	 * @param array<string,mixed> $overrides Values to replace in the default response.
	 */
	private function tokenResponse( array $overrides = array() ): ObtainTokenResponse {
		return new ObtainTokenResponse(
			array_merge(
				array(
					'accessToken'           => 'access-token',
					'tokenType'             => 'bearer',
					'expiresAt'             => '2030-01-02T03:04:05Z',
					'merchantId'            => 'merchant',
					'subscriptionId'        => null,
					'planId'                => null,
					'idToken'               => null,
					'refreshToken'          => 'refresh-token',
					'shortLived'            => false,
					'errors'                => null,
					'refreshTokenExpiresAt' => '2030-04-02T03:04:05Z',
				),
				$overrides
			)
		);
	}

	public function test_verifier_satisfies_the_pkce_character_and_length_rules(): void {
		$verifier = SquareOAuth::create_verifier();

		// RFC 7636: 43-128 characters from the unreserved set.
		self::assertGreaterThanOrEqual( 43, strlen( $verifier ) );
		self::assertLessThanOrEqual( 128, strlen( $verifier ) );
		self::assertMatchesRegularExpression( '/^[A-Za-z0-9\-._~]+$/', $verifier );
	}

	public function test_verifiers_are_not_predictable(): void {
		self::assertNotSame( SquareOAuth::create_verifier(), SquareOAuth::create_verifier() );
	}

	public function test_challenge_is_the_unpadded_base64url_sha256_of_the_verifier(): void {
		$verifier  = 'test-verifier-value';
		$expected  = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		$challenge = SquareOAuth::challenge_for( $verifier );

		self::assertSame( $expected, $challenge );
		self::assertStringNotContainsString( '=', $challenge );
		self::assertStringNotContainsString( '+', $challenge );
		self::assertStringNotContainsString( '/', $challenge );
	}

	public function test_challenge_is_stable_for_a_given_verifier(): void {
		$verifier = SquareOAuth::create_verifier();

		self::assertSame( SquareOAuth::challenge_for( $verifier ), SquareOAuth::challenge_for( $verifier ) );
	}

	public function test_not_connected_by_default(): void {
		self::assertFalse( SquareOAuth::is_connected() );
		self::assertSame( array(), SquareOAuth::connection() );
	}

	public function test_connected_when_an_access_token_is_stored(): void {
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array( 'access_token' => 'token' );

		self::assertTrue( SquareOAuth::is_connected() );
	}

	public function test_a_corrupt_connection_option_does_not_read_as_connected(): void {
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = 'not-an-array';

		self::assertSame( array(), SquareOAuth::connection() );
		self::assertFalse( SquareOAuth::is_connected() );
	}

	public function test_refresh_is_not_attempted_without_a_refresh_token(): void {
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array( 'access_token' => 'token' );

		self::assertFalse( SquareOAuth::needs_refresh() );
	}

	public function test_refresh_is_due_well_before_expiry(): void {
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'token',
			'refresh_token' => 'refresh',
			// Three days out, inside the one-week rotation margin.
			'expires_at'    => time() + ( 3 * DAY_IN_SECONDS ),
		);

		self::assertTrue( SquareOAuth::needs_refresh() );
	}

	public function test_refresh_is_not_due_when_the_token_is_fresh(): void {
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'token',
			'refresh_token' => 'refresh',
			'expires_at'    => time() + ( 25 * DAY_IN_SECONDS ),
		);

		self::assertFalse( SquareOAuth::needs_refresh() );
	}

	public function test_a_connection_with_no_expiry_is_treated_as_due(): void {
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'token',
			'refresh_token' => 'refresh',
			'expires_at'    => 0,
		);

		self::assertTrue( SquareOAuth::needs_refresh() );
	}

	public function test_completing_without_a_pending_attempt_is_refused(): void {
		$this->expectException( RuntimeException::class );

		( new SquareOAuth() )->complete( 'code', 'state' );
	}

	public function test_a_mismatched_state_is_refused_and_the_code_is_never_exchanged(): void {
		set_transient(
			'sqtwc_oauth_pending_' . hash( 'sha256', 'attacker-state' ),
			array(
				'verifier'    => 'verifier',
				'state'       => 'expected-state',
				'environment' => 'sandbox',
			),
			900
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The connection response did not match this site.' );

		( new SquareOAuth() )->complete( 'code', 'attacker-state' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_concurrent_attempts_preserve_the_first_callback_and_store_its_connection(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		OAuthTestClientFactory::$response = $this->tokenResponse(
			array(
				'accessToken'           => 'access-one',
				'merchantId'            => 'merchant-one',
				'refreshToken'          => 'refresh-one',
			)
		);
		$oauth                           = new SquareOAuth( new OAuthTestClientFactory() );
		$GLOBALS['sqtwc_remote_post_response'] = array(
			'body' => wp_json_encode( array( 'authorize_url' => 'https://square.test/one', 'state' => 'state-one' ) ),
		);
		$oauth->begin( 'https://store.test/callback', 'sandbox' );
		$GLOBALS['sqtwc_remote_post_response'] = array(
			'body' => wp_json_encode( array( 'authorize_url' => 'https://square.test/two', 'state' => 'state-two' ) ),
		);
		$oauth->begin( 'https://store.test/callback', 'production' );

		$oauth->complete( 'authorization-code', 'state-one' );

		$connection = SquareOAuth::connection();
		self::assertSame( 'access-one', $connection['access_token'] );
		self::assertSame( 'refresh-one', $connection['refresh_token'] );
		self::assertSame( strtotime( '2030-01-02T03:04:05Z' ), $connection['expires_at'] );
		self::assertSame( 'merchant-one', $connection['merchant_id'] );
		self::assertSame( 'sandbox', $connection['environment'] );
		self::assertFalse( get_transient( 'sqtwc_oauth_pending_' . hash( 'sha256', 'state-one' ) ) );
		self::assertIsArray( get_transient( 'sqtwc_oauth_pending_' . hash( 'sha256', 'state-two' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_disconnect_after_the_final_generation_check_prevents_persistence(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_remote_post_response'] = array(
			'body' => wp_json_encode( array( 'authorize_url' => 'https://square.test/connect', 'state' => 'pending-state' ) ),
		);
		$locked     = false;
		$queued     = null;
		$transition = static function ( callable $callback ) use ( &$locked, &$queued ): void {
			if ( $locked ) {
				$queued = $callback;

				return;
			}
			$locked = true;
			try {
				$callback();
			} finally {
				$locked = false;
			}
			if ( $queued ) {
				$callback = $queued;
				$queued   = null;
				$callback();
			}
		};
		$oauth      = new SquareOAuth( new OAuthTestClientFactory(), $transition );
		$disconnect = new SquareOAuth( null, $transition );
		$response   = $this->createMock( ObtainTokenResponse::class );
		$response->method( 'getAccessToken' )->willReturnCallback(
			static function () use ( $disconnect ): string {
				$disconnect->disconnect();

				return 'access-token';
			}
		);
		$response->method( 'getRefreshToken' )->willReturn( 'refresh-token' );
		OAuthTestClientFactory::$response = $response;
		$oauth->begin( 'https://store.test/callback', 'sandbox' );

		$oauth->complete( 'code', 'pending-state' );

		self::assertFalse( SquareOAuth::is_connected() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_disconnect_invalidates_every_pending_attempt(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		OAuthTestClientFactory::$exception = new RuntimeException( 'Token exchange was reached.' );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array( 'access_token' => 'token' );
		$GLOBALS['sqtwc_remote_post_response']          = array(
			'body' => wp_json_encode( array( 'authorize_url' => 'https://square.test/connect', 'state' => 'pending-state' ) ),
		);
		$oauth = new SquareOAuth( new OAuthTestClientFactory() );
		$oauth->begin( 'https://store.test/callback', 'sandbox' );

		$oauth->disconnect();

		self::assertFalse( SquareOAuth::is_connected() );
		$this->expectExceptionMessage( 'This connection attempt expired. Start again.' );

		$oauth->complete( 'code', 'pending-state' );
	}

	public function test_refresh_without_a_connection_is_refused(): void {
		$this->expectException( RuntimeException::class );

		( new SquareOAuth() )->refresh();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_lost_refresh_response_keeps_the_working_credentials(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		OAuthTestClientFactory::$exception = new RuntimeException( 'response lost' );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
		);

		try {
			( new SquareOAuth( new OAuthTestClientFactory() ) )->refresh();
			self::fail( 'Expected the refresh request to fail.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'response lost', $exception->getMessage() );
		}

		$connection = SquareOAuth::connection();
		self::assertSame( 'old-access', $connection['access_token'] );
		self::assertSame( 'single-use-refresh', $connection['refresh_token'] );
		self::assertArrayNotHasKey( 'reconnect_required', $connection );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_server_error_or_throttle_keeps_the_working_credentials(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		foreach ( array( 503, 408, 429 ) as $status ) {
			$connection = array(
				'access_token'  => 'old-access',
				'refresh_token' => 'single-use-refresh',
				'environment'   => 'production',
			);
			update_option( SquareOAuth::OPTION, $connection );
			OAuthTestClientFactory::$exception = new SquareApiException( 'API request failed', $status, '' );
			try {
				( new SquareOAuth() )->refresh();
				self::fail( 'Expected the refresh request to fail.' );
			} catch ( SquareApiException $exception ) {
				self::assertSame( OAuthTestClientFactory::$exception, $exception );
			}
			self::assertSame( $connection, SquareOAuth::connection() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestWith( array( 'ACCESS_TOKEN_EXPIRED' ) )]
	#[TestWith( array( 'ACCESS_TOKEN_REVOKED' ) )]
	public function test_a_refusal_from_square_requires_reconnection_and_logs_a_warning( string $code ): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
		);
		OAuthTestClientFactory::$exception = new SquareApiException( 'API request failed', 401, array( 'errors' => array( array( 'category' => 'AUTHENTICATION_ERROR', 'code' => $code ) ) ) );
		try {
			( new SquareOAuth() )->refresh();
			self::fail( 'Expected Square to refuse the refresh.' );
		} catch ( SquareApiException $exception ) {
			self::assertSame( OAuthTestClientFactory::$exception, $exception );
		}
		$connection = SquareOAuth::connection();
		self::assertSame( '', $connection['access_token'] );
		self::assertSame( '', $connection['refresh_token'] );
		self::assertTrue( $connection['reconnect_required'] );
		self::assertSame( 'production', $connection['environment'] );
		$warnings = array_values( array_filter( $GLOBALS['sqtwc_logs'], static fn( $entry ) => 'warning' === $entry[0] ) );
		self::assertCount( 1, $warnings );
		self::assertSame( 401, $warnings[0][2]['status'] );
		self::assertSame( $code, $warnings[0][2]['error_code'] );
		self::assertSame( 'production', $warnings[0][2]['environment'] );
		self::assertStringNotContainsString( 'single-use-refresh', wp_json_encode( $GLOBALS['sqtwc_logs'] ) );
		self::assertStringNotContainsString( 'old-access', wp_json_encode( $GLOBALS['sqtwc_logs'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestWith( array( 400, 'BAD_REQUEST' ) )]
	#[TestWith( array( 401, 'UNAUTHORIZED' ) )]
	#[TestWith( array( 403, 'FORBIDDEN' ) )]
	#[TestWith( array( 401, 'Unknown' ) )]
	public function test_any_other_refusal_keeps_a_working_token( int $status, string $code ): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$expires_at = time() + ( 3 * DAY_IN_SECONDS );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
			'expires_at'    => $expires_at,
		);
		$body = 'Unknown' === $code ? '' : array( 'errors' => array( array( 'category' => 'API_ERROR', 'code' => $code ) ) );
		OAuthTestClientFactory::$exception = new SquareApiException( 'API request failed', $status, $body );
		try {
			( new SquareOAuth() )->refresh();
			self::fail( 'Expected Square to refuse the refresh.' );
		} catch ( SquareApiException $exception ) {
			self::assertSame( OAuthTestClientFactory::$exception, $exception );
		}
		$connection = SquareOAuth::connection();
		$reason     = array( 'status' => $status, 'code' => $code );
		self::assertSame( 'old-access', $connection['access_token'] );
		self::assertSame( 'single-use-refresh', $connection['refresh_token'] );
		self::assertSame( $expires_at, $connection['expires_at'] );
		self::assertArrayNotHasKey( 'reconnect_required', $connection );
		self::assertSame( $reason, $connection['renewal_refused'] );
		self::assertSame( $reason, SquareOAuth::renewal_refused() );
		$warnings = array_values( array_filter( $GLOBALS['sqtwc_logs'], static fn( $entry ) => 'warning' === $entry[0] ) );
		self::assertCount( 1, $warnings );
		self::assertSame( $status, $warnings[0][2]['status'] );
		self::assertSame( $code, $warnings[0][2]['error_code'] );
		self::assertSame( 'production', $warnings[0][2]['environment'] );
		self::assertStringNotContainsString( 'old-access', wp_json_encode( $GLOBALS['sqtwc_logs'] ) );
		self::assertStringNotContainsString( 'single-use-refresh', wp_json_encode( $GLOBALS['sqtwc_logs'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_refusal_after_the_access_token_expired_requires_reconnection(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
			'expires_at'    => time() - 60,
		);
		OAuthTestClientFactory::$exception = new SquareApiException( 'API request failed', 401, '{"errors":[{"category":"AUTHENTICATION_ERROR","code":"UNAUTHORIZED"}]}' );
		( new SquareOAuth() )->renew_if_due();
		$connection = SquareOAuth::connection();
		self::assertSame( '', $connection['access_token'] );
		self::assertSame( '', $connection['refresh_token'] );
		self::assertTrue( $connection['reconnect_required'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_kept_refusal_backs_off_and_the_token_is_still_served(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
			'expires_at'    => time() + ( 3 * DAY_IN_SECONDS ),
		);
		OAuthTestClientFactory::$exception = new SquareApiException( 'API request failed', 401, '{"errors":[{"category":"AUTHENTICATION_ERROR","code":"UNAUTHORIZED"}]}' );
		Settings::reset_cache_for_tests();
		self::assertSame( 'old-access', Settings::get_access_token_for( 'production' ) );
		self::assertSame( 'old-access', Settings::get_access_token_for( 'production' ) );
		self::assertCount( 1, OAuthTestClientFactory::$requests );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_successful_renewal_clears_the_refusal_reason(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'    => 'old-access',
			'refresh_token'   => 'single-use-refresh',
			'environment'     => 'production',
			'renewal_refused' => array( 'status' => 401, 'code' => 'UNAUTHORIZED' ),
		);
		OAuthTestClientFactory::$response = $this->tokenResponse();
		( new SquareOAuth() )->refresh();
		self::assertSame( array(), SquareOAuth::renewal_refused() );
		self::assertArrayNotHasKey( 'renewal_refused', SquareOAuth::connection() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_access_token_due_for_renewal_is_renewed_before_it_is_returned(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
			'expires_at'    => time() + ( 3 * DAY_IN_SECONDS ),
		);
		Settings::reset_cache_for_tests();
		OAuthTestClientFactory::$response = $this->tokenResponse(
			array( 'accessToken' => 'rotated-access', 'refreshToken' => 'rotated-refresh' )
		);
		self::assertSame( 'rotated-access', Settings::get_access_token_for( 'production' ) );
		self::assertCount( 1, OAuthTestClientFactory::$requests );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_renewal_call_turns_sdk_retries_off(): void {
		// The refresh token is single-use: an SDK retry of a lost answer would spend it twice.
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
			'expires_at'    => time() + ( 3 * DAY_IN_SECONDS ),
		);
		Settings::reset_cache_for_tests();
		OAuthTestClientFactory::$response = $this->tokenResponse(
			array( 'accessToken' => 'rotated-access', 'refreshToken' => 'rotated-refresh' )
		);
		self::assertSame( 'rotated-access', Settings::get_access_token_for( 'production' ) );
		self::assertCount( 1, OAuthTestClientFactory::$requests );
		self::assertContains( 0, array_column( OAuthTestClientFactory::$options, 'maxRetries' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_fresh_access_token_is_returned_without_contacting_square(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'fresh-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
			'expires_at'    => time() + ( 25 * DAY_IN_SECONDS ),
		);
		Settings::reset_cache_for_tests();
		self::assertSame( 'fresh-access', Settings::get_access_token_for( 'production' ) );
		self::assertSame( array(), OAuthTestClientFactory::$requests );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_failed_renewal_never_reaches_the_caller(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
		);
		Settings::reset_cache_for_tests();
		OAuthTestClientFactory::$exception = new SquareException( 'timeout' );
		self::assertSame( 'old-access', Settings::get_access_token_for( 'production' ) );
		$errors = array_filter( $GLOBALS['sqtwc_logs'], static fn( $entry ) => 'error' === $entry[0] );
		self::assertContains( 'Square OAuth renewal failed', array_column( $errors, 1 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_failed_renewal_waits_before_trying_again(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
		);
		Settings::reset_cache_for_tests();
		OAuthTestClientFactory::$exception = new SquareException( 'timeout' );

		// While Square's OAuth endpoint is down, every token read must not wait on it again.
		self::assertSame( 'old-access', Settings::get_access_token_for( 'production' ) );
		self::assertSame( 'old-access', Settings::get_access_token_for( 'production' ) );
		self::assertCount( 1, OAuthTestClientFactory::$requests );

		unset( $GLOBALS['sqtwc_transients']['sqtwc_oauth_renew_backoff'] );
		self::assertSame( 'old-access', Settings::get_access_token_for( 'production' ) );
		self::assertCount( 2, OAuthTestClientFactory::$requests );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_renewal_finished_by_another_request_is_not_repeated(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
		);
		$transition = static function ( callable $callback ): void {
			update_option( SquareOAuth::OPTION, array(
				'access_token'  => 'rotated-access',
				'refresh_token' => 'rotated-refresh',
				'environment'   => 'production',
				'expires_at'    => time() + ( 30 * DAY_IN_SECONDS ),
			) );
			$callback();
		};
		( new SquareOAuth( new OAuthTestClientFactory(), $transition ) )->renew_if_due();
		self::assertSame( 'rotated-access', SquareOAuth::connection()['access_token'] );
		self::assertSame( array(), OAuthTestClientFactory::$requests );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_reconnect_required_persists_after_a_refusal(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'production',
		);
		OAuthTestClientFactory::$exception = new SquareApiException( 'API request failed', 401, '{"errors":[{"category":"AUTHENTICATION_ERROR","code":"ACCESS_TOKEN_REVOKED"}]}' );
		$oauth = new SquareOAuth();
		$oauth->renew_if_due();
		$oauth->renew_if_due();
		self::assertCount( 1, OAuthTestClientFactory::$requests );
		self::assertTrue( SquareOAuth::connection()['reconnect_required'] );
	}

	public function test_the_daily_renewal_is_scheduled_once_and_hooked(): void {
		$GLOBALS['sqtwc_cron_events']    = array();
		$GLOBALS['sqtwc_cron_schedules'] = array();
		$GLOBALS['sqtwc_actions']        = array();
		SquareOAuth::register_renewal();
		SquareOAuth::register_renewal();
		self::assertSame( 'daily', $GLOBALS['sqtwc_cron_schedules'][ SquareOAuth::RENEW_EVENT ] );
		self::assertArrayHasKey( SquareOAuth::RENEW_EVENT, $GLOBALS['sqtwc_cron_events'] );
		self::assertContains( array( SquareOAuth::class, 'renew_scheduled' ), $GLOBALS['sqtwc_actions'][ SquareOAuth::RENEW_EVENT ] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_refresh_rejects_a_blank_rotated_refresh_token(): void {
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		OAuthTestClientFactory::$response = $this->tokenResponse(
			array(
				'accessToken'           => 'new-access',
				'refreshToken'          => '',
				'refreshTokenExpiresAt' => null,
			)
		);
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'sandbox',
		);

		$exception = null;
		try {
			( new SquareOAuth( new OAuthTestClientFactory() ) )->refresh();
		} catch ( RuntimeException $caught ) {
			$exception = $caught;
		}

		self::assertInstanceOf( RuntimeException::class, $exception );
		self::assertSame( 'Square returned no refresh token.', $exception->getMessage() );
		self::assertTrue( SquareOAuth::connection()['reconnect_required'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_refresh_uses_the_client_id_for_the_connection_environment(): void {
		define( 'SQTWC_SQUARE_SANDBOX_CLIENT_ID', 'sandbox-client-id' );
		define( 'SQTWC_SQUARE_PRODUCTION_CLIENT_ID', 'production-client-id' );
		class_alias( OAuthTestClientFactory::class, SquareClientFactory::class );
		OAuthTestClientFactory::$response = $this->tokenResponse(
			array(
				'accessToken'           => 'rotated-access',
				'refreshToken'          => 'rotated-refresh',
			)
		);
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'old-access',
			'refresh_token' => 'single-use-refresh',
			'environment'   => 'sandbox',
		);

		( new SquareOAuth( new OAuthTestClientFactory() ) )->refresh();

		self::assertSame( 'sandbox-client-id', OAuthTestClientFactory::$requests[0]->getClientId() );
		self::assertSame( array( 'sandbox' ), OAuthTestClientFactory::$environments );
		self::assertSame( 'rotated-access', SquareOAuth::connection()['access_token'] );
		self::assertSame( 'rotated-refresh', SquareOAuth::connection()['refresh_token'] );
	}

	public function test_an_oauth_token_is_used_when_the_environment_matches(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array(
			'environment'             => 'production',
			'production_access_token' => 'manual-token',
		);
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ]         = array(
			'access_token' => 'oauth-token',
			'environment'  => 'production',
		);
		Settings::reset_cache_for_tests();

		self::assertSame( 'oauth-token', Settings::get_access_token() );
	}

	public function test_a_sandbox_connection_never_authorizes_production_requests(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array(
			'environment'             => 'production',
			'production_access_token' => 'manual-token',
		);
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ]         = array(
			'access_token' => 'sandbox-oauth-token',
			'environment'  => 'sandbox',
		);
		Settings::reset_cache_for_tests();

		self::assertSame( 'manual-token', Settings::get_access_token() );
	}

	public function test_manual_tokens_are_untouched_without_a_connection(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array(
			'environment'          => 'sandbox',
			'sandbox_access_token' => 'manual-sandbox',
		);
		Settings::reset_cache_for_tests();

		self::assertSame( 'manual-sandbox', Settings::get_access_token() );
	}
}
