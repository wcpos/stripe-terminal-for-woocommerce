<?php
namespace WCPOS\WooCommercePOS\StripeTerminal\Tests\Server;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Stripe_Server_Provider;
require_once __DIR__ . '/ServerTestCase.php';
class StripeServerProviderRefundTest extends ServerTestCase {
	/** A mode-less row keeps the gateway mode on its refund record. */
	public function test_refund_on_a_row_without_a_mode_stamps_the_mode_on_the_record(): void {
		$refund = \Mockery::mock( 'WC_Order_Refund' );
		$refund->shouldReceive( 'get_meta' )->with( Stripe_Server_Provider::REFUND_MODE_META )->andReturn( '' );
		$refund->shouldReceive( 'update_meta_data' )->once()->with( Stripe_Server_Provider::REFUND_MODE_META, 'test' );
		$refund->shouldReceive( 'save' )->once();
		$this->orders[123] = $refund;
		$provider = $this->provider( array( $this->ok( array( 'id' => 're_test', 'status' => 'succeeded' ) ) ) );
		$this->assertSame( 'succeeded', $provider->refund( $this->row(), 123, '2.50' )['status'] );
		$this->assertContains( 'Authorization: Bearer sk_test_fake', $this->http->requests[0]['headers'] );
	}

	/** A record already stamped (an earlier leg of the same refund) sets the key, the mode re-stamped and the re-ask's mode alike, whatever the gateway is in now. */
	public function test_a_stamped_record_sets_the_key_and_the_mode_on_a_row_without_one(): void {
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['secret_key'] = 'sk_live_fake';
		$refund = \Mockery::mock( 'WC_Order_Refund' );
		$refund->shouldReceive( 'get_meta' )->with( Stripe_Server_Provider::REFUND_MODE_META )->andReturn( 'live' );
		$refund->shouldReceive( 'update_meta_data' )->once()->with( Stripe_Server_Provider::REFUND_MODE_META, 'live' );
		$refund->shouldReceive( 'save' )->once();
		$this->orders[123] = $refund;
		$provider          = $this->provider( array( new \Stripe\Exception\ApiConnectionException( 'timed out' ) ) );
		$this->assertSame( array( 'status' => 'pending', 'provider_ref' => null ), $provider->refund( $this->row(), 123, '2.50' ) );
		$this->assertContains( 'Authorization: Bearer sk_live_fake', $this->http->requests[0]['headers'] );
		$this->assertSame( 'live', $this->scheduled[0]['args'][0]['mode'] );
	}

	/** A row's own mode needs no stamp. */
	public function test_refund_on_a_row_with_a_mode_does_not_stamp_the_record(): void {
		$refund = \Mockery::mock( 'WC_Order_Refund' );
		$refund->shouldNotReceive( 'update_meta_data' );
		$refund->shouldNotReceive( 'save' );
		$this->orders[123] = $refund;
		$row = $this->row();
		$row['provider_refs']['stripe_mode'] = 'test';
		$provider = $this->provider( array( $this->ok( array( 'id' => 're_test', 'status' => 'succeeded' ) ) ) );
		$this->assertSame( 'succeeded', $provider->refund( $row, 123, '2.50' )['status'] );
	}

	/** A missing refund record does not block the create. */
	public function test_refund_on_a_row_without_a_mode_and_without_a_record_still_posts(): void {
		$provider = $this->provider( array( $this->ok( array( 'id' => 're_test', 'status' => 'succeeded' ) ) ) );
		$this->assertSame( 'succeeded', $provider->refund( $this->row(), 123, '2.50' )['status'] );
		$this->assertCount( 1, $this->http->requests );
		$this->assertSame( 'post', $this->http->requests[0]['method'] );
	}

	/** The stamp is saved before a create whose answer never arrives. */
	public function test_unanswered_create_stamps_the_mode_before_the_post(): void {
		$refund = \Mockery::mock( 'WC_Order_Refund' );
		$refund->shouldReceive( 'get_meta' )->with( Stripe_Server_Provider::REFUND_MODE_META )->andReturn( '' );
		$refund->shouldReceive( 'update_meta_data' )->once()->with( Stripe_Server_Provider::REFUND_MODE_META, 'test' )->ordered();
		$requests_at_save = null;
		$refund->shouldReceive( 'save' )->once()->ordered()->andReturnUsing( function () use ( &$requests_at_save ) {
			$requests_at_save = count( $this->http->requests );
		} );
		$this->orders[123] = $refund;
		$provider = $this->provider( array( new \Stripe\Exception\ApiConnectionException( 'timed out' ) ) );
		$this->assertSame( array( 'status' => 'pending', 'provider_ref' => null ), $provider->refund( $this->row(), 123, '2.50' ) );
		$this->assertSame( 0, $requests_at_save );
		$this->assertCount( 1, $this->http->requests );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( 'test', $this->scheduled[0]['args'][0]['mode'] );
	}

