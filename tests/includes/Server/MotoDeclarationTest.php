<?php
namespace WCPOS\WooCommercePOS\StripeTerminal\Tests\Server;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WCPOS\WooCommercePOS\StripeTerminal\Settings;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Registration;
use WCPOS\WooCommercePOS\StripeTerminal\Server\Stripe_Server_Provider;
require_once __DIR__ . '/ServerTestCase.php';

/**
 * The reader-scoped `moto` checkbox is declared, and readers marked, only with MOTO on and Free's
 * payments contract 1.4. Tests that need the contract define Free's class in a separate process,
 * so the class stays absent everywhere else.
 */
class MotoDeclarationTest extends ServerTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['enable_moto'] = 'yes';
		$this->reset_registration();
	}

	protected function tearDown(): void {
		$this->reset_registration();
		parent::tearDown();
	}

	private function reset_registration(): void {
		$registered = new \ReflectionProperty( Registration::class, 'registered' );
		if ( PHP_VERSION_ID < 80100 ) { // Needed on 7.4 and 8.0 only; deprecated since 8.5.
			$registered->setAccessible( true );
		}
		$registered->setValue( null, false );
	}

	/**
	 * Stand in for Free's contract class.
	 *
	 * @param string $version Contract version Free speaks.
	 */
	private function contract( string $version ): void {
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- A namespaced class cannot be declared inside a method otherwise.
		eval( 'namespace WCPOS\WooCommercePOS\Payments\Contract; class Descriptor_Builder { public const CONTRACT = ' . var_export( $version, true ) . '; }' );
	}

	private function gateway( string $id ): \WC_Payment_Gateway {
		// Loaded at run time, not at collection, so a fuller test double loaded by another file wins.
		require_once dirname( __DIR__, 2 ) . '/stubs/class-wc-payment-gateway.php';
		$gateway     = new \WC_Payment_Gateway();
		$gateway->id = $id;
		return $gateway;
	}

	/** Register with a supported Pro and return the fields filter's callback. */
	private function fields_filter(): callable {
		Functions\when( 'wcpos_pro_requires' )->justReturn( true );
		Functions\when( 'wcpos_pro_register_server_provider' )->justReturn( null );
		$callback = null;
		Filters\expectAdded( 'wcpos_payment_method_fields' )->once()->with(
			\Mockery::on(
				function ( $filter ) use ( &$callback ) {
					$callback = $filter;
					return is_callable( $filter );
				}
			),
			10,
			2
		);
		$this->assertTrue( Registration::register() );
		$this->assertIsCallable( $callback );
		return $callback;
	}

	private function moto_component(): array {
		return array(
			'component' => 'checkbox',
			'id'        => 'moto',
			'scope'     => 'reader',
			'label'     => 'Phone order: key the card in on the reader',
			'default'   => false,
		);
	}

	private function readers(): array {
		$readers = array();
		foreach ( array( 'stripe_s700', 'stripe_s710', 'bbpos_wisepos_e', 'verifone_P400', 'simulated_wisepos_e' ) as $i => $type ) {
			$readers[] = array(
				'id'          => 'tmr_' . $i,
				'object'      => 'terminal.reader',
				'device_type' => $type,
				'label'       => 'Reader ' . $i,
				'status'      => 'online',
			);
		}
		return $this->provider(
			array(
				$this->ok(
					array(
						'object'   => 'list',
						'url'      => '/v1/terminal/readers',
						'has_more' => false,
						'data'     => $readers,
					)
				),
			)
		)->list_readers();
	}

	public function test_no_fields_declared_without_contract_1_4(): void {
		$this->assertFalse( class_exists( 'WCPOS\WooCommercePOS\Payments\Contract\Descriptor_Builder', false ) );
		$filter = $this->fields_filter();
		$this->assertFalse( Stripe_Server_Provider::moto_on_reader_tile() );
		$this->assertNull( $filter( null, $this->gateway( Settings::GATEWAY_ID ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fields_declared_with_contract_1_4(): void {
		$this->contract( '1.4' );
		$filter = $this->fields_filter();
		$this->assertTrue( Stripe_Server_Provider::moto_on_reader_tile() );
		$this->assertSame( array( 'components' => array( $this->moto_component() ) ), $filter( null, $this->gateway( Settings::GATEWAY_ID ) ) );
		$existing = array(
			'component' => 'text',
			'id'        => 'note',
		);
		$this->assertSame(
			array( 'components' => array( $existing, $this->moto_component() ) ),
			$filter( array( 'components' => array( $existing ) ), $this->gateway( Settings::GATEWAY_ID ) )
		);
		$other = array( 'components' => array( $existing ) );
		$this->assertSame( $other, $filter( $other, $this->gateway( 'other_gateway' ) ) );
		$this->assertNull( $filter( null, $this->gateway( 'other_gateway' ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_fields_declared_with_contract_1_3(): void {
		$this->contract( '1.3' );
		$filter = $this->fields_filter();
		$this->assertFalse( Stripe_Server_Provider::moto_on_reader_tile() );
		$this->assertNull( $filter( null, $this->gateway( Settings::GATEWAY_ID ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_fields_declared_with_moto_disabled(): void {
		$this->contract( '1.4' );
		$this->options['woocommerce_stripe_terminal_for_woocommerce_settings']['enable_moto'] = 'no';
		$filter = $this->fields_filter();
		$this->assertFalse( Stripe_Server_Provider::moto_on_reader_tile() );
		$this->assertNull( $filter( null, $this->gateway( Settings::GATEWAY_ID ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_readers_marked_with_contract_1_4(): void {
		$this->contract( '1.4' );
		$result = $this->readers();
		$this->assertCount( 5, $result );
		foreach ( $result as $i => $reader ) {
			if ( $i < 3 ) {
				$this->assertSame(
					array(
						'id'     => 'tmr_' . $i,
						'label'  => 'Reader ' . $i,
						'status' => 'online',
						'fields' => array( 'moto' ),
					),
					$reader
				);
			} else {
				$this->assertArrayNotHasKey( 'fields', $reader, $reader['id'] );
			}
		}
	}

	public function test_readers_not_marked_without_contract_1_4(): void {
		$result = $this->readers();
		$this->assertCount( 5, $result );
		foreach ( $result as $reader ) {
			$this->assertArrayNotHasKey( 'fields', $reader, $reader['id'] );
		}
	}

	/**
	 * In its own process: Brain Monkey leaves a mocked Pro function defined for later tests.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_fields_filter_without_pro(): void {
		$this->assertFalse( function_exists( 'wcpos_pro_requires' ) );
		$this->assertFalse( Registration::pro_supported() );
		$this->assertFalse( Registration::register() );
		$this->assertFalse( has_filter( 'wcpos_payment_method_fields' ) );
	}
}
