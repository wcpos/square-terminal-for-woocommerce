<?php
namespace WCPOS\WooCommercePOS\SquareTerminal\Tests\Includes;

use PHPUnit\Framework\TestCase;
use WCPOS\WooCommercePOS\SquareTerminal\Gateway;
use WCPOS\WooCommercePOS\SquareTerminal\Plugin;
use WCPOS\WooCommercePOS\SquareTerminal\Services\SquareOAuth;
use WCPOS\WooCommercePOS\SquareTerminal\Services\WooCommerceSquareHints;
use WCPOS\WooCommercePOS\SquareTerminal\Settings;

final class SquareConnectUiTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['sqtwc_options']          = array();
		$GLOBALS['sqtwc_transients']       = array();
		$GLOBALS['sqtwc_redirects']        = array();
		$GLOBALS['sqtwc_remote_posts']     = array();
		$GLOBALS['sqtwc_current_user_can'] = false;
		$GLOBALS['sqtwc_nonce_valid']      = false;
		$GLOBALS['sqtwc_filter_overrides'] = array();
		unset( $GLOBALS['sqtwc_filter_overrides']['sqtwc_square_http_client'], $GLOBALS['sqtwc_remote_post_response'] );
		$_GET                              = array();
		Gateway::reset_device_memo();
		WooCommerceSquareHints::reset_cache_for_tests();
		Settings::reset_cache_for_tests();
	}

	private function gateway(): Gateway {
		return new Gateway();
	}

	/**
	 * Run a handler that ends in a redirect and return where it sent the admin.
	 *
	 * @param callable $handler Handler to invoke.
	 */
	private function capture_redirect( callable $handler ): string {
		try {
			$handler();
		} catch ( \SQTWC_Redirect $redirect ) {
			return $redirect->getMessage();
		}

		self::fail( 'Expected the handler to redirect.' );
	}

	public function test_the_wcpos_application_ids_ship_with_the_plugin(): void {
		// Every install shares one WCPOS Square application, so the IDs ship
		// rather than being configured per site. PKCE is what makes publishing
		// them safe — the ID alone authorizes nothing.
		self::assertStringStartsWith( 'sq0idp-', SquareOAuth::client_id( 'production' ) );
		self::assertStringStartsWith( 'sandbox-sq0idb-', SquareOAuth::client_id( 'sandbox' ) );
	}

	public function test_connection_row_can_still_be_disabled_by_filter(): void {
		$GLOBALS['sqtwc_filter_overrides']['sqtwc_oauth_client_id'] = '';

		// The escape hatch matters for a site running its own Square application.
		self::assertSame( '', $this->gateway()->generate_square_connection_html( 'square_connection', array( 'title' => 'Square connection' ) ) );
	}

	public function test_connect_button_is_offered_once_an_application_is_configured(): void {
		$GLOBALS['sqtwc_filter_overrides']['sqtwc_oauth_client_id'] = 'sq0idp-test';

		$html = $this->gateway()->generate_square_connection_html( 'square_connection', array( 'title' => 'Square connection' ) );

		self::assertStringContainsString( 'Connect to Square', $html );
		self::assertStringContainsString( 'sqtwc_square_connect', $html );
		self::assertStringNotContainsString( 'Disconnect', $html );
	}

	public function test_connected_state_reports_environment_and_merchant(): void {
		$GLOBALS['sqtwc_filter_overrides']['sqtwc_oauth_client_id'] = 'sq0idp-test';
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token' => 'token',
			'environment'  => 'production',
			'merchant_id'  => 'MERCHANT123',
		);

		$html = $this->gateway()->generate_square_connection_html( 'square_connection', array( 'title' => 'Square connection' ) );

		self::assertStringContainsString( 'Connected to Square', $html );
		self::assertStringContainsString( 'MERCHANT123', $html );
		self::assertStringContainsString( 'sqtwc_square_disconnect', $html );
		self::assertStringNotContainsString( 'Connect to Square', $html );
	}

	public function test_the_access_token_is_never_rendered_into_the_settings_screen(): void {
		$GLOBALS['sqtwc_filter_overrides']['sqtwc_oauth_client_id'] = 'sq0idp-test';
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'  => 'EAAA-super-secret',
			'refresh_token' => 'refresh-super-secret',
			'environment'   => 'production',
			'expires_at'    => time() + ( 30 * DAY_IN_SECONDS ),
			'merchant_id'   => 'MERCHANT123',
		);

		$html = $this->gateway()->generate_square_connection_html( 'square_connection', array( 'title' => 'Square connection' ) );

		self::assertStringNotContainsString( 'super-secret', $html );
	}

	public function test_connect_is_refused_without_the_manage_capability(): void {
		$GLOBALS['sqtwc_nonce_valid'] = true;

		$this->expectExceptionMessageMatches( '/not allowed/' );

		( new Plugin() )->handle_square_connect();
	}

	public function test_connect_is_refused_without_a_valid_nonce(): void {
		$GLOBALS['sqtwc_current_user_can'] = true;
		$GLOBALS['sqtwc_nonce_valid']      = false;

		$this->expectExceptionMessageMatches( '/not allowed/' );

		( new Plugin() )->handle_square_connect();
	}

	public function test_connect_is_inactive_at_the_server_boundary_without_an_application_id(): void {
		$GLOBALS['sqtwc_current_user_can']                          = true;
		$GLOBALS['sqtwc_nonce_valid']                               = true;
		$GLOBALS['sqtwc_filter_overrides']['sqtwc_oauth_client_id'] = '';

		$location = $this->capture_redirect( static fn() => ( new Plugin() )->handle_square_connect() );

		// A site that has deliberately cleared the application ID must not reach
		// the relay at all, rather than starting an authorization it cannot finish.
		self::assertStringContainsString( 'sqtwc_connect_failed', $location );
		self::assertSame( array(), $GLOBALS['sqtwc_remote_posts'] );
	}

	public function test_connection_result_notice_is_registered_and_allowlisted(): void {
		$GLOBALS['sqtwc_actions'] = array();
		$plugin                    = new Plugin();
		$plugin->init();

		self::assertArrayHasKey( 'admin_notices', $GLOBALS['sqtwc_actions'] );
		$_GET['sqtwc_notice'] = 'sqtwc_connected';
		ob_start();
		$GLOBALS['sqtwc_actions']['admin_notices'][0]();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'notice-success', $html );
		self::assertStringContainsString( 'Square account connected.', $html );

		$_GET['sqtwc_notice'] = '<script>alert(1)</script>';
		ob_start();
		$GLOBALS['sqtwc_actions']['admin_notices'][0]();
		self::assertSame( '', ob_get_clean() );
	}

	public function test_disconnect_clears_the_connection_and_returns_to_settings(): void {
		$GLOBALS['sqtwc_current_user_can']              = true;
		$GLOBALS['sqtwc_nonce_valid']                   = true;
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array( 'access_token' => 'token' );

		$location = $this->capture_redirect( static fn() => ( new Plugin() )->handle_square_disconnect() );

		self::assertFalse( SquareOAuth::is_connected() );
		self::assertStringContainsString( 'sqtwc_disconnected', $location );
	}

	public function test_a_declined_authorization_returns_without_exchanging_anything(): void {
		$GLOBALS['sqtwc_current_user_can'] = true;
		$GLOBALS['sqtwc_nonce_valid']      = true;
		$_GET                              = array();

		$location = $this->capture_redirect( static fn() => ( new Plugin() )->handle_square_callback() );

		self::assertStringContainsString( 'sqtwc_connect_declined', $location );
		self::assertFalse( SquareOAuth::is_connected() );
	}

	public function test_a_lapsed_connection_explains_itself_instead_of_reverting_silently(): void {
		$GLOBALS['sqtwc_filter_overrides']['sqtwc_oauth_client_id'] = 'sq0idp-test';
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ]            = array(
			'access_token'       => '',
			'refresh_token'      => '',
			'environment'        => 'production',
			'reconnect_required' => true,
		);

		$html = $this->gateway()->generate_square_connection_html( 'square_connection', array( 'title' => 'Square connection' ) );

		// A failed rotation clears the tokens, so without this the row would show
		// a bare "Connect to Square" and give no clue why the connection ended.
		self::assertStringContainsString( 'Reconnect to Square required', $html );
		self::assertStringContainsString( 'could not be renewed', $html );
		self::assertStringContainsString( 'action=sqtwc_square_disconnect', $html );
	}

	public function test_an_expired_connection_puts_a_persistent_notice_in_front_of_managers(): void {
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] = array(
			'access_token'       => '',
			'refresh_token'      => '',
			'environment'        => 'production',
			'reconnect_required' => true,
		);
		$GLOBALS['sqtwc_current_user_can'] = true;
		$GLOBALS['sqtwc_caps_checked']     = array();

		ob_start();
		( new Plugin() )->render_square_notice();
		$html = (string) ob_get_clean();

		self::assertContains( 'manage_woocommerce', $GLOBALS['sqtwc_caps_checked'] );
		self::assertSame( 'manage_woocommerce', $GLOBALS['sqtwc_caps_checked'][0] );
		// Outside the gateway settings row nothing else tells a manager the till has stopped.
		self::assertStringContainsString( 'Square connection has expired. Reconnect to take Terminal payments.', $html );
		self::assertStringContainsString( 'action=sqtwc_square_connect', $html );
		self::assertStringContainsString( 'action=sqtwc_square_disconnect', $html );
		self::assertStringNotContainsString( 'is-dismissible', $html );

		$GLOBALS['sqtwc_current_user_can'] = false;
		ob_start();
		( new Plugin() )->render_square_notice();
		self::assertStringNotContainsString( 'Square connection has expired', (string) ob_get_clean() );
	}

	public function test_the_till_says_the_connection_expired(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array( 'environment' => 'production' );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ]        = array(
			'access_token'       => '',
			'refresh_token'      => '',
			'environment'        => 'production',
			'reconnect_required' => true,
		);
		$GLOBALS['wp']                 = (object) array( 'query_vars' => array( 'order-pay' => 99 ) );
		$GLOBALS['sqtwc_orders'][99]   = new \SQTWC_Test_Order( 99 );
		Settings::reset_cache_for_tests();

		ob_start();
		$this->gateway()->payment_fields();
		$html = (string) ob_get_clean();
		unset( $GLOBALS['wp'] );

		self::assertStringContainsString( 'The Square connection has expired', $html );
		self::assertStringNotContainsString( 'id="sqtwc-payment"', $html );
	}

	public function test_there_is_no_enable_checkbox_because_the_gateway_is_pos_only(): void {
		// The POS switch (POS → Settings → Checkout) is the only switch; the checkbox that governed
		// the shop's checkout is gone with that checkout.
		self::assertArrayNotHasKey( 'enabled', $this->gateway()->form_fields );
	}

	public function test_a_failed_connect_leaves_the_saved_environment_and_device_alone(): void {
		$GLOBALS['sqtwc_current_user_can']                      = true;
		$GLOBALS['sqtwc_nonce_valid']                           = true;
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array(
			'environment'       => 'sandbox',
			'collection_method' => 'terminal',
		);
		$_GET['environment']                                    = 'production';
		$_GET['collection_method']                              = 'pos_app';
		Settings::reset_cache_for_tests();

		$location = $this->capture_redirect( static fn() => ( new Plugin() )->handle_square_connect() );

		// The relay gave no authorization URL, so the Connect failed: the store
		// must stay in the environment and on the device it was already using.
		self::assertStringContainsString( 'sqtwc_connect_failed', $location );
		self::assertSame( 'sandbox', Settings::get_environment() );
		self::assertSame( 'terminal', Settings::get_collection_method() );
		$posted = json_decode( (string) ( $GLOBALS['sqtwc_remote_posts'][0]['args']['body'] ?? '{}' ), true );
		self::assertSame( 'production', $posted['environment'] ?? null );
	}

	public function test_a_completed_connect_saves_the_environment_and_device_chosen_on_screen(): void {
		$this->begin_connect_with_square_answering(
			new \GuzzleHttp\Psr7\Response(
				200,
				array( 'Content-Type' => 'application/json' ),
				'{"access_token":"access-token","token_type":"bearer","expires_at":"2030-01-02T03:04:05Z","merchant_id":"merchant","refresh_token":"refresh-token"}'
			)
		);

		$location = $this->capture_redirect( static fn() => ( new Plugin() )->handle_square_callback() );

		self::assertStringContainsString( 'sqtwc_connected', $location );
		self::assertSame( 'production', SquareOAuth::connection()['environment'] ?? null );
		Settings::reset_cache_for_tests();
		self::assertSame( 'production', Settings::get_environment() );
		self::assertSame( 'pos_app', Settings::get_collection_method() );
	}

	public function test_a_refused_token_exchange_leaves_the_saved_environment_alone(): void {
		$this->begin_connect_with_square_answering(
			new \GuzzleHttp\Psr7\Response(
				401,
				array( 'Content-Type' => 'application/json' ),
				'{"errors":[{"category":"AUTHENTICATION_ERROR","code":"UNAUTHORIZED","detail":"refused"}]}'
			)
		);

		$location = $this->capture_redirect( static fn() => ( new Plugin() )->handle_square_callback() );

		self::assertStringContainsString( 'sqtwc_connect_failed', $location );
		Settings::reset_cache_for_tests();
		self::assertSame( 'sandbox', Settings::get_environment() );
		self::assertSame( 'terminal', Settings::get_collection_method() );
	}

	/**
	 * Start a Connect that asks for production and Square Reader from a store
	 * saved on sandbox and Terminal, then point $_GET at Square's callback.
	 *
	 * @param \GuzzleHttp\Psr7\Response $token_response Square's answer to ObtainToken.
	 */
	private function begin_connect_with_square_answering( \GuzzleHttp\Psr7\Response $token_response ): void {
		$GLOBALS['sqtwc_current_user_can']                      = true;
		$GLOBALS['sqtwc_nonce_valid']                           = true;
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array(
			'environment'       => 'sandbox',
			'collection_method' => 'terminal',
		);
		$GLOBALS['sqtwc_remote_post_response']                  = array(
			'body' => wp_json_encode( array( 'authorize_url' => 'https://square.test/connect', 'state' => 'state-one' ) ),
		);
		$square          = new QueueTransport();
		$square->queue[] = $token_response;
		$GLOBALS['sqtwc_filter_overrides']['sqtwc_square_http_client'] = $square;
		$_GET['environment']                                           = 'production';
		$_GET['collection_method']                                     = 'pos_app';
		Settings::reset_cache_for_tests();

		$location = $this->capture_redirect( static fn() => ( new Plugin() )->handle_square_connect() );

		// Nothing is saved until Square has connected.
		self::assertSame( 'https://square.test/connect', $location );
		self::assertSame( 'sandbox', Settings::get_environment() );
		self::assertSame( 'terminal', Settings::get_collection_method() );

		$_GET = array(
			'code'  => 'auth-code',
			'state' => 'state-one',
		);
	}

	public function test_an_unrecognised_collection_method_is_never_carried_to_square(): void {
		$GLOBALS['sqtwc_current_user_can']                      = true;
		$GLOBALS['sqtwc_nonce_valid']                           = true;
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array( 'collection_method' => 'pos_app' );
		$GLOBALS['sqtwc_remote_post_response']                  = array(
			'body' => wp_json_encode( array( 'authorize_url' => 'https://square.test/connect', 'state' => 'state-one' ) ),
		);
		$_GET['collection_method']                              = 'both-please';
		Settings::reset_cache_for_tests();

		$location = $this->capture_redirect( static fn() => ( new Plugin() )->handle_square_connect() );

		self::assertSame( 'https://square.test/connect', $location );
		self::assertSame( 'pos_app', Settings::get_collection_method() );
		// SquareOAuth::PENDING_TRANSIENT is private, so its literal value is used here.
		$pending = $GLOBALS['sqtwc_transients'][ 'sqtwc_oauth_pending_' . hash( 'sha256', 'state-one' ) ]['value'] ?? null;
		self::assertSame( '', $pending['collection_method'] ?? null );
	}

	public function test_an_unrecognised_environment_is_never_sent_to_square(): void {
		$GLOBALS['sqtwc_current_user_can']                      = true;
		$GLOBALS['sqtwc_nonce_valid']                           = true;
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array( 'environment' => 'sandbox' );
		$_GET['environment']                                    = 'staging';
		Settings::reset_cache_for_tests();

		$this->capture_redirect( static fn() => ( new Plugin() )->handle_square_connect() );

		self::assertSame( 'sandbox', Settings::get_environment() );
		$posted = json_decode( (string) ( $GLOBALS['sqtwc_remote_posts'][0]['args']['body'] ?? '{}' ), true );
		self::assertSame( 'sandbox', $posted['environment'] ?? null );
	}

	public function test_the_connect_button_names_the_environment_it_will_use(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array( 'environment' => 'production' );
		Settings::reset_cache_for_tests();

		$html = $this->gateway()->generate_square_connection_html( 'square_connection', array( 'title' => 'Square connection' ) );

		self::assertStringContainsString( 'Connect to Square (production)', $html );
		self::assertStringContainsString( 'sqtwc-connect-link', $html );
	}

	public function test_the_callback_url_is_nonce_protected(): void {
		$url = Plugin::square_callback_url();

		self::assertStringContainsString( 'sqtwc_square_callback', $url );
		self::assertStringContainsString( '_wpnonce', $url );
	}
}
