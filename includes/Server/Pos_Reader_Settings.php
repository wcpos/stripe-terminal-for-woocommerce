<?php
/**
 * Mirror gateway reader settings into WooCommerce POS on save or upgrade.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal
 */

namespace WCPOS\WooCommercePOS\StripeTerminal\Server;

use WCPOS\WooCommercePOS\StripeTerminal\Settings;

/** Write-only bridge to Free's payment-gateway settings, through Pro's reader-settings writer. */
final class Pos_Reader_Settings {
	/**
	 * Mirror reader settings without changing other gateway settings.
	 *
	 * @param array $settings  Saved gateway settings.
	 * @param bool  $overwrite Whether to replace existing POS values.
	 */
	public static function mirror( array $settings, bool $overwrite = true ): void {
		if ( ! Registration::pro_supported() ) {
			return;
		}
		$default = (string) ( $settings['default_reader'] ?? '' );
		// Pro's writer merges these into Free's gateway settings through its section, which drops
		// empty and non-string reader ids and leaves other gateways and keys alone.
		wcpos_pro_save_reader_settings(
			Settings::GATEWAY_ID,
			array(
				'default_reader'  => $default,
				'allowed_readers' => (array) ( $settings['allowed_readers'] ?? array() ),
				'lock_to_default' => '' !== $default && 'yes' === ( $settings['lock_to_default'] ?? 'no' ),
			),
			$overwrite
		);
	}

	/** Seed missing POS settings once on upgrade, only with Pro present. */
	public static function migrate_once(): void {
		if ( ! Registration::pro_supported() || get_option( 'stwc_pos_reader_settings_version' ) ) {
			return;
		}
		self::mirror( Settings::get_gateway_settings(), false );
		update_option( 'stwc_pos_reader_settings_version', STWC_VERSION, false );
	}
}
