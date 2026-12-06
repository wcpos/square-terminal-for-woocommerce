<?php
/**
 * Square OAuth (PKCE) connection handling.
 *
 * @package WCPOS\WooCommercePOS\SquareTerminal
 */

namespace WCPOS\WooCommercePOS\SquareTerminal\Services;

use RuntimeException;
use Throwable;
use WCPOS\WooCommercePOS\SquareTerminal\Logger;
use WCPOS\WooCommercePOS\SquareTerminal\Server\Square_Server_Provider;
use WCPOS\WooCommercePOS\SquareTerminal\Settings;
use WCPOS\WooCommercePOS\SquareTerminal\Vendor\Square\Exceptions\SquareApiException;
use WCPOS\WooCommercePOS\SquareTerminal\Vendor\Square\OAuth\Requests\ObtainTokenRequest;
use WCPOS\WooCommercePOS\SquareTerminal\Vendor\Square\SquareClient;

/**
 * Connects a site to Square using the PKCE authorization-code flow.
 *
 * PKCE is used so no application secret is needed to exchange the code. This
 * site performs the exchange itself and is the only holder of the resulting
 * tokens — the wcpos.com endpoint exists solely because Square permits one
 * registered redirect URL per application, and it never sees a token.
 *
 * PKCE refresh tokens are single-use and expire 90 days after issue. Rotation
 * is therefore the failure point to design around: the connection is refreshed
 * well ahead of expiry, under the connection lock, a transient failure keeps
 * the working credentials for the next attempt, and only a rotation Square
 * refuses or consumes is reported as "reconnect required".
 */
final class SquareOAuth {
	/** Option holding the current connection. */
	public const OPTION = 'sqtwc_oauth_connection';

	/** Daily WP-cron event that renews the access token as a backstop. */
	public const RENEW_EVENT = 'sqtwc_oauth_renew';

	/** Square's codes that mean the grant itself is gone (SDK ErrorCode enum; ObtainToken's own errors are not documented). */
	public const GRANT_ENDED_CODES = array( 'ACCESS_TOKEN_EXPIRED', 'ACCESS_TOKEN_REVOKED' );

	/**
	 * WCPOS Square application IDs.
	 *
	 * Public values. PKCE removes the need for an application secret, which is
	 * what makes shipping these safe — a copy of the ID alone authorizes nothing.
	 * Square issues one per environment and rejects one used against the other.
	 */
	private const DEFAULT_PRODUCTION_CLIENT_ID = 'sq0idp-zZjuiZ-mkjfI-oAN-ac7SQ';
	private const DEFAULT_SANDBOX_CLIENT_ID    = 'sandbox-sq0idb-AR_OAAuevSAxsRlg_Grk0g';

	/** Transient holding an in-flight authorization attempt. */
	private const PENDING_TRANSIENT = 'sqtwc_oauth_pending';

	/** Option rotated to invalidate every in-flight authorization attempt. */
	private const ATTEMPT_GENERATION_OPTION = 'sqtwc_oauth_attempt_generation';

	/** Reserved OrderLock ID for OAuth connection state transitions. */
	private const CONNECTION_LOCK_ID = 0;

	/** How long an authorization attempt may stay in flight, in seconds. */
	private const PENDING_TTL = 900;

	/** Refresh this many seconds before the access token expires. */
	private const REFRESH_MARGIN = 604800;

	/** After a failed renewal, requests wait 15 minutes before trying again, so an outage does not slow every till request. */
	private const RENEW_BACKOFF_TRANSIENT = 'sqtwc_oauth_renew_backoff';

	/**
	 * Square SDK client factory.
	 *
	 * @var SquareClientFactory
	 */
	private SquareClientFactory $clients;

	/** @var callable(callable):void */
	private $connection_transition;

