<?php
namespace WCPOS\WooCommercePOS\SquareTerminal\Tests\Includes;

use PHPUnit\Framework\TestCase;
use WCPOS\WooCommercePOS\SquareTerminal\Gateway;
use WCPOS\WooCommercePOS\SquareTerminal\Services\SquareOAuth;
use WCPOS\WooCommercePOS\SquareTerminal\Settings;

/** The gateway is POS-only: never the shop's checkout, the order-pay page only for POS staff. */
final class GatewayAvailabilityTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array( 'environment' => 'sandbox', 'sandbox_access_token' => 'sb', 'location_id' => 'LOC1' );
		$GLOBALS['sqtwc_pos_settings'] = array( 'payment_gateways' => array( 'gateways' => array( 'sqtwc' => array( 'enabled' => true ) ) ) );
		unset( $GLOBALS['sqtwc_pos_request'], $GLOBALS['sqtwc_is_checkout_pay_page'], $GLOBALS['sqtwc_current_user_can'], $GLOBALS['sqtwc_is_checkout'] );
		Settings::reset_cache_for_tests();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['sqtwc_pos_request'], $GLOBALS['sqtwc_is_checkout_pay_page'], $GLOBALS['sqtwc_current_user_can'], $GLOBALS['sqtwc_pos_settings'], $GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ] );
		Settings::reset_cache_for_tests();
	}

	public function test_a_pos_request_gets_the_gateway_once_configured(): void {
		$GLOBALS['sqtwc_pos_request'] = true;
		self::assertTrue( ( new Gateway() )->is_available() );
	}

	public function test_without_free_a_pos_request_is_not_recognised_and_the_order_pay_page_still_is(): void {
		// A separate PHP process: the same bootstrap with no Free request helper defined.
		$code  = "define( 'SQTWC_TEST_WITHOUT_FREE', true );\nrequire " . var_export( dirname( __DIR__ ) . '/bootstrap.php', true ) . ";\n";
		$code .= <<<'PHP_CODE'
use WCPOS\WooCommercePOS\SquareTerminal\Gateway;
$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array( 'environment' => 'sandbox', 'sandbox_access_token' => 'sb', 'location_id' => 'LOC1' );
$GLOBALS['sqtwc_pos_settings'] = array( 'payment_gateways' => array( 'gateways' => array( 'sqtwc' => array( 'enabled' => true ) ) ) );
$GLOBALS['sqtwc_pos_request'] = true;
$pos = ( new Gateway() )->is_available();
$GLOBALS['sqtwc_is_checkout'] = true; ( new Gateway() )->enqueue_payment_assets();
$assets = in_array( 'sqtwc-payment', $GLOBALS['sqtwc_enqueued_scripts'] ?? array(), true );
$GLOBALS['sqtwc_is_checkout_pay_page'] = true; $GLOBALS['sqtwc_current_user_can'] = true;
echo json_encode( array( function_exists( 'wcpos_request' ) || function_exists( 'woocommerce_pos_request' ), $pos, $assets, ( new Gateway() )->is_available() ) );
PHP_CODE;
		exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>&1', $output, $exit );
		self::assertSame( 0, $exit, implode( "\n", $output ) );
		self::assertSame( array( false, false, false, true ), json_decode( implode( "\n", $output ), true ), 'No helper defined; a POS request alone offers neither the gateway nor the cashier assets; the order-pay page for POS staff still offers it' );
	}

	public function test_unconfigured_credentials_hide_it_everywhere(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']['location_id'] = '';
		Settings::reset_cache_for_tests();
		$GLOBALS['sqtwc_pos_request'] = true;
		self::assertFalse( ( new Gateway() )->is_available() );
	}

	public function test_the_shop_checkout_never_gets_it_and_a_saved_enabled_flag_counts_for_nothing(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']['enabled'] = 'yes';
		Settings::reset_cache_for_tests();
		$GLOBALS['sqtwc_is_checkout'] = true;
		self::assertFalse( ( new Gateway() )->is_available() );
	}

	public function test_the_order_pay_page_needs_pos_staff_and_the_pos_switch(): void {
		$GLOBALS['sqtwc_is_checkout_pay_page'] = true;
		self::assertFalse( ( new Gateway() )->is_available(), 'A shopper on the pay page' );
		$GLOBALS['sqtwc_current_user_can'] = true;
		self::assertTrue( ( new Gateway() )->is_available(), 'POS staff with the POS switch on' );
		$GLOBALS['sqtwc_pos_settings']['payment_gateways']['gateways']['sqtwc']['enabled'] = false;
		self::assertTrue( ( new Gateway() )->is_available(), 'The POS switch is read once per request' );
		Settings::reset_cache_for_tests();
		self::assertFalse( ( new Gateway() )->is_available(), 'POS switch off' );
	}

	public function test_an_expired_connection_keeps_the_method_listed_to_explain_itself(): void {
		$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array( 'environment' => 'production', 'location_id' => 'LOC1' );
		$GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ]        = array(
			'access_token'       => '',
			'refresh_token'      => '',
			'environment'        => 'production',
			'reconnect_required' => true,
		);
		Settings::reset_cache_for_tests();
		$GLOBALS['sqtwc_pos_request'] = true;

		// Hiding the method would leave the cashier with no clue why Square Terminal vanished.
		self::assertTrue( ( new Gateway() )->is_available() );

		unset( $GLOBALS['sqtwc_options'][ SquareOAuth::OPTION ]['reconnect_required'] );
		self::assertFalse( ( new Gateway() )->is_available() );
	}
}
