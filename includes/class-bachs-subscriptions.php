<?php
/**
 * WooCommerce Subscriptions support.
 *
 * WooCommerce Subscriptions owns the schedule, retries, and access. This class
 * saves the customer's card with Bachs during a normal checkout and charges it
 * when a renewal is due.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Subscriptions {
	const META_CARD        = '_bachs_payment_method_id';
	const META_CUSTOMER    = '_bachs_customer_id';
	const META_CARD_ENV    = '_bachs_card_environment';
	const META_CARD_LABEL  = '_bachs_card_label';
	const META_SAVE_CARD   = '_bachs_save_card';
	const META_PAID_CARD   = '_bachs_paid_card';
	const META_SETUP_START = '_bachs_setup_started';
	const META_SETUP_DONE  = '_bachs_setup_completed';
	const META_CHARGE      = '_bachs_renewal_charge';

	/** How long to wait for Bachs to announce a saved card. */
	const CARD_WAIT = 1800;

	/**
	 * Register the renewal, payment change, and data hooks.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'woocommerce_scheduled_subscription_payment_bachs', array( __CLASS__, 'charge_renewal' ), 10, 2 );
		add_filter( 'wc_subscriptions_object_data', array( __CLASS__, 'exclude_payment_data' ) );
		add_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', array( __CLASS__, 'delay_method_change' ), 10, 2 );
		add_filter( 'woocommerce_subscriptions_process_payment_for_change_method_via_pay_shortcode', array( __CLASS__, 'redirect_method_change' ), 10, 2 );
		add_filter( 'woocommerce_subscription_payment_method_to_display', array( __CLASS__, 'method_to_display' ), 10, 2 );
		add_filter( 'woocommerce_subscription_payment_meta', array( __CLASS__, 'payment_meta' ), 10, 2 );
		add_action( 'woocommerce_subscription_validate_payment_meta_bachs', array( __CLASS__, 'validate_payment_meta' ) );
		add_action( 'template_redirect', array( __CLASS__, 'returning_customer' ) );
	}

	/**
	 * Gateway features that WooCommerce Subscriptions looks for.
	 *
	 * @return array
	 */
	public static function features() {
		return array( 'subscriptions', 'subscription_cancellation', 'subscription_suspension', 'subscription_reactivation', 'subscription_amount_changes', 'subscription_date_changes', 'subscription_payment_method_change', 'subscription_payment_method_change_customer', 'subscription_payment_method_change_admin', 'multiple_subscriptions' );
	}

	/**
	 * Check whether WooCommerce Subscriptions is running.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return function_exists( 'wcs_order_contains_subscription' ) && function_exists( 'wcs_is_subscription' );
	}

	/**
	 * Query arguments that find every order or subscription with a Bachs checkout.
	 *
	 * WooCommerce searches only order statuses by default, which would silently
	 * leave out active subscriptions.
	 *
	 * @return array
	 */
	public static function query_scope() {
		if ( ! self::is_active() ) {
			return array( 'type' => 'shop_order' );
		}
		return array(
			'type'   => array( 'shop_order', 'shop_subscription' ),
			'status' => array_keys( wc_get_order_statuses() + wcs_get_subscription_statuses() ),
		);
	}

	/**
	 * Check whether an object is a subscription rather than an order.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @return bool
	 */
	public static function is_subscription( $order ) {
		return self::is_active() && wcs_is_subscription( $order );
	}

	/**
	 * Check whether paying for this order must also save a card.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @return bool
	 */
	public static function needs_card( $order ) {
		return self::is_active() && $order->get_customer_id() > 0 && ( wcs_is_subscription( $order ) || wcs_order_contains_subscription( $order, 'any' ) );
	}

	/**
	 * Check whether the current page is paying for, or changing, a subscription.
	 *
	 * @return bool
	 */
	public static function is_subscription_checkout() {
		if ( ! self::is_active() ) {
			return false;
		}
		if ( isset( $_GET['change_payment_method'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- Only chooses a notice.
			return true;
		}
		$order = function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ? wc_get_order( absint( get_query_var( 'order-pay' ) ) ) : false;
		if ( $order instanceof WC_Order ) {
			return self::needs_card( $order );
		}
		return WC()->cart && ( WC_Subscriptions_Cart::cart_contains_subscription() || ( function_exists( 'wcs_cart_contains_renewal' ) && wcs_cart_contains_renewal() ) );
	}

	/**
	 * Tell the customer that their card is kept, as card network rules require.
	 *
	 * @return string
	 */
	public static function consent_text() {
		return __( 'Bachs will save your card and we will charge it for each renewal until you cancel. Subscriptions need a card.', 'bachs-woocommerce' );
	}

	/**
	 * Turn a checkout request into one that also saves the card.
	 *
	 * @param WC_Order         $order Order or subscription.
	 * @param array            $payload Checkout request.
	 * @param string           $environment Environment.
	 * @param Bachs_Api_Client $api Client.
	 * @return array
	 * @throws Bachs_Api_Exception When the customer cannot be created.
	 */
	public static function add_card_request( $order, $payload, $environment, $api ) {
		$payload['customer']            = array( 'customer_id' => Bachs_Customers::ensure( $order->get_customer_id(), $environment, $api ) );
		$payload['save_payment_method'] = true;
		if ( isset( $payload['pricing'] ) ) {
			// Only a card can be charged again, so other methods would strand the subscription.
			$payload['payment_method_types'] = array( 'USD_CARD', 'NGN_CARD' );
		}
		if ( self::is_subscription( $order ) ) {
			$payload['success_url'] = add_query_arg( 'bachs_card', 'saved', $order->get_view_order_url() );
			$payload['cancel_url']  = $order->get_view_order_url();
		}
		return $payload;
	}

	/**
	 * Note on the order that a card should follow. The caller saves the order.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @param bool     $is_setup Whether nothing is charged at this checkout.
	 * @return void
	 */
	public static function expect_card( $order, $is_setup ) {
		$order->update_meta_data( self::META_SAVE_CARD, 'waiting' );
		$order->delete_meta_data( self::META_SETUP_DONE );
		$order->delete_meta_data( self::META_PAID_CARD );
		if ( $is_setup ) {
			$order->update_meta_data( self::META_SETUP_START, time() );
		} else {
			$order->delete_meta_data( self::META_SETUP_START );
		}
	}

	/**
	 * Check whether an order still waits for its card.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @return bool
	 */
	public static function is_waiting_for_card( $order ) {
		return 'waiting' === (string) $order->get_meta( self::META_SAVE_CARD, true );
	}

	/**
	 * Check whether an order's checkout only saves a card.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @return bool
	 */
	public static function is_setup( $order ) {
		return '' !== (string) $order->get_meta( self::META_SETUP_START, true );
	}

	/**
	 * Finish a checkout that saved a card without charging it.
	 *
	 * @param WC_Order $order Fresh order or subscription, already locked.
	 * @return void
	 */
	public static function complete_setup( $order ) {
		if ( ! self::is_setup( $order ) || '' !== (string) $order->get_meta( self::META_SETUP_DONE, true ) ) {
			return;
		}
		$order->update_meta_data( self::META_SETUP_DONE, time() );
		$order->update_meta_data( Bachs_Order_Service::META_NEXT_CHECK, time() + 10 * MINUTE_IN_SECONDS );
		$order->save();

		if ( ! self::is_subscription( $order ) && ! Bachs_Order_Service::is_settled( $order ) && (float) $order->get_total() <= 0 ) {
			$order->add_order_note( __( 'Bachs saved the customer\'s card. Nothing was due today.', 'bachs-woocommerce' ) );
			$order->payment_complete();
		}
		self::link_card( wc_get_order( $order->get_id() ) );
	}

	/**
	 * Remember which card paid, so it can be recognized among saved cards.
	 *
	 * @param WC_Order $order Order. The caller saves it.
	 * @param array    $data Payment data.
	 * @return void
	 */
	public static function note_paid_card( $order, $data ) {
		if ( ! self::is_waiting_for_card( $order ) ) {
			return;
		}
		$details = isset( $data['payment_method_details'] ) && is_array( $data['payment_method_details'] ) ? $data['payment_method_details'] : array();
		if ( isset( $details['card'] ) && is_array( $details['card'] ) ) {
			$order->update_meta_data( self::META_PAID_CARD, Bachs_Customers::describe_card( $details['card'] ) );
		}
		$order->update_meta_data( Bachs_Order_Service::META_NEXT_CHECK, time() + 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Store an announced card and link it to orders that wait for one.
	 *
	 * @param array  $data Event data.
	 * @param string $environment Environment.
	 * @return void
	 */
	public static function handle_saved_card( $data, $environment ) {
		if ( ! self::is_active() ) {
			return;
		}
		foreach ( Bachs_Customers::remember_card( $data, $environment ) as $user_id ) {
			$orders = wc_get_orders(
				self::query_scope() + array(
					'customer_id'  => $user_id,
					'limit'        => 20,
					'meta_key'     => self::META_SAVE_CARD, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value'   => 'waiting', // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_compare' => '=',
				)
			);
			foreach ( $orders as $order ) {
				self::link_card( $order );
			}
		}
	}

	/**
	 * Link the card used at checkout to the order's subscriptions.
	 *
	 * Bachs does not say which checkout saved a card. A paid order is matched on
	 * the card itself. A card-only checkout is matched on time. An uncertain match
	 * is never linked, because that could charge somebody else's card.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @return bool Whether a card was linked.
	 */
	public static function link_card( $order ) {
		if ( ! self::is_waiting_for_card( $order ) || ! self::is_active() ) {
			return false;
		}
		$environment = (string) $order->get_meta( Bachs_Order_Service::META_CHECKOUT_ENVIRONMENT, true );
		$cards       = Bachs_Customers::cards( $order->get_customer_id(), $environment );
		$is_setup    = self::is_setup( $order );
		$done        = (int) $order->get_meta( self::META_SETUP_DONE, true );
		if ( $is_setup ? ! $done : ! Bachs_Order_Service::is_settled( $order ) ) {
			return false;
		}

		$finished = $is_setup ? $done : ( $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : time() );
		$expired  = time() - $finished > self::CARD_WAIT;
		$matches  = array();
		if ( $is_setup ) {
			$start = (int) $order->get_meta( self::META_SETUP_START, true );
			foreach ( $cards as $id => $card ) {
				// Bachs never announces a card twice, so one already in use is not the new one.
				if ( empty( $card['used'] ) && $card['time'] >= $start - 60 && $card['time'] <= $done + 60 ) {
					$matches[] = $id;
				}
			}
			if ( empty( $matches ) && $expired ) {
				// Bachs announces a card once, so this must be one the customer used here before.
				$matches = array_keys( array_filter( $cards, static function ( $card ) { return ! empty( $card['used'] ); } ) );
			}
		} else {
			$paid = $order->get_meta( self::META_PAID_CARD, true );
			foreach ( $cards as $id => $card ) {
				if ( is_array( $paid ) && self::is_same_card( $paid, $card ) ) {
					$matches[] = $id;
				}
			}
			$matches = array_slice( $matches, -1 );
		}

		if ( 1 === count( $matches ) ) {
			self::attach( $order, $matches[0], $cards[ $matches[0] ], $environment );
			return true;
		}
		if ( $expired ) {
			$order->update_meta_data( self::META_SAVE_CARD, 'missing' );
			$order->save();
			foreach ( self::subscriptions_for( $order ) as $subscription ) {
				$subscription->add_order_note( __( 'Bachs did not confirm a saved card, so automatic renewals cannot be charged. Check that the webhook receives payment_method.saved, then ask the customer to choose "Change payment" on this subscription.', 'bachs-woocommerce' ) );
			}
		}
		return false;
	}

	/**
	 * Charge the saved card for a renewal order.
	 *
	 * @param float    $amount Amount due. The order total is authoritative.
	 * @param WC_Order $renewal Renewal order.
	 * @return void
	 */
	public static function charge_renewal( $amount, $renewal ) {
		$order = $renewal instanceof WC_Order ? wc_get_order( $renewal->get_id() ) : wc_get_order( $renewal );
		if ( ! $order instanceof WC_Order || ! self::is_active() ) {
			return;
		}
		// The same lock as checkout, so the customer cannot start paying at the same moment.
		$lock = Bachs_Lock::acquire( 'checkout_' . $order->get_id(), 3 );
		if ( false === $lock ) {
			$order->add_order_note( __( 'The saved card was not charged because another payment for this order was being prepared.', 'bachs-woocommerce' ) );
			return;
		}

		try {
			$order = wc_get_order( $order->get_id() );
			if ( Bachs_Order_Service::is_settled( $order ) || (float) $order->get_total() <= 0 || ! $order->has_status( array( 'pending', 'failed' ) ) ) {
				return;
			}
			if ( ! self::has_open_charge( $order ) ) {
				$problem = self::prepare_charge( $order );
				if ( '' !== $problem ) {
					$order->update_status( 'failed', $problem );
					return;
				}
			}
			Bachs_Order_Service::reconcile( $order, Bachs_Order_Service::client_for( $order ), true );
			$order = wc_get_order( $order->get_id() );
			if ( self::has_open_charge( $order ) && ! Bachs_Order_Service::is_settled( $order ) ) {
				$order->add_order_note( __( 'Bachs is charging the saved card for this renewal. The order updates when Bachs confirms the result.', 'bachs-woocommerce' ) );
			}
		} catch ( Throwable $exception ) {
			$code = $exception instanceof Bachs_Api_Exception ? $exception->get_error_code() : get_class( $exception );
			wc_get_logger()->warning( 'Renewal charge not confirmed (' . $code . ').', array( 'source' => 'bachs-woocommerce' ) );
			$order->add_order_note( __( 'Bachs did not answer the renewal charge. The store will check whether it went through before trying again, so the customer is not charged twice.', 'bachs-woocommerce' ) );
		} finally {
			Bachs_Lock::release( $lock );
		}
	}

	/**
	 * Save the exact charge before it is sent, so a timeout can be resolved.
	 *
	 * @param WC_Order $order Renewal order.
	 * @return string Reason the charge cannot be made, or an empty string.
	 */
	private static function prepare_charge( $order ) {
		$subscriptions = wcs_get_subscriptions_for_renewal_order( $order );
		$subscription  = reset( $subscriptions );
		$card          = $subscription ? (string) $subscription->get_meta( self::META_CARD, true ) : '';
		$customer      = $subscription ? (string) $subscription->get_meta( self::META_CUSTOMER, true ) : '';
		if ( '' === $card || '' === $customer ) {
			return __( 'This subscription has no saved Bachs card. The customer can pay for this order themselves, which also saves their card.', 'bachs-woocommerce' );
		}
		// A Sandbox card would mark a real renewal as paid without any money.
		$environment = (string) $subscription->get_meta( self::META_CARD_ENV, true );
		if ( Bachs_Settings::environment() !== $environment ) {
			return __( 'The saved card belongs to a different Bachs environment from the one this store now uses, so it was not charged. The customer needs to pay for this order themselves.', 'bachs-woocommerce' );
		}

		$attempt   = str_replace( '-', '', wp_generate_uuid4() );
		$reference = 'wc-renewal-' . $order->get_id() . '-' . substr( $attempt, 0, 18 );
		$order->update_meta_data(
			self::META_CHARGE,
			array(
				'state'     => 'open',
				'sent'      => false,
				'key'       => 'wc-renewal-' . $order->get_id() . '-' . $attempt,
				'charge_id' => '',
				'payload'   => array(
					'customer'       => $customer,
					'payment_method' => $card,
					'amount'         => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
					'currency'       => strtoupper( $order->get_currency() ),
					/* translators: %s: order number. */
					'description'    => sprintf( __( 'Subscription renewal, order %s', 'bachs-woocommerce' ), $order->get_order_number() ),
					'reference'      => $reference,
					'metadata'       => array( 'integration' => 'woocommerce', 'order_id' => (string) $order->get_id() ),
				),
			)
		);
		Bachs_Order_Service::detach_checkout( $order );
		$order->update_meta_data( Bachs_Order_Service::META_CHECKOUT_REFERENCE, $reference );
		$order->update_meta_data( Bachs_Order_Service::META_CHECKOUT_ENVIRONMENT, $environment );
		$order->update_meta_data( Bachs_Order_Service::META_NEXT_CHECK, time() + 10 * MINUTE_IN_SECONDS );
		$order->save();
		return '';
	}

	/**
	 * Return the open charge's payment record, sending the charge if needed.
	 *
	 * @param WC_Order         $order Fresh renewal order, already locked.
	 * @param Bachs_Api_Client $api Client.
	 * @return array Payment record, or one with status `failed` after a refusal.
	 * @throws Bachs_Api_Exception When the outcome is unknown.
	 */
	public static function resolve_charge( $order, $api ) {
		$charge = $order->get_meta( self::META_CHARGE, true );
		if ( '' !== $charge['charge_id'] ) {
			return $api->retrieve_payment( $charge['charge_id'] );
		}

		if ( $charge['sent'] ) {
			// Bachs may have taken the money without this site seeing the answer.
			$found = $api->list_payments( array( 'search' => $charge['payload']['reference'], 'limit' => 10 ) );
			foreach ( isset( $found['items'] ) && is_array( $found['items'] ) ? $found['items'] : array() as $payment ) {
				if ( isset( $payment['reference'], $payment['payment_id'] ) && $charge['payload']['reference'] === $payment['reference'] ) {
					self::save_charge( $order, array( 'charge_id' => sanitize_text_field( (string) $payment['payment_id'] ) ) );
					return $api->retrieve_payment( (string) $payment['payment_id'] );
				}
			}
		}

		if ( ! $order->has_status( array( 'pending', 'failed' ) ) ) {
			// Staff cancelled the order before the charge reached Bachs.
			return array( 'status' => 'failed' );
		}

		self::save_charge( $order, array( 'sent' => true ) );
		try {
			$payment = $api->create_charge( $charge['payload'], $charge['key'] );
		} catch ( Bachs_Api_Exception $exception ) {
			// A used reference means an earlier request arrived, so look it up next time.
			if ( ! $exception->is_definitive_rejection() || 'duplicate_reference' === $exception->get_error_code() ) {
				throw $exception;
			}
			return array( 'status' => 'failed', 'failure_message' => self::explain_refusal( $exception ) );
		}
		if ( empty( $payment['payment_id'] ) || ! is_string( $payment['payment_id'] ) ) {
			throw new Bachs_Api_Exception( __( 'Bachs returned an incomplete charge.', 'bachs-woocommerce' ), 0, 'invalid_response' );
		}
		self::save_charge( $order, array( 'charge_id' => sanitize_text_field( $payment['payment_id'] ) ) );
		return $payment;
	}

	/**
	 * Check whether a renewal charge still has no final result.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function has_open_charge( $order ) {
		$charge = $order->get_meta( self::META_CHARGE, true );
		return is_array( $charge ) && isset( $charge['state'] ) && 'open' === $charge['state'];
	}

	/**
	 * Check that a payment is the charge this store requested for the order.
	 *
	 * The charged amount can exceed the order when Bachs adds its fee for the
	 * customer, so the amount this store asked for is what must match.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $charge_id Charge ID.
	 * @param string   $reference Charge reference.
	 * @return bool
	 */
	public static function charge_covers_order( $order, $charge_id, $reference ) {
		$charge = $order->get_meta( self::META_CHARGE, true );
		if ( ! is_array( $charge ) || empty( $charge['payload'] ) ) {
			return false;
		}
		$is_same = ( '' !== $charge['charge_id'] && $charge['charge_id'] === $charge_id ) || ( '' !== $reference && $charge['payload']['reference'] === $reference );
		return $is_same
			&& strtoupper( $order->get_currency() ) === $charge['payload']['currency']
			&& wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) === $charge['payload']['amount'];
	}

	/**
	 * Close the charge so a retry or a manual payment can start.
	 *
	 * @param WC_Order $order Order. The caller saves it.
	 * @param string   $state Final state.
	 * @return void
	 */
	public static function close_charge( $order, $state ) {
		$charge = $order->get_meta( self::META_CHARGE, true );
		if ( is_array( $charge ) && 'open' === $charge['state'] ) {
			$charge['state'] = $state;
			$order->update_meta_data( self::META_CHARGE, $charge );
		}
	}

	/**
	 * Keep one order's Bachs identifiers off every other order.
	 *
	 * WooCommerce Subscriptions copies metadata between subscriptions and orders.
	 * A copied checkout or charge ID would let one payment match two orders.
	 *
	 * @param array $data Data to copy.
	 * @return array
	 */
	public static function exclude_payment_data( $data ) {
		foreach ( array_keys( (array) $data ) as $key ) {
			if ( 0 === strpos( (string) $key, '_bachs_' ) ) {
				unset( $data[ $key ] );
			}
		}
		return $data;
	}

	/**
	 * Keep the old payment method until Bachs confirms the new card.
	 *
	 * @param bool   $update Whether to switch now.
	 * @param string $method New gateway ID.
	 * @return bool
	 */
	public static function delay_method_change( $update, $method ) {
		return 'bachs' === $method ? false : $update;
	}

	/**
	 * Send the customer to Bachs to save a card.
	 *
	 * WooCommerce Subscriptions would announce success first, and its redirect
	 * only allows this site's own address.
	 *
	 * @param array           $result Gateway result.
	 * @param WC_Subscription $subscription Subscription.
	 * @return array
	 */
	public static function redirect_method_change( $result, $subscription ) {
		$host = isset( $result['redirect'] ) ? (string) wp_parse_url( $result['redirect'], PHP_URL_HOST ) : '';
		if ( ! isset( $result['result'] ) || 'success' !== $result['result'] || ! in_array( $host, array( 'checkout.bachs.io', 'sandbox-checkout.bachs.io' ), true ) ) {
			return $result;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce Subscriptions verified the request.
		if ( ! empty( $_POST['update_all_subscriptions_payment_method'] ) ) {
			$subscription = wcs_get_subscription( $subscription->get_id() );
			$subscription->update_meta_data( '_delayed_update_payment_method_all', 'bachs' );
			$subscription->save();
		}
		wp_redirect( $result['redirect'] ); // phpcs:ignore WordPress.Security.SafeRedirect -- Host checked above.
		exit;
	}

	/**
	 * Confirm a new card when the customer returns before the webhook does.
	 *
	 * @return void
	 */
	public static function returning_customer() {
		global $wp;
		// phpcs:ignore WordPress.Security.NonceVerification -- Only repeats a check with Bachs.
		if ( ! isset( $_GET['bachs_card'] ) || ! self::is_active() || empty( $wp->query_vars['view-subscription'] ) ) {
			return;
		}
		$subscription = wcs_get_subscription( absint( $wp->query_vars['view-subscription'] ) );
		if ( ! $subscription || ! current_user_can( 'view_order', $subscription->get_id() ) ) {
			return;
		}
		$throttle = 'bachs_wc_return_' . $subscription->get_id();
		if ( self::is_waiting_for_card( $subscription ) && ! get_transient( $throttle ) ) {
			set_transient( $throttle, 1, 15 );
			try {
				Bachs_Order_Service::reconcile( $subscription, Bachs_Order_Service::client_for( $subscription, 5 ), true );
			} catch ( Throwable $exception ) {
				wc_get_logger()->info( 'Card check after return did not finish (' . get_class( $exception ) . ').', array( 'source' => 'bachs-woocommerce' ) );
			}
			$subscription = wcs_get_subscription( $subscription->get_id() );
		}
		if ( self::is_waiting_for_card( $subscription ) ) {
			wc_add_notice( __( 'Thank you. We are waiting for Bachs to confirm your new card, which usually takes a minute.', 'bachs-woocommerce' ), 'notice' );
		} elseif ( 'saved' === (string) $subscription->get_meta( self::META_SAVE_CARD, true ) ) {
			wc_add_notice( __( 'Your new card is saved and will be used for future renewals.', 'bachs-woocommerce' ), 'success' );
		}
	}

	/**
	 * Show the saved card, such as "Visa ending in 4242".
	 *
	 * @param string          $label Default label.
	 * @param WC_Subscription $subscription Subscription.
	 * @return string
	 */
	public static function method_to_display( $label, $subscription ) {
		$card = 'bachs' === $subscription->get_payment_method() && ! $subscription->is_manual() ? (string) $subscription->get_meta( self::META_CARD_LABEL, true ) : '';
		return '' === $card ? $label : $card;
	}

	/**
	 * Expose the saved card to WooCommerce Subscriptions' own tools.
	 *
	 * @param array           $meta Payment metadata by gateway.
	 * @param WC_Subscription $subscription Subscription.
	 * @return array
	 */
	public static function payment_meta( $meta, $subscription ) {
		$fields = array(
			self::META_CUSTOMER   => __( 'Bachs customer ID', 'bachs-woocommerce' ),
			self::META_CARD       => __( 'Bachs payment method ID', 'bachs-woocommerce' ),
			self::META_CARD_ENV   => __( 'Bachs environment (sandbox or live)', 'bachs-woocommerce' ),
			self::META_CARD_LABEL => __( 'Card shown to the customer', 'bachs-woocommerce' ),
		);
		foreach ( $fields as $key => $label ) {
			$meta['bachs']['post_meta'][ $key ] = array( 'value' => (string) $subscription->get_meta( $key, true ), 'label' => $label );
		}
		return $meta;
	}

	/**
	 * Reject malformed IDs entered by a store manager.
	 *
	 * @param array $meta Entered payment metadata.
	 * @return void
	 * @throws Exception When a value is invalid. WooCommerce Subscriptions shows the message.
	 */
	public static function validate_payment_meta( $meta ) {
		$value = static function ( $key ) use ( $meta ) {
			return isset( $meta['post_meta'][ $key ]['value'] ) ? (string) $meta['post_meta'][ $key ]['value'] : '';
		};
		if ( ! preg_match( '/^cust_[A-Za-z0-9_-]+$/', $value( self::META_CUSTOMER ) ) || ! preg_match( '/^pm_[A-Za-z0-9_-]+$/', $value( self::META_CARD ) ) ) {
			throw new Exception( esc_html__( 'Enter a Bachs customer ID that starts with cust_ and a payment method ID that starts with pm_.', 'bachs-woocommerce' ) );
		}
		if ( ! in_array( $value( self::META_CARD_ENV ), array( 'sandbox', 'live' ), true ) ) {
			throw new Exception( esc_html__( 'The Bachs environment must be sandbox or live.', 'bachs-woocommerce' ) );
		}
	}

	/**
	 * Save a matched card on every subscription the order pays for.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @param string   $card_id Payment method ID.
	 * @param array    $card Card description.
	 * @param string   $environment Environment.
	 * @return void
	 */
	private static function attach( $order, $card_id, $card, $environment ) {
		$customer = (string) get_user_meta( $order->get_customer_id(), Bachs_Customers::META_CUSTOMER . $environment, true );
		/* translators: 1: card brand, 2: last four digits. */
		$label = '' === $card['last4'] ? '' : sprintf( __( '%1$s ending in %2$s', 'bachs-woocommerce' ), ucfirst( '' === $card['brand'] ? __( 'card', 'bachs-woocommerce' ) : $card['brand'] ), $card['last4'] );

		foreach ( self::subscriptions_for( $order ) as $subscription ) {
			$subscription->update_meta_data( self::META_CARD, $card_id );
			$subscription->update_meta_data( self::META_CUSTOMER, $customer );
			$subscription->update_meta_data( self::META_CARD_ENV, $environment );
			$subscription->update_meta_data( self::META_CARD_LABEL, $label );
			$subscription->save();
			/* translators: %s: card description. */
			$subscription->add_order_note( sprintf( __( 'Bachs saved a card for renewals: %s.', 'bachs-woocommerce' ), '' === $label ? $card_id : $label ) );
		}

		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( self::META_SAVE_CARD, 'saved' );
		$order->save();
		Bachs_Customers::mark_used( $order->get_customer_id(), $environment, $card_id );

		if ( self::is_subscription( $order ) ) {
			self::finish_method_change( $order );
		}
	}

	/**
	 * Switch a subscription to Bachs after its new card is confirmed.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return void
	 */
	private static function finish_method_change( $subscription ) {
		if ( 'bachs' !== $subscription->get_payment_method() ) {
			$meta = self::payment_meta( array(), $subscription );
			WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $subscription, 'bachs', $meta['bachs'] );
		}
		$subscription->set_requires_manual_renewal( false );
		$subscription->save();
		if ( WC_Subscriptions_Change_Payment_Gateway::will_subscription_update_all_payment_methods( $subscription ) ) {
			WC_Subscriptions_Change_Payment_Gateway::update_all_payment_methods_from_subscription( $subscription, 'bachs' );
		}
	}

	/**
	 * Return the subscriptions an order or subscription concerns.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @return array
	 */
	private static function subscriptions_for( $order ) {
		return self::is_subscription( $order ) ? array( wcs_get_subscription( $order->get_id() ) ) : wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'any' ) );
	}

	/**
	 * Compare the card that paid with a saved card.
	 *
	 * @param array $paid Card from the payment.
	 * @param array $saved Card from the webhook.
	 * @return bool
	 */
	private static function is_same_card( $paid, $saved ) {
		if ( '' === $paid['last4'] || $paid['last4'] !== $saved['last4'] ) {
			return false;
		}
		foreach ( array( 'brand', 'exp_month', 'exp_year' ) as $field ) {
			if ( '' !== $paid[ $field ] && '' !== $saved[ $field ] && ltrim( $paid[ $field ], '0' ) !== ltrim( $saved[ $field ], '0' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Update the stored charge.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $changes Changed values.
	 * @return void
	 */
	private static function save_charge( $order, $changes ) {
		$order->update_meta_data( self::META_CHARGE, array_merge( (array) $order->get_meta( self::META_CHARGE, true ), $changes ) );
		$order->save();
	}

	/**
	 * Explain a refused charge to store staff.
	 *
	 * @param Bachs_Api_Exception $exception Refusal.
	 * @return string
	 */
	private static function explain_refusal( $exception ) {
		switch ( $exception->get_error_code() ) {
			case 'no_saved_payment_method':
			case 'saved_payment_method_not_found':
			case 'payment_method_unusable':
				return __( 'The saved card has expired or was removed. The customer needs to pay with a new card.', 'bachs-woocommerce' );
			case 'payment_method_not_enabled':
				return __( 'This Bachs account cannot take card payments in the order currency.', 'bachs-woocommerce' );
		}
		return trim( __( 'Bachs refused the charge.', 'bachs-woocommerce' ) . ' ' . $exception->get_detail() );
	}
}
