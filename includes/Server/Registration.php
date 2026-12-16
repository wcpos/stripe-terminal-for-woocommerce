<?php
/**
 * Registration of the keypad providers on Pro's shared base.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal
 */

namespace WCPOS\WooCommercePOS\StripeTerminal\Server;

use WCPOS\WooCommercePOS\StripeTerminal\Settings;

/** Register the server and device providers with Pro. */
final class Registration {
	/**
	 * First Pro release the extension runs on: the shared payments base and the order-pay panel (2.0.0),
	 * wcpos_pro_complete_order(), wcpos_pro_save_reader_settings() and Free's public Ledger::fresh() (2.0.9).
	 */
	public const REQUIRED_PRO_VERSION = '2.0.9';

	/**
	 * Avoid registering twice in the same request.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/** Check for the optional Pro API and minimum version. */
	public static function pro_supported(): bool {
		return function_exists( 'wcpos_pro_register_server_provider' ) && function_exists( 'wcpos_pro_requires' ) && wcpos_pro_requires( self::REQUIRED_PRO_VERSION );
	}

	/** Register once per request. */
	public static function register(): bool {
		if ( ! self::pro_supported() ) {
			return false;
		}
		if ( ! self::$registered ) {
			wcpos_pro_register_server_provider( Settings::GATEWAY_ID, Stripe_Server_Provider::class );
			Refund_Reask::register();
			if ( function_exists( 'wcpos_pro_register_device_provider' ) ) {
				wcpos_pro_register_device_provider( Settings::GATEWAY_ID, Stripe_Device_Provider::class );
			}
			// Both adapters say what Stripe OFFERS and stay registered whatever the store allows: the server
			// one serves the webhook, the legacy panel and refunds of smart-reader rows, the device one
			// refunds of Bluetooth and Tap to Pay rows. This filter says what the store ALLOWS its tills
			// to pay with.
			add_filter(
				'wcpos_payment_method_capture_modes',
				static function ( array $mode_keys, \WC_Payment_Gateway $gateway ): array {
					if ( Settings::GATEWAY_ID !== $gateway->id ) {
						return $mode_keys;
					}
					$connections = Settings::get_wcpos_connections();
					return array_values(
						array_filter(
							$mode_keys,
							static function ( string $mode_key ) use ( $connections ): bool {
								return in_array( explode( ':', $mode_key, 2 )[0], $connections, true );
							}
						)
					);
				},
				20,
				2
			);
			// MOTO on the reader tile: one reader-scoped checkbox, declared only when the store allows
			// phone orders and Free speaks payments contract 1.4.
			add_filter(
				'wcpos_payment_method_fields',
				static function ( $fields, \WC_Payment_Gateway $gateway ) {
					if ( Settings::GATEWAY_ID !== $gateway->id || ! Stripe_Server_Provider::moto_on_reader_tile() ) {
						return $fields;
					}
					$fields                 = is_array( $fields ) ? $fields : array( 'components' => array() );
					$fields['components'][] = array(
						'component' => 'checkbox',
						'id'        => 'moto',
						'scope'     => 'reader',
						'label'     => __( 'Phone order: key the card in on the reader', 'stripe-terminal-for-woocommerce' ),
						'default'   => false,
					);
					return $fields;
				},
				10,
				2
			);
			self::$registered = true;
		}
		return true;
	}
}
