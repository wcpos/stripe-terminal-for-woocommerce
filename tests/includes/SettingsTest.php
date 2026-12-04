<?php
/**
 * Tests for the Settings class.
 *
 * Verifies that API key and webhook secret retrieval respects the
 * test_mode toggle stored in WooCommerce gateway options.
 */

namespace WCPOS\WooCommercePOS\StripeTerminal\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WCPOS\WooCommercePOS\StripeTerminal\Logger;
use WCPOS\WooCommercePOS\StripeTerminal\Settings;

/**
 * @covers \WCPOS\WooCommercePOS\StripeTerminal\Settings
 */
class SettingsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -------------------------------------------------------------------
	// get_api_key
	// -------------------------------------------------------------------

	public function test_get_api_key_returns_test_key_when_test_mode_yes(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'test_mode'       => 'yes',
				'test_secret_key' => 'sk_test_abc123',
				'secret_key'      => 'sk_live_xyz789',
			)
		);

		$this->assertSame( 'sk_test_abc123', Settings::get_api_key() );
	}

	public function test_get_api_key_returns_live_key_when_test_mode_no(): void {
		Functions\when( 'get_option' )->alias(
			fn( $key ) => 'home' === $key ? 'https://store.test' : array(
				'test_mode'       => 'no',
				'test_secret_key' => 'sk_test_abc123',
				'secret_key'      => 'sk_live_xyz789',
			)
		);

		$this->assertSame( 'sk_live_xyz789', Settings::get_api_key() );
	}

	public function test_get_api_key_returns_empty_string_when_no_settings(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		$this->assertSame( '', Settings::get_api_key() );
	}

	public function test_get_api_key_returns_live_key_when_test_mode_absent(): void {
		Functions\when( 'get_option' )->alias(
			fn( $key ) => 'home' === $key ? 'https://store.test' : array(
				'secret_key' => 'sk_live_xyz789',
			)
		);

		$this->assertSame( 'sk_live_xyz789', Settings::get_api_key() );
	}

	public function test_https_site_in_live_mode_returns_the_live_key_and_is_not_refused(): void {
		$settings = array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789', 'test_secret_key' => 'sk_test_abc123' );
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'https://shop.example' : $settings );
		Functions\when( 'is_ssl' )->justReturn( false );
		$this->assertSame( 'sk_live_xyz789', Settings::get_api_key() );
		$this->assertSame( 'sk_live_xyz789', Settings::get_api_key_for_mode( 'live' ) );
		$this->assertFalse( Settings::live_mode_refused() );
		$this->assertNull( Settings::refuse_live_mode( 'x' ) );
	}

	public function test_https_site_with_an_uppercase_scheme_is_https(): void {
		$settings = array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789' );
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'HTTPS://STORE.TEST' : $settings );
		$this->assertFalse( Settings::live_mode_refused() );
		$this->assertSame( 'sk_live_xyz789', Settings::get_api_key() );
	}

	public function test_refusing_live_mode_carries_the_given_status(): void {
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://store.test' : array( 'test_mode' => 'no' ) );
		Functions\when( '__' )->returnArg();
		$this->assertSame( 502, Settings::refuse_live_mode( 'x', 502 )->get_error_data()['status'] );
	}

	public function test_http_site_in_live_mode_returns_no_key_and_never_the_test_key(): void {
		$settings = array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789', 'test_secret_key' => 'sk_test_abc123' );
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://shop.example' : $settings );
		Functions\when( 'is_ssl' )->justReturn( true );
		$this->assertSame( '', Settings::get_api_key() );
		$this->assertSame( '', Settings::get_api_key_for_mode( 'live' ) );
		$this->assertSame( 'sk_test_abc123', Settings::get_api_key_for_mode( 'test' ) );
		$this->assertTrue( Settings::live_mode_refused() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_refusing_live_mode_logs_one_warning_and_returns_the_error(): void {
		$settings = array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789', 'test_secret_key' => 'sk_test_abc123' );
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://shop.example' : $settings );
		Functions\when( 'is_ssl' )->justReturn( true );
		Functions\when( '__' )->returnArg();
		$message = 'Stripe Terminal live mode needs an HTTPS site address';
		$logger = \Mockery::mock( 'alias:WC_Logger' );
		$logger->shouldReceive( 'log' )->once()->with( 'warning', 'Stripe Terminal unit refused: ' . $message, array( 'source' => Logger::WC_LOG_FILENAME ) );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		$error = Settings::refuse_live_mode( 'unit' );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'stripe_live_mode_needs_https', $error->get_error_code() );
		$this->assertSame( $message, $error->get_error_message() );
		$this->assertSame( array( 'status' => 400 ), $error->get_error_data() );
		$this->assertSame( '', Settings::get_api_key() );
	}

	public function test_http_site_in_test_mode_returns_the_test_key_and_keeps_live_refunds_working(): void {
		$settings = array( 'test_mode' => 'yes', 'secret_key' => 'sk_live_xyz789', 'test_secret_key' => 'sk_test_abc123' );
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://shop.example' : $settings );
		Functions\when( 'is_ssl' )->justReturn( true );
		$this->assertSame( 'sk_test_abc123', Settings::get_api_key() );
		$this->assertSame( 'sk_live_xyz789', Settings::get_api_key_for_mode( 'live' ) );
		$this->assertFalse( Settings::live_mode_refused() );
	}

	public function test_site_address_without_a_string_home_is_not_https(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertFalse( Settings::site_is_https() );
	}

	// -------------------------------------------------------------------
	// get_webhook_secret
	// -------------------------------------------------------------------

	public function test_get_webhook_secret_returns_test_secret_in_test_mode(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'test_mode'           => 'yes',
				'test_webhook_secret' => 'whsec_test_secret',
				'webhook_secret'      => 'whsec_live_secret',
			)
		);

		$this->assertSame( 'whsec_test_secret', Settings::get_webhook_secret() );
	}

	public function test_get_webhook_secret_returns_live_secret_in_live_mode(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'test_mode'           => 'no',
				'test_webhook_secret' => 'whsec_test_secret',
				'webhook_secret'      => 'whsec_live_secret',
			)
		);

		$this->assertSame( 'whsec_live_secret', Settings::get_webhook_secret() );
	}

	public function test_get_webhook_secret_returns_empty_string_when_no_settings(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		$this->assertSame( '', Settings::get_webhook_secret() );
	}

	// -------------------------------------------------------------------
	// get_gateway_settings
	// -------------------------------------------------------------------

	public function test_get_gateway_settings_returns_option_array(): void {
		$expected = array(
			'test_mode'  => 'yes',
			'secret_key' => 'sk_live_xyz',
		);

		Functions\when( 'get_option' )->justReturn( $expected );

		$this->assertSame( $expected, Settings::get_gateway_settings() );
	}

	public function test_get_gateway_settings_returns_empty_array_when_missing(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		$this->assertSame( array(), Settings::get_gateway_settings() );
	}
}
