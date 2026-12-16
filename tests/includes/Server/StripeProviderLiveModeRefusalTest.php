<?php
namespace WCPOS\WooCommercePOS\StripeTerminal\Tests\Server;

use Brain\Monkey\Functions;
use WCPOS\WooCommercePOS\StripeTerminal\Logger;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Stripe_Device_Provider;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Stripe_Server_Provider;
use WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService;

require_once __DIR__ . '/ServerTestCase.php';
require_once dirname( __DIR__ ) . '/GatewayTest.php';

class StripeProviderLiveModeRefusalTest extends ServerTestCase {
	public static function entry_points(): array {
		$row = array( 'id' => self::PAYMENT_ID, 'order_id' => 42, 'amount' => '12.50', 'currency' => 'USD', 'provider_refs' => array( 'action' => 'pi_test' ) );
		return array(
			'server list_readers'          => array( Stripe_Server_Provider::class, 'list_readers', array(), 400 ),
			'server create_reader_action'  => array( Stripe_Server_Provider::class, 'create_reader_action', array( $row, 'tmr_test' ), 400 ),
			'server fetch'                 => array( Stripe_Server_Provider::class, 'fetch', array( 'pi_test' ), 502 ),
			'server cancel'                => array( Stripe_Server_Provider::class, 'cancel', array( 'pi_test' ), 502 ),
			'server capture'               => array( Stripe_Server_Provider::class, 'capture', array( 'pi_test' ), 502 ),
			'server refund'                => array( Stripe_Server_Provider::class, 'refund', array( $row, 7, '5.00' ), 400 ),
			'server fetch_refund'          => array( Stripe_Server_Provider::class, 'fetch_refund', array( $row, array( 'id' => 7, 'provider_ref' => 're_test' ) ), 502 ),
			'device bootstrap'             => array( Stripe_Device_Provider::class, 'bootstrap', array( new \WC_Payment_Gateway(), array() ), 400 ),
			'device create_intent'         => array( Stripe_Device_Provider::class, 'create_intent', array( $row, array( 'transport' => 'bluetooth' ) ), 400 ),
			'device fetch'                 => array( Stripe_Device_Provider::class, 'fetch', array( 'pi_test' ), 502 ),
			'device cancel'                => array( Stripe_Device_Provider::class, 'cancel', array( 'pi_test' ), 502 ),
			'device refund'                => array( Stripe_Device_Provider::class, 'refund', array( $row, 7, '5.00' ), 400 ),
		);
	}

	/**
	 * @dataProvider entry_points
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_entry_point_is_refused_on_an_http_live_site( string $class, string $method, array $args, int $status ): void {
		$this->options['home'] = 'http://store.test';
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['test_mode'] = 'no';
		Functions\when( 'is_ssl' )->justReturn( true );
		$logger = \Mockery::mock( 'alias:WC_Logger' );
		$logger->shouldReceive( 'log' )->once()->with( 'warning', 'Stripe Terminal ' . $this->dataName() . ' refused: Stripe Terminal live mode needs an HTTPS site address', array( 'source' => Logger::WC_LOG_FILENAME ) );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		$provider = new $class( \Mockery::mock( StripeTerminalService::class ) );
		$result = $provider->$method( ...$args );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $status, $result->get_error_data()['status'] );
		$this->assertSame( 'Stripe Terminal live mode needs an HTTPS site address', $result->get_error_message() );
		if ( Stripe_Server_Provider::class === $class ) {
			$this->assertSame( 'wcpos_provider_error', $result->get_error_code() );
			$this->assertSame( 'stripe_live_mode_needs_https', $result->get_error_data()['detail']['code'] );
		} else {
			$this->assertSame( 'stripe_live_mode_needs_https', $result->get_error_code() );
		}
	}

	public static function refund_paths(): array {
		return array(
			'server refund'       => array( Stripe_Server_Provider::class, 'refund', array( 7, '5.00' ) ),
			'server fetch_refund' => array( Stripe_Server_Provider::class, 'fetch_refund', array( array( 'id' => 7, 'provider_ref' => 're_test' ) ) ),
			'device refund'       => array( Stripe_Device_Provider::class, 'refund', array( 7, '5.00' ) ),
		);
	}

	/**
	 * @dataProvider refund_paths
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_test_mode_refund_is_not_refused_on_an_http_live_site( string $class, string $method, array $args ): void {
		$this->options['home'] = 'http://store.test';
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings'] = array( 'test_mode' => 'no', 'test_secret_key' => 'sk_test_fake' );
		$logger = \Mockery::mock( 'alias:WC_Logger' );
		$logger->shouldNotReceive( 'log' );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		$service = \Mockery::mock( 'overload:' . StripeTerminalService::class );
		$service->shouldReceive( 'refund_payment', 'retrieve_refund' )->andReturn( array( 'id' => 're_test', 'status' => 'succeeded', 'payment_intent' => 'pi_test' ) );
		$row = $this->row();
		$row['provider_refs']['stripe_mode'] = 'test';
		$result = ( new $class( $service ) )->$method( $row, ...$args );
		$this->assertNotSame( 'stripe_live_mode_needs_https', is_wp_error( $result ) ? $result->get_error_code() : null );
		if ( is_wp_error( $result ) ) {
			$this->assertNotSame( 'stripe_live_mode_needs_https', $result->get_error_data()['detail']['code'] ?? null );
		}
	}

	public function test_provider_entry_point_is_not_refused_on_an_https_live_site(): void {
		$this->options['home'] = 'https://store.test';
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['test_mode'] = 'no';
		Functions\when( 'is_ssl' )->justReturn( false );
		$order = \Mockery::mock();
		$order->shouldReceive( 'get_order_number', 'get_id' )->andReturn( 42 );
		$this->orders[42] = $order;
		$provider = $this->provider( array( $this->ok( $this->intent() ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$this->assertSame( array( 'ref' => 'pi_test', 'expires_at' => null ), $provider->create_reader_action( $this->row(), 'tmr_test' ) );
	}

	public function test_device_describe_skips_the_location_lookup_on_an_http_live_site(): void {
		$this->options['home'] = 'http://store.test';
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings'] = array( 'test_mode' => 'no', 'wcpos_location_live' => 'tml_live' );
		Functions\when( 'is_ssl' )->justReturn( true );
		$service = \Mockery::mock( StripeTerminalService::class );
		$service->shouldNotReceive( 'get_location_display_name' );
		$data = ( new Stripe_Device_Provider( $service ) )->describe( new \WC_Payment_Gateway() )['provider_data'];
		$this->assertSame( 'tml_live', $data['location_id'] );
		$this->assertNull( $data['location_name'] );
		$this->assertFalse( $data['test_mode'] );
	}
}
