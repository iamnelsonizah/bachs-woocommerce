<?php
/**
 * Recovers payments and refunds when a Bachs webhook never arrives.
 *
 * Bachs stops retrying a webhook after about 80 minutes. A scheduled check asks
 * the Bachs API about unfinished orders for three days, and the order-received
 * page asks once when a customer returns. Browser input is never trusted.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Reconciler {
	const HOOK       = 'bachs_wc_reconcile_orders';
	const GROUP      = 'bachs-woocommerce';
	const BATCH_SIZE = 20;
	const MAX_AGE    = 259200;

	/**
	 * Register the schedule and customer return hooks.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'template_redirect', array( __CLASS__, 'check_returning_customer' ) );
		add_filter( 'woocommerce_thankyou_order_received_text', array( __CLASS__, 'order_received_text' ), 10, 2 );
	}

	/**
	 * Keep one recurring job in WooCommerce's Action Scheduler.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Remove the job when the plugin is deactivated.
	 *
	 * @return void
	 */
	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Check a bounded batch of orders that are due.
	 *
	 * @return void
	 */
	public static function run() {
		$orders = wc_get_orders(
			Bachs_Subscriptions::query_scope() + array(
				'limit'        => self::BATCH_SIZE,
				'orderby'      => 'date',
				'order'        => 'ASC',
				'meta_key'     => Bachs_Order_Service::META_NEXT_CHECK, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => (string) time(), // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => '<=',
			)
		);

		$started = time();
		foreach ( $orders as $order ) {
			if ( time() - $started > 20 ) {
				return; // Leave the rest for the next run instead of risking a timeout.
			}
			self::check( $order );
		}
	}

	/**
	 * Check one order, then decide when to look again.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return void
	 */
	private static function check( $order ) {
		if ( self::is_unfinished( $order ) ) {
			try {
				Bachs_Order_Service::reconcile( $order, Bachs_Order_Service::client_for( $order, 8 ), true );
			} catch ( Throwable $exception ) {
				self::log_failure( $exception );
			}
			$order = wc_get_order( $order->get_id() );
			if ( Bachs_Subscriptions::link_card( $order ) ) {
				$order = wc_get_order( $order->get_id() );
			}
		}

		$scheduled = (int) $order->get_meta( Bachs_Order_Service::META_NEXT_CHECK, true );
		$attempts  = (int) $order->get_meta( '_bachs_check_count', true ) + 1;
		// 10m, 20m, 40m, then settle at 6 hours until the total passes three days.
		$delay     = min( 6 * HOUR_IN_SECONDS, 10 * MINUTE_IN_SECONDS * pow( 2, min( $attempts, 10 ) ) );
		if ( ! self::is_unfinished( $order ) || $attempts > 17 || $scheduled < time() - self::MAX_AGE ) {
			$order->delete_meta_data( Bachs_Order_Service::META_NEXT_CHECK );
			$order->delete_meta_data( '_bachs_check_count' );
		} else {
			$order->update_meta_data( Bachs_Order_Service::META_NEXT_CHECK, time() + $delay );
			$order->update_meta_data( '_bachs_check_count', $attempts );
		}
		$order->save();
	}

	/**
	 * Check whether an order still waits for a payment or refund result.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool
	 */
	private static function is_unfinished( $order ) {
		if ( Bachs_Subscriptions::is_waiting_for_card( $order ) && ( Bachs_Subscriptions::is_setup( $order ) || Bachs_Order_Service::is_settled( $order ) ) ) {
			return true;
		}
		if ( Bachs_Subscriptions::is_subscription( $order ) ) {
			return false;
		}
		if ( 'bachs' !== $order->get_payment_method() ) {
			return false;
		}
		if ( in_array( (string) $order->get_meta( Bachs_Order_Service::META_REFUND_STATUS, true ), array( 'requesting', 'processing', 'recording' ), true ) ) {
			return true;
		}
		return ! Bachs_Order_Service::is_settled( $order ) && $order->has_status( array( 'pending', 'failed', 'cancelled' ) );
	}

	/**
	 * Confirm payment with Bachs when a customer returns before the webhook.
	 *
	 * @return void
	 */
	public static function check_returning_customer() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}

		global $wp;
		$order = isset( $wp->query_vars['order-received'] ) ? wc_get_order( absint( $wp->query_vars['order-received'] ) ) : false;
		$key   = isset( $_GET['key'] ) && is_scalar( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $order instanceof WC_Order || ! hash_equals( $order->get_order_key(), $key ) || Bachs_Order_Service::is_settled( $order ) || ! self::is_unfinished( $order ) ) {
			return;
		}

		// Refreshing the page must not turn into a stream of API calls.
		$throttle = 'bachs_wc_return_' . $order->get_id();
		if ( get_transient( $throttle ) ) {
			return;
		}
		set_transient( $throttle, 1, 15 );

		try {
			Bachs_Order_Service::reconcile( $order, Bachs_Order_Service::client_for( $order, 5 ), true );
		} catch ( Throwable $exception ) {
			self::log_failure( $exception );
		}
	}

	/**
	 * Avoid telling a customer their order is complete while payment is unconfirmed.
	 *
	 * @param string         $text Default message.
	 * @param WC_Order|false $order Order being shown.
	 * @return string
	 */
	public static function order_received_text( $text, $order ) {
		if ( ! $order instanceof WC_Order || 'bachs' !== $order->get_payment_method() ) {
			return $text;
		}
		$order = wc_get_order( $order->get_id() );
		if ( ! $order || Bachs_Order_Service::is_settled( $order ) || ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			return $text;
		}
		return esc_html__( 'Thank you. We have received your order and are waiting for Bachs to confirm your payment. This can take a few minutes for bank transfers and mobile money. We will email you when it is confirmed, so please do not pay again.', 'bachs-woocommerce' );
	}

	/**
	 * Log a failed check without customer or payment details.
	 *
	 * @param Throwable $exception Failure.
	 * @return void
	 */
	private static function log_failure( $exception ) {
		$code = $exception instanceof Bachs_Api_Exception ? $exception->get_error_code() : get_class( $exception );
		wc_get_logger()->warning( 'Automatic payment check failed (' . $code . ').', array( 'source' => 'bachs-woocommerce' ) );
	}
}
