<?php
/**
 * Regression tests for the two purchase-creation defects.
 *
 * 1. `due` was sent as time() when the Timing setting was empty, which CHIP
 *    rejects with HTTP 400 due_not_greater_than_now.
 * 2. Chip_Fluent_Forms_API::call() returns null for every failure shape, but
 *    the call sites read it as an array. array_key_exists() on that null is a
 *    TypeError on PHP 8 - not an Exception - and the plugin has no try/catch
 *    anywhere, so the donor got a fatal error instead of a message.
 *
 * @package CHIPForFluentForms
 */

use PHPUnit\Framework\TestCase;

/**
 * Covers the due-timing resolver and the API-response guard.
 */
class Chip_Fluent_Forms_Purchase_FailureTest extends TestCase {

	/**
	 * The exact bug: an unset timing produced a `due` equal to "now".
	 */
	public function test_due_timestamp_is_null_when_timing_is_empty_string() {
		$this->assertNull(
			Chip_Fluent_Forms_Purchase::resolve_due_timestamp( '' ),
			'An empty timing means "no due limit" and must not produce a timestamp.'
		);
	}

	/**
	 * The key is absent entirely on a per-form config that never saved it.
	 */
	public function test_due_timestamp_is_null_when_timing_is_null() {
		$this->assertNull( Chip_Fluent_Forms_Purchase::resolve_due_timestamp( null ) );
	}

	/**
	 * An explicit zero is the same "disabled" intent as an empty field.
	 */
	public function test_due_timestamp_is_null_when_timing_is_zero() {
		$this->assertNull( Chip_Fluent_Forms_Purchase::resolve_due_timestamp( '0' ) );
		$this->assertNull( Chip_Fluent_Forms_Purchase::resolve_due_timestamp( 0 ) );
	}

	/**
	 * A value WordPress could return for a missing option.
	 */
	public function test_due_timestamp_is_null_when_timing_is_false() {
		$this->assertNull( Chip_Fluent_Forms_Purchase::resolve_due_timestamp( false ) );
	}

	/**
	 * A configured timing must still produce a future timestamp, or the fix
	 * would silently disable the feature it is meant to preserve.
	 */
	public function test_due_timestamp_is_in_the_future_when_timing_configured() {
		$before = time();
		$due    = Chip_Fluent_Forms_Purchase::resolve_due_timestamp( '60' );

		$this->assertIsInt( $due );
		$this->assertSame( $before + 3600, $due );
		$this->assertGreaterThan( time(), $due, 'A configured due must be in the future.' );
	}

	/**
	 * The numeric string the settings form actually submits.
	 */
	public function test_due_timestamp_handles_numeric_string() {
		$this->assertSame( time() + ( 30 * 60 ), Chip_Fluent_Forms_Purchase::resolve_due_timestamp( '30' ) );
	}

	/**
	 * The exact fatal: array_key_exists() on a null API result.
	 *
	 * Without the guard this raises TypeError on PHP 8, which no catch block
	 * in this plugin would ever see.
	 */
	public function test_guard_rejects_a_null_response() {
		$this->assertFalse(
			Chip_Fluent_Forms_Purchase::is_usable_response( null ),
			'A null response is the failure shape call() returns and must be rejected.'
		);
	}

	/**
	 * Guard accepts every success shape and rejects every failure shape.
	 *
	 * @dataProvider provide_responses
	 *
	 * @param mixed $response API result.
	 * @param bool  $expected Whether it is usable.
	 */
	public function test_guard_classifies_responses( $response, $expected ) {
		$this->assertSame( $expected, Chip_Fluent_Forms_Purchase::is_usable_response( $response ) );
	}

