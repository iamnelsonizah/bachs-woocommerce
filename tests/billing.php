<?php
/** My Account billing link: only the owner of an email address may open its portal. */
require __DIR__ . '/bootstrap.php';

WC()->frontend_includes();
wc_load_cart();
$account = 'http' . '://' . wp_parse_url( home_url(), PHP_URL_HOST );
$portal  = 'https://portal.bachs.io/s/secret';
$open    = static function ( $query ) {
	$_GET = $query;
	wc_clear_notices();
	return redirect_of( array( 'Bachs_Billing_Portal', 'handle' ) );
};
$menu = static function () {
	$_GET = array();
	wp_parse_str( (string) wp_parse_url( wc_get_account_endpoint_url( 'bachs-billing' ), PHP_URL_QUERY ), $query );
	return $query;
};

$user  = make_user();
$email = get_userdata( $user )->user_email;
wp_set_current_user( $user );
$known = array( 'GET /v1/customers' => array( 200, array( 'items' => array( array( 'customer_id' => 'cust_b', 'email' => $email ) ) ) ), 'POST /v1/customers/cust_b/portal-sessions' => array( 201, array( 'url' => $portal ) ) );

$items = array_keys( wc_get_account_menu_items() );
same( array_slice( $items, -2 ), array( 'bachs-billing', 'customer-logout' ), 'Billing sits above Log out' );

// The first visit sends an email and reveals nothing.
routes( $known );
$place = $open( $menu() );
check( '' !== $place && $place !== $portal, 'The first visit does not open the portal' );
same( count( $GLOBALS['bachs_test']['requests'] ), 0, 'Bachs is not asked before the email is confirmed' );
$mail = end( $GLOBALS['bachs_test']['mail'] );
same( $mail['to'], $email, 'The link goes to the account email' );
check( 1 === preg_match( '/token=([A-Za-z0-9]{40})/', $mail['message'], $found ), 'The email has a link' );
$token = $found[1];
$open( $menu() );
same( count( $GLOBALS['bachs_test']['mail'] ), 1, 'Repeated clicks do not flood the mailbox' );

// The link works only for the same signed-in user, and only once.
check( $open( array( 'bachs_billing' => 'confirm', 'token' => 'wrong' ) ) !== $portal, 'A wrong token is refused' );
wp_set_current_user( make_user() );
check( $open( array( 'bachs_billing' => 'confirm', 'token' => $token ) ) !== $portal, 'Another user cannot use the link' );
wp_set_current_user( 0 );
check( $open( array( 'bachs_billing' => 'confirm', 'token' => $token ) ) !== $portal, 'A visitor cannot use the link' );
wp_set_current_user( $user );
same( $open( array( 'bachs_billing' => 'confirm', 'token' => $token ) ), $portal, 'The owner reaches the portal' );
check( $open( array( 'bachs_billing' => 'confirm', 'token' => $token ) ) !== $portal, 'The link works once' );

// Later visits go straight there, but only with a fresh link from the menu.
same( $open( $menu() ), $portal, 'A confirmed customer goes straight to the portal' );
check( $open( array( 'bachs_billing' => 'open' ) ) !== $portal, 'A forged click is refused' );
global $wpdb;
$stored = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_value LIKE %s", $user, '%portal.bachs.io%' ) );
same( (int) $stored, 0, 'The portal address is not stored' );

// A changed email must be confirmed again.
wp_update_user( array( 'ID' => $user, 'user_email' => 'victim-' . $user . '@example.test' ) );
wp_set_current_user( 0 );
wp_set_current_user( $user );
check( $open( $menu() ) !== $portal, 'A new email address is confirmed again' );
wp_update_user( array( 'ID' => $user, 'user_email' => $email ) );
wp_set_current_user( 0 );
wp_set_current_user( $user );

// Problems return to My Account.
routes( array( 'GET /v1/customers' => array( 200, array( 'items' => array() ) ) ) );
$open( $menu() );
contains( wp_json_encode( wc_get_notices() ), 'no billing details', 'A new customer is told why' );
routes( array_merge( $known, array( 'POST /v1/customers/cust_b/portal-sessions' => array( 201, array( 'url' => 'https://evil.example/s/1' ) ) ) ) );
check( false === strpos( $open( $menu() ), 'evil.example' ), 'An address outside Bachs is refused' );
settings( array( 'account_billing' => 'no' ) );
check( ! array_key_exists( 'bachs-billing', wc_get_account_menu_items() ), 'The link can be turned off' );
same( $open( array( 'bachs_billing' => 'open' ) ), '', 'The handler is off too' );

finish( 'billing' );
