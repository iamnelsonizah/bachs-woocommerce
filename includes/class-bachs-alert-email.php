<?php
/**
 * Staff alerts, configurable under WooCommerce → Settings → Emails.
 *
 * WooCommerce tells emails apart by class name, so each alert has its own class.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Bachs_Alert_Email extends WC_Email {
	/** @var string Alert type: dispute, payout, or webhook. */
	private $type;

	/** @var array Details of the alert being sent. */
	private $alert = array();

	/**
	 * @param string $type Alert type.
	 */
	public function __construct( $type ) {
		$this->type = $type;
		$this->id   = 'bachs_alert_' . $type;
		if ( 'dispute' === $type ) {
			$this->title       = __( 'Bachs: new dispute', 'bachs-woocommerce' );
			$this->description = __( 'Sent when a customer disputes a Bachs payment with their bank.', 'bachs-woocommerce' );
		} elseif ( 'payout' === $type ) {
			$this->title       = __( 'Bachs: failed payout', 'bachs-woocommerce' );
			$this->description = __( 'Sent when Bachs could not pay out your balance.', 'bachs-woocommerce' );
		} else {
			$this->title       = __( 'Bachs: webhooks rejected', 'bachs-woocommerce' );
			$this->description = __( 'Sent at most once a day when webhooks keep failing the signature check, because orders then stop updating.', 'bachs-woocommerce' );
		}
		parent::__construct();
		$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}

	/**
	 * Send the alert.
	 *
	 * @param array $data Alert details.
	 * @return void
	 */
	public function trigger( $data ) {
		$this->alert = $data;
		$this->setup_locale();
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/** @return string */
	public function get_default_subject() {
		if ( 'dispute' === $this->type ) {
			return __( '[{site_title}] A customer disputed a payment', 'bachs-woocommerce' );
		}
		return 'payout' === $this->type ? __( '[{site_title}] A Bachs payout failed', 'bachs-woocommerce' ) : __( '[{site_title}] Bachs webhooks are being rejected', 'bachs-woocommerce' );
	}

	/** @return string */
	public function get_default_heading() {
		if ( 'dispute' === $this->type ) {
			return __( 'A payment was disputed', 'bachs-woocommerce' );
		}
		return 'payout' === $this->type ? __( 'A payout failed', 'bachs-woocommerce' ) : __( 'Orders may not be updating', 'bachs-woocommerce' );
	}

	/** @return string */
	public function get_content_html() {
		list( $paragraphs, $facts, $url, $button ) = $this->message();
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this );
		foreach ( $paragraphs as $paragraph ) {
			echo '<p>' . esc_html( $paragraph ) . '</p>';
		}
		if ( $facts ) {
			echo '<ul>';
			foreach ( $facts as $label => $value ) {
				echo '<li><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html( $button ) . '</a></p>';
		do_action( 'woocommerce_email_footer', $this );
		return ob_get_clean();
	}

	/** @return string */
	public function get_content_plain() {
		list( $lines, $facts, $url, $button ) = $this->message();
		foreach ( $facts as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$lines[] = $button . ': ' . $url;
		return $this->get_heading() . "\n\n" . implode( "\n\n", $lines ) . "\n";
	}

	/**
	 * Add the recipient field that WooCommerce's staff emails have.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		$recipient = array(
			'recipient' => array(
				'title'       => __( 'Recipient(s)', 'bachs-woocommerce' ),
				'type'        => 'text',
				/* translators: %s: default email address. */
				'description' => sprintf( __( 'Separate several addresses with commas. Defaults to %s.', 'bachs-woocommerce' ), esc_attr( get_option( 'admin_email' ) ) ),
				'placeholder' => '',
				'default'     => '',
			),
		);
		$this->form_fields = array_slice( $this->form_fields, 0, 1, true ) + $recipient + $this->form_fields;
	}

	/**
	 * Build the message, using sample details in WooCommerce's email preview.
	 *
	 * @return array Paragraphs, facts, link, and link text.
	 */
	private function message() {
		$data = $this->alert + array( 'environment' => 'live', 'amount' => '120.00', 'currency' => 'USD', 'order_id' => 0, 'dispute_id' => '', 'reason' => 'product_not_received', 'deadline' => '', 'reference' => 'payout-1042', 'error' => '' );
		$facts = array();
		if ( 'sandbox' === $data['environment'] ) {
			$facts[ __( 'Mode', 'bachs-woocommerce' ) ] = __( 'Sandbox (test)', 'bachs-woocommerce' );
		}
		$tools = admin_url( 'admin.php?page=' . Bachs_Admin_Tools::PAGE_SLUG );
		if ( 'webhook' === $this->type ) {
			return array(
				array(
					__( 'This store keeps rejecting Bachs webhooks because their signature does not match the saved signing secret. While this lasts, paid orders are only noticed by a slower background check.', 'bachs-woocommerce' ),
					__( 'Open Setup and choose Reconnect, or copy the signing secret from Bachs again.', 'bachs-woocommerce' ),
				),
				$facts,
				$tools,
				__( 'Open Bachs setup', 'bachs-woocommerce' ),
			);
		}

		$facts[ __( 'Amount', 'bachs-woocommerce' ) ] = trim( $data['amount'] . ' ' . $data['currency'] );
		if ( 'payout' === $this->type ) {
			$facts[ __( 'Reference', 'bachs-woocommerce' ) ] = $data['reference'];
			$facts[ __( 'Reason', 'bachs-woocommerce' ) ]    = $data['error'];
			return array( array( __( 'Bachs could not complete a payout to your account. Check the destination before you try again.', 'bachs-woocommerce' ) ), array_filter( $facts ), $tools . '&tab=payouts', __( 'Review payouts', 'bachs-woocommerce' ) );
		}

		$order = $data['order_id'] ? wc_get_order( $data['order_id'] ) : false;
		$facts[ __( 'Order', 'bachs-woocommerce' ) ]      = $order ? '#' . $order->get_order_number() : '';
		$facts[ __( 'Reason', 'bachs-woocommerce' ) ]     = ucfirst( str_replace( '_', ' ', $data['reason'] ) );
		$deadline                                         = strtotime( $data['deadline'] );
		$facts[ __( 'Respond by', 'bachs-woocommerce' ) ] = $deadline ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $deadline ) : '';
		return array(
			array( __( 'A customer asked their bank to reverse a payment. If you do not respond in time, the bank usually decides for the customer.', 'bachs-woocommerce' ), __( 'Do not refund the order while the dispute is open.', 'bachs-woocommerce' ) ),
			array_filter( $facts ),
			add_query_arg( array_filter( array( 'tab' => 'disputes', 'dispute_id' => rawurlencode( $data['dispute_id'] ) ) ), $tools ),
			__( 'Review the dispute', 'bachs-woocommerce' ),
		);
	}
}

final class Bachs_Alert_Email_Dispute extends Bachs_Alert_Email {
	public function __construct() {
		parent::__construct( 'dispute' );
	}
}

final class Bachs_Alert_Email_Payout extends Bachs_Alert_Email {
	public function __construct() {
		parent::__construct( 'payout' );
	}
}

final class Bachs_Alert_Email_Webhook extends Bachs_Alert_Email {
	public function __construct() {
		parent::__construct( 'webhook' );
	}
}