	/**
	 * Every shape Chip_Fluent_Forms_API::call() can return.
	 *
	 * @return array[]
	 */
	public static function provide_responses() {
		return array(
			'success payload'      => array( array( 'id' => 'abc', 'status' => 'created' ), true ),
			'empty array'          => array( array(), true ),
			'null (transport err)' => array( null, false ),
			'null (non-2xx)'       => array( null, false ),
			'null (bad json)'      => array( null, false ),
			'null (errors key)'    => array( null, false ),
			'false'                => array( false, false ),
			'string'               => array( 'error', false ),
			'int'                  => array( 500, false ),
		);
	}

	/**
	 * Invokes a private static helper for behaviour assertions.
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function invoke_private_static( $method, ...$args ) {
		$reflection = new ReflectionMethod( Chip_Fluent_Forms_Purchase::class, $method );
		$reflection->setAccessible( true );

		return $reflection->invokeArgs( null, $args );
	}

	/**
	 * Invokes a private instance helper for behaviour assertions.
	 *
	 * @param object $instance Purchase instance.
	 * @param string $method   Method name.
	 * @param array  $args     Arguments.
	 * @return mixed
	 */
	private function invoke_private( $instance, $method, $args = array() ) {
		$reflection = new ReflectionMethod( Chip_Fluent_Forms_Purchase::class, $method );
		$reflection->setAccessible( true );

		return $reflection->invokeArgs( $instance, $args );
	}

	/**
	 * @return Chip_Fluent_Forms_Purchase
	 */
	private function purchase_instance() {
		$reflection = new ReflectionClass( Chip_Fluent_Forms_Purchase::class );

		return $reflection->newInstanceWithoutConstructor();
	}

	/**
	 * Only an explicit failure status may move a transaction to failed.
	 */
	public function test_only_explicit_failure_statuses_are_failed() {
		foreach ( array( 'failed', 'expired', 'cancelled' ) as $status ) {
			$this->assertTrue( $this->invoke_private_static( 'is_failed_status', $status ) );
		}

		foreach ( array( null, '', 'pending', 'paid', 'refunded', 'success' ) as $status ) {
			$this->assertFalse(
				$this->invoke_private_static( 'is_failed_status', $status ),
				'A missing or non-failure CHIP status must not downgrade a transaction.'
			);
		}
	}

	/**
	 * Paid and refunded transactions must never be downgraded to failed.
	 */
	public function test_paid_and_refunded_statuses_are_protected() {
		$this->assertTrue( $this->invoke_private_static( 'is_paid_or_refunded_status', 'paid' ) );
		$this->assertTrue( $this->invoke_private_static( 'is_paid_or_refunded_status', 'refunded' ) );
		$this->assertFalse( $this->invoke_private_static( 'is_paid_or_refunded_status', 'pending' ) );
		$this->assertFalse( $this->invoke_private_static( 'is_paid_or_refunded_status', 'failed' ) );
	}

	/**
	 * The webhook body cap applies to declared and actual body sizes.
	 */
	public function test_webhook_body_size_limit_applies_to_both_paths() {
		$this->assertFalse( $this->invoke_private_static( 'is_webhook_body_too_large', 65536, 0 ) );
		$this->assertFalse( $this->invoke_private_static( 'is_webhook_body_too_large', 0, 65536 ) );
		$this->assertTrue( $this->invoke_private_static( 'is_webhook_body_too_large', 65537, 0 ) );
		$this->assertTrue( $this->invoke_private_static( 'is_webhook_body_too_large', 0, 65537 ) );
	}