	/**
	 * Constructor.
	 *
	 * @param SquareClientFactory|null $clients               Optional injected factory.
	 * @param callable|null            $connection_transition Optional injected connection-state transition.
	 */
	public function __construct( ?SquareClientFactory $clients = null, ?callable $connection_transition = null ) {
		$this->clients = $clients ?? new SquareClientFactory();
		$lock          = new OrderLock();

		$this->connection_transition = $connection_transition ?? static function ( callable $callback ) use ( $lock ): void {
			$lock->with_lock( self::CONNECTION_LOCK_ID, $callback );
		};
	}

	/**
	 * Return the URL of the wcpos.com endpoint that brokers the redirect.
	 *
	 * Square allows a single registered redirect URL per application, so a
	 * fixed endpoint receives the callback and forwards it to this site. It
	 * holds no secret and never receives a token.
	 */
	public static function broker_url(): string {
		/**
		 * Filter the Square connect endpoint.
		 *
		 * @param string $url Endpoint base URL.
		 */
		return (string) apply_filters( 'sqtwc_oauth_broker_url', 'https://wcpos.com/api/square' );
	}

	/**
	 * Generate a PKCE code verifier.
	 *
	 * RFC 7636 permits 43-128 unreserved characters; 64 bytes of randomness
	 * base64url-encoded sits comfortably inside that range.
	 */
	public static function create_verifier(): string {
		return self::base64url( random_bytes( 48 ) );
	}

