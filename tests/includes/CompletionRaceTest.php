<?php
/**
 * Regression #129: the payment_intent.succeeded webhook and the order-pay
 * submit could each complete one order, reducing stock twice.
 *
 * Both requests load the unpaid order before either completes it, so the
 * second still holds an unpaid in-memory copy after the first has paid the
 * database row. Completion goes through WooCommerce POS Pro's host step,
 * wcpos_pro_complete_order() (stubbed in tests/stubs/wcpos-pro-server.php in
 * Pro's order: Free's order lock, a storage read, the paid check, the claim,
 * payment_complete()). These tests pin what the Stripe callers hand it and
 * how they answer each outcome.
 */

namespace {
	// Same guarded stubs as APITest and GatewayTest; whichever file loads first defines them.
	if ( ! class_exists( 'WP_REST_Controller' ) ) {
		class WP_REST_Controller {}
	}

	if ( ! class_exists( 'WP_REST_Request' ) ) {
		class WP_REST_Request {}
	}

	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		class WC_Payment_Gateway {
			public $id;
			public $method_title;
			public $method_description;
			public $title;
			public $description;
			public $supports = array( 'products' );
			public $form_fields = array();
			public $options = array();

			public function get_option( $key ) {
				return 'enable_moto' === $key ? ( $this->options['enable_moto'] ?? 'no' ) : ( $this->options[ $key ] ?? null );
			}

			public function init_settings() {}

			public function supports( $feature ) {
				return in_array( $feature, $this->supports, true );
			}
		}
	}

	if ( ! class_exists( 'WC_Abstract_Order' ) ) {
		class WC_Abstract_Order {
			public function get_order_key() {
				return 'wc_order_key';
			}

			public function get_id() {
				return 42;
			}

			public function get_meta( $key, $single = true ) {
				return '';
			}
		}
	}

	if ( ! class_exists( 'WC_Order' ) ) {
		class WC_Order extends WC_Abstract_Order {}
	}
}

namespace WCPOS\WooCommercePOS\StripeTerminal\Tests {

	use Brain\Monkey;
	use Brain\Monkey\Functions;
	use PHPUnit\Framework\TestCase;
	use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
	use WCPOS\WooCommercePOS\Payments\Contract\Ledger_Persistence_Exception;
	use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
	use WCPOS\WooCommercePOS\StripeTerminal\API;
	use WCPOS\WooCommercePOS\StripeTerminal\Gateway;

	/**
	 * One request's copy of the order row. Like WC_Data, save() writes only
	 * the fields this copy changed, so a stale copy does not undo the other
	 * request's writes, but its in-memory reads stay stale.
	 */
	class RaceOrder extends \WC_Order {
		/** @var CompletionRaceTest */
		private $db;
		private $row;
		private $changed_fields = array();
		private $changed_meta   = array();

		public function __construct( CompletionRaceTest $db, array $row ) {
			$this->db  = $db;
			$this->row = $row;
		}

		public function get_id() {
			return 42;
		}

		public function get_order_key() {
			return 'wc_order_key';
		}

		public function get_total() {
			return '10.00';
		}

		public function get_currency() {
			return 'USD';
		}

		public function get_meta( $key, $single = true ) {
			return $this->row['meta'][ $key ] ?? '';
		}

		public function get_transaction_id() {
			return $this->row['transaction_id'];
		}

		public function get_payment_method() {
			return $this->row['payment_method'];
		}

		public function get_payment_method_title() {
			return $this->row['payment_method_title'];
		}

		public function get_status() {
			return $this->row['status'];
		}

		public function is_paid() {
			return in_array( $this->row['status'], array( 'processing', 'completed' ), true );
		}

		public function needs_payment() {
			return in_array( $this->row['status'], array( 'pending', 'failed' ), true );
		}

		public function update_meta_data( $key, $value ) {
			if ( ! array_key_exists( $key, $this->row['meta'] ) || $this->row['meta'][ $key ] !== $value ) {
				$this->row['meta'][ $key ]  = $value;
				$this->changed_meta[ $key ] = true;
			}
		}

		public function delete_meta_data( $key ) {
			if ( array_key_exists( $key, $this->row['meta'] ) ) {
				unset( $this->row['meta'][ $key ] );
				$this->changed_meta[ $key ] = true;
			}
		}