	/** @dataProvider statuses */
	public function test_refund_payload_and_status( string $stripe_status, string $expected ): void {
		$provider = $this->provider(
			array(
				$this->ok(
					array(
						'id'     => 're_test',
						'status' => $stripe_status,
					)
				),
			)
		);
		$this->assertSame(
			array(
				'status'       => $expected,
				'provider_ref' => 're_test',
			),
			$provider->refund( $this->row(), 123, '2.50' )
		);
		$this->assertSame(
			array(
				'payment_intent' => 'pi_test',
				'amount'         => 250,
				'metadata'       => array(
					'wcpos_payment_id' => self::PAYMENT_ID,
					'wcpos_refund_id'  => '123',
				),
			),
			$this->http->requests[0]['params']
		);
		$this->assert_idempotency( 0, 'wcpos_refund_' . self::PAYMENT_ID . '_123' );
	}

	public function statuses(): array {
		return array( array( 'succeeded', 'succeeded' ), array( 'pending', 'pending' ), array( 'requires_action', 'pending' ), array( 'failed', 'failed' ), array( 'canceled', 'failed' ) );
	}


	/**
	 * Stripe did not answer the create: pending with no reference (the record stands), and the same
	 * request is queued to be sent again under the same key.
	 *
	 * @dataProvider unanswered_creates
	 */
	public function test_unanswered_create_is_pending_and_re_sent( $response ): void {
		$provider = $this->provider( array( $response ) );
		$this->assertSame( array( 'status' => 'pending', 'provider_ref' => null ), $provider->refund( $this->row(), 123, '2.50' ) );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( \WCPOS\WooCommercePOS\StripeTerminal\Server\Refund_Reask::HOOK, $this->scheduled[0]['hook'] );
		$this->assertEqualsWithDelta( time() + \WCPOS\WooCommercePOS\StripeTerminal\Server\Refund_Reask::DELAYS[0], $this->scheduled[0]['timestamp'], 5 );
		$request = $this->scheduled[0]['args'][0];
		$this->assertEqualsWithDelta( time(), $request['requested_at'], 5 );
		unset( $request['requested_at'] );
		$this->assertSame(
			array(
				'payment'   => 'pi_test',
				'amount'    => 250,
				'metadata'  => array( 'wcpos_payment_id' => self::PAYMENT_ID, 'wcpos_refund_id' => '123' ),
				'key'       => 'wcpos_refund_' . self::PAYMENT_ID . '_123',
				'mode'      => 'test',
				'refund_id' => 123,
				'attempt'   => 0,
			),
			$request
		);
	}

	/** A row made in live mode while the gateway sits in test mode: the refund goes under the live key, and so would its re-send. */
	public function test_refund_of_a_live_row_in_test_mode_goes_under_the_live_key(): void {
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['secret_key'] = 'sk_live_fake';
		$row                                 = $this->row();
		$row['provider_refs']['stripe_mode'] = 'live';
		$provider                            = $this->provider( array( new \Stripe\Exception\ApiConnectionException( 'timed out' ) ) );
		$this->assertSame( array( 'status' => 'pending', 'provider_ref' => null ), $provider->refund( $row, 123, '2.50' ) );
		$this->assertContains( 'Authorization: Bearer sk_live_fake', $this->http->requests[0]['headers'] );
		$this->assertSame( 'live', $this->scheduled[0]['args'][0]['mode'] );
	}

	/** A Bluetooth or Tap to Pay row is read back by Pro's sweep (Pro #633), so an unanswered create there is pending and re-sent like a smart-reader one. */
	public function test_unanswered_create_on_a_device_row_is_pending_and_re_sent(): void {
		$row                 = $this->row();
		$row['capture_mode'] = 'device';
		$provider            = $this->provider( array( new \Stripe\Exception\ApiConnectionException( 'timed out' ) ) );
		$this->assertSame( array( 'status' => 'pending', 'provider_ref' => null ), $provider->refund( $row, 123, '2.50' ) );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( 'wcpos_refund_' . self::PAYMENT_ID . '_123', $this->scheduled[0]['args'][0]['key'] );
	}

