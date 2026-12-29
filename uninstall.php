<?php
/**
 * Remove gateway configuration on explicit uninstall. Order metadata is kept
 * with WooCommerce orders for financial history and reconciliation purposes.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woocommerce_bachs_settings' );
delete_option( 'bachs_wc_admin_tool_state' );
delete_option( 'bachs_wc_webhook_status' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removes customer links and saved card details.
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '\\_bachs\\_%'" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removes leftover locks and short-lived transients.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bachs\\_wc\\_%' OR option_name LIKE '\\_transient\\_bachs\\_wc\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bachs\\_wc\\_%'" );
