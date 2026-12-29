<?php
/**
 * Asynchronous refund controls for Bachs orders in both WooCommerce order UIs.
 *
 * A WooCommerce refund record is created only when Bachs confirms the refund,
 * avoiding an order that appears refunded while the provider request is pending.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Admin_Refund_Panel {
	/** ID of the refund form, which is printed outside the order form. */
	const FORM_ID = 'bachs-refund-form';

	/** @var int Order whose refund form must be printed in the footer. */
	private static $form_order_id = 0;

	/**
	 * Register the classic and HPOS order meta boxes and admin form handler.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_boxes' ), 10, 2 );
		add_action( 'admin_footer', array( __CLASS__, 'print_form' ) );
		add_action( 'admin_post_bachs_request_refund', array( __CLASS__, 'handle_request' ) );
		add_action( 'admin_notices', array( __CLASS__, 'show_notice' ) );
	}

	/**
	 * Add the panel to Bachs orders only, on both order storage engines.
	 *
	 * @param string           $screen_id Post type or screen ID.
	 * @param WP_Post|WC_Order $object Post or order being edited.
	 * @return void
	 */
	public static function register_meta_boxes( $screen_id, $object = null ) {
		$screens = array( 'shop_order', function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'woocommerce_page_wc-orders' );
		if ( ! in_array( $screen_id, $screens, true ) ) {
			return;
		}
		$order = $object instanceof WC_Order ? $object : wc_get_order( $object instanceof WP_Post ? $object->ID : 0 );
		if ( ! $order instanceof WC_Order || 'bachs' !== $order->get_payment_method() ) {
			return;
		}
		Bachs_Admin_Tools::enqueue_shared_assets();
		add_meta_box( 'bachs_wc_payment_panel', __( 'Bachs payment', 'bachs-woocommerce' ), array( __CLASS__, 'render' ), $screen_id, 'side', 'high' );
	}

	/**
	 * Render payment details and the asynchronous refund request fields.
	 *
	 * @param WP_Post|WC_Order $object Post or order being edited.
	 * @return void
	 */
	public static function render( $object ) {
		$order = $object instanceof WC_Order ? $object : wc_get_order( $object instanceof WP_Post ? $object->ID : 0 );
		if ( ! $order instanceof WC_Order || ! self::can_refund( $order->get_id() ) ) {
			return;
		}

		$charge_id     = (string) $order->get_meta( Bachs_Order_Service::META_CHARGE_ID, true );
		$checkout_id   = (string) $order->get_meta( Bachs_Order_Service::META_CHECKOUT_ID, true );
		$environment   = (string) $order->get_meta( Bachs_Order_Service::META_CHECKOUT_ENVIRONMENT, true );
		$method        = (string) $order->get_meta( Bachs_Order_Service::META_PAYMENT_METHOD, true );
		$refund_status = (string) $order->get_meta( Bachs_Order_Service::META_REFUND_STATUS, true );
		$dispute       = (string) $order->get_meta( Bachs_Order_Service::META_DISPUTE_STATUS, true );
		$settled       = Bachs_Order_Service::is_settled( $order );

		echo '<div class="bachs-panel"><dl>';
		self::row( __( 'Payment', 'bachs-woocommerce' ), $settled ? Bachs_Admin_Tools::badge( 'paid' ) : Bachs_Admin_Tools::badge( $order->has_status( 'on-hold' ) ? 'needs_review' : 'unpaid' ) );
		if ( 'sandbox' === $environment ) {
			self::row( __( 'Mode', 'bachs-woocommerce' ), Bachs_Admin_Tools::badge( 'sandbox' ) );
		}
		if ( '' !== $method ) {
			self::row( __( 'Paid with', 'bachs-woocommerce' ), esc_html( $method ) );
		}
		if ( '' !== $charge_id ) {
			self::row( __( 'Charge', 'bachs-woocommerce' ), '<code>' . esc_html( $charge_id ) . '</code>' );
		} elseif ( '' !== $checkout_id ) {
			self::row( __( 'Checkout', 'bachs-woocommerce' ), '<code>' . esc_html( $checkout_id ) . '</code>' );
		}
		if ( '' !== $refund_status ) {
			self::row( __( 'Refund', 'bachs-woocommerce' ), Bachs_Admin_Tools::badge( 'success' === $refund_status ? 'refunded' : $refund_status ) );
		}
		if ( '' !== $dispute ) {
			self::row( __( 'Dispute', 'bachs-woocommerce' ), Bachs_Admin_Tools::badge( $dispute ) );
		}
		echo '</dl>';

		if ( 'needs_response' === $dispute ) {
			$url = add_query_arg( array( 'page' => Bachs_Admin_Tools::PAGE_SLUG, 'tab' => 'disputes', 'dispute_id' => rawurlencode( (string) $order->get_meta( Bachs_Order_Service::META_DISPUTE_ID, true ) ) ), admin_url( 'admin.php' ) );
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Respond to dispute', 'bachs-woocommerce' ) . '</a></p>';
		}
		if ( '' === $charge_id && ! $settled ) {
			echo '<p class="description">' . esc_html__( 'Waiting for payment. To check with Bachs now, choose "Reconcile payment with Bachs" under Order actions.', 'bachs-woocommerce' ) . '</p>';
		}

		if ( ! WC_Gateway_Bachs::is_refund_open( $order ) || (float) $order->get_remaining_refund_amount() <= 0 ) {
			echo '</div>';
			return;
		}

		// These controls use the `form` attribute because WooCommerce wraps this
		// panel in its own order form, and HTML does not allow nested forms.
		self::$form_order_id = $order->get_id();
		$form                = ' form="' . esc_attr( self::FORM_ID ) . '"';
		$remaining           = wp_strip_all_tags( html_entity_decode( wc_price( $order->get_remaining_refund_amount(), array( 'currency' => $order->get_currency() ) ), ENT_QUOTES, 'UTF-8' ) );

		if ( 'requesting' === $refund_status ) {
			echo '<hr><p>' . esc_html__( 'The last refund request got no answer. Retrying checks Bachs first, then repeats the same request, so the customer is not refunded twice.', 'bachs-woocommerce' ) . '</p>';
			echo '<button type="submit" class="button button-primary"' . $form . '>' . esc_html__( 'Check and retry refund', 'bachs-woocommerce' ) . '</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.
			return;
		}

		echo '<details class="bachs-refund"' . ( 'failed' === $refund_status ? ' open' : '' ) . '><summary>' . esc_html__( 'Refund this payment', 'bachs-woocommerce' ) . '</summary>';
		// phpcs:disable WordPress.Security.EscapeOutput -- $form is escaped above.
		echo '<p><label for="bachs-refund-amount">' . esc_html__( 'Amount', 'bachs-woocommerce' ) . '</label>';
		echo '<input type="text" class="widefat" id="bachs-refund-amount" name="amount" inputmode="decimal" autocomplete="off" aria-describedby="bachs-refund-amount-help"' . $form . '>';
		/* translators: %s: amount left to refund. */
		echo '<span class="description" id="bachs-refund-amount-help">' . esc_html( sprintf( __( 'Leave blank to refund all of %s. Many payment methods accept only one refund, so a partial refund may be final.', 'bachs-woocommerce' ), $remaining ) ) . '</span></p>';
		echo '<p><label for="bachs-refund-reason">' . esc_html__( 'Reason (optional)', 'bachs-woocommerce' ) . '</label>';
		echo '<textarea class="widefat" rows="2" id="bachs-refund-reason" name="reason" maxlength="500"' . $form . '></textarea></p>';
		echo '<p><label for="bachs-refund-address">' . esc_html__( 'Wallet address (crypto payments only)', 'bachs-woocommerce' ) . '</label>';
		echo '<input type="text" class="widefat" id="bachs-refund-address" name="refund_address" maxlength="255" autocomplete="off" aria-describedby="bachs-refund-address-help"' . $form . '>';
		echo '<span class="description" id="bachs-refund-address-help">' . esc_html__( 'Confirm the address and network with the customer. Crypto refunds cannot be recalled.', 'bachs-woocommerce' ) . '</span></p>';
		echo '<button type="submit" class="button button-primary"' . $form . ' data-bachs-confirm="' . esc_attr__( 'Send this refund to the customer? This cannot be undone.', 'bachs-woocommerce' ) . '">' . esc_html__( 'Send refund', 'bachs-woocommerce' ) . '</button>';
		// phpcs:enable
		echo '<p class="description">' . esc_html__( 'WooCommerce records the refund once Bachs confirms it. To choose items or restock them, use the Refund button below the order items instead.', 'bachs-woocommerce' ) . '</p></details></div>';
	}

	/**
	 * Print the refund form after WooCommerce's order form has closed.
	 *
	 * @return void
	 */
	public static function print_form() {
		if ( ! self::$form_order_id ) {
			return;
		}
		echo '<form id="' . esc_attr( self::FORM_ID ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="bachs_request_refund"><input type="hidden" name="order_id" value="' . esc_attr( self::$form_order_id ) . '">';
		wp_nonce_field( 'bachs_request_refund_' . self::$form_order_id, '_wpnonce', false );
		echo '</form>';
	}

	/**
	 * Check whether the current user may refund an order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return bool
	 */
	private static function can_refund( $order_id ) {
		return current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_shop_order', $order_id );
	}

	/**
	 * Print one detail row.
	 *
	 * @param string $label Row label.
	 * @param string $html Escaped value.
	 * @return void
	 */
	private static function row( $label, $html ) {
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . wp_kses_post( $html ) . '</dd></div>';
	}

	/**
	 * Validate the admin request and start the provider refund operation.
	 *
	 * @return void
	 */
	public static function handle_request() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		if ( ! $order_id || ! self::can_refund( $order_id ) ) {
			wp_die( esc_html__( 'You are not allowed to refund this order.', 'bachs-woocommerce' ) );
		}
		check_admin_referer( 'bachs_request_refund_' . $order_id );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'bachs' !== $order->get_payment_method() ) {
			wp_die( esc_html__( 'This is not a Bachs order.', 'bachs-woocommerce' ) );
		}

		$amount = isset( $_POST['amount'] ) ? trim( (string) wp_unslash( $_POST['amount'] ) ) : '';
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$refund_address = isset( $_POST['refund_address'] ) ? sanitize_text_field( wp_unslash( $_POST['refund_address'] ) ) : '';
		$result = ( new WC_Gateway_Bachs() )->request_bachs_refund( $order_id, $amount, $reason, $refund_address );
		if ( is_wp_error( $result ) ) {
			$order->add_order_note( $result->get_error_message() );
			set_transient( 'bachs_wc_refund_error_' . get_current_user_id(), $result->get_error_message(), 2 * MINUTE_IN_SECONDS );
			$state = 'error';
		} else {
			$state = 'requested';
		}

		wp_safe_redirect( add_query_arg( 'bachs_refund_result', $state, self::order_edit_url( $order ) ) );
		exit;
	}

	/**
	 * Show a short result after redirecting back to the order.
	 *
	 * @return void
	 */
	public static function show_notice() {
		if ( ! isset( $_GET['bachs_refund_result'] ) ) {
			return;
		}

		$result = sanitize_key( wp_unslash( $_GET['bachs_refund_result'] ) );
		if ( 'requested' === $result ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Refund sent to Bachs. This order updates automatically when Bachs confirms the result.', 'bachs-woocommerce' ) . '</p></div>';
		} elseif ( 'error' === $result ) {
			$key     = 'bachs_wc_refund_error_' . get_current_user_id();
			$message = get_transient( $key );
			delete_transient( $key );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( is_string( $message ) && '' !== $message ? $message : __( 'The refund was not confirmed. See the order notes for details.', 'bachs-woocommerce' ) ) . '</p></div>';
		}
	}

	/**
	 * Build an edit URL that works with both legacy storage and HPOS.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string
	 */
	private static function order_edit_url( $order ) {
		$order_util = '\\Automattic\\WooCommerce\\Utilities\\OrderUtil';
		if ( class_exists( $order_util ) && method_exists( $order_util, 'custom_orders_table_usage_is_enabled' ) && $order_util::custom_orders_table_usage_is_enabled() ) {
			return admin_url( 'admin.php?page=wc-orders&action=edit&id=' . absint( $order->get_id() ) );
		}

		$url = get_edit_post_link( $order->get_id(), 'url' );
		return $url ? $url : admin_url( 'post.php?post=' . absint( $order->get_id() ) . '&action=edit' );
	}
}
