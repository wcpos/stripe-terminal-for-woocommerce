<?php
namespace WCPOS\WooCommercePOS\StripeTerminal\Tests\Server;

use Brain\Monkey\Functions;
use WCPOS\WooCommercePOS\StripeTerminal\Logger;
use WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService;
use WCPOS\WooCommercePOS\StripeTerminal\Tests\StripeHttpClientFake;

require_once __DIR__ . '/ServerTestCase.php';

class ProcessPaymentIntentConfigTest extends ServerTestCase {
	private const DEFAULT_CONFIG = array( 'enable_customer_cancellation' => 'true' );
	private const LIMITED = array( 'enable_customer_cancellation' => 'true', 'allow_redisplay' => 'limited' );
	private const ALWAYS = array( 'enable_customer_cancellation' => 'true', 'allow_redisplay' => 'always' );

	private function saving_intent(): array {
		return $this->intent( array( 'setup_future_usage' => 'off_session' ) );
	}

	private function service( array $responses = array() ): StripeTerminalService {
		$responses[] = $this->ok( array( 'id' => 'tmr_test' ) );
		$service = new StripeTerminalService( 'sk_test_fake' );
		$service->set_stripe_client( new \Stripe\StripeClient( 'sk_test_fake' ) );
		$this->http = new StripeHttpClientFake( $responses );
		\Stripe\ApiRequestor::setHttpClient( $this->http );
		return $service;
	}

	private function register_params_filter(): void {
		Functions\when( 'has_filter' )->alias( function ( $hook ) {
			return 'stwc_server_payment_intent_params' === $hook;
		} );
	}

	private function config_filter( callable $callback ): void {
		Functions\when( 'apply_filters' )->alias( function ( $hook, $value, ...$args ) use ( $callback ) {
			return 'stwc_process_payment_intent_config' === $hook ? $callback( $value, ...$args ) : $value;
		} );
	}

	private function assert_requests( array $configs, int $retrieves = 0 ): void {
		$sent = array();
		$count = 0;
		foreach ( $this->http->requests as $request ) {
			if ( false !== strpos( $request['url'], '/v1/payment_intents/' ) ) {
				++$count;
			}
			if ( false !== strpos( $request['url'], '/v1/terminal/readers/tmr_test/process_payment_intent' ) ) {
				$sent[] = $request['params']['process_config'];
			}
		}
		$this->assertSame( $configs, $sent );
		$this->assertSame( $retrieves, $count );
	}

	public function test_non_saving_intent_sends_todays_config(): void {
		$this->register_params_filter();
		$this->service()->process_payment_intent( 'tmr_test', 'pi_test', array(), $this->intent() );
		$this->assert_requests( array( self::DEFAULT_CONFIG ) );
	}

	public function test_no_intent_and_no_params_filter_sends_todays_config_without_retrieve(): void {
		$this->service()->process_payment_intent( 'tmr_test', 'pi_test' );
		$this->assert_requests( array( self::DEFAULT_CONFIG ) );
	}

	public function test_saving_intent_sends_limited(): void {
		$this->register_params_filter();
		$this->service()->process_payment_intent( 'tmr_test', 'pi_test', array(), $this->saving_intent() );
		$this->assert_requests( array( self::LIMITED ) );
	}

	public function test_caller_allow_redisplay_is_kept(): void {
		$this->service()->process_payment_intent( 'tmr_test', 'pi_test', array( 'allow_redisplay' => 'always' ), $this->saving_intent() );
		$this->assert_requests( array( self::ALWAYS ) );
	}

	public function test_filter_applies_last_and_receives_context(): void {
		$order = \Mockery::mock( 'WC_Order' );
		$received = array();
		$this->config_filter( function ( $config, ...$context ) use ( &$received ) {
			$received[] = array( $config, $context );
			$config['allow_redisplay'] = 'always';
			return $config;
		} );
		$this->service()->process_payment_intent( 'tmr_test', 'pi_test', array(), $this->saving_intent(), $order );
		$this->assertSame( array( array(
			array( 'enable_customer_cancellation' => true, 'allow_redisplay' => 'limited' ),
			array( 'pi_test', 'tmr_test', $order ),
		) ), $received );
		$this->assert_requests( array( self::ALWAYS ) );
	}

	public function test_non_array_filter_result_falls_back(): void {
		$this->config_filter( function () {
			return false;
		} );
		$this->service()->process_payment_intent( 'tmr_test', 'pi_test', array(), $this->saving_intent() );
		$this->assert_requests( array( self::LIMITED ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_throwing_filter_falls_back(): void {
		\Mockery::mock( 'alias:WC_Logger' );
		$logger = \Mockery::mock()->shouldIgnoreMissing();
		$logger->shouldReceive( 'log' )->once()->with( 'info', 'stwc_process_payment_intent_config: callback threw TypeError: boom', array( 'source' => Logger::WC_LOG_FILENAME ) );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		$this->config_filter( function () {
			throw new \TypeError( 'boom' );
		} );
		$this->service()->process_payment_intent( 'tmr_test', 'pi_test', array(), $this->saving_intent() );
		$this->assert_requests( array( self::LIMITED ) );
	}

	public function test_missing_intent_is_retrieved_when_params_filter_registered(): void {
		$this->register_params_filter();
		$this->service( array( $this->ok( $this->saving_intent() ) ) )->process_payment_intent( 'tmr_test', 'pi_test' );
		$this->assert_requests( array( self::LIMITED ), 1 );
	}

	public function test_failed_retrieve_dispatches_without_allow_redisplay(): void {
		$this->register_params_filter();
		$this->service( array( $this->error( 'resource_missing' ) ) )->process_payment_intent( 'tmr_test', 'pi_test' );
		$this->assert_requests( array( self::DEFAULT_CONFIG ), 1 );
	}

	public function test_non_saving_moto_config_unchanged(): void {
		$this->service()->process_payment_intent( 'tmr_test', 'pi_test', array( 'moto' => true ), $this->intent() );
		$this->assert_requests( array( self::DEFAULT_CONFIG + array( 'moto' => 'true' ) ) );
	}

	public function test_busy_retry_resends_same_config(): void {
		$calls = 0;
		$this->config_filter( function ( $config ) use ( &$calls ) {
			++$calls;
			$config['allow_redisplay'] = 'always';
			return $config;
		} );
		$busy = $this->error( 'terminal_reader_busy' );
		$service = $this->service( array( $busy, $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$service->process_payment_intent( 'tmr_test', 'pi_test', array(), $this->saving_intent() );
		$this->assertSame( 1, $calls );
		$this->assert_requests( array( self::ALWAYS, self::ALWAYS ) );
	}

	public function test_reader_path_saving_intent_sends_limited(): void {
		$this->orders[42] = \Mockery::mock( 'WC_Order' );
		$this->orders[42]->shouldReceive( 'get_id' )->andReturn( 42 );
		$this->orders[42]->shouldReceive( 'get_order_number' )->andReturn( 'CUSTOM-42' );
		$provider = $this->provider( array( $this->ok( $this->saving_intent() ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$this->assertSame( array( 'ref' => 'pi_test', 'expires_at' => null ), $provider->create_reader_action( $this->row(), 'tmr_test' ) );
		$this->assert_requests( array( self::LIMITED ) );
	}
}