	/**
	 * Rate limiting blocks after the configured count in one fixed window.
	 */
	public function test_rate_limit_blocks_after_the_limit() {
		$old_ext                             = $GLOBALS['ff_test_ext_object_cache'] ?? null;
		$GLOBALS['ff_test_ext_object_cache'] = true;
		$GLOBALS['ff_test_object_cache']     = array();
		$instance                            = $this->purchase_instance();

		$this->assertTrue( $this->invoke_private( $instance, 'consume_rate_limit', array( 'test-bucket', 3 ) ) );
		$this->assertTrue( $this->invoke_private( $instance, 'consume_rate_limit', array( 'test-bucket', 3 ) ) );
		$this->assertTrue( $this->invoke_private( $instance, 'consume_rate_limit', array( 'test-bucket', 3 ) ) );
		$this->assertFalse( $this->invoke_private( $instance, 'consume_rate_limit', array( 'test-bucket', 3 ) ) );
		$this->assertTrue( $this->invoke_private( $instance, 'consume_rate_limit', array( 'other-bucket', 3 ) ) );

		if ( null === $old_ext ) {
			unset( $GLOBALS['ff_test_ext_object_cache'] );
		} else {
			$GLOBALS['ff_test_ext_object_cache'] = $old_ext;
		}
	}

	/**
	 * The options-table fallback increments atomically and resets on expiry.
	 */
	public function test_rate_limit_db_fallback_tracks_count_and_expiry() {
		$old_wpdb         = $GLOBALS['wpdb'] ?? null;
		$old_ext          = $GLOBALS['ff_test_ext_object_cache'] ?? null;
		$GLOBALS['wpdb']  = new FF_Chip_Test_Wpdb();
		$instance         = $this->purchase_instance();

		$GLOBALS['ff_test_ext_object_cache'] = false;
		$this->assertTrue( $this->invoke_private( $instance, 'consume_rate_limit', array( 'db-bucket', 2 ) ) );
		$this->assertTrue( $this->invoke_private( $instance, 'consume_rate_limit', array( 'db-bucket', 2 ) ) );
		$this->assertFalse( $this->invoke_private( $instance, 'consume_rate_limit', array( 'db-bucket', 2 ) ) );
		$this->assertTrue( $this->invoke_private( $instance, 'consume_rate_limit', array( 'db-other', 2 ) ) );

		$row_name = array_key_first( $GLOBALS['wpdb']->options_rows );
		$this->assertStringContainsString( 'LAST_INSERT_ID', implode( ' ', $GLOBALS['wpdb']->queries ) );
		$before = explode( ':', $GLOBALS['wpdb']->options_rows[ $row_name ] );
		$this->invoke_private( $instance, 'consume_rate_limit', array( 'db-bucket', 2 ) );
		$after = explode( ':', $GLOBALS['wpdb']->options_rows[ $row_name ] );
		$this->assertSame( $before[0], $after[0], 'The DB fallback must keep the fixed window expiry instead of sliding it.' );

		$GLOBALS['wpdb']->options_rows[ $row_name ] = ( time() - 10 ) . ':99';
		$this->assertTrue( $this->invoke_private( $instance, 'consume_rate_limit', array( 'db-bucket', 2 ) ) );

		$GLOBALS['wpdb'] = $old_wpdb;
		if ( null === $old_ext ) {
			unset( $GLOBALS['ff_test_ext_object_cache'] );
		} else {
			$GLOBALS['ff_test_ext_object_cache'] = $old_ext;
		}
	}

	/**
	 * Private/proxy addresses are not used as per-IP rate-limit keys.
	 */
	public function test_client_ip_skips_private_and_accepts_public() {
		$old_remote = $_SERVER['REMOTE_ADDR'] ?? null;
		$old_xff    = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
		$old_cf     = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null;

		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
		$this->assertSame( '8.8.8.8', $this->invoke_private( $this->purchase_instance(), 'get_client_ip' ) );

		$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
		$this->assertSame( '', $this->invoke_private( $this->purchase_instance(), 'get_client_ip' ) );

		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$this->assertSame( '', $this->invoke_private( $this->purchase_instance(), 'get_client_ip' ) );

		$_SERVER['REMOTE_ADDR']          = '10.0.0.5';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.5, 8.8.4.4';
		$this->assertSame( '', $this->invoke_private( $this->purchase_instance(), 'get_client_ip' ) );

		$GLOBALS['ff_test_filters']['ff_chip_trusted_proxy_ips'] = static function () {
			return array( '10.0.0.0/8' );
		};
		$this->assertSame( '8.8.4.4', $this->invoke_private( $this->purchase_instance(), 'get_client_ip' ) );
		unset( $GLOBALS['ff_test_filters']['ff_chip_trusted_proxy_ips'] );

		$_SERVER['REMOTE_ADDR']          = '173.245.48.1';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '9.9.9.9';
		$this->assertSame( '9.9.9.9', $this->invoke_private( $this->purchase_instance(), 'get_client_ip' ) );

		if ( null === $old_remote ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $old_remote;
		}
		if ( null === $old_xff ) {
			unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		} else {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $old_xff;
		}
		if ( null === $old_cf ) {
			unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		} else {
			$_SERVER['HTTP_CF_CONNECTING_IP'] = $old_cf;
		}
	}

