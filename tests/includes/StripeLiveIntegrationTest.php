<?php
/**
 * Stripe and request-contract smoke tests.
 *
 * Stripe tests intentionally hit Stripe's real test-mode API when
 * STWC_STRIPE_TEST_SECRET_KEY is available. They skip otherwise.
 */

namespace WCPOS\WooCommercePOS\StripeTerminal\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WCPOS\WooCommercePOS\StripeTerminal\AjaxHandler;
use WCPOS\WooCommercePOS\StripeTerminal\StripeTerminalService;

/**
 * @coversNothing
 */
class StripeLiveIntegrationTest extends TestCase {
	/**
	 * Stripe test secret key loaded from environment or local ignored env file.
	 *
	 * @var string
	 */
	private $secret_key;

	/**
	 * @var string|false
	 */
	private $previous_secret_key_env = false;

	/**
	 * @var bool
	 */
	private $previous_secret_key_superglobal_exists = false;

	/**
	 * @var string|null
	 */
	private $previous_secret_key_superglobal;

	protected function setUp(): void {
		parent::setUp();

		$this->previous_secret_key_env                = getenv( 'STWC_STRIPE_TEST_SECRET_KEY' );
		$this->previous_secret_key_superglobal_exists = array_key_exists( 'STWC_STRIPE_TEST_SECRET_KEY', $_ENV );
		$this->previous_secret_key_superglobal        = $this->previous_secret_key_superglobal_exists ? $_ENV['STWC_STRIPE_TEST_SECRET_KEY'] : null;
	}

	public function test_invalid_ajax_nonce_returns_invalid_request_before_payment_validation(): void {
		$original_post = $_POST;

		Monkey\setUp();
		try {
			$_POST = array(
				'nonce'     => 'invalid_nonce',
				'order_id'  => '42',
				'amount'    => '1234',
				'reader_id' => 'tmr_test_reader',
			);

			Functions\stubs(
				array(
					'add_action'          => true,
					'get_option'          => array(),
					'absint'              => function ( $value ) {
						return abs( (int) $value );
					},
					'sanitize_text_field' => function ( $value ) {
						return $value;
					},
					'wp_unslash'          => function ( $value ) {
						return $value;
					},
				)
			);
			$order = \Mockery::mock( 'WC_Order' );
			$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_test' );
			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( 'check_ajax_referer' )->justReturn( false );
			Functions\when( 'wp_send_json_error' )->alias(
				function ( $data = null ) {
					throw new StripeLiveJsonErrorSentinel( $data );
				}
			);

			$handler = new AjaxHandler();

			try {
				$handler->create_payment_intent();
				$this->fail( 'Expected invalid nonce to return a JSON error.' );
			} catch ( StripeLiveJsonErrorSentinel $error ) {
				$this->assertSame( 'Security token expired or invalid. Please refresh or reopen the POS checkout and try again.', $error->data );
			}
		} finally {
			$_POST = $original_post;
			\Mockery::close();
			Monkey\tearDown();
		}
	}

	public function test_creates_terminal_connection_token_against_stripe_test_mode(): void {
		$this->require_stripe_test_key();

		$token = \Stripe\Terminal\ConnectionToken::create();

		$this->assertIsString( $token->secret );
		$this->assertStringStartsWith( 'pst_test_', $token->secret );
	}

	public function test_creates_card_present_payment_intent_against_stripe_test_mode(): void {
		$this->require_stripe_test_key();

		$payment_intent = \Stripe\PaymentIntent::create(
			array(
				'amount'                       => 1234,
				'currency'                     => 'usd',
				'allowed_payment_method_types' => array( 'card_present' ),
				'capture_method'               => 'manual',
				'description'                  => 'STWC live integration smoke test',
				'metadata'                     => array(
					'stwc_test' => 'stripe_live_integration',
				),
			)
		);

		$this->assertStringStartsWith( 'pi_', $payment_intent->id );
		$this->assertSame( 1234, $payment_intent->amount );
		$this->assertSame( 'usd', $payment_intent->currency );
		$this->assertSame( array( 'card_present' ), $payment_intent->payment_method_types );
		$this->assertIsString( $payment_intent->client_secret );
		$this->assertStringContainsString( '_secret_', $payment_intent->client_secret );
	}

	public function test_refunds_confirmed_payment_intent_against_stripe_test_mode(): void {
		$this->require_stripe_test_key();

		Monkey\setUp();
		try {
			$payment_intent = \Stripe\PaymentIntent::create(
				array(
					'amount'                       => 1234,
					'currency'                     => 'usd',
					'allowed_payment_method_types' => array( 'card' ),
					'payment_method'               => 'pm_card_visa',
					'confirm'                      => true,
					'description'                  => 'STWC live integration refund smoke test',
					'metadata'                     => array(
						'stwc_test' => 'stripe_live_integration',
					),
				)
			);
			$this->assertSame( 'succeeded', $payment_intent->status );

			$service = new StripeTerminalService( $this->secret_key );
			$refund  = $service->refund_payment(
				$payment_intent->id,
				null,
				array(
					'request_options' => array(
						'idempotency_key' => 'stwc-smoke-refund-' . $payment_intent->id,
					),
				)
			);

			if ( is_wp_error( $refund ) ) {
				$this->fail( 'refund_payment returned WP_Error: ' . $refund->get_error_message() );
			}

			$this->assertStringStartsWith( 're_', $refund['id'] );
			$this->assertSame( 1234, $refund['amount'] );
			$this->assertContains( $refund['status'], array( 'succeeded', 'pending' ) );
		} finally {
			Monkey\tearDown();
		}
	}

