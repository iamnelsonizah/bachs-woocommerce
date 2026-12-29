<?php
/**
 * Short-lived database locks for payment operations.
 *
 * WordPress's add_option() uses INSERT ... ON DUPLICATE KEY UPDATE, so two
 * simultaneous requests can both believe they created the row. INSERT IGNORE
 * reports exactly one winner, which is what WordPress core uses for upgrades.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Lock {
	const PREFIX = 'bachs_wc_lock_';
	const TTL    = 120;

	/**
	 * Acquire a named lock, optionally waiting for the current owner to finish.
	 *
	 * @param string $name Lock name.
	 * @param int    $wait_seconds Maximum time to wait.
	 * @return array|false Lock handle for release(), or false when still held.
	 */
	public static function acquire( $name, $wait_seconds = 0 ) {
		global $wpdb;

		$option   = self::PREFIX . substr( hash( 'sha256', (string) $name ), 0, 40 );
		$value    = time() . ':' . wp_generate_uuid4();
		$deadline = microtime( true ) + max( 0, (int) $wait_seconds );

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An atomic insert cannot go through the options API.
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $option, $value ) );
			if ( 1 === $inserted ) {
				return array( 'option' => $option, 'value' => $value );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read past the object cache to see the real owner.
			$existing = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
			if ( '' !== $existing && time() - (int) $existing > self::TTL ) {
				// The previous request died. Remove only the exact stale value seen above.
				self::release( array( 'option' => $option, 'value' => $existing ) );
				continue;
			}

			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			usleep( 200000 );
		}
	}

	/**
	 * Release a lock only while this request still owns it.
	 *
	 * @param array|false $lock Handle returned by acquire().
	 * @return void
	 */
	public static function release( $lock ) {
		global $wpdb;
		if ( is_array( $lock ) && isset( $lock['option'], $lock['value'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compare-and-delete must be atomic.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lock['option'], $lock['value'] ) );
		}
	}
}
