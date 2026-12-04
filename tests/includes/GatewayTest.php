<?php
/**
 * Tests for the Gateway class.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal
 */

// phpcs:disable Universal.Namespaces, Generic.Files.OneObjectStructurePerFile -- Shared WordPress test doubles and gateway tests.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress contract names in test doubles.
// phpcs:disable WordPress.WP.GlobalVariablesOverride -- Simulate WordPress request state in tests.
namespace {
	if ( ! defined( 'STWC_PLUGIN_URL' ) ) {
		define( 'STWC_PLUGIN_URL', 'https://example.test/wp-content/plugins/stripe-terminal-for-woocommerce/' );
	}

	if ( ! defined( 'STWC_VERSION' ) ) {
		define( 'STWC_VERSION', '0.0.20' );
	}

	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		/** Test double for WC_Payment_Gateway. */
		class WC_Payment_Gateway {
			/**
			 * Id.
			 *
			 * @var mixed
			 */
			public $id;
			/**
			 * Method title.
			 *
			 * @var mixed
			 */
			public $method_title;
			/**
			 * Method description.
			 *
			 * @var mixed
			 */
			public $method_description;
			/**
			 * Title.
			 *
			 * @var mixed
			 */
			public $title;
			/**
			 * Description.
			 *
			 * @var mixed
			 */
			public $description;
			/**
			 * Supports.
			 *
			 * @var mixed
			 */
			public $supports = array( 'products' );
			/**
			 * Form fields.
			 *
			 * @var mixed
			 */
			public $form_fields = array();
			/**
			 * Options.
			 *
			 * @var mixed
			 */
			public $options = array();

			/**
			 * Read the stub gateway option.
			 *
			 * @param string $key Option key.
			 */
			public function get_option( $key ) {
				return 'enable_moto' === $key ? ( $this->options['enable_moto'] ?? 'no' ) : ( $this->options[ $key ] ?? null );
			}

			/** Mirror the parent gateway's enabled-option short circuit. */
			public function is_available() {
				return 'yes' === $this->get_option( 'enabled' );
			}

			/** Initialize stub settings. */
			public function init_settings() {}

			/**
			 * Build the gateway field key.
			 *
			 * @param string $key Field key.
			 */
			public function get_field_key( $key ) {
				return 'woocommerce_' . $this->id . '_' . $key;
			}

			/** Save test form values. */
			public function process_admin_options() {
				$settings = get_option( 'woocommerce_' . $this->id . '_settings', array() );
				foreach ( $this->form_fields as $key => $field ) {
					// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- In-memory form fixture, not an HTTP handler.
					$value = $_POST[ $this->get_field_key( $key ) ] ?? null;
					$settings[ $key ] = 'checkbox' === $field['type'] ? ( $value ? 'yes' : 'no' ) : ( $value ?? ( 'multiselect' === $field['type'] ? array() : '' ) );
				}
				return update_option( 'woocommerce_' . $this->id . '_settings', $settings );
			}


			/**
			 * Check gateway support.
			 *
			 * @param string $feature Feature name.
			 */
			public function supports( $feature ) {
				return in_array( $feature, $this->supports, true );
			}
		}
	}

	if ( ! class_exists( 'WC_Abstract_Order' ) ) {
		/** Test double for WC_Abstract_Order. */
		class WC_Abstract_Order {
			/** Read the order key. */
			public function get_order_key() {
				return 'wc_order_key';
			}

			/** Read the order ID. */
			public function get_id() {
				return 42;
			}

			/**
			 * Read order metadata.
			 *
			 * @param string $key Metadata key.
			 * @param bool   $single Whether to return a single value.
			 */
			public function get_meta( $key, $single = true ) {
				return '';
			}
		}
	}

	if ( ! class_exists( 'WC_Order' ) ) {
		/** Test double for WC_Order. */
		class WC_Order extends WC_Abstract_Order {}
	}
}

namespace WCPOS\WooCommercePOS\StripeTerminal\Tests {

	use Brain\Monkey;
	use Brain\Monkey\Functions;
	use PHPUnit\Framework\TestCase;
	use WCPOS\WooCommercePOS\StripeTerminal\Gateway;
	use WCPOS\WooCommercePOS\StripeTerminal\Logger;
	use WCPOS\WooCommercePOS\StripeTerminal\Settings;

	/** Test double for GatewayValidationTestDouble. */
	class GatewayValidationTestDouble extends Gateway {
		/**
		 * Options.
		 *
		 * @var mixed
		 */
		public $options = array();
		/**
		 * Webhook called.
		 *
		 * @var mixed
		 */
		public $webhook_called = false;
		public $probe_exception = null;
		public $probed_keys = array();

		/**
		 * Read the stub gateway option.
		 *
		 * @param string $key Option key.
		 */
		public function get_option( $key ) {
			return $this->options[ $key ] ?? null;
		}

		protected function probe_restricted_key( $api_key ): void {
			$this->probed_keys[] = $api_key;

			if ( $this->probe_exception ) {
				throw $this->probe_exception;
			}
		}

		/**
		 * Validate and set webhook.
		 *
		 * @param string $api_key Stripe API key.
		 * @param string $mode Stripe mode.
		 */
		public function validate_and_set_webhook( $api_key, $mode = 'live' ) {
			$this->webhook_called = true;

			return 'webhook-called';
		}
	}

	/**
	 * Verify gateway configuration and payment behavior.
	 *
	 * @covers \WCPOS\WooCommercePOS\StripeTerminal\Gateway
	 */
	class GatewayTest extends TestCase {
		private $previous_wpdb;

		/** Set up test dependencies. */
		protected function setUp(): void {
			parent::setUp();
			Monkey\setUp();
			Functions\when( 'get_option' )->alias( fn( $key, $fallback = array() ) => 'home' === $key ? 'https://store.test' : $fallback );
			$GLOBALS['stwc_payment_id_for_action'] = array();
			$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		}

		/** Release test dependencies. */
		protected function tearDown(): void {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
			\Mockery::close();
			unset( $GLOBALS['wp'] );
			$_POST = array();
			$_GET  = array();
			$this->set_mixed_version_cache( null );
			Logger::$logger = null;
			Monkey\tearDown();
			parent::tearDown();
		}

		/**
		 * Set the per-request mixed-version cache.
		 *
		 * @param bool|null $value Cached value.
		 */
		private function set_mixed_version_cache( ?bool $value ): void {
			$property = new \ReflectionProperty( Gateway::class, 'mixed_version_request' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, $value );
		}

		/** Only two non-empty, different versions are a mismatch. */
		public function test_version_mismatch(): void {
			$this->assertTrue( Gateway::version_mismatch( '2.0.0-beta1', '2.0.0' ) );
			$this->assertFalse( Gateway::version_mismatch( '2.0.0', '2.0.0' ) );
			$this->assertFalse( Gateway::version_mismatch( '', '2.0.0' ) );
			$this->assertFalse( Gateway::version_mismatch( '2.0.0', '' ) );
		}

		/** A request whose plugin files were replaced does not register the gateway. */
		public function test_register_gateway_skips_mixed_version_request(): void {
			$this->set_mixed_version_cache( true );
			$this->assertSame( array( 'X' ), Gateway::register_gateway( array( 'X' ) ) );
		}

		/** A single-version request registers the gateway. */
		public function test_register_gateway_registers_in_single_version_request(): void {
			$this->set_mixed_version_cache( false );
			$this->assertSame( array( 'X', Gateway::class ), Gateway::register_gateway( array( 'X' ) ) );
		}

