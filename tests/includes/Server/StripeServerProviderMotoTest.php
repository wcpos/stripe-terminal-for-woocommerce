<?php
namespace WCPOS\WooCommercePOS\StripeTerminal\Tests\Server;
use Brain\Monkey\Functions;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Stripe_Server_Provider;
require_once __DIR__ . '/ServerTestCase.php';

/** MOTO on the reader tile: a ticked row is keyed in on a MOTO-capable reader, or refused before any create. */
class StripeServerProviderMotoTest extends ServerTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['enable_moto'] = 'yes';
	}

	/**
	 * An order that must, or must not, be marked as a phone order.
	 *
	 * @param bool $marked Whether the MOTO marker is expected.
	 */
	private function order( bool $marked ): void {
		$order = \Mockery::mock();
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'get_order_number' )->andReturn( 'CUSTOM-42' );
		$order->shouldReceive( 'get_total' )->andReturn( '100.00' );
		if ( $marked ) {
			$order->shouldReceive( 'update_meta_data' )->once()->with( '_stripe_terminal_moto', 'yes' );
			$order->shouldReceive( 'add_order_note' )->once()->with( \Mockery::on( function ( $note ) {
				return is_string( $note ) && false !== strpos( $note, 'tmr_test' );
			} ) );
			$order->shouldReceive( 'save' )->once();
		} else {
			$order->shouldNotReceive( 'update_meta_data' );
			$order->shouldNotReceive( 'add_order_note' );
			$order->shouldNotReceive( 'save' );
		}
		Functions\when( 'wc_get_order' )->justReturn( $order );
	}

	private function reader( string $type ): array {
		return $this->ok(
			array(
				'id'          => 'tmr_test',
				'object'      => 'terminal.reader',
				'device_type' => $type,
				'status'      => 'online',
				'action'      => null,
			)
		);
	}

	private function moto_row( string $currency = 'USD', $value = true ): array {
		return $this->row( $currency ) + array( 'field_values' => array( 'moto' => $value ) );
	}

	/** @dataProvider eligible */
	public function test_moto_row_on_eligible_reader_creates_card_intent_and_processes_with_moto( string $type, string $currency, string $country ): void {
		$this->order( true );
		Functions\when( 'get_transient' )->justReturn( $country );
		$provider = $this->provider( array( $this->reader( $type ), $this->ok( $this->intent() ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$this->assertSame(
			array(
				'ref'        => 'pi_test',
				'expires_at' => null,
			),
			$provider->create_reader_action( $this->moto_row( $currency ), 'tmr_test' )
		);
		$this->assertCount( 3, $this->http->requests );
		$this->assertSame( 'get', $this->http->requests[0]['method'] );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[0]['url'] );
		$this->assertStringEndsWith( '/payment_intents', $this->http->requests[1]['url'] );
		$this->assertSame( array( 'card' ), $this->http->requests[1]['params']['allowed_payment_method_types'] );
		$this->assertSame( strtolower( $currency ), $this->http->requests[1]['params']['currency'] );
		$this->assertArrayNotHasKey( 'moto', $this->http->requests[1]['params'] );
		$this->assert_idempotency( 1, self::PAYMENT_ID );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test/process_payment_intent', $this->http->requests[2]['url'] );
		$this->assertSame(
			array(
				'payment_intent' => 'pi_test',
				'process_config' => array(
					'enable_customer_cancellation' => 'true',
					'moto'                         => 'true',
				),
			),
			$this->http->requests[2]['params']
		);
	}

	public function eligible(): array {
		$sets = array();
		foreach ( Stripe_Server_Provider::MOTO_DEVICE_TYPES as $type ) {
			$sets[ $type . ' USD' ] = array( $type, 'USD', 'US' );
			$sets[ $type . ' CAD' ] = array( $type, 'CAD', 'CA' );
		}
		return $sets;
	}

	/** @dataProvider ineligible */
	public function test_moto_row_on_ineligible_reader_is_refused_before_any_create( string $type ): void {
		$this->order( false );
		$provider = $this->provider( array( $this->reader( $type ), $this->ok( $this->intent() ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$error    = $provider->create_reader_action( $this->moto_row(), 'tmr_test' );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'stripe_moto_reader_unsupported', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertCount( 1, $this->http->requests );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[0]['url'] );
	}

	public function ineligible(): array {
		return array(
			'verifone_P400'         => array( 'verifone_P400' ),
			'simulated_wisepos_e'   => array( 'simulated_wisepos_e' ),
			'simulated_stripe_s700' => array( 'simulated_stripe_s700' ),
			'empty'                 => array( '' ),
		);
	}

	public function test_moto_row_whose_reader_cannot_be_read_is_not_created(): void {
		$this->order( false );
		$provider = $this->provider( array( $this->error( 'resource_missing' ), $this->ok( $this->intent() ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$this->assert_provider_error( $provider->create_reader_action( $this->moto_row(), 'tmr_test' ), 'resource_missing', 502 );
		$this->assertCount( 1, $this->http->requests );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[0]['url'] );
	}

	public function test_moto_row_with_moto_disabled_is_refused(): void {
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['enable_moto'] = 'no';
		$this->order( false );
		$provider = $this->provider( array( $this->reader( 'stripe_s700' ), $this->ok( $this->intent() ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$error    = $provider->create_reader_action( $this->moto_row(), 'tmr_test' );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'stripe_moto_disabled', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertCount( 0, $this->http->requests );
	}

	/**
	 * Only a literal `true` is MOTO; anything else takes today's card-present path.
	 *
	 * @dataProvider not_true
	 */
	public function test_false_moto_value_is_card_present( $value ): void {
		$this->order( false );
		$provider = $this->provider( array( $this->ok( $this->intent() ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$this->assertSame(
			array(
				'ref'        => 'pi_test',
				'expires_at' => null,
			),
			$provider->create_reader_action( $this->moto_row( 'USD', $value ), 'tmr_test' )
		);
		$this->assertCount( 2, $this->http->requests );
		$this->assertSame(
			array(
				'amount'                       => 1250,
				'currency'                     => 'usd',
				'description'                  => 'Order #CUSTOM-42',
				'metadata'                     => array(
					'order_id'         => '42',
					'wcpos_payment_id' => self::PAYMENT_ID,
					'wcpos_reader'     => 'tmr_test',
				),
				'capture_method'               => 'automatic',
				'allowed_payment_method_types' => array( 'card_present' ),
			),
			$this->http->requests[0]['params']
		);
		$this->assertSame(
			array(
				'payment_intent' => 'pi_test',
				'process_config' => array( 'enable_customer_cancellation' => 'true' ),
			),
			$this->http->requests[1]['params']
		);
	}

	public function not_true(): array {
		return array(
			'false'       => array( false ),
			'string true' => array( 'true' ),
			'int 1'       => array( 1 ),
		);
	}

	public function test_receipt_reads_card_details_of_a_moto_charge(): void {
		$result = Stripe_Server_Provider::normalize(
			$this->intent(
				array(
					'status'          => 'succeeded',
					'amount_received' => 1250,
					'latest_charge'   => array(
						'id'                     => 'ch_moto',
						'object'                 => 'charge',
						'payment_method_details' => array(
							'type' => 'card',
							'card' => array(
								'brand'   => 'mastercard',
								'last4'   => '4444',
								'funding' => 'debit',
							),
						),
					),
				)
			)
		);
		$this->assertSame( 'completed', $result['status'] );
		$this->assertSame(
			array(
				'card_brand'    => 'mastercard',
				'card_last4'    => '4444',
				'card_funding'  => 'debit',
				'stripe_charge' => 'ch_moto',
			),
			$result['receipt']
		);
	}

	public function test_moto_dispatch_failure_writes_no_marker(): void {
		$this->order( false );
		$provider = $this->provider(
			array(
				$this->reader( 'stripe_s700' ),
				$this->ok( $this->intent() ),
				$this->error(),
				$this->ok( array( 'id' => 'tmr_test', 'action' => null ) ),
				$this->ok( $this->intent() ),
				$this->ok( $this->intent( array( 'status' => 'canceled' ) ) ),
			)
		);
		$this->assert_provider_error( $provider->create_reader_action( $this->moto_row(), 'tmr_test' ), 'card_declined' );
		$this->assertSame( array( 'card' ), $this->http->requests[1]['params']['allowed_payment_method_types'] );
		$this->assertStringEndsWith( '/payment_intents/pi_test/cancel', $this->http->requests[5]['url'] );
		$this->assertCount( 6, $this->http->requests );
	}
}
