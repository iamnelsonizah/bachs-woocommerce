<?php
/**
 * Emails store staff about Bachs problems that need a person.
 *
 * Alerts are queued, because Bachs expects a webhook answer within ten seconds
 * and a mail server can be slower than that.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Alerts {
	const HOOK = 'bachs_wc_send_alert';

	/**
	 * Register the emails and the queue handler.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'add_emails' ) );
		add_action( self::HOOK, array( __CLASS__, 'send' ), 10, 2 );
	}

	/**
	 * List the alerts under WooCommerce → Settings → Emails.
	 *
	 * @param array $emails Registered emails.
	 * @return array
	 */
	public static function add_emails( $emails ) {
		require_once BACHS_WC_PATH . 'includes/class-bachs-alert-email.php';
		$emails['Bachs_Alert_Email_Dispute'] = new Bachs_Alert_Email_Dispute();
		$emails['Bachs_Alert_Email_Payout']  = new Bachs_Alert_Email_Payout();
		$emails['Bachs_Alert_Email_Webhook'] = new Bachs_Alert_Email_Webhook();
		return $emails;
	}

	/**
	 * Queue an alert for a verified event that needs staff.
	 *
	 * @param array     $event Verified webhook event.
	 * @param string    $environment Environment that sent it.
	 * @param int|false $order_id Matched order.
	 * @return void
	 */
	public static function handle_event( $event, $environment, $order_id ) {
		$data = $event['data'];
		$text = static function ( $key ) use ( $data ) {
			return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? substr( sanitize_text_field( (string) $data[ $key ] ), 0, 200 ) : '';
		};
		$common = array( 'environment' => $environment, 'amount' => $text( 'amount' ), 'currency' => $text( 'currency' ) );

		if ( 'dispute.created' === $event['type'] ) {
			$common += array( 'order_id' => (int) $order_id, 'dispute_id' => $text( 'dispute_id' ), 'reason' => $text( 'reason' ), 'deadline' => $text( 'response_deadline_at' ) );
			self::queue( 'dispute', $common, $text( 'dispute_id' ) );
		} elseif ( 'payout.failed' === $event['type'] ) {
			$common += array( 'reference' => $text( 'reference' ), 'error' => $text( 'error' ) );
			self::queue( 'payout', $common, $text( 'withdrawal_id' ) );
		}
	}

	/**
	 * Queue an alert once.
	 *
	 * @param string $type Alert type.
	 * @param array  $data Alert details.
	 * @param string $id Identifier that a repeated delivery shares.
	 * @return void
	 */
	public static function queue( $type, $data, $id ) {
		$seen = 'bachs_wc_alert_' . md5( $type . '|' . $data['environment'] . '|' . $id );
		if ( '' !== $id && get_transient( $seen ) ) {
			return;
		}
		set_transient( $seen, 1, WEEK_IN_SECONDS );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $type, $data ), Bachs_Reconciler::GROUP );
		} else {
			self::send( $type, $data );
		}
	}

	/**
	 * Send one alert.
	 *
	 * @param string $type Alert type.
	 * @param array  $data Alert details.
	 * @return void
	 */
	public static function send( $type, $data ) {
		$emails = WC()->mailer()->get_emails();
		$key    = 'Bachs_Alert_Email_' . ucfirst( (string) $type );
		if ( isset( $emails[ $key ] ) ) {
			$emails[ $key ]->trigger( (array) $data );
		}
	}
}
