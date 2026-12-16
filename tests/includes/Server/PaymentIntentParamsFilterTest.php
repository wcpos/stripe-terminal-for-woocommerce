<?php
namespace WCPOS\WooCommercePOS\StripeTerminal\Tests\Server;

use Brain\Monkey\Functions;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Stripe_Device_Provider;
use WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService;

require_once __DIR__ . '/ServerTestCase.php';

class PaymentIntentParamsFilterTest extends ServerTestCase {
	private const HOOK = 'stwc_server_payment_intent_params';
	private $snapshots = array();
	private $touches = array();

	protected function setUp(): void {
		parent::setUp();
		$this->orders[42] = \Mockery::mock( 'WC_Order' );
		$this->orders[42]->shouldReceive( 'get_id' )->andReturn( 42 );
		$this->orders[42]->shouldReceive( 'get_order_number' )->andReturn( 'CUSTOM-42' );
		$this->orders[42]->shouldReceive( 'get_currency' )->andReturn( 'USD' );
	}

	private function filter( callable $callback ): void {
		Functions\when( 'has_filter' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( function ( $hook, $value, $context = null ) use ( $callback ) {
			return self::HOOK === $hook ? $callback( $value, $context ) : $value;
		} );
	}

	private function snapshot_store(): void {
		Functions\when( 'get_transient' )->alias( function ( $name ) {
			if ( 0 !== strpos( $name, 'stwc_pi_params_' ) ) {
				return 'US';
			}
			$this->touches[] = array( 'get', $name );
			return $this->snapshots[ $name ] ?? false;
		} );
		Functions\when( 'set_transient' )->alias( function ( $name, $value, $ttl ) {
			$this->touches[] = array( 'set', $name, $ttl );
			$this->snapshots[ $name ] = $value;
			return true;
		} );
		Functions\when( 'delete_transient' )->alias( function ( $name ) {
			$this->touches[] = array( 'delete', $name );
			unset( $this->snapshots[ $name ] );
			return true;
		} );
	}

	private function send( string $path = 'pos_device', ?array $response = null ): array {
		$provider = $this->provider( array(
			$response ?? $this->ok( $this->intent( array( 'client_secret' => 'pi_test_secret' ) ) ),
			$this->ok( array( 'id' => 'tmr_test' ) ),
		) );
		$service = new StripeTerminalService( 'sk_test_fake' );
		if ( 'pos_reader' === $path ) {
			$result = $provider->create_reader_action( $this->row(), 'tmr_test' );
		} elseif ( 'pos_device' === $path ) {
			$result = ( new Stripe_Device_Provider( $service ) )->create_intent( $this->row(), array( 'transport' => 'bluetooth' ) );
		} else {
			$result = $service->create_payment_intent( $this->orders[42], 1250 );
		}
		$this->assertSame( null !== $response, is_wp_error( $result ) );
		$this->assertStringEndsWith( '/payment_intents', $this->http->requests[0]['url'] );
		return $this->http->requests[0]['params'];
	}

	private function assert_added_keys( string $path ): void {
		$this->filter( function ( $params ) {
			$params['customer'] = 'cus_test';
			$params['setup_future_usage'] = 'off_session';
			$params['metadata']['plan'] = 'monthly';
			return $params;
		} );
		$params = $this->send( $path );
		$this->assertSame( 'cus_test', $params['customer'] );
		$this->assertSame( 'off_session', $params['setup_future_usage'] );
		$this->assertSame( 'monthly', $params['metadata']['plan'] );
	}

	public function test_reader_path_sends_added_keys(): void {
		$this->assert_added_keys( 'pos_reader' );
	}

	public function test_device_path_sends_added_keys(): void {
		$this->assert_added_keys( 'pos_device' );
	}

	public function test_legacy_path_sends_added_keys(): void {
		$this->assert_added_keys( 'legacy' );
	}

	public function test_protected_keys_are_restored(): void {
		$this->filter( fn( $params ) => array_merge( $params, array(
			'amount' => 1, 'currency' => 'eur', 'capture_method' => 'manual', 'allowed_payment_method_types' => array( 'card' ),
		) ) );
		$params = $this->send();
		$this->assertSame( 1250, $params['amount'] );
		$this->assertSame( 'usd', $params['currency'] );
		$this->assertSame( 'automatic', $params['capture_method'] );
		$this->assertSame( array( 'card_present' ), $params['allowed_payment_method_types'] );
	}

	public function test_legacy_path_drops_added_capture_method(): void {
		$this->filter( fn( $params ) => $params + array( 'capture_method' => 'manual' ) );
		$this->assertArrayNotHasKey( 'capture_method', $this->send( 'legacy' ) );
	}

	public function test_plugin_metadata_keys_survive(): void {
		$this->filter( function ( $params ) {
			$params['metadata'] = array( 'wcpos_payment_id' => 'wrong', 'plan' => 'monthly' );
			return $params;
		} );
		$metadata = $this->send()['metadata'];
		$this->assertSame( self::PAYMENT_ID, $metadata['wcpos_payment_id'] );
		$this->assertSame( 'bluetooth', $metadata['wcpos_transport'] );
		$this->assertSame( 'monthly', $metadata['plan'] );
	}

	public function test_non_array_return_is_ignored(): void {
		$baseline = $this->send();
		$this->filter( fn() => 'invalid' );
		$this->assertSame( $baseline, $this->send() );
	}

	public function test_idempotency_key_is_not_filterable(): void {
		$this->filter( function ( $params, $context ) {
			$this->assertArrayNotHasKey( 'idempotency_key', $params );
			$this->assertSame( self::PAYMENT_ID, $context['idempotency_key'] );
			return $params + array( 'idempotency_key' => 'replacement' );
		} );
		$this->send();
		$this->assertArrayNotHasKey( 'idempotency_key', $this->http->requests[0]['params'] );
		$this->assert_idempotency( 0, self::PAYMENT_ID );
		$this->assertNotContains( 'Idempotency-Key: replacement', $this->http->requests[0]['headers'] );
	}

	public function test_context_per_path(): void {
		$this->filter( function ( $params, $context ) use ( &$seen ) {
			$seen = $context;
			return $params;
		} );
		foreach ( array( 'pos_reader', 'pos_device', 'legacy' ) as $path ) {
			$params = $this->send( $path );
			$this->assertSame( $path, $seen['path'] );
			$this->assertSame( 42, $seen['order_id'] );
			$this->assertSame( 'pos_device' === $path ? null : $this->orders[42], $seen['order'] );
			$this->assertSame( $params['metadata'], $seen['metadata'] );
			$this->assertSame( 'legacy' === $path ? null : self::PAYMENT_ID, $seen['idempotency_key'] );
		}
	}

	public function test_replay_reuses_first_filtered_params(): void {
		$this->snapshot_store();
		$calls = 0;
		$this->filter( function ( $params ) use ( &$calls ) {
			return ++$calls === 1 ? $params : $params + array( 'customer' => 'cus_late' );
		} );
		$first = $this->send();
		$this->assert_idempotency( 0, self::PAYMENT_ID );
		$this->assertSame( $first, $this->send() );
		$this->assert_idempotency( 0, self::PAYMENT_ID );
		$this->assertSame( 1, $calls );
		$name = 'stwc_pi_params_' . md5( self::PAYMENT_ID );
		$this->assertSame( array( array( 'get', $name ), array( 'set', $name, 86400 ), array( 'get', $name ) ), $this->touches );
	}

	public function test_invalid_request_clears_snapshot(): void {
		$this->snapshot_store();
		$calls = 0;
		$this->filter( function ( $params ) use ( &$calls ) {
			return $params + array( 'customer' => 'cus_' . ++$calls );
		} );
		$this->assertSame( 'cus_1', $this->send( 'pos_device', $this->error( 'parameter_invalid_empty' ) )['customer'] );
		$this->assertContains( array( 'delete', 'stwc_pi_params_' . md5( self::PAYMENT_ID ) ), $this->touches );
		$this->assertSame( 'cus_2', $this->send()['customer'] );
	}

	public function test_no_callback_touches_no_transient(): void {
		Functions\when( 'has_filter' )->justReturn( false );
		$this->snapshot_store();
		$this->send();
		$this->assertSame( array(), $this->touches );
	}

	public function test_rate_limit_keeps_snapshot(): void {
		$this->snapshot_store();
		$calls = 0;
		$this->filter( function ( $params ) use ( &$calls ) {
			return $params + array( 'customer' => 'cus_' . ++$calls );
		} );
		$response = $this->error( 'rate_limit' );
		$response['status'] = 429;
		$this->assertSame( 'cus_1', $this->send( 'pos_device', $response )['customer'] );
		$this->assertNotContains( 'delete', array_column( $this->touches, 0 ) );
		$this->assertSame( 'cus_1', $this->send()['customer'] );
		$this->assertSame( 1, $calls );
	}

	public function test_throwing_callback_falls_back(): void {
		$this->snapshot_store();
		$baseline = $this->send();
		$calls = 0;
		$this->filter( function () use ( &$calls ) {
			++$calls;
			throw new \TypeError( 'boom' );
		} );
		$this->assertSame( $baseline, $this->send() );
		$this->assertContains( 'set', array_column( $this->touches, 0 ) );
		$this->assertSame( $baseline, $this->send() );
		$this->assertSame( 1, $calls );
	}

	public function test_payment_method_options_capture_method_removed(): void {
		$this->filter( function ( $params ) {
			$params['payment_method_options']['card_present'] = array( 'capture_method' => 'manual', 'request_extended_authorization' => true );
			return $params;
		} );
		$options = $this->send()['payment_method_options']['card_present'];
		$this->assertArrayNotHasKey( 'capture_method', $options );
		$this->assertSame( 'true', $options['request_extended_authorization'] );
	}

	public function test_reserved_metadata_keys_removed_where_unset(): void {
		$this->filter( function ( $params ) {
			$params['metadata'] += array( 'wcpos_payment_id' => 'added', 'wcpos_reader' => 'tmr_added', 'plan' => 'monthly', 'order_id' => 999 );
			return $params;
		} );
		$metadata = $this->send( 'legacy' )['metadata'];
		$this->assertArrayNotHasKey( 'wcpos_payment_id', $metadata );
		$this->assertArrayNotHasKey( 'wcpos_reader', $metadata );
		$this->assertSame( 'monthly', $metadata['plan'] );
		$this->assertSame( 42, $metadata['order_id'] );
		$metadata = $this->send( 'pos_device' )['metadata'];
		$this->assertArrayNotHasKey( 'wcpos_reader', $metadata );
		$this->assertArrayNotHasKey( 'order_id', $metadata );
	}

	public function test_connect_keys_removed(): void {
		$this->filter( fn( $params ) => $params + array(
			'transfer_data' => array( 'destination' => 'acct_test' ), 'application_fee_amount' => 50, 'on_behalf_of' => 'acct_test',
		) );
		$params = $this->send( 'pos_reader' );
		$this->assertArrayNotHasKey( 'transfer_data', $params );
		$this->assertArrayNotHasKey( 'application_fee_amount', $params );
		$this->assertArrayNotHasKey( 'on_behalf_of', $params );
	}

	public function test_snapshot_keeps_current_protected_values(): void {
		$this->snapshot_store();
		$calls = 0;
		$this->filter( function ( $params ) use ( &$calls ) {
			++$calls;
			return $params;
		} );
		$this->snapshots['stwc_pi_params_' . md5( self::PAYMENT_ID )] = array(
			'amount' => 1, 'currency' => 'eur', 'customer' => 'cus_snap',
			'metadata' => array( 'wcpos_reader' => 'tmr_old', 'plan' => 'monthly' ),
		);
		$params = $this->send( 'pos_reader' );
		$this->assertSame( 1250, $params['amount'] );
		$this->assertSame( 'usd', $params['currency'] );
		$this->assertSame( 'tmr_test', $params['metadata']['wcpos_reader'] );
		$this->assertSame( 'monthly', $params['metadata']['plan'] );
		$this->assertSame( 'cus_snap', $params['customer'] );
		$this->assertSame( 0, $calls );
	}
}
