<?php
/** Payments: webhooks, amounts, double payments, and checkout sessions. */
require __DIR__ . '/bootstrap.php';

// A signed success pays the order once.
list( $id, $s ) = make_order();
same( webhook( 'collection.succeeded', payment( $s ), 'whsec_test', 'evt_' . $s ), 200, 'A signed event is accepted' );
same( status_of( $id ), 'processing', 'A signed payment pays the order' );
$notes = notes_of( $id );
webhook( 'collection.succeeded', payment( $s ), 'whsec_test', 'evt_' . $s );
same( notes_of( $id ), $notes, 'A repeated event changes nothing' );

webhook( 'collection.succeeded', payment( $s, array( 'charge_id' => 'ch_second' ) ) );
contains( notes_of( $id ), 'second payment', 'A double payment is flagged' );
same( meta_of( $id, '_bachs_charge_id' ), 'ch_' . $s, 'The first charge stays on the order' );
webhook( 'checkout.expired', array( 'checkout_id' => 'chk_' . $s ) );
webhook( 'collection.failed', payment( $s, array( 'status' => 'failed' ) ) );
same( status_of( $id ), 'processing', 'A late failure cannot undo a payment' );

// Signatures, timestamps, and environments.
list( $id, $s ) = make_order();
same( webhook( 'collection.succeeded', payment( $s ), 'wrong' ), 400, 'A bad signature is refused' );
same( webhook( 'collection.succeeded', payment( $s ), 'whsec_test', null, time() - 9999 ), 400, 'An old timestamp is refused' );
same( webhook( 'collection.succeeded', payment( $s ), 'whsec_live' ), 200, 'The other environment still verifies' );
same( status_of( $id ), 'pending', 'None of those paid the order' );

// Failure and expiry leave the order payable.
webhook( 'checkout.expired', array( 'checkout_id' => 'chk_' . $s ) );
same( status_of( $id ), 'pending', 'Expiry keeps the order payable' );
webhook( 'collection.failed', payment( $s, array( 'status' => 'failed', 'reason' => 'Card declined' ) ) );
same( status_of( $id ), 'failed', 'A failed attempt is shown' );
contains( notes_of( $id ), 'Card declined', 'The reason is noted' );
webhook( 'collection.succeeded', payment( $s ) );
same( status_of( $id ), 'processing', 'A second attempt can pay' );

// Wrong amounts are held for review.
list( $id, $s ) = make_order();
webhook( 'collection.succeeded', payment( $s, array( 'amount' => '2.90' ) ) );
same( status_of( $id ), 'on-hold', 'A wrong amount is held' );
list( $id, $s ) = make_order();
webhook( 'collection.underpaid', payment( $s, array( 'status' => 'underpaid', 'amount_paid' => '10', 'amount_remaining' => '19' ) ) );
webhook( 'collection.failed', payment( $s, array( 'status' => 'failed' ) ) );
same( status_of( $id ), 'on-hold', 'An underpaid order stays on hold' );

// Payments in another currency are checked against the session price.
list( $id, $s ) = make_order();
$foreign = payment( $s, array( 'amount' => '43500', 'currency' => 'NGN' ) );
$session = array( 'checkout_id' => 'chk_' . $s, 'status' => 'completed', 'payment_status' => 'succeeded', 'amount' => '29.00', 'currency' => 'USD', 'charge' => array( 'charge_id' => 'ch_' . $s, 'status' => 'succeeded' ) );
routes( array( "GET /v1/checkout-sessions/chk_$s" => 'timeout' ) );
same( webhook( 'collection.succeeded', $foreign ), 500, 'An outage asks Bachs to retry' );
same( status_of( $id ), 'pending', 'An outage changes nothing' );
routes( array( "GET /v1/checkout-sessions/chk_$s" => array( 200, $session ) ) );
webhook( 'collection.succeeded', $foreign );
same( status_of( $id ), 'processing', 'A foreign currency payment is confirmed' );

list( $id, $s ) = make_order();
$session = array_merge( $session, array( 'amount' => '1.00', 'charge' => array( 'charge_id' => 'ch_' . $s, 'status' => 'succeeded' ) ) );
routes( array( "GET /v1/checkout-sessions/chk_$s" => array( 200, $session ) ) );
webhook( 'collection.succeeded', payment( $s, array( 'amount' => '43500', 'currency' => 'NGN' ) ) );
same( status_of( $id ), 'on-hold', 'A foreign payment for a different price is held' );

// An older browser tab can still pay.
routes();
list( $id, $s ) = make_order();
set_meta( $id, array( '_bachs_previous_checkout_id' => 'chk_old' . $s ) );
webhook( 'collection.succeeded', payment( $s, array( 'checkout_id' => 'chk_old' . $s, 'reference' => 'old' ) ) );
same( status_of( $id ), 'processing', 'An older session pays the order' );

// Simultaneous requests do not overlap.
list( $id, $s ) = make_order();
$lock = Bachs_Lock::acquire( 'order_' . $id );
same( webhook( 'collection.succeeded', payment( $s ) ), 500, 'A busy order asks Bachs to retry' );
Bachs_Lock::release( $lock );
webhook( 'collection.succeeded', payment( $s ) );
same( status_of( $id ), 'processing', 'The retry pays the order' );
same( webhook( 'collection.succeeded', payment( 'nobody' ) ), 200, 'A payment from elsewhere is acknowledged' );

// Checkout sessions are reused, not duplicated.
list( $id ) = make_order();
$gateway = new WC_Gateway_Bachs();
routes();
$result = $gateway->process_payment( $id );
same( $result['result'], 'success', 'Checkout starts' );
contains( $result['redirect'], 'https://sandbox-checkout.bachs.io/', 'The customer goes to Bachs' );
foreach ( array( array( 'checkout.bachs.io', 'sandbox', true ), array( 'checkout.bachs.io', 'live', true ), array( 'sandbox-checkout.bachs.io', 'live', false ), array( 'evil.example', 'sandbox', false ) ) as $case ) {
	$refused = thrown_by( static function () use ( $case ) { call_private( 'Bachs_Order_Service', 'assert_checkout_url', "https://{$case[0]}/c/1", $case[1] ); } );
	same( '' === $refused, $case[2], "Checkout on {$case[0]} in {$case[1]}" );
}
$gateway->process_payment( $id );
$sent = requests( 'POST /v1/checkout-sessions' );
same( count( $sent ), 1, 'An open session is reused' );
same( isset( $sent[0]['body']['save_payment_method'] ), false, 'A normal order does not save a card' );
same( $sent[0]['body']['pricing'], array( 'currency' => 'USD', 'amount' => '29.00' ), 'The order price is sent' );

finish( 'payments' );
