<?php
/**
 * Stripe Terminal gateway
 * Handles the gateway for Stripe Terminal.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal
 */

namespace WCPOS\WooCommercePOS\StripeTerminal;

use WC_Abstract_Order;
use WC_Payment_Gateway;

/**
 * Class StripeTerminalGateway.
 */
class Gateway extends WC_Payment_Gateway {
	use Abstracts\StripeErrorHandler; // Include the Stripe error handler trait.

	private const GATEWAY_ID = 'stripe_terminal_for_woocommerce';

	/**
	 * Whether test mode is enabled.
	 *
	 * @var bool Whether test mode is enabled.
	 */
	protected $test_mode;

	/**
	 * The API key to use.
	 *
	 * @var string The API key to use.
	 */
	protected $api_key;

	/**
	 * The Stripe Terminal service instance.
	 *
	 * @var StripeTerminalService The Stripe Terminal service instance.
	 */
	protected $stripe_service;

	/**
	 * Reader choices, null on failure, or false before the first lookup.
	 *
	 * @var array|null|false
	 */
	private $terminal_options_cache = false;

	/**
	 * Constructor for the gateway.
	 */
	public function __construct() {
		$this->id                 = self::GATEWAY_ID;
		$this->method_title       = __( 'Stripe Terminal', 'stripe-terminal-for-woocommerce' );
		$this->method_description = __( 'Accept in-person payments using Stripe Terminal.', 'stripe-terminal-for-woocommerce' );
		$this->supports           = array( 'products', 'refunds' );

		// Load gateway settings.
		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->test_mode   = 'yes' === $this->get_option( 'test_mode' );
		$this->api_key     = Settings::get_api_key();

		// Save settings hook.
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'admin_init', array( $this, 'enforce_https_for_live_mode' ) );

		// Enqueue scripts on checkout pages.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_payment_scripts' ) );

