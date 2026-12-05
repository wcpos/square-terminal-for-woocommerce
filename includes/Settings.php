<?php
/**
 * Gateway settings accessors.
 *
 * @package WCPOS\WooCommercePOS\SquareTerminal
 */

namespace WCPOS\WooCommercePOS\SquareTerminal;

use WCPOS\WooCommercePOS\SquareTerminal\Services\SquareOAuth;

/**
 * Memoized settings wrapper.
 */
final class Settings {
	/**
	 * Cached gateway settings for the current request.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $settings = null;

	/**
	 * Whether the POS has the gateway switched on, for the current request.
	 *
	 * @var bool|null
	 */
	private static ?bool $enabled_for_pos = null;

	/**
	 * Reset the memoized settings after gateway options change.
	 */
	public static function reset_cache(): void {
		self::$settings        = null;
		self::$enabled_for_pos = null;
	}

	/**
	 * Reset settings cache for tests.
	 */
	public static function reset_cache_for_tests(): void {
		self::reset_cache();
	}

	/**
	 * Return all gateway settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function get_gateway_settings(): array {
		if ( null === self::$settings ) {
			self::$settings = (array) get_option( 'woocommerce_sqtwc_settings', array() );
		}

		return self::$settings;
	}

	/**
	 * Read one gateway setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get( string $key, $default = '' ) {
		$settings = self::get_gateway_settings();

		return $settings[ $key ] ?? $default;
	}

	/**
	 * Return active Square environment.
	 */
	public static function get_environment(): string {
		return 'production' === self::get( 'environment', 'sandbox' ) ? 'production' : 'sandbox';
	}

	/**
	 * Return the active access token for the configured environment.
	 *
	 * An OAuth connection takes precedence, but only for the environment it was
	 * authorized against — a sandbox connection must never be used to authorize
	 * production requests. Manually configured tokens continue to work exactly
	 * as before for sites that have not connected.
	 */
	public static function get_access_token(): string {
		return self::get_access_token_for( self::get_environment() );
	}

	/**
	 * Return the access token for one Square environment, whatever the current setting is.
	 *
	 * A checkout made in the sandbox is polled, cancelled and refunded with the sandbox token even
	 * after the merchant switches the gateway to production: the action's reference carries its
	 * environment, and this is how the server adapter honours it.
	 *
	 * @param string $environment Square environment.
	 */
	public static function get_access_token_for( string $environment ): string {
		$environment = 'production' === $environment ? 'production' : 'sandbox';
		$connection  = SquareOAuth::connection();

		if (
			( $connection['environment'] ?? '' ) === $environment
			&& '' !== (string) ( $connection['access_token'] ?? '' )
		) {
			// Renewal never throws; a refusal blanks the token and falls through to the manual one.
			( new SquareOAuth() )->renew_if_due();
			$connection = SquareOAuth::connection();
			if ( '' !== (string) ( $connection['access_token'] ?? '' ) ) {
				return (string) $connection['access_token'];
			}
		}

		// An expired connection must not fall back to a saved manual token (perhaps another account); only Disconnect hands over.
		if ( SquareOAuth::reconnect_required( $environment ) ) {
			return '';
		}

		if ( 'production' === $environment ) {
			return (string) self::get( 'production_access_token', '' );
		}

		return (string) self::get( 'sandbox_access_token', '' );
	}

	/**
	 * Whether the POS has the gateway switched on (POS → Settings → Checkout): the only switch.
	 */
	public static function enabled_for_pos(): bool {
		// Memoized per request: Free's reader rebuilds WooCommerce's gateway list on every read, and
		// WooCommerce asks is_available() of every gateway on the pay page.
		if ( null === self::$enabled_for_pos ) {
			// wcpos_get_settings() is the maintained helper; woocommerce_pos_get_settings() is its deprecated alias.
			$getter   = function_exists( 'wcpos_get_settings' ) ? 'wcpos_get_settings' : 'woocommerce_pos_get_settings';
			$settings = function_exists( $getter ) ? $getter( 'payment_gateways' ) : array();

			self::$enabled_for_pos = is_array( $settings ) && ! empty( $settings['gateways'][ Gateway::ID ]['enabled'] );
		}

		return self::$enabled_for_pos;
	}

