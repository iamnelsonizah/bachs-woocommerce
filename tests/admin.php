<?php
/** Store staff: setup, settings, disputes, evidence, alerts, and every tools tab. */
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

wp_set_current_user( make_user() );
wp_get_current_user()->set_role( 'administrator' );
$tools = 'Bachs_Admin_Tools';
$api   = new Bachs_Api_Client();
$try   = static function ( $method, ...$arguments ) use ( $tools ) {
	return thrown_by( static function () use ( $tools, $method, $arguments ) { call_private( $tools, $method, ...$arguments ); } );
};
$render = static function ( $query ) use ( $tools ) {
	$_GET = array( 'page' => 'bachs-tools' ) + $query;
	ob_start();
	$tools::render_page();
	return ob_get_clean();
};

// Connection and webhook setup.
routes( array( 'GET /v1/payments' => array( 401, array( 'detail' => 'bad key' ) ) ) );
same( $try( 'handle_test_connection', $api ), 'Bachs_Api_Exception', 'A bad key is reported' );
routes( array( 'GET /v1/payments' => array( 200, array( 'items' => array() ) ) ) );
same( $try( 'handle_test_connection', $api ), '', 'A good key passes' );
add_filter( 'rest_url', static function () { return $GLOBALS['bachs_test']['rest_url']; } );
$GLOBALS['bachs_test']['rest_url'] = 'http://localhost/wp-json/bachs-wc/v1/webhook';
same( $try( 'handle_connect_webhook', $api ), 'InvalidArgumentException', 'A local address cannot be connected' );
$GLOBALS['bachs_test']['rest_url'] = 'https://shop.example.com/wp-json/bachs-wc/v1/webhook';
$path = '/v1/webhooks/endpoints';
routes( array( "GET $path" => array( 200, array( 'items' => array() ) ), "POST $path" => array( 201, array( 'endpoint_id' => 'we1', 'signing_secret' => 'whsec_new' ) ) ) );
same( $try( 'handle_connect_webhook', $api ), '', 'The webhook is connected' );
same( requests( "POST $path" )[0]['body']['event_types'], Bachs_Webhook_Status::EVENTS, 'Every event is requested' );
same( Bachs_Settings::webhook_secrets(), array( 'whsec_new' ), 'The secret is saved' );
routes( array( "GET $path" => array( 200, array( 'items' => array( array( 'endpoint_id' => 'we1', 'url' => $GLOBALS['bachs_test']['rest_url'], 'enabled' => true, 'event_types' => array( 'payout.paid' ) ) ) ) ), "GET $path/we1/secret" => array( 200, array( 'secret' => 'whsec_test' ) ), "PATCH $path/we1" => array( 200, array() ) ) );
$try( 'handle_connect_webhook', $api );
same( count( requests( "POST $path" ) ), 0, 'An existing webhook is reused' );
same( count( requests( "PATCH $path/we1" )[0]['body']['event_types'] ), count( Bachs_Webhook_Status::EVENTS ) + 1, 'New events are added to it' );

// Payout safety.
$key = call_private( $tools, 'payout_operation_transient_key' );
foreach ( array( 'refused' => array( 422, array( 'detail' => 'Low balance' ) ), 'uncertain' => 'timeout' ) as $case => $answer ) {
	set_transient( $key, array( 'x' => 1 ), 600 );
	routes( array( 'POST /v1/payouts' => $answer ) );
	$try( 'send_operation', static function () use ( $api ) { return $api->create_payout( array( 'a' => 1 ), 'key-1' ); }, $key );
	same( false === get_transient( $key ), 'refused' === $case, "A $case payout is handled safely" );
}
delete_transient( $key );

// Settings.
$gateway = new WC_Gateway_Bachs();
$save    = static function ( $changes ) use ( $gateway ) {
	$_POST = $changes + array( 'woocommerce_bachs_enabled' => 1, 'woocommerce_bachs_title' => 'Bachs', 'woocommerce_bachs_environment' => 'sandbox', 'woocommerce_bachs_checkout_presentation' => 'redirect' );
	$gateway->set_post_data( $_POST );
	$gateway->process_admin_options();
	return Bachs_Settings::all();
};
same( $save( array() )['sandbox_secret_key'], 'sk_sandbox_test', 'A blank key keeps the saved one' );
same( $save( array( 'woocommerce_bachs_sandbox_secret_key' => 'sk_live_wrong' ) )['sandbox_secret_key'], 'sk_sandbox_test', 'A key for the wrong environment is refused' );

// Dispute evidence comes from the order.
list( $id, $s ) = make_order( true );
$order = wc_get_order( $id );
$order->set_billing_address_1( '40 Yaba Road' );
$order->set_billing_city( 'Lagos' );
$order->set_billing_country( 'NG' );
$order->set_shipping_address_1( '1 Marina' );
$order->set_shipping_city( 'Lagos' );
$order->set_shipping_country( 'NG' );
$order->set_customer_ip_address( '203.0.113.9' );
$order->update_meta_data( '_wc_shipment_tracking_items', array( array( 'tracking_provider' => 'dhl', 'custom_tracking_provider' => '', 'tracking_number' => 'JD0146', 'date_shipped' => strtotime( '2026-12-20 12:00' ) ) ) );
$order->save();
$order->update_status( 'completed' );
$evidence = Bachs_Dispute_Evidence::from_order( wc_get_order( $id ) );
same( $evidence['customer_name'], 'Jane Doe', 'The name is filled in' );
same( $evidence['customer_email_address'], 'jane@example.test', 'The email is filled in' );
contains( $evidence['billing_address'], '40 Yaba Road, Lagos', 'The address is one readable line' );
contains( $evidence['product_description'], '1 × Test product', 'The items are listed' );
contains( $evidence['access_activity_log'], '203.0.113.9', 'The activity shows the IP address' );
contains( $evidence['notes'], 'dhl JD0146, shipped 2026-12-20', 'The tracking number is included' );
contains( $evidence['notes'], '1 Marina', 'The shipping address is included' );
same( $evidence['service_date'], wc_get_order( $id )->get_date_completed()->date( 'Y-m-d' ), 'The service date is the completion date' );

