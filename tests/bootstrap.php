<?php
/**
 * Shared helpers for the test suites. See tests/README.md.
 *
 * Suites run inside a real WordPress and WooCommerce. Only Bachs is simulated:
 * every outside request is answered here or blocked, and no email is sent.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'BACHS_WC_TEST_SITE' ) || ! BACHS_WC_TEST_SITE ) {
	fwrite( STDERR, "Refusing to run: tests create orders, so they need a throwaway site made by tests/setup.sh.\n" );
	exit( 1 );
}

$GLOBALS['bachs_test'] = array(
	'routes'   => array(),
	'requests' => array(),
	'mail'     => array(),
	'alerts'   => array(),
	'options'  => array(),
	'passed'   => 0,
	'failed'   => 0,
	'settings' => array(
		'enabled'                => 'yes',
		'title'                  => 'Bachs',
		'description'            => '',
		'environment'            => 'sandbox',
		'checkout_presentation'  => 'redirect',
		'account_billing'        => 'yes',
		'sandbox_secret_key'     => 'sk_sandbox_test',
		'sandbox_webhook_secret' => 'whsec_test',
		'live_secret_key'        => 'sk_live_test',
		'live_webhook_secret'    => 'whsec_live',
	),
);

// Keep settings in memory, so suites can run side by side without affecting each other.
add_filter( 'pre_option_woocommerce_bachs_settings', static function () {
	return $GLOBALS['bachs_test']['settings'];
} );
add_filter( 'pre_update_option_woocommerce_bachs_settings', static function ( $value, $old ) {
	$GLOBALS['bachs_test']['settings'] = $value;
	return $old;
}, 10, 2 );
add_filter( 'pre_wp_mail', static function ( $sent, $mail ) {
	$GLOBALS['bachs_test']['mail'][] = $mail;
	return true;
}, 10, 2 );
add_filter( 'pre_http_request', 'bachs_test_answer', 10, 3 );
// Suites share a database, so queued alerts and webhook results stay in memory as well.
add_filter( 'pre_as_enqueue_async_action', static function ( $id, $hook, $args ) {
	if ( Bachs_Alerts::HOOK !== $hook ) {
		return $id;
	}
	$GLOBALS['bachs_test']['alerts'][] = $args;
	return 1;
}, 10, 3 );
foreach ( array( 'bachs_wc_webhook_status', 'bachs_wc_webhook_events', 'bachs_wc_connection_ok' ) as $bachs_option ) {
	add_filter( "pre_option_$bachs_option", static function () use ( $bachs_option ) {
		return isset( $GLOBALS['bachs_test']['options'][ $bachs_option ] ) ? $GLOBALS['bachs_test']['options'][ $bachs_option ] : array();
	} );
	add_filter( "pre_update_option_$bachs_option", static function ( $value, $old ) use ( $bachs_option ) {
		$GLOBALS['bachs_test']['options'][ $bachs_option ] = $value;
		return $old;
	}, 10, 2 );
}
add_filter( 'pre_transient_bachs_wc_webhook_alerted', static function () {
	return empty( $GLOBALS['bachs_test']['webhook_alerted'] ) ? 0 : 1;
} );
add_filter( 'pre_set_transient_bachs_wc_webhook_alerted', static function ( $value ) {
	$GLOBALS['bachs_test']['webhook_alerted'] = $value;
	return $value;
} );

/** Answer a Bachs request from the simulated routes. */
function bachs_test_answer( $response, $args, $url ) {
	if ( ! in_array( wp_parse_url( $url, PHP_URL_HOST ), array( 'api.bachs.io', 'sandbox-api.bachs.io' ), true ) ) {
		return new WP_Error( 'blocked', 'Tests do not use the network.' );
	}
	$route = $args['method'] . ' ' . wp_parse_url( $url, PHP_URL_PATH );
	$body  = isset( $args['body'] ) && is_string( $args['body'] ) ? json_decode( $args['body'], true ) : null;
	$GLOBALS['bachs_test']['requests'][] = array(
		'route' => $route,
		'host'  => wp_parse_url( $url, PHP_URL_HOST ),
		'query' => (string) wp_parse_url( $url, PHP_URL_QUERY ),
		'body'  => $body,
		'key'   => isset( $args['headers']['Idempotency-Key'] ) ? $args['headers']['Idempotency-Key'] : '',
	);

	$routes = $GLOBALS['bachs_test']['routes'];
	$answer = isset( $routes[ $route ] ) ? $routes[ $route ] : null;
	if ( 'timeout' === $answer ) {
		return new WP_Error( 'http_request_failed', 'Timed out' );
	}
	if ( null === $answer && 'POST /v1/checkout-sessions' === $route ) {
		$host   = 'api.bachs.io' === wp_parse_url( $url, PHP_URL_HOST ) ? 'checkout.bachs.io' : 'sandbox-checkout.bachs.io';
		$id     = 'chk_' . substr( md5( $body['reference'] ), 0, 12 );
		$answer = array( 201, array( 'checkout_id' => $id, 'checkout_url' => "https://$host/c/$id", 'expires_at' => gmdate( 'c', time() + 3600 ), 'status' => 'open' ) );
	}
	if ( null === $answer ) {
		$answer = array( 404, array( 'error_code' => 'NOT_FOUND', 'detail' => 'Not found' ) );
	}
	return array( 'headers' => array(), 'body' => wp_json_encode( $answer[1] ), 'response' => array( 'code' => $answer[0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
}

/** Replace the simulated routes and forget earlier requests. */
function routes( $routes = array() ) {
	$GLOBALS['bachs_test']['routes']   = $routes;
	$GLOBALS['bachs_test']['requests'] = array();
}

/** Return the requests sent to one route since routes() was last called. */
function requests( $route ) {
	return array_values( array_filter( $GLOBALS['bachs_test']['requests'], static function ( $request ) use ( $route ) { return $route === $request['route']; } ) );
}

/** Change plugin settings for the rest of this suite. */
function settings( $changes ) {
	$GLOBALS['bachs_test']['settings'] = array_merge( $GLOBALS['bachs_test']['settings'], $changes );
}

function check( $condition, $message ) {
	if ( $condition ) {
		++$GLOBALS['bachs_test']['passed'];
		return;
	}
	++$GLOBALS['bachs_test']['failed'];
	echo "  FAIL: $message\n";
}

function same( $actual, $expected, $message ) {
	check( $actual === $expected, $message . '. Expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) );
}

function contains( $text, $needle, $message ) {
	check( false !== strpos( $text, $needle ), $message . '. Missing "' . $needle . '"' );
}

/** Print the result and set the exit code. */
function finish( $suite ) {
	$test    = $GLOBALS['bachs_test'];
	$storage = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ) ? 'HPOS' : 'legacy storage';
	echo "$suite ($storage): {$test['passed']} passed, {$test['failed']} failed\n";
	if ( $test['failed'] ) {
		exit( 1 );
	}
}

/** Create a Bachs order. Returns its ID and the suffix its Bachs IDs share. */
function make_order( $paid = false, $currency = 'USD', $total = 29 ) {
	$suffix  = substr( md5( uniqid( '', true ) ), 0, 10 );
	$product = new WC_Product_Simple();
	$product->set_name( 'Test product' );
	$product->set_regular_price( (string) $total );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( 10 );
	$product->save();

	$order = wc_create_order();
	$order->add_product( $product, 1, array( 'subtotal' => $total, 'total' => $total ) );
	$order->set_currency( $currency );
	$order->set_payment_method( 'bachs' );
	$order->set_billing_first_name( 'Jane' );
	$order->set_billing_last_name( 'Doe' );
	$order->set_billing_email( 'jane@example.test' );
	$order->calculate_totals();
	$order->update_meta_data( '_bachs_checkout_id', 'chk_' . $suffix );
	$order->update_meta_data( '_bachs_checkout_reference', 'ref_' . $suffix );
	$order->update_meta_data( '_bachs_checkout_environment', 'sandbox' );
	if ( $paid ) {
		$order->update_meta_data( '_bachs_charge_id', 'ch_' . $suffix );
		$order->update_meta_data( '_bachs_settlement_currency', $currency );
	}
	$order->save();
	if ( $paid ) {
		$order->payment_complete( 'ch_' . $suffix );
	}
	return array( $order->get_id(), $suffix );
}

/** Return `collection.succeeded` data for an order made by make_order(). */
function payment( $suffix, $changes = array() ) {
	return array_merge( array( 'charge_id' => 'ch_' . $suffix, 'checkout_id' => 'chk_' . $suffix, 'reference' => 'ref_' . $suffix, 'amount' => '29.00', 'currency' => 'USD', 'status' => 'succeeded' ), $changes );
}

/** Deliver a signed webhook and return the HTTP status. */
function webhook( $type, $data, $secret = 'whsec_test', $id = null, $time = null ) {
	$time    = $time ? $time : time();
	$body    = wp_json_encode( array( 'id' => $id ? $id : 'evt_' . wp_generate_uuid4(), 'type' => $type, 'data' => $data ) );
	$request = new WP_REST_Request( 'POST', '/bachs-wc/v1/webhook' );
	$request->set_body( $body );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'x-bachs-signature-v2', "t=$time,v1=" . hash_hmac( 'sha256', "$time.$body", $secret ) );
	return rest_do_request( $request )->get_status();
}

function status_of( $id ) {
	return wc_get_order( $id )->get_status();
}

function meta_of( $id, $key ) {
	return wc_get_order( $id )->get_meta( $key, true );
}

function set_meta( $id, $values ) {
	$order = wc_get_order( $id );
	foreach ( $values as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->save();
}

function notes_of( $id ) {
	return implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
}

function make_user( $email = '' ) {
	$email = $email ? $email : 'user-' . strtolower( wp_generate_password( 10, false ) ) . '@example.test';
	return wp_insert_user( array( 'user_login' => $email, 'user_email' => $email, 'user_pass' => wp_generate_password(), 'role' => 'customer', 'first_name' => 'Jane', 'last_name' => 'Doe' ) );
}

/** Call a private method of a plugin class. */
function call_private( $class, $method, ...$arguments ) {
	$reflection = new ReflectionMethod( $class, $method );
	$reflection->setAccessible( true );
	return $reflection->invoke( null, ...$arguments );
}

/** Return the class of the exception a callback throws, or an empty string. */
function thrown_by( $callback ) {
	try {
		$callback();
	} catch ( Throwable $exception ) {
		return get_class( $exception );
	}
	return '';
}

/** Run a callback that redirects and exits, and return where it went. */
function redirect_of( $callback ) {
	$stop = static function ( $url ) {
		throw new RuntimeException( $url );
	};
	add_filter( 'wp_redirect', $stop, 1 );
	try {
		$callback();
		return '';
	} catch ( RuntimeException $exception ) {
		return $exception->getMessage();
	} finally {
		remove_filter( 'wp_redirect', $stop, 1 );
	}
}