	/**
	 * Unknown client IPs still hit the higher site-wide fallback bucket.
	 */
	public function test_allow_public_request_uses_global_fallback_for_unknown_ip() {
		$old                                = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null;
		$old_ext                            = $GLOBALS['ff_test_ext_object_cache'] ?? null;
		$GLOBALS['ff_test_ext_object_cache'] = true;
		$GLOBALS['ff_test_object_cache']     = array();
		$instance                           = $this->purchase_instance();

		$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
		for ( $i = 0; $i < 300; $i++ ) {
			$this->assertTrue( $this->invoke_private( $instance, 'allow_public_request', array( 'return', 1 ) ) );
		}
		$this->assertFalse( $this->invoke_private( $instance, 'allow_public_request', array( 'return', 1 ) ) );

		$_SERVER['REMOTE_ADDR']          = '8.8.8.8';
		$GLOBALS['ff_test_object_cache'] = array();
		$this->assertTrue( $this->invoke_private( $instance, 'allow_public_request', array( 'return', 1 ) ) );
		$this->assertFalse( $this->invoke_private( $instance, 'allow_public_request', array( 'return', 1 ) ) );

		if ( null === $old ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $old;
		}
		if ( null === $old_ext ) {
			unset( $GLOBALS['ff_test_ext_object_cache'] );
		} else {
			$GLOBALS['ff_test_ext_object_cache'] = $old_ext;
		}
	}

	/**
	 * Named locks require the MySQL "1" result and are released with the key.
	 */
	public function test_payment_lock_checks_result_and_releases() {
		$old_wpdb          = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = new FF_Chip_Test_Wpdb();
		$instance          = $this->purchase_instance();

		$GLOBALS['wpdb']->next_return = '1';
		$this->assertTrue( $this->invoke_private( $instance, 'acquire_payment_lock', array( 7 ) ) );
		$this->assertStringContainsString( 'GET_LOCK', implode( ' ', $GLOBALS['wpdb']->queries ) );

		$GLOBALS['wpdb']->next_return = '0';
		$this->assertFalse( $this->invoke_private( $instance, 'acquire_payment_lock', array( 7 ) ) );

		$GLOBALS['wpdb']->next_return = null;
		$this->assertFalse( $this->invoke_private( $instance, 'acquire_payment_lock', array( 7 ) ) );

		$GLOBALS['wpdb']->queries = array();
		$this->invoke_private( $instance, 'release_payment_lock', array( 7 ) );
		$this->assertStringContainsString( 'RELEASE_LOCK', implode( ' ', $GLOBALS['wpdb']->queries ) );
		$this->assertStringContainsString( 'ff_chip_payment_7', implode( ' ', $GLOBALS['wpdb']->queries ) );

		$GLOBALS['wpdb'] = $old_wpdb;
	}

