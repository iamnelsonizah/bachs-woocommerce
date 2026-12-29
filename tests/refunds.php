<?php
/** Refunds from the Bachs panel and WooCommerce's own button, and missed payments. */
require __DIR__ . '/bootstrap.php';

$gateway = new WC_Gateway_Bachs();
$post    = 'POST /v1/refunds';
$payable = static function ( $s, $changes = array() ) {
	return array( "GET /v1/payments/ch_$s" => array( 200, array_merge( array( 'charge_id' => 'ch_' . $s, 'status' => 'succeeded', 'is_refundable' => true ), $changes ) ) );
};
$native = static function ( $id, $amount, $restock = false ) {
	$items = array();
	foreach ( wc_get_order( $id )->get_items() as $item_id => $item ) {
		$items[ $item_id ] = array( 'qty' => $restock ? 1 : 0, 'refund_total' => $amount, 'refund_tax' => array() );
	}
	return wc_create_refund( array( 'order_id' => $id, 'amount' => $amount, 'reason' => 'Changed mind', 'line_items' => $items, 'refund_payment' => true, 'restock_items' => $restock ) );
};
$stock = static function ( $id ) {
	$items = wc_get_order( $id )->get_items();
	return (int) wc_get_product( reset( $items )->get_product_id() )->get_stock_quantity();
};

// The Bachs panel records a refund only once Bachs confirms it.
list( $id, $s ) = make_order( true );
routes( $payable( $s ) + array( $post => array( 201, array( 'refund_id' => 'r1' . $s, 'status' => 'processing' ) ) ) );
same( $gateway->request_bachs_refund( $id, '10.00', 'test' ), true, 'A partial refund is sent' );
$sent = requests( $post );
same( $sent[0]['body']['amount'], '10.00', 'The amount is sent' );
same( count( wc_get_order( $id )->get_refunds() ), 0, 'Nothing is recorded early' );
check( is_wp_error( $gateway->request_bachs_refund( $id, '5' ) ), 'A second refund waits for the first' );
check( ! $gateway->can_refund_order( wc_get_order( $id ) ), 'The WooCommerce button waits too' );
$event = array( 'refund_id' => 'r1' . $s, 'charge_id' => 'ch_' . $s, 'reference' => $sent[0]['body']['reference'], 'refunded_amount' => '10.00' );
webhook( 'refund.paid', $event );
webhook( 'refund.paid', $event );
same( count( wc_get_order( $id )->get_refunds() ), 1, 'A confirmed refund is recorded once' );
routes( $payable( $s ) + array( $post => array( 201, array( 'refund_id' => 'r2' . $s, 'status' => 'success' ) ) ) );
$gateway->request_bachs_refund( $id, '', 'rest' );
same( status_of( $id ), 'refunded', 'The remaining amount completes the refund' );

// WooCommerce's Refund button: one refund, linked, with stock returned.
list( $id, $s ) = make_order( true );
$before = $stock( $id );
routes( $payable( $s ) + array( $post => array( 201, array( 'refund_id' => 'n1' . $s, 'status' => 'processing' ) ) ) );
check( $gateway->can_refund_order( wc_get_order( $id ) ), 'The WooCommerce button is offered' );
$refund = $native( $id, 29, true );
check( $refund instanceof WC_Order_Refund, 'The WooCommerce button works' );
$sent = requests( $post );
same( isset( $sent[0]['body']['amount'] ), false, 'A full refund is sent as a full refund' );
same( $sent[0]['body']['reason'], 'Changed mind', 'The reason is sent' );
same( $stock( $id ), $before + 1, 'The item is restocked' );
same( status_of( $id ), 'refunded', 'The order is refunded' );
webhook( 'refund.paid', array( 'refund_id' => 'n1' . $s, 'charge_id' => 'ch_' . $s, 'reference' => $sent[0]['body']['reference'], 'refunded_amount' => '29.00' ) );
same( count( wc_get_order( $id )->get_refunds() ), 1, 'Confirmation does not record a second refund' );
same( (int) meta_of( $id, '_bachs_refund_local_id' ), $refund->get_id(), 'The refund is linked' );

// Bachs can confirm at once, and a second partial refund can follow.
list( $id, $s ) = make_order( true );
routes( $payable( $s ) + array( $post => array( 201, array( 'refund_id' => 'n2' . $s, 'status' => 'success' ) ) ) );
$native( $id, 9 );
$sent = requests( $post );
same( $sent[0]['body']['amount'], '9.00', 'A partial native refund sends its amount' );
routes( $payable( $s ) + array( $post => array( 201, array( 'refund_id' => 'n3' . $s, 'status' => 'success' ) ) ) );
$native( $id, 20 );
same( (float) wc_get_order( $id )->get_total_refunded(), 29.0, 'Two native refunds add up' );
same( count( wc_get_order( $id )->get_refunds() ), 2, 'Two native refunds make two records' );

// A refund that fails later is taken off the order without a new "completed" email.
list( $id, $s ) = make_order( true );
wc_get_order( $id )->update_status( 'completed' );
routes( $payable( $s ) + array( $post => array( 201, array( 'refund_id' => 'n4' . $s, 'status' => 'processing' ) ) ) );
$native( $id, 29 );
$sent = requests( $post );
$GLOBALS['bachs_test']['mail'] = array();
webhook( 'refund.failed', array( 'refund_id' => 'n4' . $s, 'charge_id' => 'ch_' . $s, 'reference' => $sent[0]['body']['reference'] ) );
same( count( wc_get_order( $id )->get_refunds() ), 0, 'A failed refund is removed' );
same( status_of( $id ), 'completed', 'The earlier status returns' );
contains( notes_of( $id ), 'was removed from this order', 'Staff are told' );
same( count( $GLOBALS['bachs_test']['mail'] ), 0, 'The customer gets no completed email' );
check( $gateway->can_refund_order( wc_get_order( $id ) ), 'The refund can be tried again' );

