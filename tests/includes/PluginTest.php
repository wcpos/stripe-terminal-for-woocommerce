<?php
/**
 * Tests for the plugin bootstrap, run in a child PHP process so the plugin file can define its constants.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal
 */

namespace WCPOS\WooCommercePOS\StripeTerminal\Tests;

use PHPUnit\Framework\TestCase;

/** The Pro gate in the bootstrap. */
class PluginTest extends TestCase {
	/** The Text Domain header names the domain every string uses, with nothing after it. */
	public function test_text_domain_header_is_the_plugin_slug(): void {
		$header = (string) file_get_contents( dirname( __DIR__, 2 ) . '/stripe-terminal-for-woocommerce.php', false, null, 0, 8192 );
		$this->assertSame( 1, preg_match( '/^[ \t\/*#@]*Text Domain:(.*)$/mi', $header, $match ) );
		$this->assertSame( 'stripe-terminal-for-woocommerce', trim( $match[1] ) );
	}

	/** An unsupported Pro installation must register only an admin notice. */
	public function test_init_registers_nothing_when_pro_requirement_fails(): void {
		$plugin = dirname( __DIR__, 2 ) . '/stripe-terminal-for-woocommerce.php';
		$code = <<<'PHP'
define( 'ABSPATH', '/tmp/wordpress/' );
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://example.test/plugins/stripe-terminal/'; }
function register_activation_hook( $file, $callback ) {}
function wcpos_pro_requires( $version, $file = '' ) { $GLOBALS['required'][] = $version; return false; }
function add_action( $hook, $callback, ...$args ) { $GLOBALS['actions'][] = $hook; $GLOBALS['hooked'][] = array( $hook, $args[0] ?? 10 ); $GLOBALS['callbacks'][ $hook ] = $callback; }
function esc_html( $text ) { return $text; }
function __( $text, $domain = '' ) { return $text; }
function add_filter( $hook, $callback, ...$args ) { $GLOBALS['filters'][] = $hook; }
function get_option( $key, $default = false ) { return $default; }
class WP_Error { public function __construct( ...$args ) {} }
PHP;
		$code .= "\nrequire " . var_export( $plugin, true ) . ';';
		$code .= <<<'PHP'
$hooked = $GLOBALS['hooked'];
$GLOBALS['actions'] = array();
$GLOBALS['filters'] = array();
\WCPOS\WooCommercePOS\StripeTerminal\init();
ob_start();
call_user_func( $GLOBALS['callbacks']['admin_notices'] );
$notice = ob_get_clean();
echo json_encode( array( $GLOBALS['actions'], $GLOBALS['filters'], $hooked, $GLOBALS['required'], $notice ) );
PHP;
		exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ), $output, $exit_code );
		$this->assertSame( 0, $exit_code );
		list( $actions, $filters, $hooked, $required, $notice ) = json_decode( implode( "\n", $output ), true );
		$this->assertSame( array( 'admin_notices' ), $actions );
		$this->assertSame( array(), $filters );
		$this->assertSame( array( '2.0.9' ), $required, 'the gate asks Pro for 2.0.9' );
		$this->assertStringContainsString( 'needs WooCommerce POS Pro 2.0.9 or newer.', $notice, 'the notice names the floor' );
		// Pro defines wcpos_pro_requires() from its own plugins_loaded hook at priority 20; a gate
		// hooked earlier sees no Pro on every site, Pro 2.0 included.
		$priorities = array();
		foreach ( $hooked as $entry ) {
			if ( 'plugins_loaded' === $entry[0] ) {
				$priorities[] = $entry[1];
			}
		}
		$this->assertSame( array( 30, 31 ), $priorities );
	}
}