		/** Register the gateway when the plugin header matches the loaded version. */
		public function test_register_gateway_registers_when_disk_version_matches(): void {
			Functions\expect( 'get_file_data' )->once()
				->with( STWC_PLUGIN_DIR . 'stripe-terminal-for-woocommerce.php', \Mockery::type( 'array' ) )
				->andReturn( array( 'Version' => STWC_VERSION ) );

			$this->assertSame( array( 'X', Gateway::class ), Gateway::register_gateway( array( 'X' ) ) );
		}

		/** Skip registration when the plugin header differs from the loaded version. */
		public function test_register_gateway_skips_when_disk_version_differs(): void {
			Logger::$logger = \Mockery::mock()->shouldIgnoreMissing();
			Functions\expect( 'get_file_data' )->once()
				->with( STWC_PLUGIN_DIR . 'stripe-terminal-for-woocommerce.php', \Mockery::type( 'array' ) )
				->andReturn( array( 'Version' => '9.9.9' ) );

			$this->assertSame( array( 'X' ), Gateway::register_gateway( array( 'X' ) ) );
		}

		/** A second registration attempt reuses the mismatch without reading the header again. */
		public function test_register_gateway_caches_disk_version_mismatch(): void {
			Logger::$logger = \Mockery::mock()->shouldIgnoreMissing();
			Functions\expect( 'get_file_data' )->once()
				->with( STWC_PLUGIN_DIR . 'stripe-terminal-for-woocommerce.php', \Mockery::type( 'array' ) )
				->andReturn( array( 'Version' => '9.9.9' ) );

			$this->assertSame( array( 'X' ), Gateway::register_gateway( array( 'X' ) ) );
			$this->assertSame( array( 'X' ), Gateway::register_gateway( array( 'X' ) ) );
		}

		/** Saved web-checkout enablement cannot expose the gateway outside POS. */
		public function test_availability_requires_pos_and_a_key_not_saved_enablement(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$key = new \ReflectionProperty( Gateway::class, 'api_key' );
			$key->setAccessible( true );
			$key->setValue( $gateway, 'sk_test_fake' );
			$gateway->options['enabled'] = 'yes';
			Functions\when( 'wcpos_request' )->justReturn( false );
			Functions\when( 'is_checkout_pay_page' )->justReturn( false );
			$this->assertFalse( $gateway->is_available() );

			$gateway->options['enabled'] = 'no';
			Functions\when( 'wcpos_request' )->justReturn( true );
			$this->assertTrue( $gateway->is_available() );
			$key->setValue( $gateway, '' );
			$this->assertFalse( $gateway->is_available() );
		}

		/** Non-POS order-pay requests require the POS capability. */
		public function test_order_pay_availability_requires_pos_capability(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$key = new \ReflectionProperty( Gateway::class, 'api_key' );
			$key->setAccessible( true );
			$key->setValue( $gateway, 'sk_test_fake' );
			Functions\when( 'wcpos_request' )->justReturn( false );
			Functions\when( 'is_checkout_pay_page' )->justReturn( true );
			Functions\expect( 'current_user_can' )->twice()->with( 'access_woocommerce_pos' )->andReturn( false, true );
			$this->assertFalse( $gateway->is_available() );
			$this->assertTrue( $gateway->is_available() );
		}

