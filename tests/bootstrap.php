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
if ( ! defined( 'FF_CHIP_FSLUG' ) ) {
	define( 'FF_CHIP_FSLUG', 'fluent_form_chip' );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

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

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * @param string $key     Option name.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	function get_option( $key, $default = false ) {
		return $GLOBALS['ff_test_options'][ $key ] ?? $default;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * @param mixed $data Data.
	 * @return string|false
	 */
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
}

if ( ! function_exists( 'wp_remote_request' ) ) {
	/**
	 * @param string $url  URL.
	 * @param array  $args Request args.
	 * @return array
	 */
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['ff_test_http_requests'][] = array( $url, $args );

		return $GLOBALS['ff_test_http_response'] ?? array(
			'response' => array( 'code' => 200 ),
			'body'     => '{}',
		);
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	/**
	 * @param array $response Response.
	 * @return string
	 */
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) ? ( $response['body'] ?? '' ) : '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	/**
	 * @param array $response Response.
	 * @return int
	 */
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * @param string $text Text.
	 * @return string
	 */
	function __( $text ) {
		return $text;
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
			public $form;
			public function __construct() {}
			protected function add_action() {}
			public function setSubmissionId( $id ) { $GLOBALS[\'ff_test_submission_id\'] = $id; }
			public function getSubmission() { return $GLOBALS[\'ff_test_submission\'] ?? null; }
			public function getMetaData( $key ) { return $GLOBALS[\'ff_test_meta\'][ $key ] ?? null; }
			public function getTransaction( $value, $column = \'id\' ) { return $GLOBALS[\'ff_test_transactions\'][ $column ][ $value ] ?? null; }
			public function getForm() { return $GLOBALS[\'ff_test_form\'] ?? null; }
			public function getReturnData() { return array(); }
			public function showPaymentView( $data ) { $GLOBALS[\'ff_test_payment_view\'][] = $data; }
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
