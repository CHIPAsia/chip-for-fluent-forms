<?php
/**
 * PHPUnit bootstrap for CHIP for Fluent Forms.
 *
 * Fluent Forms Pro is a paid dependency and is not installed in CI, so this
 * bootstrap cannot load the real plugin. It loads the two files that hold the
 * logic under test and stubs the WordPress and Fluent Forms symbols they touch
 * at load time.
 *
 * @package CHIPForFluentForms
 */

// The plugin files exit when ABSPATH is undefined; the test harness is not
// WordPress, so define it to let the code under test load.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

define( 'FF_CHIP_PLUGIN_PATH', dirname( __DIR__ ) . '/' );
define( 'FF_CHIP_MODULE_VERSION', 'v1.1.4' );

require_once __DIR__ . '/../vendor/autoload.php';

// ---------------------------------------------------------------------------
// WordPress function stubs.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'absint' ) ) {
	/**
	 * @param mixed $value Value to cast.
	 * @return int
	 */
	function absint( $value ) {
		return abs( (int) $value );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * @param string $value Value to sanitize.
	 * @return string
	 */
	function sanitize_text_field( $value ) {
		return is_string( $value ) ? trim( $value ) : '';
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	/**
	 * @param mixed $value Value to unslash.
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * @param string $hook  Hook name.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	function apply_filters( $hook, $value ) {
		if ( isset( $GLOBALS['ff_test_filters'][ $hook ] ) && is_callable( $GLOBALS['ff_test_filters'][ $hook ] ) ) {
			return call_user_func( $GLOBALS['ff_test_filters'][ $hook ], $value );
		}

		return $value;
	}
}

if ( ! function_exists( 'status_header' ) ) {
	/**
	 * @param int $code HTTP status code.
	 * @return void
	 */
	function status_header( $code ) {
		$GLOBALS['ff_test_status'][] = $code;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	/**
	 * @param string $key Transient key.
	 * @return mixed
	 */
	function get_transient( $key ) {
		if ( ! isset( $GLOBALS['ff_test_transients'][ $key ] ) ) {
			return false;
		}

		return $GLOBALS['ff_test_transients'][ $key ]['value'];
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	/**
	 * @param string $key        Transient key.
	 * @param mixed  $value      Value.
	 * @param int    $expiration TTL in seconds.
	 * @return bool
	 */
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['ff_test_transients'][ $key ] = array(
			'value'   => $value,
			'expires' => time() + (int) $expiration,
		);

		return true;
	}
}

if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	/**
	 * @return bool
	 */
	function wp_using_ext_object_cache() {
		return ! empty( $GLOBALS['ff_test_ext_object_cache'] );
	}
}

if ( ! function_exists( 'wp_cache_add' ) ) {
	/**
	 * @param string $key    Cache key.
	 * @param mixed  $data   Value.
	 * @param string $group  Group.
	 * @param int    $expire TTL.
	 * @return bool
	 */
	function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
		if ( isset( $GLOBALS['ff_test_object_cache'][ $group ][ $key ] ) ) {
			return false;
		}

		$GLOBALS['ff_test_object_cache'][ $group ][ $key ] = $data;

		return true;
	}
}

if ( ! function_exists( 'wp_cache_incr' ) ) {
	/**
	 * @param string $key    Cache key.
	 * @param int    $offset Increment.
	 * @param string $group  Group.
	 * @return int|false
	 */
	function wp_cache_incr( $key, $offset = 1, $group = '' ) {
		if ( ! isset( $GLOBALS['ff_test_object_cache'][ $group ][ $key ] ) ) {
			return false;
		}

		$GLOBALS['ff_test_object_cache'][ $group ][ $key ] += $offset;

		return $GLOBALS['ff_test_object_cache'][ $group ][ $key ];
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/**
	 * Records registered hooks so tests can assert on them.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted args.
	 * @return bool
	 */
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['ff_test_actions'][] = array( $hook, $callback, $priority, $args );

		return true;
	}
}

// ---------------------------------------------------------------------------
// Fluent Forms / Fluent Forms Pro stubs.
//
// The purchase class extends BaseProcessor and calls PaymentHelper, neither of
// which ships in CI. Declaring them here is what makes the class loadable.
// ---------------------------------------------------------------------------

if ( ! class_exists( 'FluentFormPro\Payments\PaymentMethods\BaseProcessor' ) ) {
	eval(
		'namespace FluentFormPro\Payments\PaymentMethods;
		class BaseProcessor {
			public function __construct() {}
			protected function add_action() {}
		}'
	);
}

if ( ! class_exists( 'FluentFormPro\Payments\PaymentHelper' ) ) {
	eval(
		'namespace FluentFormPro\Payments;
		class PaymentHelper {
			public static function getCustomerEmail( $submission, $form ) { return "donor@example.com"; }
			public static function getCustomerName( $submission, $form ) { return "Test Donor"; }
		}'
	);
}

// ---------------------------------------------------------------------------
// Load the code under test.
// ---------------------------------------------------------------------------

require_once FF_CHIP_PLUGIN_PATH . 'includes/class-chip-fluent-forms-api.php';
require_once FF_CHIP_PLUGIN_PATH . 'includes/class-chip-fluent-forms-purchase.php';
