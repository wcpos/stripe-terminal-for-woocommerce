<?php
/**
 * Minimal Pro and WordPress contracts; production classes win when present.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal
 */

// phpcs:disable Universal.Namespaces, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO -- Requested single bootstrap stub bundles Pro and WordPress contracts.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Mirror upstream WordPress and Pro contract names.
namespace WCPOS\WooCommercePOSPro\Payments\Server {
	if ( ! interface_exists( Provider_Adapter_Interface::class ) ) {
		interface Provider_Adapter_Interface {
			/** Identify the provider. */
			public function provider(): string;
			/**
			 * Describe gateway capabilities.
			 *
			 * @param \WC_Payment_Gateway $gateway Gateway instance.
			 */
			public function describe( \WC_Payment_Gateway $gateway ): array;
			/** List available readers. */
			public function list_readers();
			/**
			 * Create a reader action.
			 *
			 * @param array  $row Ledger row.
			 * @param string $reader_id Reader ID.
			 */
			public function create_reader_action( array $row, string $reader_id );
			/**
			 * Fetch the provider observation.
			 *
			 * @param string $ref Payment reference.
			 */
			public function fetch( string $ref );
			/**
			 * Request cancellation.
			 *
			 * @param string $ref Payment reference.
			 */
			public function cancel( string $ref );
			/**
			 * Request capture.
			 *
			 * @param string $ref Payment reference.
			 */
			public function capture( string $ref );
			/**
			 * Refund the payment.
			 *
			 * @param array  $row Ledger row.
			 * @param int    $refund_id WooCommerce refund ID.
			 * @param string $amount Decimal major amount.
			 */
			public function refund( array $row, int $refund_id, string $amount );
			/**
			 * Verify the signed webhook.
			 *
			 * @param \WP_REST_Request $request Webhook request.
			 */
			public function verify_webhook( \WP_REST_Request $request );
		}
	}
	if ( ! class_exists( Abstract_Provider_Adapter::class ) ) {
		/** Test double for Abstract_Provider_Adapter. */
		abstract class Abstract_Provider_Adapter implements Provider_Adapter_Interface {
			/**
			 * Keep a potentially dispatched charge pending when the provider cannot answer.
			 *
			 * @param string $code Error code.
			 * @param string $message Error message.
			 */
			protected function indeterminate( string $code, string $message ): \WP_Error {
				return new \WP_Error( $code, $message, array( 'indeterminate' => true, 'status' => 502 ) );
			}
		}
	}
	if ( ! class_exists( Event_Log::class ) ) {
		/** Test double for Event_Log. */
		class Event_Log {
			/**
			 * Return the unchanged test ledger row.
			 *
			 * @param array  $row Ledger row.
			 * @param string $level Log level.
			 * @param string $message Log message.
			 */
			public static function append( array $row, string $level, string $message ): array {
				return $row;
			}
		}
	}
	if ( ! class_exists( Reader_Curation::class ) ) {
		/** Test double for Reader_Curation. */
		class Reader_Curation {
			/**
			 * Forgotten.
			 *
			 * @var mixed
			 */
			public static $forgotten = array();
			/**
			 * Record the forgotten reader.
			 *
			 * @param string $id Reader ID.
			 */
			public static function forget( string $id ): void {
				self::$forgotten[] = $id;
			}
		}
	}
}

namespace WCPOS\WooCommercePOSPro\Payments\Device {

	if ( ! class_exists( Abstract_Device_Provider_Adapter::class ) ) {
		/** Minimal SDK-driven provider contract. */
		abstract class Abstract_Device_Provider_Adapter {
			/** Provider identity. */
			abstract public function provider(): string;
			/**
			 * Hardware description.
			 *
			 * @param \WC_Payment_Gateway $gateway Gateway instance.
			 */
			abstract public function describe( \WC_Payment_Gateway $gateway ): array;
			/**
			 * Connection handoff.
			 *
			 * @param \WC_Payment_Gateway $gateway Gateway instance.
			 * @param array               $context Device context.
			 */
			abstract public function bootstrap( \WC_Payment_Gateway $gateway, array $context );
			/**
			 * Intent handoff.
			 *
			 * @param array $row Ledger row.
			 * @param array $context Device context.
			 */
			abstract public function create_intent( array $row, array $context );
			/**
			 * Provider observation.
			 *
			 * @param string $ref Intent ID.
			 */
			abstract public function fetch( string $ref );
			/**
			 * Cancellation outcome.
			 *
			 * @param string $ref Intent ID.
			 */
			abstract public function cancel( string $ref );
			/**
			 * Refund outcome.
			 *
			 * @param array  $row Ledger row.
			 * @param int    $refund_id WooCommerce refund ID.
			 * @param string $amount Decimal major amount.
			 */
			abstract public function refund( array $row, int $refund_id, string $amount );
			/**
			 * Automatic capture does not accept a server capture request.
			 *
			 * @param string $ref Intent ID.
			 */
			public function capture( string $ref ) {
				return new \WP_Error( 'wcpos_capture_mode_unsupported', 'Manual capture is unsupported.', array( 'status' => 501 ) );
			}
		}
	}
}