	/**
	 * A callback that cannot acquire the lock returns 503 so CHIP retries.
	 */
	public function test_success_callback_returns_503_when_lock_is_not_acquired() {
		$old = array(
			'status'       => $GLOBALS['ff_test_status'] ?? null,
			'wpdb'         => $GLOBALS['wpdb'] ?? null,
			'submission'   => $GLOBALS['ff_test_submission'] ?? null,
			'meta'         => $GLOBALS['ff_test_meta'] ?? null,
			'transactions' => $GLOBALS['ff_test_transactions'] ?? null,
			'options'      => $GLOBALS['ff_test_options'] ?? null,
			'http'         => $GLOBALS['ff_test_http_response'] ?? null,
		);

		$GLOBALS['ff_test_status']         = array();
		$GLOBALS['wpdb']                   = new FF_Chip_Test_Wpdb();
		$GLOBALS['wpdb']->next_return      = '0';
		$GLOBALS['ff_test_submission']     = (object) array(
			'id'      => 7,
			'form_id' => 1,
		);
		$GLOBALS['ff_test_meta']           = array( '_chip_purchase_id' => 'pay_123' );
		$transaction                       = (object) array(
			'id'            => 1,
			'submission_id' => 7,
			'status'        => 'pending',
			'charge_id'     => 'pay_123',
		);
		$GLOBALS['ff_test_transactions']   = array(
			'submission_id' => array( 7 => $transaction ),
			'charge_id'     => array( 'pay_123' => $transaction ),
		);
		$GLOBALS['ff_test_options']        = array(
			'fluent_form_chip' => array(
				'secret-key'        => 'sk_test',
				'brand-id'          => 'br_test',
				'due-strict-timing' => '',
			),
		);
		$GLOBALS['ff_test_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'status' => 'paid', 'id' => 'pay_123' ) ),
		);

		$this->invoke_private( $this->purchase_instance(), 'success_callback', array( 7 ) );

		$this->assertSame( array( 503 ), array_values( array_unique( $GLOBALS['ff_test_status'] ) ) );

		foreach ( $old as $key => $value ) {
			$global = 'ff_test_' . $key;
			if ( 'wpdb' === $key ) {
				$global = 'wpdb';
			} elseif ( 'http' === $key ) {
				$global = 'ff_test_http_response';
			}

			if ( null === $value ) {
				unset( $GLOBALS[ $global ] );
			} else {
				$GLOBALS[ $global ] = $value;
			}
		}
	}