$dispute = array( 'dispute_id' => 'dsp_' . $s, 'charge_id' => 'ch_' . $s, 'status' => 'needs_response', 'is_response_editable' => true, 'evidence' => array() );
$show    = static function ( $evidence ) use ( $render, $dispute, $s ) {
	routes( array( 'GET /v1/disputes' => array( 200, array( 'items' => array(), 'total' => 0 ) ), "GET /v1/disputes/dsp_$s" => array( 200, array_merge( $dispute, array( 'evidence' => $evidence ) ) ) ) );
	return $render( array( 'tab' => 'disputes', 'dispute_id' => 'dsp_' . $s ) );
};
$html = $show( array() );
contains( $html, 'JD0146', 'The form suggests evidence' );
contains( $html, 'not saved yet', 'Suggestions are marked' );
check( false === strpos( $html, 'confirm_submit' ), 'Unsaved evidence cannot be submitted' );
$html = $show( array( 'customer_name' => 'Janet', 'notes' => 'My own notes' ) );
contains( $html, 'My own notes', 'Saved evidence is kept' );
check( false === strpos( $html, 'JD0146' ), 'Suggestions never replace saved evidence' );
contains( $html, 'confirm_submit', 'Saved evidence can be submitted' );
same( Bachs_Dispute_Evidence::find_order( array( 'dispute_id' => 'none', 'charge_id' => 'none' ), 'sandbox' ), null, 'An unknown dispute has no order' );
same( Bachs_Dispute_Evidence::find_order( $dispute, 'live' ), null, 'A live dispute does not use a Sandbox order' );

// Alerts.
$queued = static function ( $type ) {
	return array_values( array_filter( $GLOBALS['bachs_test']['alerts'], static function ( $alert ) use ( $type ) { return $type === $alert[0]; } ) );
};
$event = array( 'dispute_id' => 'dsp_' . $s, 'charge_id' => 'ch_' . $s, 'status' => 'needs_response', 'amount' => '29.00', 'currency' => 'USD', 'reason' => 'product_not_received', 'response_deadline_at' => '2027-01-05T00:00:00Z' );
webhook( 'dispute.created', $event );
webhook( 'dispute.created', $event );
same( count( $queued( 'dispute' ) ), 1, 'A dispute is announced once' );
contains( notes_of( $id ), 'disputed this payment', 'The order shows the dispute' );
webhook( 'dispute.won', array( 'dispute_id' => 'dsp_' . $s, 'charge_id' => 'ch_' . $s, 'status' => 'won' ) );
webhook( 'dispute.updated', array( 'dispute_id' => 'dsp_' . $s, 'charge_id' => 'ch_' . $s, 'status' => 'under_review' ) );
same( meta_of( $id, '_bachs_dispute_status' ), 'won', 'An outcome is final' );
webhook( 'payout.failed', array( 'withdrawal_id' => 'wd_' . $s, 'reference' => 'dec-2', 'amount' => '250.00', 'currency' => 'USD', 'error' => 'Account closed' ) );
same( count( $queued( 'payout' ) ), 1, 'A failed payout is announced' );
foreach ( array_merge( $queued( 'dispute' ), $queued( 'payout' ) ) as $alert ) {
	Bachs_Alerts::send( ...$alert );
}
$mail = array_slice( $GLOBALS['bachs_test']['mail'], -2 );
contains( $mail[0]['subject'], 'disputed a payment', 'The dispute email has a clear subject' );
contains( $mail[0]['message'], 'dsp_' . $s, 'It links to the dispute' );
contains( $mail[0]['message'], 'Sandbox', 'It says that this is a test' );
contains( $mail[1]['message'], 'Account closed', 'The payout email gives the reason' );
same( $mail[1]['to'], get_option( 'admin_email' ), 'It goes to the store by default' );

$GLOBALS['bachs_test']['options'] = array();
$reject = static function ( $minutes ) {
	$status = get_option( Bachs_Webhook_Status::OPTION, array() );
	foreach ( $status as $environment => $results ) {
		foreach ( $results as $result => $record ) {
			$status[ $environment ][ $result ]['time'] -= $minutes * 60;
		}
	}
	update_option( Bachs_Webhook_Status::OPTION, $status, false );
	webhook( 'collection.succeeded', array(), 'wrong' );
};
$reject( 0 );
same( count( $queued( 'webhook' ) ), 0, 'One rejected webhook is not an alarm' );
$reject( 5 );
same( count( $queued( 'webhook' ) ), 1, 'Repeated rejections are' );
$reject( 5 );
same( count( $queued( 'webhook' ) ), 1, 'Only one alert is sent a day' );
foreach ( WC()->mailer()->get_emails() as $key => $email ) {
	if ( $email instanceof Bachs_Alert_Email ) {
		same( get_class( $email ), $key, 'WooCommerce can tell the alert emails apart' );
		check( strlen( $email->get_content_plain() ) > 80 && strlen( $email->get_content_html() ) > 200, $email->id . ' has a preview' );
	}
}

// Every tab still renders when Bachs answers nothing useful.
foreach ( array( 'overview', 'products', 'subscriptions', 'disputes', 'payouts', 'virtual', 'checkout', 'portal' ) as $tab ) {
	routes();
	check( strlen( $render( array( 'tab' => $tab ) ) ) > 500, "The $tab tab renders" );
}

finish( 'admin' );