		/** With MOTO off, the order-pay page is Pro's shared panel and nothing of the old markup. */
		public function test_payment_fields_hands_the_page_to_pro_when_moto_is_off(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'order-pay' => 42 ) );
			$order = \Mockery::mock( \WC_Order::class );
			Functions\when( 'absint' )->alias( 'intval' );
			Functions\expect( 'wc_get_order' )->once()->with( 42 )->andReturn( $order );
			Functions\expect( 'wcpos_pro_order_pay_panel' )->once()->with( $gateway, $order )->andReturnUsing(
				function (): void {
					echo '<div id="wcpos-pro-order-pay"></div>';
				}
			);
			ob_start();
			$gateway->payment_fields();
			$html = (string) ob_get_clean();
			$this->assertSame( '<div id="wcpos-pro-order-pay"></div>', $html );
		}

		/** With MOTO off, the old panel's script is not enqueued; Pro's panel brings its own. */
		public function test_enqueue_payment_scripts_does_nothing_when_pro_panel_runs(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			Functions\when( 'is_checkout_pay_page' )->justReturn( true );
			Functions\expect( 'wp_enqueue_script' )->never();
			Functions\expect( 'wp_enqueue_style' )->never();
			$gateway->enqueue_payment_scripts();
			$this->assertTrue( true );
		}

		/** With MOTO off, an unpaid order is processed by Pro. */
		public function test_process_payment_delegates_to_pro_when_moto_is_off(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$order   = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'is_paid' )->andReturn( false );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\expect( 'wcpos_pro_order_pay_process' )->once()->with( $order )->andReturn( array( 'result' => 'success', 'redirect' => 'https://example.test/received' ) );
			$this->assertSame( array( 'result' => 'success', 'redirect' => 'https://example.test/received' ), $gateway->process_payment( 42 ) );
		}

		/** An already-paid order still short-circuits before Pro is asked. */
		public function test_process_payment_paid_order_does_not_reach_pro(): void {
			$gateway = new class() extends Gateway {
				/** Skip the real constructor. */
				public function __construct() {}
				/**
				 * Return URL stand-in.
				 *
				 * @param mixed $order Order.
				 */
				public function get_return_url( $order = null ) {
					return 'https://example.test/received';
				}
			};
			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'is_paid' )->andReturn( true );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\expect( 'wcpos_pro_order_pay_process' )->never();
			$this->assertSame( array( 'result' => 'success', 'redirect' => 'https://example.test/received' ), $gateway->process_payment( 42 ) );
		}

		/** A sale with a counting ledger row refunds through Pro, whatever the MOTO setting. */
		public function test_process_refund_uses_pro_when_a_counting_row_exists(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$order   = \Mockery::mock( \WC_Order::class );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array(
				array( 'method_id' => 'stripe_terminal_for_woocommerce', 'status' => 'captured', 'capture_mode' => 'server' ),
			);
			try {
				Functions\expect( 'wcpos_pro_order_pay_refund' )->once()->with( $order, 5.0, 'why' )->andReturn( true );
				$this->assertTrue( $gateway->process_refund( 42, 5.0, 'why' ) );
			} finally {
				\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array();
			}
		}

		/** A keypad leg plus an old-panel charge: Pro refuses to allocate, so the old path refunds the charge. */
		public function test_process_refund_falls_back_to_the_old_path_when_pro_cannot_allocate_a_mixed_order(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$order   = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_charge_id' )->andReturn( 'ch_old' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_livemode' )->andReturn( '' );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();
			\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array(
				array( 'method_id' => 'stripe_terminal_for_woocommerce', 'status' => 'captured', 'capture_mode' => 'server' ),
			);
			try {
				Functions\expect( 'wcpos_pro_order_pay_refund' )->once()->andReturn( new \WP_Error( 'wcpos_refund_not_allocatable' ) );
				$result = $gateway->process_refund( 42, 50.0, 'why' );
				// The old path ran: with no Stripe service configured it answers its own error, not Pro's.
				$this->assertInstanceOf( \WP_Error::class, $result );
				$this->assertSame( 'refund_service_unavailable', $result->get_error_code() );
			} finally {
				\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array();
			}
		}

		/** A transaction id that is a ledger row's own intent is Pro's leg, not an old-panel charge: Pro's refusal stands. */
		public function test_process_refund_does_not_fall_back_when_the_transaction_id_is_a_ledger_rows_intent(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$order   = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_charge_id' )->andReturn( '' );
			$order->shouldReceive( 'get_transaction_id' )->andReturn( 'pi_device' );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array(
				array( 'method_id' => 'stripe_terminal_for_woocommerce', 'status' => 'captured', 'capture_mode' => 'device', 'provider_refs' => array( 'payment_intent' => 'pi_device' ) ),
			);
			try {
				Functions\expect( 'wcpos_pro_order_pay_refund' )->once()->andReturn( new \WP_Error( 'wcpos_refund_not_allocatable' ) );
				$result = $gateway->process_refund( 42, 50.0, 'why' );
				$this->assertInstanceOf( \WP_Error::class, $result );
				$this->assertSame( 'wcpos_refund_not_allocatable', $result->get_error_code() );
			} finally {
				\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array();
			}
		}

		/** The old panel's own form submit for an attempt Pro adopted is Pro's to answer. */
		public function test_process_payment_hands_an_adopted_attempt_to_pro_even_with_moto_on(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes';
			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'is_paid' )->andReturn( false );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_intent_id' )->andReturn( 'pi_adopted' );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			$GLOBALS['stwc_payment_id_for_action'] = array( 'pi_adopted' => 'row-1' );
			try {
				Functions\expect( 'wcpos_pro_order_pay_process' )->once()->with( $order )->andReturn( array( 'result' => 'failure' ) );
				$this->assertSame( array( 'result' => 'failure' ), $gateway->process_payment( 42 ) );
			} finally {
				$GLOBALS['stwc_payment_id_for_action'] = array();
			}
		}

		/** A webview row carrying the old-panel charge as its transaction id does not hide that charge. */
		public function test_process_refund_falls_back_when_only_a_webview_row_carries_the_charge(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$order   = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_charge_id' )->andReturn( '' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_livemode' )->andReturn( '' );
			$order->shouldReceive( 'get_transaction_id' )->andReturn( 'ch_old' );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();
			\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array(
				array( 'method_id' => 'stripe_terminal_for_woocommerce', 'status' => 'captured', 'capture_mode' => 'webview', 'provider_refs' => array( 'transaction_id' => 'ch_old' ) ),
				array( 'method_id' => 'stripe_terminal_for_woocommerce', 'status' => 'captured', 'capture_mode' => 'server', 'provider_refs' => array( 'action' => 'pi_keypad' ) ),
			);
			try {
				Functions\expect( 'wcpos_pro_order_pay_refund' )->once()->andReturn( new \WP_Error( 'wcpos_refund_not_allocatable' ) );
				$result = $gateway->process_refund( 42, 50.0, 'why' );
				$this->assertInstanceOf( \WP_Error::class, $result );
				$this->assertSame( 'refund_service_unavailable', $result->get_error_code(), 'the old path ran' );
			} finally {
				\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array();
			}
		}

		/** A pending or voided row is not a sale to refund through Pro; the old path answers. */
		public function test_process_refund_ignores_rows_that_do_not_count(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$order   = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_livemode' )->andReturn( '' );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();
			\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array(
				array( 'method_id' => 'stripe_terminal_for_woocommerce', 'status' => 'pending', 'capture_mode' => 'server' ),
				array( 'method_id' => 'other_gateway', 'status' => 'captured', 'capture_mode' => 'server' ),
				// Free mints this one for a sale the old panel completed; Pro cannot refund it.
				array( 'method_id' => 'stripe_terminal_for_woocommerce', 'status' => 'captured', 'capture_mode' => 'webview' ),
			);
			try {
				Functions\expect( 'wcpos_pro_order_pay_refund' )->never();
				$result = $gateway->process_refund( 42, 5.0, 'why' );
				$this->assertInstanceOf( \WP_Error::class, $result );
				$this->assertSame( 'refund_service_unavailable', $result->get_error_code() );
			} finally {
				\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array();
			}
		}

		public function test_payment_fields_renders_hidden_error_container(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.

			$GLOBALS['wp'] = (object) array(
				'query_vars' => array( 'order-pay' => 42 ),
			);

			$order = \Mockery::mock( \WC_Abstract_Order::class );
			$order->shouldReceive( 'get_total' )->andReturn( 17.0 );

			$passthrough = function ( $text ) {
				return $text;
			};

			Functions\stubs(
				array(
					'is_checkout_pay_page' => true,
					'esc_html__'           => $passthrough,
					'esc_attr__'           => $passthrough,
					'esc_attr'             => $passthrough,
					'wp_kses_post'         => $passthrough,
					'absint'               => function ( $value ) {
						return abs( (int) $value );
					},
				)
			);
			Functions\when( 'wc_get_order' )->justReturn( $order );

			ob_start();
			$gateway->payment_fields();
			$html = (string) ob_get_clean();

			$error_container = '<div class="stripe-terminal-error" style="display: none;"><p></p></div>';
			$this->assertStringContainsString( $error_container, $html );

			// The error container must sit outside the payment section, which
			// payment.js hides on a service error, so the message stays visible.
			$this->assertLessThan(
				strpos( $html, 'class="stripe-terminal-payment-section"' ),
				strpos( $html, $error_container )
			);

			// The log section must also be outside the payment section, so the
			// cashier can still open it after a service error. Every <div> opened
			// before it has been closed when it is top level.
			$before_log = substr( $html, 0, strpos( $html, '<div class="stripe-terminal-logging-section"' ) );
			$this->assertSame( substr_count( $before_log, '<div' ), substr_count( $before_log, '</div>' ) );
		}

		public function test_key_instructions_link_to_dashboard_and_list_permissions(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();

			$passthrough = function ( $text ) {
				return $text;
			};
			Functions\stubs(
				array(
					'__'         => $passthrough,
					'esc_html__' => $passthrough,
					'esc_html'   => $passthrough,
					'esc_url'    => $passthrough,
				)
			);

			$method = new \ReflectionMethod( Gateway::class, 'get_key_instructions_html' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$live = $method->invoke( $gateway, 'live' );
			$this->assertStringContainsString( 'href="https://dashboard.stripe.com/apikeys"', $live );
			$this->assertStringContainsString( 'Create restricted key', $live );
			$this->assertStringContainsString( 'sk_live_ or rk_live_', $live );
			foreach ( array( 'Terminal', 'PaymentIntents', 'Refunds', 'Account', 'Charges', 'PaymentMethods' ) as $permission ) {
				$this->assertStringContainsString( $permission, $live );
			}

			$test = $method->invoke( $gateway, 'test' );
			$this->assertStringContainsString( 'href="https://dashboard.stripe.com/test/apikeys"', $test );
			$this->assertStringContainsString( 'sk_test_ or rk_test_', $test );
		}

		/**
		 * Claim an empty payment method with the configured title.
		 *
		 * @dataProvider gateway_title_provider
		 * @param array  $settings Gateway settings.
		 * @param string $title Expected gateway title.
		 */
		public function test_claim_order_gateway_sets_empty_method_and_title( array $settings, string $title ): void {
			Functions\when( 'get_option' )->justReturn( $settings );
			Functions\when( '__' )->returnArg();
			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'get_payment_method' )->once()->andReturn( '' );
			$order->shouldReceive( 'set_payment_method' )->once()->with( 'stripe_terminal_for_woocommerce' );
			$order->shouldReceive( 'set_payment_method_title' )->once()->with( $title );
			$order->shouldNotReceive( 'save' );

			Gateway::claim_order_gateway( $order );
			$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );
		}

		/** Gateway title provider. */
		public function gateway_title_provider(): array {
			return array(
				'configured' => array( array( 'title' => 'Card reader' ), 'Card reader' ),
				'empty'      => array( array( 'title' => '' ), 'Stripe Terminal' ),
				'missing'    => array( array(), 'Stripe Terminal' ),
			);
		}

		/** Claim order gateway sets empty title for existing gateway. */
		public function test_claim_order_gateway_sets_empty_title_for_existing_gateway(): void {
			Functions\when( 'get_option' )->justReturn( array( 'title' => 'Card reader' ) );
			Functions\when( '__' )->returnArg();
			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'get_payment_method' )->once()->andReturn( 'stripe_terminal_for_woocommerce' );
			$order->shouldReceive( 'get_payment_method_title' )->andReturn( '' );
			$order->shouldReceive( 'set_payment_method' )->once()->with( 'stripe_terminal_for_woocommerce' );
			$order->shouldReceive( 'set_payment_method_title' )->once()->with( 'Card reader' );
			$order->shouldNotReceive( 'save' );

			Gateway::claim_order_gateway( $order );
			$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );
		}

		/** Claim order gateway preserves existing gateway and custom title. */
		public function test_claim_order_gateway_preserves_existing_gateway_and_custom_title(): void {
			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'get_payment_method' )->once()->andReturn( 'stripe_terminal_for_woocommerce' );
			$order->shouldReceive( 'get_payment_method_title' )->andReturn( 'Custom terminal title' );
			$order->shouldNotReceive( 'set_payment_method' );
			$order->shouldNotReceive( 'set_payment_method_title' );
			$order->shouldNotReceive( 'save' );
			Functions\expect( 'get_option' )->never();

			Gateway::claim_order_gateway( $order );
			$this->assertSame( 'Custom terminal title', $order->get_payment_method_title() );
		}

		/** Enqueue payment scripts uses pos cashier nonce for pos orders. */
		public function test_enqueue_payment_scripts_uses_pos_cashier_nonce_for_pos_orders(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.

			$GLOBALS['wp'] = (object) array(
				'query_vars' => array( 'order-pay' => 42 ),
			);

			$order = \Mockery::mock( \WC_Abstract_Order::class );
			$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
			$order->shouldReceive( 'get_id' )->andReturn( 42 );
			$order->shouldReceive( 'get_meta' )->with( '_pos_user', true )->andReturn( '2' );

			$current_user_id = 99;
			$switched_users  = array();
			$localized_data  = null;

			Functions\stubs(
				array(
					'is_checkout_pay_page'     => true,
					'wcpos_request'            => true,
					'wp_enqueue_style'         => true,
					'wp_enqueue_script'        => true,
					'admin_url'                => 'https://example.test/wp-admin/admin-ajax.php',
					'__'                       => function ( $text ) {
						return $text;
					},
					'absint'                   => function ( $value ) {
						return abs( (int) $value );
					},
				)
			);

			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( 'get_current_user_id' )->alias(
				function () use ( &$current_user_id ) {
					return $current_user_id;
				}
			);
			Functions\when( 'wp_set_current_user' )->alias(
				function ( $user_id ) use ( &$current_user_id, &$switched_users ) {
					$switched_users[] = $user_id;
					$current_user_id = $user_id;
				}
			);
			Functions\when( 'wp_salt' )->justReturn( 'unit-test-salt' );
			Functions\when( 'wp_create_nonce' )->alias(
				function ( $action ) use ( &$current_user_id ) {
					return 'nonce-for-' . $action . '-user-' . $current_user_id;
				}
			);
			Functions\when( 'wp_localize_script' )->alias(
				function ( $handle, $object_name, $data ) use ( &$localized_data ) {
					$localized_data = $data;

					return true;
				}
			);

			$gateway->enqueue_payment_scripts();

			$this->assertSame( 'nonce-for-stripe_terminal_nonce-user-2', $localized_data['nonce'] );
			$this->assertSame( array( 2, 99 ), $switched_users );
		}

		/** Enqueue payment scripts uses default nonce when order is missing. */
		public function test_enqueue_payment_scripts_uses_default_nonce_when_order_is_missing(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.

			$GLOBALS['wp'] = (object) array(
				'query_vars' => array( 'order-pay' => 42 ),
			);

			$localized_data = null;

			Functions\stubs(
				array(
					'is_checkout_pay_page'     => true,
					'wcpos_request'            => true,
					'wp_enqueue_style'         => true,
					'wp_enqueue_script'        => true,
					'admin_url'                => 'https://example.test/wp-admin/admin-ajax.php',
					'wp_create_nonce'          => 'default-nonce',
					'wp_salt'                  => 'unit-test-salt',
					'__'                       => function ( $text ) {
						return $text;
					},
					'absint'                   => function ( $value ) {
						return abs( (int) $value );
					},
				)
			);

			Functions\when( 'wc_get_order' )->justReturn( false );
			Functions\when( 'wp_localize_script' )->alias(
				function ( $handle, $object_name, $data ) use ( &$localized_data ) {
					$localized_data = $data;

					return true;
				}
			);

			$gateway->enqueue_payment_scripts();

			$this->assertSame( 'default-nonce', $localized_data['nonce'] );
			$this->assertNull( $localized_data['orderKey'] );
		}

		/** Enqueue payment scripts uses default nonce outside pos requests. */
		public function test_enqueue_payment_scripts_uses_default_nonce_outside_pos_requests(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.

			$GLOBALS['wp'] = (object) array(
				'query_vars' => array( 'order-pay' => 42 ),
			);

			$order = \Mockery::mock( \WC_Abstract_Order::class );
			$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
			$order->shouldReceive( 'get_id' )->andReturn( 42 );

			$localized_data = null;

			Functions\stubs(
				array(
					'is_checkout_pay_page'     => true,
					'wcpos_request'            => false,
					'wp_enqueue_style'         => true,
					'wp_enqueue_script'        => true,
					'admin_url'                => 'https://example.test/wp-admin/admin-ajax.php',
					'wp_create_nonce'          => 'default-nonce',
					'wp_salt'                  => 'unit-test-salt',
					'__'                       => function ( $text ) {
						return $text;
					},
					'absint'                   => function ( $value ) {
						return abs( (int) $value );
					},
				)
			);

			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( 'wp_set_current_user' )->alias(
				function () {
					TestCase::fail( 'Default nonce generation should not switch users outside POS requests.' );
				}
			);
			Functions\when( 'wp_localize_script' )->alias(
				function ( $handle, $object_name, $data ) use ( &$localized_data ) {
					$localized_data = $data;

					return true;
				}
			);

			$gateway->enqueue_payment_scripts();

			$this->assertSame( 'default-nonce', $localized_data['nonce'] );
		}

		/** Order received url returns default outside pos requests. */
		public function test_order_received_url_returns_default_outside_pos_requests(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();

			$GLOBALS['wp'] = (object) array(
				'query_vars' => array( 'order-pay' => 42 ),
			);

			Functions\stubs(
				array(
					'wcpos_request' => false,
				)
			);

			$this->assertSame(
				'http://example.test/order-received/42',
				$gateway->order_received_url( 'http://example.test/order-received/42', new \WC_Abstract_Order() )
			);
		}

		/** Paid pos terminal resubmission redirects to order received url. */
		public function test_paid_pos_terminal_resubmission_redirects_to_order_received_url(): void {
			$order = $this->prepare_paid_submission_request();
			$order->shouldReceive( 'is_paid' )->once()->andReturn( true );
			$order->shouldReceive( 'get_payment_method' )->once()->andReturn( 'stripe_terminal_for_woocommerce' );
			$order->shouldReceive( 'get_order_key' )->once()->andReturn( 'wc_order_key' );
			$order->shouldReceive( 'get_checkout_order_received_url' )->once()->andReturn( 'https://example.test/wcpos-checkout/order-received/42?key=wc_order_key' );

			$redirect_url = null;
			Functions\when( 'wp_safe_redirect' )->alias(
				function ( $url ) use ( &$redirect_url ) {
					$redirect_url = $url;

					throw new \RuntimeException( 'redirected' );
				}
			);

			try {
				Gateway::maybe_redirect_paid_order_submission();
				$this->fail( 'Expected the paid Terminal submission to redirect.' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'redirected', $e->getMessage() );
			}

			$this->assertSame( 'https://example.test/wcpos-checkout/order-received/42?key=wc_order_key', $redirect_url );
		}

		/** Unpaid pos terminal submission does not redirect. */
		public function test_unpaid_pos_terminal_submission_does_not_redirect(): void {
			$order = $this->prepare_paid_submission_request();
			$order->shouldReceive( 'get_order_key' )->once()->andReturn( 'wc_order_key' );
			$order->shouldReceive( 'get_payment_method' )->once()->andReturn( 'stripe_terminal_for_woocommerce' );
			$order->shouldReceive( 'is_paid' )->once()->andReturn( false );

			Functions\expect( 'wp_safe_redirect' )->never();

			Gateway::maybe_redirect_paid_order_submission();
		}

		/** Paid pos terminal submission with wrong key does not redirect. */
		public function test_paid_pos_terminal_submission_with_wrong_key_does_not_redirect(): void {
			$order = $this->prepare_paid_submission_request();
			$order->shouldReceive( 'get_order_key' )->once()->andReturn( 'wc_order_key' );
			$order->shouldReceive( 'get_payment_method' )->never();
			$order->shouldReceive( 'is_paid' )->never();
			$_GET['key'] = 'wrong_key';

			Functions\expect( 'wp_safe_redirect' )->never();

			Gateway::maybe_redirect_paid_order_submission();
		}

		/** Paid non pos terminal submission does not redirect. */
		public function test_paid_non_pos_terminal_submission_does_not_redirect(): void {
			$this->prepare_paid_submission_request( false );

			Functions\expect( 'wc_get_order' )->never();
			Functions\expect( 'wp_safe_redirect' )->never();

			Gateway::maybe_redirect_paid_order_submission();
		}

		/** Paid pos non terminal submission does not redirect. */
		public function test_paid_pos_non_terminal_submission_does_not_redirect(): void {
			$this->prepare_paid_submission_request();
			$_POST['payment_method'] = 'cod';

			Functions\expect( 'wc_get_order' )->never();
			Functions\expect( 'wp_safe_redirect' )->never();

			Gateway::maybe_redirect_paid_order_submission();
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_is_available_keeps_a_refused_live_gateway_on_the_till(): void {
			$logger = \Mockery::mock( 'alias:WC_Logger' );
			$logger->shouldNotReceive( 'log' );
			Functions\when( 'wc_get_logger' )->justReturn( $logger );
			Functions\when( 'wcpos_request' )->justReturn( true );
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			foreach ( array( 'sk_live_xyz789', '' ) as $secret_key ) {
				$settings = array( 'test_mode' => 'no', 'secret_key' => $secret_key );
				Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://store.test' : $settings );
				$this->assertSame( '' !== $secret_key, $gateway->is_available() );
			}
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_process_payment_refuses_an_http_live_store_with_the_refusal_notice(): void {
			Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://store.test' : array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789' ) );
			Functions\when( '__' )->returnArg();
			$message = 'Stripe Terminal live mode needs an HTTPS site address';
			$logger = \Mockery::mock( 'alias:WC_Logger' );
			$logger->shouldReceive( 'log' )->once()->with( 'warning', 'Stripe Terminal payment refused: ' . $message, array( 'source' => Logger::WC_LOG_FILENAME ) );
			Functions\when( 'wc_get_logger' )->justReturn( $logger );
			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'is_paid' )->andReturn( false );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_intent_id' )->andReturn( '' );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\expect( 'wc_add_notice' )->once()->with( 'Payment error: ' . $message, 'error' );
			$this->assertSame( array( 'result' => 'failure' ), $this->make_refund_gateway( null )->process_payment( 42 ) );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_process_refund_refuses_an_http_live_store(): void {
			Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://store.test' : array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789' ) );
			Functions\when( '__' )->returnArg();
			Functions\when( 'wc_get_order' )->justReturn( $this->mock_refund_order( array( '_stripe_terminal_charge_id' => 'ch_test' ) ) );
			$service = \Mockery::mock( 'overload:' . \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldNotReceive( '__construct', 'refund_payment' );
			$result = $this->make_refund_gateway( $service )->process_refund( 42, 5.0 );
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'Stripe Terminal live mode needs an HTTPS site address', $result->get_error_message() );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_process_refund_of_a_test_mode_order_is_not_refused_on_an_http_live_site(): void {
			Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://store.test' : array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789' ) );
			Functions\when( '__' )->returnArg();
			Functions\when( 'wc_get_order' )->justReturn( $this->mock_refund_order( array( '_stripe_terminal_livemode' => 'no' ) ) );
			$logger = \Mockery::mock( 'alias:WC_Logger' );
			$logger->shouldNotReceive( 'log' )->with( 'warning', \Mockery::any(), \Mockery::any() );
			Functions\when( 'wc_get_logger' )->justReturn( $logger );
			$result = $this->make_refund_gateway( null )->process_refund( 42, 5.0 );
			$this->assertNotSame( 'Stripe Terminal live mode needs an HTTPS site address', is_wp_error( $result ) ? $result->get_error_message() : $result );
		}

		public function test_enforce_https_keeps_an_https_site_live_on_a_non_ssl_request(): void {
			$settings = array( 'test_mode' => 'no', 'secret_key' => 'sk_live_xyz789' );
			Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'https://shop.example' : $settings );
			Functions\when( 'is_ssl' )->justReturn( false );
			Functions\expect( 'update_option' )->never();
			Functions\expect( 'add_action' )->never();
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->enforce_https_for_live_mode();
			$this->assertSame( 'sk_live_xyz789', Settings::get_api_key() );
		}

		public function test_enforce_https_refuses_an_http_live_site_without_writing_settings(): void {
			Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://shop.example' : array( 'test_mode' => 'no' ) );
			Functions\when( 'is_ssl' )->justReturn( true );
			Functions\when( 'esc_html__' )->returnArg();
			Functions\expect( 'update_option' )->never();
			Functions\expect( 'add_action' )->once()->with( 'admin_notices', \Mockery::capture( $notice ) );
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->enforce_https_for_live_mode();
			ob_start();
			$notice();
			$html = ob_get_clean();
			$this->assertStringContainsString( 'Stripe Terminal live mode needs an HTTPS site address', $html );
			$this->assertStringContainsString( 'Test Mode has not been turned on.', $html );
			$this->assertFalse( Settings::is_test_mode() );
		}

		public function test_enforce_https_leaves_test_mode_over_http_alone(): void {
			Functions\when( 'get_option' )->alias( fn( $key ) => 'home' === $key ? 'http://shop.example' : array( 'test_mode' => 'yes' ) );
			Functions\when( 'is_ssl' )->justReturn( true );
			Functions\expect( 'update_option' )->never();
			Functions\expect( 'add_action' )->never();
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->enforce_https_for_live_mode();
			$this->assertTrue( Settings::is_test_mode() );
		}

		/** Check key status does not set webhook for invalid key. */
		public function test_check_key_status_does_not_set_webhook_for_invalid_key(): void {
			$gateway = ( new \ReflectionClass( GatewayValidationTestDouble::class ) )->newInstanceWithoutConstructor();
			$gateway->options = array(
				'secret_key' => 'sk_test_wrong_mode',
			);
			Functions\when( 'get_option' )->alias( fn( $key, $fallback = array() ) => array(
				'home' => 'https://store.test', 'woocommerce_stripe_terminal_for_woocommerce_settings' => $gateway->options,
			)[ $key ] ?? $fallback );

			Functions\stubs(
				array(
					'__' => function ( $text ) {
						return $text;
					},
				)
			);

			$method = new \ReflectionMethod( Gateway::class, 'check_key_status' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}
			$status = $method->invoke( $gateway, 'live' );

			$this->assertStringContainsString( 'Invalid live API key', $status );
			$this->assertFalse( $gateway->webhook_called );
		}

		/** Check key status does not set webhook for restricted key. */
		public function test_check_key_status_does_not_set_webhook_for_restricted_key(): void {
			$gateway = ( new \ReflectionClass( GatewayValidationTestDouble::class ) )->newInstanceWithoutConstructor();
			$gateway->options = array(
				'secret_key' => 'rk_live_restricted',
			);
			Functions\when( 'get_option' )->alias( fn( $key, $fallback = array() ) => array(
				'home' => 'https://store.test', 'woocommerce_stripe_terminal_for_woocommerce_settings' => $gateway->options,
			)[ $key ] ?? $fallback );

			Functions\stubs(
				array(
					'__' => function ( $text ) {
						return $text;
					},
				)
			);

			$method = new \ReflectionMethod( Gateway::class, 'check_key_status' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}
			$status = $method->invoke( $gateway, 'live' );

			$this->assertStringContainsString( 'Restricted Stripe API key verified: it can list Terminal readers', $status );
			$this->assertSame( array( 'rk_live_restricted' ), $gateway->probed_keys );
			$this->assertFalse( $gateway->webhook_called );
		}

		public function test_check_key_status_reports_restricted_key_rejected_by_stripe(): void {
			$gateway = ( new \ReflectionClass( GatewayValidationTestDouble::class ) )->newInstanceWithoutConstructor();
			$gateway->options         = array(
				'secret_key' => 'rk_live_revoked',
			);
			Functions\when( 'get_option' )->alias( fn( $key, $fallback = array() ) => array(
				'home' => 'https://store.test', 'woocommerce_stripe_terminal_for_woocommerce_settings' => $gateway->options,
			)[ $key ] ?? $fallback );
			$gateway->probe_exception = \Stripe\Exception\AuthenticationException::factory( 'Invalid API Key provided: rk_live_****UtL3' );

			Functions\stubs(
				array(
					'__'       => function ( $text ) {
						return $text;
					},
					'esc_html' => function ( $text ) {
						return $text;
					},
				)
			);

			$method = new \ReflectionMethod( Gateway::class, 'check_key_status' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}
			$status = $method->invoke( $gateway, 'live' );

			$this->assertStringContainsString( 'Stripe rejected this restricted key (Invalid API Key provided: rk_live_****UtL3)', $status );
			$this->assertStringContainsString( 'Create a new restricted key', $status );
			$this->assertStringNotContainsString( 'verified: it can list Terminal readers', $status );
			$this->assertFalse( $gateway->webhook_called );
		}

		public function test_check_key_status_reports_restricted_key_without_terminal_permission(): void {
			$gateway = ( new \ReflectionClass( GatewayValidationTestDouble::class ) )->newInstanceWithoutConstructor();
			$gateway->options         = array(
				'secret_key' => 'rk_live_no_terminal',
			);
			Functions\when( 'get_option' )->alias( fn( $key, $fallback = array() ) => array(
				'home' => 'https://store.test', 'woocommerce_stripe_terminal_for_woocommerce_settings' => $gateway->options,
			)[ $key ] ?? $fallback );
			$gateway->probe_exception = \Stripe\Exception\PermissionException::factory( 'This API key does not have access to the terminal resource.' );

			Functions\stubs(
				array(
					'__'       => function ( $text ) {
						return $text;
					},
					'esc_html' => function ( $text ) {
						return $text;
					},
				)
			);

			$method = new \ReflectionMethod( Gateway::class, 'check_key_status' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}
			$status = $method->invoke( $gateway, 'live' );

			$this->assertStringContainsString( 'This restricted key cannot list Stripe Terminal readers', $status );
			$this->assertStringContainsString( 'set every Terminal permission and PaymentIntents to Write', $status );
			$this->assertFalse( $gateway->webhook_called );
		}

		/** Gateway supports refunds. */
		public function test_gateway_supports_refunds(): void {
			Functions\stubs(
				array(
					'__'         => function ( $text ) {
						return $text;
					},
					'add_action' => true,
					'is_ssl'     => true,
					'is_admin'   => false,
					'get_option' => array(),
				)
			);

			$this->assertTrue( ( new Gateway() )->supports( 'refunds' ) );
		}

		/**
		 * Resolve the refund charge reference in priority order.
		 *
		 * @dataProvider refund_charge_id_provider
		 * @param array  $meta Order metadata.
		 * @param string $expected_id Expected charge reference.
		 */
		public function test_process_refund_resolves_charge_id_in_priority_order( array $meta, string $expected_id ): void {
			$order   = $this->mock_refund_order( $meta );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )
				->once()
				->with(
					$expected_id,
					1050,
					array(
						'request_options' => array( 'idempotency_key' => 'stwc_refund_42_1050_2' ),
					)
				)
				->andReturn(
					array(
						'id'     => 're_123',
						'amount' => 1050,
						'status' => 'succeeded',
					)
				);
			$order->shouldReceive( 'add_order_note' )->once();

			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$this->assertTrue( $this->make_refund_gateway( $service )->process_refund( 42, 10.50 ) );
		}

		/** Refund charge id provider. */
		public function refund_charge_id_provider(): array {
			return array(
				'transaction before mutable terminal charge' => array(
					array(
						'_stripe_terminal_charge_id' => 'ch_terminal',
						'_transaction_id'            => 'ch_transaction',
						'_stripe_intent_id'           => 'pi_intent',
					),
					'ch_transaction',
				),
				'transaction fallback' => array(
					array( '_transaction_id' => 'ch_transaction' ),
					'ch_transaction',
				),
				'payment intent fallback' => array(
					array( '_stripe_intent_id' => 'pi_intent' ),
					'pi_intent',
				),
				'terminal payment intent fallback' => array(
					array( '_stripe_terminal_payment_intent_id' => 'pi_terminal' ),
					'pi_terminal',
				),
			);
		}

		/** Process refund converts zero decimal currency amount. */
		public function test_process_refund_converts_zero_decimal_currency_amount(): void {
			$order   = $this->mock_refund_order( array( '_stripe_terminal_charge_id' => 'ch_jpy' ), 'JPY' );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )->with( 'ch_jpy', 1250, \Mockery::type( 'array' ) )->once()->andReturn(
				array(
					'id'     => 're_jpy',
					'amount' => 1250,
					'status' => 'succeeded',
				)
			);
			$order->shouldReceive( 'add_order_note' )->once();

			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$this->assertTrue( $this->make_refund_gateway( $service )->process_refund( 42, 1250 ) );
		}

		/** Process refund returns error when order has no stripe payment id. */
		public function test_process_refund_returns_error_when_order_has_no_stripe_payment_id(): void {
			$order = $this->mock_refund_order( array() );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$result = $this->make_refund_gateway( \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class ) )
				->process_refund( 42, 10 );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertStringContainsString( 'no Stripe charge', $result->get_error_message() );
		}

		/** Process refund returns error when service is unavailable. */
		public function test_process_refund_returns_error_when_service_is_unavailable(): void {
			$order = $this->mock_refund_order( array() );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$result = $this->make_refund_gateway( null )->process_refund( 42, 10 );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'refund_service_unavailable', $result->get_error_code() );
		}

		/** Process refund returns error when order is missing. */
		public function test_process_refund_returns_error_when_order_is_missing(): void {
			Functions\when( 'wc_get_order' )->justReturn( false );
			Functions\when( '__' )->returnArg();

			$result = $this->make_refund_gateway( \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class ) )
				->process_refund( 42, 10 );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertStringContainsString( 'could not be found', $result->get_error_message() );
		}

		/** Process refund propagates service error unchanged. */
		public function test_process_refund_propagates_service_error_unchanged(): void {
			$order = $this->mock_refund_order( array( '_stripe_terminal_charge_id' => 'ch_error' ) );
			$error = new \WP_Error( 'stripe_error', 'Refund failed.' );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )->once()->andReturn( $error );
			Functions\when( 'wc_get_order' )->justReturn( $order );

			$this->assertSame( $error, $this->make_refund_gateway( $service )->process_refund( 42, 10 ) );
		}

		/** Process refund adds success note and passes accepted reason. */
		public function test_process_refund_adds_success_note_and_passes_accepted_reason(): void {
			$order   = $this->mock_refund_order( array( '_stripe_terminal_charge_id' => 'ch_full' ) );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )
				->with( 'ch_full', null, \Mockery::on( fn( $args ) => 'requested_by_customer' === $args['reason'] ) )
				->once()
				->andReturn(
					array(
						'id'     => 're_full',
						'amount' => 2500,
						'status' => 'succeeded',
					)
				);
			$order->shouldReceive( 'add_order_note' )
				->with( \Mockery::on( fn( $note ) => false !== strpos( $note, 're_full' ) && false !== strpos( $note, '25 USD' ) && false !== strpos( $note, 'succeeded' ) ) )
				->once();
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$this->assertTrue( $this->make_refund_gateway( $service )->process_refund( 42, null, 'requested_by_customer' ) );
		}

		/** Process refund stores free text reason in metadata and note. */
		public function test_process_refund_stores_free_text_reason_in_metadata_and_note(): void {
			$order   = $this->mock_refund_order( array( '_stripe_terminal_charge_id' => 'ch_reason' ) );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )
				->with( 'ch_reason', 500, \Mockery::on( fn( $args ) => array( 'reason' => 'Damaged item' ) === $args['metadata'] ) )
				->once()
				->andReturn(
					array(
						'id'     => 're_reason',
						'amount' => 500,
						'status' => 'succeeded',
					)
				);
			$order->shouldReceive( 'add_order_note' )->with( \Mockery::on( fn( $note ) => false !== strpos( $note, 'Damaged item' ) ) )->once();
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$this->assertTrue( $this->make_refund_gateway( $service )->process_refund( 42, 5, 'Damaged item' ) );
		}

		/** Process refund limits stripe metadata reason but preserves order note. */
		public function test_process_refund_limits_stripe_metadata_reason_but_preserves_order_note(): void {
			$reason  = str_repeat( 'a', 501 );
			$order   = $this->mock_refund_order( array( '_transaction_id' => 'ch_reason' ) );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )
				->with( 'ch_reason', 500, \Mockery::on( fn( $args ) => 500 === strlen( $args['metadata']['reason'] ) ) )
				->once()
				->andReturn(
					array(
						'id'     => 're_reason',
						'amount' => 500,
						'status' => 'succeeded',
					)
				);
			$order->shouldReceive( 'add_order_note' )->with( \Mockery::on( fn( $note ) => false !== strpos( $note, $reason ) ) )->once();
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$this->assertTrue( $this->make_refund_gateway( $service )->process_refund( 42, 5, $reason ) );
		}

		/** Process refund accepts pending refund as success. */
		public function test_process_refund_accepts_pending_refund_as_success(): void {
			$order   = $this->mock_refund_order( array( '_transaction_id' => 'ch_pending' ) );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )->once()->andReturn(
				array(
					'id'     => 're_pending',
					'amount' => 500,
					'status' => 'pending',
				)
			);
			$order->shouldReceive( 'add_order_note' )->with( \Mockery::on( fn( $note ) => false !== strpos( $note, 'pending' ) ) )->once();
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$this->assertTrue( $this->make_refund_gateway( $service )->process_refund( 42, 5 ) );
		}

		/**
		 * Reject terminal refund failures.
		 *
		 * @dataProvider refund_terminal_failure_status_provider
		 * @param string $status Stripe refund status.
		 */
		public function test_process_refund_returns_error_for_terminal_failure_statuses( string $status ): void {
			$order   = $this->mock_refund_order( array( '_transaction_id' => 'ch_failed' ) );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )->once()->andReturn(
				array(
					'id'     => 're_failed',
					'amount' => 500,
					'status' => $status,
				)
			);
			$order->shouldReceive( 'add_order_note' )->with( \Mockery::on( fn( $note ) => false !== strpos( $note, $status ) ) )->once();
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$result = $this->make_refund_gateway( $service )->process_refund( 42, 5 );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'refund_not_succeeded', $result->get_error_code() );
		}

		/** Refund terminal failure status provider. */
		public function refund_terminal_failure_status_provider(): array {
			return array(
				'failed'   => array( 'failed' ),
				'canceled' => array( 'canceled' ),
			);
		}

		/** Process refund selects key for original payment mode. */
		public function test_process_refund_selects_key_for_original_payment_mode(): void {
			$order           = $this->mock_refund_order( array( '_stripe_terminal_livemode' => 'yes' ) );
			$current_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$current_service->shouldNotReceive( 'refund_payment' );
			$gateway = $this->make_refund_gateway( $current_service );
			$gateway->options['secret_key'] = 'sk_live_original';
			Functions\when( 'get_option' )->alias( fn( $key, $fallback = array() ) => array(
				'home' => 'https://store.test', 'woocommerce_stripe_terminal_for_woocommerce_settings' => $gateway->options + array( 'test_mode' => 'yes' ),
			)[ $key ] ?? $fallback );
			$property = new \ReflectionProperty( Gateway::class, 'test_mode' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $gateway, true );
			Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => $value );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$result = $gateway->process_refund( 42, 5 );

			// refund_charge_not_found (not refund_service_unavailable) proves a
			// service was built from the live key for this order's mode.
			$this->assertSame( 'refund_charge_not_found', $result->get_error_code() );
			$property = new \ReflectionProperty( Gateway::class, 'stripe_service' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			// The gateway keeps its configured-mode service; the swap is call-scoped.
			$this->assertSame( $current_service, $property->getValue( $gateway ) );
		}

		/** Process refund explains interac reader requirement. */
		public function test_process_refund_explains_interac_reader_requirement(): void {
			$order   = $this->mock_refund_order( array( '_stripe_terminal_charge_id' => 'ch_interac' ) );
			$service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$service->shouldReceive( 'refund_payment' )->once()->andReturn( new \WP_Error( 'stripe_error', 'Interac refunds require an in-person refund.' ) );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( '__' )->returnArg();

			$result = $this->make_refund_gateway( $service )->process_refund( 42, 5 );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertStringContainsString( 'must be performed at the reader', $result->get_error_message() );
		}


		/** Process payment requires strict paid true from stripe api check. */
		public function test_process_payment_requires_strict_paid_true_from_stripe_api_check(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.

			$_POST['woocommerce_pay'] = '1';

			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'is_paid' )->andReturn( false );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_intent_id' )->andReturn( '' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_charge_id' )->andReturn( '' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_status' )->andReturn( '' );
			$order->shouldReceive( 'get_transaction_id' )->andReturn( 'ch_test' );
			$order->shouldReceive( 'set_transaction_id' )->never();
			$order->shouldReceive( 'payment_complete' )->never();

			$stripe_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$stripe_service->shouldReceive( 'check_payment_status_from_stripe' )
				->with( $order )
				->once()
				->andReturn(
					array(
						'charge'         => array(
							'id'   => 'ch_test',
							'paid' => 1,
						),
						'payment_intent' => array(
							'id'     => 'pi_test',
							'status' => 'succeeded',
						),
					)
				);

			$property = new \ReflectionProperty( Gateway::class, 'stripe_service' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $gateway, $stripe_service );

			Functions\stubs(
				array(
					'__'          => function ( $text ) {
						return $text;
					},
				)
			);
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( 'wc_add_notice' )->alias(
				function ( $message, $type ) {
					TestCase::assertSame( 'error', $type );
					TestCase::assertStringContainsString( 'No successful payment found', $message );
				}
			);

			$this->assertSame( array( 'result' => 'failure' ), $gateway->process_payment( 42 ) );
		}

		/** Process payment fails on order pay without terminal payment. */
		public function test_process_payment_fails_on_order_pay_without_terminal_payment(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.

			$_POST['woocommerce_pay'] = '1';

			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'is_paid' )->andReturn( false );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_intent_id' )->andReturn( '' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_charge_id' )->andReturn( '' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_status' )->andReturn( '' );
			$order->shouldReceive( 'get_checkout_payment_url' )->never();
			$order->shouldReceive( 'set_transaction_id' )->never();
			$order->shouldReceive( 'payment_complete' )->never();

			$property = new \ReflectionProperty( Gateway::class, 'stripe_service' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $gateway, null );

			Functions\stubs(
				array(
					'__' => function ( $text ) {
						return $text;
					},
				)
			);
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( 'wc_add_notice' )->alias(
				function ( $message, $type ) {
					TestCase::assertSame( 'error', $type );
					TestCase::assertStringContainsString( 'No successful payment found', $message );
				}
			);

			$this->assertSame( array( 'result' => 'failure' ), $gateway->process_payment( 42 ) );
		}

		/** Process payment completes order when terminal meta succeeded. */
		public function test_process_payment_completes_order_when_terminal_meta_succeeded(): void {
			$GLOBALS['wpdb'] = new \WCPOS\WooCommercePOS\StripeTerminal\Tests\Support\FakeWpdb();
			Functions\when( 'clean_post_cache' )->justReturn( null );
			Functions\when( 'wp_generate_uuid4' )->justReturn( 'uuid-test' );
			Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
			$gateway = new class() extends Gateway {
				/** Construct the test gateway. */
				public function __construct() {
					// Skip parent constructor; only exercise process_payment.
				}

				/**
				 * Return the test receipt URL.
				 *
				 * @param \WC_Order|null $order Order instance.
				 */
				public function get_return_url( $order = null ) {
					return 'https://example.test/checkout/order-received/42/';
				}
			};
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.

			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'is_paid' )->andReturn( false );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_intent_id' )->andReturn( 'pi_123' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_charge_id' )->andReturn( 'ch_123' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_status' )->andReturn( 'succeeded' );
			$order->shouldReceive( 'get_id' )->andReturn( 42 );
			$order->shouldReceive( 'get_payment_method' )->andReturn( 'stripe_terminal_for_woocommerce' );
			$order->shouldReceive( 'get_payment_method_title' )->andReturn( 'Stripe Terminal' );
			$order->shouldReceive( 'set_transaction_id' )->with( 'ch_123' )->once();
			$order->shouldReceive( 'payment_complete' )->with( 'ch_123' )->once();
			$order->shouldReceive( 'add_order_note' )->once();

			$property = new \ReflectionProperty( Gateway::class, 'stripe_service' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $gateway, null );

			Functions\stubs(
				array(
					'__' => function ( $text ) {
						return $text;
					},
				)
			);
			Functions\when( 'wc_get_order' )->justReturn( $order );

			$this->assertSame(
				array(
					'result'   => 'success',
					'redirect' => 'https://example.test/checkout/order-received/42/',
				),
				$gateway->process_payment( 42 )
			);
		}

		/**
		 * Prepare a submitted POS Terminal order-pay request.
		 *
		 * @param bool $is_pos_request Whether this is a POS checkout request.
		 * @return \Mockery\MockInterface
		 */
		private function prepare_paid_submission_request( bool $is_pos_request = true ) {
			$this->assertTrue(
				is_callable( array( Gateway::class, 'maybe_redirect_paid_order_submission' ) ),
				'Gateway must expose paid Terminal submission recovery.'
			);

			$_POST = array(
				'woocommerce_pay' => '1',
				'payment_method'  => 'stripe_terminal_for_woocommerce',
			);
			$_GET  = array(
				'key' => 'wc_order_key',
			);
			$GLOBALS['wp'] = (object) array(
				'query_vars' => array( 'order-pay' => 42 ),
			);

			$order = \Mockery::mock( \WC_Order::class );

			Functions\stubs(
				array(
					'wcpos_request'           => $is_pos_request,
					'wp_unslash'              => function ( $value ) {
						return $value;
					},
					'sanitize_text_field'     => function ( $value ) {
						return $value;
					},
					'absint'                  => function ( $value ) {
						return abs( (int) $value );
					},
					'wc_nocache_headers'      => true,
				)
			);
			Functions\when( 'wc_get_order' )->justReturn( $order );

			return $order;
		}

		/**
		 * Make refund gateway.
		 *
		 * @param \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService $service Stripe transport.
		 */
		private function make_refund_gateway( $service ): Gateway {
			$gateway  = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.
			$property = new \ReflectionProperty( Gateway::class, 'stripe_service' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $gateway, $service );

			return $gateway;
		}

		/**
		 * Mock refund order.
		 *
		 * @param array  $meta Order metadata.
		 * @param string $currency Currency code.
		 */
		private function mock_refund_order( array $meta, string $currency = 'USD' ) {
			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( $key ) => $meta[ $key ] ?? '' );
			$order->shouldReceive( 'get_currency' )->andReturn( $currency );
			$order->shouldReceive( 'get_refunds' )->andReturn( array( 'refund-1', 'refund-2' ) );

			return $order;
		}

		/** With Phone Order on, a transaction id Free copied from a Pro keypad leg is not evidence of an old-panel payment: nothing is recovered, nothing completed. */
		public function test_process_payment_does_not_recover_from_a_pro_leg_transaction_id(): void {
			$gateway = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->options['enable_moto'] = 'yes'; // The old panel: MOTO carve-out.

			$_POST['woocommerce_pay'] = '1';

			$order = \Mockery::mock( \WC_Order::class );
			$order->shouldReceive( 'is_paid' )->andReturn( false );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_intent_id' )->andReturn( '' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_charge_id' )->andReturn( '' );
			$order->shouldReceive( 'get_meta' )->with( '_stripe_terminal_payment_status' )->andReturn( '' );
			$order->shouldReceive( 'get_transaction_id' )->andReturn( 'pi_keypad' );
			$order->shouldReceive( 'payment_complete' )->never();
			\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array(
				array( 'method_id' => \WCPOS\WooCommercePOS\StripeTerminal\Settings::GATEWAY_ID, 'status' => 'captured', 'capture_mode' => 'server', 'provider_refs' => array( 'action' => 'pi_keypad', 'transaction_id' => 'pi_keypad' ) ),
			);

			$stripe_service = \Mockery::mock( \WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService::class );
			$stripe_service->shouldReceive( 'check_payment_status_from_stripe' )->never();
			$property = new \ReflectionProperty( Gateway::class, 'stripe_service' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $gateway, $stripe_service );

			Functions\stubs( array( '__' => function ( $text ) { return $text; } ) );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( 'wc_add_notice' )->justReturn( null );
			try {
				$this->assertSame( array( 'result' => 'failure' ), $gateway->process_payment( 42 ) );
			} finally {
				\WCPOS\WooCommercePOS\Payments\Contract\Ledger::$rows = array();
			}
		}
	}
}
