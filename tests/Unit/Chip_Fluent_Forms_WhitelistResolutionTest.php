<?php
/**
 * Regression tests for payment-method whitelist resolution.
 *
 * A configured DuitNow QR or Shopee Pay group that is unavailable for the
 * current amount used to resolve to an empty whitelist. create_purchase()
 * then removed payment_method_whitelist from the CHIP request, which allowed
 * every payment method the merchant had explicitly excluded.
 *
 * @package CHIPForFluentForms
 */

use PHPUnit\Framework\TestCase;

/**
 * Guards the whitelist resolver against silently widening a configured
 * restriction.
 */
class Chip_Fluent_Forms_WhitelistResolutionTest extends TestCase {

	/**
	 * Saved globals restored after each test.
	 *
	 * @var array
	 */
	private $saved_globals = array();

	/**
	 * Snapshots the globals the resolver reads.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		foreach ( array( 'ff_test_options', 'ff_test_transients', 'ff_test_http_response' ) as $key ) {
			$this->saved_globals[ $key ] = array_key_exists( $key, $GLOBALS ) ? $GLOBALS[ $key ] : null;
		}

		$GLOBALS['ff_test_options']       = array(
			FF_CHIP_FSLUG => array(
				'secret-key'             => 'test-secret',
				'brand-id'               => 'test-brand',
				'form-customize-1'       => false,
				'send-receipt'           => false,
				'due-strict'             => false,
				'due-strict-timing'      => '',
				'refund'                 => false,
				'payment-method-whitelist' => true,
				'payment-method-fpx'     => true,
				'payment-method-fpxb2b1' => false,
				'payment-method-duitnow' => true,
				'payment-method-shopee'  => true,
				'payment-method-crypto'  => false,
				'payment-method-card'    => false,
			),
		);
		$GLOBALS['ff_test_transients']    = array();
		$GLOBALS['ff_test_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'available_payment_methods' => array( 'fpx' ) ) ),
		);
	}

	/**
	 * Restores the snapshotted globals.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( $this->saved_globals as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}

		parent::tearDown();
	}

	/**
	 * Builds a purchase instance with the form ID set.
	 *
	 * @return Chip_Fluent_Forms_Purchase
	 */
	private function purchase_instance() {
		$reflection = new ReflectionClass( Chip_Fluent_Forms_Purchase::class );
		$instance   = $reflection->newInstanceWithoutConstructor();
		$instance->form = (object) array( 'id' => 1 );

		return $instance;
	}

	/**
	 * Invokes resolve_duitnow_methods() with a stubbed /payment_methods/ answer.
	 *
	 * @param array  $whitelist         Configured whitelist.
	 * @param array  $available_methods Methods CHIP reports as available.
	 * @param string $currency          Currency code.
	 * @param int    $amount            Amount in sen.
	 * @return array
	 */
	private function resolve( $whitelist, $available_methods, $currency = 'MYR', $amount = 1000 ) {
		$GLOBALS['ff_test_transients']    = array();
		$GLOBALS['ff_test_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'available_payment_methods' => $available_methods ) ),
		);

		$method = new ReflectionMethod( Chip_Fluent_Forms_Purchase::class, 'resolve_duitnow_methods' );
		$method->setAccessible( true );

		return $method->invoke( $this->purchase_instance(), $whitelist, $currency, $amount );
	}

	/**
	 * An unavailable configured group must not turn the whitelist empty.
	 *
	 * @dataProvider provide_unavailable_groups
	 *
	 * @param array $whitelist Configured whitelist.
	 * @param array $members   Expected expanded members.
	 */
	public function test_unavailable_group_keeps_the_restriction( $whitelist, $members ) {
		$result = $this->resolve( $whitelist, array( 'fpx' ) );

		$this->assertNotEmpty( $result, 'The whitelist must not become empty and be unset by the caller.' );
		foreach ( $members as $member ) {
			$this->assertContains( $member, $result );
		}
	}

	/**
	 * The configured groups and the members they expand to.
	 *
	 * @return array[]
	 */
	public static function provide_unavailable_groups() {
		return array(
			'DuitNow QR unavailable' => array( array( 'duitnow_qr' ), array( 'duitnow_qr', 'dnqr' ) ),
			'Shopee Pay unavailable' => array( array( 'shopee_pay' ), array( 'shopee_pay', 'razer_shopeepay' ) ),
		);
	}

	/**
	 * An available group still resolves to the preferred identifier.
	 */
	public function test_available_group_resolves_to_the_preferred_identifier() {
		$this->assertSame(
			array( 'dnqr' ),
			$this->resolve( array( 'duitnow_qr' ), array( 'duitnow_qr', 'dnqr' ) )
		);

		$this->assertSame(
			array( 'shopee_pay' ),
			$this->resolve( array( 'shopee_pay' ), array( 'shopee_pay', 'razer_shopeepay' ) )
		);
	}

	/**
	 * A non-group whitelist passes through untouched.
	 */
	public function test_non_group_whitelist_is_unchanged() {
		$this->assertSame( array( 'fpx' ), $this->resolve( array( 'fpx' ), array( 'fpx' ) ) );
	}

	/**
	 * No configured methods stays empty so the caller can omit the field.
	 */
	public function test_empty_whitelist_stays_empty() {
		$this->assertSame( array(), $this->resolve( array(), array( 'fpx' ) ) );
	}
}