	/**
	 * A redirect that cannot acquire the lock still shows the stored result view.
	 */
	public function test_redirect_shows_result_view_when_lock_is_not_acquired() {
		$old = array(
			'status'       => $GLOBALS['ff_test_status'] ?? null,
			'wpdb'         => $GLOBALS['wpdb'] ?? null,
			'submission'   => $GLOBALS['ff_test_submission'] ?? null,
			'meta'         => $GLOBALS['ff_test_meta'] ?? null,
			'transactions' => $GLOBALS['ff_test_transactions'] ?? null,
			'options'      => $GLOBALS['ff_test_options'] ?? null,
			'http'         => $GLOBALS['ff_test_http_response'] ?? null,
			'view'         => $GLOBALS['ff_test_payment_view'] ?? null,
			'remote'       => $_SERVER['REMOTE_ADDR'] ?? null,
			'ext'          => $GLOBALS['ff_test_ext_object_cache'] ?? null,
		);

		$GLOBALS['ff_test_status']           = array();
		$GLOBALS['ff_test_payment_view']     = array();
		$GLOBALS['wpdb']                     = new FF_Chip_Test_Wpdb();
		$GLOBALS['wpdb']->next_return        = '0';
		$GLOBALS['ff_test_submission']       = (object) array(
			'id'      => 7,
			'form_id' => 1,
		);
		$GLOBALS['ff_test_meta']             = array( '_chip_purchase_id' => 'pay_123' );
		$transaction                         = (object) array(
			'id'            => 1,
			'submission_id' => 7,
			'status'        => 'paid',
			'charge_id'     => 'pay_123',
		);
		$GLOBALS['ff_test_transactions']     = array(
			'submission_id' => array( 7 => $transaction ),
			'transaction_hash' => array( 'hash_123' => $transaction ),
			'charge_id'     => array( 'pay_123' => $transaction ),
		);
		$GLOBALS['ff_test_options']          = array(
			'fluent_form_chip' => array(
				'secret-key'        => 'sk_test',
				'brand-id'          => 'br_test',
				'due-strict-timing' => '',
			),
		);
		$GLOBALS['ff_test_http_response']    = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'status' => 'paid', 'id' => 'pay_123' ) ),
		);
		$GLOBALS['ff_test_ext_object_cache'] = true;
		$GLOBALS['ff_test_object_cache']     = array();
		$_SERVER['REMOTE_ADDR']              = '8.8.8.8';

		$this->invoke_private(
			$this->purchase_instance(),
			'redirect',
			array(
				array(
					'payment_method'     => 'chip',
					'fluentform_payment' => 7,
					'transaction_hash'   => 'hash_123',
				),
			)
		);

		$this->assertNotEmpty( $GLOBALS['ff_test_payment_view'], 'The payer must still see the stored result view.' );

		foreach ( $old as $key => $value ) {
			$global = 'ff_test_' . $key;
			if ( 'wpdb' === $key ) {
				$global = 'wpdb';
			} elseif ( 'http' === $key ) {
				$global = 'ff_test_http_response';
			} elseif ( 'remote' === $key ) {
				$global = null;
			} elseif ( 'ext' === $key ) {
				$global = 'ff_test_ext_object_cache';
			} elseif ( 'view' === $key ) {
				$global = 'ff_test_payment_view';
			}

			if ( 'remote' === $key ) {
				if ( null === $value ) {
					unset( $_SERVER['REMOTE_ADDR'] );
				} else {
					$_SERVER['REMOTE_ADDR'] = $value;
				}
			} elseif ( null === $value ) {
				unset( $GLOBALS[ $global ] );
			} else {
				$GLOBALS[ $global ] = $value;
			}
		}
	}

	/**
	 * An oversized declared refund body returns 413.
	 */
	public function test_refund_callback_returns_413_for_oversized_content_length() {
		$old_status = $GLOBALS['ff_test_status'] ?? null;
		$old_length = $_SERVER['CONTENT_LENGTH'] ?? null;

		$GLOBALS['ff_test_status'] = array();
		$_SERVER['CONTENT_LENGTH']  = '65537';

		$this->invoke_private( $this->purchase_instance(), 'refund_callback' );

		$this->assertSame( array( 413 ), $GLOBALS['ff_test_status'] );

		if ( null === $old_status ) {
			unset( $GLOBALS['ff_test_status'] );
		} else {
			$GLOBALS['ff_test_status'] = $old_status;
		}
		if ( null === $old_length ) {
			unset( $_SERVER['CONTENT_LENGTH'] );
		} else {
			$_SERVER['CONTENT_LENGTH'] = $old_length;
		}
	}

	/**
	 * Canonical-equivalent IPv6 trusted proxy entries match.
	 */
	public function test_trusted_proxy_ipv6_matches_canonical_form() {
		$old_remote = $_SERVER['REMOTE_ADDR'] ?? null;
		$old_xff    = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;

		$_SERVER['REMOTE_ADDR']          = '::1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '8.8.4.4';
		$GLOBALS['ff_test_filters']['ff_chip_trusted_proxy_ips'] = static function () {
			return array( '0:0:0:0:0:0:0:1' );
		};

		$this->assertSame( '8.8.4.4', $this->invoke_private( $this->purchase_instance(), 'get_client_ip' ) );

		unset( $GLOBALS['ff_test_filters']['ff_chip_trusted_proxy_ips'] );
		if ( null === $old_remote ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $old_remote;
		}
		if ( null === $old_xff ) {
			unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		} else {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $old_xff;
		}
	}

	/**
	 * An oversized read webhook body returns 413 (chunked-transfer case).
	 */
	public function test_refund_callback_returns_413_for_oversized_read_body() {
		$old_status = $GLOBALS['ff_test_status'] ?? null;
		$old_length = $_SERVER['CONTENT_LENGTH'] ?? null;

		$GLOBALS['ff_test_status'] = array();
		unset( $_SERVER['CONTENT_LENGTH'] );

		$purchase       = new FF_Chip_Test_Refund_Purchase();
		$purchase->body = str_repeat( 'x', 65537 );

		$this->invoke_private( $purchase, 'refund_callback' );

		$this->assertSame( array( 413 ), $GLOBALS['ff_test_status'] );

		if ( null === $old_status ) {
			unset( $GLOBALS['ff_test_status'] );
		} else {
			$GLOBALS['ff_test_status'] = $old_status;
		}
		if ( null === $old_length ) {
			unset( $_SERVER['CONTENT_LENGTH'] );
		} else {
			$_SERVER['CONTENT_LENGTH'] = $old_length;
		}
	}

	/**
	 * A refund webhook that cannot acquire the lock returns 503 for retry.
	 */
	public function test_refund_callback_returns_503_when_lock_is_not_acquired() {
		$old = array(
			'status'       => $GLOBALS['ff_test_status'] ?? null,
			'wpdb'         => $GLOBALS['wpdb'] ?? null,
			'transactions' => $GLOBALS['ff_test_transactions'] ?? null,
			'options'      => $GLOBALS['ff_test_options'] ?? null,
			'length'       => $_SERVER['CONTENT_LENGTH'] ?? null,
			'signature'    => $_SERVER['HTTP_X_SIGNATURE'] ?? null,
		);

		$key = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		$this->assertNotFalse( $key, 'OpenSSL key generation must be available.' );
		openssl_pkey_export( $key, $private_key );
		$details    = openssl_pkey_get_details( $key );
		$public_key = $details['key'];

		$payload = wp_json_encode(
			array(
				'event_type' => 'payment.refunded',
				'related_to' => array( 'id' => 'pay_123' ),
				'status'     => 'success',
				'payment'    => array(
					'payment_type' => 'refund',
					'amount'       => 1000,
				),
				'id'         => 'ref_123',
			)
		);
		openssl_sign( $payload, $signature, $private_key, OPENSSL_ALGO_SHA256 );

		$GLOBALS['ff_test_status']       = array();
		$GLOBALS['wpdb']                 = new FF_Chip_Test_Wpdb();
		$GLOBALS['wpdb']->next_return    = '0';
		$transaction                     = (object) array(
			'id'            => 1,
			'form_id'       => 1,
			'submission_id' => 7,
			'status'        => 'paid',
			'charge_id'     => 'pay_123',
		);
		$GLOBALS['ff_test_transactions'] = array(
			'charge_id'     => array( 'pay_123' => $transaction ),
			'submission_id' => array( 7 => $transaction ),
		);
		$GLOBALS['ff_test_options']      = array(
			'fluent_form_chip'             => array( 'form-customize-1' => false ),
			'fluent_form_chip_public_key'  => array( 'public-key' => $public_key ),
		);
		$_SERVER['CONTENT_LENGTH']      = '0';
		$_SERVER['HTTP_X_SIGNATURE']    = base64_encode( $signature );

		$purchase       = new FF_Chip_Test_Refund_Purchase();
		$purchase->body = $payload;

		$this->invoke_private( $purchase, 'refund_callback' );

		$this->assertSame( array( 503 ), $GLOBALS['ff_test_status'] );

		foreach ( $old as $key_name => $value ) {
			if ( 'length' === $key_name ) {
				if ( null === $value ) {
					unset( $_SERVER['CONTENT_LENGTH'] );
				} else {
					$_SERVER['CONTENT_LENGTH'] = $value;
				}
			} elseif ( 'signature' === $key_name ) {
				if ( null === $value ) {
					unset( $_SERVER['HTTP_X_SIGNATURE'] );
				} else {
					$_SERVER['HTTP_X_SIGNATURE'] = $value;
				}
			} else {
				$global = 'wpdb' === $key_name ? 'wpdb' : 'ff_test_' . $key_name;
				if ( null === $value ) {
					unset( $GLOBALS[ $global ] );
				} else {
					$GLOBALS[ $global ] = $value;
				}
			}
		}
	}

	/**
	 * The plugin registers its hooks even though it is loaded by the bootstrap.
	 */
	public function test_hooks_are_registered_on_load() {
		$hooks = array_column( $GLOBALS['ff_test_actions'] ?? array(), 0 );

		$this->assertContains( 'fluentform/process_payment_chip', $hooks );
		$this->assertContains( 'fluentform/payment_frameless_chip', $hooks );
		$this->assertContains( 'fluentform/ipn_endpoint_chip', $hooks );
	}
}

