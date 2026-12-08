<?php
namespace WCPOS\WooCommercePOS\StripeTerminal\Tests\Server;
use Brain\Monkey\Functions;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Registration;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Stripe_Server_Provider;
require_once __DIR__ . '/ServerTestCase.php';
/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RegistrationTest extends ServerTestCase {
	public function test_no_pro_registers_nothing(): void {
		$this->assertFalse( Registration::pro_supported() );
		$this->assertFalse( Registration::register() );
	}

	public function test_old_pro_does_not_register(): void {
		Functions\when( 'wcpos_pro_register_server_provider' )->justReturn( null );
		$calls = array();
		Functions\when( 'wcpos_pro_requires' )->alias(
			function ( $version, $file = '' ) use ( &$calls ) {
				$calls[] = array( $version, $file );
				return false;
			}
		);
		$this->assertFalse( Registration::pro_supported() );
		$this->assertFalse( Registration::register() );
		$this->assertSame( array( array( '2.0.9', '' ), array( '2.0.9', '' ) ), $calls );
	}

	/**
	 * The extension calls wcpos_pro_complete_order(), wcpos_pro_save_reader_settings() and Free's
	 * public Ledger::fresh(), which first ship in Pro 2.0.9: the gate refuses every earlier Pro.
	 * Modelled on Pro's wcpos_pro_requires() (the installed version, suffix dropped, at least the floor).
	 *
	 * @testWith ["2.0.0", false]
	 *           ["2.0.8", false]
	 *           ["2.0.8-beta.1", false]
	 *           ["2.0.9", true]
	 *           ["2.0.9-beta.1", true]
	 *           ["2.0.10", true]
	 *           ["2.1.0", true]
	 */
	public function test_the_gate_refuses_pro_below_2_0_9( string $installed, bool $supported ): void {
		Functions\when( 'wcpos_pro_register_server_provider' )->justReturn( null );
		Functions\when( 'wcpos_pro_requires' )->alias(
			function ( $version ) use ( $installed ) {
				return version_compare( (string) preg_replace( '/[-+].*$/', '', $installed ), $version, '>=' );
			}
		);
		$this->assertSame( '2.0.9', Registration::REQUIRED_PRO_VERSION );
		$this->assertSame( $supported, Registration::pro_supported() );
	}

	public function test_supported_pro_registers_once(): void {
		Functions\when( 'wcpos_pro_requires' )->justReturn( true );
		Functions\expect( 'wcpos_pro_register_server_provider' )->once()->with( 'stripe_terminal_for_woocommerce', Stripe_Server_Provider::class );
		$this->assertTrue( Registration::register() );
		$this->assertTrue( Registration::register() );
	}
}