		public function set_transaction_id( $id ) {
			$this->set_field( 'transaction_id', $id );
		}

		public function set_payment_method( $method ) {
			$this->set_field( 'payment_method', $method );
		}

		public function set_payment_method_title( $title ) {
			$this->set_field( 'payment_method_title', $title );
		}

		public function add_order_note( $note ) {
			$this->db->notes[] = $note;
		}

		public function save() {
			$this->db->write( $this->row, $this->changed_fields, $this->changed_meta );
			$this->changed_fields = array();
			$this->changed_meta   = array();

			return 42;
		}

		/**
		 * Stands in for WC_Order::payment_complete(): it trusts the in-memory
		 * status, and wc_maybe_reduce_stock_levels() on woocommerce_payment_complete
		 * trusts the in-memory _order_stock_reduced flag.
		 */
		public function payment_complete( $transaction_id = '' ) {
			$this->db->lock_held_during_completion[] = count( Order_Lock::$locked ) > count( Order_Lock::$released );
			if ( ! in_array( $this->row['status'], array( 'pending', 'failed', 'on-hold' ), true ) ) {
				return false;
			}
			++$this->db->payment_complete_calls;
			$this->set_field( 'status', 'processing' );
			$this->set_transaction_id( $transaction_id );
			if ( 'yes' !== $this->get_meta( '_order_stock_reduced' ) ) {
				++$this->db->stock_reductions;
				$this->update_meta_data( '_order_stock_reduced', 'yes' );
			}
			$this->save();

			return true;
		}

		private function set_field( string $field, $value ): void {
			if ( $this->row[ $field ] !== $value ) {
				$this->row[ $field ]              = $value;
				$this->changed_fields[ $field ] = true;
			}
		}
	}

	class RaceGateway extends Gateway {
		public function get_return_url( $order = null ) {
			return 'https://example.test/checkout/order-received/' . $order->get_id() . '/?key=' . $order->get_order_key();
		}
	}

	/**
	 * @covers \WCPOS\WooCommercePOS\StripeTerminal\API
	 * @covers \WCPOS\WooCommercePOS\StripeTerminal\Gateway
	 */
	class CompletionRaceTest extends TestCase {
		/** @var array|null The order's database row; null once the order is deleted. */
		public $row;
		/** @var array<string,array> Per-request order cache: request => order id => row snapshot. */
		public $cache = array();
		/** @var string The request currently running. */
		public $request = 'webhook';
		/** @var array The gateway settings get_option() answers with. */
		public $settings = array();
		public $notes                       = array();
		public $payment_complete_calls      = 0;
		public $stock_reductions            = 0;
		public $lock_held_during_completion = array();

		protected function setUp(): void {
			parent::setUp();
			Monkey\setUp();
			$this->row = array(
				'status'               => 'pending',
				'transaction_id'       => '',
				'payment_method'       => 'stripe_terminal_for_woocommerce',
				'payment_method_title' => 'Stripe Terminal',
				// The capture/status poll has already recorded the Terminal payment.
				'meta'                 => array(
					'_stripe_terminal_payment_intent_id' => 'pi_race',
					'_stripe_terminal_charge_id'         => 'ch_race',
					'_stripe_terminal_payment_status'    => 'succeeded',
				),
			);
			$GLOBALS['stwc_complete_order_calls'] = array();
			Order_Lock::$locked   = array();
			Order_Lock::$released = array();
			Order_Lock::$refuse   = array();

			$test = $this;
			// Free's storage read, which Pro's host step makes: the row, past this request's cache.
			Ledger::$storage = function ( int $id ) use ( $test ) {
				return 42 === $id && null !== $test->row ? new RaceOrder( $test, $test->row ) : false;
			};
			Functions\when( '__' )->returnArg();
			Functions\when( 'get_option' )->alias(
				function ( $name ) use ( $test ) {
					if ( 'home' === $name ) {
						return 'https://store.test';
					}
					return 'woocommerce_stripe_terminal_for_woocommerce_settings' === $name ? $test->settings : array();
				}
			);
			Functions\when( 'wc_get_order' )->alias(
				function ( $id ) use ( $test ) {
					return $test->load( (int) $id );
				}
			);
		}

