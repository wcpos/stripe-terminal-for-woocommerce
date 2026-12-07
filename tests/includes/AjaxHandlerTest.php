<?php
/**
 * Tests for the AjaxHandler class.
 *
 * Focuses on input validation — verifying that missing or invalid
 * parameters are rejected with the correct error messages before
 * any Stripe service interaction occurs.
 */

namespace WCPOS\WooCommercePOS\StripeTerminal\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WCPOS\WooCommercePOS\StripeTerminal\AjaxHandler;
use WCPOS\WooCommercePOS\StripeTerminal\Logger;
use WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService;

/**
 * Sentinel thrown by the wp_send_json_error stub.
 *
 * Extends \Error instead of \Exception so the AjaxHandler's
 * catch (Exception $e) blocks do not swallow it.
 */
class JsonSuccessSentinel extends \Error {
	/**
	 * @var mixed
	 */
	public $data;

	public function __construct( $data = null ) {
		$this->data = $data;
		parent::__construct( 'wp_send_json_success' );
	}
}

class JsonErrorSentinel extends \Error {
	/**
	 * @var mixed
	 */
	public $data;

	public function __construct( $data = null ) {
		$this->data = $data;
		parent::__construct( 'wp_send_json_error' );
	}
}

/**
 * @covers \WCPOS\WooCommercePOS\StripeTerminal\AjaxHandler
 */
class AjaxHandlerTest extends TestCase {

	/**
	 * The AjaxHandler instance under test.
	 *
	 * @var AjaxHandler
	 */
	private $handler;