	/** The row's mode has no key configured: no request, an error that names the mode. */
	public function test_refund_of_a_row_whose_mode_has_no_key_is_an_error(): void {
		$row                                 = $this->row();
		$row['provider_refs']['stripe_mode'] = 'live';
		$provider                            = $this->provider();
		$this->assert_provider_error( $provider->refund( $row, 123, '2.50' ), 'stripe_mode_key_missing' );
		$this->assertCount( 0, $this->http->requests );
	}

	public function unanswered_creates(): array {
		return array(
			'connection dropped' => array( new \Stripe\Exception\ApiConnectionException( 'timed out' ) ),
			'stripe 5xx'         => array( array( 'body' => array( 'error' => array( 'type' => 'api_error', 'message' => 'Stripe is down' ) ), 'status' => 503 ) ),
		);
	}

	/** A refusal is an answer: nothing was made, the error stands, nothing is re-sent. */
	public function test_refused_create_is_an_error_and_not_re_sent(): void {
		$provider = $this->provider( array( $this->error( 'charge_already_refunded' ) ) );
		$error    = $provider->refund( $this->row(), 123, '2.50' );
		$this->assert_provider_error( $error, 'charge_already_refunded' );
		$this->assertCount( 0, $this->scheduled );
	}

	/**
	 * A definite refusal of the refund carries Stripe's real HTTP status, so Pro can offer cash instead.
	 *
	 * @dataProvider answered_refusals
	 */
	public function test_refused_create_carries_stripes_http_status( array $response, int $http_status, string $code ): void {
		$provider = $this->provider( array( $response ) );
		$error    = $provider->refund( $this->row(), 123, '2.50' );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'wcpos_provider_error', $error->get_error_code() );
		$this->assertSame(
			array(
				'status' => 502,
				'detail' => array(
					'code'        => $code,
					'message'     => 'Stripe refused',
					'http_status' => $http_status,
				),
			),
			$error->get_error_data()
		);
		$this->assertCount( 0, $this->scheduled );
		$this->assert_idempotency( 0, 'wcpos_refund_' . self::PAYMENT_ID . '_123' );
	}

	public function answered_refusals(): array {
		return array(
			'400 invalid request' => array( $this->error( 'parameter_invalid_integer' ), 400, 'parameter_invalid_integer' ),
			'404 resource missing' => array( $this->stripe_error( 'invalid_request_error', 'resource_missing', 404 ), 404, 'resource_missing' ),
			'402 card error'       => array( $this->stripe_error( 'card_error', 'card_declined', 402 ), 402, 'card_declined' ),
		);
	}

	/**
	 * An idempotency error (an earlier request under the key may have refunded), a rate limit, an
	 * auth or permission error, a busy charge or key, or a code that says the money already went back
	 * (already refunded, amount too large, disputed) is no proof of a refusal that leaves the customer
	 * unpaid: no HTTP status, so Pro never offers cash on it.
	 *
	 * @dataProvider unprovable_refusals
	 */
	public function test_refusal_that_may_have_refunded_carries_no_http_status( array $response ): void {
		$provider = $this->provider( array( $response ) );
		$error    = $provider->refund( $this->row(), 123, '2.50' );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$data = $error->get_error_data();
		$this->assertArrayNotHasKey( 'http_status', $data['detail'] );
		$this->assertSame( 502, $data['status'] );
	}

	public function unprovable_refusals(): array {
		return array(
			'400 idempotency error' => array( $this->stripe_error( 'idempotency_error', null, 400 ) ),
			'400 legacy rate limit' => array( $this->stripe_error( 'invalid_request_error', 'rate_limit', 400 ) ),
			'429 rate limit'        => array( $this->stripe_error( 'rate_limit_error', 'rate_limit', 429 ) ),
			'401 authentication'    => array( $this->stripe_error( 'invalid_request_error', null, 401 ) ),
			'403 permission'        => array( $this->stripe_error( 'invalid_request_error', null, 403 ) ),
			'400 lock timeout'      => array( $this->stripe_error( 'invalid_request_error', 'lock_timeout', 400 ) ),
			'400 key in use'        => array( $this->stripe_error( 'invalid_request_error', 'idempotency_key_in_use', 400 ) ),
			'400 already refunded'  => array( $this->stripe_error( 'invalid_request_error', 'charge_already_refunded', 400 ) ),
			'400 amount too large'  => array( $this->stripe_error( 'invalid_request_error', 'amount_too_large', 400 ) ),
			'400 charge disputed'   => array( $this->stripe_error( 'invalid_request_error', 'charge_disputed', 400 ) ),
			'400 refund disputed'   => array( $this->stripe_error( 'invalid_request_error', 'refund_disputed_payment', 400 ) ),
		);
	}

	/**
	 * A 408 or 409 reaches stripe-php as an unknown error: unanswered, pending and re-sent as today.
	 *
	 * @dataProvider unknown_4xx
	 */
	public function test_unknown_4xx_is_pending_and_re_sent( array $response ): void {
		$provider = $this->provider( array( $response ) );
		$this->assertSame( array( 'status' => 'pending', 'provider_ref' => null ), $provider->refund( $this->row(), 123, '2.50' ) );
		$this->assertCount( 1, $this->scheduled );
	}

	public function unknown_4xx(): array {
		return array(
			'408' => array( $this->stripe_error( 'invalid_request_error', null, 408 ) ),
			'409' => array( $this->stripe_error( 'invalid_request_error', null, 409 ) ),
		);
	}

	/** A fake Stripe error response; a null code leaves the code out. */
	private function stripe_error( string $type, ?string $code, int $status ): array {
		$error = array( 'type' => $type, 'message' => 'Stripe refused' );
		if ( null !== $code ) {
			$error['code'] = $code;
		}
		return array( 'body' => array( 'error' => $error ), 'status' => $status );
	}

	/** A read before the create (the Interac check) that goes unanswered stays an error: no refund was asked for. */
	public function test_unanswered_interac_read_stays_an_error(): void {
		$provider = $this->provider( array( new \Stripe\Exception\ApiConnectionException( 'timed out' ) ) );
		$this->assertInstanceOf( \WP_Error::class, $provider->refund( $this->row( 'CAD' ), 123, '2.50' ) );
		$this->assertCount( 1, $this->http->requests );
		$this->assertCount( 0, $this->scheduled );
	}

	/** A 200 without the refund in it is pending with no reference too, with nothing re-sent: Stripe answered, so the refund exists for the sweep to find. */
	public function test_success_without_the_refund_is_pending_and_not_re_sent(): void {
		$provider = $this->provider( array( $this->ok( array( 'object' => 'refund' ) ) ) );
		$this->assertSame( array( 'status' => 'pending', 'provider_ref' => null ), $provider->refund( $this->row(), 123, '2.50' ) );
		$this->assertCount( 0, $this->scheduled );
	}

	/** The re-send carries the mode the till was in, so a later mode switch does not move it to the other account. */
	public function test_unanswered_create_in_live_mode_is_re_sent_as_live(): void {
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['test_mode'] = 'no';
		$provider = $this->provider( array( new \Stripe\Exception\ApiConnectionException( 'timed out' ) ) );
		$provider->refund( $this->row(), 123, '2.50' );
		$this->assertSame( 'live', $this->scheduled[0]['args'][0]['mode'] );
	}

	/** A device row captured by webhook before the till's capture carries only Pro's `payment_intent`: the refund is made against it. */
	public function test_device_row_with_only_pros_payment_intent_is_refunded_against_it(): void {
		$row                  = $this->row();
		$row['capture_mode']  = 'device';
		$row['provider_refs'] = array( 'payment_intent' => 'pi_device' );
		$provider             = $this->provider( array( $this->ok( array( 'id' => 're_device', 'status' => 'succeeded' ) ) ) );
		$this->assertSame( array( 'status' => 'succeeded', 'provider_ref' => 're_device' ), $provider->refund( $row, 123, '2.50' ) );
		$this->assertSame( 'pi_device', $this->http->requests[0]['params']['payment_intent'] );
	}

	/** An offline device row the webhook captured first holds only the webhook's refs: refunded against its intent, under the row's own mode, with no stamp on the record. */
	public function test_device_row_captured_by_the_webhook_is_refunded_against_the_intent_under_its_mode(): void {
		$refund = \Mockery::mock( 'WC_Order_Refund' );
		$refund->shouldNotReceive( 'update_meta_data' );
		$refund->shouldNotReceive( 'save' );
		$this->orders[123] = $refund;
		$row = $this->row();
		$row['capture_mode'] = 'device';
		$patch = Stripe_Server_Provider::webhook_patch( $this->intent( array( 'status' => 'succeeded', 'livemode' => false ) ), 'evt_1' );
		$row['provider_refs'] = $patch['provider_refs'] ?? array();
		$provider = $this->provider( array( $this->ok( array( 'id' => 're_test', 'status' => 'succeeded' ) ) ) );
		$this->assertSame( array( 'status' => 'succeeded', 'provider_ref' => 're_test' ), $provider->refund( $row, 123, '2.50' ) );
		$this->assertSame( 'post', $this->http->requests[0]['method'] );
		$this->assertSame( 'pi_test', $this->http->requests[0]['params']['payment_intent'] );
		$this->assertContains( 'Authorization: Bearer sk_test_fake', $this->http->requests[0]['headers'] );
	}

	/** Pro's `payment_intent` is the last resort: a row that also names the intent under `action` is refunded against that. */
	public function test_action_wins_over_pros_payment_intent(): void {
		$row                  = $this->row();
		$row['provider_refs'] = array( 'payment_intent' => 'pi_b', 'action' => 'pi_a' );
		$provider             = $this->provider( array( $this->ok( array( 'id' => 're_a', 'status' => 'succeeded' ) ) ) );
		$provider->refund( $row, 123, '2.50' );
		$this->assertSame( 'pi_a', $this->http->requests[0]['params']['payment_intent'] );
	}

	public function test_missing_reference(): void {
		$row                  = $this->row();
		$row['provider_refs'] = array();
		$this->assert_provider_error( $this->provider()->refund( $row, 123, '2.50' ), 'missing_payment_ref' );
	}

	public function test_interac_requires_reader(): void {
		$provider = $this->provider(
			array(
				$this->ok(
					$this->intent(
						array(
							'latest_charge' => array(
								'id'                     => 'ch_test',
								'payment_method_details' => array( 'type' => 'interac_present' ),
							),
						)
					)
				),
			)
		);
		$this->assert_provider_error( $provider->refund( $this->row( 'CAD' ), 123, '2.50' ), 'interac_refund_on_reader' );
		$this->assertCount( 1, $this->http->requests );
	}

	public function test_cad_card_can_refund(): void {
		$provider = $this->provider(
			array(
				$this->ok( $this->intent( array( 'latest_charge' => $this->charge() ) ) ),
				$this->ok(
					array(
						'id'     => 're_test',
						'status' => 'succeeded',
					)
				),
			)
		);
		$this->assertSame( 'succeeded', $provider->refund( $this->row( 'CAD' ), 123, '2.50' )['status'] );
		$this->assertCount( 2, $this->http->requests );
	}

	/** A historical webview row names the charge; the Interac check reads the charge, and the refund keys on it. */
	public function test_cad_charge_reference_reads_the_charge(): void {
		$provider = $this->provider( array( $this->ok( $this->charge() ), $this->ok( array( 'id' => 're_test', 'status' => 'succeeded' ) ) ) );
		$row      = array( 'id' => self::PAYMENT_ID, 'order_id' => 42, 'amount' => '12.50', 'currency' => 'CAD', 'provider_refs' => array( 'transaction_id' => 'ch_test' ) );
		$this->assertSame( 'succeeded', $provider->refund( $row, 123, '2.50' )['status'] );
		$this->assertStringEndsWith( '/charges/ch_test', $this->http->requests[0]['url'] );
		$this->assertSame( 'ch_test', $this->http->requests[1]['params']['charge'] );
	}

	public function test_cad_interac_charge_reference_requires_reader(): void {
		$charge = $this->charge();
		$charge['payment_method_details']['type'] = 'interac_present';
		$provider = $this->provider( array( $this->ok( $charge ) ) );
		$row      = array( 'id' => self::PAYMENT_ID, 'order_id' => 42, 'amount' => '12.50', 'currency' => 'CAD', 'provider_refs' => array( 'transaction_id' => 'ch_test' ) );
		$this->assert_provider_error( $provider->refund( $row, 123, '2.50' ), 'interac_refund_on_reader' );
		$this->assertCount( 1, $this->http->requests );
	}
}
