<?php
/**
 * WooCommerce payment gateway for Bachs hosted checkout.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WC_Gateway_Bachs extends WC_Payment_Gateway {
	/** @var WC_Order_Refund|null Refund WooCommerce is creating in this request. */
	private static $native_refund = null;

	/**
	 * Set up gateway identity, merchant settings, and supported WooCommerce flows.
	 */
	public function __construct() {
		$this->id                 = 'bachs';
		$this->method_title       = __( 'Bachs', 'bachs-woocommerce' );
		$this->method_description = __( 'Accept payments through Bachs secure hosted checkout.', 'bachs-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array_merge( array( 'products', 'refunds' ), Bachs_Subscriptions::features() );
		$this->order_button_text  = __( 'Continue to Bachs', 'bachs-woocommerce' );

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled     = $this->get_option( 'enabled', 'no' );
		$this->title       = $this->get_option( 'title', __( 'Bachs', 'bachs-woocommerce' ) );
		$this->description = $this->get_option( 'description', __( 'You will complete payment on Bachs secure checkout, then return to this store.', 'bachs-woocommerce' ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
	}

	/**
	 * Define merchant-facing settings.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'checkout_section' => array(
				'title'       => __( 'Customer checkout', 'bachs-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Choose how Bachs appears during checkout and what customers see in the payment-method list.', 'bachs-woocommerce' ),
			),
			'enabled' => array(
				'title'   => __( 'Enable/Disable', 'bachs-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Bachs payments', 'bachs-woocommerce' ),
				'default' => 'no',
			),
			'title' => array(
				'title'       => __( 'Title', 'bachs-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Name shown to customers at checkout.', 'bachs-woocommerce' ),
				'default'     => __( 'Bachs', 'bachs-woocommerce' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Description', 'bachs-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Short instructions shown under the payment method.', 'bachs-woocommerce' ),
				'default'     => __( 'You will complete payment on Bachs secure checkout, then return to this store.', 'bachs-woocommerce' ),
			),
			'environment' => array(
				'title'       => __( 'Environment', 'bachs-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Use Sandbox until webhook delivery and order updates have been confirmed.', 'bachs-woocommerce' ),
				'default'     => 'sandbox',
				'options'     => array(
					'sandbox' => __( 'Sandbox', 'bachs-woocommerce' ),
					'live'    => __( 'Live', 'bachs-woocommerce' ),
				),
			),
			'checkout_presentation' => array(
				'title'       => __( 'Checkout presentation', 'bachs-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Hosted checkout redirects the customer to Bachs. Overlay checkout opens the same Bachs-hosted page in a modal.', 'bachs-woocommerce' ),
				'default'     => 'redirect',
				'options'     => array(
					'redirect' => __( 'Hosted checkout redirect', 'bachs-woocommerce' ),
					'overlay'  => __( 'Bachs overlay', 'bachs-woocommerce' ),
				),
			),
			'account_billing' => array(
				'title'       => __( 'Billing link', 'bachs-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Add a Billing link to My Account', 'bachs-woocommerce' ),
				'description' => __( 'Opens the Bachs customer portal, where customers manage Bachs subscriptions, invoices, and saved cards. They confirm their email address the first time. Needs the customers:read and customers:write permissions.', 'bachs-woocommerce' ),
				'default'     => 'no',
			),
			'sandbox_section' => array(
				'title'       => __( 'Sandbox credentials', 'bachs-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Use Sandbox credentials for test orders. Sandbox and Live credentials are stored separately.', 'bachs-woocommerce' ),
			),
			'sandbox_secret_key' => array(
				'title'       => __( 'Sandbox API key', 'bachs-woocommerce' ),
				'type'        => 'bachs_secret',
				'description' => __( 'Use a restricted sk_sandbox_ key with payments:write, payments:read, refunds:read, and refunds:write permissions. Add webhooks:read and webhooks:write to connect the webhook automatically, and customers:read and customers:write for subscriptions or the Billing link.', 'bachs-woocommerce' ),
			),
			'sandbox_webhook_secret' => array(
				'title'       => __( 'Sandbox webhook signing secret', 'bachs-woocommerce' ),
				'type'        => 'bachs_secret',
				'description' => __( 'Signing secret for the Sandbox webhook endpoint registered in Bachs.', 'bachs-woocommerce' ),
			),
			'sandbox_webhook_secret_previous' => array(
				'title'       => __( 'Previous Sandbox webhook secret', 'bachs-woocommerce' ),
				'type'        => 'bachs_secret',
				'description' => __( 'Optional previous secret during a Bachs webhook secret rotation. Remove it when the overlap period ends.', 'bachs-woocommerce' ),
			),
			'live_section' => array(
				'title'       => __( 'Live credentials', 'bachs-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Only add Live credentials after a successful Sandbox order and webhook check. Live payments require HTTPS.', 'bachs-woocommerce' ),
			),
			'live_secret_key' => array(
				'title'       => __( 'Live API key', 'bachs-woocommerce' ),
				'type'        => 'bachs_secret',
				'description' => __( 'Use a restricted sk_live_ key with payments:write, payments:read, refunds:read, and refunds:write permissions. Add webhooks:read and webhooks:write to connect the webhook automatically, and customers:read and customers:write for subscriptions or the Billing link.', 'bachs-woocommerce' ),
			),
			'live_webhook_secret' => array(
				'title'       => __( 'Live webhook signing secret', 'bachs-woocommerce' ),
				'type'        => 'bachs_secret',
				'description' => __( 'Signing secret for the Live webhook endpoint registered in Bachs.', 'bachs-woocommerce' ),
			),
			'live_webhook_secret_previous' => array(
				'title'       => __( 'Previous Live webhook secret', 'bachs-woocommerce' ),
				'type'        => 'bachs_secret',
				'description' => __( 'Optional previous secret during a Bachs webhook secret rotation. Remove it when the overlap period ends.', 'bachs-woocommerce' ),
			),
			'webhook_section' => array(
				'title'       => __( 'Webhook setup', 'bachs-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Use a separate webhook destination and signing secret for each Bachs environment.', 'bachs-woocommerce' ),
			),
			'webhook_url' => array(
				'title' => __( 'Webhook endpoint', 'bachs-woocommerce' ),
				'type'  => 'bachs_webhook_url',
			),
			'webhook_events' => array(
				'title' => __( 'Webhook events', 'bachs-woocommerce' ),
				'type'  => 'bachs_webhook_events',
			),
		);
	}

	/**
	 * Add the settings screen helpers to WooCommerce's own fields.
	 *
	 * @return void
	 */
	public function admin_options() {
		Bachs_Admin_Tools::enqueue_shared_assets();
		// Kept out of init_form_fields() because that also runs on every storefront checkout.
		$this->form_fields['checkout_section']['description'] .= ' <a href="' . esc_url( admin_url( 'admin.php?page=' . Bachs_Admin_Tools::PAGE_SLUG ) ) . '">' . esc_html__( 'Test the connection and finish setup in Bachs tools.', 'bachs-woocommerce' ) . '</a>';
		parent::admin_options();
	}

	/**
	 * Render a secret input without ever putting a saved secret back in HTML.
	 *
	 * @param string $key Setting key.
	 * @param array $data Field definition.
	 * @return string
	 */
	public function generate_bachs_secret_html( $key, $data ) {
		$constant = $this->constant_for_secret( $key );
		$label    = isset( $data['title'] ) ? $data['title'] : $key;
		$description = isset( $data['description'] ) ? $data['description'] : '';
		$saved    = defined( $constant ) || '' !== (string) $this->get_option( $key, '' );
		$notice   = defined( $constant )
			? __( 'Configured in wp-config.php; the dashboard value is ignored.', 'bachs-woocommerce' )
			: ( $saved ? __( 'A value is saved. Leave this field blank to keep it, or enter a new value to replace it.', 'bachs-woocommerce' ) : __( 'No value is saved yet.', 'bachs-woocommerce' ) );

		$html  = '<tr valign="top"><th scope="row" class="titledesc"><label for="woocommerce_bachs_settings_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td class="forminp">';
		if ( ! defined( $constant ) ) {
			$html .= '<input class="regular-text" type="password" autocomplete="new-password" value="" placeholder="' . esc_attr( $saved ? '••••••••••••' : '' ) . '" name="' . esc_attr( $this->get_field_key( $key ) ) . '" id="woocommerce_bachs_settings_' . esc_attr( $key ) . '" />';
			if ( $saved ) {
				$html .= ' <label class="bachs-secret-remove"><input type="checkbox" value="1" name="' . esc_attr( $this->get_field_key( $key ) . '_remove' ) . '" /> ' . esc_html__( 'Remove saved value', 'bachs-woocommerce' ) . '</label>';
			}
		} else {
			$html .= '<p><code>' . esc_html( $constant ) . '</code></p>';
		}
		$html .= '<p class="description">' . esc_html( $notice );
		if ( '' !== $description ) {
			$html .= ' ' . esc_html( $description );
		}
		$html .= '</p></td></tr>';

		return $html;
	}

	/**
	 * Preserve a stored secret when the merchant leaves its input blank.
	 *
	 * @param string $key Setting key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_bachs_secret_field( $key, $value ) {
		if ( defined( $this->constant_for_secret( $key ) ) ) {
			return (string) $this->get_option( $key, '' );
		}

		$value = trim( (string) wp_unslash( $value ) );
		if ( '' === $value ) {
			// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verified the settings nonce.
			$remove = isset( $_POST[ $this->get_field_key( $key ) . '_remove' ] );
			return $remove ? '' : (string) $this->get_option( $key, '' );
		}

		if ( strlen( $value ) > 4096 || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			WC_Admin_Settings::add_error( __( 'The value was not saved because it contains invalid characters or is too long.', 'bachs-woocommerce' ) );
			return (string) $this->get_option( $key, '' );
		}

		if ( 'sandbox_secret_key' === $key && 0 !== strpos( $value, 'sk_sandbox_' ) ) {
			WC_Admin_Settings::add_error( __( 'Sandbox API keys must start with sk_sandbox_.', 'bachs-woocommerce' ) );
			return (string) $this->get_option( $key, '' );
		}

		if ( 'live_secret_key' === $key && 0 !== strpos( $value, 'sk_live_' ) ) {
			WC_Admin_Settings::add_error( __( 'Live API keys must start with sk_live_.', 'bachs-woocommerce' ) );
			return (string) $this->get_option( $key, '' );
		}

		return $value;
	}

	/**
	 * Render the webhook destination for copying into Bachs.
	 *
	 * @param string $key Setting key.
	 * @param array $data Field definition.
	 * @return string
	 */
	public function generate_bachs_webhook_url_html( $key, $data ) {
		$url = rest_url( Bachs_Webhook_Controller::ROUTE_NAMESPACE . Bachs_Webhook_Controller::ROUTE );
		return '<tr valign="top"><th scope="row" class="titledesc">' . esc_html( $data['title'] ) . '</th><td class="forminp"><code id="bachs-webhook-url">' . esc_html( $url ) . '</code> <button type="button" class="button button-small" data-bachs-copy="bachs-webhook-url">' . esc_html__( 'Copy', 'bachs-woocommerce' ) . '</button><p class="description">' . esc_html__( 'Use this endpoint separately for Sandbox and Live. Your store must be publicly reachable over HTTPS for live payments.', 'bachs-woocommerce' ) . '</p></td></tr>';
	}

	/**
	 * Tell merchants which event types the gateway handles.
	 *
	 * @param string $key Setting key.
	 * @param array $data Field definition.
	 * @return string
	 */
	public function generate_bachs_webhook_events_html( $key, $data ) {
		$events = implode( ', ', Bachs_Webhook_Status::EVENTS );
		return '<tr valign="top"><th scope="row" class="titledesc">' . esc_html( $data['title'] ) . '</th><td class="forminp"><code>' . esc_html( $events ) . '</code><p class="description">' . esc_html__( 'Subscribe the endpoint to these events in the Bachs Developer Portal.', 'bachs-woocommerce' ) . '</p></td></tr>';
	}

	/**
	 * Check whether checkout is configured and safe to offer.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}

		return Bachs_Settings::is_ready_for_checkout();
	}

	/**
	 * Start the session on the server and redirect to hosted checkout or overlay.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'The order could not be loaded. Please try again.', 'bachs-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$is_subscription = Bachs_Subscriptions::is_subscription( $order );
		if ( ! $is_subscription && $order->is_paid() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		try {
			$session = Bachs_Order_Service::create_checkout_session( $order, new Bachs_Api_Client(), $this );
			if ( ! $is_subscription && 'overlay' === Bachs_Settings::checkout_presentation() ) {
				return array(
					'result'   => 'success',
					// `true` selects the receipt page, which opens the overlay. The default
					// URL would only ask the customer to choose a payment method again.
					'redirect' => $order->get_checkout_payment_url( true ),
				);
			}

			return array(
				'result'   => 'success',
				'redirect' => $session['checkout_url'],
			);
		} catch ( Bachs_Api_Exception $exception ) {
			$this->log_api_failure( 'checkout', $exception );
			if ( 'charge_in_progress' === $exception->get_error_code() ) {
				if ( Bachs_Order_Service::is_settled( wc_get_order( $order_id ) ) ) {
					return array( 'result' => 'success', 'redirect' => $this->get_return_url( $order ) );
				}
				wc_add_notice( $exception->getMessage(), 'error' );
				return array( 'result' => 'failure' );
			}
			wc_add_notice( __( 'Bachs checkout could not be started. Please try again or choose another payment method.', 'bachs-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
	}

	/**
	 * Show the description, and make test mode obvious before anyone pays.
	 *
	 * @return void
	 */
	public function payment_fields() {
		wp_enqueue_style( 'bachs-wc-checkout', BACHS_WC_URL . 'assets/css/checkout.css', array(), BACHS_WC_VERSION );
		echo '<div class="bachs-wc-content">';
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
		if ( Bachs_Subscriptions::is_subscription_checkout() ) {
			echo '<p>' . esc_html( Bachs_Subscriptions::consent_text() ) . '</p>';
		}
		if ( 'sandbox' === Bachs_Settings::environment() ) {
			echo '<p class="bachs-wc-test-note"><span class="bachs-wc-test-badge" style="margin-left:0">' . esc_html__( 'Test mode', 'bachs-woocommerce' ) . '</span> ' . esc_html__( 'No real money will be taken.', 'bachs-woocommerce' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Render the page that opens the Bachs overlay for an order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return void
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			echo '<p>' . esc_html__( 'The order could not be loaded.', 'bachs-woocommerce' ) . '</p>';
			return;
		}

		wp_enqueue_style( 'bachs-wc-checkout', BACHS_WC_URL . 'assets/css/checkout.css', array(), BACHS_WC_VERSION );
		$pay_url      = $order->get_checkout_payment_url();
		$checkout_url = (string) $order->get_meta( Bachs_Order_Service::META_CHECKOUT_URL, true );
		$expires_at   = strtotime( (string) $order->get_meta( Bachs_Order_Service::META_CHECKOUT_EXPIRES, true ) );

		echo '<div class="bachs-wc-overlay" id="bachs-wc-overlay" data-state="idle">';
		echo '<p class="bachs-wc-overlay__total">' . wp_kses_post( $order->get_formatted_order_total() ) . '</p>';
		/* translators: %s: order number. */
		echo '<p class="bachs-wc-overlay__order">' . esc_html( sprintf( __( 'Order %s', 'bachs-woocommerce' ), $order->get_order_number() ) ) . '</p>';

		if ( '' === $checkout_url || ! $expires_at || $expires_at <= time() ) {
			echo '<p role="status">' . esc_html__( 'This payment session has expired. If you already sent a bank transfer, wait for our confirmation email before paying again.', 'bachs-woocommerce' ) . '</p>';
			echo '<a class="button alt" href="' . esc_url( $pay_url ) . '">' . esc_html__( 'Start payment again', 'bachs-woocommerce' ) . '</a></div>';
			return;
		}

		wp_register_script( 'bachs-checkout-sdk', 'https://checkout.bachs.io/bachs.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters -- Bachs hosts and versions this file.
		wp_register_script( 'bachs-wc-overlay', BACHS_WC_URL . 'assets/js/overlay-checkout.js', array( 'bachs-checkout-sdk' ), BACHS_WC_VERSION, true );
		wp_localize_script(
			'bachs-wc-overlay',
			'BachsWooCheckout',
			array(
				'checkoutUrl' => $checkout_url,
				'returnUrl'   => $this->get_return_url( $order ),
				'messages'    => array(
					'completed'  => __( 'Payment received. Taking you to your order…', 'bachs-woocommerce' ),
					'failed'     => __( 'That payment did not go through. You can try again or use another method.', 'bachs-woocommerce' ),
					'expired'    => __( 'This payment session has expired. If you already sent a bank transfer, wait for our confirmation email before paying again.', 'bachs-woocommerce' ),
					'closed'     => __( 'Your order is saved. Continue when you are ready to pay.', 'bachs-woocommerce' ),
					'error'      => __( 'The payment window could not open. Use the full payment page instead.', 'bachs-woocommerce' ),
					'loading'    => __( 'Opening secure checkout…', 'bachs-woocommerce' ),
					'opened'     => __( 'Complete your payment in the Bachs window.', 'bachs-woocommerce' ),
					'not_loaded' => __( 'The payment window could not load. Use the full payment page instead.', 'bachs-woocommerce' ),
				),
			)
		);
		wp_enqueue_script( 'bachs-wc-overlay' );

		echo '<p id="bachs-wc-overlay-status" role="status" aria-live="polite">' . esc_html__( 'Continue to Bachs secure checkout to pay for your order.', 'bachs-woocommerce' ) . '</p>';
		echo '<button type="button" class="button alt" id="bachs-wc-overlay-open">' . esc_html__( 'Continue to payment', 'bachs-woocommerce' ) . '</button>';
		echo '<a class="button alt" id="bachs-wc-overlay-retry" href="' . esc_url( $pay_url ) . '" hidden>' . esc_html__( 'Start payment again', 'bachs-woocommerce' ) . '</a>';
		echo '<br><a class="bachs-wc-overlay__alternative" id="bachs-wc-overlay-hosted" href="' . esc_url( $checkout_url ) . '">' . esc_html__( 'Use the full payment page instead', 'bachs-woocommerce' ) . '</a>';
		echo '</div>';
	}

	/**
	 * Show WooCommerce's own Refund button only while Bachs can take a refund.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public function can_refund_order( $order ) {
		return parent::can_refund_order( $order ) && self::is_refund_open( $order ) && 'requesting' !== (string) $order->get_meta( Bachs_Order_Service::META_REFUND_STATUS, true );
	}

	/**
	 * Check whether an order's state allows a refund through Bachs.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_refund_open( $order ) {
		return Bachs_Order_Service::is_settled( $order )
			&& '' !== (string) $order->get_meta( Bachs_Order_Service::META_CHARGE_ID, true )
			&& ! in_array( (string) $order->get_meta( Bachs_Order_Service::META_DISPUTE_STATUS, true ), array( 'needs_response', 'under_review', 'lost' ), true )
			&& ! in_array( (string) $order->get_meta( Bachs_Order_Service::META_REFUND_STATUS, true ), array( 'recording', 'processing' ), true );
	}

	/**
	 * Keep the refund WooCommerce is about to save, so process_refund() can link it.
	 *
	 * @param WC_Order_Refund $refund Refund being created.
	 * @param array           $args Refund arguments.
	 * @return void
	 */
	public static function remember_native_refund( $refund, $args = array() ) {
		self::$native_refund = ! empty( $args['refund_payment'] ) ? $refund : null;
	}

	/**
	 * Send a refund made with WooCommerce's own Refund button.
	 *
	 * WooCommerce has already saved its refund and deletes it when this returns an
	 * error. Bachs may still fail the refund later, which removes it again.
	 *
	 * @param int        $order_id Order ID.
	 * @param float|null $amount Refund amount.
	 * @param string     $reason Reason.
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order  = wc_get_order( $order_id );
		$native = self::$native_refund;
		self::$native_refund = null;
		if ( ! $order || ! $native instanceof WC_Order_Refund || $native->get_parent_id() !== (int) $order_id || ! $native->get_id() ) {
			return new WP_Error( 'bachs_refund_unlinked', __( 'WooCommerce did not say which refund this is. Use the Bachs payment panel on the order instead.', 'bachs-woocommerce' ) );
		}
		if ( ! $this->can_refund_order( $order ) ) {
			return new WP_Error( 'bachs_refund_unavailable', __( 'Bachs cannot take a refund for this order now. See the Bachs payment panel for its state.', 'bachs-woocommerce' ) );
		}
		$result = $this->request_bachs_refund( $order_id, wc_format_decimal( $amount, wc_get_price_decimals() ), (string) $reason, '', $native );
		if ( is_wp_error( $result ) ) {
			// WooCommerce deletes its refund next, so nothing may point to it.
			$order = wc_get_order( $order_id );
			$order->delete_meta_data( Bachs_Order_Service::META_REFUND_NATIVE_ID );
			$order->delete_meta_data( Bachs_Order_Service::META_REFUND_OLD_STATUS );
			$order->save();
		}
		return $result;
	}

	/**
	 * Request a provider refund from the order screen.
	 *
	 * Bachs refunds settle asynchronously. From the Bachs panel, WooCommerce
	 * records the refund once Bachs confirms it. From WooCommerce's own Refund
	 * button, the record already exists and is passed in.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @param string|null $amount Requested partial amount, or empty for full refund.
	 * @param string $reason Merchant reason.
	 * @param string $refund_address Optional crypto refund destination.
	 * @param WC_Order_Refund|null $native Refund already saved by WooCommerce.
	 * @return bool|WP_Error
	 */
	public function request_bachs_refund( $order_id, $amount = '', $reason = '', $refund_address = '', $native = null ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'bachs_order_missing', __( 'The WooCommerce order could not be loaded.', 'bachs-woocommerce' ) );
		}

		// A double click must never start two refunds with different idempotency keys.
		$lock = Bachs_Lock::acquire( 'refund_request_' . $order->get_id() );
		if ( false === $lock ) {
			return new WP_Error( 'bachs_refund_in_progress', __( 'A refund request for this order is already being sent.', 'bachs-woocommerce' ) );
		}

		try {
			return $this->send_refund_request( wc_get_order( $order->get_id() ), $amount, $reason, $refund_address, $native );
		} catch ( Bachs_Api_Exception $exception ) {
			$this->log_api_failure( 'refund', $exception );
			return $this->refund_api_error( $order->get_id(), $exception );
		} catch ( Throwable $exception ) {
			wc_get_logger()->error( 'Refund state update failed (' . get_class( $exception ) . ').', array( 'source' => 'bachs-woocommerce' ) );
			return new WP_Error( 'bachs_refund_state_failed', __( 'Bachs returned a refund state that WooCommerce could not record. Reconcile the order with Bachs before retrying.', 'bachs-woocommerce' ) );
		} finally {
			Bachs_Lock::release( $lock );
		}
	}

	/**
	 * Turn a failed refund call into the right next step for staff.
	 *
	 * A refusal means nothing was created, so the form is unlocked for a corrected
	 * request. After a timeout or 5xx the original request and key are kept.
	 *
	 * @param int                 $order_id WooCommerce order ID.
	 * @param Bachs_Api_Exception $exception API failure.
	 * @return WP_Error
	 */
	private function refund_api_error( $order_id, $exception ) {
		if ( ! $exception->is_definitive_rejection() ) {
			return new WP_Error( 'bachs_refund_request_failed', __( 'Bachs could not confirm the refund request. Retry from the order; the original request is checked first, so the customer is not refunded twice.', 'bachs-woocommerce' ) );
		}

		$order = wc_get_order( $order_id );
		if ( $order && 'requesting' === (string) $order->get_meta( Bachs_Order_Service::META_REFUND_STATUS, true ) ) {
			$order->update_meta_data( Bachs_Order_Service::META_REFUND_STATUS, 'failed' );
			$order->save();
		}
		$message = __( 'Bachs refused the refund request. No money was returned.', 'bachs-woocommerce' );
		return new WP_Error( 'bachs_refund_refused', '' === $exception->get_detail() ? $message : $message . ' ' . $exception->get_detail() );
	}

	/**
	 * Validate and send a new refund, or safely repeat an uncertain one.
	 *
	 * @param WC_Order    $order Fresh WooCommerce order.
	 * @param string|null $amount Requested amount, or empty for everything left.
	 * @param string      $reason Merchant reason.
	 * @param string      $refund_address Optional crypto refund destination.
	 * @param WC_Order_Refund|null $native Refund already saved by WooCommerce.
	 * @return bool|WP_Error
	 * @throws Bachs_Api_Exception When the API request fails.
	 */
	private function send_refund_request( $order, $amount, $reason, $refund_address, $native ) {
		$charge_id = (string) $order->get_meta( Bachs_Order_Service::META_CHARGE_ID, true );
		if ( '' === $charge_id ) {
			return new WP_Error( 'bachs_charge_missing', __( 'The Bachs charge ID is missing for this order.', 'bachs-woocommerce' ) );
		}

		$refund_address = trim( (string) $refund_address );
		if ( strlen( $refund_address ) > 255 || preg_match( '/[\x00-\x1F\x7F]/', $refund_address ) ) {
			return new WP_Error( 'bachs_refund_address_invalid', __( 'The crypto refund wallet address is invalid or too long.', 'bachs-woocommerce' ) );
		}

		$current_status = (string) $order->get_meta( Bachs_Order_Service::META_REFUND_STATUS, true );
		if ( in_array( $current_status, array( 'recording', 'processing' ), true ) ) {
			return new WP_Error( 'bachs_refund_exists', __( 'Bachs is still processing a refund for this payment. Wait for its result before requesting another.', 'bachs-woocommerce' ) );
		}

		$api = Bachs_Order_Service::client_for( $order );
		if ( 'requesting' === $current_status ) {
			return $this->retry_refund_request( $order, $api, $charge_id );
		}

		$payment = $api->retrieve_payment( $charge_id );
		if ( ! isset( $payment['is_refundable'] ) || true !== $payment['is_refundable'] ) {
			return new WP_Error( 'bachs_not_refundable', __( 'Bachs reports that this payment cannot be refunded. Some payment methods take only one refund, and disputed payments cannot be refunded.', 'bachs-woocommerce' ) );
		}

		$decimals    = wc_get_price_decimals();
		$full_amount = wc_format_decimal( $order->get_total(), $decimals );
		// WooCommerce has already counted its own new refund, so add it back.
		$remaining   = wc_format_decimal( (float) $order->get_remaining_refund_amount() + ( $native ? (float) $native->get_amount() : 0 ), $decimals );
		$raw_amount  = trim( (string) $amount );
		$amount_text = '' === $raw_amount ? $remaining : self::normalize_decimal( $raw_amount );
		if ( false === $amount_text || ! self::is_positive_decimal( $amount_text ) ) {
			return new WP_Error( 'bachs_refund_amount_invalid', __( 'Enter a refund amount greater than zero, using no more decimal places than the store currency allows.', 'bachs-woocommerce' ) );
		}
		if ( ! self::decimal_is_less_than_or_equal( $amount_text, $remaining ) ) {
			return new WP_Error( 'bachs_refund_amount_too_large', __( 'The refund amount cannot exceed the amount left to refund on this order.', 'bachs-woocommerce' ) );
		}

		$payload    = array( 'charge_id' => $charge_id );
		$is_partial = ! self::decimal_values_match( $amount_text, $full_amount );
		if ( self::payment_requires_crypto_refund_address( $payment ) ) {
			// Bachs always returns the whole of a crypto payment.
			if ( $is_partial ) {
				return new WP_Error( 'bachs_crypto_partial_refund', __( 'Crypto payments can only be refunded in full. Leave the amount blank.', 'bachs-woocommerce' ) );
			}
			if ( '' === $refund_address ) {
				return new WP_Error( 'bachs_crypto_refund_address_required', __( 'This was a crypto payment. Refund it from the Bachs payment panel, where you can enter the customer’s wallet address.', 'bachs-woocommerce' ) );
			}
			$payload['refund_address'] = $refund_address;
		}
		if ( $is_partial ) {
			// Bachs reads `amount` in the settlement currency, so 5000 NGN must not become 5000 USD.
			if ( self::settlement_currency( $order ) !== strtoupper( $order->get_currency() ) ) {
				return new WP_Error( 'bachs_refund_currency_mismatch', __( 'A partial refund cannot be sent from here because Bachs may have settled this payment in a different currency from the order. Refund the full amount, or make the partial refund with Bachs directly.', 'bachs-woocommerce' ) );
			}
			$payload['amount'] = $amount_text;
		}
		$clean_reason = sanitize_textarea_field( $reason );
		if ( '' !== $clean_reason ) {
			$payload['reason'] = function_exists( 'mb_substr' ) ? mb_substr( $clean_reason, 0, 500 ) : substr( $clean_reason, 0, 500 );
		}

		// Save the exact request before sending it, so a timeout can be repeated safely.
		$attempt                    = str_replace( '-', '', wp_generate_uuid4() );
		$payload['reference']       = 'wc-refund-' . $order->get_id() . '-' . substr( $attempt, 0, 18 );
		$payload['idempotency_key'] = 'wc-refund-' . $order->get_id() . '-' . $attempt;
		$order->update_meta_data( Bachs_Order_Service::META_REFUND_REFERENCE, $payload['reference'] );
		$order->update_meta_data( Bachs_Order_Service::META_REFUND_IDEMPOTENCY, $payload['idempotency_key'] );
		$order->update_meta_data( Bachs_Order_Service::META_REFUND_AMOUNT, $amount_text );
		$order->update_meta_data( Bachs_Order_Service::META_REFUND_REASON, isset( $payload['reason'] ) ? $payload['reason'] : '' );
		$order->update_meta_data( Bachs_Order_Service::META_REFUND_PARTIAL, $is_partial ? 'yes' : 'no' );
		$order->update_meta_data( Bachs_Order_Service::META_REFUND_STATUS, 'requesting' );
		$order->update_meta_data( Bachs_Order_Service::META_NEXT_CHECK, time() + 10 * MINUTE_IN_SECONDS );
		$order->delete_meta_data( Bachs_Order_Service::META_REFUND_ID );
		$order->delete_meta_data( Bachs_Order_Service::META_REFUND_LOCAL_ID );
		$order->delete_meta_data( Bachs_Order_Service::META_REFUND_FINGERPRINT );
		if ( $native ) {
			$native->update_meta_data( '_bachs_refund_reference', $payload['reference'] );
			$native->save();
			$order->update_meta_data( Bachs_Order_Service::META_REFUND_NATIVE_ID, $native->get_id() );
			$order->update_meta_data( Bachs_Order_Service::META_REFUND_OLD_STATUS, $order->get_status() );
		} else {
			$order->delete_meta_data( Bachs_Order_Service::META_REFUND_NATIVE_ID );
			$order->delete_meta_data( Bachs_Order_Service::META_REFUND_OLD_STATUS );
		}
		if ( isset( $payload['refund_address'] ) ) {
			$order->update_meta_data( Bachs_Order_Service::META_REFUND_ADDRESS, $refund_address );
		} else {
			$order->delete_meta_data( Bachs_Order_Service::META_REFUND_ADDRESS );
		}
		$order->save();

		return $this->persist_refund_response( $order, $api->create_refund( $payload ) );
	}

	/**
	 * Resolve a refund request whose first response never arrived.
	 *
	 * @param WC_Order         $order WooCommerce order.
	 * @param Bachs_Api_Client $api Bachs API client.
	 * @param string           $charge_id Bachs charge ID.
	 * @return bool|WP_Error
	 * @throws Bachs_Api_Exception When the API request fails.
	 */
	private function retry_refund_request( $order, $api, $charge_id ) {
		// Check provider state first, because Bachs remembers idempotency keys for
		// only 24 hours.
		try {
			$existing  = $api->retrieve_refund_by_charge( $charge_id );
			$refund_id = isset( $existing['refund_id'] ) && is_scalar( $existing['refund_id'] ) ? (string) $existing['refund_id'] : '';
			$reference = isset( $existing['reference'] ) && is_scalar( $existing['reference'] ) ? (string) $existing['reference'] : '';
			if ( Bachs_Order_Service::is_tracked_refund( $order, $refund_id, $reference ) ) {
				return $this->persist_refund_response( $order, $existing );
			}
			$known_failure = isset( $existing['status'] ) && 'failed' === strtolower( (string) $existing['status'] );
			if ( ! $known_failure && ! Bachs_Order_Service::find_local_refund( $order, $refund_id, $reference ) ) {
				Bachs_Order_Service::apply_refund_record( $order, $existing );
				return new WP_Error( 'bachs_refund_other_exists', __( 'Bachs has a different refund on this payment, probably made in the Bachs dashboard. Review it before sending another.', 'bachs-woocommerce' ) );
			}
		} catch ( Bachs_Api_Exception $exception ) {
			if ( 'not_found' !== $exception->get_error_code() ) {
				if ( $exception->is_definitive_rejection() ) {
					// A refused lookup says nothing about the original refund, so keep it uncertain.
					return new WP_Error( 'bachs_refund_lookup_refused', __( 'Bachs did not allow the refund lookup. Give the API key the refunds:read permission, then retry.', 'bachs-woocommerce' ) );
				}
				throw $exception;
			}
		}

		$reference   = (string) $order->get_meta( Bachs_Order_Service::META_REFUND_REFERENCE, true );
		$idempotency = (string) $order->get_meta( Bachs_Order_Service::META_REFUND_IDEMPOTENCY, true );
		if ( '' === $reference || '' === $idempotency ) {
			return new WP_Error( 'bachs_refund_retry_missing_key', __( 'The original refund request key is missing. Reconcile the order with Bachs before creating a new request.', 'bachs-woocommerce' ) );
		}

		$payload      = array( 'charge_id' => $charge_id );
		$saved_amount = (string) $order->get_meta( Bachs_Order_Service::META_REFUND_AMOUNT, true );
		$partial      = (string) $order->get_meta( Bachs_Order_Service::META_REFUND_PARTIAL, true );
		$address      = (string) $order->get_meta( Bachs_Order_Service::META_REFUND_ADDRESS, true );
		$saved_reason = (string) $order->get_meta( Bachs_Order_Service::META_REFUND_REASON, true );
		// Requests saved before 0.4.0 have no partial flag, so compare amounts instead.
		if ( 'yes' === $partial || ( '' === $partial && '' !== $saved_amount && ! self::decimal_values_match( $saved_amount, wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) ) ) ) {
			$payload['amount'] = $saved_amount;
		}
		if ( '' !== $address ) {
			$payload['refund_address'] = $address;
		}
		if ( '' !== $saved_reason ) {
			$payload['reason'] = $saved_reason;
		}
		$payload['reference']       = $reference;
		$payload['idempotency_key'] = $idempotency;
		return $this->persist_refund_response( $order, $api->create_refund( $payload ) );
	}

	/**
	 * Return the currency Bachs settled a payment in, when it is certain.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string Currency code, or an empty string when unknown.
	 */
	private static function settlement_currency( $order ) {
		$currency = strtoupper( (string) $order->get_meta( Bachs_Order_Service::META_SETTLEMENT_CURRENCY, true ) );
		// Every Bachs account holds USD, so a USD price always settles in USD.
		return '' === $currency && 'USD' === strtoupper( $order->get_currency() ) ? 'USD' : $currency;
	}

	/**
	 * Detect whether a payment needs a destination for a crypto refund.
	 *
	 * Bachs represents some crypto currencies with a network suffix and others
	 * with a ticker. Payment method details are checked as a fallback because a
	 * crypto payment can be denominated in a fiat settlement currency.
	 *
	 * @param array $payment Bachs payment response.
	 * @return bool
	 */
	private static function payment_requires_crypto_refund_address( $payment ) {
		$currency = isset( $payment['currency'] ) && is_scalar( $payment['currency'] ) ? strtoupper( (string) $payment['currency'] ) : '';
		if ( preg_match( '/^(BTC|ETH|SOL|BNB|USDC|USDT)(?:_[A-Z0-9]+)?$/', $currency ) || ( '' !== $currency && ! preg_match( '/^[A-Z]{3}$/', $currency ) ) ) {
			return true;
		}

		$method_values = array();
		foreach ( array( 'payment_method', 'payment_method_type', 'method' ) as $key ) {
			if ( isset( $payment[ $key ] ) && is_scalar( $payment[ $key ] ) ) {
				$method_values[] = strtolower( (string) $payment[ $key ] );
			}
		}
		if ( isset( $payment['payment_method_details'] ) && is_array( $payment['payment_method_details'] ) ) {
			foreach ( $payment['payment_method_details'] as $detail_key => $value ) {
				if ( false !== strpos( strtolower( (string) $detail_key ), 'crypto' ) ) {
					return true;
				}
				if ( is_scalar( $value ) ) {
					$method_values[] = strtolower( (string) $value );
				}
			}
		}

		foreach ( $method_values as $method ) {
			if ( false !== strpos( $method, 'crypto' ) || false !== strpos( $method, 'stablecoin' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Apply the provider's refund state and create a local record after success.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array $refund Bachs refund response.
	 * @return bool|WP_Error
	 */
	private function persist_refund_response( $order, $refund ) {
		$refund_status = isset( $refund['status'] ) && is_scalar( $refund['status'] ) ? strtolower( sanitize_text_field( $refund['status'] ) ) : 'processing';
		if ( ! in_array( $refund_status, array( 'processing', 'success', 'failed' ), true ) ) {
			$refund_status = 'processing';
		}

		$refund['status'] = $refund_status;
		if ( empty( $refund['reference'] ) ) {
			// This answers the order's own request, so link it even when Bachs omits the reference.
			$refund['reference'] = (string) wc_get_order( $order->get_id() )->get_meta( Bachs_Order_Service::META_REFUND_REFERENCE, true );
		}
		Bachs_Order_Service::apply_refund_record( $order, $refund );

		if ( 'failed' === $refund_status ) {
			return new WP_Error( 'bachs_refund_failed', __( 'Bachs could not complete the refund. No money was returned.', 'bachs-woocommerce' ) );
		}

		return true;
	}

	/**
	 * Map a secret field to its optional wp-config.php constant.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private function constant_for_secret( $key ) {
		$constants = array(
			'sandbox_secret_key'              => 'BACHS_WC_SANDBOX_SECRET_KEY',
			'live_secret_key'                 => 'BACHS_WC_LIVE_SECRET_KEY',
			'sandbox_webhook_secret'          => 'BACHS_WC_SANDBOX_WEBHOOK_SECRET',
			'sandbox_webhook_secret_previous' => 'BACHS_WC_SANDBOX_WEBHOOK_SECRET_PREVIOUS',
			'live_webhook_secret'             => 'BACHS_WC_LIVE_WEBHOOK_SECRET',
			'live_webhook_secret_previous'    => 'BACHS_WC_LIVE_WEBHOOK_SECRET_PREVIOUS',
		);
		return isset( $constants[ $key ] ) ? $constants[ $key ] : '';
	}

	/**
	 * Keep local validation of amount strings free from floating-point math.
	 *
	 * @param string $amount Decimal amount.
	 * @return bool
	 */
	private static function is_positive_decimal( $amount ) {
		return preg_match( '/^\d+(?:\.\d+)?$/', $amount ) && '' !== ltrim( str_replace( '.', '', $amount ), '0' );
	}

	/**
	 * Compare decimal amount strings at WooCommerce's configured precision.
	 *
	 * @param string $left First amount.
	 * @param string $right Second amount.
	 * @return bool
	 */
	private static function decimal_values_match( $left, $right ) {
		$left_normalized  = self::normalize_decimal( $left );
		$right_normalized = self::normalize_decimal( $right );
		return false !== $left_normalized && false !== $right_normalized && $left_normalized === $right_normalized;
	}

	/**
	 * Compare non-negative decimal strings without floating-point conversion.
	 *
	 * @param string $left First value.
	 * @param string $right Second value.
	 * @return bool
	 */
	private static function decimal_is_less_than_or_equal( $left, $right ) {
		$left_value  = self::normalize_decimal( $left );
		$right_value = self::normalize_decimal( $right );
		if ( false === $left_value || false === $right_value ) {
			return false;
		}

		$left_parts  = explode( '.', $left_value, 2 );
		$right_parts = explode( '.', $right_value, 2 );
		if ( strlen( $left_parts[0] ) !== strlen( $right_parts[0] ) ) {
			return strlen( $left_parts[0] ) < strlen( $right_parts[0] );
		}
		if ( $left_parts[0] !== $right_parts[0] ) {
			return strcmp( $left_parts[0], $right_parts[0] ) < 0;
		}
		$left_decimals  = isset( $left_parts[1] ) ? $left_parts[1] : '';
		$right_decimals = isset( $right_parts[1] ) ? $right_parts[1] : '';
		return strcmp( $left_decimals, $right_decimals ) <= 0;
	}

	/**
	 * Normalize a non-negative decimal at the store currency precision.
	 *
	 * Extra trailing zeroes are accepted, while extra non-zero digits are
	 * rejected instead of being silently rounded.
	 *
	 * @param string|float $amount Decimal input.
	 * @return string|false
	 */
	private static function normalize_decimal( $amount ) {
		$amount = trim( (string) $amount );
		if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $amount ) ) {
			return false;
		}

		$precision = wc_get_price_decimals();
		$parts = explode( '.', $amount, 2 );
		$whole = ltrim( $parts[0], '0' );
		$whole = '' === $whole ? '0' : $whole;
		$decimals = isset( $parts[1] ) ? $parts[1] : '';
		if ( strlen( $decimals ) > $precision ) {
			$extra_decimals = substr( $decimals, $precision );
			if ( '' !== trim( $extra_decimals, '0' ) ) {
				return false;
			}
			$decimals = substr( $decimals, 0, $precision );
		}

		return 0 === $precision ? $whole : $whole . '.' . str_pad( $decimals, $precision, '0' );
	}

	/**
	 * Log only provider status and error code, never credentials or payloads.
	 *
	 * @param string $operation Operation name.
	 * @param Bachs_Api_Exception $exception API exception.
	 * @return void
	 */
	private function log_api_failure( $operation, $exception ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				sprintf( '%s request failed (HTTP %d, code %s).', $operation, $exception->get_http_status(), $exception->get_error_code() ),
				array( 'source' => 'bachs-woocommerce' )
			);
		}
	}
}