		protected function tearDown(): void {
			$_POST              = array();
			Ledger::$storage    = null;
			Order_Lock::$refuse = array();
			\Mockery::close();
			Monkey\tearDown();
			parent::tearDown();
		}

		/** wc_get_order() for the current request: a cached copy wins over the row. */
		public function load( int $id ) {
			if ( 42 !== $id || null === $this->row ) {
				return false;
			}
			if ( ! isset( $this->cache[ $this->request ][ $id ] ) ) {
				$this->cache[ $this->request ][ $id ] = $this->row;
			}

			return new RaceOrder( $this, $this->cache[ $this->request ][ $id ] );
		}

		public function write( array $copy, array $fields, array $meta ): void {
			foreach ( array_keys( $fields ) as $field ) {
				$this->row[ $field ] = $copy[ $field ];
			}
			foreach ( array_keys( $meta ) as $key ) {
				if ( array_key_exists( $key, $copy['meta'] ) ) {
					$this->row['meta'][ $key ] = $copy['meta'][ $key ];
				} else {
					unset( $this->row['meta'][ $key ] );
				}
			}
		}

		public function test_webhook_then_stale_order_pay_submit_completes_once(): void {
			// The order-pay request loads the order (WooCommerce's pay action) while it is unpaid.
			$this->in_request( 'order-pay' );
			wc_get_order( 42 );

			$this->in_request( 'webhook' );
			$this->run_webhook();

			$this->in_request( 'order-pay' );
			$result = $this->run_order_pay();

			$this->assert_completed_once();
			$this->assertSame( 'success', $result['result'] );
			$this->assertSame( 'https://example.test/checkout/order-received/42/?key=wc_order_key', $result['redirect'] );
		}

		public function test_order_pay_submit_then_stale_webhook_completes_once(): void {
			// The webhook request loads the order while it is unpaid.
			$this->in_request( 'webhook' );
			wc_get_order( 42 );

			$this->in_request( 'order-pay' );
			$this->run_order_pay();

			$this->in_request( 'webhook' );
			$this->run_webhook();

			$this->assert_completed_once();
		}

		public function test_webhook_then_stale_stripe_check_completes_once(): void {
			// No charge recorded locally: process_payment() asks Stripe instead.
			unset( $this->row['meta']['_stripe_terminal_charge_id'], $this->row['meta']['_stripe_terminal_payment_status'] );
			$this->in_request( 'order-pay' );
			wc_get_order( 42 );

			$this->in_request( 'webhook' );
			$this->run_webhook();

			$this->in_request( 'order-pay' );
			$result = $this->run_order_pay( $this->succeeded_stripe_service() );

			$this->assert_completed_once();
			$this->assertSame( 'success', $result['result'] );
		}

		/**
		 * Every completion is Pro's host step, on this gateway, titled with the saved title or
		 * "Stripe Terminal", with the charge as the transaction id, under the order lock.
		 *
		 * @testWith ["webhook", {"title": "Card reader"}, "Card reader"]
		 *           ["webhook", {"title": ""}, "Stripe Terminal"]
		 *           ["webhook", {}, "Stripe Terminal"]
		 *           ["order-pay", {"title": "Card reader"}, "Card reader"]
		 *           ["order-pay", {}, "Stripe Terminal"]
		 *           ["stripe-check", {}, "Stripe Terminal"]
		 */
		public function test_completion_is_the_host_step_on_this_gateway( string $path, array $settings, string $title ): void {
			$this->settings = $settings;
			// An order the pay-form submit never claimed: the host step claims it at completion.
			$this->row['payment_method']       = '';
			$this->row['payment_method_title'] = '';
			if ( 'stripe-check' === $path ) {
				// No charge recorded locally: process_payment() asks Stripe instead.
				unset( $this->row['meta']['_stripe_terminal_charge_id'], $this->row['meta']['_stripe_terminal_payment_status'] );
			}
			if ( 'webhook' === $path ) {
				$this->run_webhook();
			} else {
				$this->run_order_pay( 'stripe-check' === $path ? $this->succeeded_stripe_service() : null );
			}

			$this->assertSame( array( array( 42, 'stripe_terminal_for_woocommerce', $title, 'ch_race' ) ), $GLOBALS['stwc_complete_order_calls'] );
			$this->assert_completed_once();
			$this->assertSame( array( true ), $this->lock_held_during_completion );
			$this->assertSame( 'stripe_terminal_for_woocommerce', $this->row['payment_method'] );
			$this->assertSame( $title, $this->row['payment_method_title'] );
		}