	/**
	 * Return Square Location ID.
	 */
	public static function get_location_id(): string {
		return (string) self::get( 'location_id', '' );
	}

	/**
	 * Return the configured payment collection method.
	 */
	public static function get_collection_method(): string {
		return 'pos_app' === self::get( 'collection_method', 'terminal' ) ? 'pos_app' : 'terminal';
	}

	/**
	 * Whether the POS order-pay page runs through WCPOS Pro's shared panel.
	 *
	 * Square POS app carve-out (roadmap#95): with the collection method set to the Square Point
	 * of Sale app hand-off, the merchant keeps this plugin's own order-pay panel, because the
	 * app hand-off has no home in Pro's panel yet. With a paired Terminal, the shared panel takes
	 * the page and the payment becomes a ledger row, like a keypad payment.
	 */
	public static function uses_pro_panel(): bool {
		$uses = 'pos_app' !== self::get_collection_method() && function_exists( 'wcpos_pro_order_pay_panel' );

		/**
		 * Filter whether the POS order-pay page runs through WCPOS Pro's shared panel.
		 *
		 * @param bool $uses True for Pro's panel, false for this plugin's own.
		 */
		return (bool) apply_filters( 'sqtwc_uses_pro_panel', $uses );
	}

	/**
	 * Return the production Square application ID used by POS handoff.
	 */
	public static function get_pos_application_id(): string {
		return (string) self::get( 'pos_application_id', '' );
	}

	/**
	 * Return the POS app web callback route.
	 *
	 * Sites behind a proxy whose derived REST URL differs from the public
	 * HTTPS URL registered with Square can correct it via the filter.
	 */
	public static function get_pos_callback_url(): string {
		$url = function_exists( 'rest_url' ) ? (string) rest_url( 'sqtwc/v1/pos-callback' ) : '';

		return (string) apply_filters( 'sqtwc_pos_callback_url', $url );
	}

	/**
	 * Return Square API base URL for the configured environment.
	 */
	public static function get_base_url(): string {
		return self::get_base_url_for( self::get_environment() );
	}

	/**
	 * Return the Square API base URL for a specific environment.
	 *
	 * @param string $environment Square environment.
	 */
	public static function get_base_url_for( string $environment ): string {
		return 'production' === $environment ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';
	}

	/**
	 * Return webhook signature key.
	 */
	public static function get_webhook_signature_key(): string {
		return (string) self::get( 'webhook_signature_key', '' );
	}

	/**
	 * Return explicitly configured webhook notification URL.
	 */
	public static function get_webhook_notification_url(): string {
		$configured = (string) self::get( 'webhook_notification_url', '' );

		// The plugin owns this route, so it knows the URL. Asking a merchant to
		// retype it only creates a way to get it wrong — and a mismatch breaks
		// signature verification silently, because Square signs over the
		// notification URL. The stored value remains an override for sites whose
		// public URL differs from what WordPress derives.
		return '' !== $configured ? $configured : self::get_default_webhook_url();
	}

	/**
	 * Return the notification URL Square must sign for the WCPOS Pro payments base.
	 *
	 * Pro's shared webhook route, with the provider family as its query argument. Square signs
	 * over the registered notification URL, so the subscription must name exactly this URL.
	 */
	public static function get_pro_webhook_url(): string {
		return function_exists( 'rest_url' ) ? (string) add_query_arg( 'provider', 'square', rest_url( 'wcpos/v2/payments/webhook' ) ) : '';
	}

	/**
	 * The URL the settings screen shows and judges webhook health by. Under Pro's panel it is the URL
	 * Square_Server_Provider signs over, and the override serves the old panel only: a site whose
	 * public URL differs from rest_url() fails signature on Pro's route and settles by polling.
	 */
	public static function get_displayed_webhook_url(): string {
		return self::uses_pro_panel() ? self::get_pro_webhook_url() : self::get_webhook_notification_url();
	}

	/**
	 * Return the webhook route this plugin actually serves.
	 */
	public static function get_default_webhook_url(): string {
		return function_exists( 'rest_url' ) ? (string) rest_url( 'sqtwc/v1/webhook' ) : '';
	}
}