	/**
	 * Set up Brain\Monkey and stub WordPress functions before each test.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Stub core WordPress/WooCommerce functions used during construction
		// and inside every handler method.
		Functions\stubs(
			array(
				'add_action'          => true,
				'update_option'       => true,
				'get_option'          => function ( $key ) {
					// Handlers that initialize the service will find no API key.
					return 'home' === $key ? 'https://store.test' : array();
				},
					'absint'              => function ( $val ) {
						return abs( (int) $val );
					},
					'check_ajax_referer'  => true,
					'sanitize_text_field' => function ( $str ) {
						return $str;
					},
					'__'                  => function ( $text ) {
						return $text;
					},
					'wp_unslash'          => function ( $value ) {
						return $value;
					},
				)
			);

		// Throw a sentinel Error (not Exception) so we can capture the
		// argument and escape the handler method without the catch block
		// swallowing it.
		Functions\when( 'wp_send_json_error' )->alias(
			function ( $data = null ) {
				throw new JsonErrorSentinel( $data );
			}
		);

		// wp_send_json_success should not be reached in validation-failure
		// tests, but stub it to avoid "undefined function" noise.
		Functions\when( 'wp_send_json_success' )->justReturn( null );

		$this->handler = new AjaxHandler();
	}

	/**
	 * Tear down Brain\Monkey and reset global state after each test.
	 */
	protected function tearDown(): void {
		$_POST = array();
		\Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Helper: call a handler method and return the error data.
	 *
	 * @param string $method The AjaxHandler method to call.
	 * @return mixed The data argument passed to wp_send_json_error.
	 */
	private function call_and_capture_error( string $method, bool $add_nonce = true ) {
		if ( $add_nonce ) {
			$_POST = array_merge( array( 'nonce' => 'test_nonce' ), $_POST );
		}

		try {
			$this->handler->$method();
			$this->fail( 'Expected wp_send_json_error to be called' );
		} catch ( JsonErrorSentinel $e ) {
			return $e->data;
		}
	}

	// -------------------------------------------------------------------
	// create_payment_intent — missing parameters
	// -------------------------------------------------------------------

	public function test_check_payment_status_answers_after_the_webhook_completed_the_order(): void {
		$_POST = array( 'order_id' => 42, 'order_key' => 'wc_order_current' );
		Functions\when( 'check_ajax_referer' )->justReturn( false );
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( false );
		$order->shouldReceive( 'is_paid' )->andReturn( true );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_status' )->andReturn( 'succeeded' );
		$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_intent_id' )->andReturn( '' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( 'ch_webhook' );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		$gateways = \Mockery::mock();
		$gateways->shouldReceive( 'payment_gateways' )->andReturn( array() );
		$wc = \Mockery::mock();
		$wc->shouldReceive( 'payment_gateways' )->andReturn( $gateways );
		Functions\when( 'WC' )->justReturn( $wc );
		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data ) {
				throw new JsonSuccessSentinel( $data );
			}
		);
		try {
			( new AjaxHandler( \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class ) ) )->check_payment_status();
			$this->fail( 'Expected wp_send_json_success to be called' );
		} catch ( JsonSuccessSentinel $e ) {
			$this->assertTrue( $e->data['is_paid'] );
			$this->assertSame( 'ch_webhook', $e->data['transaction_id'] );
		}
	}

	public function test_create_payment_intent_reports_missing_nonce(): void {
		$_POST = array(
			'order_id'  => '42',
			'reader_id' => 'tmr_abc123',
		);

		$order = \Mockery::mock( 'WC_Order' );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$error = $this->call_and_capture_error( 'create_payment_intent', false );
		$this->assertSame( 'Security token missing. Please refresh or reopen the POS checkout and try again.', $error );
	}

	public function test_create_payment_intent_reports_invalid_nonce(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( false );

		$_POST = array(
			'nonce'     => 'invalid_nonce',
			'order_id'  => '42',
			'reader_id' => 'tmr_abc123',
		);

		$order = \Mockery::mock( 'WC_Order' );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$error = $this->call_and_capture_error( 'create_payment_intent' );
		$this->assertSame( 'Security token expired or invalid. Please refresh or reopen the POS checkout and try again.', $error );
	}

	public function test_create_payment_intent_rejects_missing_order_id(): void {
		$_POST = array(
			'amount'    => '1000',
			'reader_id' => 'tmr_abc123',
		);

		$error = $this->call_and_capture_error( 'create_payment_intent' );
		$this->assertSame( 'Missing order ID or reader ID', $error );
	}

	public function test_create_payment_intent_allows_missing_posted_amount(): void {
		$_POST = array(
			'nonce'     => 'test_nonce',
			'order_id'  => '42',
			'reader_id' => 'tmr_abc123',
			'order_key' => 'wc_order_current',
		);

		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		$order->shouldReceive( 'get_total' )->andReturn( '30.00' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( '' );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'set_payment_method_title' );
		$order->shouldReceive( 'update_meta_data' )->with( '_stripe_terminal_payment_intent_id', 'pi_current_total' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_stripe_terminal_moto' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->twice();

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$mock_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$mock_service->shouldReceive( 'create_payment_intent' )
			->with( $order, 3000, false )
			->once()
			->andReturn( array( 'id' => 'pi_current_total' ) );
		$mock_service->shouldReceive( 'process_payment_intent' )
			->with( 'tmr_abc123', 'pi_current_total', array(), array( 'id' => 'pi_current_total' ), $order )
			->once()
			->andReturn( array( 'action' => array( 'status' => 'in_progress' ) ) );

		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data = null ) {
				throw new JsonSuccessSentinel( $data );
			}
		);

		$handler = new AjaxHandler( $mock_service );

		try {
			$handler->create_payment_intent();
			$this->fail( 'Expected wp_send_json_success to be called' );
		} catch ( JsonSuccessSentinel $e ) {
			$this->assertSame( 'pi_current_total', $e->data['payment_intent']['id'] );
		} catch ( JsonErrorSentinel $e ) {
			$this->fail( 'Unexpected AJAX error: ' . $e->data );
		}
	}

	public function test_create_payment_intent_rejects_missing_reader_id(): void {
		$_POST = array(
			'order_id' => '42',
			'amount'   => '1000',
		);

		$error = $this->call_and_capture_error( 'create_payment_intent' );
		$this->assertSame( 'Missing order ID or reader ID', $error );
	}

	public function test_create_payment_intent_rejects_all_missing_params(): void {
		$_POST = array();

		$error = $this->call_and_capture_error( 'create_payment_intent' );
		$this->assertSame( 'Missing order ID or reader ID', $error );
	}

	// -------------------------------------------------------------------
	// create_payment_intent — invalid order
	// -------------------------------------------------------------------

	public function test_create_payment_intent_rejects_invalid_order(): void {
		$_POST = array(
			'order_id'  => '999',
			'amount'    => '1000',
			'reader_id' => 'tmr_abc123',
		);

		Functions\when( 'wc_get_order' )->justReturn( false );

		$error = $this->call_and_capture_error( 'create_payment_intent' );
		$this->assertSame( 'Order not found', $error );
	}

	public function test_create_payment_intent_uses_current_order_total_instead_of_stale_posted_amount(): void {
		$_POST = array(
			'nonce'     => 'test_nonce',
			'order_id'  => '42',
			'amount'    => '2500', // Stale amount from the first checkout attempt.
			'reader_id' => 'tmr_abc123',
			'order_key' => 'wc_order_current',
		);

		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		$order->shouldReceive( 'get_total' )->andReturn( '30.00' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( '' );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'set_payment_method_title' );
		$order->shouldReceive( 'update_meta_data' )->with( '_stripe_terminal_payment_intent_id', 'pi_current_total' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_stripe_terminal_moto' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->twice();

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$mock_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$mock_service->shouldReceive( 'create_payment_intent' )
			->with( $order, 3000, false )
			->once()
			->andReturn( array( 'id' => 'pi_current_total' ) );
		$mock_service->shouldReceive( 'process_payment_intent' )
			->with( 'tmr_abc123', 'pi_current_total', array(), array( 'id' => 'pi_current_total' ), $order )
			->once()
			->andReturn( array( 'action' => array( 'status' => 'in_progress' ) ) );

		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data = null ) {
				throw new JsonSuccessSentinel( $data );
			}
		);

		$handler = new AjaxHandler( $mock_service );

		try {
			$handler->create_payment_intent();
			$this->fail( 'Expected wp_send_json_success to be called' );
		} catch ( JsonSuccessSentinel $e ) {
			$this->assertSame( 'pi_current_total', $e->data['payment_intent']['id'] );
		} catch ( JsonErrorSentinel $e ) {
			$this->fail( 'Unexpected AJAX error: ' . $e->data );
		}
	}

	// -------------------------------------------------------------------
	// confirm_payment — missing parameters
	// -------------------------------------------------------------------

	public function test_confirm_payment_rejects_missing_payment_intent_id(): void {
		$_POST = array(
			'order_id' => '42',
		);

		$error = $this->call_and_capture_error( 'confirm_payment' );
		$this->assertSame( 'Missing payment intent ID or order ID', $error );
	}

	public function test_confirm_payment_rejects_missing_order_id(): void {
		$_POST = array(
			'payment_intent_id' => 'pi_abc123',
		);

		$error = $this->call_and_capture_error( 'confirm_payment' );
		$this->assertSame( 'Missing payment intent ID or order ID', $error );
	}

	public function test_confirm_payment_rejects_all_missing_params(): void {
		$_POST = array();

		$error = $this->call_and_capture_error( 'confirm_payment' );
		$this->assertSame( 'Missing payment intent ID or order ID', $error );
	}

	// -------------------------------------------------------------------
	// cancel_payment — missing parameters (now requires reader_id too)
	// -------------------------------------------------------------------

	public function test_cancel_payment_rejects_missing_reader_id(): void {
		$_POST = array(
			'payment_intent_id' => 'pi_abc123',
			'order_id'          => '42',
		);

		$error = $this->call_and_capture_error( 'cancel_payment' );
		$this->assertSame( 'Missing payment intent ID, order ID, or reader ID', $error );
	}

	public function test_cancel_payment_rejects_missing_payment_intent_id(): void {
		$_POST = array(
			'order_id'  => '42',
			'reader_id' => 'tmr_abc123',
		);

		$error = $this->call_and_capture_error( 'cancel_payment' );
		$this->assertSame( 'Missing payment intent ID, order ID, or reader ID', $error );
	}

	public function test_cancel_payment_rejects_missing_order_id(): void {
		$_POST = array(
			'payment_intent_id' => 'pi_abc123',
			'reader_id'         => 'tmr_abc123',
		);

		$error = $this->call_and_capture_error( 'cancel_payment' );
		$this->assertSame( 'Missing payment intent ID, order ID, or reader ID', $error );
	}

	public function test_cancel_payment_rejects_all_missing_params(): void {
		$_POST = array();

		$error = $this->call_and_capture_error( 'cancel_payment' );
		$this->assertSame( 'Missing payment intent ID, order ID, or reader ID', $error );
	}

	// -------------------------------------------------------------------
	// check_payment_status — missing parameters
	// -------------------------------------------------------------------

	public function test_check_payment_status_rejects_missing_order_id(): void {
		$_POST = array();

		$error = $this->call_and_capture_error( 'check_payment_status' );
		$this->assertSame( 'Missing order ID', $error );
	}

	// -------------------------------------------------------------------
	// simulate_payment — missing parameters
	// -------------------------------------------------------------------

	public function test_simulate_payment_rejects_missing_reader_id(): void {
		$_POST = array(
			'order_id' => '42',
		);

		$error = $this->call_and_capture_error( 'simulate_payment' );
		$this->assertSame( 'Missing reader ID', $error );
	}

	public function test_simulate_payment_rejects_missing_order_id(): void {
		$_POST = array(
			'reader_id' => 'tmr_abc123',
		);

		$error = $this->call_and_capture_error( 'simulate_payment' );
		$this->assertSame( 'Missing order ID', $error );
	}

	// -------------------------------------------------------------------
	// Service-not-initialized checks
	// -------------------------------------------------------------------

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constructing_the_handler_without_a_key_logs_nothing(): void {
		Logger::$logger    = null;
		Logger::$log_level = null;
		\Mockery::mock( 'alias:WC_Logger' );
		$wc_logger = \Mockery::mock();
		$wc_logger->shouldReceive( 'log' )->never();
		Functions\when( 'wc_get_logger' )->justReturn( $wc_logger );

		new AjaxHandler();

		$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_handler_without_a_key_logs_the_missing_key_once_and_returns_its_error(): void {
		Logger::$logger    = null;
		Logger::$log_level = null;
		\Mockery::mock( 'alias:WC_Logger' );
		$wc_logger = \Mockery::mock();
		$wc_logger->shouldReceive( 'log' )->once()->with( 'info', 'Stripe Terminal AJAX - No API key found in settings', array( 'source' => Logger::WC_LOG_FILENAME ) );
		Functions\when( 'wc_get_logger' )->justReturn( $wc_logger );

		$error = $this->call_and_capture_error( 'get_reader_status' );
		$this->assertSame( 'Stripe service not initialized - check API key configuration', $error );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_injected_service_is_used_without_reading_settings_or_logging(): void {
		Functions\expect( 'get_option' )->never();
		Logger::$logger    = null;
		Logger::$log_level = null;
		\Mockery::mock( 'alias:WC_Logger' );
		$wc_logger = \Mockery::mock();
		$wc_logger->shouldReceive( 'log' )->never();
		Functions\when( 'wc_get_logger' )->justReturn( $wc_logger );

		$mock_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$mock_service->shouldReceive( 'get_reader_status' )->once()->with( 'tmr_test_123' )
			->andReturn( array( 'id' => 'tmr_test_123', 'status' => 'online' ) );
		$handler = new AjaxHandler( $mock_service );

		$_POST = array(
			'nonce'     => 'test_nonce',
			'reader_id' => 'tmr_test_123',
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		$handler->get_reader_status();

		$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_http_live_site_handler_answers_the_refusal_and_logs_one_warning(): void {
		$settings = array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789' );
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://shop.example' : $settings );
		Functions\when( 'is_ssl' )->justReturn( true );
		Functions\expect( 'update_option' )->never();
		$logger = \Mockery::mock( 'alias:WC_Logger' );
		$message = 'Stripe Terminal live mode needs an HTTPS site address';
		$logger->shouldReceive( 'log' )->once()->with( 'warning', 'Stripe Terminal AJAX refused: ' . $message, array( 'source' => Logger::WC_LOG_FILENAME ) );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		$this->assertSame( $message, $this->call_and_capture_error( 'get_reader_status' ) );
	}

	public function test_https_live_site_builds_the_service_on_a_non_ssl_request(): void {
		$settings = array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789' );
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'https://shop.example' : $settings );
		Functions\when( 'is_ssl' )->justReturn( false );
		$init = new \ReflectionMethod( AjaxHandler::class, 'init_stripe_service' );
		if ( PHP_VERSION_ID < 80100 ) {
			$init->setAccessible( true );
		}
		$service = $init->invoke( $this->handler );
		$this->assertInstanceOf( StripeTerminalService::class, $service );
		$this->assertSame( 'sk_live_xyz789', $service->get_api_key() );
	}

	public function test_http_test_mode_builds_the_service_with_the_test_key(): void {
		$settings = array( 'test_mode' => 'yes', 'secret_key' => 'sk_live_xyz789', 'test_secret_key' => 'sk_test_abc123' );
		Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://shop.example' : $settings );
		Functions\when( 'is_ssl' )->justReturn( true );
		$init = new \ReflectionMethod( AjaxHandler::class, 'init_stripe_service' );
		if ( PHP_VERSION_ID < 80100 ) {
			$init->setAccessible( true );
		}
		$service = $init->invoke( $this->handler );
		$this->assertInstanceOf( StripeTerminalService::class, $service );
		$this->assertSame( 'sk_test_abc123', $service->get_api_key() );
	}

	public function test_get_reader_status_fails_without_service(): void {
		$error = $this->call_and_capture_error( 'get_reader_status' );
		$this->assertSame(
			'Stripe service not initialized - check API key configuration',
			$error
		);
	}

	public function test_get_reader_status_passes_reader_id_to_service(): void {
		$_POST = array(
			'nonce'     => 'test_nonce',
			'reader_id' => 'tmr_test_123',
		);
		Functions\when( 'current_user_can' )->justReturn( true );

		$mock_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$mock_service->shouldReceive( 'get_reader_status' )
			->with( 'tmr_test_123' )
			->once()
			->andReturn( array( 'id' => 'tmr_test_123', 'status' => 'online' ) );

		$handler = new AjaxHandler( $mock_service );
		$handler->get_reader_status();

		// Count Mockery expectations as PHPUnit assertions.
		$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );
	}

	/**
	 * @dataProvider invalid_reader_order_provider
	 */
	public function test_get_readers_rejects_invalid_order_context( array $request, string $expected ): void {
		$_POST = $request;
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( false );
		Functions\when( 'wc_get_order' )->justReturn( isset( $request['order_key'] ) ? $order : false );
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldNotReceive( 'get_reader_status' );
		$this->handler = new AjaxHandler( $service );

		$this->assertSame( $expected, $this->call_and_capture_error( 'get_readers', false ) );
	}

	public function test_get_readers_accepts_order_key_without_nonce(): void {
		$_POST = array( 'order_id' => 42, 'order_key' => 'wc_order_current' );
		Functions\when( 'check_ajax_referer' )->justReturn( false );
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldReceive( 'get_reader_status' )->once()->withNoArgs()->andReturn( array( 'data' => array() ) );
		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data ) {
				throw new JsonSuccessSentinel( $data );
			}
		);

		try {
			( new AjaxHandler( $service ) )->get_readers();
			$this->fail( 'Expected wp_send_json_success to be called' );
		} catch ( JsonSuccessSentinel $e ) {
			$this->assertSame( array( 'readers' => array(), 'count' => 0 ), $e->data );
		}
	}

	public function invalid_reader_order_provider(): array {
		return array(
			'missing ID' => array( array(), 'Missing order ID' ),
			'unknown order' => array( array( 'order_id' => 999 ), 'Order not found' ),
			'invalid credentials' => array( array( 'order_id' => 42, 'order_key' => 'wrong' ), 'Security token missing. Please refresh or reopen the POS checkout and try again.' ),
			'paid order' => array( array( 'order_id' => 42, 'order_key' => 'wc_order_current' ), 'Access denied - invalid order key or order does not need payment' ),
		);
	}

	public function test_validate_service_rejects_user_without_management_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldNotReceive( 'list_locations' );
		$this->handler = new AjaxHandler( $service );

		$this->assertSame( 'Access denied', $this->call_and_capture_error( 'validate_service', false ) );
	}

	public function test_validate_service_fails_without_service(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$error = $this->call_and_capture_error( 'validate_service' );
		$this->assertSame(
			'Stripe service not initialized - check API key configuration',
			$error
		);
	}

	public function test_get_readers_fails_without_service(): void {
		$_POST = array( 'order_id' => 42, 'order_key' => 'wc_order_current' );
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		$error = $this->call_and_capture_error( 'get_readers' );
		$this->assertSame(
			'Stripe service not initialized - check API key configuration',
			$error
		);
	}

	// -------------------------------------------------------------------
	// check_stripe_status — missing parameters
	// -------------------------------------------------------------------

	public function test_check_stripe_status_rejects_missing_order_id(): void {
		$_POST = array();

		$error = $this->call_and_capture_error( 'check_stripe_status' );
		$this->assertSame( 'Missing order ID', $error );
	}

	// -------------------------------------------------------------------
	// confirm_payment / cancel_payment — invalid order
	// -------------------------------------------------------------------

	public function test_confirm_payment_rejects_invalid_order(): void {
		$_POST = array(
			'payment_intent_id' => 'pi_abc123',
			'order_id'          => '999',
		);

		Functions\when( 'wc_get_order' )->justReturn( false );

		$error = $this->call_and_capture_error( 'confirm_payment' );
		$this->assertSame( 'Order not found', $error );
	}

	public function test_cancel_payment_rejects_invalid_order(): void {
		$_POST = array(
			'payment_intent_id' => 'pi_abc123',
			'order_id'          => '999',
			'reader_id'         => 'tmr_abc123',
		);

		Functions\when( 'wc_get_order' )->justReturn( false );

		$error = $this->call_and_capture_error( 'cancel_payment' );
		$this->assertSame( 'Order not found', $error );
	}

	public function test_create_payment_intent_accepts_valid_signed_payment_token_when_nonce_is_invalid(): void {
		Functions\when( 'wp_salt' )->justReturn( 'unit-test-salt' );
		Functions\when( 'check_ajax_referer' )->justReturn( false );

		$token = \WCPOS\WooCommercePOS\StripeTerminal\PaymentRequestToken::create( 42, 'wc_order_current', time() + 3600 );

		$_POST = array(
			'nonce'                 => 'invalid_nonce',
			'order_id'              => '42',
			'reader_id'             => 'tmr_abc123',
			'order_key'             => 'wc_order_current',
			'payment_token'         => $token['token'],
			'payment_token_expires' => (string) $token['expires'],
		);

		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		$order->shouldReceive( 'get_total' )->andReturn( '30.00' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( '' );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'set_payment_method_title' );
		$order->shouldReceive( 'update_meta_data' )->with( '_stripe_terminal_payment_intent_id', 'pi_token_ok' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_stripe_terminal_moto' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->twice();

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$mock_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$mock_service->shouldReceive( 'create_payment_intent' )
			->with( $order, 3000, false )
			->once()
			->andReturn( array( 'id' => 'pi_token_ok' ) );
		$mock_service->shouldReceive( 'process_payment_intent' )
			->with( 'tmr_abc123', 'pi_token_ok', array(), array( 'id' => 'pi_token_ok' ), $order )
			->once()
			->andReturn( array( 'action' => array( 'status' => 'in_progress' ) ) );

		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data = null ) {
				throw new JsonSuccessSentinel( $data );
			}
		);

		$handler = new AjaxHandler( $mock_service );

		try {
			$handler->create_payment_intent();
			$this->fail( 'Expected wp_send_json_success to be called' );
		} catch ( JsonSuccessSentinel $e ) {
			$this->assertSame( 'pi_token_ok', $e->data['payment_intent']['id'] );
		} catch ( JsonErrorSentinel $e ) {
			$this->fail( 'Unexpected AJAX error: ' . ( is_scalar( $e->data ) ? $e->data : json_encode( $e->data ) ) );
		}
	}

	public function test_create_payment_intent_accepts_order_key_without_nonce_or_logged_in_user(): void {
		Functions\when( 'check_ajax_referer' )->alias(
			function () {
				TestCase::fail( 'Order-key authenticated requests should not require a WordPress nonce.' );
			}
		);

		$_POST = array(
			'order_id'  => '42',
			'reader_id' => 'tmr_abc123',
			'order_key' => 'wc_order_current',
		);

		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		$order->shouldReceive( 'get_total' )->andReturn( '30.00' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( '' );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'set_payment_method_title' );
		$order->shouldReceive( 'update_meta_data' )->with( '_stripe_terminal_payment_intent_id', 'pi_pos_key_ok' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_stripe_terminal_moto' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->twice();

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$mock_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$mock_service->shouldReceive( 'create_payment_intent' )
			->with( $order, 3000, false )
			->once()
			->andReturn( array( 'id' => 'pi_pos_key_ok' ) );
		$mock_service->shouldReceive( 'process_payment_intent' )
			->with( 'tmr_abc123', 'pi_pos_key_ok', array(), array( 'id' => 'pi_pos_key_ok' ), $order )
			->once()
			->andReturn( array( 'action' => array( 'status' => 'in_progress' ) ) );

		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data = null ) {
				throw new JsonSuccessSentinel( $data );
			}
		);

		$handler = new AjaxHandler( $mock_service );

		try {
			$handler->create_payment_intent();
			$this->fail( 'Expected wp_send_json_success to be called' );
		} catch ( JsonSuccessSentinel $e ) {
			$this->assertSame( 'pi_pos_key_ok', $e->data['payment_intent']['id'] );
		} catch ( JsonErrorSentinel $e ) {
			$this->fail( 'Unexpected AJAX error: ' . ( is_scalar( $e->data ) ? $e->data : json_encode( $e->data ) ) );
		}
	}

	public function test_force_cancel_reader_action_refuses_to_cancel_if_reader_action_changed(): void {
		$_POST = array(
			'nonce'                      => 'test_nonce',
			'order_id'                   => '42',
			'reader_id'                  => 'tmr_abc123',
			'order_key'                  => 'wc_order_current',
			'expected_payment_intent_id' => 'pi_expected',
		);

		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$mock_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$mock_service->shouldReceive( 'get_reader' )
			->with( 'tmr_abc123' )
			->once()
			->andReturn(
				array(
					'action' => array(
						'status'                 => 'in_progress',
						'process_payment_intent' => array( 'payment_intent' => 'pi_different' ),
					),
				)
			);
		$mock_service->shouldReceive( 'cancel_reader_action' )->never();

		$handler = new AjaxHandler( $mock_service );
		$error   = null;

		try {
			$handler->force_cancel_reader_action();
			$this->fail( 'Expected wp_send_json_error to be called' );
		} catch ( JsonErrorSentinel $e ) {
			$error = $e->data;
		}

		$this->assertIsArray( $error );
		$this->assertSame( 'reader_action_changed', $error['code'] );
	}

	// -------------------------------------------------------------------
	// Order binding of posted payment intents and reader state
	// -------------------------------------------------------------------

	/**
	 * Order 42, unpaid, whose key is posted with every request below.
	 */
	private function order_key_request( array $fields ): void {
		$_POST = array_merge(
			array(
				'order_id'  => '42',
				'order_key' => 'wc_order_current',
			),
			$fields
		);
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_current' );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data = null ) {
				throw new JsonSuccessSentinel( $data );
			}
		);
	}

	/**
	 * Run a handler method and return [ 'success'|'error', data ].
	 */
	private function run_handler( AjaxHandler $handler, string $method ): array {
		try {
			$handler->$method();
		} catch ( JsonSuccessSentinel $e ) {
			return array( 'success', $e->data );
		} catch ( JsonErrorSentinel $e ) {
			return array( 'error', $e->data );
		}
		$this->fail( 'Expected a JSON response' );
	}

	private function reader_processing( string $payment_intent_id ): array {
		return array(
			'id'     => 'tmr_abc123',
			'label'  => 'Front counter',
			'status' => 'online',
			'action' => array(
				'status'                 => 'in_progress',
				'type'                   => 'process_payment_intent',
				'process_payment_intent' => array( 'payment_intent' => $payment_intent_id ),
			),
		);
	}

	public function test_cancel_payment_refuses_an_intent_that_belongs_to_another_order(): void {
		$this->order_key_request(
			array(
				'payment_intent_id' => 'pi_other_order',
				'reader_id'         => 'tmr_abc123',
			)
		);
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldReceive( 'payment_intent_belongs_to_order' )->andReturn( false );
		$service->shouldReceive( 'get_reader' )->andReturn( $this->reader_processing( 'pi_other_order' ) );
		$service->shouldReceive( 'cancel_reader_action' )->never();
		$service->shouldReceive( 'cancel_payment_intent' )->never();

		list( $outcome ) = $this->run_handler( new AjaxHandler( $service ), 'cancel_payment' );

		$this->assertSame( 'error', $outcome );
	}

	public function test_cancel_payment_leaves_a_reader_that_is_processing_another_intent(): void {
		$this->order_key_request(
			array(
				'payment_intent_id' => 'pi_this_order',
				'reader_id'         => 'tmr_abc123',
			)
		);
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldReceive( 'payment_intent_belongs_to_order' )->andReturn( true );
		$service->shouldReceive( 'get_reader' )->with( 'tmr_abc123' )->andReturn( $this->reader_processing( 'pi_other_order' ) );
		$service->shouldReceive( 'cancel_reader_action' )->never();
		$service->shouldReceive( 'cancel_payment_intent' )
			->once()
			->with( 'pi_this_order', \Mockery::any() )
			->andReturn( array( 'id' => 'pi_this_order', 'status' => 'canceled' ) );

		list( $outcome ) = $this->run_handler( new AjaxHandler( $service ), 'cancel_payment' );

		$this->assertSame( 'success', $outcome );
	}

	public function test_cancel_payment_clears_the_reader_that_is_processing_this_intent(): void {
		$this->order_key_request(
			array(
				'payment_intent_id' => 'pi_this_order',
				'reader_id'         => 'tmr_abc123',
			)
		);
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldReceive( 'payment_intent_belongs_to_order' )->andReturn( true );
		$service->shouldReceive( 'get_reader' )->with( 'tmr_abc123' )->andReturn( $this->reader_processing( 'pi_this_order' ) );
		$service->shouldReceive( 'cancel_reader_action' )->once()->with( 'tmr_abc123' )->andReturn( array( 'id' => 'tmr_abc123' ) );
		$service->shouldReceive( 'cancel_payment_intent' )
			->once()
			->with( 'pi_this_order', \Mockery::any() )
			->andReturn( array( 'id' => 'pi_this_order', 'status' => 'canceled' ) );

		list( $outcome ) = $this->run_handler( new AjaxHandler( $service ), 'cancel_payment' );

		$this->assertSame( 'success', $outcome );
	}

	public function test_confirm_payment_refuses_an_intent_that_belongs_to_another_order(): void {
		$this->order_key_request( array( 'payment_intent_id' => 'pi_other_order' ) );
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldReceive( 'payment_intent_belongs_to_order' )->andReturn( false );
		$service->shouldReceive( 'confirm_payment_intent' )->never();

		list( $outcome ) = $this->run_handler( new AjaxHandler( $service ), 'confirm_payment' );

		$this->assertSame( 'error', $outcome );
	}

	public function test_get_readers_omits_reader_actions(): void {
		$this->order_key_request( array() );
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldReceive( 'get_reader_status' )
			->once()
			->withNoArgs()
			->andReturn( array( 'data' => array( $this->reader_processing( 'pi_other_order' ) ) ) );

		list( $outcome, $data ) = $this->run_handler( new AjaxHandler( $service ), 'get_readers' );

		$this->assertSame( 'success', $outcome );
		$this->assertSame( 1, $data['count'] );
		$this->assertSame( 'tmr_abc123', $data['readers'][0]['id'] );
		$this->assertSame( 'Front counter', $data['readers'][0]['label'] );
		$this->assertSame( 'online', $data['readers'][0]['status'] );
		$this->assertArrayNotHasKey( 'action', $data['readers'][0] );
	}

	public function test_get_reader_status_for_an_order_omits_the_reader_action(): void {
		$this->order_key_request( array( 'reader_id' => 'tmr_abc123' ) );
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldReceive( 'get_reader_status' )
			->once()
			->with( 'tmr_abc123' )
			->andReturn( $this->reader_processing( 'pi_other_order' ) + array( 'last_seen_at' => 1700000000 ) );

		list( $outcome, $data ) = $this->run_handler( new AjaxHandler( $service ), 'get_reader_status' );

		$this->assertSame( 'success', $outcome );
		$this->assertSame( 1700000000, $data['last_seen_at'] );
		$this->assertArrayNotHasKey( 'action', $data );
	}

	public function test_get_reader_status_without_an_order_requires_the_management_capability(): void {
		$_POST = array(
			'nonce'     => 'test_nonce',
			'reader_id' => 'tmr_abc123',
		);
		Functions\when( 'current_user_can' )->justReturn( false );
		$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
		$service->shouldReceive( 'get_reader_status' )->never();

		list( $outcome ) = $this->run_handler( new AjaxHandler( $service ), 'get_reader_status' );

		$this->assertSame( 'error', $outcome );
	}

}
