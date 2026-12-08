<?php
/**
 * Stripe Terminal service layer.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal
 */

namespace WCPOS\WooCommercePOS\StripeTerminal;

use Exception;
use WC_Order;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\StripeTerminal\Abstracts\StripeErrorHandler;
use WCPOS\WooCommercePOS\StripeTerminal\Utils\CurrencyConverter;
use WCPOS\WooCommercePOS\StripeTerminal\Utils\TipClaimBusyException;
use WCPOS\WooCommercePOS\StripeTerminal\Utils\TipReconciler;
use WP_Error;

/**
 * Stripe Terminal Service
 * Core service for handling Stripe Terminal operations.
 */
class StripeTerminalService {
	/**
	 * Transient value for a location whose name could not be fetched; retried after an hour.
	 * An array, so a location literally named like any marker string can never collide with it.
	 */
	private const LOCATION_NAME_UNKNOWN = array( 'unknown' => true );
	private const INTENT_PARAMS_SNAPSHOT_PREFIX = 'stwc_pi_params_';
	// Stripe keeps a key's result for at least 24 hours; replays must send the same params.
	private const INTENT_PARAMS_SNAPSHOT_TTL = 86400;

	use StripeErrorHandler;

	/**
	 * Stripe API Key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Pages of 100 refunds a caller of `list_refunds()` reads for one payment. Five hundred refunds
	 * of one POS sale is beyond any till; past that the question stays open rather than the sweep
	 * paging on.
	 */
	const REFUND_PAGES_MAX = 5;

	/**
	 * Stripe client instance.
	 *
	 * @var null|\Stripe\StripeClient
	 */
	private $stripe_client;

	/**
	 * Constructor.
	 *
	 * @param string $api_key The Stripe API key to use.
	 */
	public function __construct( string $api_key ) {
		$this->api_key = $api_key;

		$http_client = \Stripe\HttpClient\CurlClient::instance();
		$http_client->setConnectTimeout( apply_filters( 'stwc_stripe_connect_timeout', 10 ) );
		$http_client->setTimeout( apply_filters( 'stwc_stripe_request_timeout', 80 ) );
		// The SDK's requestor is process-wide. Its default is this same curl client, so it is
		// installed only when nothing else is: a client installed on purpose (a host's logging
		// client, a test's fake) is not replaced by a service built later in the same process.
		if ( \Stripe\ApiRequestor::httpClient() instanceof \Stripe\HttpClient\CurlClient ) {
			\Stripe\ApiRequestor::setHttpClient( $http_client );
		}
	}

	/**
	 * Get the Stripe client instance.
	 *
	 * @return \Stripe\StripeClient
	 */
	public function get_stripe_client(): \Stripe\StripeClient {
		if ( ! $this->stripe_client ) {
			// The SDK refuses an empty key at construction but accepts none, and then requires the key
			// on each request: a read under another mode's key must not depend on the current mode
			// having one (a merchant who ticked test mode without entering test keys).
			$this->stripe_client = new \Stripe\StripeClient( '' === $this->api_key ? array( 'api_key' => null ) : $this->api_key );
		}

		return $this->stripe_client;
	}

	/**
	 * Get the API key.
	 *
	 * @return string
	 */
	public function get_api_key(): string {
		return $this->api_key;
	}

	/**
	 * Set the Stripe client instance (primarily for testing).
	 *
	 * @param \Stripe\StripeClient $client The Stripe client to use.
	 */
	public function set_stripe_client( \Stripe\StripeClient $client ): void {
		$this->stripe_client = $client;
	}

	/**
	 * Refund a Stripe charge or payment intent.
	 *
	 * @param string   $charge_or_intent_id Stripe charge or payment intent ID.
	 * @param null|int $amount              Refund amount in the smallest currency unit.
	 * @param array    $args                Additional refund parameters and request options.
	 *
	 * @return array|WP_Error The refund data or error.
	 */
	public function refund_payment( string $charge_or_intent_id, ?int $amount = null, array $args = array() ) {
		try {
			$request_options = $args['request_options'] ?? array();
			unset( $args['request_options'] );

			$id_parameter = 0 === strpos( $charge_or_intent_id, 'pi_' ) ? 'payment_intent' : 'charge';
			$params       = array( $id_parameter => $charge_or_intent_id );
			if ( null !== $amount ) {
				$params['amount'] = $amount;
			}
			$params = array_merge( $params, $args );

			$refund = $this->timed(
				'refund_payment',
				function () use ( $params, $request_options ) {
					return $this->get_stripe_client()->refunds->create( $params, $request_options );
				}
			);

			return $refund->toArray();
		} catch ( Exception $e ) {
			$error = $this->handle_stripe_exception( $e, 'refund_payment_error' );
			// Stripe sends idempotency and legacy rate-limit errors as a real 400, yet neither proves a
			// refusal: an idempotency error means an earlier request under the key may have refunded.
			if ( $e instanceof \Stripe\Exception\ApiErrorException
				&& ! $e instanceof \Stripe\Exception\IdempotencyException
				&& ! $e instanceof \Stripe\Exception\RateLimitException
				&& $error instanceof WP_Error
				&& is_int( $e->getHttpStatus() ) ) {
				return new WP_Error(
					$error->get_error_code(),
					$error->get_error_message(),
					array_merge( (array) $error->get_error_data(), array( 'http_status' => $e->getHttpStatus() ) )
				);
			}
			return $error;
		}
	}

	/**
	 * Run an operation and log its duration without changing its result.
	 *
	 * @param string   $label Operation label.
	 * @param callable $fn    Operation to run.
	 *
	 * @return mixed The operation result.
	 */
	private function timed( string $label, callable $fn ) {
		$started_at = microtime( true );

		try {
			return $fn();
		} finally {
			$elapsed_ms = (int) round( ( microtime( true ) - $started_at ) * 1000 );
			Logger::log( sprintf( '[timing] %s took %dms', $label, $elapsed_ms ) );
		}
	}

	/**
	 * Run a read-only Stripe operation with the shorter timeout bucket.
	 *
	 * @param callable $fn Operation to run.
	 *
	 * @return mixed The operation result.
	 */
	private function with_read_timeout( callable $fn ) {
		$http_client    = \Stripe\HttpClient\CurlClient::instance();
		$default_timeout = $http_client->getTimeout();
		$http_client->setTimeout( apply_filters( 'stwc_stripe_read_timeout', 30 ) );

		try {
			return $fn();
		} finally {
			$http_client->setTimeout( $default_timeout );
		}
	}