			// Initialize the Stripe service.
			$this->init_stripe_service();
	}

	/**
	 * Claim terminal orders that bypass the pay form so POS uses this gateway's
	 * order status during payment_complete() and WooCommerce routes refunds here.
	 * Claim only at completion so an abandoned terminal attempt cannot leave this
	 * gateway on an order that is then paid another way.
	 *
	 * @param \WC_Order $order The order to claim; the caller handles saving.
	 */
	public static function claim_order_gateway( \WC_Order $order ): void {
		if ( self::GATEWAY_ID === $order->get_payment_method() && '' !== $order->get_payment_method_title() ) {
			return;
		}

		$settings = Settings::get_gateway_settings();
		$title    = ! empty( $settings['title'] ) ? $settings['title'] : __( 'Stripe Terminal', 'stripe-terminal-for-woocommerce' );
		$order->set_payment_method( self::GATEWAY_ID );
		$order->set_payment_method_title( $title );
	}

	/**
	 * Initialize gateway form fields.
	 */
	public function init_form_fields(): void {
		$terminal_options = $this->fetch_terminal_options();
		$connections = Settings::get_wcpos_connections();
		$settings = Settings::get_gateway_settings();
		$warnings = array();
		if ( ! Settings::site_is_https() ) {
			$warnings[] = __( 'Live mode needs an HTTPS site address.', 'stripe-terminal-for-woocommerce' );
		}
		if ( 'yes' === ( $settings['test_mode'] ?? 'no' ) && ! empty( $settings['secret_key'] ) ) {
			$warnings[] = __( 'If you did not turn Test Mode on, an earlier version may have done it when a page loaded without HTTPS. Untick it and save to take live payments.', 'stripe-terminal-for-woocommerce' );
		}
		$this->form_fields = array(
			'title' => array(
				'title'       => __( 'Title', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'The title displayed to customers during checkout.', 'stripe-terminal-for-woocommerce' ),
				'default'     => __( 'Stripe Terminal', 'stripe-terminal-for-woocommerce' ),
			),
			'description' => array(
				'title'       => __( 'Description', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'The description displayed to customers during checkout.', 'stripe-terminal-for-woocommerce' ),
				'default'     => __( 'Pay in person using Stripe Terminal.', 'stripe-terminal-for-woocommerce' ),
			),
			'secret_key' => array(
				'title'             => __( 'Live Secret Key', 'stripe-terminal-for-woocommerce' ),
				'type'              => 'secret_key',
				'description'       => '',
				'default'           => '',
				'custom_attributes' => array(
					'id' => 'secret_key',
					'autocomplete' => 'off',
				),
			),
			'test_secret_key' => array(
				'title'             => __( 'Test Secret Key', 'stripe-terminal-for-woocommerce' ),
				'type'              => 'secret_key',
				'description'       => '',
				'default'           => '',
				'custom_attributes' => array(
					'id' => 'test_secret_key',
					'autocomplete' => 'off',
				),
			),
			'default_reader' => array(
				'title'       => __( 'Default terminal', 'stripe-terminal-for-woocommerce' ),
				'type'        => null === $terminal_options ? 'text' : 'select',
				'options'     => array( '' => __( '— Select a terminal —', 'stripe-terminal-for-woocommerce' ) ) + ( $terminal_options ?? array() ),
				'default'     => '',
				'description' => __( 'Terminal used by default at POS checkout.', 'stripe-terminal-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'allowed_readers' => array(
				'title'       => __( 'Enabled terminals', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'options'     => $terminal_options,
				'default'     => array(),
				'description' => __( 'Limit POS checkout to selected terminals, or leave empty to allow all terminals.', 'stripe-terminal-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'lock_to_default' => array(
				'title'       => __( 'Lock terminal selection', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Cashiers cannot change the terminal at POS checkout.', 'stripe-terminal-for-woocommerce' ),
				'description' => __( 'Requires a default terminal.', 'stripe-terminal-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => 'no',
			),
			'wcpos_connection_server' => array(
				'title'       => __( 'POS connections', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Smart readers (the store drives the reader over the network)', 'stripe-terminal-for-woocommerce' ),
				'default'     => in_array( 'server', $connections, true ) ? 'yes' : 'no',
			),
			'wcpos_connection_device' => array(
				'title'       => '',
				'type'        => 'checkbox',
				'label'       => __( 'Bluetooth readers and Tap to Pay (the POS app drives the reader)', 'stripe-terminal-for-woocommerce' ),
				'default'     => in_array( 'device', $connections, true ) ? 'yes' : 'no',
				'description' => __( 'Tick every kind of reader this store allows. Each till pays with the reader it picks in the app.', 'stripe-terminal-for-woocommerce' ),
			),
			'wcpos_location_test' => array(
				'title'       => __( 'Terminal location (testing)', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'select',
				'options'     => $this->fetch_location_options( true ),
				'default'     => '',
				'description' => __( 'Bluetooth readers and Tap to Pay register to this location when the app connects.', 'stripe-terminal-for-woocommerce' ),
			),
			'wcpos_location_live' => array(
				'title'       => __( 'Terminal location (live)', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'select',
				'options'     => $this->fetch_location_options( false ),
				'default'     => '',
				'description' => __( 'Bluetooth readers and Tap to Pay register to this location when the app connects.', 'stripe-terminal-for-woocommerce' ),
			),
			'test_mode' => array(
				'title'       => __( 'Test Mode', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable Test Mode', 'stripe-terminal-for-woocommerce' ),
				'default'     => 'no',
				'description' => $warnings ? '<span style="color: #996b00; background-color: #fcf9e8; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">⚠</span>' . implode( ' ', $warnings ) . '</span>' : '',
			),
			'enable_moto' => array(
				'title'       => __( 'Phone Orders (MOTO)', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable phone order payments via Stripe Terminal', 'stripe-terminal-for-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'Lets you key in card details on the reader for phone and mail orders. In WooCommerce POS 2.0 the Phone Order checkbox is on the checkout\'s Legacy tab: choose Stripe Terminal there and connect an S700, S710 or WisePOS E reader. Requires MOTO to be enabled on your Stripe account; contact Stripe support to request access.', 'stripe-terminal-for-woocommerce' ),
			),
			'enable_reader_keep_warm' => array(
				'title'       => __( 'Reader Keep-Warm (Experimental)', 'stripe-terminal-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Keep the reader connection warm while the POS is in use', 'stripe-terminal-for-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'Sends a periodic ping to the reader so the first payment after the reader has been idle is not slow. Try this if payments regularly take a long time to appear on the reader. Not recommended when multiple registers share one reader.', 'stripe-terminal-for-woocommerce' ),
			),
		);
		// Omit the field on fetch failure so WooCommerce retains its saved value.
		if ( null === $terminal_options ) {
			unset( $this->form_fields['allowed_readers'] );
		}
	}

	/**
	 * Fetch location choices only on this gateway's settings screen.
	 *
	 * @param bool $test_mode Whether to use test-mode credentials and selection.
	 * @return array Location ID => display name choices.
	 */
	private function fetch_location_options( bool $test_mode ): array {
		$options = array( '' => __( 'Select a location', 'stripe-terminal-for-woocommerce' ) );
		$saved   = Settings::get_wcpos_location( $test_mode );
		// Retain the saved choice if Stripe is unavailable during an unrelated settings save.
		if ( '' !== $saved ) {
			$options[ $saved ] = $saved;
		}
		if ( ! is_admin() || wp_doing_ajax() ) {
			return $options;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only settings screen detection.
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
		$api_key = Settings::get_api_key_for_mode( $test_mode ? 'test' : 'live' );
		if ( Settings::GATEWAY_ID !== $section || ! $api_key ) {
			return $options;
		}
		$locations = ( new StripeTerminalService( $api_key ) )->list_all_locations();
		if ( ! is_wp_error( $locations ) ) {
			foreach ( $locations as $location ) {
				$options[ $location['id'] ] = $location['display_name'];
			}
		}
		return $options;
	}

	/**
	 * Fetch reader choices only on this gateway's settings screen.
	 *
	 * @return array|null Reader ID => label choices, or null when unavailable.
	 */
	private function fetch_terminal_options(): ?array {
		if ( false !== $this->terminal_options_cache ) {
			return $this->terminal_options_cache;
		}
		$this->terminal_options_cache = null;
		if ( ! is_admin() || wp_doing_ajax() ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only settings screen detection.
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
		if ( Settings::GATEWAY_ID !== $section || ! Settings::get_api_key() || ! class_exists( '\WCPOS\WooCommercePOSPro\Payments\Server\Abstract_Provider_Adapter' ) ) {
			return null;
		}
		$cache_key = 'stwc_terminal_choices_' . md5( Settings::get_api_key() );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			$this->terminal_options_cache = $cached;
			return $cached;
		}
		$readers = ( new Server\Stripe_Server_Provider() )->list_readers();
		if ( is_wp_error( $readers ) ) {
			return null;
		}
		$options = array();
		foreach ( $readers as $reader ) {
			$options[ $reader['id'] ] = sprintf( '%s (%s)', $reader['label'], $reader['id'] );
		}
		set_transient( $cache_key, $options, 5 * MINUTE_IN_SECONDS );
		$this->terminal_options_cache = $options;
		return $options;
	}

	/**
	 * Stripe Terminal is a POS gateway: it is offered on POS requests and on the order-pay
	 * page a POS user opens, never on the shop checkout. The saved `enabled` option is not
	 * consulted, so a site that once enabled web checkout does not keep it.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( empty( $this->api_key ) ) {
			$secret_key = Settings::get_gateway_settings()['secret_key'] ?? '';
			if ( ! is_string( $secret_key ) || '' === $secret_key || ! Settings::live_mode_refused() ) {
				return false;
			}
		}
		if ( \function_exists( 'wcpos_request' ) && wcpos_request() ) {
			return true;
		}
		return \function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() && current_user_can( 'access_woocommerce_pos' );
	}

	/**
	 * Per-request cache of is_mixed_version_request().
	 *
	 * @var bool|null
	 */
	private static $mixed_version_request = null;

	/**
	 * Whether the version the bootstrap loaded differs from the one on disk.
	 *
	 * @param string $loaded  STWC_VERSION as defined by the running bootstrap.
	 * @param string $on_disk Version header of the main plugin file now on disk.
	 */
	public static function version_mismatch( string $loaded, string $on_disk ): bool {
		return '' !== $loaded && '' !== $on_disk && $loaded !== $on_disk;
	}

	/**
	 * An in-place upgrade ("upload and replace") overwrites the plugin files while
	 * the old bootstrap and classes are already loaded, so this request would mix
	 * old classes with the new Gateway. Detected once and cached for the request.
	 */
	private static function is_mixed_version_request(): bool {
		if ( null === self::$mixed_version_request ) {
			self::$mixed_version_request = false;
			if ( defined( 'STWC_VERSION' ) && defined( 'STWC_PLUGIN_DIR' ) && \function_exists( 'get_file_data' ) ) {
				$on_disk = get_file_data( STWC_PLUGIN_DIR . 'stripe-terminal-for-woocommerce.php', array( 'Version' => 'Version' ) )['Version'] ?? '';

				self::$mixed_version_request = self::version_mismatch( (string) STWC_VERSION, (string) $on_disk );
				if ( self::$mixed_version_request ) {
					Logger::log( sprintf( 'Stripe Terminal Gateway - plugin files were replaced during this request (loaded %s, on disk %s); the gateway is not registered until the next request.', STWC_VERSION, $on_disk ) );
				}
			}
		}

		return self::$mixed_version_request;
	}

	/**
	 * Register the gateway with WooCommerce, except in a request whose plugin
	 * files were replaced mid-request (see is_mixed_version_request()).
	 *
	 * @param array $methods Existing payment methods.
	 *
	 * @return array Updated payment methods.
	 */
	public static function register_gateway( $methods ) {
		if ( self::is_mixed_version_request() ) {
			return $methods;
		}

		$methods[] = __CLASS__;

		return $methods;
	}

	/**
	 * Recover a duplicate POS order-pay submission after Terminal payment completed.
	 *
	 * A second form submission can arrive after the first request marks the order
	 * paid. WooCommerce then skips the gateway and the POS payment template renders
	 * an "already paid" error instead of reaching the order-received page. Redirect
	 * only the matching paid Terminal POST so the normal POS completion message runs.
	 */
	public static function maybe_redirect_paid_order_submission(): void {
		global $wp;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This read-only recovery path authenticates with WooCommerce's order key below.
		$is_pay_submission = isset( $_POST['woocommerce_pay'] );
		if (
			! \function_exists( 'wcpos_request' )
			|| ! wcpos_request()
			|| ! $is_pay_submission
			|| ! isset( $wp->query_vars['order-pay'] )
		) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This read-only recovery path authenticates with WooCommerce's order key below.
		$submitted_payment_method = isset( $_POST['payment_method'] ) && \is_string( $_POST['payment_method'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_method'] ) ) : '';
		if ( self::GATEWAY_ID !== $submitted_payment_method ) {
			return;
		}

		$order = wc_get_order( absint( $wp->query_vars['order-pay'] ) );
		if ( ! $order instanceof WC_Abstract_Order ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key is WooCommerce's authentication mechanism for order-pay requests.
		$provided_key = isset( $_GET['key'] ) && \is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( '' === $provided_key || ! hash_equals( $order->get_order_key(), $provided_key ) ) {
			return;
		}

		if ( self::GATEWAY_ID !== $order->get_payment_method() || ! $order->is_paid() ) {
			return;
		}

		wc_nocache_headers();
		wp_safe_redirect( $order->get_checkout_order_received_url() );
		exit;
	}

	/**
	 * Output the settings in the admin area.
	 */
	public function admin_options(): void {
		parent::admin_options();

		// Add the Stripe Terminal Locations section.
		$locations = $this->fetch_terminal_locations();
		?>
		<table class="form-table">
			<tr valign="top">
					<th scope="row" class="titledesc">
							<label><?php esc_html_e( 'Stripe Terminal Locations', 'stripe-terminal-for-woocommerce' ); ?></label>
					</th>
					<td class="forminp">
							<?php if ( ! empty( $locations ) ) { ?>
									<ul style="list-style-type: disc; margin-left: 20px; margin-top: 0;">
											<?php foreach ( $locations as $location ) { ?>
													<li><?php echo wp_kses_post( $location ); ?></li>
											<?php } ?>
									</ul>
							<?php } else { ?>
									<p><?php esc_html_e( 'No locations found. Please connect your Stripe account first.', 'stripe-terminal-for-woocommerce' ); ?></p>
							<?php } ?>
					</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'WooCommerce POS checkout', 'stripe-terminal-for-woocommerce' ); ?></th>
				<td>
					<?php if ( Server\Registration::pro_supported() ) { ?>
						<code><?php echo esc_html( Server\Stripe_Server_Provider::webhook_url() ); ?></code>
						<?php echo esc_html( Settings::get_pos_webhook_secret() ? __( 'Signing secret stored.', 'stripe-terminal-for-woocommerce' ) : __( 'Signing secret missing; enter a Stripe secret key for the selected mode and save settings to register.', 'stripe-terminal-for-woocommerce' ) ); ?>
					<?php } else { ?>
						<?php esc_html_e( 'Requires WooCommerce POS Pro 2.0.0 or newer.', 'stripe-terminal-for-woocommerce' ); ?>
					<?php } ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Output the descriptions for the gateway settings.
	 *
	 * @param array $data Data for the description.
	 *
	 * @return string
	 */
	public function get_description_html( $data ) {
		// Check if custom_attributes are set.
		if ( isset( $data['custom_attributes'] ) && isset( $data['custom_attributes']['id'] ) ) {
			switch ( $data['custom_attributes']['id'] ) {
				case 'secret_key':
					return '<p class="description">' . $this->check_key_status( 'live' ) . '</p>' . $this->get_key_instructions_html( 'live' );
				case 'test_secret_key':
					return '<p class="description">' . $this->check_key_status( 'test' ) . '</p>' . $this->get_key_instructions_html( 'test' );
				case 'locations':
					return '<p class="description">' . $this->fetch_terminal_locations() . '</p>';
			}
		}

		return parent::get_description_html( $data );
	}

	/**
	 * Generate a masked secret key settings field.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_secret_key_html( $key, $data ) {
		$field_key   = $this->get_field_key( $key );
		$value       = $this->get_option( $key );
		$placeholder = empty( $value ) ? '' : __( '•••••••••••••••• (saved; leave blank to keep)', 'stripe-terminal-for-woocommerce' );
		$data        = wp_parse_args(
			$data,
			array(
				'title'             => '',
				'class'             => '',
				'css'               => '',
				'custom_attributes' => array(),
				'desc_tip'          => false,
				'description'       => '',
			)
		);

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?> <?php echo wp_kses_post( $this->get_tooltip_html( $data ) ); ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text"><span><?php echo wp_kses_post( $data['title'] ); ?></span></legend>
					<input class="input-text regular-input <?php echo esc_attr( $data['class'] ); ?>" type="password" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" style="<?php echo esc_attr( $data['css'] ); ?>" value="" placeholder="<?php echo esc_attr( $placeholder ); ?>" autocomplete="off" <?php echo wp_kses_post( $this->get_custom_attribute_html( $data ) ); ?> />
					<?php echo wp_kses_post( $this->get_description_html( $data ) ); ?>
				</fieldset>
			</td>
		</tr>
		<?php

		return ob_get_clean();
	}

	/**
	 * Preserve saved secret keys when masked fields are left blank.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		foreach ( array( 'secret_key', 'test_secret_key' ) as $key ) {
			$field_key = $this->get_field_key( $key );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce settings save verifies the admin form nonce; the value is sanitized before comparison.
			if ( isset( $_POST[ $field_key ] ) && '' === wc_clean( wp_unslash( $_POST[ $field_key ] ) ) ) {
				$_POST[ $field_key ] = $this->get_option( $key );
			}
		}

		$saved = parent::process_admin_options();
		if ( Server\Registration::pro_supported() ) {
			Server\Pos_Reader_Settings::mirror( Settings::get_gateway_settings() );
		}
		if ( Server\Registration::pro_supported() && Settings::get_api_key() ) {
			Server\Pos_Webhook::ensure( Settings::get_api_key(), Settings::is_test_mode() ? 'test' : 'live' );
			if ( class_exists( '\WCPOS\WooCommercePOSPro\Payments\Server\Reader_Curation' ) ) {
				\WCPOS\WooCommercePOSPro\Payments\Server\Reader_Curation::forget( Settings::GATEWAY_ID );
			}
		}
		return $saved;
	}

	/**
	 * Process the payment.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return array Payment result or void on failure.
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		// Check if the order is already paid.
		if ( $order->is_paid() ) {
			// Return thank-you page URL.
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		if ( $this->uses_pro_panel() || Legacy_Adoption::is_adopted( (string) $order->get_meta( '_stripe_terminal_payment_intent_id' ) ) ) {
			// Pro's panel, or an attempt Pro adopted on upgrade: Pro reads the ledger and answers.
			return wcpos_pro_order_pay_process( $order );
		}

		$refusal = Settings::refuse_live_mode( 'payment' );
		if ( $refusal ) {
			wc_add_notice( __( 'Payment error:', 'stripe-terminal-for-woocommerce' ) . ' ' . $refusal->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

			// Check for Stripe Terminal payment metadata.
		$payment_intent_id = $order->get_meta( '_stripe_terminal_payment_intent_id' );
		$charge_id         = $order->get_meta( '_stripe_terminal_charge_id' );
		$payment_status    = $order->get_meta( '_stripe_terminal_payment_status' );

		if ( $payment_intent_id && $charge_id && 'succeeded' === $payment_status ) {
				// We have successful payment metadata, complete the order.
			$completion = OrderCompletion::complete( $order, $charge_id );
			if ( OrderCompletion::BUSY === $completion ) {
				wc_add_notice( __( 'Payment is processing, please try again.', 'stripe-terminal-for-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}

			if ( OrderCompletion::COMPLETED === $completion ) {
				// Add order note.
				/* translators: 1: Payment intent ID, 2: charge ID. */
				$order_note = __( 'Order processed via Stripe Terminal. Payment Intent: %1$s, Charge: %2$s', 'stripe-terminal-for-woocommerce' );

				$order->add_order_note(
					\sprintf(
						$order_note,
						$payment_intent_id,
						$charge_id
					)
				);
			}

			// Return thank-you page URL.
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		// Only recover from Stripe when this order has evidence of a prior old-panel attempt: a
		// transaction id Free copied from a Pro ledger leg is a partial payment, not one to complete.
		if ( $this->stripe_service && ( $payment_intent_id || $this->has_legacy_charge( $order ) ) ) {
			$status_result = $this->stripe_service->check_payment_status_from_stripe( $order );
			if ( is_wp_error( $status_result ) && 'stwc_payment_busy' === $status_result->get_error_code() ) {
				wc_add_notice( __( 'Payment is processing, please try again.', 'stripe-terminal-for-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}

			if (
				! is_wp_error( $status_result ) &&
				isset(
					$status_result['charge']['id'],
					$status_result['payment_intent']['id']
				) &&
				true === ( $status_result['charge']['paid'] ?? false ) &&
				'succeeded' === ( $status_result['payment_intent']['status'] ?? null )
			) {
				// Found successful payment in Stripe, complete the order.
				$charge_id         = $status_result['charge']['id'];
				$payment_intent_id = $status_result['payment_intent']['id'];

				$completion = OrderCompletion::complete( $order, $charge_id );
				if ( OrderCompletion::BUSY === $completion ) {
					wc_add_notice( __( 'Payment is processing, please try again.', 'stripe-terminal-for-woocommerce' ), 'error' );
					return array( 'result' => 'failure' );
				}

				if ( OrderCompletion::COMPLETED === $completion ) {
					// Add order note.
					/* translators: 1: Payment intent ID, 2: charge ID. */
					$order_note = __( 'Order processed via Stripe Terminal (API check). Payment Intent: %1$s, Charge: %2$s', 'stripe-terminal-for-woocommerce' );

					$order->add_order_note(
						\sprintf(
							$order_note,
							$payment_intent_id,
							$charge_id
						)
					);
				}

				// Return thank-you page URL.
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}
		}

		// No Terminal payment yet: the order-pay form was submitted without the reader
		// completing, so keep the failure notice rather than silently reloading the page.
		wc_add_notice( __( 'Payment error: No successful payment found for this order.', 'stripe-terminal-for-woocommerce' ), 'error' );

		return array(
			'result' => 'failure',
		);
	}

	/**
	 * Process a refund through Stripe.
	 *
	 * @param int        $order_id Order ID.
	 * @param null|float $amount   Refund amount, or null for the remaining amount.
	 * @param string     $reason   Refund reason.
	 *
	 * @return true|\WP_Error True on success, otherwise an error.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new \WP_Error(
				'refund_order_not_found',
				__( 'The order could not be found.', 'stripe-terminal-for-woocommerce' )
			);
		}

		// A leg Pro drove refunds through Pro. When the order also carries an old-panel
		// charge and Pro cannot allocate the amount across its rows (it refuses before
		// moving money), the old path refunds that charge; Stripe caps it at the charge.
		if ( $this->has_counting_row( $order ) ) {
			$result = wcpos_pro_order_pay_refund( $order, $amount, $reason );
			if ( ! is_wp_error( $result ) || 'wcpos_refund_not_allocatable' !== $result->get_error_code() || ! $this->has_legacy_charge( $order ) ) {
				return $result;
			}
		}

		$livemode = $order->get_meta( '_stripe_terminal_livemode' );
		$refusal  = 'no' !== $livemode ? Settings::refuse_live_mode( 'refund' ) : null;
		if ( $refusal ) {
			return $refusal;
		}
		// Refund with the key matching the mode the order was paid in, scoped to
		// this call so the gateway instance keeps its configured-mode service.
		$stripe_service = $this->stripe_service;
		if ( '' !== $livemode ) {
			$order_used_test_mode = 'no' === $livemode;
			if ( $order_used_test_mode !== $this->test_mode ) {
				$api_key        = Settings::get_api_key_for_mode( $order_used_test_mode ? 'test' : 'live' );
				$stripe_service = $api_key ? new StripeTerminalService( $api_key ) : null;
			}
		}
		if ( ! $stripe_service ) {
			return new \WP_Error(
				'refund_service_unavailable',
				__( 'Stripe Terminal is not configured. Please add your Stripe secret key before refunding.', 'stripe-terminal-for-woocommerce' )
			);
		}

		// The transaction id names the charge this order was completed with (the terminal charge
		// meta is overwritten by later attempts), unless Free copied it from a Pro ledger leg: on a
		// mixed order that is the keypad payment, which only Pro can refund.
		$charge_or_intent_id = $order->get_meta( '_transaction_id' );
		if ( $charge_or_intent_id && $this->is_pro_leg_reference( $order, (string) $charge_or_intent_id ) ) {
			$charge_or_intent_id = '';
		}
		if ( ! $charge_or_intent_id ) {
			$charge_or_intent_id = $order->get_meta( '_stripe_terminal_charge_id' );
		}
		if ( ! $charge_or_intent_id ) {
			$charge_or_intent_id = $order->get_meta( '_stripe_intent_id' );
		}
		if ( ! $charge_or_intent_id ) {
			$charge_or_intent_id = $order->get_meta( '_stripe_terminal_payment_intent_id' );
		}
		if ( ! $charge_or_intent_id ) {
			return new \WP_Error(
				'refund_charge_not_found',
				__( 'This order has no Stripe charge on record.', 'stripe-terminal-for-woocommerce' )
			);
		}

		$stripe_amount = null === $amount ? null : Utils\CurrencyConverter::convert_to_stripe_amount( $amount, $order->get_currency() );
		$args          = array(
			'request_options' => array(
				'idempotency_key' => \sprintf(
					'stwc_refund_%d_%s_%d',
					$order_id,
					null === $stripe_amount ? 'full' : $stripe_amount,
					\count( $order->get_refunds() )
				),
			),
		);

		$accepted_reasons = array( 'duplicate', 'fraudulent', 'requested_by_customer' );
		if ( \in_array( $reason, $accepted_reasons, true ) ) {
			$args['reason'] = $reason;
		} elseif ( '' !== $reason ) {
			$args['metadata'] = array(
				'reason' => \function_exists( 'mb_substr' ) ? \mb_substr( $reason, 0, 500 ) : \substr( $reason, 0, 500 ),
			);
		}

		$refund = $stripe_service->refund_payment( $charge_or_intent_id, $stripe_amount, $args );
		if ( is_wp_error( $refund ) ) {
			$error_message = strtolower( $refund->get_error_message() );
			if ( false !== strpos( $error_message, 'interac' ) || false !== strpos( $error_message, 'in-person refund' ) || false !== strpos( $error_message, 'in_person_refund' ) ) {
				return new \WP_Error(
					$refund->get_error_code(),
					__( 'Refunds for Interac payments must be performed at the reader and are not yet supported by this plugin.', 'stripe-terminal-for-woocommerce' ),
					$refund->get_error_data()
				);
			}

			return $refund;
		}

		$order_note = \sprintf(
			/* translators: 1: Refund ID, 2: amount, 3: currency code, 4: refund status. */
			__( 'Stripe refund %1$s: %2$s %3$s (%4$s).', 'stripe-terminal-for-woocommerce' ),
			$refund['id'],
			Utils\CurrencyConverter::convert_from_stripe_amount( $refund['amount'], $order->get_currency() ),
			strtoupper( $order->get_currency() ),
			$refund['status']
		);
		if ( '' !== $reason && ! \in_array( $reason, $accepted_reasons, true ) ) {
			$order_note .= ' ' . \sprintf(
				/* translators: %s: Merchant-provided refund reason. */
				__( 'Reason: %s', 'stripe-terminal-for-woocommerce' ),
				$reason
			);
		}
		$order->add_order_note( $order_note );

		// Pending refunds are normal asynchronous processing (e.g. Stripe holds the
		// refund until the available balance covers it) — only failed/canceled means
		// the money will not move. Erroring on pending would make WooCommerce discard
		// its refund record while Stripe still completes the refund.
		if ( \in_array( $refund['status'], array( 'failed', 'canceled' ), true ) ) {
			return new \WP_Error(
				'refund_not_succeeded',
				\sprintf(
					/* translators: 1: Refund ID, 2: refund status. */
					__( 'Stripe refund %1$s has status "%2$s" and did not complete.', 'stripe-terminal-for-woocommerce' ),
					$refund['id'],
					$refund['status']
				)
			);
		}

		return true;
	}

	/**
	 * Whether the POS order-pay page runs through Pro's shared panel.
	 *
	 * MOTO carve-out (roadmap#95, 2026-10-08): while "Phone Order" is enabled the merchant
	 * keeps Stripe's own panel, because keyed entry has no home in Pro's panel yet. With it
	 * off, the shared panel takes the page and the payment becomes a ledger row.
	 */
	private function uses_pro_panel(): bool {
		return 'yes' !== $this->get_option( 'enable_moto' );
	}

	/**
	 * Whether the order carries a charge the old panel took, which only the old refund
	 * path can return.
	 *
	 * @param WC_Abstract_Order $order Order being refunded.
	 */
	private function has_legacy_charge( WC_Abstract_Order $order ): bool {
		if ( '' !== (string) $order->get_meta( '_stripe_terminal_charge_id' ) ) {
			return true;
		}
		$transaction = (string) $order->get_transaction_id();
		return '' !== $transaction && ! $this->is_pro_leg_reference( $order, $transaction );
	}

	/**
	 * Whether a reference on the order is one of Pro's own legs: Free copies a ledger row's intent
	 * into the transaction id, and that is Pro's leg, not an old-panel charge. Free's own webview
	 * row for an old-panel sale carries that sale's charge, which IS the old-panel charge, so only
	 * server and device legs are consulted.
	 *
	 * @param WC_Abstract_Order $order     Order.
	 * @param string            $reference Intent or charge id.
	 */
	private function is_pro_leg_reference( WC_Abstract_Order $order, string $reference ): bool {
		if ( '' === $reference || ! class_exists( '\WCPOS\WooCommercePOS\Payments\Contract\Ledger' ) ) {
			return false;
		}
		foreach ( \WCPOS\WooCommercePOS\Payments\Contract\Ledger::instance()->read( $order ) as $row ) {
			if ( ! in_array( $row['capture_mode'] ?? '', array( 'server', 'device' ), true ) ) {
				continue;
			}
			$refs = $row['provider_refs'] ?? array();
			if ( in_array( $reference, array( $refs['action'] ?? null, $refs['stripe_payment_intent'] ?? null, $refs['payment_intent'] ?? null, $refs['transaction_id'] ?? null ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether Pro's ledger holds a counting (authorized or captured) server or device row
	 * for this gateway: a leg Pro drove and can refund.
	 *
	 * Free also mints a `webview` row for a sale the old panel completed; Pro cannot refund
	 * that one (it carries no intent reference), so it stays on the old path.
	 *
	 * @param WC_Abstract_Order $order Order being refunded.
	 */
	private function has_counting_row( WC_Abstract_Order $order ): bool {
		if ( ! class_exists( '\WCPOS\WooCommercePOS\Payments\Contract\Ledger' ) ) {
			return false;
		}
		foreach ( \WCPOS\WooCommercePOS\Payments\Contract\Ledger::instance()->read( $order ) as $row ) {
			if ( Settings::GATEWAY_ID === ( $row['method_id'] ?? null ) && in_array( $row['status'] ?? '', \WCPOS\WooCommercePOS\Payments\Contract\Ledger::COUNTING_STATUSES, true ) && in_array( $row['capture_mode'] ?? '', array( 'server', 'device' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Payment fields displayed during checkout or order-pay page.
	 */
	public function payment_fields(): void {
		global $wp;

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
			$description = apply_filters( 'woocommerce_gateway_description', $this->get_option( 'description' ), $this->id );
		if ( $description ) {
			echo '<p>' . wp_kses_post( $description ) . '</p>';
		}

		if ( $this->uses_pro_panel() ) {
			$order = wc_get_order( isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0 );
			if ( $order instanceof \WC_Order ) {
				wcpos_pro_order_pay_panel( $this, $order );
			}
			return;
		}

			// Show loading state initially - readers will be loaded via AJAX.
		echo '<div class="stripe-terminal-loading">';
		echo '<p>' . esc_html__( 'Loading Stripe Terminal...', 'stripe-terminal-for-woocommerce' ) . '</p>';
		echo '</div>';

		// Error container. payment.js writes service and payment errors into the
		// <p> and shows it; without this element a failed reader fetch (bad API
		// key, rejected nonce) left the cashier with an empty panel.
		echo '<div class="stripe-terminal-error" style="display: none;"><p></p></div>';

		// The panel only renders on the order-pay page.
		$order_id = isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0;
		$order    = wc_get_order( $order_id );
		$amount   = $order ? $order->get_total() * 100 : 0; // Convert to cents.

			// Payment interface with reader management (hidden initially, shown after AJAX load).
			echo '<div class="stripe-terminal-payment-section" style="display: none;">';

			// Readers list (hidden by default).
			echo '<div class="stripe-terminal-readers-section" style="display: none;">';
			echo '<h4>' . esc_html__( 'Available Readers', 'stripe-terminal-for-woocommerce' ) . '</h4>';
			echo '<div class="stripe-terminal-readers-list">';
			// Readers will be populated via AJAX.
			echo '</div>';
			echo '</div>';

			// Connected reader info (hidden by default).
		echo '<div class="stripe-terminal-connected-reader" style="display: none;">';
		echo '<div class="stripe-terminal-connected-header">';
		echo '<h4>' . esc_html__( 'Connected Reader', 'stripe-terminal-for-woocommerce' ) . '</h4>';
		echo '<button type="button" class="stripe-terminal-disconnect-button">' . esc_html__( 'Disconnect', 'stripe-terminal-for-woocommerce' ) . '</button>';
		echo '</div>';
		echo '<div class="stripe-terminal-reader-details"></div>';
		echo '</div>';

			// MOTO toggle (visibility controlled by JS based on reader compatibility).
		if ( 'yes' === $this->get_option( 'enable_moto' ) ) {
			echo '<div class="stripe-terminal-moto-toggle" style="display: none;">';
			echo '<label class="stripe-terminal-moto-label">';
			echo '<input type="checkbox" class="stripe-terminal-moto-checkbox" />';
			echo '<span>' . esc_html__( 'Phone Order', 'stripe-terminal-for-woocommerce' ) . '</span>';
			echo '</label>';
			echo '<p class="stripe-terminal-moto-description">';
			echo esc_html__( 'Enable to key in card details for phone/mail orders', 'stripe-terminal-for-woocommerce' );
			echo '</p>';
			echo '</div>';
		}

			// Payment buttons (hidden until reader is connected).
		echo '<div class="stripe-terminal-payment-buttons" style="display: none;">';
		echo '<button type="button" class="stripe-terminal-pay-button" data-order-id="' . esc_attr( $order_id ) . '" data-amount="' . esc_attr( $amount ) . '">';
		echo esc_html__( 'Pay with Terminal', 'stripe-terminal-for-woocommerce' );
		echo '</button>';

		echo '<button type="button" class="stripe-terminal-cancel-button" style="display: none;">';
		echo esc_html__( 'Cancel Payment', 'stripe-terminal-for-woocommerce' );
		echo '</button>';

		echo '<button type="button" class="stripe-terminal-retry-button" data-order-id="' . esc_attr( $order_id ) . '" style="display: none;">';
		echo esc_html__( 'Try Another Card', 'stripe-terminal-for-woocommerce' );
		echo '</button>';

		echo '<button type="button" class="stripe-terminal-simulate-button" data-order-id="' . esc_attr( $order_id ) . '" style="display: none;">';
		echo esc_html__( 'Simulate Payment', 'stripe-terminal-for-woocommerce' );
		echo '</button>';

		echo '<button type="button" class="stripe-terminal-check-status-button" data-order-id="' . esc_attr( $order_id ) . '">';
		echo esc_html__( 'Check Payment Status', 'stripe-terminal-for-woocommerce' );
		echo '</button>';

		echo '</div>';

		echo '</div>'; // Close .stripe-terminal-payment-section.

		// Logging area. Deliberately outside the payment section so it stays
		// reachable when a service error hides that section.
		echo '<div class="stripe-terminal-logging-section">';
		echo '<div class="stripe-terminal-logging-header">';
		echo '<h4>' . esc_html__( 'Logs', 'stripe-terminal-for-woocommerce' ) . '</h4>';
		echo '<div class="stripe-terminal-logging-actions">';
		echo '<button type="button" class="stripe-terminal-toggle-log" data-expanded="false">' . esc_html__( 'Show logs', 'stripe-terminal-for-woocommerce' ) . '</button>';
		echo '<button type="button" class="stripe-terminal-clear-log">' . esc_html__( 'CLEAR', 'stripe-terminal-for-woocommerce' ) . '</button>';
		echo '</div>';
		echo '</div>';
		echo '<div class="stripe-terminal-log-content" style="display: none;">';
		echo '<textarea class="stripe-terminal-log-textarea" readonly placeholder="' . esc_attr__( 'Payment activity will appear here...', 'stripe-terminal-for-woocommerce' ) . '"></textarea>';
		echo '</div>';
		echo '</div>';

		// Fallback message for users without JavaScript enabled.
		echo '<noscript>' . esc_html__( 'Please enable JavaScript to use the Stripe Terminal integration.', 'stripe-terminal-for-woocommerce' ) . '</noscript>';
	}

	/**
	 * Enqueue payment scripts on checkout pages.
	 */
	public function enqueue_payment_scripts(): void {
		// The panel lives on the order-pay page only; Pro's panel enqueues its own script.
		if ( ! is_checkout_pay_page() || $this->uses_pro_panel() ) {
			return;
		}

		global $wp;

			// Enqueue the payment CSS. Built filenames are content-hashed (see
		// Assets) so caches that ignore the ?ver= query string still see a
		// new URL after an update.
		wp_enqueue_style(
			'stripe-terminal-payment',
			Assets::url( 'css/payment.css' ),
			array(),
			STWC_VERSION
		);

			// Enqueue the payment script.
		wp_enqueue_script(
			'stripe-terminal-payment',
			Assets::url( 'js/payment.js' ),
			array( 'jquery' ),
			STWC_VERSION,
			true
		);

		$order_id  = isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0;
		$order     = $order_id ? wc_get_order( $order_id ) : null;
		$order     = $order instanceof WC_Abstract_Order ? $order : null;
		$order_key = $order ? $order->get_order_key() : null;

		$payment_request_token = $this->create_payment_request_token( $order );

			// Localize script data for payment interface.
		wp_localize_script(
			'stripe-terminal-payment',
			'stripeTerminalData',
			array(
				'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
				'nonce'               => $this->create_ajax_nonce( $order ),
				'paymentToken'        => $payment_request_token['token'],
				'paymentTokenExpires' => $payment_request_token['expires'],
				'orderId'  => $order_id,
				'orderKey' => $order_key,
				'enableMoto' => 'yes' === $this->get_option( 'enable_moto' ),
				'strings'  => array(
					'startingPayment'      => __( 'Starting payment...', 'stripe-terminal-for-woocommerce' ),
					'paymentInProgress'    => __( 'Payment in progress...', 'stripe-terminal-for-woocommerce' ),
					'paymentCancelled'     => __( 'Cancellation request sent. Please check the reader.', 'stripe-terminal-for-woocommerce' ),
					'paymentSuccess'       => __( 'Payment successful!', 'stripe-terminal-for-woocommerce' ),
					'paymentFailed'        => __( 'Payment failed:', 'stripe-terminal-for-woocommerce' ),
					'cardDeclined'         => __( 'Card declined', 'stripe-terminal-for-woocommerce' ),
					'tryAnotherCard'       => __( 'Try Another Card', 'stripe-terminal-for-woocommerce' ),
					'networkError'         => __( 'Network error occurred', 'stripe-terminal-for-woocommerce' ),
					'systemNotInitialized' => __( 'Payment system not initialized', 'stripe-terminal-for-woocommerce' ),
					'missingData'          => __( 'Missing order ID or amount', 'stripe-terminal-for-woocommerce' ),
					'payWithTerminal'      => __( 'Pay with Terminal', 'stripe-terminal-for-woocommerce' ),
					'useTerminal'          => __( 'Please use the terminal to complete the payment', 'stripe-terminal-for-woocommerce' ),
					'paymentTimeout'       => __( 'Payment timed out', 'stripe-terminal-for-woocommerce' ),
					'noActivePayment'      => __( 'No active payment to cancel', 'stripe-terminal-for-woocommerce' ),
					'connecting'           => __( 'Connecting...', 'stripe-terminal-for-woocommerce' ),
					'connected'            => __( 'Connected', 'stripe-terminal-for-woocommerce' ),
					'disconnected'         => __( 'Disconnected', 'stripe-terminal-for-woocommerce' ),
					'selectReader'         => __( 'Please select a reader to continue', 'stripe-terminal-for-woocommerce' ),
					'loading'              => __( 'Loading Stripe Terminal...', 'stripe-terminal-for-woocommerce' ),
					'loadingReaders'       => __( 'Loading readers...', 'stripe-terminal-for-woocommerce' ),
					'noReaders'            => __( 'No readers available. Please register a reader in your Stripe Dashboard.', 'stripe-terminal-for-woocommerce' ),
					'serviceError'         => __( 'Stripe Terminal service is not properly configured. Please check your API key settings.', 'stripe-terminal-for-woocommerce' ),
					'readersError'         => __( 'Unable to retrieve available readers. Please try again later.', 'stripe-terminal-for-woocommerce' ),
					'phoneOrder'        => __( 'Phone Order', 'stripe-terminal-for-woocommerce' ),
					'phoneOrderTooltip' => __( 'Enable to key in card details for phone orders', 'stripe-terminal-for-woocommerce' ),
				),
			)
		);
	}


	/**
	 * Create a signed order-scoped payment request token.
	 *
	 * @param WC_Abstract_Order|null $order Order currently being paid.
	 * @return array{token:string,expires:int|null}
	 */
	private function create_payment_request_token( ?WC_Abstract_Order $order = null ): array {
		if ( ! $order ) {
			return array(
				'token'   => '',
				'expires' => null,
			);
		}

		return PaymentRequestToken::create( (int) $order->get_id(), $order->get_order_key() );
	}

	/**
	 * Create the AJAX nonce for the user that will submit the request.
	 *
	 * WooCommerce POS renders order-pay templates after switching the current
	 * WordPress user to the order customer. The subsequent admin-ajax.php request
	 * is submitted by the logged-in POS cashier, so the nonce must be created for
	 * that cashier session or check_ajax_referer() rejects the payment request.
	 *
	 * @param WC_Abstract_Order|null $order Order currently being paid.
	 * @return string
	 */
	private function create_ajax_nonce( ?WC_Abstract_Order $order = null ): string {
		if ( ! \function_exists( 'wcpos_request' ) || ! wcpos_request() ) {
			return wp_create_nonce( 'stripe_terminal_nonce' );
		}

		$pos_user_id = $order ? absint( $order->get_meta( '_pos_user', true ) ) : 0;

		if ( ! $pos_user_id ) {
			return wp_create_nonce( 'stripe_terminal_nonce' );
		}

		$original_user_id = get_current_user_id();

		try {
			wp_set_current_user( $pos_user_id );

			return wp_create_nonce( 'stripe_terminal_nonce' );
		} finally {
			wp_set_current_user( $original_user_id );
		}
	}

	/**
	 * Enforce HTTPS for live mode.
	 */
	public function enforce_https_for_live_mode(): void {
		if ( Settings::live_mode_refused() ) {
			add_action(
				'admin_notices',
				function (): void {
					echo '<div class="notice notice-warning">
					<p><span style="font-weight: bold; margin-right: 5px;">⚠</span>' . esc_html__( 'Stripe Terminal live mode needs an HTTPS site address, so live payments are refused. Change the WordPress Address and Site Address to https:// under Settings > General, then save the Stripe Terminal settings again. Test Mode has not been turned on.', 'stripe-terminal-for-woocommerce' ) . '</p>
				</div>';
				}
			);
		}
	}

	/**
	 * Validate and set the Stripe webhook for the plugin.
	 *
	 * @param string $api_key The Stripe API key to use.
	 * @param string $mode    The mode of the key (live/test).
	 *
	 * @return string Returns success message or an error message.
	 */
	public function validate_and_set_webhook( $api_key, $mode = 'live' ) {
		$webhook_url = rest_url( 'stripe-terminal/v1/webhook' );

		try {
			\Stripe\Stripe::setApiKey( $api_key );
			$webhooks = \Stripe\WebhookEndpoint::all();

			$exists         = false;
			$webhook_secret = null;

			foreach ( $webhooks->data as $webhook ) {
				if ( $webhook->url === $webhook_url ) {
					$exists = true;

					break;
				}
			}

			/*
			 * The webhook secret is only available when creating a new webhook.
			 *
			 * @TODO - add a way to manually update the webhook secret if the webhook already exists.
			 * Or should we just delete the webhook and create a new one?
			 */
			if ( ! $exists ) {
				$new_webhook = \Stripe\WebhookEndpoint::create(
					array(
						'url'            => $webhook_url,
						'enabled_events' => array( 'payment_intent.succeeded', 'payment_intent.payment_failed' ),
					)
				);
				$webhook_secret = $new_webhook->secret ?? null; // Get the secret for the new webhook.

				// Save the secret in the plugin settings.
				if ( $webhook_secret ) {
					$settings                                                                = get_option( 'woocommerce_stripe_terminal_for_woocommerce_settings', array() );
					$settings[ 'test' === $mode ? 'test_webhook_secret' : 'webhook_secret' ] = $webhook_secret;
					update_option( 'woocommerce_stripe_terminal_for_woocommerce_settings', $settings );
				}
			}

			return '<span style="color: #00a32a; background-color: #edfaef; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✓</span>' .
					( $exists
								? __( 'Stripe webhook active.', 'stripe-terminal-for-woocommerce' )
								: \sprintf(
									/* translators: %s: Stripe webhook URL. */
									__( 'Stripe webhook successfully created: %s', 'stripe-terminal-for-woocommerce' ),
									esc_html( $webhook_url )
								)
						) .
						'</span>';
		} catch ( \Exception $e ) {
			return '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
					__( 'Error setting Stripe webhook: ', 'stripe-terminal-for-woocommerce' ) .
					esc_html( $e->getMessage() ) .
					'</span>';
		}
	}

	/**
	 * Get the order received URL for POS.
	 *
	 * @param string            $order_received_url The default order received URL.
	 * @param WC_Abstract_Order $order              The order object.
	 *
	 * @return string The custom order received URL.
	 */
	public function order_received_url( string $order_received_url, WC_Abstract_Order $order ): string {
		global $wp;

		// Check whether this is a POS request.
		if ( ! \function_exists( 'wcpos_request' ) || ! wcpos_request() || ! isset( $wp->query_vars['order-pay'] ) ) {
			return $order_received_url;
		}

		$redirect = add_query_arg(
			array(
				'key' => $order->get_order_key(),
			),
			get_home_url( null, '/wcpos-checkout/order-received/' . $order->get_id() )
		);

		return $redirect;
	}

	/**
	 * Initialize the Stripe Terminal service.
	 */
	private function init_stripe_service(): void {
		if ( empty( $this->api_key ) ) {
			return;
		}

		try {
			$this->stripe_service = new StripeTerminalService( $this->api_key );
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal Gateway - Failed to initialize service: ' . $e->getMessage() );
		}
	}

	/**
	 * Check if the Stripe service is properly initialized and API key is valid.
	 *
	 * @return bool True if service is ready, false otherwise.
	 */
	private function is_service_ready(): bool {
		if ( ! $this->stripe_service ) {
			return false;
		}

			// Test the API key by trying to list locations.
		try {
			$result = $this->stripe_service->list_locations();

			return ! is_wp_error( $result );
		} catch ( Exception $e ) {
			Logger::log( 'Stripe Terminal Gateway - API key validation failed: ' . $e->getMessage() );

			return false;
		}
	}

	/**
	 * Get available readers from Stripe Terminal.
	 *
	 * @return array|false Array of readers or false if error.
	 */
	private function get_available_readers() {
		if ( ! $this->is_service_ready() ) {
			return false;
		}

		$result = $this->stripe_service->get_reader_status();

		if ( is_wp_error( $result ) ) {
			Logger::log( 'Stripe Terminal Gateway - Failed to get readers: ' . $result->get_error_message() );

			return false;
		}

		return $result['data'] ?? array();
	}

	/**
	 * Render a reader card for selection.
	 *
	 * @param array $reader The reader data from Stripe.
	 */
	private function render_reader_card( array $reader ): void {
		$reader_id     = $reader['id'] ?? '';
		$label         = $reader['label'] ?? $reader_id;
		$device_type   = $reader['device_type'] ?? 'unknown';
		$status        = $reader['status'] ?? 'unknown';
		$serial_number = $reader['serial_number'] ?? '';
		$last_seen     = $reader['last_seen_at'] ?? null;

			// Format last seen time.
		$last_seen_text = '';
		if ( $last_seen ) {
			$last_seen_text = \sprintf(
					/* translators: %s: Human readable time. */
				__( 'Last seen: %s', 'stripe-terminal-for-woocommerce' ),
				human_time_diff( $last_seen )
			);
		}

			// Status indicator.
		$status_class = 'offline';
		$status_text  = __( 'Offline', 'stripe-terminal-for-woocommerce' );
		if ( 'online' === $status ) {
			$status_class = 'online';
			$status_text  = __( 'Online', 'stripe-terminal-for-woocommerce' );
		}

		echo '<div class="stripe-terminal-reader-card" data-reader-id="' . esc_attr( $reader_id ) . '">';
		echo '<div class="stripe-terminal-reader-header">';
		echo '<h5 class="stripe-terminal-reader-label">' . esc_html( $label ) . '</h5>';
		echo '<span class="stripe-terminal-reader-status ' . esc_attr( $status_class ) . '">' . esc_html( $status_text ) . '</span>';
		echo '</div>';

		echo '<div class="stripe-terminal-reader-details">';
		echo '<p><strong>' . esc_html__( 'Device:', 'stripe-terminal-for-woocommerce' ) . '</strong> ' . esc_html( $device_type ) . '</p>';
		if ( $serial_number ) {
			echo '<p><strong>' . esc_html__( 'Serial:', 'stripe-terminal-for-woocommerce' ) . '</strong> ' . esc_html( $serial_number ) . '</p>';
		}
		if ( $last_seen_text ) {
			echo '<p><strong>' . esc_html( $last_seen_text ) . '</strong></p>';
		}
		echo '</div>';

		echo '<div class="stripe-terminal-reader-actions">';
		if ( 'online' === $status ) {
			echo '<button type="button" class="stripe-terminal-connect-button" data-reader-id="' . esc_attr( $reader_id ) . '">';
			echo esc_html__( 'Connect', 'stripe-terminal-for-woocommerce' );
			echo '</button>';
		} else {
			echo '<button type="button" class="stripe-terminal-connect-button" disabled>';
			echo esc_html__( 'Offline', 'stripe-terminal-for-woocommerce' );
			echo '</button>';
		}
		echo '</div>';
		echo '</div>';
	}

		/**
		 * Check the configured key status for the requested mode.
		 *
		 * @param mixed $mode Key mode to inspect, typically live or test.
		 * @return string
		 */
	private function check_key_status( $mode = 'live' ) {
		if ( 'live' === $mode && Settings::live_mode_refused() ) {
			return Settings::live_mode_refused_message();
		}
		$api_key = Settings::get_api_key_for_mode( 'live' === $mode ? 'live' : 'test' );

		if ( empty( $api_key ) ) {
			if ( 'test' === $mode ) {
				return __( 'Your Stripe test secret API key.', 'stripe-terminal-for-woocommerce' );
			}

			return __( 'Your Stripe live secret API key.', 'stripe-terminal-for-woocommerce' );
		}

		$validation = $this->validate_api_key_result( $api_key, $mode );
		$status     = $validation['message'];

		if ( ! $validation['valid'] || $validation['restricted'] ) {
			return $status;
		}

		return $status . '<br>' . $this->validate_and_set_webhook( $api_key, $mode );
	}

	/**
	 * Make the same Stripe Terminal call the order-pay page makes first.
	 *
	 * Lists one reader, which is what `get_readers` needs before any payment
	 * can start. Throws AuthenticationException for a revoked or mistyped key
	 * and PermissionException for a key without Terminal reader access.
	 * Overridable so tests can simulate Stripe's response.
	 *
	 * @param string $api_key The restricted Stripe API key to probe.
	 *
	 * @throws \Stripe\Exception\ApiErrorException When Stripe rejects the request.
	 */
	protected function probe_restricted_key( $api_key ): void {
		\Stripe\Stripe::setApiKey( $api_key );
		\Stripe\Terminal\Reader::all( array( 'limit' => 1 ) );
	}

	/**
	 * Step-by-step instructions for obtaining a Stripe API key, shown under each key field.
	 *
	 * Written for non-technical merchants: a direct dashboard link, the simplest
	 * path (the standard secret key), and the exact permissions a restricted
	 * key needs for everything this plugin calls.
	 *
	 * @param string $mode Key mode, live or test.
	 * @return string HTML.
	 */
	private function get_key_instructions_html( string $mode ): string {
		$is_test       = 'test' === $mode;
		$dashboard_url = $is_test ? 'https://dashboard.stripe.com/test/apikeys' : 'https://dashboard.stripe.com/apikeys';
		$prefixes      = $is_test ? 'sk_test_ or rk_test_' : 'sk_live_ or rk_live_';

		$steps = array(
			\sprintf(
				/* translators: 1: Stripe dashboard API keys URL, 2: "test" or "live". */
				__( 'Open the <a href="%1$s" target="_blank" rel="noopener noreferrer">Stripe Dashboard API keys page</a> (%2$s mode) and sign in if asked.', 'stripe-terminal-for-woocommerce' ),
				esc_url( $dashboard_url ),
				$is_test ? __( 'test', 'stripe-terminal-for-woocommerce' ) : __( 'live', 'stripe-terminal-for-woocommerce' )
			),
			__( 'Easiest option: under <strong>Standard keys</strong>, click <strong>Reveal</strong> next to <strong>Secret key</strong> and copy it. This key also lets the plugin set up its Stripe webhook for you.', 'stripe-terminal-for-woocommerce' ),
			__( 'Prefer a restricted key? Click <strong>Create restricted key</strong>, give it a name such as "WooCommerce POS", then set every <strong>Terminal</strong> permission to Write, <strong>PaymentIntents</strong> to Write, <strong>Refunds</strong> to Write, and <strong>Account</strong>, <strong>Charges</strong> and <strong>PaymentMethods</strong> to Read. Click <strong>Create key</strong>. Restricted keys cannot set up the webhook automatically.', 'stripe-terminal-for-woocommerce' ),
			\sprintf(
				/* translators: %s: the key prefixes expected for this mode. */
				__( 'Paste the key (it starts with %s) into the field above and click <strong>Save changes</strong>. Stripe shows a new key only once, so copy it straight away.', 'stripe-terminal-for-woocommerce' ),
				esc_html( $prefixes )
			),
		);

		$html = '<div class="description stwc-key-help" style="margin-top: 8px;"><p><strong>' . esc_html__( 'How to get this key', 'stripe-terminal-for-woocommerce' ) . '</strong></p><ol style="margin: 4px 0 0 20px;">';
		foreach ( $steps as $step ) {
			$html .= '<li>' . $step . '</li>';
		}

		return $html . '</ol></div>';
	}

	/**
	 * Validate the Stripe API key.
	 *
	 * @param string $api_key The Stripe API key to validate.
	 * @param string $mode    The mode of the key (live/test).
	 *
	 * @return string Returns success message, or an error message.
	 */
	private function validate_api_key( $api_key, $mode = 'live' ) {
		$validation = $this->validate_api_key_result( $api_key, $mode );

		return $validation['message'];
	}

	/**
	 * Validate the Stripe API key and expose machine-readable status.
	 *
	 * @param string $api_key The Stripe API key to validate.
	 * @param string $mode    The mode of the key (live/test).
	 *
	 * @return array{valid:bool,restricted:bool,message:string} Validation result.
	 */
	private function validate_api_key_result( $api_key, $mode = 'live' ): array {
		// Check the API key prefix based on the mode.
		$is_test_key = 0 === strpos( $api_key, 'sk_test_' ) || 0 === strpos( $api_key, 'rk_test_' );
		$is_live_key = 0 === strpos( $api_key, 'sk_live_' ) || 0 === strpos( $api_key, 'rk_live_' );

		if ( 'test' === $mode && ! $is_test_key ) {
			return array(
				'valid'      => false,
				'restricted' => false,
				'message'    => '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
				__( 'Invalid test API key. Test keys must start with sk_test_ or rk_test_.', 'stripe-terminal-for-woocommerce' ) .
				'</span>',
			);
		}

		if ( 'live' === $mode && ! $is_live_key ) {
			return array(
				'valid'      => false,
				'restricted' => false,
				'message'    => '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
				__( 'Invalid live API key. Live keys must start with sk_live_ or rk_live_.', 'stripe-terminal-for-woocommerce' ) .
				'</span>',
			);
		}

		if ( 0 === strpos( $api_key, 'rk_' ) ) {
			// A restricted key may lack the Account permission the check below
			// relies on, so probe a Terminal endpoint instead. This is the only
			// place a revoked or mistyped restricted key is reported to the admin.
			try {
				$this->probe_restricted_key( $api_key );
			} catch ( \Stripe\Exception\AuthenticationException $e ) {
				return array(
					'valid'      => false,
					'restricted' => true,
					'message'    => '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
					\sprintf(
						/* translators: %s: error message returned by Stripe. */
						__( 'Stripe rejected this restricted key (%s). It may have been rolled or deleted. Create a new restricted key in the Stripe Dashboard and paste it here.', 'stripe-terminal-for-woocommerce' ),
						esc_html( $e->getMessage() )
					) .
					'</span>',
				);
			} catch ( \Stripe\Exception\PermissionException $e ) {
				return array(
					'valid'      => false,
					'restricted' => true,
					'message'    => '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
					\sprintf(
						/* translators: %s: error message returned by Stripe. */
						__( 'This restricted key cannot list Stripe Terminal readers (%s). Edit the key in the Stripe Dashboard and set every Terminal permission and PaymentIntents to Write.', 'stripe-terminal-for-woocommerce' ),
						esc_html( $e->getMessage() )
					) .
					'</span>',
				);
			} catch ( \Stripe\Exception\ApiErrorException $e ) {
				return array(
					'valid'      => false,
					'restricted' => true,
					'message'    => '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
					$this->handle_stripe_exception( $e, 'admin' ) .
					'</span>',
				);
			}

			return array(
				'valid'      => true,
				'restricted' => true,
				'message'    => '<span style="color: #00a32a; background-color: #edfaef; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✓</span>' .
				__( 'Restricted Stripe API key verified: it can list Terminal readers. Ensure it also has PaymentIntents and Refunds set to Write.', 'stripe-terminal-for-woocommerce' ) .
				'</span>',
			);
		}

		try {
			\Stripe\Stripe::setApiKey( $api_key );

			// Test the API key by fetching account details.
			$account = \Stripe\Account::retrieve();

			if ( 'test' === $mode && ! $account->charges_enabled ) {
				return array(
					'valid'      => false,
					'restricted' => false,
					'message'    => '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
					__( 'Test key provided, but charges are not enabled for the account.', 'stripe-terminal-for-woocommerce' ) .
					'</span>',
				);
			}

			if ( 'live' === $mode && ! $account->charges_enabled ) {
				return array(
					'valid'      => false,
					'restricted' => false,
					'message'    => '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
					__( 'Live key provided, but charges are not enabled for the account.', 'stripe-terminal-for-woocommerce' ) .
					'</span>',
				);
			}

			return array(
				'valid'      => true,
				'restricted' => false,
				'message'    => '<span style="color: #00a32a; background-color: #edfaef; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✓</span>' .
				__( 'Stripe API key is valid.', 'stripe-terminal-for-woocommerce' ) .
				'</span>',
			);
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return array(
				'valid'      => false,
				'restricted' => false,
				'message'    => '<span style="color: #d63638; background-color: #fcf0f1; padding: 5px 10px; border-radius: 3px; display: inline-block;"><span style="font-weight: bold; margin-right: 5px;">✕</span>' .
				$this->handle_stripe_exception( $e, 'admin' ) .
				'</span>',
			);
		}
	}


	/**
	 * Fetch Stripe Terminal locations for the account and check for associated readers.
	 *
	 * @return array List of formatted Terminal locations and reader information or a fallback message.
	 */
	private function fetch_terminal_locations() {
		try {
			if ( empty( $this->api_key ) ) {
				return array(
					__( 'No API key provided. Please enter your Stripe API key and save the settings.', 'stripe-terminal-for-woocommerce' ),
				);
			}

			\Stripe\Stripe::setApiKey( $this->api_key );

				// Fetch locations.
				$locations = \Stripe\Terminal\Location::all();

			if ( empty( $locations->data ) ) {
				return array(
					\sprintf(
						/* translators: %s: Stripe documentation URL for setting up locations. */
						__( 'No Stripe Terminal locations found. Please <a href="%s" target="_blank">set up locations</a> in your Stripe Dashboard.', 'stripe-terminal-for-woocommerce' ),
						'https://docs.stripe.com/terminal/fleet/register-readers'
					),
				);
			}

			// Format location and reader data.
			$location_list = array();
			foreach ( $locations->data as $location ) {
				$readers = \Stripe\Terminal\Reader::all( array( 'location' => $location->id ) );

				$address           = $location->address;
				$formatted_address = \sprintf(
					'%s, %s, %s %s, %s',
					$address['line1'],
					$address['city'],
					$address['state'],
					$address['postal_code'],
					$address['country']
				);

					$readers_info = empty( $readers->data )
						? __( 'No readers associated with this location.', 'stripe-terminal-for-woocommerce' )
						: \sprintf(
							/* translators: %d: Number of readers available for the location. */
							__( '%d reader(s) available.', 'stripe-terminal-for-woocommerce' ),
							\count( $readers->data )
						);

					$location_list[] = \sprintf(
						/* translators: 1: Location display name, 2: location ID, 3: formatted address, 4: readers summary. */
						__( '<strong>%1$s</strong> (ID: %2$s)<br>Address: %3$s<br>%4$s', 'stripe-terminal-for-woocommerce' ),
						esc_html( $location->display_name ),
						esc_html( $location->id ),
						esc_html( $formatted_address ),
						esc_html( $readers_info )
					);
			}

			return $location_list;
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return array( $this->handle_stripe_exception( $e, 'admin' ) ); // Use the trait for error handling.
		}
	}
}