namespace {

	if ( ! function_exists( 'wcpos_pro_payment_id_for_action' ) ) {
		/**
		 * Pro's adopted-action lookup; a test sets $GLOBALS['stwc_payment_id_for_action'] to a map of intent id => row id.
		 *
		 * @param string $provider Provider family.
		 * @param string $ref      Action reference.
		 */
		function wcpos_pro_payment_id_for_action( string $provider, string $ref ): ?string {
			$GLOBALS['stwc_payment_id_lookups'][] = array( $provider, $ref );
			return $GLOBALS['stwc_payment_id_for_action'][ $ref ] ?? null;
		}
	}
	if ( ! function_exists( 'wcpos_pro_register_device_provider' ) ) {
		/**
		 * Record device registrations for integration assertions.
		 *
		 * @param string $gateway_id Gateway ID.
		 * @param string $adapter_class Adapter class.
		 */
		function wcpos_pro_register_device_provider( string $gateway_id, string $adapter_class ): void {
			$GLOBALS['stwc_device_provider_registrations'][] = array( $gateway_id, $adapter_class );
		}
	}
	if ( ! class_exists( 'WP_REST_Request' ) ) {
		/** Test double for WP_REST_Request. */
		class WP_REST_Request {
			/**
			 * Body.
			 *
			 * @var mixed
			 */
			private $body    = '';
			/**
			 * Headers.
			 *
			 * @var mixed
			 */
			private $headers = array();
			/**
			 * Params.
			 *
			 * @var mixed
			 */
			private $params  = array();
			/**
			 * Set the test request body.
			 *
			 * @param string $body Request body.
			 */
			public function set_body( $body ) {
				$this->body = $body;
			}
			/** Read the test request body. */
			public function get_body() {
				return $this->body;
			}
			/**
			 * Set a test request header.
			 *
			 * @param string $key Header name.
			 * @param string $value Header value.
			 */
			public function set_header( $key, $value ) {
				$this->headers[ strtolower( $key ) ] = $value;
			}
			/**
			 * Read a test request header.
			 *
			 * @param string $key Header name.
			 */
			public function get_header( $key ) {
				return $this->headers[ strtolower( $key ) ] ?? null;
			}
			/**
			 * Read a test request parameter.
			 *
			 * @param string $key Parameter name.
			 */
			public function get_param( $key ) {
				return $this->params[ $key ] ?? null;
			}
		}
	}
}

