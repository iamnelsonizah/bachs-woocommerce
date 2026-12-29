<?php
/**
 * Remembers when Bachs last reached this store, so setup problems are visible.
 *
 * Only event types, times, and results are kept. Event bodies are never stored.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Webhook_Status {
	const OPTION = 'bachs_wc_webhook_status';

	/** Event types this plugin acts on. */
	const EVENTS = array(
		'collection.succeeded',
		'collection.failed',
		'collection.underpaid',
		'checkout.completed',
		'checkout.expired',
		'payment_method.saved',
		'refund.created',
		'refund.paid',
		'refund.failed',
		'dispute.created',
		'dispute.updated',
		'dispute.won',
		'dispute.lost',
		'payout.failed',
	);

	/**
	 * Record a verified delivery.
	 *
	 * @param string $environment Environment whose secret signed it.
	 * @param string $type Event type.
	 * @return void
	 */
	public static function record_verified( $environment, $type ) {
		self::write( $environment, 'verified', substr( sanitize_text_field( $type ), 0, 64 ) );
	}

	/**
	 * Record a delivery whose signature did not verify.
	 *
	 * Anyone can call the public endpoint, so writes are limited to one a minute.
	 * Staff are emailed when it happens again within a day with no good delivery in
	 * between, because one stray request says nothing about the setup.
	 *
	 * @param bool $was_signed Whether the request carried a Bachs signature header.
	 * @return void
	 */
	public static function record_rejected( $was_signed = false ) {
		$environment = Bachs_Settings::environment();
		$status      = self::get( $environment );
		$last        = isset( $status['rejected']['time'] ) ? (int) $status['rejected']['time'] : 0;
		if ( time() - $last <= MINUTE_IN_SECONDS ) {
			return;
		}
		$verified = isset( $status['verified']['time'] ) ? (int) $status['verified']['time'] : 0;
		self::write( $environment, 'rejected', $was_signed ? 'signed' : '' );
		if ( $was_signed && 'signed' === ( isset( $status['rejected']['type'] ) ? $status['rejected']['type'] : '' ) && $last > $verified && time() - $last < DAY_IN_SECONDS && ! get_transient( 'bachs_wc_webhook_alerted' ) ) {
			set_transient( 'bachs_wc_webhook_alerted', 1, DAY_IN_SECONDS );
			Bachs_Alerts::queue( 'webhook', array( 'environment' => $environment ), '' );
		}
	}

	/**
	 * Read the recorded status for an environment.
	 *
	 * @param string $environment Environment.
	 * @return array
	 */
	public static function get( $environment ) {
		$status = get_option( self::OPTION, array() );
		return is_array( $status ) && isset( $status[ $environment ] ) && is_array( $status[ $environment ] ) ? $status[ $environment ] : array();
	}

	/**
	 * Save one result.
	 *
	 * @param string $environment Environment.
	 * @param string $result Result name.
	 * @param string $type Event type.
	 * @return void
	 */
	private static function write( $environment, $result, $type ) {
		$status = get_option( self::OPTION, array() );
		$status = is_array( $status ) ? $status : array();
		$status[ $environment ][ $result ] = array( 'time' => time(), 'type' => $type );
		update_option( self::OPTION, $status, false );
	}
}
