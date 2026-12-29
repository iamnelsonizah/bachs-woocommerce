<?php
/**
 * Suggests dispute evidence from the WooCommerce order that was disputed.
 *
 * Suggestions state only what the order records. Staff review them before
 * anything is sent to Bachs.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Dispute_Evidence {
	/**
	 * Find the disputed order.
	 *
	 * @param array  $dispute Dispute from the Bachs API.
	 * @param string $environment Environment the dispute came from.
	 * @return WC_Order|null
	 */
	public static function find_order( $dispute, $environment ) {
		$lookups = array(
			Bachs_Order_Service::META_DISPUTE_ID => isset( $dispute['dispute_id'] ) ? $dispute['dispute_id'] : '',
			Bachs_Order_Service::META_CHARGE_ID  => isset( $dispute['charge_id'] ) ? $dispute['charge_id'] : '',
		);
		foreach ( $lookups as $key => $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			$orders = wc_get_orders( array( 'limit' => 1, 'type' => 'shop_order', 'meta_key' => $key, 'meta_value' => $value, 'meta_compare' => '=' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			$order  = $orders ? $orders[0] : null;
			if ( $order && $value === (string) $order->get_meta( $key, true ) && in_array( (string) $order->get_meta( Bachs_Order_Service::META_CHECKOUT_ENVIRONMENT, true ), array( '', $environment ), true ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Build evidence text from an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array Text keyed by Bachs evidence field. Unknown facts are left out.
	 */
	public static function from_order( $order ) {
		$tracking  = self::tracking( $order );
		$delivered = $order->get_date_completed();
		$evidence  = array(
			'customer_name'          => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'customer_email_address' => $order->get_billing_email(),
			'billing_address'        => self::address( $order->get_formatted_billing_address() ),
			'product_description'    => self::items( $order ),
			'service_date'           => $delivered ? $delivered->date( 'Y-m-d' ) : '',
			'access_activity_log'    => self::activity( $order ),
			'notes'                  => self::notes( $order, $tracking ),
		);

		/**
		 * Filter the evidence suggested for a dispute, for example to add tracking
		 * numbers that another plugin stores.
		 *
		 * @param array    $evidence Suggested text by evidence field.
		 * @param WC_Order $order Disputed order.
		 */
		$evidence = (array) apply_filters( 'bachs_wc_dispute_evidence', $evidence, $order );
		return array_filter( array_map( static function ( $text ) { return is_scalar( $text ) ? trim( (string) $text ) : ''; }, $evidence ) );
	}

	/** List what was bought and what it cost. */
	private static function items( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$sku     = $product ? $product->get_sku() : '';
			$lines[] = $item->get_quantity() . ' × ' . wp_strip_all_tags( $item->get_name() ) . ( '' === $sku ? '' : ' (SKU ' . $sku . ')' );
		}
		/* translators: 1: amount, 2: currency. */
		$lines[] = sprintf( __( 'Order total: %1$s %2$s', 'bachs-woocommerce' ), wc_format_decimal( $order->get_total(), wc_get_price_decimals() ), $order->get_currency() );
		return implode( "\n", $lines );
	}

	/** List dated events that show the customer ordered and used the purchase. */
	private static function activity( $order ) {
		$lines = array();
		$add   = static function ( $date, $text ) use ( &$lines ) {
			if ( $date instanceof WC_DateTime ) {
				$lines[] = $date->date( 'Y-m-d H:i T' ) . ': ' . $text;
			}
		};
		$ip = $order->get_customer_ip_address();
		/* translators: %s: IP address. */
		$add( $order->get_date_created(), '' === $ip ? __( 'Order placed', 'bachs-woocommerce' ) : sprintf( __( 'Order placed from IP address %s', 'bachs-woocommerce' ), $ip ) );
		$add( $order->get_date_paid(), __( 'Payment confirmed', 'bachs-woocommerce' ) );
		$add( $order->get_date_completed(), __( 'Order completed', 'bachs-woocommerce' ) );

		foreach ( WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id() ) ) as $download ) {
			if ( $download->get_download_count() > 0 ) {
				$product = wc_get_product( $download->get_product_id() );
				/* translators: 1: product name, 2: number of downloads. */
				$lines[] = sprintf( __( '%1$s: downloaded %2$d times', 'bachs-woocommerce' ), $product ? wp_strip_all_tags( $product->get_name() ) : '#' . $download->get_product_id(), $download->get_download_count() );
			}
		}
		return implode( "\n", $lines );
	}

	/** Describe delivery and link the dispute to the order number. */
	private static function notes( $order, $tracking ) {
		/* translators: %s: order number. */
		$lines    = array( sprintf( __( 'Order number: %s', 'bachs-woocommerce' ), $order->get_order_number() ) );
		$shipping = self::address( $order->get_formatted_shipping_address() );
		if ( '' !== $shipping ) {
			/* translators: %s: address. */
			$lines[] = sprintf( __( 'Shipping address: %s', 'bachs-woocommerce' ), $shipping );
		}
		if ( '' !== $order->get_shipping_method() ) {
			/* translators: %s: shipping method. */
			$lines[] = sprintf( __( 'Shipping method: %s', 'bachs-woocommerce' ), wp_strip_all_tags( $order->get_shipping_method() ) );
		}
		return implode( "\n", array_merge( $lines, $tracking ) );
	}

	/** Read tracking saved by WooCommerce Shipment Tracking and compatible plugins. */
	private static function tracking( $order ) {
		$lines = array();
		$items = $order->get_meta( '_wc_shipment_tracking_items', true );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$number = isset( $item['tracking_number'] ) && is_scalar( $item['tracking_number'] ) ? sanitize_text_field( (string) $item['tracking_number'] ) : '';
			if ( '' === $number ) {
				continue;
			}
			$carrier = ! empty( $item['custom_tracking_provider'] ) ? $item['custom_tracking_provider'] : ( ! empty( $item['tracking_provider'] ) ? $item['tracking_provider'] : '' );
			$shipped = isset( $item['date_shipped'] ) && is_numeric( $item['date_shipped'] ) ? wp_date( 'Y-m-d', (int) $item['date_shipped'] ) : '';
			/* translators: 1: carrier and tracking number, 2: shipping date. */
			$label   = '' === $shipped ? __( 'Tracking: %1$s', 'bachs-woocommerce' ) : __( 'Tracking: %1$s, shipped %2$s', 'bachs-woocommerce' );
			$lines[] = sprintf( $label, trim( sanitize_text_field( (string) $carrier ) . ' ' . $number ), $shipped );
		}
		return $lines;
	}

	/** Turn a formatted address into one line. */
	private static function address( $html ) {
		return trim( wp_strip_all_tags( preg_replace( '#<br\s*/?>#i', ', ', (string) $html ) ) );
	}
}
