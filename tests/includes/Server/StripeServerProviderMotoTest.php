<?php
namespace WCPOS\WooCommercePOS\StripeTerminal\Tests\Server;
use Brain\Monkey\Functions;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Stripe_Server_Provider;
require_once __DIR__ . '/ServerTestCase.php';

/**
 * MOTO on the reader tile: a ticked row is keyed in on a MOTO-capable reader, or refused without a dispatch.
 * The checks run after the create, so a refusal goes through the dispatch-error tail: on a replay of the row
 * the first attempt's intent may be live or paid, and it is never retired.
 */
class StripeServerProviderMotoTest extends ServerTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['enable_moto'] = 'yes';
	}

	/**
	 * An order that must, or must not, be marked as a phone order.
	 *
	 * @param bool $marked      Whether the MOTO marker is expected.
	 * @param bool $save_throws Whether saving the marked order throws.
	 */
	private function order( bool $marked, bool $save_throws = false ): void {
		$order = \Mockery::mock();
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'get_order_number' )->andReturn( 'CUSTOM-42' );
		$order->shouldReceive( 'get_total' )->andReturn( '100.00' );
		if ( $marked ) {
			$order->shouldReceive( 'update_meta_data' )->once()->with( '_stripe_terminal_moto', 'yes' );
			$order->shouldReceive( 'add_order_note' )->once()->with( \Mockery::on( function ( $note ) {
				return is_string( $note ) && false !== strpos( $note, 'tmr_test' );
			} ) );
			$expect = $order->shouldReceive( 'save' )->once();
			if ( $save_throws ) {
				$expect->andThrow( new \RuntimeException( 'database gone' ) );
			}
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

	/** A reader whose current action is this row's intent. */
	private function holding( string $status = 'in_progress' ): array {
		return $this->ok(
			array(
				'id'          => 'tmr_test',
				'object'      => 'terminal.reader',
				'device_type' => 'stripe_s700',
				'action'      => array(
					'status'                 => $status,
					'process_payment_intent' => array( 'payment_intent' => 'pi_test' ),
				),
			)
		);
	}

	/** An answer Stripe did not give: a 5xx. */
	private function unanswered(): array {
		return array(
			'body'   => array(
				'error' => array(
					'type'    => 'api_error',
					'message' => 'boom',
				),
			),
			'status' => 500,
		);
	}

	private function assert_not_dispatched(): void {
		foreach ( $this->http->requests as $request ) {
			$this->assertStringEndsNotWith( '/process_payment_intent', $request['url'] );
		}
		$this->assertArrayNotHasKey( 'stwc_payment_dispatch_at', $this->options );
	}

	private function assert_not_cancelled(): void {
		foreach ( $this->http->requests as $request ) {
			$this->assertStringEndsNotWith( '/cancel', $request['url'] );
		}
	}

	private function moto_row( string $currency = 'USD', $value = true ): array {
		return $this->row( $currency ) + array( 'field_values' => array( 'moto' => $value ) );
	}

	/** @dataProvider eligible */
	public function test_moto_row_on_eligible_reader_creates_card_intent_and_processes_with_moto( string $type, string $currency, string $country ): void {
		$this->order( true );
		Functions\when( 'get_transient' )->justReturn( $country );
		$provider = $this->provider( array( $this->ok( $this->intent() ), $this->reader( $type ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$this->assertSame(
			array(
				'ref'        => 'pi_test',
				'expires_at' => null,
			),
			$provider->create_reader_action( $this->moto_row( $currency ), 'tmr_test' )
		);
		$this->assertCount( 3, $this->http->requests );
		$this->assertStringEndsWith( '/payment_intents', $this->http->requests[0]['url'] );
		$this->assertSame( array( 'card' ), $this->http->requests[0]['params']['allowed_payment_method_types'] );
		$this->assertSame( strtolower( $currency ), $this->http->requests[0]['params']['currency'] );
		$this->assertArrayNotHasKey( 'moto', $this->http->requests[0]['params'] );
		$this->assert_idempotency( 0, self::PAYMENT_ID );
		$this->assertSame( 'get', $this->http->requests[1]['method'] );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[1]['url'] );
		$this->assertEqualsWithDelta( time(), $this->options['stwc_payment_dispatch_at'], 1 );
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
	public function test_moto_row_on_ineligible_reader_is_refused_without_dispatch( string $type ): void {
		$this->order( false );
		$provider = $this->provider(
			array(
				$this->ok( $this->intent() ),
				$this->reader( $type ),
				$this->reader( $type ),
				$this->ok( $this->intent() ),
				$this->ok( $this->intent( array( 'status' => 'canceled' ) ) ),
			)
		);
		$this->assert_provider_error( $provider->create_reader_action( $this->moto_row(), 'tmr_test' ), 'stripe_moto_reader_unsupported', 400 );
		$this->assertCount( 5, $this->http->requests );
		$this->assertStringEndsWith( '/payment_intents', $this->http->requests[0]['url'] );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[1]['url'] );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[2]['url'] );
		$this->assertSame( 'get', $this->http->requests[3]['method'] );
		$this->assertStringEndsWith( '/payment_intents/pi_test', $this->http->requests[3]['url'] );
		$this->assertStringEndsWith( '/payment_intents/pi_test/cancel', $this->http->requests[4]['url'] );
		$this->assert_not_dispatched();
	}

	public function ineligible(): array {
		return array(
			'verifone_P400'         => array( 'verifone_P400' ),
			'simulated_wisepos_e'   => array( 'simulated_wisepos_e' ),
			'simulated_stripe_s700' => array( 'simulated_stripe_s700' ),
			'empty'                 => array( '' ),
		);
	}

	/** The refusal is definite only once Stripe confirmed the intent cancelled. */
	public function test_moto_refusal_whose_cancel_is_unconfirmed_is_not_a_400(): void {
		$this->order( false );
		$provider = $this->provider(
			array(
				$this->ok( $this->intent() ),
				$this->reader( 'verifone_P400' ),
				$this->reader( 'verifone_P400' ),
				$this->ok( $this->intent() ),
				$this->error( 'intent_invalid_state' ),
			)
		);
		$this->assert_provider_error( $provider->create_reader_action( $this->moto_row(), 'tmr_test' ), 'stripe_moto_reader_unsupported', 502 );
		$this->assertCount( 5, $this->http->requests );
		$this->assertStringEndsWith( '/payment_intents/pi_test/cancel', $this->http->requests[4]['url'] );
		$this->assert_not_dispatched();
	}

	/** A reader read Stripe did not answer proves nothing: the leg stays pending and the replay re-reads. */
	public function test_moto_reader_read_unanswered_keeps_the_leg_pending(): void {
		$this->order( false );
		$provider = $this->provider( array( $this->ok( $this->intent() ), $this->unanswered() ) );
		$error    = $provider->create_reader_action( $this->moto_row(), 'tmr_test' );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'stripe_moto_reader_unanswered', $error->get_error_code() );
		$this->assertTrue( $error->get_error_data()['indeterminate'] );
		$this->assertCount( 2, $this->http->requests );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[1]['url'] );
		$this->assert_not_dispatched();
		$this->assert_not_cancelled();
	}

	public function test_moto_row_whose_reader_cannot_be_read_is_not_dispatched(): void {
		$this->order( false );
		$provider = $this->provider(
			array(
				$this->ok( $this->intent() ),
				$this->error( 'resource_missing' ),
				$this->error( 'resource_missing' ),
				$this->ok( $this->intent() ),
				$this->ok( $this->intent( array( 'status' => 'canceled' ) ) ),
			)
		);
		$this->assert_provider_error( $provider->create_reader_action( $this->moto_row(), 'tmr_test' ), 'resource_missing', 400 );
		$this->assertCount( 5, $this->http->requests );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[1]['url'] );
		$this->assertStringEndsWith( '/payment_intents/pi_test/cancel', $this->http->requests[4]['url'] );
		$this->assert_not_dispatched();
	}

	public function test_moto_row_with_moto_disabled_is_refused(): void {
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['enable_moto'] = 'no';
		$this->order( false );
		$provider = $this->provider(
			array(
				$this->ok( $this->intent() ),
				$this->reader( 'stripe_s700' ),
				$this->ok( $this->intent() ),
				$this->ok( $this->intent( array( 'status' => 'canceled' ) ) ),
			)
		);
		$this->assert_provider_error( $provider->create_reader_action( $this->moto_row(), 'tmr_test' ), 'stripe_moto_disabled', 400 );
		// The create, then only the tail's reader read, intent read and cancel.
		$this->assertCount( 4, $this->http->requests );
		$this->assertStringEndsWith( '/payment_intents', $this->http->requests[0]['url'] );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test', $this->http->requests[1]['url'] );
		$this->assertStringEndsWith( '/payment_intents/pi_test', $this->http->requests[2]['url'] );
		$this->assertStringEndsWith( '/payment_intents/pi_test/cancel', $this->http->requests[3]['url'] );
		$this->assert_not_dispatched();
	}

	/**
	 * On a replay the first attempt's intent may already be on the reader: a refusal returns it, never retires it.
	 *
	 * @dataProvider replay_refusals
	 */
	public function test_moto_refusal_on_replay_returns_the_live_intent( string $enable_moto, array $responses ): void {
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['enable_moto'] = $enable_moto;
		$this->order( true );
		$provider = $this->provider( array_merge( array( $this->ok( $this->intent() ) ), $responses, array( $this->holding() ) ) );
		$this->assertSame(
			array(
				'ref'        => 'pi_test',
				'expires_at' => null,
			),
			$provider->create_reader_action( $this->moto_row(), 'tmr_test' )
		);
		$this->assertCount( 2 + count( $responses ), $this->http->requests );
		$this->assert_not_dispatched();
		$this->assert_not_cancelled();
	}

	public function replay_refusals(): array {
		return array(
			'moto turned off'       => array( 'no', array() ),
			'reader now ineligible' => array( 'yes', array( $this->reader( 'verifone_P400' ) ) ),
		);
	}

	/** On a replay the first attempt's intent may already be paid: the refusal returns it for polling. */
	public function test_moto_refusal_on_replay_returns_the_paid_intent(): void {
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['enable_moto'] = 'no';
		$this->order( true );
		$provider = $this->provider(
			array(
				$this->ok( $this->intent() ),
				$this->reader( 'stripe_s700' ),
				$this->ok(
					$this->intent(
						array(
							'status'          => 'succeeded',
							'amount_received' => 1250,
						)
					)
				),
			)
		);
		$this->assertSame(
			array(
				'ref'        => 'pi_test',
				'expires_at' => null,
			),
			$provider->create_reader_action( $this->moto_row(), 'tmr_test' )
		);
		$this->assertCount( 3, $this->http->requests );
		$this->assert_not_dispatched();
		$this->assert_not_cancelled();
	}

	/** A dispatch error while the reader holds the intent returns the ref, and the order is still marked. */
	public function test_moto_marker_written_when_dispatch_answer_was_lost(): void {
		$this->order( true );
		$provider = $this->provider( array( $this->ok( $this->intent() ), $this->reader( 'stripe_s700' ), $this->error( 'reader_busy' ), $this->holding() ) );
		$this->assertSame(
			array(
				'ref'        => 'pi_test',
				'expires_at' => null,
			),
			$provider->create_reader_action( $this->moto_row(), 'tmr_test' )
		);
		$this->assertStringEndsWith( '/process_payment_intent', $this->http->requests[2]['url'] );
		$this->assertCount( 4, $this->http->requests );
		$this->assert_not_cancelled();
	}

	/** Bookkeeping that fails after a dispatch must not cancel the intent on the reader. */
	public function test_moto_marker_failure_does_not_cancel(): void {
		$this->order( true, true );
		$provider = $this->provider( array( $this->ok( $this->intent() ), $this->reader( 'stripe_s700' ), $this->ok( array( 'id' => 'tmr_test' ) ) ) );
		$this->assertSame(
			array(
				'ref'        => 'pi_test',
				'expires_at' => null,
			),
			$provider->create_reader_action( $this->moto_row(), 'tmr_test' )
		);
		$this->assertCount( 3, $this->http->requests );
		$this->assert_not_cancelled();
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
				$this->ok( $this->intent() ),
				$this->reader( 'stripe_s700' ),
				$this->error(),
				$this->ok( array( 'id' => 'tmr_test', 'action' => null ) ),
				$this->ok( $this->intent() ),
				$this->ok( $this->intent( array( 'status' => 'canceled' ) ) ),
			)
		);
		$this->assert_provider_error( $provider->create_reader_action( $this->moto_row(), 'tmr_test' ), 'card_declined' );
		$this->assertSame( array( 'card' ), $this->http->requests[0]['params']['allowed_payment_method_types'] );
		$this->assertStringEndsWith( '/payment_intents/pi_test/cancel', $this->http->requests[5]['url'] );
		$this->assertCount( 6, $this->http->requests );
	}

	/** Stripe's answer when the account has no MOTO access: process_config[moto] is an unknown parameter. */
	private function moto_not_enabled(): array {
		return array(
			'body'   => array(
				'error' => array(
					'type'    => 'invalid_request_error',
					'code'    => 'parameter_unknown',
					'param'   => 'process_config[moto]',
					'message' => 'Received unknown parameter: process_config[moto]',
				),
			),
			'status' => 400,
		);
	}

	/** The account cannot take MOTO: once the intent is cancelled the refusal is definite, with a plain message. */
	public function test_moto_not_enabled_dispatch_answers_400_once_cancelled(): void {
		$this->order( false );
		$provider = $this->provider(
			array(
				$this->ok( $this->intent() ),
				$this->reader( 'stripe_s700' ),
				$this->moto_not_enabled(),
				$this->ok( array( 'id' => 'tmr_test', 'action' => null ) ),
				$this->ok( $this->intent() ),
				$this->ok( $this->intent( array( 'status' => 'canceled' ) ) ),
			)
		);
		$error = $provider->create_reader_action( $this->moto_row(), 'tmr_test' );
		$this->assert_provider_error( $error, 'stripe_moto_not_enabled', 400 );
		$this->assertSame(
			'Phone orders (MOTO) are not enabled on this Stripe account. Ask Stripe support to turn on MOTO payments, then try again.',
			$error->get_error_message()
		);
		$this->assertArrayNotHasKey( 'indeterminate', $error->get_error_data() );
		$this->assertCount( 6, $this->http->requests );
		$this->assertStringEndsWith( '/terminal/readers/tmr_test/process_payment_intent', $this->http->requests[2]['url'] );
		$this->assertStringEndsWith( '/payment_intents/pi_test/cancel', $this->http->requests[5]['url'] );
	}

	/** Without a confirmed cancel the intent may still be paid: the leg keeps the 502. */
	public function test_moto_not_enabled_dispatch_whose_cancel_did_not_land_keeps_502(): void {
		$this->order( false );
		$provider = $this->provider(
			array(
				$this->ok( $this->intent() ),
				$this->reader( 'stripe_s700' ),
				$this->moto_not_enabled(),
				$this->ok( array( 'id' => 'tmr_test', 'action' => null ) ),
				$this->ok( $this->intent() ),
				\Stripe\Exception\ApiConnectionException::factory( 'Connection lost' ),
			)
		);
		$error = $provider->create_reader_action( $this->moto_row(), 'tmr_test' );
		$this->assert_provider_error( $error, 'stripe_moto_not_enabled' );
		$this->assertArrayNotHasKey( 'indeterminate', $error->get_error_data() );
		$this->assertCount( 6, $this->http->requests );
		$this->assertStringEndsWith( '/payment_intents/pi_test/cancel', $this->http->requests[5]['url'] );
	}
}