		/**
		 * @testWith [false]
		 *           [true]
		 */
		public function test_busy_completion_returns_failure_without_redirect( bool $recover ): void {
			if ( $recover ) {
				unset( $this->row['meta']['_stripe_terminal_charge_id'] );
			}
			Order_Lock::$refuse = array( 42 );
			$before             = $this->row;

			$result = $this->run_order_pay( $recover ? $this->succeeded_stripe_service() : null );
			$this->run_webhook();

			$this->assertSame( 0, $this->payment_complete_calls );
			$this->assertSame( 0, $this->stock_reductions );
			$this->assertSame( 'pending', $this->row['status'] );
			$this->assertSame( $before['transaction_id'], $this->row['transaction_id'] );
			$this->assertSame( array(), Order_Lock::$released, 'a request must not release a lock it does not hold' );
			$this->assertSame( 'failure', $result['result'] );
			$this->assertArrayNotHasKey( 'redirect', $result );
		}

		/**
		 * Greptile on #144: a delivery that finds the order locked must not be
		 * acknowledged, or Stripe never retries it and the order stays unpaid.
		 */
		public function test_busy_webhook_delivery_is_not_acknowledged_so_stripe_retries(): void {
			Order_Lock::$refuse = array( 42 );

			$response = $this->deliver_webhook();

			$this->assertInstanceOf( \WP_Error::class, $response );
			$this->assertSame( 'webhook_order_busy', $response->get_error_code() );
			$this->assertSame( array( 'status' => 409 ), $response->get_error_data() );
			$this->assertSame( 0, $this->payment_complete_calls );
			$this->assertSame( 'pending', $this->row['status'] );
			$this->assertSame( array(), $this->notes, 'the retried delivery adds the notes' );

			// The holder let go: Stripe's retry completes the order.
			Order_Lock::$refuse = array();

			$this->assert_acknowledged( $this->deliver_webhook() );
			$this->assert_completed_once();
			$this->assertContains( 'Stripe Terminal: Order completed from the payment_intent.succeeded webhook.', $this->notes );
		}

		public function test_completing_webhook_delivery_is_acknowledged(): void {
			$this->assert_acknowledged( $this->deliver_webhook() );

			$this->assert_completed_once();
			$this->assertContains( 'Stripe Terminal: Order completed from the payment_intent.succeeded webhook.', $this->notes );
		}

		public function test_already_paid_webhook_delivery_is_acknowledged(): void {
			// The webhook request loads the order while it is unpaid; order-pay then completes it.
			$this->in_request( 'webhook' );
			wc_get_order( 42 );
			$this->in_request( 'order-pay' );
			$this->run_order_pay();
			$this->notes = array();

			$this->in_request( 'webhook' );
			$this->assert_acknowledged( $this->deliver_webhook() );

			$this->assert_completed_once();
			$this->assertNotContains( 'Stripe Terminal: Order completed from the payment_intent.succeeded webhook.', $this->notes );
		}

		/**
		 * An order storage cannot read when the host step reaches it (deleted after the webhook loaded
		 * it): the delivery is not acknowledged, so Stripe redelivers, and nothing is completed.
		 */
		public function test_webhook_for_an_order_storage_cannot_read_is_not_acknowledged(): void {
			Ledger::$storage = function () {
				return false;
			};

			$response = $this->deliver_webhook();

			$this->assertInstanceOf( \WP_Error::class, $response );
			$this->assertSame( 'webhook_error', $response->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $response->get_error_data() );
			$this->assertSame( 0, $this->payment_complete_calls );
			$this->assertSame( array( 42 ), Order_Lock::$released, 'the lock is released' );
			$this->assertNotContains( 'Stripe Terminal: Order completed from the payment_intent.succeeded webhook.', $this->notes );
		}

