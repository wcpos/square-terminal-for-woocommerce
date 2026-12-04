<?php
namespace WCPOS\WooCommercePOS\SquareTerminal\Tests\Includes;
use PHPUnit\Framework\TestCase; use WCPOS\WooCommercePOS\SquareTerminal\Settings;
final class SettingsTest extends TestCase { protected function setUp(): void { $GLOBALS['sqtwc_options']=array(); $GLOBALS['sqtwc_get_option_count']=array(); Settings::reset_cache_for_tests(); }
 public function test_gateway_settings_are_memoized_and_resettable(): void { $GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']=['enabled'=>'yes']; self::assertSame('yes', Settings::get_gateway_settings()['enabled']); Settings::get_gateway_settings(); self::assertSame(1,$GLOBALS['sqtwc_get_option_count']['woocommerce_sqtwc_settings']); Settings::reset_cache_for_tests(); Settings::get_gateway_settings(); self::assertSame(2,$GLOBALS['sqtwc_get_option_count']['woocommerce_sqtwc_settings']); }
 public function test_access_token_selected_by_environment(): void { $GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']=['environment'=>'sandbox','sandbox_access_token'=>'sandbox','production_access_token'=>'prod']; Settings::reset_cache_for_tests(); self::assertSame('sandbox', Settings::get_access_token()); $GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']['environment']='production'; Settings::reset_cache_for_tests(); self::assertSame('prod', Settings::get_access_token()); }
 public function test_explicit_webhook_notification_url(): void { $GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']=['webhook_notification_url'=>'https://dev-pro.wcpos.com/wp-json/sqtwc/v1/webhook']; Settings::reset_cache_for_tests(); self::assertSame('https://dev-pro.wcpos.com/wp-json/sqtwc/v1/webhook', Settings::get_webhook_notification_url()); }
 public function test_collection_method_defaults_to_terminal_and_accepts_only_pos_app(): void { self::assertSame('terminal', Settings::get_collection_method()); $GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']=['collection_method'=>'pos_app']; Settings::reset_cache_for_tests(); self::assertSame('pos_app', Settings::get_collection_method()); $GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']=['collection_method'=>'other']; Settings::reset_cache_for_tests(); self::assertSame('terminal', Settings::get_collection_method()); }
 public function test_pos_application_id_and_callback_url_accessors(): void { $GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings']=['pos_application_id'=>'sq0idp-production']; Settings::reset_cache_for_tests(); self::assertSame('sq0idp-production', Settings::get_pos_application_id()); self::assertSame('https://wcpos.local/wp-json/sqtwc/v1/pos-callback', Settings::get_pos_callback_url()); }

 public function test_an_expired_connection_never_falls_back_to_a_manual_token(): void {
	$option = \WCPOS\WooCommercePOS\SquareTerminal\Services\SquareOAuth::OPTION;
	$GLOBALS['sqtwc_options']['woocommerce_sqtwc_settings'] = array( 'environment' => 'production', 'production_access_token' => 'manual', 'sandbox_access_token' => 'manual-sandbox' );
	$GLOBALS['sqtwc_options'][ $option ] = array( 'access_token' => '', 'refresh_token' => '', 'environment' => 'production', 'reconnect_required' => true );
	Settings::reset_cache_for_tests();

	// A lapsed connection may belong to another Square account than the saved manual token.
	self::assertSame( '', Settings::get_access_token_for( 'production' ) );
	self::assertSame( 'manual-sandbox', Settings::get_access_token_for( 'sandbox' ) );

	unset( $GLOBALS['sqtwc_options'][ $option ] );
	self::assertSame( 'manual', Settings::get_access_token_for( 'production' ) );
 }
}