/**
 * Minimal wpdb double for named-lock tests.
 */
class FF_Chip_Test_Wpdb {

	/**
	 * Options table name.
	 *
	 * @var string
	 */
	public $options = 'wp_options';

	/**
	 * Simulated options-table rows.
	 *
	 * @var array
	 */
	public $options_rows = array();

	/**
	 * Last prepared query and arguments.
	 *
	 * @var array
	 */
	public $prepared = array();

	/**
	 * Last connection-local LAST_INSERT_ID() value.
	 *
	 * @var int
	 */
	public $last_insert_id = 0;

	/**
	 * Result returned by get_var().
	 *
	 * @var string|null
	 */
	public $next_return = '1';

	/**
	 * Queries passed to get_var().
	 *
	 * @var array
	 */
	public $queries = array();

	/**
	 * Formats a prepared query and records it.
	 *
	 * @param string $query Query template.
	 * @param mixed  ...$args Arguments.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		$this->prepared  = array( $query, $args );
		$this->queries[] = $query . ' ' . implode( ' ', $args );

		return $query;
	}

	/**
	 * Records the query and returns the configured result.
	 *
	 * @param string $query Query.
	 * @return string|null
	 */
	public function get_var( $query ) {
		$this->queries[] = $query;

		if ( false !== strpos( $query, 'LAST_INSERT_ID' ) ) {
			return $this->last_insert_id;
		}

		return $this->next_return;
	}