	/**
	 * Derive the S256 code challenge for a verifier.
	 *
	 * @param string $verifier PKCE code verifier.
	 */
	public static function challenge_for( string $verifier ): string {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Whether this site currently holds an OAuth connection.
	 */
	public static function is_connected(): bool {
		$connection = self::connection();

		return '' !== (string) ( $connection['access_token'] ?? '' );
	}

	/**
	 * Return the stored connection.
	 *
	 * @return array<string,mixed>
	 */
	public static function connection(): array {
		$connection = get_option( self::OPTION, array() );

		return is_array( $connection ) ? $connection : array();
	}

	/**
	 * Whether Square ended the connection for this environment and it awaits Reconnect or Disconnect.
	 *
	 * @param string $environment Square environment.
	 */
	public static function reconnect_required( string $environment ): bool {
		$connection = self::connection();

		return ! empty( $connection['reconnect_required'] ) && ( $connection['environment'] ?? '' ) === $environment;
	}

	/** Return the last refusal while the current token is kept. */
	public static function renewal_refused(): array {
		$connection = self::connection();

		return empty( $connection['reconnect_required'] ) && is_array( $connection['renewal_refused'] ?? null ) ? $connection['renewal_refused'] : array();
	}

	/**
	 * What the till says while the connection awaits Reconnect.
	 */
	public static function expired_message(): string {
		return __( 'The Square connection has expired, so Terminal payments cannot be taken. Ask a store manager to reconnect Square.', 'square-terminal-for-woocommerce' );
	}

	/**
	 * Whether the stored access token is due for rotation.
	 */
	public static function needs_refresh(): bool {
		$connection = self::connection();
		if ( '' === (string) ( $connection['refresh_token'] ?? '' ) ) {
			return false;
		}

		$expires_at = (int) ( $connection['expires_at'] ?? 0 );

		return 0 === $expires_at || ( $expires_at - self::REFRESH_MARGIN ) <= time();
	}

	/**
	 * Begin an authorization attempt and return the URL to send the admin to.
	 *
	 * @param string $return_url Admin URL Square's response is forwarded back to.
	 * @param string $environment Square environment to authorize.
	 * @param string $collection_method Device chosen on screen, saved once connected.
	 * @return string Square authorization URL.
	 * @throws RuntimeException When the endpoint cannot supply an authorization URL.
	 */
	public function begin( string $return_url, string $environment, string $collection_method = '' ): string {
		$verifier  = self::create_verifier();
		$challenge = self::challenge_for( $verifier );

		$response = wp_remote_post(
			self::broker_url() . '/session',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'callback_url'  => $return_url,
						'code_challenge' => $challenge,
						'environment'   => $environment,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Could not reach the Square connect service.' );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$url  = is_array( $body ) ? (string) ( $body['authorize_url'] ?? '' ) : '';
		$state = is_array( $body ) ? (string) ( $body['state'] ?? '' ) : '';

		if ( '' === $url || '' === $state ) {
			throw new RuntimeException( 'The Square connect service returned no authorization URL.' );
		}

		// The verifier never leaves this site. Without it the authorization code
		// is unusable, so the forwarding endpoint cannot exchange it even though
		// the code passes through.
		set_transient(
			self::PENDING_TRANSIENT . '_' . hash( 'sha256', $state ),
			array(
				'verifier'          => $verifier,
				'state'             => $state,
				'environment'       => $environment,
				'collection_method' => $collection_method,
				'generation'        => self::current_generation(),
			),
			self::PENDING_TTL
		);

		return $url;
	}

	/**
	 * Complete an authorization attempt.
	 *
	 * @param string $code  Authorization code from Square.
	 * @param string $state State echoed back by Square.
	 * @return array{environment:string,collection_method:string} Choices carried by the attempt.
	 * @throws RuntimeException When the attempt cannot be completed.
	 */
	public function complete( string $code, string $state ): array {
		$pending = get_transient( self::PENDING_TRANSIENT . '_' . hash( 'sha256', $state ) );
		if ( ! is_array( $pending ) || '' === (string) ( $pending['verifier'] ?? '' ) ) {
			throw new RuntimeException( 'This connection attempt expired. Start again.' );
		}
		if ( (string) ( $pending['generation'] ?? '' ) !== self::current_generation() ) {
			throw new RuntimeException( 'This connection attempt expired. Start again.' );
		}

		if ( ! hash_equals( (string) $pending['state'], $state ) ) {
			throw new RuntimeException( 'The connection response did not match this site.' );
		}

		delete_transient( self::PENDING_TRANSIENT . '_' . hash( 'sha256', $state ) );

		$environment = (string) ( $pending['environment'] ?? 'production' );
		$client      = $this->clients->create( '', $environment );

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Square SDK property name.
		$response = $client->oAuth->obtainToken(
			new ObtainTokenRequest(
				array(
					'clientId'     => self::client_id( $environment ),
					'grantType'    => 'authorization_code',
					'code'         => $code,
					'codeVerifier' => (string) $pending['verifier'],
				)
			)
		);

		$transition = $this->connection_transition;
		$transition(
			function () use ( $pending, $response, $environment ): void {
				if ( (string) ( $pending['generation'] ?? '' ) !== self::current_generation() ) {
					throw new RuntimeException( 'This connection attempt expired. Start again.' );
				}
				$this->store( $response, $environment );
			}
		);

		return array(
			'environment'       => $environment,
			'collection_method' => (string) ( $pending['collection_method'] ?? '' ),
		);
	}

	/**
	 * Rotate the access token using the stored single-use refresh token.
	 *
	 * @throws RuntimeException When there is nothing to refresh, or Square returns no usable token.
	 * @throws Throwable When the request fails.
	 */
	public function refresh(): void {
		$connection    = self::connection();
		$refresh_token = (string) ( $connection['refresh_token'] ?? '' );
		if ( '' === $refresh_token ) {
			throw new RuntimeException( 'This site is not connected to Square.' );
		}

		$environment = (string) ( $connection['environment'] ?? 'production' );
		$client      = $this->clients->create( '', $environment, array( 'maxRetries' => 0 ) );

		// The stored credentials stay untouched until Square answers: a timeout,
		// a network failure or a 5xx/408/429 leaves the refresh token unspent.
		try {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Square SDK property name.
			$response = $client->oAuth->obtainToken(
				new ObtainTokenRequest(
					array(
						'clientId'     => self::client_id( $environment ),
						'grantType'    => 'refresh_token',
						'refreshToken' => $refresh_token,
					)
				)
			);
		} catch ( SquareApiException $exception ) {
			$status = $exception->getStatusCode();
			if ( $status >= 400 && $status < 500 && 408 !== $status && 429 !== $status ) {
				$code       = Square_Server_Provider::error_code( $exception );
				$expires_at = (int) ( $connection['expires_at'] ?? 0 );
				if ( in_array( $code, self::GRANT_ENDED_CODES, true ) || ( 0 !== $expires_at && $expires_at <= time() ) ) {
					$this->mark_reconnect_required( $status, $code );
				} else {
					$this->keep_after_refusal( $status, $code );
				}
			}
			throw $exception;
		}

		try {
			$this->store( $response, $environment );
		} catch ( RuntimeException $exception ) {
			// Square answered, so the single-use refresh token is spent.
			$this->mark_reconnect_required( 200 );
			throw $exception;
		}
	}

	/**
	 * Renew the access token when it is due, never throwing to the caller.
	 *
	 * Renewal runs under the connection lock and re-reads the option first: a
	 * concurrent request may have spent the single-use refresh token already.
	 */
	public function renew_if_due(): void {
		if ( ! self::needs_refresh() ) {
			return;
		}
		if ( get_transient( self::RENEW_BACKOFF_TRANSIENT ) ) {
			return;
		}

		try {
			$transition = $this->connection_transition;
			$transition(
				function (): void {
					if ( function_exists( 'wp_cache_delete' ) ) {
						wp_cache_delete( self::OPTION, 'options' );
						wp_cache_delete( 'alloptions', 'options' );
					}
					if ( self::needs_refresh() ) {
						$this->refresh();
					}
				}
			);
		} catch ( Throwable $exception ) {
			Logger::error( 'Square OAuth renewal failed', array( 'detail' => $exception->getMessage() ) );
			set_transient( self::RENEW_BACKOFF_TRANSIENT, 1, 15 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Hook the daily renewal backstop and schedule it once.
	 */
	public static function register_renewal(): void {
		add_action( self::RENEW_EVENT, array( self::class, 'renew_scheduled' ) );
		if ( ! wp_next_scheduled( self::RENEW_EVENT ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::RENEW_EVENT );
		}
	}

	/**
	 * WP-cron callback: renew the access token when it is due.
	 */
	public static function renew_scheduled(): void {
		( new self() )->renew_if_due();
	}

	/**
	 * Remove the scheduled renewal on plugin deactivation.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::RENEW_EVENT );
	}

	/**
	 * Record the refusal without discarding the current credentials.
	 *
	 * @param int    $status HTTP status of Square's answer.
	 * @param string $code   Square error code.
	 */
	private function keep_after_refusal( int $status, string $code ): void {
		$connection                    = self::connection();
		$connection['renewal_refused'] = array(
			'status' => $status,
			'code'   => $code,
		);
		update_option( self::OPTION, $connection );

		Logger::warning(
			'Square refused to renew the OAuth connection; the current token is kept',
			array(
				'status'      => $status,
				'error_code'  => $code,
				'environment' => (string) ( $connection['environment'] ?? 'production' ),
			)
		);
	}

	/**
	 * End the connection after Square refused, or consumed, the refresh token.
	 *
	 * @param int    $status HTTP status of Square's answer.
	 * @param string $code   Square error code.
	 */
	private function mark_reconnect_required( int $status, string $code = '' ): void {
		$connection                       = self::connection();
		$connection['access_token']       = '';
		$connection['refresh_token']      = '';
		$connection['reconnect_required'] = true;
		update_option( self::OPTION, $connection );

		Logger::warning(
			'Square refused to renew the OAuth connection; reconnect required',
			array(
				'status'      => $status,
				'error_code'  => $code,
				'environment' => (string) ( $connection['environment'] ?? 'production' ),
			)
		);
	}

	/**
	 * Forget the stored connection.
	 *
	 * Square's RevokeToken requires the application secret, which this site
	 * deliberately does not hold, so the local credentials are discarded and the
	 * access token is left to expire.
	 */
	public function disconnect(): void {
		$transition = $this->connection_transition;
		$transition(
			static function (): void {
				delete_option( self::OPTION );
				update_option( self::ATTEMPT_GENERATION_OPTION, self::create_verifier() );
				delete_transient( self::PENDING_TRANSIENT );
				Logger::info( 'Square OAuth connection removed' );
			}
		);
	}

	/**
	 * Return the WCPOS Square application ID.
	 *
	 * A client ID is public information; PKCE is what makes it safe to ship.
	 */
	public static function client_id( ?string $environment = null ): string {
		$environment = null === $environment ? Settings::get_environment() : $environment;

		// Every install shares one WCPOS Square application — that is the whole
		// point of the flow — so the IDs ship with the plugin. They are public
		// values; PKCE is what makes publishing them safe, and the application
		// secret is never used or stored anywhere in this plugin.
		$client_id = 'production' === $environment
			? ( defined( 'SQTWC_SQUARE_PRODUCTION_CLIENT_ID' ) ? SQTWC_SQUARE_PRODUCTION_CLIENT_ID : self::DEFAULT_PRODUCTION_CLIENT_ID )
			: ( defined( 'SQTWC_SQUARE_SANDBOX_CLIENT_ID' ) ? SQTWC_SQUARE_SANDBOX_CLIENT_ID : self::DEFAULT_SANDBOX_CLIENT_ID );

		/**
		 * Filter the WCPOS Square application ID.
		 *
		 * @param string $client_id Square application ID.
		 * @param string $environment Square environment.
		 */
		return (string) apply_filters( 'sqtwc_oauth_client_id', $client_id, $environment );
	}

	/**
	 * Persist a token response.
	 *
	 * @param object $response    Square ObtainToken response.
	 * @param string $environment Square environment.
	 * @throws RuntimeException When Square returns no usable token.
	 */
	private function store( object $response, string $environment ): void {
		$access_token = method_exists( $response, 'getAccessToken' ) ? (string) $response->getAccessToken() : '';
		if ( '' === $access_token ) {
			throw new RuntimeException( 'Square returned no access token.' );
		}

		$refresh_token = method_exists( $response, 'getRefreshToken' ) ? (string) $response->getRefreshToken() : '';
		if ( '' === $refresh_token ) {
			throw new RuntimeException( 'Square returned no refresh token.' );
		}
		$merchant_id   = method_exists( $response, 'getMerchantId' ) ? (string) $response->getMerchantId() : '';
		$expires_at    = 0;

		if ( method_exists( $response, 'getExpiresAt' ) ) {
			$parsed     = strtotime( (string) $response->getExpiresAt() );
			$expires_at = false === $parsed ? 0 : (int) $parsed;
		}

		update_option(
			self::OPTION,
			array(
				'access_token'  => $access_token,
				'refresh_token' => $refresh_token,
				'expires_at'    => $expires_at,
				'merchant_id'   => $merchant_id,
				'environment'   => $environment,
				'connected_at'  => time(),
			)
		);

		Logger::info(
			'Square OAuth connection stored',
			array(
				'environment' => $environment,
				'merchant_id' => $merchant_id,
				'expires_at'  => $expires_at,
			)
		);
	}

	/**
	 * Read the attempt generation, bypassing the request-local options cache.
	 *
	 * The generation exists so an authorization started before a disconnect
	 * cannot complete after it. A plain get_option() is served from the cache
	 * populated earlier in the same request, so a disconnect happening while the
	 * token exchange is in flight would go unseen and the connection would be
	 * recreated moments after the administrator removed it.
	 */
	private static function current_generation(): string {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::ATTEMPT_GENERATION_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}

		return (string) get_option( self::ATTEMPT_GENERATION_OPTION, '' );
	}

	/**
	 * Base64url-encode without padding.
	 *
	 * @param string $bytes Raw bytes.
	 */
	private static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