		/**
		 * The pay-form submit for an order storage cannot read: Free's exception reaches WooCommerce's
		 * pay action, which shows it as an error notice; nothing is completed.
		 */
		public function test_order_pay_for_an_order_storage_cannot_read_completes_nothing(): void {
			Ledger::$storage = function () {
				return false;
			};

			try {
				$this->run_order_pay();
				$this->fail( 'Free\'s exception must reach WooCommerce\'s pay action' );
			} catch ( Ledger_Persistence_Exception $e ) {
				$this->assertSame( 'WCPOS order could not be read.', $e->getMessage() );
			}
			$this->assertSame( 0, $this->payment_complete_calls );
			$this->assertSame( 'pending', $this->row['status'] );
		}

		private function in_request( string $request ): void {
			$this->request = $request;
		}

		private function run_webhook(): void {
			$payment_intent = (object) array(
				'id'                   => 'pi_race',
				'latest_charge'        => 'ch_race',
				'livemode'             => false,
				'metadata'             => (object) array( 'order_id' => 42 ),
				'amount'               => 1000,
				'currency'             => 'usd',
				'status'               => 'succeeded',
				'payment_method_types' => array( 'card_present' ),
			);
			$api            = ( new \ReflectionClass( API::class ) )->newInstanceWithoutConstructor();
			$method         = new \ReflectionMethod( API::class, 'update_order_with_payment_intent' );
			if ( 80100 > PHP_VERSION_ID ) {
				$method->setAccessible( true );
			}
			$method->invoke( $api, $payment_intent );
		}

		/** A signed payment_intent.succeeded delivery through the REST handler. */
		private function deliver_webhook() {
			$secret  = 'whsec_test';
			$payload = (string) json_encode(
				array(
					'id'     => 'evt_race',
					'object' => 'event',
					'type'   => 'payment_intent.succeeded',
					'data'   => array(
						'object' => array(
							'id'                   => 'pi_race',
							'object'               => 'payment_intent',
							'latest_charge'        => 'ch_race',
							'livemode'             => false,
							'metadata'             => array( 'order_id' => '42' ),
							'amount'               => 1000,
							'currency'             => 'usd',
							'status'               => 'succeeded',
							'payment_method_types' => array( 'card_present' ),
						),
					),
				)
			);
			$time    = time();
			$this->settings['webhook_secret'] = $secret;
			Functions\when( 'rest_ensure_response' )->returnArg();
			$request = \Mockery::mock( \WP_REST_Request::class );
			$request->shouldReceive( 'get_body' )->andReturn( $payload );
			$request->shouldReceive( 'get_header' )->with( 'stripe-signature' )->andReturn( 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $payload, $secret ) );
			$api = ( new \ReflectionClass( API::class ) )->newInstanceWithoutConstructor();

			return $api->handle_webhook( $request );
		}

		private function assert_acknowledged( $response ): void {
			$this->assertNotInstanceOf( \WP_Error::class, $response );
			$this->assertSame( array( 'success' => true, 'message' => 'Webhook handled successfully.' ), $response );
		}

		private function run_order_pay( $stripe_service = null ): array {
			$_POST['woocommerce_pay'] = '1';
			Functions\when( 'wc_add_notice' )->justReturn( null );
			$gateway  = ( new \ReflectionClass( RaceGateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // These races belong to the old panel (MOTO carve-out).
			$property = new \ReflectionProperty( Gateway::class, 'stripe_service' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $gateway, $stripe_service );

			return $gateway->process_payment( 42 );
		}

		private function succeeded_stripe_service() {
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'check_payment_status_from_stripe' )->andReturn(
				array(
					'charge'         => array(
						'id'   => 'ch_race',
						'paid' => true,
					),
					'payment_intent' => array(
						'id'     => 'pi_race',
						'status' => 'succeeded',
					),
				)
			);

			return $service;
		}

		private function assert_completed_once(): void {
			// Stock first: it is the merchant-visible damage.
			$this->assertSame( 1, $this->stock_reductions, 'stock must be reduced once' );
			$this->assertSame( 1, $this->payment_complete_calls, 'payment_complete() must run once' );
			$this->assertSame( 'processing', $this->row['status'] );
			$this->assertSame( 'ch_race', $this->row['transaction_id'] );
		}
	}
}