	/**
	 * Simulates the atomic INSERT ... ON DUPLICATE KEY UPDATE counter.
	 *
	 * @param string $query Prepared query.
	 * @return int
	 */
	public function query( $query ) {
		$prepared = $this->prepared;

		if ( ! empty( $prepared ) && false !== strpos( $prepared[0], 'INSERT INTO' ) ) {
			$args   = $prepared[1];
			$name   = $args[0] ?? '';
			$insert = ( $args[1] ?? '' ) . ':1';
			$now    = (int) ( $args[2] ?? 0 );

			if ( ! isset( $this->options_rows[ $name ] ) ) {
				$this->options_rows[ $name ] = $insert;
				$this->last_insert_id        = 1;
			} else {
				$parts  = explode( ':', $this->options_rows[ $name ] );
				$expiry = (int) ( $parts[0] ?? 0 );
				$count  = (int) ( $parts[1] ?? 0 );

				if ( $expiry <= $now ) {
					$this->options_rows[ $name ] = $insert;
					$this->last_insert_id        = 1;
				} else {
					$this->options_rows[ $name ] = $expiry . ':' . ( $count + 1 );
					$this->last_insert_id        = $count + 1;
				}
			}
		}

		return 1;
	}
}

/**
 * Purchase double whose webhook body can be supplied by the test.
 */
class FF_Chip_Test_Refund_Purchase extends Chip_Fluent_Forms_Purchase {

	/**
	 * Body returned by read_webhook_input().
	 *
	 * @var string
	 */
	public $body = '';

	/**
	 * Returns the test body instead of php://input.
	 *
	 * @return string
	 */
	protected function read_webhook_input() {
		return $this->body;
	}
}