	/**
	 * Probes whether Stripe test mode accepts a MOTO process call; logs the answer.
	 */
	public function test_moto_process_against_stripe_test_mode(): void {
		$this->require_stripe_test_key();

		$balance = \Stripe\Balance::retrieve();
		$this->assertFalse( $balance->livemode, 'Refusing MOTO probe: key is not test mode.' );

		$created        = array();
		$report         = array();
		$cleanup_errors = array();
		$permission     = null;
		try {
			try {
				$location  = \Stripe\Terminal\Location::create(
					array(
						'display_name' => 'STWC MOTO probe',
						'address'      => array(
							'line1'       => '510 Townsend St',
							'city'        => 'San Francisco',
							'state'       => 'CA',
							'postal_code' => '94103',
							'country'     => 'US',
						),
					)
				);
				$created[] = $location;
				$reader    = \Stripe\Terminal\Reader::create(
					array(
						'registration_code' => 'simulated-wpe',
						'location'          => $location->id,
						'label'             => 'STWC MOTO probe',
					)
				);
				$created[] = $reader;
			} catch ( \Stripe\Exception\PermissionException $e ) {
				$permission = sprintf( 'permission: %s HTTP %s: %s', $e->getStripeCode() ?? 'none', $e->getHttpStatus(), $e->getMessage() );
				$report[]   = $permission;
			}

			if ( null === $permission ) {
				$intent    = \Stripe\PaymentIntent::create(
					array(
						'amount'                       => 1000,
						'currency'                     => 'usd',
						'allowed_payment_method_types' => array( 'card' ),
						'capture_method'               => 'manual',
						'description'                  => 'STWC MOTO probe',
						'metadata'                     => array( 'stwc_test' => 'moto_probe' ),
					)
				);
				$created[] = $intent;
				try {
					$reader->processPaymentIntent(
						array(
							'payment_intent' => $intent->id,
							'process_config' => array( 'moto' => true ),
						)
					);
					$report[] = sprintf( '%s: process ACCEPTED action=%s', $reader->device_type, $reader->action->status ?? 'none' );
				} catch ( \Stripe\Exception\ApiErrorException $e ) {
					$report[] = sprintf( '%s: process REFUSED code=%s decline=%s HTTP %s: %s', $reader->device_type, $e->getStripeCode() ?? 'none', $e->getError()->decline_code ?? 'none', $e->getHttpStatus(), $e->getMessage() );
				}
			}
		} finally {
			foreach ( array_reverse( $created ) as $object ) {
				try {
					if ( $object instanceof \Stripe\PaymentIntent ) {
						$object->cancel();
					} else {
						$object->delete();
					}
				} catch ( \Throwable $e ) {
					$cleanup_errors[] = 'cleanup failed ' . $object->id . ': ' . $e->getMessage();
				}
			}
		}

		fwrite( STDERR, "\nSTWC MOTO PROBE: " . implode( ' | ', $report ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		if ( ! empty( $cleanup_errors ) ) {
			$this->fail( implode( '; ', $cleanup_errors ) );
		}
		if ( null !== $permission ) {
			$this->markTestIncomplete( $permission );
		}
		$this->assertCount( 1, preg_grep( '/^[^:]+: process (ACCEPTED|REFUSED)/', $report ) );
	}

	private function require_stripe_test_key(): void {
		$this->load_local_env_file();

		$this->secret_key = (string) getenv( 'STWC_STRIPE_TEST_SECRET_KEY' );
		if ( '' === $this->secret_key ) {
			$this->markTestSkipped( 'STWC_STRIPE_TEST_SECRET_KEY is not set.' );
		}

		$this->assertStringStartsWith( 'sk_test_', $this->secret_key, 'Stripe integration tests must use a test-mode secret key.' );
		\Stripe\Stripe::setApiKey( $this->secret_key );
	}

	protected function tearDown(): void {
		\Stripe\Stripe::setApiKey( '' );

		if ( false === $this->previous_secret_key_env ) {
			putenv( 'STWC_STRIPE_TEST_SECRET_KEY' );
		} else {
			putenv( 'STWC_STRIPE_TEST_SECRET_KEY=' . $this->previous_secret_key_env );
		}

		if ( $this->previous_secret_key_superglobal_exists ) {
			$_ENV['STWC_STRIPE_TEST_SECRET_KEY'] = $this->previous_secret_key_superglobal;
		} else {
			unset( $_ENV['STWC_STRIPE_TEST_SECRET_KEY'] );
		}

		parent::tearDown();
	}

	private function load_local_env_file(): void {
		$env_file = dirname( __DIR__, 2 ) . '/.env.local';
		if ( ! is_readable( $env_file ) ) {
			return;
		}

		$lines = file( $env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( false === $lines ) {
			return;
		}

		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] || false === strpos( $line, '=' ) ) {
				continue;
			}

			list( $name, $value ) = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 'STWC_STRIPE_TEST_SECRET_KEY' !== $name || false !== getenv( $name ) ) {
				continue;
			}

			$value = trim( $value, "\"'" );
			putenv( $name . '=' . $value );
			$_ENV[ $name ] = $value;
		}
	}
}

class StripeLiveJsonErrorSentinel extends \Error {
	/**
	 * @var mixed
	 */
	public $data;

	public function __construct( $data = null ) {
		$this->data = $data;
		parent::__construct( 'wp_send_json_error' );
	}
}