	/**
	 * Create a payment intent for an order.
	 *
	 * @param WC_Order $order  The WooCommerce order.
	 * @param null|int $amount Optional amount override (in cents).
	 * @param bool     $moto   Whether this is a MOTO (Mail Order/Telephone Order) payment.
	 *
	 * @return array|WP_Error The payment intent data or error.
	 */
	public function create_payment_intent( WC_Order $order, ?int $amount = null, bool $moto = false ) {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

			$order_id             = $order->get_id();
			$amount               = $amount ?? CurrencyConverter::convert_to_stripe_amount( $order->get_total(), $order->get_currency() );
			$currency             = strtolower( $order->get_currency() );
			$description          = \sprintf( 'Order #%s', $order_id );

			$currency_error = $this->assert_currency_supported( $currency );
			if ( is_wp_error( $currency_error ) ) {
				return $currency_error;
			}

			// API 2026-09-30.endive (stripe-php 22) removed the writable `payment_method_types`;
			// `allowed_payment_method_types` is its replacement and accepts card_present and
			// interac_present. The read-only `payment_method_types` on the object is unchanged.
			if ( $moto ) {
				$payment_method_types = array( 'card' );
			} else {
				$payment_method_types = 'cad' === $currency ? array( 'card_present', 'interac_present' ) : array( 'card_present' );
			}

			if ( empty( $amount ) || empty( $currency ) ) {
				return new WP_Error(
					'missing_params',
					'Both amount and currency are required.',
					array( 'status' => 400 )
				);
			}

			$payment_intent = $this->timed(
				'PaymentIntent::create',
				function () use ( $amount, $currency, $payment_method_types, $description, $order_id, $order ) {
					$params = array(
						'amount'                       => $amount,
						'currency'                     => $currency,
						'allowed_payment_method_types' => $payment_method_types,
						'description'                  => $description,
						'metadata'                     => array( 'order_id' => $order_id ),
					);
					$context = array(
						'order_id'        => (int) $order_id,
						'order'           => $order,
						'metadata'        => $params['metadata'],
						'idempotency_key' => null,
						'path'            => 'legacy',
					);
					return \Stripe\PaymentIntent::create( $this->filter_intent_params( $params, $context ) );
				}
			);

			return $payment_intent->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'create_payment_intent_error' );
		}
	}

	/**
	 * Share the legacy account-country check with POS legs.
	 *
	 * @param string $currency Lowercase ISO currency code.
	 * @return WP_Error|null Unsupported currency error, or null.
	 */
	private function assert_currency_supported( string $currency ) {
		// Check if currency is supported by Stripe Terminal for the account's country.
		// When the country cannot be determined the check is skipped and Stripe
		// validates the currency itself when the intent is created.
		$country = $this->resolve_account_country( $currency );
		if ( null === $country ) {
			Logger::log( 'create_payment_intent: Stripe account country unknown; skipping local currency check for ' . strtoupper( $currency ) . ' and letting Stripe validate it.' );
		} else {
			$supported_currencies = $this->currencies_for_country( $country );
			if ( ! \in_array( $currency, $supported_currencies, true ) ) {
				Logger::log(
					\sprintf(
						'create_payment_intent: rejected %s. Stripe account country is %s (key %s), which supports: %s. If the account country is wrong, check the API key belongs to the intended Stripe account.',
						strtoupper( $currency ),
						$country,
						$this->api_key_type(),
						implode( ', ', array_map( 'strtoupper', $supported_currencies ) )
					)
				);

				return new WP_Error(
					'unsupported_currency',
					\sprintf(
						'Currency %s is not supported by Stripe Terminal for a Stripe account registered in %s. Supported currencies: %s',
						strtoupper( $currency ),
						$country,
						implode( ', ', array_map( 'strtoupper', $supported_currencies ) )
					),
					array( 'status' => 400 )
				);
			}
		}

		return null;
	}

	/**
	 * Create an automatically captured POS leg without order mutations.
	 *
	 * @param int    $amount          Amount in minor units.
	 * @param string $currency        Lowercase currency code.
	 * @param string $description     Order display reference.
	 * @param array  $metadata        POS payment and reader references.
	 * @param string $idempotency_key Ledger row UUID.
	 * @param bool   $interac         Include Interac for CAD.
	 * @param array  $context         Caller's filter context: order_id, order, path; `moto` true keys the card in on the reader (a `card` intent, whatever the currency).
	 * @return array|WP_Error Intent or error.
	 */
	public function create_server_payment_intent( int $amount, string $currency, string $description, array $metadata, string $idempotency_key, bool $interac, array $context = array() ) {
		try {
			$currency_error = $this->assert_currency_supported( $currency );
			if ( is_wp_error( $currency_error ) ) {
				return $currency_error;
			}
			$intent = $this->timed(
				'create_server_payment_intent',
				function () use ( $amount, $currency, $description, $metadata, $idempotency_key, $interac, $context ) {
					$params = array(
						'amount'                       => $amount,
						'currency'                     => $currency,
						'description'                  => $description,
						'metadata'                     => $metadata,
						'capture_method'               => 'automatic',
						'allowed_payment_method_types' => ! empty( $context['moto'] ) ? array( 'card' ) : ( $interac ? array( 'card_present', 'interac_present' ) : array( 'card_present' ) ),
					);
					$context += array(
						'order_id' => (int) ( $metadata['order_id'] ?? 0 ),
						'order'    => null,
						'path'     => 'pos',
					);
					$context['order_id']        = (int) $context['order_id'];
					$context['metadata']        = $metadata;
					$context['idempotency_key'] = $idempotency_key;
					return $this->get_stripe_client()->paymentIntents->create(
						$this->filter_intent_params( $params, $context ),
						array( 'idempotency_key' => $idempotency_key )
					);
				}
			);
			return $intent->toArray();
		} catch ( Exception $e ) {
			if ( $e instanceof \Stripe\Exception\InvalidRequestException && ! $e instanceof \Stripe\Exception\RateLimitException && '' !== $idempotency_key && has_filter( 'stwc_server_payment_intent_params' ) ) {
				// A validation refusal stores no result at Stripe, so the next try may run the filter again; a 429 is retried as-is.
				delete_transient( self::INTENT_PARAMS_SNAPSHOT_PREFIX . md5( $idempotency_key ) );
			}
			return $this->handle_stripe_exception( $e, 'create_server_payment_intent_error' );
		}
	}

	/**
	 * Filter intent params once per key, preserving the current charge and reconciliation data.
	 *
	 * @param array $params  Original create params.
	 * @param array $context Order, path and replay information.
	 * @return array Params to send to Stripe.
	 */
	private function filter_intent_params( array $params, array $context ): array {
		$key      = $context['idempotency_key'];
		$snapshot = is_string( $key ) && '' !== $key && has_filter( 'stwc_server_payment_intent_params' ) ? self::INTENT_PARAMS_SNAPSHOT_PREFIX . md5( $key ) : null;
		$filtered = $snapshot ? get_transient( $snapshot ) : false;
		if ( ! is_array( $filtered ) ) {
			try {
				$filtered = apply_filters( 'stwc_server_payment_intent_params', $params, $context );
			} catch ( \Throwable $e ) {
				Logger::log( 'stwc_server_payment_intent_params: callback threw ' . get_class( $e ) . ': ' . $e->getMessage() );
				$filtered = $params;
			}
			if ( ! is_array( $filtered ) ) {
				Logger::log( 'stwc_server_payment_intent_params: ignored non-array result.' );
				$filtered = $params;
			}
			if ( $snapshot ) {
				set_transient( $snapshot, $filtered, self::INTENT_PARAMS_SNAPSHOT_TTL );
			}
		}
		// The plugin never sets these unless listed in $params: idempotency_key goes as a request option, and Connect keys would misroute refunds.
		foreach ( array( 'amount', 'currency', 'capture_method', 'allowed_payment_method_types', 'idempotency_key', 'transfer_data', 'application_fee_amount', 'on_behalf_of' ) as $key ) {
			if ( array_key_exists( $key, $params ) && ( $filtered[ $key ] ?? null ) !== $params[ $key ] ) {
				$filtered[ $key ] = $params[ $key ];
				Logger::log( "Restored {$key} on {$context['path']}." );
			} elseif ( ! array_key_exists( $key, $params ) && array_key_exists( $key, $filtered ) ) {
				unset( $filtered[ $key ] );
				Logger::log( "Removed {$key} on {$context['path']}." );
			}
		}
		if ( is_array( $filtered['payment_method_options'] ?? null ) ) {
			foreach ( $filtered['payment_method_options'] as $type => $options ) {
				if ( is_array( $options ) && array_key_exists( 'capture_method', $options ) ) {
					unset( $filtered['payment_method_options'][ $type ]['capture_method'] );
					Logger::log( "Removed payment_method_options {$type} capture_method on {$context['path']}." );
				}
			}
		}
		if ( ! is_array( $filtered['metadata'] ?? null ) ) {
			$filtered['metadata'] = $params['metadata'];
			Logger::log( "Restored metadata on {$context['path']}." );
		} else {
			foreach ( $params['metadata'] as $key => $value ) {
				if ( ! array_key_exists( $key, $filtered['metadata'] ) || $filtered['metadata'][ $key ] !== $value ) {
					$filtered['metadata'][ $key ] = $value;
					Logger::log( "Restored metadata {$key} on {$context['path']}." );
				}
			}
			foreach ( array_keys( $filtered['metadata'] ) as $key ) {
				if ( ( 'order_id' === $key || 0 === strpos( (string) $key, 'wcpos_' ) ) && ! array_key_exists( $key, $params['metadata'] ) ) {
					unset( $filtered['metadata'][ $key ] );
					Logger::log( "Removed metadata {$key} on {$context['path']}." );
				}
			}
		}
		return $filtered;
	}

	/**
	 * Retrieve a POS intent without order mutations.
	 *
	 * @param string      $id      PaymentIntent ID.
	 * @param null|string $api_key A key other than this service's, see `retrieve_refund()`.
	 * @return array|WP_Error Intent or error.
	 */
	public function retrieve_payment_intent( string $id, ?string $api_key = null ) {
		try {
			$intent = $this->timed(
				'retrieve_payment_intent',
				function () use ( $id, $api_key ) {
					return $this->get_stripe_client()->paymentIntents->retrieve( $id, array( 'expand' => array( 'latest_charge' ) ), null === $api_key ? null : array( 'api_key' => $api_key ) );
				}
			);
			return $intent->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'retrieve_payment_intent_error' );
		}
	}

	/**
	 * Whether Stripe says the intent was created for this order, so a posted ID cannot act on another order's payment.
	 *
	 * @param string   $payment_intent_id PaymentIntent ID.
	 * @param WC_Order $order             The WooCommerce order.
	 */
	public function payment_intent_belongs_to_order( string $payment_intent_id, WC_Order $order ): bool {
		$intent = $this->retrieve_payment_intent( $payment_intent_id );
		return ! is_wp_error( $intent ) && (string) ( $intent['metadata']['order_id'] ?? '' ) === (string) $order->get_id();
	}

	/**
	 * Retrieve a charge without order mutations: a historical row may name the charge, not the intent.
	 *
	 * @param string      $id      Charge ID.
	 * @param null|string $api_key A key other than this service's, see `retrieve_refund()`.
	 * @return array|WP_Error Charge or error.
	 */
	public function retrieve_charge( string $id, ?string $api_key = null ) {
		try {
			$charge = $this->timed(
				'retrieve_charge',
				function () use ( $id, $api_key ) {
					return $this->get_stripe_client()->charges->retrieve( $id, null, null === $api_key ? null : array( 'api_key' => $api_key ) );
				}
			);
			return $charge->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'retrieve_charge_error' );
		}
	}

	/**
	 * Read one refund without order mutations: Pro's refund sweep asks about a refund this plugin
	 * answered `pending`.
	 *
	 * @param string      $id      Refund ID.
	 * @param null|string $api_key A key other than this service's, for a refund made in the other
	 *                             mode; sent with the request only, nothing global changes.
	 * @return array|WP_Error Refund or error.
	 */
	public function retrieve_refund( string $id, ?string $api_key = null ) {
		try {
			$refund = $this->timed(
				'retrieve_refund',
				function () use ( $id, $api_key ) {
					return $this->get_stripe_client()->refunds->retrieve( $id, null, null === $api_key ? null : array( 'api_key' => $api_key ) );
				}
			);
			return $refund->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'retrieve_refund_error' );
		}
	}

	/**
	 * One page of a payment's refunds, newest first, Stripe's largest page: the way back to a
	 * refund whose create was answered without its id. The caller follows `has_more` with the
	 * last id as `starting_after`, up to `REFUND_PAGES_MAX` pages.
	 *
	 * @param string      $charge_or_intent_id Intent or charge ID, as `refund_payment()` takes it.
	 * @param null|string $api_key             A key other than this service's, see `retrieve_refund()`.
	 * @param string      $starting_after      The last refund id of the page before, for the next page.
	 * @return array|WP_Error The page (`data`, `has_more`) or error.
	 */
	public function list_refunds( string $charge_or_intent_id, ?string $api_key = null, string $starting_after = '' ) {
		try {
			$id_parameter = 0 === strpos( $charge_or_intent_id, 'pi_' ) ? 'payment_intent' : 'charge';
			$params       = array(
				$id_parameter => $charge_or_intent_id,
				'limit'       => 100,
			);
			if ( '' !== $starting_after ) {
				$params['starting_after'] = $starting_after;
			}
			$page = $this->timed(
				'list_refunds',
				function () use ( $params, $api_key ) {
					return $this->get_stripe_client()->refunds->all( $params, null === $api_key ? null : array( 'api_key' => $api_key ) )->toArray();
				}
			);
			return array(
				'data'     => $page['data'] ?? array(),
				'has_more' => ! empty( $page['has_more'] ),
			);
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'list_refunds_error' );
		}
	}

	/**
	 * Cancel a POS intent without order mutations.
	 *
	 * @param string $id PaymentIntent ID.
	 * @return array|WP_Error Intent or error.
	 */
	public function cancel_payment_intent_by_id( string $id ) {
		try {
			$intent = $this->timed(
				'cancel_payment_intent_by_id',
				function () use ( $id ) {
					return $this->get_stripe_client()->paymentIntents->cancel( $id );
				}
			);
			return $intent->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'cancel_payment_intent_by_id_error' );
		}
	}

	/**
	 * Capture a POS intent without order mutations.
	 *
	 * @param string $id PaymentIntent ID.
	 * @return array|WP_Error Intent or error.
	 */
	public function capture_payment_intent( string $id ) {
		try {
			$intent = $this->timed(
				'capture_payment_intent',
				function () use ( $id ) {
					return $this->get_stripe_client()->paymentIntents->capture( $id );
				}
			);
			return $intent->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'capture_payment_intent_error' );
		}
	}

	/**
	 * Process a payment intent on a reader.
	 *
	 * Dispatches optimistically, then recovers busy or timed-out readers once.
	 *
	 * @param string         $reader_id         The reader ID.
	 * @param string         $payment_intent_id The payment intent ID.
	 * @param array          $process_config    Optional process configuration.
	 * @param array|null     $payment_intent    The intent when already available, to avoid a retrieve.
	 * @param \WC_Order|null $order             The WooCommerce order when known.
	 *
	 * @return array|WP_Error The updated reader data or error.
	 */
	public function process_payment_intent( string $reader_id, string $payment_intent_id, array $process_config = array(), ?array $payment_intent = null, $order = null ) {
		$process_config = $this->process_config_for( $reader_id, $payment_intent_id, $process_config, $payment_intent, $order );

		// Dispatch first; reader retrieval is only needed to diagnose a conflict.
		$result = $this->send_process_payment_intent( $reader_id, $payment_intent_id, $process_config );
		if ( is_wp_error( $result ) ) {
			$error_data = (array) $result->get_error_data();
			$is_busy    = 'terminal_reader_busy' === ( $error_data['stripe_code'] ?? null )
				|| 409 === ( $error_data['status'] ?? null );

			if ( $is_busy ) {
				Logger::log( 'process_payment_intent: Reader conflict detected, checking for a stale action before retrying.' );
				$recovery_result = $this->clear_stale_reader_action( $reader_id, $payment_intent_id );
				if ( is_wp_error( $recovery_result ) ) {
					return $recovery_result;
				}

				// Return the single retry directly so recovery paths cannot stack.
				return $this->send_process_payment_intent( $reader_id, $payment_intent_id, $process_config );
			}
		}

		// On timeout, cancel reader action and retry once.
		if ( is_wp_error( $result ) && $this->is_timeout_error( $result ) ) {
			Logger::log( 'process_payment_intent: Timeout detected, cancelling reader action and retrying.' );
			$cancel_result = $this->cancel_reader_action( $reader_id );

			if ( is_wp_error( $cancel_result ) ) {
				Logger::log( 'process_payment_intent: cancel_reader_action failed before retry: ' . $cancel_result->get_error_message() );
				return $cancel_result;
			}

			// If cancel returned busy, the reader is mid-authorization — don't retry.
			if ( isset( $cancel_result['status'] ) && 'busy' === $cancel_result['status'] ) {
				Logger::log( 'process_payment_intent: Reader is busy, cannot retry.' );
				return new WP_Error(
					'reader_busy',
					'Reader is busy processing a payment and cannot accept a retry.',
					array( 'status' => 409 )
				);
			}

			$result = $this->send_process_payment_intent( $reader_id, $payment_intent_id, $process_config );
		}

		return $result;
	}

	/**
	 * Prepare the reader config once, including for any internal retry.
	 *
	 * @param string         $reader_id         The reader ID.
	 * @param string         $payment_intent_id The payment intent ID.
	 * @param array          $process_config    Caller configuration.
	 * @param array|null     $payment_intent    The intent when already available.
	 * @param \WC_Order|null $order             The order when known.
	 */
	private function process_config_for( string $reader_id, string $payment_intent_id, array $process_config, ?array $payment_intent, $order ): array {
		$config = array_merge( array( 'enable_customer_cancellation' => true ), $process_config );
		// Only a params callback can set setup_future_usage; the plugin never sets it itself.
		if ( null === $payment_intent && has_filter( 'stwc_server_payment_intent_params' ) ) {
			$payment_intent = $this->retrieve_payment_intent( $payment_intent_id );
			if ( is_wp_error( $payment_intent ) ) {
				Logger::log( 'process_payment_intent: could not retrieve intent: ' . $payment_intent->get_error_message() );
				$payment_intent = null;
			}
		}
		if ( ! empty( $payment_intent['setup_future_usage'] ) && ! array_key_exists( 'allow_redisplay', $config ) ) {
			// 'always' asserts consent to offer the card at future checkouts; only the site knows and can set it with the filter.
			$config['allow_redisplay'] = 'limited';
		}
		try {
			$filtered = apply_filters( 'stwc_process_payment_intent_config', $config, $payment_intent_id, $reader_id, $order );
		} catch ( \Throwable $e ) {
			Logger::log( 'stwc_process_payment_intent_config: callback threw ' . get_class( $e ) . ': ' . $e->getMessage() );
			return $config;
		}
		if ( ! is_array( $filtered ) ) {
			Logger::log( 'stwc_process_payment_intent_config: ignored non-array result.' );
			return $config;
		}
		return $filtered;
	}

	/**
	 * Send the processPaymentIntent command to the reader.
	 *
	 * @param string $reader_id         The reader ID.
	 * @param string $payment_intent_id The payment intent ID.
	 * @param array  $process_config    Process configuration.
	 *
	 * @return array|WP_Error The reader data or error.
	 */
	private function send_process_payment_intent( string $reader_id, string $payment_intent_id, array $process_config ) {
		try {
			$reader = $this->timed(
				'send_process_payment_intent',
				function () use ( $reader_id, $payment_intent_id, $process_config ) {
					$stripe = $this->get_stripe_client();

					return $stripe->terminal->readers->processPaymentIntent(
						$reader_id,
						array(
							'payment_intent' => $payment_intent_id,
							'process_config' => $process_config,
						)
					);
				}
			);

			return $reader->toArray();
		} catch ( Exception $e ) {
			$error = $this->handle_stripe_exception( $e, 'process_payment_intent_error' );
			$data  = is_wp_error( $error ) ? (array) $error->get_error_data() : array();
			// Stripe answers an account without MOTO access as if the moto parameter did not exist.
			if ( 'parameter_unknown' === ( $data['stripe_code'] ?? null ) && 'process_config[moto]' === ( $data['param'] ?? null ) ) {
				$data['stripe_code'] = 'stripe_moto_not_enabled';
				return new WP_Error(
					'stripe_error',
					__( 'Phone orders (MOTO) are not enabled on this Stripe account. Ask Stripe support to turn on MOTO payments, then try again.', 'stripe-terminal-for-woocommerce' ),
					$data
				);
			}
			return $error;
		}
	}

	/**
	 * Clear stale reader actions after a dispatch conflict.
	 *
	 * A stale action is one that has failed, or is for a different payment
	 * intent and is no longer in progress. Reader freshness timestamps are
	 * diagnostic-only because idle smart readers can still accept commands even
	 * when last_seen_at has not advanced recently.
	 *
	 * @param string $reader_id         The reader ID.
	 * @param string $payment_intent_id The payment intent ID we intend to process.
	 *
	 * @return null|WP_Error Null on success, WP_Error if reader is stale or busy.
	 */
	private function clear_stale_reader_action( string $reader_id, string $payment_intent_id ) {
		$reader = $this->get_reader( $reader_id );

		if ( is_wp_error( $reader ) ) {
			Logger::log( 'clear_stale_reader_action: Could not retrieve reader state, proceeding.' );
			return null;
		}

		// last_seen_at is diagnostic only. Do not block dispatch solely because
		// it is old: Stripe smart readers can have stale timestamps while idle,
		// and processPaymentIntent is the authoritative liveness check.
		$last_seen = $reader['last_seen_at'] ?? null;
		if ( $last_seen && ( time() - $last_seen ) > 120 ) {
			Logger::log( 'clear_stale_reader_action: Reader last seen ' . ( time() - $last_seen ) . 's ago; attempting payment dispatch anyway.' );
		}

		$action = $reader['action'] ?? null;
		if ( ! $action ) {
			return null;
		}

		$action_status = $action['status'] ?? null;
		$action_pi     = $action['process_payment_intent']['payment_intent'] ?? null;

		// Cancel if the action has failed.
		if ( 'failed' === $action_status ) {
			Logger::log( 'clear_stale_reader_action: Cancelling failed action on reader.' );
			$cancel_result = $this->cancel_reader_action( $reader_id );
			if ( is_wp_error( $cancel_result ) ) {
				return $cancel_result;
			}
			if ( isset( $cancel_result['status'] ) && 'busy' === $cancel_result['status'] ) {
				return new WP_Error(
					'reader_busy',
					'Reader is currently processing a payment and cannot be cleared.',
					array( 'status' => 409 )
				);
			}
			return null;
		}

		// If action is for a different payment intent...
		if ( $action_pi && $action_pi !== $payment_intent_id ) {
			// Don't cancel if the action is actively in progress.
			if ( 'in_progress' === $action_status ) {
				Logger::log( 'clear_stale_reader_action: Reader is processing a different payment intent.' );
				return new WP_Error(
					'reader_busy',
					'This terminal is already processing another payment. Complete or cancel that payment before starting a new one.',
					array(
						'status'                    => 409,
						'reader_id'                 => $reader_id,
						'current_payment_intent_id' => $action_pi,
						'can_force_cancel'          => true,
					)
				);
			}

			Logger::log( 'clear_stale_reader_action: Cancelling stale action for different payment intent.' );
			$cancel_result = $this->cancel_reader_action( $reader_id );
			if ( is_wp_error( $cancel_result ) ) {
				return $cancel_result;
			}
			if ( isset( $cancel_result['status'] ) && 'busy' === $cancel_result['status'] ) {
				return new WP_Error(
					'reader_busy',
					'Reader is currently processing a different payment.',
					array( 'status' => 409 )
				);
			}
		}

		return null;
	}

	/**
	 * Check if a WP_Error represents a timeout error.
	 *
	 * @param WP_Error $error The error to check.
	 *
	 * @return bool True if the error is a timeout.
	 */
	private function is_timeout_error( WP_Error $error ): bool {
		$data = $error->get_error_data();

		// Check for HTTP status 408 or Stripe connection errors (502 from our error handler).
		if ( isset( $data['status'] ) && \in_array( $data['status'], array( 408, 502 ), true ) ) {
			return true;
		}

		// Check error message for timeout keywords.
		$message = strtolower( $error->get_error_message() );
		if ( false !== strpos( $message, 'timeout' ) || false !== strpos( $message, 'timed out' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Confirm a payment intent.
	 *
	 * @param string   $payment_intent_id The payment intent ID.
	 * @param WC_Order $order             The WooCommerce order.
	 *
	 * @return array|WP_Error The confirmed payment intent or error.
	 */
	public function confirm_payment_intent( string $payment_intent_id, WC_Order $order ) {
		if ( Legacy_Adoption::is_adopted( $payment_intent_id ) ) {
			// Pro adopted this attempt on upgrade: its outcome is Pro's to record.
			return new WP_Error( 'stwc_intent_adopted', __( 'This payment is now handled by WooCommerce POS Pro; reopen the order from the POS.', 'stripe-terminal-for-woocommerce' ), array( 'status' => 409 ) );
		}
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

			$payment_intent = $this->with_read_timeout(
				function () use ( $payment_intent_id ) {
					return \Stripe\PaymentIntent::retrieve( $payment_intent_id );
				}
			);

			if ( 'succeeded' === $payment_intent->status ) {
					// Payment already succeeded, update the order.
				$this->update_order_from_payment_intent( $order, $payment_intent );

				return $payment_intent->toArray();
			}

				// If payment intent is still in progress, return current status.
			return $payment_intent->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'confirm_payment_intent_error' );
		}
	}

	/**
	 * Cancel a payment intent.
	 *
	 * @param string   $payment_intent_id The payment intent ID.
	 * @param WC_Order $order             The WooCommerce order.
	 *
	 * @return array|WP_Error The cancelled payment intent or error.
	 */
	public function cancel_payment_intent( string $payment_intent_id, WC_Order $order ) {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

			$payment_intent = $this->with_read_timeout(
				function () use ( $payment_intent_id ) {
					return \Stripe\PaymentIntent::retrieve( $payment_intent_id );
				}
			);

			if ( 'requires_payment_method' === $payment_intent->status || 'requires_confirmation' === $payment_intent->status ) {
				$payment_intent->cancel();
			}

			return $payment_intent->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'cancel_payment_intent_error' );
		}
	}

	/**
	 * Cancel the current action on a reader.
	 *
	 * Clears any in-progress or failed action on the reader hardware.
	 * Gracefully handles cases where the reader is mid-authorization
	 * (terminal_reader_busy) or has no action to cancel (resource_missing).
	 *
	 * @param string $reader_id The reader ID.
	 *
	 * @return array|WP_Error The reader data or error.
	 */
	public function cancel_reader_action( string $reader_id ) {
		try {
			$reader = $this->timed(
				'cancel_reader_action',
				function () use ( $reader_id ) {
					$stripe = $this->get_stripe_client();

					return $stripe->terminal->readers->cancelAction( $reader_id );
				}
			);

			return $reader->toArray();
		} catch ( \Stripe\Exception\InvalidRequestException $e ) {
			$stripe_code = $e->getStripeCode();

			// Reader is mid-authorization — can't cancel, not an error we need to surface.
			if ( 'terminal_reader_busy' === $stripe_code ) {
				Logger::log( 'cancel_reader_action: Reader is busy (mid-authorization), cannot cancel.' );
				return array( 'status' => 'busy' );
			}

			// No action to cancel — reader is already idle.
			if ( 'resource_missing' === $stripe_code ) {
				Logger::log( 'cancel_reader_action: No action to cancel on reader.' );
				return array( 'status' => 'idle' );
			}

			return $this->handle_stripe_exception( $e, 'cancel_reader_action_error' );
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'cancel_reader_action_error' );
		}
	}

	/**
	 * Push a zero-total placeholder cart to the reader display.
	 *
	 * Used only as a best-effort keep-warm ping: it never shows order amounts.
	 * A rejection still exercises the reader's command channel, which is the
	 * point, so callers must treat every failure as a non-event.
	 *
	 * @param string $reader_id The reader ID.
	 *
	 * @return array|WP_Error The reader data or error.
	 */
	public function set_reader_display( string $reader_id ) {
		$total       = 0;
		$currency    = strtolower( get_woocommerce_currency() );
		$description = get_bloginfo( 'name' ) ? get_bloginfo( 'name' ) : 'Ready';
		$cart        = array(
			'type' => 'cart',
			'cart' => array(
				'currency'   => $currency,
				'total'      => $total,
				'line_items' => array(
					array(
						'description' => $description,
						'amount'      => $total,
						'quantity'    => 1,
					),
				),
			),
		);

		try {
			$reader = $this->timed(
				'set_reader_display',
				function () use ( $reader_id, $cart ) {
					return $this->get_stripe_client()->terminal->readers->setReaderDisplay( $reader_id, $cart );
				}
			);

			return $reader->toArray();
		} catch ( \Stripe\Exception\InvalidRequestException $e ) {
			if ( 'terminal_reader_busy' === $e->getStripeCode() ) {
				Logger::log( 'set_reader_display: Reader is busy; skipping warm.' );

				return array( 'status' => 'busy' );
			}

			return $this->handle_stripe_exception( $e, 'set_reader_display_error' );
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'set_reader_display_error' );
		}
	}

	/**
	 * Retrieve a single reader to inspect its current state.
	 *
	 * @param string $reader_id The reader ID.
	 *
	 * @return array|WP_Error The reader data or error.
	 */
	public function get_reader( string $reader_id ) {
		try {
			$reader = $this->with_read_timeout(
				function () use ( $reader_id ) {
					return $this->timed(
						'get_reader',
						function () use ( $reader_id ) {
							$stripe = $this->get_stripe_client();

							return $stripe->terminal->readers->retrieve( $reader_id );
						}
					);
				}
			);

			return $reader->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'get_reader_error' );
		}
	}

	/**
	 * Update order from payment intent data.
	 *
	 * @param WC_Order              $order          The WooCommerce order.
	 * @param \Stripe\PaymentIntent $payment_intent The Stripe payment intent.
	 *
	 * @return void
	 */
	public function update_order_from_payment_intent( WC_Order &$order, \Stripe\PaymentIntent $payment_intent ): void {
		// Reconcile an on-reader tip before the order is completed, even when
		// the charge is not expanded on the intent.
		TipReconciler::maybe_add_tip_to_order( $order, $payment_intent );

		// Extract charge data.
		$charge = $payment_intent->charges->data[0] ?? null;

		if ( $charge ) {
			// Save immediate metadata.
			$order->update_meta_data( '_transaction_id', $charge->id );
			$order->update_meta_data( '_stripe_currency', strtoupper( $charge->currency ) );
			$order->update_meta_data( '_stripe_charge_captured', $charge->captured ? 'yes' : 'no' );
			$order->update_meta_data( '_stripe_intent_id', $payment_intent->id );
			$order->update_meta_data( '_stripe_terminal_livemode', ! empty( $payment_intent->livemode ) ? 'yes' : 'no' );
			$order->update_meta_data( '_stripe_card_type', ucfirst( $charge->payment_method_details->card->brand ?? '' ) );

			// Save order.
			$order->save();
		}
	}

	/**
	 * Get connection token for Stripe Terminal.
	 *
	 * @return array|WP_Error The connection token or error.
	 */
	public function get_connection_token() {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

			$connection_token = \Stripe\Terminal\ConnectionToken::create();

			return $connection_token->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'get_connection_token_error' );
		}
	}

	/**
	 * List Stripe Terminal locations.
	 *
	 * @return array|WP_Error The locations or error.
	 */
	public function list_locations() {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

			$locations = $this->with_read_timeout(
				function () {
					return \Stripe\Terminal\Location::all();
				}
			);

			return $locations->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'list_locations_error' );
		}
	}

	/**
	 * List locations across all pages for the settings screen.
	 *
	 * @return array|WP_Error Location arrays or error.
	 */
	public function list_all_locations() {
		try {
			// The read timeout covers the first page and every lazy page the iterator fetches.
			return $this->with_read_timeout(
				function () {
					$collection = $this->get_stripe_client()->terminal->locations->all( array( 'limit' => 100 ) );
					$locations  = array();
					foreach ( $collection->autoPagingIterator() as $location ) {
						$locations[] = $location->toArray();
					}
					return $locations;
				}
			);
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'list_all_locations_error' );
		}
	}

	/**
	 * Resolve a Terminal location's display name for cashier-facing copy.
	 *
	 * The POS shows the name beside the reader (an id like tml_… is not something a cashier
	 * reads). Cached for a week per location; a failed lookup returns null and never blocks a
	 * descriptor or a bootstrap — the id still travels, the name is a courtesy.
	 *
	 * @param string $location_id Terminal location id (tml_…).
	 *
	 * @return null|string Display name, or null when unknown.
	 */
	public function get_location_display_name( string $location_id ): ?string {
		if ( '' === $location_id ) {
			return null;
		}
		$cache_key = 'stwc_location_name_' . substr( md5( $this->api_key . '|' . $location_id ), 0, 12 );
		$cached    = get_transient( $cache_key );
		if ( \is_array( $cached ) ) {
			return null;
		}
		if ( \is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );
			$location = $this->with_read_timeout(
				function () use ( $location_id ) {
					return \Stripe\Terminal\Location::retrieve( $location_id );
				}
			);
		} catch ( Exception $e ) {
			Logger::log( \sprintf( 'get_location_display_name: Location::retrieve(%s) failed with %s: %s; the POS shows the reader without a location name (not retried for an hour).', $location_id, \get_class( $e ), $e->getMessage() ) );
			// A restricted key or an outage must not cost a Stripe read on every descriptor build.
			set_transient( $cache_key, self::LOCATION_NAME_UNKNOWN, 3600 );
			return null;
		}
		$name = isset( $location->display_name ) ? trim( (string) $location->display_name ) : '';
		if ( '' === $name ) {
			set_transient( $cache_key, self::LOCATION_NAME_UNKNOWN, 3600 );
			return null;
		}
		set_transient( $cache_key, $name, 604800 );
		return $name;
	}

	/**
	 * Register a Stripe Terminal reader.
	 *
	 * @param string $location_id       The location ID.
	 * @param string $registration_code The registration code.
	 *
	 * @return array|WP_Error The registered reader or error.
	 */
	public function register_reader( string $location_id, string $registration_code ) {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

			$reader = \Stripe\Terminal\Reader::create(
				array(
					'registration_code' => $registration_code,
					'location'          => $location_id,
				)
			);

			return $reader->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'register_reader_error' );
		}
	}

	/**
	 * List readers across all pages for the server provider.
	 *
	 * @return array|WP_Error Reader arrays or error.
	 */
	public function list_all_readers() {
		try {
			$collection = $this->get_stripe_client()->terminal->readers->all( array( 'limit' => 100 ) );
			$readers    = array();
			foreach ( $collection->autoPagingIterator() as $reader ) {
				$readers[] = $reader->toArray();
			}
			return $readers;
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'list_all_readers_error' );
		}
	}

	/**
	 * Get reader status.
	 *
	 * @param null|string $reader_id Optional reader ID to get status for specific reader.
	 *
	 * @return array|WP_Error The reader status or error.
	 */
	public function get_reader_status( ?string $reader_id = null ) {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

			if ( $reader_id ) {
				$reader = $this->with_read_timeout(
					function () use ( $reader_id ) {
						return \Stripe\Terminal\Reader::retrieve( $reader_id );
					}
				);

				return $reader->toArray();
			}
				// Get all readers.
			$readers = $this->with_read_timeout(
				function () {
					return \Stripe\Terminal\Reader::all();
				}
			);

			return $readers->toArray();
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'get_reader_status_error' );
		}
	}

	/**
	 * Handle Stripe webhook events.
	 *
	 * @param array  $payload   The webhook payload.
	 * @param string $signature The webhook signature.
	 *
	 * @return array|WP_Error The webhook processing result or error.
	 */
	public function handle_webhook( array $payload, string $signature ) {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

				// Verify webhook signature.
			$webhook_secret = $this->get_webhook_secret();
			if ( ! $webhook_secret ) {
				return new WP_Error(
					'webhook_secret_missing',
					'Webhook secret not configured.',
					array( 'status' => 500 )
				);
			}

			$event = \Stripe\Webhook::constructEvent(
				$payload,
				$signature,
				$webhook_secret
			);

				// Handle the event.
			switch ( $event->type ) {
				case 'payment_intent.succeeded':
					return $this->handle_payment_intent_succeeded( $event->data->object );
				case 'payment_intent.payment_failed':
					return $this->handle_payment_intent_failed( $event->data->object );
				case 'charge.succeeded':
					return $this->handle_charge_succeeded( $event->data->object );
				default:
					return array(
						'success' => true,
						'message' => 'Event type not handled: ' . $event->type,
					);
			}
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'webhook_processing_error' );
		}
	}

	/**
	 * Check payment status directly from Stripe for an order.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 *
	 * @return array|WP_Error The payment status information or error.
	 */
	public function check_payment_status_from_stripe( WC_Order $order ) {
		if ( Legacy_Adoption::is_adopted( (string) $order->get_meta( '_stripe_terminal_payment_intent_id' ) ) ) {
			return new WP_Error( 'stwc_intent_adopted', __( 'This payment is now handled by WooCommerce POS Pro; reopen the order from the POS.', 'stripe-terminal-for-woocommerce' ), array( 'status' => 409 ) );
		}
		return $this->with_read_timeout(
			function () use ( $order ) {
				return $this->check_payment_status_with_read_timeout( $order );
			}
		);
	}

	/**
	 * Whether an intent belongs to WooCommerce POS Pro's ledger (a keypad leg, or an attempt Pro
	 * adopted on upgrade): a split order's partial payment, which must never complete the order
	 * through this panel.
	 *
	 * @param \Stripe\PaymentIntent $payment_intent Intent.
	 */
	private static function is_pro_intent( $payment_intent ): bool {
		return ! empty( $payment_intent->metadata->wcpos_payment_id ) || Legacy_Adoption::is_adopted( (string) ( $payment_intent->id ?? '' ) );
	}

	/**
	 * Perform the payment-status lookup while the read timeout is active.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 *
	 * @return array|WP_Error The payment status information or error.
	 */
	private function check_payment_status_with_read_timeout( WC_Order $order ) {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );

			$order_id = $order->get_id();

			// The panel's own recorded intent first: the order's transaction id may be a POS keypad
			// leg Free copied there, which is a partial payment and never this panel's attempt.
			$recorded_payment_intent_id = $order->get_meta( '_stripe_terminal_payment_intent_id' );
			if ( $recorded_payment_intent_id ) {
				try {
					$payment_intent = \Stripe\PaymentIntent::retrieve( $recorded_payment_intent_id );
				} catch ( \Stripe\Exception\InvalidRequestException $e ) {
					if ( 404 !== $e->getHttpStatus() ) {
						return $this->handle_stripe_exception( $e, 'check_payment_status_error' );
					}

					Logger::log( 'Stripe Terminal manual status check: recorded payment intent not found, falling back to the transaction id.' );
				}
			}

			// Then the order transaction id, for an order completed before the intent was recorded.
			$transaction_id = $order->get_transaction_id();
			if ( ! isset( $payment_intent ) && $transaction_id ) {
				try {
					// Check if it's a payment intent ID.
					if ( 0 === strpos( $transaction_id, 'pi_' ) ) {
						$payment_intent = \Stripe\PaymentIntent::retrieve( $transaction_id );
					} else {
						// It might be a charge ID, get the payment intent from the charge.
						$charge         = \Stripe\Charge::retrieve( $transaction_id );
						$payment_intent = \Stripe\PaymentIntent::retrieve( $charge->payment_intent );
					}
				} catch ( \Stripe\Exception\InvalidRequestException $e ) {
					Logger::log( 'Stripe Terminal manual status check: transaction ID not found in Stripe, falling back to metadata search.' );
				}
			}

			// The transaction id may name a POS leg Pro drove or adopted: never this panel's payment.
			if ( isset( $payment_intent ) && self::is_pro_intent( $payment_intent ) ) {
				unset( $payment_intent );
			}

			// If we don't have a payment intent yet, search for it by order metadata.
			if ( ! isset( $payment_intent ) ) {
				$payment_intents = \Stripe\PaymentIntent::all(
					array(
						'limit' => 100,
					)
				);

				foreach ( $payment_intents->data as $pi ) {
					if ( isset( $pi->metadata->order_id ) && $pi->metadata->order_id == $order_id && ! self::is_pro_intent( $pi ) ) {
						$payment_intent = $pi;

						break;
					}
				}
			}

			if ( ! isset( $payment_intent ) ) {
				return new WP_Error(
					'payment_intent_not_found',
					'No payment intent found for this order in Stripe.',
					array( 'status' => 404 )
				);
			}

				// Get the latest charge for this payment intent.
			$charges = \Stripe\Charge::all(
				array(
					'payment_intent' => $payment_intent->id,
					'limit'          => 1,
				)
			);

			$latest_charge = null;
			if ( ! empty( $charges->data ) ) {
				$latest_charge = $charges->data[0];
			}

			if ( $latest_charge && $latest_charge->paid && 'succeeded' === $payment_intent->status ) {
				// Storage's copy, past this request's caches; Free throws for an order it cannot read.
				$order = Ledger::instance()->fresh( (int) $order->get_id() );
			}

				// If we found a fully succeeded PaymentIntent and charge but the order isn't paid yet, save metadata.
				$metadata_saved = false;
			if ( $latest_charge && $latest_charge->paid && 'succeeded' === $payment_intent->status && ! $order->is_paid() ) {
				// Reconcile the tip before the gateway completes the recovered payment.
				$this->update_order_from_payment_intent( $order, $payment_intent );

				// Save payment metadata instead of completing the order.
				$order->update_meta_data( '_stripe_terminal_payment_intent_id', $payment_intent->id );
				$order->update_meta_data( '_stripe_terminal_charge_id', $latest_charge->id );
				$order->update_meta_data( '_stripe_terminal_payment_status', 'succeeded' );
				$order->update_meta_data( '_stripe_terminal_payment_amount', $latest_charge->amount );
				$order->update_meta_data( '_stripe_terminal_payment_currency', $latest_charge->currency );
				$is_moto        = isset( $payment_intent->payment_method_types ) && in_array( 'card', (array) $payment_intent->payment_method_types, true );
				$payment_method = $is_moto ? 'card' : 'card_present';
				if ( $is_moto ) {
					$order->update_meta_data( '_stripe_terminal_moto', 'yes' );
				} else {
					$order->delete_meta_data( '_stripe_terminal_moto' );
				}
				$order->update_meta_data( '_stripe_terminal_payment_method', $payment_method );
				$order->save();

				// Add order note.
				/* translators: 1: Payment intent ID, 2: charge ID. */
				$order_note = __( 'Stripe Terminal payment detected via manual check. Payment Intent: %1$s, Charge: %2$s. Order ready for processing.', 'stripe-terminal-for-woocommerce' );

				$order->add_order_note(
					\sprintf(
						$order_note,
						$payment_intent->id,
						$latest_charge->id
					)
				);

				$metadata_saved = true;
			}

				// Get the return URL if payment is successful.
				$return_url = null;
			if ( $order->is_paid() ) {
				// We need to get the gateway instance to call order_received_url.
				$gateway = WC()->payment_gateways()->payment_gateways()['stripe_terminal_for_woocommerce'] ?? null;
				if ( $gateway ) {
					// Get the default return URL first.
					$default_url = $gateway->get_return_url( $order );
					// Then apply our custom POS logic.
					$return_url = $gateway->order_received_url( $default_url, $order );
				}
			}

			return array(
				'success'        => true,
				'payment_intent' => array(
					'id'       => $payment_intent->id,
					'status'   => $payment_intent->status,
					'amount'   => $payment_intent->amount,
					'currency' => $payment_intent->currency,
					'created'  => $payment_intent->created,
				),
				'charge' => $latest_charge ? array(
					'id'       => $latest_charge->id,
					'status'   => $latest_charge->status,
					'paid'     => $latest_charge->paid,
					'amount'   => $latest_charge->amount,
					'currency' => $latest_charge->currency,
					'created'  => $latest_charge->created,
				) : null,
				'order_status'    => $order->get_status(),
				'order_paid'      => $order->is_paid(),
				'metadata_saved'  => $metadata_saved,
				'return_url'      => $return_url,
			);
		} catch ( TipClaimBusyException $e ) {
			// Stripe confirmed the charge; another request is still writing the tip.
			return new WP_Error( 'stwc_payment_busy', $e->getMessage(), array( 'status' => 409 ) );
		} catch ( Exception $e ) {
			return $this->handle_stripe_exception( $e, 'check_payment_status_error' );
		}
	}

	/**
	 * Handle successful payment intent.
	 *
	 * @param \Stripe\PaymentIntent $payment_intent The payment intent.
	 *
	 * @return array|WP_Error The result or error.
	 */
	private function handle_payment_intent_succeeded( \Stripe\PaymentIntent $payment_intent ) {
		$order_id = $payment_intent->metadata->order_id ?? null;
		if ( ! empty( $payment_intent->metadata->wcpos_payment_id ) || Legacy_Adoption::is_adopted( (string) ( $payment_intent->id ?? '' ) ) ) {
			// A WooCommerce POS 1.11 ledger leg is settled by Pro, never by the legacy handlers.
			return array(
				'success' => true,
				'message' => 'POS ledger intent; handled by WooCommerce POS Pro.',
			);
		}

		if ( ! $order_id ) {
			return new WP_Error(
				'missing_order_id',
				'Order ID not found in payment intent metadata.',
				array( 'status' => 400 )
			);
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error(
				'invalid_order',
				'Order not found.',
				array( 'status' => 404 )
			);
		}

			// Update order from payment intent.
			$this->update_order_from_payment_intent( $order, $payment_intent );

			// Complete the payment through Pro's host step; an order storage cannot read throws to the
			// catch in handle_webhook().
		wcpos_pro_complete_order( (int) $order->get_id(), Settings::GATEWAY_ID, Settings::get_gateway_title(), (string) $payment_intent->id );

		return array(
			'success'  => true,
			'message'  => 'Payment completed successfully.',
			'order_id' => $order_id,
		);
	}

	/**
	 * Handle successful charge.
	 *
	 * @param \Stripe\Charge $charge The charge object.
	 *
	 * @return array|WP_Error The result or error.
	 */
	private function handle_charge_succeeded( \Stripe\Charge $charge ) {
			// Get the payment intent from the charge.
		$payment_intent_id = $charge->payment_intent;

		if ( ! $payment_intent_id ) {
			return new WP_Error(
				'missing_payment_intent',
				'Payment intent ID not found in charge.',
				array( 'status' => 400 )
			);
		}

			// Retrieve the payment intent to get order metadata.
		$payment_intent = $this->with_read_timeout(
			function () use ( $payment_intent_id ) {
				return \Stripe\PaymentIntent::retrieve( $payment_intent_id );
			}
		);
		$order_id       = $payment_intent->metadata->order_id ?? null;
		if ( ! empty( $payment_intent->metadata->wcpos_payment_id ) || Legacy_Adoption::is_adopted( (string) ( $payment_intent->id ?? '' ) ) ) {
			// A WooCommerce POS 1.11 ledger leg is settled by Pro, never by the legacy handlers.
			return array(
				'success' => true,
				'message' => 'POS ledger intent; handled by WooCommerce POS Pro.',
			);
		}

		if ( ! $order_id ) {
			return new WP_Error(
				'missing_order_id',
				'Order ID not found in payment intent metadata.',
				array( 'status' => 400 )
			);
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error(
				'invalid_order',
				'Order not found: ' . $order_id,
				array( 'status' => 404 )
			);
		}

			// Double-check that the order needs payment.
		if ( $order->is_paid() ) {
			return array(
				'success'  => true,
				'message'  => 'Order already paid.',
				'order_id' => $order_id,
			);
		}

			// Save payment metadata instead of completing the order.
			$order->update_meta_data( '_stripe_terminal_payment_intent_id', $payment_intent->id );
		$order->update_meta_data( '_stripe_terminal_charge_id', $charge->id );
		$order->update_meta_data( '_stripe_terminal_payment_status', 'succeeded' );
		$order->update_meta_data( '_stripe_terminal_payment_amount', $charge->amount );
		$order->update_meta_data( '_stripe_terminal_payment_currency', $charge->currency );
		$is_moto        = isset( $payment_intent->payment_method_types ) && in_array( 'card', (array) $payment_intent->payment_method_types, true );
		$payment_method = $is_moto ? 'card' : 'card_present';
		if ( $is_moto ) {
			$order->update_meta_data( '_stripe_terminal_moto', 'yes' );
		} else {
			$order->delete_meta_data( '_stripe_terminal_moto' );
		}
		$order->update_meta_data( '_stripe_terminal_payment_method', $payment_method );
		$order->save();

			// Add order note.
			/* translators: 1: Payment intent ID, 2: charge ID. */
			$order_note = __( 'Stripe Terminal payment detected via webhook. Payment Intent: %1$s, Charge: %2$s. Order ready for processing.', 'stripe-terminal-for-woocommerce' );

			$order->add_order_note(
				\sprintf(
					$order_note,
					$payment_intent->id,
					$charge->id
				)
			);

		return array(
			'success'   => true,
			'message'   => 'Payment metadata saved. Order ready for processing.',
			'order_id'  => $order_id,
			'charge_id' => $charge->id,
		);
	}

	/**
	 * Handle failed payment intent.
	 *
	 * @param \Stripe\PaymentIntent $payment_intent The payment intent.
	 *
	 * @return array|WP_Error The result or error.
	 */
	private function handle_payment_intent_failed( \Stripe\PaymentIntent $payment_intent ) {
		$order_id = $payment_intent->metadata->order_id ?? null;
		if ( ! empty( $payment_intent->metadata->wcpos_payment_id ) || Legacy_Adoption::is_adopted( (string) ( $payment_intent->id ?? '' ) ) ) {
			// A WooCommerce POS 1.11 ledger leg is settled by Pro, never by the legacy handlers.
			return array(
				'success' => true,
				'message' => 'POS ledger intent; handled by WooCommerce POS Pro.',
			);
		}

		if ( ! $order_id ) {
			return new WP_Error(
				'missing_order_id',
				'Order ID not found in payment intent metadata.',
				array( 'status' => 400 )
			);
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error(
				'invalid_order',
				'Order not found.',
				array( 'status' => 404 )
			);
		}

			// Update order status to failed.
			$order->update_status( 'failed', __( 'Payment failed via Stripe Terminal.', 'stripe-terminal-for-woocommerce' ) );

		return array(
			'success'  => true,
			'message'  => 'Payment failure handled.',
			'order_id' => $order_id,
		);
	}

	/**
	 * Get webhook secret from settings.
	 *
	 * @return null|string The webhook secret or null if not found.
	 */
	private function get_webhook_secret() {
		$settings  = get_option( 'woocommerce_stripe_terminal_for_woocommerce_settings', array() );
		$test_mode = $settings['test_mode'] ?? 'no';

		return 'yes' === $test_mode
			? $settings['test_webhook_secret'] ?? null
			: $settings['webhook_secret'] ?? null;
	}

	/**
	 * Describe the API key without exposing it (e.g. "rk_live", "sk_test").
	 *
	 * @return string The key prefix.
	 */
	private function api_key_type(): string {
		return substr( $this->api_key, 0, 7 );
	}

	/**
	 * Resolve the Stripe account country for a currency check.
	 *
	 * A cached country that would reject the currency is re-fetched from
	 * Stripe before the rejection stands, so a stale cache (rotated key,
	 * account moved) never blocks a valid payment.
	 *
	 * @param string $currency Lowercase currency code the order is in.
	 *
	 * @return null|string Two-letter country code, or null if it cannot be determined.
	 */
	private function resolve_account_country( string $currency ): ?string {
		$cache_key      = $this->account_country_cache_key();
		$cached_country = get_transient( $cache_key );

		if ( false === $cached_country ) {
			return $this->fetch_account_country();
		}

		Logger::log( '[timing] Account::retrieve (cache) took 0ms' );

		if ( \in_array( $currency, $this->currencies_for_country( $cached_country ), true ) ) {
			return $cached_country;
		}

		Logger::log( \sprintf( 'resolve_account_country: cached country %s does not support %s; re-checking with Stripe.', $cached_country, strtoupper( $currency ) ) );
		delete_transient( $cache_key );

		return $this->fetch_account_country();
	}

	/**
	 * Cache key for the account country, scoped to the API key in use.
	 *
	 * @return string The transient key.
	 */
	private function account_country_cache_key(): string {
		return 'stwc_account_country_' . substr( md5( $this->api_key ), 0, 8 );
	}

	/**
	 * Fetch the account country from Stripe and cache it for a week.
	 *
	 * @return null|string Two-letter country code, or null if the lookup failed.
	 */
	private function fetch_account_country(): ?string {
		try {
			\Stripe\Stripe::setApiKey( $this->api_key );
			$account = $this->with_read_timeout(
				function () {
					return $this->timed(
						'Account::retrieve',
						function () {
							return \Stripe\Account::retrieve();
						}
					);
				}
			);
		} catch ( Exception $e ) {
			Logger::log(
				\sprintf(
					'fetch_account_country: Account::retrieve failed with %s: %s (key %s). The account country cannot be determined, so the local currency check is skipped. A restricted key needs the "Account" read permission for this lookup.',
					\get_class( $e ),
					$e->getMessage(),
					$this->api_key_type()
				)
			);

			return null;
		}

		if ( empty( $account->country ) ) {
			Logger::log( 'fetch_account_country: Stripe returned an account without a country (account ' . ( $account->id ?? 'unknown' ) . '); skipping local currency check.' );

			return null;
		}

		$country = (string) $account->country;
		set_transient( $this->account_country_cache_key(), $country, 604800 );
		Logger::log(
			\sprintf(
				'fetch_account_country: Stripe account %s is registered in %s; supported Terminal currencies: %s (cached for 7 days).',
				$account->id ?? 'unknown',
				$country,
				strtoupper( implode( ', ', $this->currencies_for_country( $country ) ) )
			)
		);

		return $country;
	}

	/**
	 * Get supported Stripe Terminal currencies for an account country.
	 *
	 * @param string $country Two-letter ISO country code.
	 *
	 * @return array Array of lowercase supported currency codes.
	 */
	private function currencies_for_country( string $country ): array {
		switch ( $country ) {
			case 'US':
				return array( 'usd' );
			case 'CA':
				return array( 'cad' );
			case 'GB':
				return array( 'gbp' );
			case 'AU':
				return array( 'aud' );
			case 'NZ':
				return array( 'nzd' );
			case 'SG':
				return array( 'sgd' );
			case 'JP':
				return array( 'jpy' );
			case 'HK':
				return array( 'hkd' );
			case 'CH':
				return array( 'chf' );
			case 'NO':
				return array( 'nok' );
			case 'SE':
				return array( 'sek' );
			case 'DK':
				return array( 'dkk' );
			case 'PL':
				return array( 'pln' );
			case 'CZ':
				return array( 'czk' );
			case 'HU':
				return array( 'huf' );
			case 'RO':
				return array( 'ron' );
			case 'BG':
				return array( 'bgn' );
			case 'HR':
				return array( 'hrk' );
			case 'RS':
				return array( 'rsd' );
			case 'IS':
				return array( 'isk' );
			case 'MY':
				return array( 'myr' );
			case 'TH':
				return array( 'thb' );
			case 'IN':
				return array( 'inr' );
			case 'MX':
				return array( 'mxn' );
			case 'BR':
				return array( 'brl' );
			case 'AR':
				return array( 'ars' );
			case 'CL':
				return array( 'clp' );
			case 'CO':
				return array( 'cop' );
			case 'PE':
				return array( 'pen' );
			case 'UY':
				return array( 'uyu' );
			case 'PY':
				return array( 'pyg' );
			case 'BO':
				return array( 'bob' );
			case 'VE':
				return array( 'ves' );
			case 'GT':
				return array( 'gtq' );
			case 'HN':
				return array( 'hnl' );
			case 'NI':
				return array( 'nio' );
			case 'CR':
				return array( 'crc' );
			case 'PA':
				return array( 'pab' );
			case 'DO':
				return array( 'dop' );
			case 'TT':
				return array( 'ttd' );
			case 'JM':
				return array( 'jmd' );
			case 'BZ':
				return array( 'bzd' );
			case 'BB':
				return array( 'bbd' );
			case 'BS':
				return array( 'bsd' );
			default:
				// European countries and everything else: EUR plus the common regional currencies.
				return array( 'eur', 'gbp', 'chf', 'nok', 'sek', 'dkk', 'pln', 'czk', 'huf', 'ron', 'bgn', 'hrk', 'rsd', 'isk' );
		}
	}
}