namespace WCPOS\WooCommercePOS\Payments\Contract {
	if ( ! class_exists( Order_Lock::class ) ) {
		/** Test double for Free's per-order lock: runs the callback and records the ids locked. */
		class Order_Lock {
			/**
			 * Order ids locked, in order.
			 *
			 * @var int[]
			 */
			public static $locked = array();
			/**
			 * Order ids whose lock is held by someone else.
			 *
			 * @var int[]
			 */
			public static $refuse = array();
			/** The single instance. */
			public static function instance(): self {
				return new self();
			}
			/**
			 * Run the callback as if the lock were held, or refuse as Free does.
			 *
			 * @param int      $order_id Order id.
			 * @param callable $callback Work.
			 */
			public function with_lock( int $order_id, callable $callback ) {
				if ( in_array( $order_id, self::$refuse, true ) ) {
					return new \WP_Error( 'wcpos_payment_locked' );
				}
				self::$locked[] = $order_id;
				return $callback();
			}
			/**
			 * Order ids released, in order.
			 *
			 * @var int[]
			 */
			public static $released = array();
			/**
			 * Take the lock, or refuse as Free does after its wait.
			 *
			 * @param int $order_id Order id.
			 */
			public function acquire( int $order_id ): bool {
				if ( in_array( $order_id, self::$refuse, true ) ) {
					return false;
				}
				self::$locked[] = $order_id;
				return true;
			}
			/**
			 * Release the lock.
			 *
			 * @param int $order_id Order id.
			 */
			public function release( int $order_id ): void {
				self::$released[] = $order_id;
			}
		}
	}
	if ( ! class_exists( Ledger_Persistence_Exception::class ) ) {
		/** Test double for Free's exception for an order that cannot be read. */
		final class Ledger_Persistence_Exception extends \RuntimeException {}
	}
	if ( ! class_exists( Ledger::class ) ) {
		/** Test double for Free's ledger: tests set the rows it answers with. */
		class Ledger {
			public const COUNTING_STATUSES = array( 'authorized', 'captured' );
			/**
			 * Rows the double returns.
			 *
			 * @var array
			 */
			public static $rows = array();
			/** The single instance. */
			public static function instance(): self {
				return new self();
			}
			/**
			 * Read the test rows.
			 *
			 * @param object $order Order.
			 */
			public function read( $order ): array {
				return self::$rows;
			}
			/**
			 * What storage holds, by test: a callable fn( int $id ) answering the storage copy. Unset, the
			 * storage read is wc_get_order().
			 *
			 * @var callable|null
			 */
			public static $storage = null;
			/**
			 * The order as storage holds it, past this request's caches; throws, as Free does, when it
			 * cannot be read.
			 *
			 * @param int $id Order id.
			 * @throws Ledger_Persistence_Exception When the order cannot be read.
			 */
			public function fresh( int $id ) {
				$order = null !== self::$storage ? ( self::$storage )( $id ) : wc_get_order( $id );
				if ( ! is_object( $order ) ) {
					throw new Ledger_Persistence_Exception( 'WCPOS order could not be read.' );
				}
				return $order;
			}
		}
	}
}

namespace {
	if ( ! function_exists( 'wcpos_pro_complete_order' ) ) {
		/**
		 * Test double for Pro 2.0.9's host step (Order_Completion::complete()), in its order: the order
		 * lock (an id in Order_Lock::$refuse answers 'busy'), the storage read (Ledger::fresh(), which
		 * throws for an order it cannot read), the paid check, prepare (a WP_Error saves and stops), the
		 * claim, payment_complete(), the release. Each call is recorded in $GLOBALS['stwc_complete_order_calls'].
		 *
		 * @param int           $order_id       Order ID.
		 * @param string        $gateway_id     Gateway claimed onto the order.
		 * @param string        $title          Payment method title to claim with.
		 * @param string        $transaction_id Passed to payment_complete().
		 * @param callable|null $prepare        Prepare callback.
		 */
		function wcpos_pro_complete_order( int $order_id, string $gateway_id, string $title, string $transaction_id, ?callable $prepare = null ) {
			$GLOBALS['stwc_complete_order_calls'][] = array( $order_id, $gateway_id, $title, $transaction_id );
			$lock = \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::instance();
			if ( ! $lock->acquire( $order_id ) ) {
				return 'busy';
			}
			try {
				$order = \WCPOS\WooCommercePOS\Payments\Contract\Ledger::instance()->fresh( $order_id );
				if ( $order->is_paid() ) {
					return 'already_paid';
				}
				if ( null !== $prepare ) {
					$prepared = $prepare( $order );
					if ( is_wp_error( $prepared ) ) {
						$order->save();
						return $prepared;
					}
				}
				if ( $gateway_id !== $order->get_payment_method() || '' === $order->get_payment_method_title() ) {
					$order->set_payment_method( $gateway_id );
					$order->set_payment_method_title( $title );
				}
				$order->payment_complete( $transaction_id );
				return 'completed';
			} finally {
				$lock->release( $order_id );
			}
		}
	}
	if ( ! function_exists( 'wcpos_pro_save_reader_settings' ) ) {
		/**
		 * Test double for Pro 2.0.9's reader-settings writer (Reader_Curation::save()): each call is
		 * recorded in $GLOBALS['stwc_reader_saves'].
		 *
		 * @param string $gateway_id Gateway ID.
		 * @param array  $values     Reader choices.
		 * @param bool   $overwrite  Replace stored choices, or fill only missing ones.
		 */
		function wcpos_pro_save_reader_settings( string $gateway_id, array $values, bool $overwrite = true ): void {
			$GLOBALS['stwc_reader_saves'][] = array( $gateway_id, $values, $overwrite );
		}
	}
}
