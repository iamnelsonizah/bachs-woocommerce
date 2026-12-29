<?php
/** WooCommerce Subscriptions: saving cards, renewals, retries, and card changes. */
require __DIR__ . '/bootstrap.php';

if ( ! function_exists( 'wcs_create_subscription' ) ) {
	echo "subscriptions: skipped, WooCommerce Subscriptions is not installed\n";
	return;
}

// Without this, WooCommerce Subscriptions takes the test site for a staging copy and never charges.
add_filter( 'woocommerce_subscriptions_is_duplicate_site', '__return_false' );
// The free engine treats every subscription as manual. The paid plugin follows this setting.
add_filter( 'woocommerce_subscription_is_manual', static function ( $manual, $subscription ) {
	return $subscription->get_requires_manual_renewal();
}, 10, 2 );

$gateway   = new WC_Gateway_Bachs();
$charges   = 'POST /v1/charges';
$customers = 'POST /v1/customers';
$sessions  = 'POST /v1/checkout-sessions';

/** Create a subscription and its first order, as checkout does. */
$sign_up = static function ( $total = 29, $user = 0, $method = 'bachs' ) {
	$user  = $user ? $user : make_user();
	$order = wc_create_order( array( 'customer_id' => $user ) );
	$item  = new WC_Order_Item_Fee();
	$item->set_name( 'Plan' );
	$item->set_total( (string) $total );
	$order->add_item( $item );
	$order->set_payment_method( $method );
	$order->calculate_totals();
	$order->save();

	$subscription = wcs_create_subscription( array( 'order_id' => $order->get_id(), 'customer_id' => $user, 'billing_period' => 'month', 'billing_interval' => 1, 'start_date' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
	$plan         = new WC_Order_Item_Fee();
	$plan->set_name( 'Plan' );
	$plan->set_total( '29' );
	$subscription->add_item( $plan );
	$subscription->set_payment_method( $method );
	$subscription->set_requires_manual_renewal( false );
	$subscription->calculate_totals();
	$subscription->save();
	return array( $order->get_id(), $subscription->get_id(), $user );
};
$saved = static function ( $customer, $card, $last4 = '4242' ) {
	return webhook( 'payment_method.saved', array( 'payment_method_id' => $card, 'type' => 'card', 'customer' => array( 'customer_id' => $customer ), 'card_brand' => 'visa', 'card_last4' => $last4, 'card_exp_month' => 4, 'card_exp_year' => 2030 ) );
};
$paid = static function ( $order_id, $last4 = '4242' ) {
	return webhook( 'collection.succeeded', array( 'charge_id' => 'ch_first' . $order_id, 'checkout_id' => meta_of( $order_id, '_bachs_checkout_id' ), 'amount' => '29.00', 'currency' => 'USD', 'status' => 'succeeded', 'payment_method_details' => array( 'type' => 'card', 'card' => array( 'brand' => 'visa', 'last4' => $last4, 'exp_month' => 4, 'exp_year' => 2030 ) ) ) );
};
/** Sign up, pay, and save a card. */
$subscribed = static function () use ( $sign_up, $saved, $paid, $gateway, $customers ) {
	list( $order_id, $sub_id, $user ) = $sign_up();
	routes( array( $customers => array( 201, array( 'customer_id' => 'cust_' . $user ) ) ) );
	$gateway->process_payment( $order_id );
	$paid( $order_id );
	$saved( 'cust_' . $user, 'pm_' . $user );
	return array( $sub_id, $user, $order_id );
};
/** Create a due renewal, as the schedule does. */
$renew = static function ( $sub_id ) {
	$subscription = wcs_get_subscription( $sub_id );
	$subscription->update_status( 'on-hold' );
	$renewal = wcs_create_renewal_order( $subscription );
	$renewal->set_payment_method( 'bachs' );
	$renewal->save();
	return $renewal->get_id();
};
$charge = static function ( $order_id ) {
	do_action( 'woocommerce_scheduled_subscription_payment_bachs', 29, wc_get_order( $order_id ) );
};

// The first payment saves the card, whichever webhook arrives first.
foreach ( array( 'payment first', 'card first' ) as $case ) {
	list( $order_id, $sub_id, $user ) = $sign_up();
	routes( array( $customers => array( 201, array( 'customer_id' => 'cust_' . $user ) ) ) );
	same( $gateway->process_payment( $order_id )['result'], 'success', "$case: checkout starts" );
	$body = requests( $sessions )[0]['body'];
	same( $body['customer'], array( 'customer_id' => 'cust_' . $user ), "$case: the customer is named by ID" );
	same( $body['save_payment_method'], true, "$case: the card is saved" );
	same( $body['payment_method_types'], array( 'USD_CARD', 'NGN_CARD' ), "$case: only cards are offered" );
	if ( 'payment first' === $case ) {
		$paid( $order_id );
		$saved( 'cust_' . $user, 'pm_' . $user );
	} else {
		$saved( 'cust_' . $user, 'pm_' . $user );
		$paid( $order_id );
	}
	check( wc_get_order( $order_id )->is_paid(), "$case: the order is paid" );
	same( meta_of( $sub_id, '_bachs_payment_method_id' ), 'pm_' . $user, "$case: the card is linked" );
	same( wcs_get_subscription( $sub_id )->get_status(), 'active', "$case: the subscription is active" );
	same( wcs_get_subscription( $sub_id )->get_payment_method_to_display(), 'Visa ending in 4242', "$case: the customer sees the card" );
}

// The customer is created once. A returning card is recognized without a new webhook.
list( $order_id, $second_sub ) = $sign_up( 29, $user );
routes();
$gateway->process_payment( $order_id );
same( count( requests( $customers ) ), 0, 'A known customer is reused' );
$paid( $order_id );
same( meta_of( $second_sub, '_bachs_payment_method_id' ), 'pm_' . $user, 'A card saved earlier is linked again' );

// An address that Bachs already knows is matched exactly.
list( $order_id, , $user ) = $sign_up();
$email = get_userdata( $user )->user_email;
routes( array( $customers => array( 409, array( 'error_code' => 'CONFLICT' ) ), 'GET /v1/customers' => array( 200, array( 'items' => array( array( 'customer_id' => 'cust_wrong', 'email' => 'x' . $email ), array( 'customer_id' => 'cust_right', 'email' => strtoupper( $email ) ) ) ) ) ) );
$gateway->process_payment( $order_id );
same( requests( $sessions )[0]['body']['customer']['customer_id'], 'cust_right', 'An existing customer is matched exactly' );

// A different card is never linked.
list( $order_id, $sub_id, $user ) = $sign_up();
routes( array( $customers => array( 201, array( 'customer_id' => 'cust_' . $user ) ) ) );
$gateway->process_payment( $order_id );
$saved( 'cust_' . $user, 'pm_other', '1111' );
$paid( $order_id );
same( meta_of( $sub_id, '_bachs_payment_method_id' ), '', 'A different card is not linked' );
$order = wc_get_order( $order_id );
$order->set_date_paid( time() - 2 * HOUR_IN_SECONDS );
$order->save();
Bachs_Subscriptions::link_card( wc_get_order( $order_id ) );
contains( notes_of( $sub_id ), 'did not confirm a saved card', 'Staff are told that no card was saved' );

// A renewal charges the card once, and only a confirmed payment completes it.
list( $sub_id, $user, $parent ) = $subscribed();
$renewal = $renew( $sub_id );
same( meta_of( $renewal, '_bachs_charge_id' ) . meta_of( $renewal, '_bachs_checkout_id' ) . meta_of( $renewal, '_bachs_payment_method_id' ), '', 'Bachs IDs are not copied to the renewal' );
routes( array( $charges => array( 201, array( 'payment_id' => 'ch_r' . $renewal, 'status' => 'processing' ) ), "GET /v1/payments/ch_r$renewal" => array( 200, array( 'payment_id' => 'ch_r' . $renewal, 'status' => 'processing' ) ) ) );
$charge( $renewal );
$sent = requests( $charges );
same( count( $sent ), 1, 'The renewal is charged' );
$body = $sent[0]['body'];
same( array( $body['customer'], $body['payment_method'], $body['amount'], $body['currency'] ), array( 'cust_' . $user, 'pm_' . $user, '29.00', 'USD' ), 'The right card and amount are charged' );
check( '' !== $sent[0]['key'], 'An idempotency key is sent' );
same( status_of( $renewal ), 'pending', 'An accepted charge is not a payment' );
$charge( $renewal );
same( count( requests( $charges ) ), 1, 'A repeated trigger does not charge again' );

// While a charge is open, the customer cannot also pay by hand.
wc_clear_notices();
same( $gateway->process_payment( $renewal )['result'], 'failure', 'A second payment is stopped' );
same( count( requests( $sessions ) ), 0, 'No second checkout is made' );
webhook( 'collection.succeeded', array( 'charge_id' => 'ch_r' . $renewal, 'reference' => $body['reference'], 'amount' => '30.85', 'currency' => 'USD', 'status' => 'succeeded' ) );
check( wc_get_order( $renewal )->is_paid(), 'A payment that includes the Bachs fee completes the renewal' );
same( wcs_get_subscription( $sub_id )->get_status(), 'active', 'The subscription is active again' );
check( wc_get_order( $parent )->is_paid(), 'The first order is untouched' );
$charge( $renewal );
same( count( requests( $charges ) ), 1, 'A paid renewal is not charged again' );

// A declined card fails the order. A retry is a new charge.
$renewal = $renew( $sub_id );
routes( array( $charges => array( 201, array( 'payment_id' => 'ch_d' . $renewal, 'status' => 'failed', 'failure_message' => 'Insufficient funds' ) ) ) );
$charge( $renewal );
$first = requests( $charges )[0];
same( status_of( $renewal ), 'failed', 'A declined renewal fails' );
contains( notes_of( $renewal ), 'Insufficient funds', 'The reason is noted' );
same( wcs_get_subscription( $sub_id )->get_status(), 'on-hold', 'The subscription waits' );
wc_get_order( $renewal )->update_status( 'pending' );
routes( array( $charges => array( 201, array( 'payment_id' => 'ch_e' . $renewal, 'status' => 'succeeded', 'amount' => '29.00', 'currency' => 'USD' ) ) ) );
$charge( $renewal );
$retry = requests( $charges )[0];
check( $retry['key'] !== $first['key'] && $retry['body']['reference'] !== $first['body']['reference'], 'A retry is a new charge' );
check( wc_get_order( $renewal )->is_paid(), 'The retry pays' );

// A declined charge can arrive by webhook too, and the customer can then pay by hand.
$renewal = $renew( $sub_id );
routes( array( $charges => array( 201, array( 'payment_id' => 'ch_f' . $renewal, 'status' => 'processing' ) ) ) );
$charge( $renewal );
webhook( 'collection.failed', array( 'charge_id' => 'ch_f' . $renewal, 'reference' => requests( $charges )[0]['body']['reference'], 'status' => 'FAILED', 'reason' => 'Expired card' ) );
same( status_of( $renewal ), 'failed', 'A later decline fails the renewal' );
same( $gateway->process_payment( $renewal )['result'], 'success', 'The customer can pay with a new card' );
$paid( $renewal, '9999' );
$saved( 'cust_' . $user, 'pm_new' . $user, '9999' );
same( meta_of( $sub_id, '_bachs_payment_method_id' ), 'pm_new' . $user, 'The new card replaces the old one' );

// After a timeout, the store looks before it charges again.
$renewal = $renew( $sub_id );
routes( array( $charges => 'timeout' ) );
$charge( $renewal );
$first = requests( $charges )[0];
same( status_of( $renewal ), 'pending', 'A timeout is not a failure' );
routes( array( 'GET /v1/payments' => array( 200, array( 'items' => array( array( 'payment_id' => 'ch_other', 'reference' => 'someone-else' ), array( 'payment_id' => 'ch_t' . $renewal, 'reference' => $first['body']['reference'] ) ) ) ), "GET /v1/payments/ch_t$renewal" => array( 200, array( 'payment_id' => 'ch_t' . $renewal, 'reference' => $first['body']['reference'], 'status' => 'succeeded', 'amount' => '29.00', 'currency' => 'USD' ) ) ) );
call_private( 'Bachs_Reconciler', 'check', wc_get_order( $renewal ) );
same( count( requests( $charges ) ), 0, 'A charge that went through is not repeated' );
check( wc_get_order( $renewal )->is_paid(), 'It is found and recorded' );

$renewal = $renew( $sub_id );
routes( array( $charges => 'timeout' ) );
$charge( $renewal );
$first = requests( $charges )[0];
routes( array( 'GET /v1/payments' => array( 200, array( 'items' => array() ) ), $charges => array( 201, array( 'payment_id' => 'ch_u' . $renewal, 'status' => 'processing' ) ) ) );
call_private( 'Bachs_Reconciler', 'check', wc_get_order( $renewal ) );
$again = requests( $charges )[0];
same( array( $again['key'], $again['body'] ), array( $first['key'], $first['body'] ), 'A lost charge is repeated exactly' );

$renewal = $renew( $sub_id );
routes( array( $charges => 'timeout' ) );
$charge( $renewal );
wc_get_order( $renewal )->update_status( 'cancelled' );
routes( array( 'GET /v1/payments' => array( 200, array( 'items' => array() ) ) ) );
call_private( 'Bachs_Reconciler', 'check', wc_get_order( $renewal ) );
same( count( requests( $charges ) ), 0, 'A cancelled order is never charged' );

// Refusals explain themselves.
$renewal = $renew( $sub_id );
routes( array( $charges => array( 422, array( 'error_code' => 'PAYMENT_METHOD_UNUSABLE' ) ) ) );
$charge( $renewal );
same( status_of( $renewal ), 'failed', 'An unusable card fails the renewal' );
contains( notes_of( $renewal ), 'expired or was removed', 'The next step is clear' );

// A Sandbox card never pays a live renewal.
$renewal = $renew( $sub_id );
settings( array( 'environment' => 'live' ) );
routes();
$charge( $renewal );
same( count( requests( $charges ) ), 0, 'A Sandbox card is not used in Live mode' );
same( status_of( $renewal ), 'failed', 'The live renewal fails visibly' );
settings( array( 'environment' => 'sandbox' ) );

// No card at all.
list( , $bare ) = $sign_up();
$renewal = $renew( $bare );
$charge( $renewal );
contains( notes_of( $renewal ), 'no saved Bachs card', 'A missing card is explained' );

// A free trial saves a card and charges nothing.
list( $order_id, $sub_id, $user ) = $sign_up( 0 );
routes( array( $customers => array( 201, array( 'customer_id' => 'cust_' . $user ) ) ) );
same( $gateway->process_payment( $order_id )['result'], 'success', 'A free trial starts checkout' );
$body = requests( $sessions )[0]['body'];
same( isset( $body['pricing'] ), false, 'A free trial has no price' );
same( $body['save_payment_method'], true, 'A free trial saves a card' );
$saved( 'cust_' . $user, 'pm_' . $user );
same( status_of( $order_id ), 'pending', 'A trial waits for the checkout to finish' );
webhook( 'checkout.completed', array( 'checkout_id' => meta_of( $order_id, '_bachs_checkout_id' ), 'mode' => 'setup', 'payment_status' => 'no_payment_required' ) );
check( Bachs_Order_Service::is_settled( wc_get_order( $order_id ) ), 'The trial order is complete' );
same( meta_of( $sub_id, '_bachs_payment_method_id' ), 'pm_' . $user, 'The trial has a card for later' );

// The customer changes the card. The old one stays until the new one is confirmed.
list( $sub_id, $user ) = $subscribed();
routes();
settings( array( 'checkout_presentation' => 'overlay' ) );
$result = $gateway->process_payment( $sub_id );
settings( array( 'checkout_presentation' => 'redirect' ) );
contains( $result['redirect'], 'https://sandbox-checkout.bachs.io/', 'A card change opens Bachs' );
same( meta_of( $sub_id, '_bachs_payment_method_id' ), 'pm_' . $user, 'The old card stays for now' );
same( Bachs_Subscriptions::delay_method_change( true, 'bachs' ), false, 'WooCommerce waits for Bachs' );
same( Bachs_Subscriptions::delay_method_change( true, 'cod' ), true, 'Other methods are not affected' );
webhook( 'checkout.completed', array( 'checkout_id' => meta_of( $sub_id, '_bachs_checkout_id' ), 'mode' => 'setup' ) );
$saved( 'cust_' . $user, 'pm_second' . $user, '1881' );
same( meta_of( $sub_id, '_bachs_payment_method_id' ), 'pm_second' . $user, 'The new card is linked' );
same( wcs_get_subscription( $sub_id )->get_payment_method_to_display(), 'Visa ending in 1881', 'The new card is shown' );

// A subscription can move to Bachs from another method.
list( , $sub_id, $user ) = $sign_up( 29, 0, 'cod' );
routes( array( $customers => array( 201, array( 'customer_id' => 'cust_' . $user ) ) ) );
$gateway->process_payment( $sub_id );
same( wcs_get_subscription( $sub_id )->get_payment_method(), 'cod', 'The old method stays until the card is saved' );
webhook( 'checkout.completed', array( 'checkout_id' => meta_of( $sub_id, '_bachs_checkout_id' ), 'mode' => 'setup' ) );
$saved( 'cust_' . $user, 'pm_' . $user );
same( wcs_get_subscription( $sub_id )->get_payment_method(), 'bachs', 'The subscription moves to Bachs' );
same( meta_of( $sub_id, '_bachs_payment_method_id' ), 'pm_' . $user, 'It keeps the new card' );

// Staff-entered payment details are checked.
$entered = static function ( $customer, $card, $environment ) {
	return array( 'post_meta' => array( '_bachs_customer_id' => array( 'value' => $customer ), '_bachs_payment_method_id' => array( 'value' => $card ), '_bachs_card_environment' => array( 'value' => $environment ) ) );
};
same( thrown_by( static function () use ( $entered ) { Bachs_Subscriptions::validate_payment_meta( $entered( 'cust_1', 'pm_1', 'live' ) ); } ), '', 'Valid details are accepted' );
same( thrown_by( static function () use ( $entered ) { Bachs_Subscriptions::validate_payment_meta( $entered( 'jane', 'pm_1', 'live' ) ); } ), 'Exception', 'Invalid details are refused' );

finish( 'subscriptions' );
