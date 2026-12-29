<?php
/**
 * WooCommerce order mapping and payment state transitions for Bachs.
 *
 * All order reads and writes use WooCommerce CRUD methods so the code works
 * with both legacy order storage and High-Performance Order Storage (HPOS).
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Order_Service {
	const META_CHECKOUT_ID       = '_bachs_checkout_id';
	const META_CHECKOUT_URL      = '_bachs_checkout_url';
	const META_CHECKOUT_EXPIRES  = '_bachs_checkout_expires_at';
	const META_CHECKOUT_REFERENCE = '_bachs_checkout_reference';
	const META_CHECKOUT_IDEMPOTENCY = '_bachs_checkout_idempotency_key';
	const META_CHECKOUT_FINGERPRINT = '_bachs_checkout_fingerprint';
	const META_CHECKOUT_ENVIRONMENT = '_bachs_checkout_environment';
	const META_PREVIOUS_CHECKOUT_ID = '_bachs_previous_checkout_id';
	const META_NEXT_CHECK        = '_bachs_next_check';
	const META_PAYMENT_METHOD    = '_bachs_payment_method';
	const META_SETTLEMENT_CURRENCY = '_bachs_settlement_currency';
	const META_DISPUTE_ID        = '_bachs_dispute_id';
	const META_DISPUTE_STATUS    = '_bachs_dispute_status';
	const META_DISPUTE_DEADLINE  = '_bachs_dispute_deadline';
	const META_CHARGE_ID         = '_bachs_charge_id';
	const META_REFUND_ID         = '_bachs_refund_id';
	const META_REFUND_REFERENCE  = '_bachs_refund_reference';
	const META_REFUND_IDEMPOTENCY = '_bachs_refund_idempotency_key';
	const META_REFUND_FINGERPRINT = '_bachs_refund_fingerprint';
	const META_REFUND_STATUS     = '_bachs_refund_status';
	const META_REFUND_AMOUNT     = '_bachs_refund_amount';
	const META_REFUND_PARTIAL    = '_bachs_refund_partial';
	const META_REFUND_REASON     = '_bachs_refund_reason';
	const META_REFUND_ADDRESS    = '_bachs_refund_address';
	const META_REFUND_LOCAL_ID   = '_bachs_refund_local_id';
	const META_REFUND_NATIVE_ID  = '_bachs_refund_native_id';
	const META_REFUND_OLD_STATUS = '_bachs_refund_previous_status';
	const META_EVENT_IDS         = '_bachs_processed_event_ids';

	/**
	 * Create or reuse an open checkout session for an order.
	 *
	 * The request fingerprint lets a retry reuse its original idempotency key
	 * after a timeout, while a changed order starts a distinct checkout attempt.
	 *
	 * @param WC_Order        $order WooCommerce order.
	 * @param Bachs_Api_Client $api Bachs API client.
	 * @param WC_Payment_Gateway $gateway Gateway instance for return URLs.
	 * @return array
	 * @throws Bachs_Api_Exception When session creation fails or is malformed.
	 */
	public static function create_checkout_session( $order, $api, $gateway ) {
		if ( ! $order instanceof WC_Order ) {
			throw new Bachs_Api_Exception( __( 'The WooCommerce order could not be loaded.', 'bachs-woocommerce' ) );
		}

		$lock = Bachs_Lock::acquire( 'checkout_' . $order->get_id(), 3 );
		if ( false === $lock ) {
			throw new Bachs_Api_Exception( __( 'Checkout is already being prepared for this order. Please try again shortly.', 'bachs-woocommerce' ), 0, 'checkout_in_progress' );
		}

		try {
			$order = wc_get_order( $order->get_id() );
			if ( ! $order instanceof WC_Order ) {
				throw new Bachs_Api_Exception( __( 'The WooCommerce order could not be reloaded.', 'bachs-woocommerce' ) );
			}
			return self::create_checkout_session_locked( $order, $api, $gateway );
		} finally {
			Bachs_Lock::release( $lock );
		}
	}

	/**
	 * Create or reuse a session while holding the order's checkout lock.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param Bachs_Api_Client $api Bachs API client.
	 * @param WC_Payment_Gateway $gateway Gateway instance for return URLs.
	 * @return array
	 * @throws Bachs_Api_Exception When Bachs rejects the request or its response is invalid.
	 */
	private static function create_checkout_session_locked( $order, $api, $gateway ) {
		if ( Bachs_Subscriptions::has_open_charge( $order ) ) {
			// The saved card may already have been charged, so check before taking another payment.
			self::reconcile( $order, self::client_for( $order, 8 ), true );
			$order = wc_get_order( $order->get_id() );
			if ( self::is_settled( $order ) || Bachs_Subscriptions::has_open_charge( $order ) ) {
				throw new Bachs_Api_Exception( __( 'The saved card is already being charged for this order. Please wait a few minutes before paying another way.', 'bachs-woocommerce' ), 0, 'charge_in_progress' );
			}
		}

		$amount   = self::format_amount( $order->get_total() );
		$currency = strtoupper( $order->get_currency() );
		// Saving a card for a subscription can be the whole purpose of a checkout.
		$needs_card = Bachs_Subscriptions::needs_card( $order );
		$is_setup   = $needs_card && ( Bachs_Subscriptions::is_subscription( $order ) || ! self::is_positive_amount( $amount ) );
		if ( ( ! $is_setup && ! self::is_positive_amount( $amount ) ) || ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new Bachs_Api_Exception( __( 'The WooCommerce order total or currency is invalid.', 'bachs-woocommerce' ) );
		}

		$payload = array(
			'pricing'     => array(
				'currency' => $currency,
				'amount'   => $amount,
			),
			'success_url' => $gateway->get_return_url( $order ),
			'cancel_url'  => $order->get_checkout_payment_url(),
			'metadata'    => array(
				'integration' => 'woocommerce',
				'order_id'    => (string) $order->get_id(),
			),
		);

		$customer = self::customer_payload( $order );
		if ( ! empty( $customer ) ) {
			$payload['customer'] = $customer;
		}

		$environment = Bachs_Settings::environment();
		if ( $is_setup ) {
			unset( $payload['pricing'] );
		}
		if ( $needs_card ) {
			$payload = Bachs_Subscriptions::add_card_request( $order, $payload, $environment, $api );
		}
		$fingerprint = hash( 'sha256', wp_json_encode( array( $environment, $payload ) ) );
		$checkout_url = (string) $order->get_meta( self::META_CHECKOUT_URL, true );
		$expires_at = (string) $order->get_meta( self::META_CHECKOUT_EXPIRES, true );
		$stored_fingerprint = (string) $order->get_meta( self::META_CHECKOUT_FINGERPRINT, true );
		$stored_environment = (string) $order->get_meta( self::META_CHECKOUT_ENVIRONMENT, true );
		$stored_checkout_id = (string) $order->get_meta( self::META_CHECKOUT_ID, true );
		$known_session_expired = '' !== $stored_checkout_id && ! self::is_future_date( $expires_at );

		if ( $fingerprint === $stored_fingerprint && $environment === $stored_environment && '' !== $checkout_url && self::is_future_date( $expires_at ) ) {
			self::assert_checkout_url( $checkout_url, $environment );
			return array(
				'checkout_id'  => (string) $order->get_meta( self::META_CHECKOUT_ID, true ),
				'checkout_url' => $checkout_url,
				'expires_at'   => $expires_at,
				'reference'    => (string) $order->get_meta( self::META_CHECKOUT_REFERENCE, true ),
			);
		}

		$reference   = (string) $order->get_meta( self::META_CHECKOUT_REFERENCE, true );
		$idempotency = (string) $order->get_meta( self::META_CHECKOUT_IDEMPOTENCY, true );
		if ( $fingerprint !== $stored_fingerprint || $environment !== $stored_environment || '' === $reference || '' === $idempotency || $known_session_expired ) {
			$attempt      = str_replace( '-', '', wp_generate_uuid4() );
			$reference    = 'wc-' . $order->get_id() . '-' . substr( $attempt, 0, 18 );
			$idempotency  = 'wc-checkout-' . $order->get_id() . '-' . $attempt;

			$order->update_meta_data( self::META_CHECKOUT_REFERENCE, $reference );
			$order->update_meta_data( self::META_CHECKOUT_IDEMPOTENCY, $idempotency );
			$order->update_meta_data( self::META_CHECKOUT_FINGERPRINT, $fingerprint );
			$order->update_meta_data( self::META_CHECKOUT_ENVIRONMENT, $environment );
			$order->delete_meta_data( Bachs_Subscriptions::META_CHARGE );
			self::detach_checkout( $order );
			if ( $needs_card ) {
				Bachs_Subscriptions::expect_card( $order, $is_setup );
			}
			$order->save();
		}

		$payload['reference'] = $reference;
		$session = $api->create_checkout_session( $payload, $idempotency );
		if ( empty( $session['checkout_id'] ) || empty( $session['checkout_url'] ) || empty( $session['expires_at'] ) ) {
			throw new Bachs_Api_Exception( __( 'Bachs returned an incomplete checkout session.', 'bachs-woocommerce' ), 0, 'invalid_checkout_session' );
		}

		$session['checkout_id']  = sanitize_text_field( $session['checkout_id'] );
		$session['checkout_url'] = esc_url_raw( $session['checkout_url'] );
		$session['expires_at']   = sanitize_text_field( $session['expires_at'] );
		self::assert_checkout_url( $session['checkout_url'], $environment );

		$order->update_meta_data( self::META_CHECKOUT_ID, $session['checkout_id'] );
		$order->update_meta_data( self::META_CHECKOUT_URL, $session['checkout_url'] );
		$order->update_meta_data( self::META_CHECKOUT_EXPIRES, $session['expires_at'] );
		$order->update_meta_data( self::META_CHECKOUT_REFERENCE, $reference );
		$order->update_meta_data( self::META_NEXT_CHECK, time() + 10 * MINUTE_IN_SECONDS );
		$order->save();

		return $session;
	}

	/**
	 * Retire the current checkout session. The caller saves the order.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return void
	 */
	public static function detach_checkout( $order ) {
		$checkout_id = (string) $order->get_meta( self::META_CHECKOUT_ID, true );
		if ( '' !== $checkout_id ) {
			// The customer may still pay a session they left open in another tab.
			$order->add_meta_data( self::META_PREVIOUS_CHECKOUT_ID, $checkout_id );
		}
		$order->delete_meta_data( self::META_CHECKOUT_ID );
		$order->delete_meta_data( self::META_CHECKOUT_URL );
		$order->delete_meta_data( self::META_CHECKOUT_EXPIRES );
	}

	/**
	 * Apply a webhook event once, using stable Bachs and WooCommerce identifiers.
	 *
	 * @param array       $event Decoded, signature-verified webhook event.
	 * @param string|null $environment Environment whose secret signed the event.
	 * @return int|false Order ID when matched, false when no order matched.
	 * @throws RuntimeException When the order is busy and the event should be retried.
	 */
	public static function handle_event( $event, $environment = null ) {
		$data            = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		$type            = isset( $event['type'] ) ? strtolower( preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $event['type'] ) ) : '';
		$is_refund_event = 0 === strpos( $type, 'refund.' );

		if ( 'payment_method.saved' === $type ) {
			Bachs_Subscriptions::handle_saved_card( $data, null === $environment ? Bachs_Settings::environment() : $environment );
			return false;
		}
		if ( 0 === strpos( $type, 'payout.' ) ) {
			return false; // A payout's reference is unrelated to order references.
		}

		$order = self::find_order( $data, $is_refund_event );
		if ( ! $order ) {
			return false;
		}

		// A Sandbox event must never change a Live order, or the reverse.
		$order_environment = (string) $order->get_meta( self::META_CHECKOUT_ENVIRONMENT, true );
		if ( null !== $environment && '' !== $order_environment && $environment !== $order_environment ) {
			return false;
		}

		$lock = self::lock_order( $order->get_id() );
		try {
			$order = wc_get_order( $order->get_id() );
			if ( ! $order instanceof WC_Order ) {
				return false;
			}
			self::apply_event( $order, $type, $data, isset( $event['id'] ) ? sanitize_text_field( $event['id'] ) : '', $is_refund_event );
			return (int) $order->get_id();
		} finally {
			Bachs_Lock::release( $lock );
		}
	}

	/**
	 * Route a matched event while holding the order lock.
	 *
	 * @param WC_Order $order Fresh WooCommerce order.
	 * @param string   $type Event type.
	 * @param array    $data Event data.
	 * @param string   $id Event ID.
	 * @param bool     $is_refund_event Whether the event describes a refund.
	 * @return void
	 */
	private static function apply_event( $order, $type, $data, $id, $is_refund_event ) {
		if ( '' !== $id && self::has_processed_event( $order, $id ) ) {
			return;
		}

		if ( ! self::event_matches_order( $order, $data, $is_refund_event ) ) {
			$order->add_order_note( __( 'A signed Bachs event did not match this order\'s stored checkout identifiers. No payment state was changed.', 'bachs-woocommerce' ) );
			self::remember_event( $order, $id );
			return;
		}

		$checkout_id = self::text( $data, 'checkout_id' );
		$is_current  = '' === $checkout_id || $checkout_id === (string) $order->get_meta( self::META_CHECKOUT_ID, true );

		if ( Bachs_Subscriptions::is_subscription( $order ) && 'checkout.completed' !== $type ) {
			return; // Payments belong to orders. A subscription only waits for its card.
		}

		switch ( $type ) {
			case 'collection.succeeded':
				self::apply_success( $order, $data, __( 'Payment confirmed by a signed Bachs webhook.', 'bachs-woocommerce' ) );
				break;

			case 'checkout.completed':
				if ( $is_current ) {
					Bachs_Subscriptions::complete_setup( $order );
				}
				break;

			case 'collection.failed':
				if ( $is_current && 'expired' !== strtolower( self::text( $data, 'status' ) ) ) {
					$reason  = self::text( $data, 'reason' );
					$message = Bachs_Subscriptions::has_open_charge( $order ) ? __( 'The renewal charge on the saved card failed.', 'bachs-woocommerce' ) : __( 'A Bachs payment attempt failed. The customer can still try again.', 'bachs-woocommerce' );
					self::apply_failure( $order, '' === $reason ? $message : $message . ' ' . $reason, 'failed' );
				}
				break;

			case 'collection.underpaid':
				self::apply_failure( $order, self::underpaid_message( $data ), 'on-hold' );
				break;

			case 'checkout.expired':
				if ( $is_current ) {
					self::note_expired_checkout( $order );
				}
				break;

			case 'refund.created':
				self::apply_refund_status( $order, $data, 'processing' );
				break;

			case 'refund.paid':
				self::apply_refund_status( $order, $data, 'success' );
				break;

			case 'refund.failed':
				self::apply_refund_status( $order, $data, 'failed' );
				break;

			case 'dispute.created':
			case 'dispute.updated':
			case 'dispute.won':
			case 'dispute.lost':
				self::apply_dispute( $order, $data, $type );
				break;

			default:
				return;
		}

		self::remember_event( $order, $id );
	}

	/**
	 * Reconcile an order using authenticated Bachs API responses.
	 *
	 * @param WC_Order         $order WooCommerce order.
	 * @param Bachs_Api_Client $api Bachs API client for the order's environment.
	 * @param bool             $quiet Skip notes that only say nothing has changed.
	 * @return bool Whether Bachs returned a payment for this order.
	 * @throws Bachs_Api_Exception When the API request fails.
	 * @throws RuntimeException When another request is updating the order.
	 */
	public static function reconcile( $order, $api, $quiet = false ) {
		$lock = self::lock_order( $order->get_id() );
		try {
			$order = wc_get_order( $order->get_id() );
			return $order instanceof WC_Order && self::reconcile_locked( $order, $api, $quiet );
		} finally {
			Bachs_Lock::release( $lock );
		}
	}

	/**
	 * Build an API client for the environment that created the order's checkout.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param int      $timeout Request timeout in seconds.
	 * @return Bachs_Api_Client
	 */
	public static function client_for( $order, $timeout = 20 ) {
		$environment = (string) $order->get_meta( self::META_CHECKOUT_ENVIRONMENT, true );
		return new Bachs_Api_Client( in_array( $environment, array( 'sandbox', 'live' ), true ) ? $environment : null, $timeout );
	}

	/**
	 * Retrieve provider state while holding the order lock.
	 *
	 * @param WC_Order         $order Fresh WooCommerce order.
	 * @param Bachs_Api_Client $api Bachs API client.
	 * @param bool             $quiet Skip notes that only say nothing has changed.
	 * @return bool
	 * @throws Bachs_Api_Exception When the API request fails.
	 */
	private static function reconcile_locked( $order, $api, $quiet ) {
		$checkout_id = (string) $order->get_meta( self::META_CHECKOUT_ID, true );
		$charge_id   = (string) $order->get_meta( self::META_CHARGE_ID, true );

		if ( Bachs_Subscriptions::has_open_charge( $order ) && ! self::is_settled( $order ) ) {
			self::apply_payment_record( $order, Bachs_Subscriptions::resolve_charge( $order, $api ), $quiet );
			return true;
		}

		if ( '' === $charge_id && '' !== $checkout_id ) {
			$session = $api->retrieve_checkout_session( $checkout_id );
			if ( Bachs_Subscriptions::is_setup( $order ) ) {
				if ( 'completed' === strtolower( self::text( $session, 'status' ) ) ) {
					Bachs_Subscriptions::complete_setup( $order );
					return true;
				}
				return false;
			}
			if ( isset( $session['charge'] ) && is_array( $session['charge'] ) ) {
				$charge_id = self::charge_id( $session['charge'] );
			}
			if ( '' === $charge_id ) {
				if ( 'expired' === strtolower( self::text( $session, 'status' ) ) ) {
					if ( ! $quiet ) {
						self::note_expired_checkout( $order );
					}
				} elseif ( ! $quiet ) {
					$order->add_order_note( __( 'Bachs reconciliation found no payment attempt for this checkout session.', 'bachs-woocommerce' ) );
				}
				return false;
			}
		}

		if ( '' === $charge_id ) {
			if ( ! $quiet ) {
				$order->add_order_note( __( 'Bachs reconciliation is not available because this order has no checkout session or charge ID.', 'bachs-woocommerce' ) );
			}
			return false;
		}

		$payment = $api->retrieve_payment( $charge_id );
		self::apply_payment_record( $order, $payment, $quiet );

		$refund_status   = (string) $order->get_meta( self::META_REFUND_STATUS, true );
		$refund_reported = in_array( strtolower( self::text( $payment, 'status' ) ), array( 'refunded', 'partially_refunded', 'auto_refunded' ), true );
		$refund_open     = in_array( $refund_status, array( 'requesting', 'processing', 'recording', 'success' ), true ) || $refund_reported;
		if ( $refund_open && '' === (string) $order->get_meta( self::META_REFUND_LOCAL_ID, true ) ) {
			try {
				$refund = $api->retrieve_refund_by_charge( $charge_id );
				$status = strtolower( self::text( $refund, 'status' ) );
				if ( in_array( $status, array( 'success', 'failed', 'processing' ), true ) ) {
					self::apply_refund_status( $order, $refund, $status, $quiet );
				}
			} catch ( Bachs_Api_Exception $exception ) {
				if ( 'not_found' !== $exception->get_error_code() ) {
					throw $exception;
				}
			}
		}

		return true;
	}

	/**
	 * Apply the provider's payment state after an authenticated API retrieval.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $payment Bachs payment object.
	 * @param bool     $quiet Skip notes that only say nothing has changed.
	 * @return void
	 */
	private static function apply_payment_record( $order, $payment, $quiet = false ) {
		$status = strtolower( self::text( $payment, 'status' ) );
		$data   = $payment;
		$data['charge_id'] = self::charge_id( $payment );

		if ( 'succeeded' === $status ) {
			self::apply_success( $order, $data, __( 'Payment confirmed directly with the Bachs API.', 'bachs-woocommerce' ) );
		} elseif ( 'accepted' === $status || 'overpaid' === $status ) {
			self::apply_failure( $order, __( 'Bachs accepted a payment amount that differs from the WooCommerce order. Review the payment before fulfilling the order.', 'bachs-woocommerce' ), 'on-hold' );
		} elseif ( in_array( $status, array( 'refunded', 'partially_refunded', 'auto_refunded' ), true ) ) {
			// Refund state is reconciled separately from the charge's payment state.
			return;
		} elseif ( 'underpaid' === $status ) {
			self::apply_failure( $order, self::underpaid_message( $data ), 'on-hold' );
		} elseif ( 'failed' === $status ) {
			self::apply_failure( $order, trim( __( 'Bachs confirms that the payment failed. The customer can try again.', 'bachs-woocommerce' ) . ' ' . self::text( $payment, 'failure_message' ) ), 'failed' );
		} elseif ( $quiet ) {
			return;
		} elseif ( in_array( $status, array( 'expired', 'cancelled', 'incomplete' ), true ) ) {
			self::note_expired_checkout( $order );
		} else {
			$order->add_order_note( __( 'Bachs reconciliation found that the payment is still pending. The order was not fulfilled.', 'bachs-woocommerce' ) );
		}
	}

	/**
	 * Apply a refund object returned by an authenticated Bachs API request.
	 *
	 * Webhooks and API reconciliation share the same transition logic so a
	 * missed event can be repaired without creating a second local refund.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $refund Bachs refund object.
	 * @return string Applied provider status.
	 * @throws RuntimeException When the response is unsupported or the order is busy.
	 */
	public static function apply_refund_record( $order, $refund ) {
		$status = strtolower( self::text( $refund, 'status' ) );
		if ( ! in_array( $status, array( 'processing', 'success', 'failed' ), true ) ) {
			throw new RuntimeException( 'Bachs returned an unsupported refund status.' );
		}

		$lock = self::lock_order( $order->get_id() );
		try {
			$order = wc_get_order( $order->get_id() );
			if ( ! $order instanceof WC_Order ) {
				throw new RuntimeException( 'The WooCommerce order could not be reloaded.' );
			}
			self::apply_refund_status( $order, $refund, $status );
		} finally {
			Bachs_Lock::release( $lock );
		}
		return $status;
	}

	/**
	 * Serialize every state change for one order across webhooks and requests.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array Lock handle.
	 * @throws RuntimeException When the order stays busy.
	 */
	private static function lock_order( $order_id ) {
		$lock = Bachs_Lock::acquire( 'order_' . absint( $order_id ), 4 );
		if ( false === $lock ) {
			throw new RuntimeException( 'Another request is updating this order.' );
		}
		return $lock;
	}

	/**
	 * Find an order using the checkout, reference, or charge IDs from Bachs.
	 *
	 * @param array $data Event data.
	 * @param bool  $is_refund_event Whether the reference belongs to a refund.
	 * @return WC_Order|false
	 */
	private static function find_order( $data, $is_refund_event = false ) {
		$checkout_id = self::text( $data, 'checkout_id' );
		$lookups     = array(
			array( self::META_CHECKOUT_ID, $checkout_id ),
			array( self::META_PREVIOUS_CHECKOUT_ID, $checkout_id ),
			array( self::META_CHARGE_ID, self::charge_id( $data ) ),
		);
		if ( $is_refund_event ) {
			// A refund's `reference` belongs to the refund, not the checkout session.
			$lookups[] = array( self::META_REFUND_REFERENCE, self::text( $data, 'reference' ) );
			$lookups[] = array( self::META_REFUND_ID, self::text( $data, 'refund_id' ) );
		} else {
			$lookups[] = array( self::META_CHECKOUT_REFERENCE, self::text( $data, 'reference' ) );
		}

		foreach ( $lookups as $lookup ) {
			list( $meta_key, $value ) = $lookup;
			if ( '' === $value ) {
				continue;
			}

			// Legacy order storage ignores `meta_query` and would return the newest
			// order. The meta_key/meta_value pair works with both storage engines.
			$orders = wc_get_orders(
				Bachs_Subscriptions::query_scope() + array(
					'limit'        => 1,
					'meta_key'     => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value'   => $value, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_compare' => '=',
				)
			);

			// Check the stored value too, so a query quirk can never pick a wrong order.
			if ( ! empty( $orders ) && $orders[0] instanceof WC_Order && in_array( $value, self::meta_values( $orders[0], $meta_key ), true ) ) {
				return $orders[0];
			}
		}

		return false;
	}

	/**
	 * Check every correlation identifier present in an event, not just the one
	 * that happened to find the order. This prevents mismatched references from
	 * changing an otherwise unrelated WooCommerce order.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $data Provider event data.
	 * @param bool     $is_refund_event Whether the event describes a refund.
	 * @return bool
	 */
	private static function event_matches_order( $order, $data, $is_refund_event = false ) {
		$checkout_id = self::text( $data, 'checkout_id' );
		if ( '' !== $checkout_id ) {
			$known = array_merge( self::meta_values( $order, self::META_CHECKOUT_ID ), self::meta_values( $order, self::META_PREVIOUS_CHECKOUT_ID ) );
			if ( ! empty( $known ) ) {
				return in_array( $checkout_id, $known, true );
			}
		}

		$charge_id = self::charge_id( $data );
		$stored    = (string) $order->get_meta( self::META_CHARGE_ID, true );
		if ( '' !== $charge_id && '' !== $stored ) {
			return $charge_id === $stored;
		}

		if ( ! $is_refund_event ) {
			$reference = self::text( $data, 'reference' );
			$stored    = (string) $order->get_meta( self::META_CHECKOUT_REFERENCE, true );
			return '' === $reference || '' === $stored || $reference === $stored;
		}

		return true;
	}

	/**
	 * Validate and complete a confirmed payment without trusting browser redirects.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $data Payment event or API data.
	 * @param string   $confirmation Order note that says how payment was confirmed.
	 * @return void
	 * @throws Bachs_Api_Exception When a needed price check could not reach Bachs.
	 */
	private static function apply_success( $order, $data, $confirmation ) {
		$charge_id = self::charge_id( $data );
		$amount    = self::text( $data, 'amount' );
		$currency  = strtoupper( self::text( $data, 'currency' ) );
		$status    = strtolower( self::text( $data, 'status' ) );
		$status    = '' === $status ? 'succeeded' : $status;

		$existing_charge = (string) $order->get_meta( self::META_CHARGE_ID, true );
		if ( '' !== $charge_id && '' !== $existing_charge && $existing_charge !== $charge_id ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: Bachs charge ID. */
					__( 'Bachs reported a second payment (%s) for this order. The customer may have paid twice. Check both payments in Bachs and refund the extra one there.', 'bachs-woocommerce' ),
					$charge_id
				)
			);
			return;
		}

		// Check the price before saving anything, so a network failure can be retried cleanly.
		$direct_match = self::amounts_match( self::format_amount( $order->get_total() ), $amount ) && strtoupper( $order->get_currency() ) === $currency;
		$confirmed    = 'succeeded' === $status && '' !== $charge_id && ( $direct_match || self::is_settled( $order ) || Bachs_Subscriptions::charge_covers_order( $order, $charge_id, self::text( $data, 'reference' ) ) || self::session_confirms_order( $order, $data, $charge_id ) );

		if ( '' !== $charge_id ) {
			$order->update_meta_data( self::META_CHARGE_ID, $charge_id );
		}
		$settlement_currency = strtoupper( self::text( $data, 'settlement_currency' ) );
		if ( preg_match( '/^[A-Z]{3}$/', $settlement_currency ) ) {
			$order->update_meta_data( self::META_SETTLEMENT_CURRENCY, $settlement_currency );
		}
		$method = self::payment_method_label( $data );
		if ( '' !== $method ) {
			$order->update_meta_data( self::META_PAYMENT_METHOD, $method );
		}
		Bachs_Subscriptions::close_charge( $order, 'done' );
		Bachs_Subscriptions::note_paid_card( $order, $data );
		$order->save();

		if ( self::is_settled( $order ) ) {
			Bachs_Subscriptions::link_card( $order );
			return;
		}

		if ( ! $confirmed ) {
			$order->update_status( 'on-hold', __( 'Bachs reported a payment, but its status, amount, or currency did not match the WooCommerce order. Verify it in Bachs before fulfilling.', 'bachs-woocommerce' ) );
			return;
		}

		$order->payment_complete( $charge_id );
		if ( ! $direct_match ) {
			$confirmation .= ' ' . sprintf(
				/* translators: 1: amount, 2: currency. */
				__( 'The customer paid %1$s %2$s, and Bachs confirms this covers the full order price.', 'bachs-woocommerce' ),
				$amount,
				$currency
			);
		}
		if ( '' !== $method ) {
			/* translators: %s: payment method. */
			$confirmation .= ' ' . sprintf( __( 'Payment method: %s.', 'bachs-woocommerce' ), $method );
		}
		$order->add_order_note( $confirmation );
		Bachs_Subscriptions::link_card( wc_get_order( $order->get_id() ) );
	}

	/**
	 * Confirm a payment made in another currency against the session's own price.
	 *
	 * Customers may pay in a local currency or crypto, so the charge can differ
	 * from the order while still covering it. The checkout session keeps the base
	 * price this store set, which is what must equal the order total.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $data Payment data.
	 * @param string   $charge_id Bachs charge ID.
	 * @return bool
	 * @throws Bachs_Api_Exception When Bachs could not be reached, so the caller can retry.
	 */
	private static function session_confirms_order( $order, $data, $charge_id ) {
		$checkout_id = self::text( $data, 'checkout_id' );
		if ( '' === $checkout_id ) {
			$checkout_id = (string) $order->get_meta( self::META_CHECKOUT_ID, true );
		}
		if ( '' === $checkout_id ) {
			return false;
		}

		try {
			$session = self::client_for( $order, 5 )->retrieve_checkout_session( $checkout_id );
		} catch ( Bachs_Api_Exception $exception ) {
			if ( $exception->is_definitive_rejection() ) {
				return false;
			}
			throw $exception;
		}

		$charge = isset( $session['charge'] ) && is_array( $session['charge'] ) ? $session['charge'] : array();
		return 'completed' === strtolower( self::text( $session, 'status' ) )
			&& 'succeeded' === strtolower( self::text( $session, 'payment_status' ) )
			&& self::charge_id( $charge ) === $charge_id
			&& 'succeeded' === strtolower( self::text( $charge, 'status' ) )
			&& strtoupper( self::text( $session, 'currency' ) ) === strtoupper( $order->get_currency() )
			&& self::amounts_match( self::format_amount( $order->get_total() ), self::text( $session, 'amount' ) );
	}

	/**
	 * Apply a non-success state without letting a late event undo payment.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param string   $message Order note.
	 * @param string   $status WooCommerce target state.
	 * @return void
	 */
	private static function apply_failure( $order, $message, $status ) {
		// An on-hold order may hold real money, so a failed attempt must not reopen it.
		Bachs_Subscriptions::close_charge( $order, 'failed' );
		$from = 'on-hold' === $status ? array( 'pending', 'failed', 'cancelled' ) : array( 'pending' );
		if ( ! self::is_settled( $order ) && $order->has_status( $from ) ) {
			$order->update_status( $status, $message );
		}
	}

	/**
	 * Note an expired session while keeping the order payable.
	 *
	 * Expiry is not always final: a bank transfer already on its way can still
	 * complete, and the customer can start a new checkout from the pay page.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return void
	 */
	private static function note_expired_checkout( $order ) {
		if ( ! self::is_settled( $order ) && $order->needs_payment() ) {
			$order->add_order_note( __( 'The Bachs checkout expired without a payment. The customer can still pay from the order payment page, which starts a new checkout.', 'bachs-woocommerce' ) );
		}
	}

	/**
	 * Describe an underpayment, including the amounts when Bachs sends them.
	 *
	 * @param array $data Event or payment data.
	 * @return string
	 */
	private static function underpaid_message( $data ) {
		$message = __( 'Bachs reported an underpaid collection. Review the payment before fulfilling this order.', 'bachs-woocommerce' );
		if ( '' !== self::text( $data, 'amount_paid' ) && '' !== self::text( $data, 'amount_remaining' ) ) {
			$message .= ' ' . sprintf(
				/* translators: 1: amount paid, 2: amount remaining, 3: currency. */
				__( 'Paid: %1$s. Remaining: %2$s %3$s.', 'bachs-woocommerce' ),
				self::text( $data, 'amount_paid' ),
				self::text( $data, 'amount_remaining' ),
				self::text( $data, 'currency' )
			);
		}
		return $message;
	}

	/**
	 * Check whether an order was ever paid, including after a full refund.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool
	 */
	public static function is_settled( $order ) {
		return $order->is_paid() || $order->get_date_paid() || $order->has_status( 'refunded' );
	}

	/**
	 * Record a card dispute so staff see it on the order it concerns.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $data Dispute event data.
	 * @param string   $type Event type.
	 * @return void
	 */
	private static function apply_dispute( $order, $data, $type ) {
		$previous = (string) $order->get_meta( self::META_DISPUTE_STATUS, true );
		$status   = sanitize_key( self::text( $data, 'status' ) );
		if ( in_array( $previous, array( 'won', 'lost' ), true ) && ! in_array( $status, array( 'won', 'lost' ), true ) && self::text( $data, 'dispute_id' ) === (string) $order->get_meta( self::META_DISPUTE_ID, true ) ) {
			return; // An older event arrived after the outcome.
		}

		$order->update_meta_data( self::META_DISPUTE_ID, self::text( $data, 'dispute_id' ) );
		$order->update_meta_data( self::META_DISPUTE_STATUS, $status );
		$order->update_meta_data( self::META_DISPUTE_DEADLINE, self::text( $data, 'response_deadline_at' ) );
		$order->save();

		if ( 'dispute.won' === $type ) {
			$order->add_order_note( __( 'Bachs reports that you won the payment dispute on this order.', 'bachs-woocommerce' ) );
		} elseif ( 'dispute.lost' === $type ) {
			$order->add_order_note( __( 'Bachs reports that the payment dispute on this order was lost. The disputed amount goes back to the customer, so do not refund it again.', 'bachs-woocommerce' ) );
		} elseif ( 'dispute.created' === $type ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: currency, 3: reason, 4: response deadline. */
					__( 'The customer disputed this payment with their bank: %1$s %2$s, reason "%3$s". Respond in WooCommerce → Bachs tools → Disputes before %4$s. Do not refund the order while the dispute is open.', 'bachs-woocommerce' ),
					self::text( $data, 'amount' ),
					self::text( $data, 'currency' ),
					str_replace( '_', ' ', self::text( $data, 'reason' ) ),
					self::text( $data, 'response_deadline_at' )
				)
			);
		}
	}

	/**
	 * Record an asynchronous refund outcome from Bachs.
	 *
	 * An order tracks its latest refund request in metadata. Some payments take
	 * several refunds, so an event for another refund is recorded on its own and
	 * never changes the state of the request in progress.
	 *
	 * @param WC_Order $order Fresh WooCommerce order, already locked.
	 * @param array    $data Refund data.
	 * @param string   $status Provider refund status.
	 * @param bool     $quiet Skip notes that only say nothing has changed.
	 * @return void
	 */
	private static function apply_refund_status( $order, $data, $status, $quiet = false ) {
		$refund_id = self::text( $data, 'refund_id' );
		$reference = self::text( $data, 'reference' );
		$charge_id = self::text( $data, 'charge_id' );
		$stored_charge_id = (string) $order->get_meta( self::META_CHARGE_ID, true );
		if ( '' !== $charge_id && '' !== $stored_charge_id && $charge_id !== $stored_charge_id ) {
			$order->add_order_note( __( 'A Bachs refund event referenced a different charge ID than the one stored for this order. No refund state was changed.', 'bachs-woocommerce' ) );
			return;
		}

		$current_status = (string) $order->get_meta( self::META_REFUND_STATUS, true );
		$is_tracked     = self::is_tracked_refund( $order, $refund_id, $reference );
		$is_open        = in_array( $current_status, array( 'requesting', 'processing', 'recording' ), true );

		if ( ! $is_tracked ) {
			if ( self::find_local_refund( $order, $refund_id, $reference ) ) {
				return;
			}
			if ( $is_open ) {
				if ( 'success' === $status ) {
					self::record_successful_refund( $order, $data, $refund_id, $reference );
				}
				return;
			}
			if ( 'failed' === $status ) {
				return;
			}
			// Someone started this refund outside WooCommerce. Track it from here.
			$order->update_meta_data( self::META_REFUND_REFERENCE, $reference );
			$order->update_meta_data( self::META_REFUND_ID, $refund_id );
			$order->delete_meta_data( self::META_REFUND_AMOUNT );
			$order->delete_meta_data( self::META_REFUND_REASON );
			$order->delete_meta_data( self::META_REFUND_LOCAL_ID );
			$current_status = '';
		}

		// Success is final, and a repeated outcome needs no second note.
		if ( 'success' === $current_status && ( 'success' !== $status || '' !== (string) $order->get_meta( self::META_REFUND_LOCAL_ID, true ) ) ) {
			return;
		}
		if ( 'failed' === $current_status && 'success' !== $status ) {
			return;
		}

		if ( '' !== $refund_id ) {
			$order->update_meta_data( self::META_REFUND_ID, $refund_id );
		}

		if ( 'processing' === $status ) {
			$order->update_meta_data( self::META_REFUND_STATUS, 'processing' );
			if ( ! $quiet ) {
				$order->update_meta_data( self::META_NEXT_CHECK, time() + 10 * MINUTE_IN_SECONDS );
			}
			$order->save();
			if ( 'processing' !== $current_status ) {
				$order->add_order_note( self::native_refund( $order ) ? __( 'Bachs accepted the refund and is processing it. If it fails, WooCommerce removes the refund from this order.', 'bachs-woocommerce' ) : __( 'Bachs accepted the refund and is processing it. WooCommerce will record it after the refund succeeds.', 'bachs-woocommerce' ) );
			}
			return;
		}

		if ( 'failed' === $status ) {
			$order->update_meta_data( self::META_REFUND_STATUS, 'failed' );
			$order->save();
			$order->add_order_note( __( 'Bachs reported that the refund failed. No money was returned; review the order and retry if appropriate.', 'bachs-woocommerce' ) );
			self::undo_native_refund( $order );
			return;
		}

		$order->save();
		$local_refund = self::record_successful_refund( $order, $data, $refund_id, $reference );

		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( self::META_REFUND_LOCAL_ID, $local_refund ? $local_refund->get_id() : 'manual' );
		$order->update_meta_data( self::META_REFUND_STATUS, 'success' );
		// The wallet address is needed only until the refund is confirmed.
		$order->delete_meta_data( self::META_REFUND_ADDRESS );
		$order->save();
		$order->add_order_note( __( 'Bachs confirmed that the refund was sent to the customer. Their bank or wallet may take several days to show it.', 'bachs-woocommerce' ) );
	}

	/**
	 * Check whether refund data describes the request tracked on the order.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param string   $refund_id Bachs refund ID.
	 * @param string   $reference Refund reference.
	 * @return bool
	 */
	public static function is_tracked_refund( $order, $refund_id, $reference ) {
		$stored_reference = (string) $order->get_meta( self::META_REFUND_REFERENCE, true );
		$stored_id        = (string) $order->get_meta( self::META_REFUND_ID, true );
		if ( '' === $refund_id && '' === $reference ) {
			return true;
		}
		return ( '' !== $reference && $reference === $stored_reference ) || ( '' !== $refund_id && $refund_id === $stored_id );
	}

	/**
	 * Create exactly one WooCommerce refund after Bachs confirms settlement.
	 *
	 * Provider IDs are attached before WooCommerce's first save, so a webhook
	 * retry can find the refund after an interrupted request.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $data Provider refund record.
	 * @param string   $refund_id Bachs refund ID, when supplied.
	 * @param string   $reference Refund reference, when supplied.
	 * @return WC_Order_Refund|null Local refund, or null when staff must record it.
	 * @throws RuntimeException When WooCommerce cannot safely record the refund.
	 */
	private static function record_successful_refund( $order, $data, $refund_id, $reference ) {
		$existing = self::find_local_refund( $order, $refund_id, $reference );
		if ( ! $existing && self::is_tracked_refund( $order, $refund_id, $reference ) ) {
			$existing = self::native_refund( $order );
		}
		if ( $existing ) {
			return $existing;
		}

		$amount = self::refund_amount_in_order_currency( $order, $data, $refund_id, $reference );
		if ( null === $amount ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: Bachs refund ID. */
					__( 'Bachs refunded %1$s in the settlement currency (refund %2$s). WooCommerce could not work out the amount in the order currency, so no refund was recorded here. Record it with the Refund button, choosing the manual option.', 'bachs-woocommerce' ),
					self::text( $data, 'refunded_amount' ),
					$refund_id
				)
			);
			return null;
		}

		$attach_provider_ids = static function ( $refund ) use ( $refund_id, $reference ) {
			if ( ! $refund instanceof WC_Order_Refund ) {
				return;
			}
			if ( '' !== $refund_id ) {
				$refund->update_meta_data( '_bachs_refund_id', $refund_id );
			}
			if ( '' !== $reference ) {
				$refund->update_meta_data( '_bachs_refund_reference', $reference );
			}
		};

		add_action( 'woocommerce_create_refund', $attach_provider_ids, 10, 1 );
		try {
			$local_refund = wc_create_refund(
				array(
					'amount'         => $amount,
					'reason'         => self::is_tracked_refund( $order, $refund_id, $reference ) ? (string) $order->get_meta( self::META_REFUND_REASON, true ) : self::text( $data, 'reason' ),
					'order_id'       => $order->get_id(),
					'refund_payment' => false,
					'restock_items'  => false,
				)
			);
		} finally {
			remove_action( 'woocommerce_create_refund', $attach_provider_ids, 10 );
		}

		if ( ! $local_refund instanceof WC_Order_Refund ) {
			throw new RuntimeException( 'WooCommerce could not record the confirmed Bachs refund.' );
		}
		return $local_refund;
	}

	/**
	 * Return the refund WooCommerce's own Refund button made for the current request.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return WC_Order_Refund|false
	 */
	private static function native_refund( $order ) {
		$id     = absint( $order->get_meta( self::META_REFUND_NATIVE_ID, true ) );
		$refund = $id ? wc_get_order( $id ) : false;
		return $refund instanceof WC_Order_Refund && $refund->get_parent_id() === $order->get_id() ? $refund : false;
	}

	/**
	 * Remove a WooCommerce refund whose money never reached the customer.
	 *
	 * The Refund button records a refund at once, but Bachs can still fail it later.
	 *
	 * @param WC_Order $order Fresh WooCommerce order, already locked.
	 * @return void
	 */
	private static function undo_native_refund( $order ) {
		$refund = self::native_refund( $order );
		if ( ! $refund || $order->has_status( array( 'trash' ) ) ) {
			return;
		}
		$amount    = wp_strip_all_tags( html_entity_decode( wc_price( $refund->get_amount(), array( 'currency' => $order->get_currency() ) ), ENT_QUOTES, 'UTF-8' ) );
		$refund_id = $refund->get_id();
		$refund->delete( true );
		do_action( 'woocommerce_refund_deleted', $refund_id, $order->get_id() );

		$order    = wc_get_order( $order->get_id() );
		$previous = (string) $order->get_meta( self::META_REFUND_OLD_STATUS, true );
		$order->delete_meta_data( self::META_REFUND_NATIVE_ID );
		$order->delete_meta_data( self::META_REFUND_OLD_STATUS );
		$order->save();
		/* translators: %s: amount. */
		$note = sprintf( __( 'The %s refund was removed from this order because Bachs could not complete it. If you restocked items, correct their stock. The customer may have received a refund email, so let them know.', 'bachs-woocommerce' ), $amount );
		if ( $order->has_status( 'refunded' ) && '' !== $previous ) {
			// Going back to Completed must not email the customer that the order is complete again.
			add_filter( 'woocommerce_email_enabled_customer_completed_order', '__return_false', 99 );
			$order->update_status( $previous, $note );
			remove_filter( 'woocommerce_email_enabled_customer_completed_order', '__return_false', 99 );
			return;
		}
		$order->add_order_note( $note );
	}

	/**
	 * Work out a refund's value in the order currency.
	 *
	 * Bachs reports refunds in the payment's settlement currency, which can differ
	 * from the order currency. Recording that figure as is would be wrong, so an
	 * amount that cannot be established safely is left for staff.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $data Refund data.
	 * @param string   $refund_id Bachs refund ID.
	 * @param string   $reference Refund reference.
	 * @return string|null Decimal amount, or null when it cannot be established.
	 * @throws Bachs_Api_Exception When Bachs could not be reached, so the caller can retry.
	 */
	private static function refund_amount_in_order_currency( $order, $data, $refund_id, $reference ) {
		$remaining = self::format_amount( $order->get_remaining_refund_amount() );
		if ( ! self::is_positive_amount( $remaining ) ) {
			return null;
		}

		// This store requested the refund, so it already knows the amount.
		$requested = (string) $order->get_meta( self::META_REFUND_AMOUNT, true );
		if ( '' !== $requested && '' !== $reference && $reference === (string) $order->get_meta( self::META_REFUND_REFERENCE, true ) ) {
			return (float) $requested > (float) $remaining ? $remaining : $requested;
		}

		$charge_id = (string) $order->get_meta( self::META_CHARGE_ID, true );
		$currency  = strtoupper( self::text( $data, 'currency' ) );
		$currency  = '' === $currency ? (string) $order->get_meta( self::META_SETTLEMENT_CURRENCY, true ) : $currency;
		try {
			$api = self::client_for( $order, 5 );
			if ( '' === $currency && '' !== $charge_id ) {
				$record   = $api->retrieve_refund_by_charge( $charge_id );
				$currency = self::text( $record, 'refund_id' ) === $refund_id ? strtoupper( self::text( $record, 'currency' ) ) : '';
			}
			if ( '' !== $currency && strtoupper( $order->get_currency() ) === $currency ) {
				$value = self::text( $data, 'refunded_amount' );
				$value = self::format_amount( '' === $value ? self::text( $data, 'requested_amount' ) : $value );
				if ( ! self::is_positive_amount( $value ) ) {
					return null;
				}
				return (float) $value > (float) $remaining ? $remaining : $value;
			}
			// A fully refunded payment covers the whole order in any currency.
			$payment = '' === $charge_id ? array() : $api->retrieve_payment( $charge_id );
			return in_array( strtolower( self::text( $payment, 'status' ) ), array( 'refunded', 'auto_refunded' ), true ) ? $remaining : null;
		} catch ( Bachs_Api_Exception $exception ) {
			if ( $exception->is_definitive_rejection() ) {
				return null;
			}
			throw $exception;
		}
	}

	/**
	 * Recover a local refund created before an interrupted webhook request.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param string $provider_refund_id Bachs refund ID.
	 * @param string $reference Bachs refund reference.
	 * @return WC_Order_Refund|false
	 */
	public static function find_local_refund( $order, $provider_refund_id, $reference ) {
		foreach ( $order->get_refunds() as $refund ) {
			if ( '' !== $provider_refund_id && $provider_refund_id === (string) $refund->get_meta( '_bachs_refund_id', true ) ) {
				return $refund;
			}
			if ( '' !== $reference && $reference === (string) $refund->get_meta( '_bachs_refund_reference', true ) ) {
				return $refund;
			}
		}

		return false;
	}

	/**
	 * Read a scalar provider field as sanitized text.
	 *
	 * @param array  $data Provider data.
	 * @param string $key Field name.
	 * @return string
	 */
	private static function text( $data, $key ) {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? sanitize_text_field( (string) $data[ $key ] ) : '';
	}

	/**
	 * Read a charge ID, which Bachs names differently in events and API objects.
	 *
	 * @param array $data Provider data.
	 * @return string
	 */
	private static function charge_id( $data ) {
		$charge_id = self::text( $data, 'charge_id' );
		return '' === $charge_id ? self::text( $data, 'payment_id' ) : $charge_id;
	}

	/**
	 * Read every value stored under a metadata key.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param string   $key Metadata key.
	 * @return array
	 */
	private static function meta_values( $order, $key ) {
		$values = array();
		foreach ( (array) $order->get_meta( $key, false ) as $meta ) {
			$value = is_object( $meta ) ? $meta->value : $meta;
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$values[] = (string) $value;
			}
		}
		return $values;
	}

	/**
	 * Describe how the customer paid, such as "Visa •••• 4242".
	 *
	 * @param array $data Payment data.
	 * @return string
	 */
	private static function payment_method_label( $data ) {
		$details = isset( $data['payment_method_details'] ) && is_array( $data['payment_method_details'] ) ? $data['payment_method_details'] : array();
		$card    = isset( $details['card'] ) && is_array( $details['card'] ) ? $details['card'] : array();
		if ( '' !== self::text( $card, 'last4' ) ) {
			return trim( ucfirst( self::text( $card, 'brand' ) ) . ' •••• ' . self::text( $card, 'last4' ) );
		}
		$method = '' !== self::text( $details, 'type' ) ? self::text( $details, 'type' ) : self::text( $data, 'payment_method' );
		return ucfirst( strtolower( str_replace( '_', ' ', $method ) ) );
	}

	/**
	 * Keep a bounded list of processed IDs on the order for webhook deduplication.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param string $event_id Provider event ID.
	 * @return void
	 */
	private static function remember_event( $order, $event_id ) {
		if ( '' === $event_id ) {
			return;
		}
		// Reload first: applying the event may have saved newer metadata.
		$order = wc_get_order( $order->get_id() );
		$ids = $order->get_meta( self::META_EVENT_IDS, true );
		$ids = is_array( $ids ) ? $ids : array();
		$ids[] = $event_id;
		$ids = array_values( array_unique( array_slice( $ids, -100 ) ) );
		$order->update_meta_data( self::META_EVENT_IDS, $ids );
		$order->save();
	}

	/**
	 * Check whether a provider event has already changed this order.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param string $event_id Provider event ID.
	 * @return bool
	 */
	private static function has_processed_event( $order, $event_id ) {
		$ids = $order->get_meta( self::META_EVENT_IDS, true );
		return is_array( $ids ) && in_array( $event_id, $ids, true );
	}

	/**
	 * Construct the limited customer details Bachs can use on hosted checkout.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array
	 */
	private static function customer_payload( $order ) {
		$customer = array();
		$email    = sanitize_email( $order->get_billing_email() );
		$name     = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$phone    = trim( (string) $order->get_billing_phone() );

		if ( '' !== $email ) {
			$customer['email'] = $email;
		}
		if ( '' !== $name ) {
			$customer['name'] = sanitize_text_field( $name );
		}
		if ( '' !== $phone ) {
			$customer['phone_number'] = sanitize_text_field( $phone );
		}

		return $customer;
	}

	/**
	 * Format WooCommerce money as the decimal string Bachs expects.
	 *
	 * @param string|float $amount WooCommerce amount.
	 * @return string
	 */
	private static function format_amount( $amount ) {
		return wc_format_decimal( $amount, wc_get_price_decimals() );
	}

	/**
	 * Compare decimal strings at WooCommerce's configured precision.
	 *
	 * @param string $expected Expected order amount.
	 * @param string $actual Provider amount.
	 * @return bool
	 */
	private static function amounts_match( $expected, $actual ) {
		$precision = wc_get_price_decimals();
		$expected  = self::normalize_amount( $expected, $precision );
		$actual    = self::normalize_amount( $actual, $precision );
		return false !== $expected && false !== $actual && $expected === $actual;
	}

	/**
	 * Normalize a decimal without floating-point conversion.
	 *
	 * @param string $amount Decimal input.
	 * @param int $precision Decimal places.
	 * @return string|false
	 */
	private static function normalize_amount( $amount, $precision ) {
		$amount = trim( (string) $amount );
		if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $amount ) ) {
			return false;
		}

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
	 * Validate a positive decimal string without converting it to a float.
	 *
	 * @param string $amount Decimal amount.
	 * @return bool
	 */
	private static function is_positive_amount( $amount ) {
		return preg_match( '/^\d+(?:\.\d+)?$/', (string) $amount ) && '' !== ltrim( str_replace( '.', '', (string) $amount ), '0' );
	}

	/**
	 * Confirm a saved expiration timestamp is still valid.
	 *
	 * @param string $date ISO 8601 timestamp.
	 * @return bool
	 */
	private static function is_future_date( $date ) {
		$timestamp = strtotime( $date );
		return $timestamp && $timestamp > time();
	}

	/**
	 * Restrict redirects to Bachs's documented checkout origins.
	 *
	 * @param string $url Provider checkout URL.
	 * @param string $environment Current environment.
	 * @return void
	 * @throws Bachs_Api_Exception When the checkout URL is not trusted.
	 */
	private static function assert_checkout_url( $url, $environment ) {
		$parsed = wp_parse_url( $url );
		$host   = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';
		// Bachs documents both hosts for Sandbox, so tests must not depend on one.
		$hosts  = 'live' === $environment ? array( 'checkout.bachs.io' ) : array( 'sandbox-checkout.bachs.io', 'checkout.bachs.io' );

		if ( ! is_array( $parsed ) || ! isset( $parsed['scheme'] ) || 'https' !== strtolower( $parsed['scheme'] ) || ! in_array( $host, $hosts, true ) ) {
			throw new Bachs_Api_Exception( __( 'Bachs returned a checkout URL outside the expected secure checkout host.', 'bachs-woocommerce' ), 0, 'invalid_checkout_host' );
		}
	}
}
