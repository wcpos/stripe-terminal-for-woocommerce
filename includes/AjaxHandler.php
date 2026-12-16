<?php
/**
 * Handles AJAX requests for Stripe Terminal payments.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal
 */

namespace WCPOS\WooCommercePOS\StripeTerminal;

use Exception;
use WC_Order;
use WP_Error;

/**
 * Handles AJAX requests for Stripe Terminal payments.
 */
class AjaxHandler {
	/**
	 * The Stripe Terminal service instance.
	 *
	 * @var StripeTerminalService
	 */
	private $stripe_service;

	/**
	 * Constructor.
	 *
	 * @param StripeTerminalService|null $stripe_service Optional pre-built service (useful for testing).
	 */
	public function __construct( ?StripeTerminalService $stripe_service = null ) {
		// Use the injected service or build it on first use by a handler.
		$this->stripe_service = $stripe_service;

		// Payment intent creation.
		add_action( 'wp_ajax_stripe_terminal_create_payment_intent', array( $this, 'create_payment_intent' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_create_payment_intent', array( $this, 'create_payment_intent' ) );

		// Payment confirmation.
		add_action( 'wp_ajax_stripe_terminal_confirm_payment', array( $this, 'confirm_payment' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_confirm_payment', array( $this, 'confirm_payment' ) );

		// Payment cancellation.
		add_action( 'wp_ajax_stripe_terminal_cancel_payment', array( $this, 'cancel_payment' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_cancel_payment', array( $this, 'cancel_payment' ) );

		// Reader connection status.
		add_action( 'wp_ajax_stripe_terminal_get_reader_status', array( $this, 'get_reader_status' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_get_reader_status', array( $this, 'get_reader_status' ) );

		// Service validation and reader listing.
		add_action( 'wp_ajax_stripe_terminal_validate_service', array( $this, 'validate_service' ) );
		add_action( 'wp_ajax_stripe_terminal_get_readers', array( $this, 'get_readers' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_get_readers', array( $this, 'get_readers' ) );

		add_action( 'wp_ajax_stripe_terminal_set_reader_display', array( $this, 'set_reader_display' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_set_reader_display', array( $this, 'set_reader_display' ) );

		// Payment status check.
		add_action( 'wp_ajax_stripe_terminal_check_payment_status', array( $this, 'check_payment_status' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_check_payment_status', array( $this, 'check_payment_status' ) );

		add_action( 'wp_ajax_stripe_terminal_check_stripe_status', array( $this, 'check_stripe_status' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_check_stripe_status', array( $this, 'check_stripe_status' ) );

		// Test helper - simulate payment.
		add_action( 'wp_ajax_stripe_terminal_simulate_payment', array( $this, 'simulate_payment' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_simulate_payment', array( $this, 'simulate_payment' ) );

		// Retry payment on reader.
		add_action( 'wp_ajax_stripe_terminal_retry_payment', array( $this, 'retry_payment' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_retry_payment', array( $this, 'retry_payment' ) );

		// Explicit recovery for stale/abandoned reader actions.
		add_action( 'wp_ajax_stripe_terminal_force_cancel_reader_action', array( $this, 'force_cancel_reader_action' ) );
		add_action( 'wp_ajax_nopriv_stripe_terminal_force_cancel_reader_action', array( $this, 'force_cancel_reader_action' ) );

		// Check payment status from Stripe.
	}

	/**
	 * Create and process a payment intent for Stripe Terminal.
	 */
	public function create_payment_intent(): void {
		$started_at = microtime( true );

		try {
			// Get and validate parameters.
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce is verified by verify_ajax_nonce() above, which provides specific missing/invalid messages.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$reader_id = isset( $_POST['reader_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reader_id'] ) ) : '';
			$moto      = isset( $_POST['moto'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['moto'] ) ) && $this->is_moto_enabled();
			// phpcs:enable WordPress.Security.NonceVerification.Missing

			if ( ! $order_id || ! $reader_id ) {
				wp_send_json_error( 'Missing order ID or reader ID' );

				return;
			}

			// Get the order.
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );

				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			// Verify access using order key (works for both logged in and guest users).
			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );

				return;
			}

			$amount = Utils\CurrencyConverter::convert_to_stripe_amount( $order->get_total(), $order->get_currency() );

			// Check if service is initialized.
			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );

				return;
			}

			// Step 1: Create payment intent using the service.
			Logger::log( 'Stripe Terminal AJAX - Creating payment intent for Order #' . $order_id . ' (Amount: ' . $amount . ')' );
			$payment_intent = $this->stripe_service->create_payment_intent( $order, $amount, $moto );
			$intent_ready_at = microtime( true );

			if ( is_wp_error( $payment_intent ) ) {
				Logger::log( 'Stripe Terminal AJAX - Payment intent creation failed: ' . $payment_intent->get_error_message() );
				wp_send_json_error( $payment_intent->get_error_message() );

				return;
			}

			$payment_intent_id = $payment_intent['id'];
			Logger::log( 'Stripe Terminal AJAX - Payment intent created: ' . $payment_intent_id );

			// Save payment metadata for later use.
			$order->update_meta_data( '_stripe_terminal_payment_intent_id', $payment_intent_id );
			if ( $moto ) {
				$order->update_meta_data( '_stripe_terminal_moto', 'yes' );
			} else {
				$order->delete_meta_data( '_stripe_terminal_moto' );
			}
			$order->save();

			// Add order note with payment intent ID.
			$order->add_order_note(
				\sprintf(
					'Stripe Terminal: Payment intent created - ID: %s, Amount: %s %s',
					$payment_intent_id,
					number_format( $amount / 100, 2 ),
					strtoupper( $order->get_currency() )
				)
			);

			// Remember the reader so background keep-warm pings target the right
			// device, and stamp the dispatch so warms back off while a payment
			// may be in flight (a display command mid-payment kills collection).
			update_option( 'stwc_last_reader_id', $reader_id, false );
			update_option( 'stwc_payment_dispatch_at', time(), false );

			// Step 2: Process payment intent on the reader.
			Logger::log( 'Stripe Terminal AJAX - Processing payment intent ' . $payment_intent_id . ' on reader ' . $reader_id );
			$process_config      = $moto ? array( 'moto' => true ) : array();
			$dispatch_started_at = microtime( true );
			$reader_result       = $this->stripe_service->process_payment_intent( $reader_id, $payment_intent_id, $process_config, $payment_intent, $order );
			$now                 = microtime( true );
			$timing              = array(
				'total_ms'    => (int) round( ( $now - $started_at ) * 1000 ),
				'create_ms'   => (int) round( ( $intent_ready_at - $started_at ) * 1000 ),
				'dispatch_ms' => (int) round( ( $now - $dispatch_started_at ) * 1000 ),
			);
			Logger::log( sprintf( '[timing] click-to-dispatch total %dms', $timing['total_ms'] ) );

			if ( is_wp_error( $reader_result ) ) {
				Logger::log( 'Stripe Terminal AJAX - Payment intent processing failed: ' . $reader_result->get_error_message() );
				$this->send_reader_processing_error( 'Failed to process payment on reader: ', $reader_result );

				return;
			}

			Logger::log( 'Stripe Terminal AJAX - Payment intent processed successfully on reader ' . $reader_id );

			// Add order note with reader processing info.
			$order->add_order_note(
				\sprintf(
					'Stripe Terminal: Payment intent processed on reader %s - Status: %s',
					$reader_id,
					$reader_result['action']['status'] ?? 'unknown'
				)
			);

			// Return payment intent, reader data, and timing for the on-page log.
			wp_send_json_success(
				array(
					'payment_intent' => $payment_intent,
					'reader'         => $reader_result,
					'timing'         => $timing,
				)
			);
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in create_payment_intent: ' . $e->getMessage() );
			wp_send_json_error( 'An error occurred while creating payment intent: ' . $e->getMessage() );
		}
	}

	/**
	 * Confirm a payment intent.
	 */
	public function confirm_payment(): void {
		try {
			// Get and validate parameters.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$payment_intent_id = isset( $_POST['payment_intent_id'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_intent_id'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id          = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

			if ( ! $payment_intent_id || ! $order_id ) {
				wp_send_json_error( 'Missing payment intent ID or order ID' );

				return;
			}

			// Get the order.
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );

				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			// Verify access using order key.
			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );

				return;
			}

			// Check if service is initialized.
			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );

				return;
			}

			if ( ! $this->stripe_service->payment_intent_belongs_to_order( $payment_intent_id, $order ) ) {
				wp_send_json_error( 'Payment intent does not belong to this order' );
				return;
			}

			// Confirm payment using the service.
			$result = $this->stripe_service->confirm_payment_intent( $payment_intent_id, $order );

			if ( is_wp_error( $result ) ) {
				Logger::log( 'Stripe Terminal AJAX - Payment confirmation failed: ' . $result->get_error_message() );
				wp_send_json_error( $result->get_error_message() );

				return;
			}

			wp_send_json_success( $result );
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in confirm_payment: ' . $e->getMessage() );
			wp_send_json_error( 'An error occurred while confirming payment: ' . $e->getMessage() );
		}
	}

	/**
	 * Cancel a payment intent and clear the reader action.
	 */
	public function cancel_payment(): void {
		try {
			// Get and validate parameters.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$payment_intent_id = isset( $_POST['payment_intent_id'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_intent_id'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id          = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$reader_id         = isset( $_POST['reader_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reader_id'] ) ) : '';

			if ( ! $payment_intent_id || ! $order_id || ! $reader_id ) {
				wp_send_json_error( 'Missing payment intent ID, order ID, or reader ID' );

				return;
			}

			// Get the order.
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );

				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			// Verify access using order key.
			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );

				return;
			}

			// Check if service is initialized.
			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );

				return;
			}

			if ( ! $this->stripe_service->payment_intent_belongs_to_order( $payment_intent_id, $order ) ) {
				wp_send_json_error( 'Payment intent does not belong to this order' );
				return;
			}

			// Clear the reader first (hardware state), but only when it is processing this intent.
			$reader = $this->stripe_service->get_reader( $reader_id );
			if ( is_wp_error( $reader ) ) {
				wp_send_json_error( 'Failed to clear reader action: ' . $reader->get_error_message() );
				return;
			}

			if ( ( $reader['action']['process_payment_intent']['payment_intent'] ?? '' ) === $payment_intent_id ) {
				$cancel_result = $this->stripe_service->cancel_reader_action( $reader_id );
				if ( is_wp_error( $cancel_result ) ) {
					Logger::log( 'Stripe Terminal AJAX - Failed to clear reader action: ' . $cancel_result->get_error_message() );
					wp_send_json_error( 'Failed to clear reader action: ' . $cancel_result->get_error_message() );
					return;
				}
			}

			// Then cancel the payment intent.
			$result = $this->stripe_service->cancel_payment_intent( $payment_intent_id, $order );

			if ( is_wp_error( $result ) ) {
				Logger::log( 'Stripe Terminal AJAX - Payment cancellation failed: ' . $result->get_error_message() );
				wp_send_json_error( $result->get_error_message() );

				return;
			}

			wp_send_json_success( $result );
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in cancel_payment: ' . $e->getMessage() );
			wp_send_json_error( 'An error occurred while cancelling payment: ' . $e->getMessage() );
		}
	}

	/**
	 * Get reader connection status.
	 */
	public function get_reader_status(): void {
		try {
			// Check if service is initialized.
			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );

				return;
			}

			// Get reader status — optionally for a single reader.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified below before reader lookup.
			$reader_id = isset( $_POST['reader_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reader_id'] ) ) : null;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified below before reader lookup.
			$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

			if ( $order_id ) {
				$order = wc_get_order( $order_id );
				if ( ! $order ) {
					wp_send_json_error( 'Order not found' );

					return;
				}

				if ( ! $this->verify_order_ajax_request( $order ) ) {
					return;
				}

				if ( ! $this->can_access_order( $order ) ) {
					wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );

					return;
				}
			} elseif ( ! $this->verify_ajax_nonce() ) {
				return;
			} elseif ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_send_json_error( 'Access denied' );
				return;
			}

			$result = $this->stripe_service->get_reader_status( $reader_id );

			if ( is_wp_error( $result ) ) {
				Logger::log( 'Stripe Terminal AJAX - Get reader status failed: ' . $result->get_error_message() );
				wp_send_json_error( $result->get_error_message() );

				return;
			}

			wp_send_json_success( $this->without_reader_actions( $result ) );
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in get_reader_status: ' . $e->getMessage() );
			wp_send_json_error( 'An error occurred while getting reader status: ' . $e->getMessage() );
		}
	}

	/**
	 * Validate the Stripe Terminal service.
	 */
	public function validate_service(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Access denied' );

			return;
		}

		try {
			// Check if service is initialized.
			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );

				return;
			}

			// Test the API key by trying to list locations.
			$result = $this->stripe_service->list_locations();

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( 'API key validation failed: ' . $result->get_error_message() );

				return;
			}

			wp_send_json_success(
				array(
					'valid'   => true,
					'message' => 'Service is ready',
				)
			);
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Service validation error: ' . $e->getMessage() );
			wp_send_json_error( 'Service validation failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Get available readers from Stripe Terminal.
	 */
	public function get_readers(): void {
		try {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by the existing order-scoped check below.
			$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			if ( ! $order_id ) {
				wp_send_json_error( 'Missing order ID' );

				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );

				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );

				return;
			}

			// Check if service is initialized.
			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );

				return;
			}

			// Get readers from Stripe.
			$result = $this->stripe_service->get_reader_status();

			if ( is_wp_error( $result ) ) {
				Logger::log( 'Stripe Terminal AJAX - Failed to get readers: ' . $result->get_error_message() );
				wp_send_json_error( 'Failed to retrieve readers: ' . $result->get_error_message() );

				return;
			}

			$result  = $this->without_reader_actions( $result );
			$readers = $result['data'] ?? array();

			wp_send_json_success(
				array(
					'readers' => $readers,
					'count'   => \count( $readers ),
				)
			);
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Get readers error: ' . $e->getMessage() );
			wp_send_json_error( 'Failed to retrieve readers: ' . $e->getMessage() );
		}
	}

	/**
	 * Warm the selected reader from the payment page (best-effort).
	 *
	 * Always responds success so warming can never surface a cashier-facing
	 * error; `warmed` reports whether a ping was actually sent.
	 */
	public function set_reader_display(): void {
		try {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			$reader_id = isset( $_POST['reader_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reader_id'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing

			if ( ! $order_id || ! $reader_id ) {
				wp_send_json_error( 'Missing order ID or reader ID' );

				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );

				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );

				return;
			}

			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );

				return;
			}

			update_option( 'stwc_last_reader_id', $reader_id, false );

			$warmer = new ReaderWarmer( $this->stripe_service );
			$warmed = $warmer->maybe_warm( $reader_id );

			wp_send_json_success( array( 'warmed' => $warmed ) );
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Reader warm error: ' . $e->getMessage() );
			wp_send_json_success( array( 'warmed' => false ) );
		}
	}

	/**
	 * Check payment status for an order (lightweight check).
	 */
	public function check_payment_status(): void {
		try {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

			if ( ! $order_id ) {
				wp_send_json_error( 'Missing order ID' );
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );
				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			// A read-only status check must still answer once the order is paid:
			// the payment_intent.succeeded webhook can complete the order between
			// two polls, and the browser has to learn that rather than time out.
			if ( ! $this->can_read_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key' );
				return;
			}

			$is_paid = $order->is_paid();
			$status  = $order->get_status();

			$payment_status         = $order->get_meta( '_stripe_terminal_payment_status' );
			$payment_intent_id      = $order->get_meta( '_stripe_terminal_payment_intent_id' );
			$has_successful_payment = ( 'succeeded' === $payment_status && ! empty( $payment_intent_id ) );
			$payment_successful     = $is_paid || $has_successful_payment;
			$stripe_checked         = false;

			// If payment hasn't succeeded locally and we have an intent ID, check Stripe directly.
			$payment_intent_status = null;
			$last_payment_error    = null;

			if ( ! empty( $payment_intent_id ) ) {
				$this->init_stripe_service();
			}
			if ( ! empty( $payment_intent_id ) && $this->stripe_service ) {
				try {
					\Stripe\Stripe::setApiKey( $this->stripe_service->get_api_key() );
					$stripe_intent         = \Stripe\PaymentIntent::retrieve( $payment_intent_id );
					$payment_intent_status = $stripe_intent->status;
					$stripe_checked        = true;

					if ( $stripe_intent->last_payment_error ) {
						$last_payment_error = array(
							'message'      => $stripe_intent->last_payment_error->message ?? 'Card declined',
							'code'         => $stripe_intent->last_payment_error->code ?? null,
							'decline_code' => $stripe_intent->last_payment_error->decline_code ?? null,
						);
					}

						// If Stripe says succeeded but local metadata didn't catch it yet.
					if ( 'succeeded' === $payment_intent_status ) {
						$payment_successful = true;
					}
				} catch ( \Exception $e ) {
					Logger::log( 'Stripe Terminal AJAX - Failed to retrieve payment intent: ' . $e->getMessage() );
				}
			}

			if ( $stripe_checked && ! $is_paid && 'succeeded' !== $payment_intent_status ) {
				$payment_successful = false;
			}

			$return_url = null;
			if ( $payment_successful ) {
				$gateway = WC()->payment_gateways()->payment_gateways()['stripe_terminal_for_woocommerce'] ?? null;
				if ( $gateway ) {
					$default_url = $gateway->get_return_url( $order );
					$return_url  = $gateway->order_received_url( $default_url, $order );
				}
			}

			wp_send_json_success(
				array(
					'is_paid'               => $payment_successful,
					'status'                => $status,
					'order_id'              => $order_id,
					'transaction_id'        => $order->get_transaction_id(),
					'return_url'            => $return_url,
					'payment_intent_status' => $payment_intent_status,
					'last_payment_error'    => $last_payment_error,
					'payment_metadata'      => array(
						'payment_status'         => $payment_status,
						'payment_intent_id'      => $payment_intent_id,
						'has_successful_payment' => $has_successful_payment,
					),
				)
			);
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in check_payment_status: ' . $e->getMessage() );
			wp_send_json_error( 'An error occurred while checking payment status: ' . $e->getMessage() );
		}
	}

	/**
	 * Check payment status directly from Stripe API (manual check).
	 */
	public function check_stripe_status(): void {
		try {
			// Get and validate parameters.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

			if ( ! $order_id ) {
				wp_send_json_error( 'Missing order ID' );

				return;
			}

			// Get the order.
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );

				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			// Verify access using order key.
			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );

				return;
			}

			// Initialize Stripe service.
			$stripe_service = $this->init_stripe_service();
			if ( is_wp_error( $stripe_service ) ) {
				wp_send_json_error( 'Failed to initialize Stripe service: ' . $stripe_service->get_error_message() );

				return;
			}

			// Check payment status from Stripe.
			$result = $stripe_service->check_payment_status_from_stripe( $order );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( 'Failed to check payment status: ' . $result->get_error_message() );

				return;
			}

			// Determine if payment was found and successful.
			$payment_found      = ! empty( $result['charge'] );
			$payment_successful = $payment_found
				&& true === $result['charge']['paid']
				&& 'succeeded' === ( $result['payment_intent']['status'] ?? null );

			wp_send_json_success(
				array(
					'payment_found'      => $payment_found,
					'payment_successful' => $payment_successful,
					'payment_status'     => $result['charge']['status'] ?? null,
					'payment_intent'     => $result['payment_intent'] ?? null,
					'charge'             => $result['charge'] ?? null,
					'order_status'       => $result['order_status'],
					'order_paid'         => $result['order_paid'],
					'metadata_saved'     => $result['metadata_saved'] ?? false,
					'return_url'         => $result['return_url'] ?? null,
				)
			);
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in check_stripe_status: ' . $e->getMessage() );
			wp_send_json_error( 'An error occurred while checking Stripe status: ' . $e->getMessage() );
		}
	}

	/**
	 * Simulate a payment on a terminal reader (test helper).
	 */
	public function simulate_payment(): void {
		try {
			// Get and validate parameters.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$reader_id = isset( $_POST['reader_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reader_id'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

			if ( ! $reader_id ) {
				wp_send_json_error( 'Missing reader ID' );

				return;
			}

			if ( ! $order_id ) {
				wp_send_json_error( 'Missing order ID' );

				return;
			}

			// Get the order.
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );

				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			// Verify access using order key.
			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );

				return;
			}

			// Initialize Stripe service.
			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized' ) );

				return;
			}

			// Get the existing payment intent from order metadata.
			$payment_intent_id = $order->get_meta( '_stripe_terminal_payment_intent_id' );
			if ( empty( $payment_intent_id ) ) {
				wp_send_json_error( 'No payment intent found for this order. Please create a payment intent first.' );

				return;
			}

			Logger::log( 'Stripe Terminal AJAX - Simulating payment for existing payment intent: ' . $payment_intent_id );

			// Get Stripe client and simulate payment method presentation on the existing payment intent.
			$stripe = $this->stripe_service->get_stripe_client();
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Stripe SDK property name.
			$reader = $stripe->testHelpers->terminal->readers->presentPaymentMethod(
				$reader_id,
				array()
			);

			wp_send_json_success(
				array(
					'message'         => 'Payment simulation triggered successfully',
					'reader_id'       => $reader_id,
					'reader_status'   => $reader->status,
					'action'          => $reader->action ?? null,
					'payment_intent'  => $payment_intent_id,
				)
			);
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in simulate_payment: ' . $e->getMessage() );
			wp_send_json_error( 'Failed to simulate payment: ' . $e->getMessage() );
		}
	}

	/**
	 * Retry a payment by re-processing the existing payment intent on the reader.
	 */
	public function retry_payment(): void {
		try {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$reader_id = isset( $_POST['reader_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reader_id'] ) ) : '';

			if ( ! $order_id || ! $reader_id ) {
				wp_send_json_error( 'Missing order ID or reader ID' );
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );
				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );
				return;
			}

			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );
				return;
			}

			$payment_intent_id = $order->get_meta( '_stripe_terminal_payment_intent_id' );
			if ( empty( $payment_intent_id ) ) {
				wp_send_json_error( 'No payment intent found for this order' );
				return;
			}
			if ( Legacy_Adoption::is_adopted( (string) $payment_intent_id ) ) {
				// Pro adopted this attempt on upgrade and now owns its outcome; a stale old-panel tab
				// must not put the same intent back on a reader.
				wp_send_json_error( 'This payment is now handled by the POS panel. Reload the page to continue.' );
				return;
			}

			// Use server-side MOTO state from order meta rather than trusting request input.
			$moto = 'yes' === $order->get_meta( '_stripe_terminal_moto' ) && $this->is_moto_enabled();

			Logger::log( 'Stripe Terminal AJAX - Retrying payment intent ' . $payment_intent_id . ' on reader ' . $reader_id );

			$process_config = $moto ? array( 'moto' => true ) : array();
			$reader_result = $this->stripe_service->process_payment_intent( $reader_id, $payment_intent_id, $process_config, null, $order );

			if ( is_wp_error( $reader_result ) ) {
				Logger::log( 'Stripe Terminal AJAX - Retry failed: ' . $reader_result->get_error_message() );
				$this->send_reader_processing_error( 'Failed to retry payment on reader: ', $reader_result );
				return;
			}

			Logger::log( 'Stripe Terminal AJAX - Retry successful on reader ' . $reader_id );

			$order->add_order_note(
				\sprintf(
					'Stripe Terminal: Payment retry sent to reader %s - Payment Intent: %s',
					$reader_id,
					$payment_intent_id
				)
			);

			wp_send_json_success(
				array(
					'payment_intent_id' => $payment_intent_id,
					'reader'            => $reader_result,
				)
			);
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in retry_payment: ' . $e->getMessage() );
			wp_send_json_error( 'An error occurred while retrying payment: ' . $e->getMessage() );
		}
	}

	/**
	 * Force-cancel a reader action after explicit operator confirmation.
	 */
	public function force_cancel_reader_action(): void {
		try {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$order_id                   = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$reader_id                  = isset( $_POST['reader_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reader_id'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
			$expected_payment_intent_id = isset( $_POST['expected_payment_intent_id'] ) ? sanitize_text_field( wp_unslash( $_POST['expected_payment_intent_id'] ) ) : '';

			if ( ! $order_id || ! $reader_id || ! $expected_payment_intent_id ) {
				wp_send_json_error( 'Missing order ID, reader ID, or expected payment intent ID' );
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json_error( 'Order not found' );
				return;
			}

			if ( ! $this->verify_order_ajax_request( $order ) ) {
				return;
			}

			if ( ! $this->can_access_order( $order ) ) {
				wp_send_json_error( 'Access denied - invalid order key or order does not need payment' );
				return;
			}

			$this->init_stripe_service();
			if ( ! $this->stripe_service ) {
				wp_send_json_error( $this->not_ready_message( 'Stripe service not initialized - check API key configuration' ) );
				return;
			}

			$reader = $this->stripe_service->get_reader( $reader_id );
			if ( is_wp_error( $reader ) ) {
				wp_send_json_error( 'Failed to retrieve reader: ' . $reader->get_error_message() );
				return;
			}

			$current_payment_intent_id = $reader['action']['process_payment_intent']['payment_intent'] ?? '';
			$action_status             = $reader['action']['status'] ?? '';

			if ( 'in_progress' !== $action_status || $current_payment_intent_id !== $expected_payment_intent_id ) {
				wp_send_json_error(
					array(
						'code'    => 'reader_action_changed',
						'message' => 'The terminal action changed before it could be cleared. Please refresh the reader state and try again.',
					)
				);
				return;
			}

			$result = $this->stripe_service->cancel_reader_action( $reader_id );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( 'Failed to clear reader action: ' . $result->get_error_message() );
				return;
			}

			wp_send_json_success(
				array(
					'message'   => 'Terminal cleared. Click Pay with Terminal again.',
					'reader_id' => $reader_id,
					'reader'    => $result,
				)
			);
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal AJAX - Exception in force_cancel_reader_action: ' . $e->getMessage() );
			wp_send_json_error( 'An error occurred while clearing the terminal: ' . $e->getMessage() );
		}
	}


	/**
	 * Initialize the Stripe Terminal service.
	 *
	 * @return StripeTerminalService|WP_Error The service instance or error.
	 */
	private function init_stripe_service() {
		if ( $this->stripe_service ) {
			return $this->stripe_service;
		}

		$refusal = Settings::refuse_live_mode( 'AJAX' );
		if ( $refusal ) {
			return $refusal;
		}
		$api_key = Settings::get_api_key();

		if ( empty( $api_key ) ) {
			Logger::log( 'Stripe Terminal AJAX - No API key found in settings' );

			return new WP_Error( 'no_api_key', 'No API key found in settings' );
		}

		$this->stripe_service = new StripeTerminalService( $api_key );

		return $this->stripe_service;
	}

	/**
	 * Explain why a handler cannot use Stripe.
	 *
	 * @param string $fallback Message when credentials are missing.
	 */
	private function not_ready_message( string $fallback ): string {
		return Settings::live_mode_refused() ? Settings::live_mode_refused_message() : $fallback;
	}


	/**
	 * Drop readers' current `action`, which names other registers' payment intents.
	 *
	 * @param array $result Reader or reader list result.
	 */
	private function without_reader_actions( array $result ): array {
		unset( $result['action'] );
		foreach ( \is_array( $result['data'] ?? null ) ? $result['data'] : array() as $key => $reader ) {
			if ( \is_array( $reader ) ) {
				unset( $result['data'][ $key ]['action'] );
			}
		}
		return $result;
	}

	/**
	 * Send reader processing errors, preserving structured recovery metadata.
	 *
	 * @param string   $prefix Error message prefix.
	 * @param WP_Error $error  Reader processing error.
	 */
	private function send_reader_processing_error( string $prefix, WP_Error $error ): void {
		$error_data = $error->get_error_data();

		if ( 'reader_busy' === $error->get_error_code() && \is_array( $error_data ) ) {
			wp_send_json_error(
				array(
					'code'                      => 'reader_busy',
					'message'                   => $prefix . $error->get_error_message(),
					'reader_id'                 => $error_data['reader_id'] ?? null,
					'current_payment_intent_id' => $error_data['current_payment_intent_id'] ?? null,
					'can_force_cancel'          => ! empty( $error_data['can_force_cancel'] ),
				)
			);

			return;
		}

		wp_send_json_error( $prefix . $error->get_error_message() );
	}

	/**
	 * Verify the Stripe Terminal AJAX nonce and report actionable failures.
	 */
	private function verify_ajax_nonce(): bool {
		$nonce = '';
		if ( isset( $_POST['nonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['nonce'] ) );
		} elseif ( isset( $_GET['nonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_GET['nonce'] ) );
		}

		if ( '' === $nonce ) {
			wp_send_json_error( 'Security token missing. Please refresh or reopen the POS checkout and try again.' );

			return false;
		}

		if ( false === check_ajax_referer( 'stripe_terminal_nonce', 'nonce', false ) ) {
			wp_send_json_error( 'Security token expired or invalid. Please refresh or reopen the POS checkout and try again.' );

			return false;
		}

		return true;
	}

	/**
	 * Verify an order-scoped Stripe Terminal AJAX request.
	 *
	 * POS desktop and mobile apps can authenticate with JWT rather than the same
	 * WordPress cookie session that created a nonce. A signed order token proves
	 * this request originated from the server-rendered order-pay flow without
	 * coupling payment actions to a specific WordPress auth layer.
	 *
	 * @param WC_Order $order Order being accessed.
	 */
	private function verify_order_ajax_request( WC_Order $order ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
		$payment_token = isset( $_POST['payment_token'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_token'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce, signed order token, or POS order key before side effects.
		$provided_order_key = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';

		if ( '' === $payment_token ) {
			if (
				'' !== $provided_order_key
				&& $provided_order_key === $order->get_order_key()
			) {
				return true;
			}

			return $this->verify_ajax_nonce();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX request is verified by nonce or signed order token before side effects.
		$expires            = isset( $_POST['payment_token_expires'] ) ? absint( $_POST['payment_token_expires'] ) : 0;

		if (
			! PaymentRequestToken::validate(
				(int) $order->get_id(),
				$provided_order_key,
				$payment_token,
				$expires
			) ||
			$provided_order_key !== $order->get_order_key()
		) {
			wp_send_json_error( 'Payment session expired or invalid. Please reopen the POS checkout and try again.' );

			return false;
		}

		return true;
	}

	/**
	 * Check if the request can access the given order using order key validation.
	 *
	 * @param WC_Order $order Order being accessed.
	 */
	private function can_access_order( WC_Order $order ): bool {
		// Verify the order key matches and order needs payment.
		return $this->can_read_order( $order ) && $order->needs_payment();
	}

	/**
	 * Whether the request holds the order key. Unlike can_access_order() this
	 * does not require the order to still need payment, so read-only checks
	 * keep working after a webhook has completed the order.
	 *
	 * @param WC_Order $order Order being read.
	 */
	private function can_read_order( WC_Order $order ): bool {
		// Always verify using order key - this works for both logged in and guest users.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by calling AJAX handlers.
		$provided_order_key = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';
		$order_key          = $order->get_order_key();

		return ! empty( $provided_order_key ) && $provided_order_key === $order_key;
	}

	/**
	 * Check if MOTO payments are enabled in gateway settings.
	 */
	private function is_moto_enabled(): bool {
		$settings = get_option( 'woocommerce_stripe_terminal_for_woocommerce_settings', array() );

		return 'yes' === ( $settings['enable_moto'] ?? 'no' );
	}
}