// A refusal or timeout leaves no WooCommerce refund behind.
list( $id, $s ) = make_order( true );
routes( $payable( $s ) + array( $post => array( 422, array( 'detail' => 'Refund window closed' ) ) ) );
$result = $native( $id, 29 );
check( is_wp_error( $result ), 'A refused refund is an error' );
contains( is_wp_error( $result ) ? $result->get_error_message() : '', 'Refund window closed', 'The reason is shown' );
same( count( wc_get_order( $id )->get_refunds() ), 0, 'A refused refund leaves no record' );
same( meta_of( $id, '_bachs_refund_status' ), 'failed', 'A refused refund can be corrected' );
routes( $payable( $s ) + array( $post => 'timeout', "GET /v1/refunds/by-charge/ch_$s" => array( 404, array( 'error_code' => 'NOT_FOUND' ) ) ) );
check( is_wp_error( $native( $id, 29 ) ), 'A timeout is an error' );
$first = requests( $post );
check( ! $gateway->can_refund_order( wc_get_order( $id ) ), 'An uncertain refund blocks a new one' );
$GLOBALS['bachs_test']['routes'][ $post ] = array( 201, array( 'refund_id' => 'n5' . $s, 'status' => 'success' ) );
$gateway->request_bachs_refund( $id );
$both = requests( $post );
same( $both[1]['body'], $first[0]['body'], 'The retry repeats the same request' );
same( (float) wc_get_order( $id )->get_total_refunded(), 29.0, 'The customer is refunded once' );

// Limits.
list( $id, $s ) = make_order( true );
routes( $payable( $s ) );
foreach ( array( '30', '0', 'abc' ) as $amount ) {
	check( is_wp_error( $gateway->request_bachs_refund( $id, $amount ) ), "Refund amount $amount is refused" );
}
set_meta( $id, array( '_bachs_settlement_currency' => 'NGN' ) );
check( is_wp_error( $native( $id, 5 ) ), 'A partial refund across currencies is refused' );
set_meta( $id, array( '_bachs_dispute_status' => 'needs_response' ) );
check( ! $gateway->can_refund_order( wc_get_order( $id ) ), 'A disputed order cannot be refunded' );
same( count( requests( $post ) ), 0, 'No refused refund reached Bachs' );
list( $id, $s ) = make_order( true );
routes( $payable( $s, array( 'currency' => 'USDT_TRC20' ) ) );
check( is_wp_error( $native( $id, 29 ) ), 'A crypto refund needs the panel' );
$lock = Bachs_Lock::acquire( 'refund_request_' . $id );
check( is_wp_error( $gateway->request_bachs_refund( $id, '5' ) ), 'A double click is refused' );
Bachs_Lock::release( $lock );

// Refunds made in the Bachs dashboard.
routes();
list( $id, $s ) = make_order( true );
webhook( 'refund.paid', array( 'refund_id' => 'd1' . $s, 'charge_id' => 'ch_' . $s, 'reference' => 'x' . $s, 'refunded_amount' => '7.00' ) );
same( (float) wc_get_order( $id )->get_total_refunded(), 7.0, 'A dashboard refund is recorded' );
foreach ( array( 'partially_refunded' => 0.0, 'refunded' => 29.0 ) as $status => $expected ) {
	list( $id, $s ) = make_order( true );
	set_meta( $id, array( '_bachs_settlement_currency' => 'NGN' ) );
	routes( $payable( $s, array( 'status' => $status ) ) );
	webhook( 'refund.paid', array( 'refund_id' => 'd2' . $s, 'charge_id' => 'ch_' . $s, 'reference' => 'x' . $s, 'refunded_amount' => '9000.00' ) );
	same( (float) wc_get_order( $id )->get_total_refunded(), $expected, "A foreign refund ($status) is recorded correctly" );
}

// The background check finds a payment whose webhook never came.
list( $id, $s )      = make_order();
list( $other, $s2 ) = make_order();
set_meta( $id, array( '_bachs_next_check' => time() - 5 ) );
set_meta( $other, array( '_bachs_next_check' => time() - 5 ) );
routes( array(
	"GET /v1/checkout-sessions/chk_$s"  => array( 200, array( 'status' => 'completed', 'charge' => array( 'charge_id' => 'ch_' . $s ) ) ),
	"GET /v1/payments/ch_$s"            => array( 200, payment( $s ) ),
	"GET /v1/checkout-sessions/chk_$s2" => array( 200, array( 'status' => 'open' ) ),
) );
call_private( 'Bachs_Reconciler', 'check', wc_get_order( $id ) );
call_private( 'Bachs_Reconciler', 'check', wc_get_order( $other ) );
same( status_of( $id ), 'processing', 'A missed payment is found' );
same( meta_of( $id, '_bachs_next_check' ), '', 'It is not checked again' );
same( status_of( $other ), 'pending', 'An unpaid order stays unpaid' );
check( (int) meta_of( $other, '_bachs_next_check' ) > time(), 'An unpaid order is checked later' );

finish( 'refunds' );
