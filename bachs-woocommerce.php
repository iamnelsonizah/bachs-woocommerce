<?php
/**
 * Plugin Name: Bachs Payments for WooCommerce
 * Plugin URI:  https://bachs.io/
 * Description: Accept WooCommerce payments through Bachs hosted or overlay checkout.
 * Version:     0.5.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: bachs-woocommerce
 * Domain Path: /languages
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BACHS_WC_VERSION', '0.5.0' );
define( 'BACHS_WC_FILE', __FILE__ );
define( 'BACHS_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'BACHS_WC_URL', plugin_dir_url( __FILE__ ) );

require_once BACHS_WC_PATH . 'includes/class-bachs-lock.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-settings.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-api-exception.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-api-client.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-webhook-verifier.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-customers.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-subscriptions.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-order-service.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-alerts.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-billing-portal.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-dispute-evidence.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-webhook-status.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-webhook-controller.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-reconciler.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-blocks-support.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-admin-order-actions.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-admin-refund-panel.php';
require_once BACHS_WC_PATH . 'includes/class-bachs-admin-tools.php';

/**
 * Register the gateway only after WooCommerce has loaded.
 *
 * @return void
 */
function bachs_wc_initialize() {
	if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Payment_Gateway' ) ) {
		add_action( 'admin_notices', 'bachs_wc_missing_woocommerce_notice' );
		return;
	}

	require_once BACHS_WC_PATH . 'includes/class-wc-gateway-bachs.php';
	add_filter( 'woocommerce_payment_gateways', 'bachs_wc_register_gateway' );
	add_action( 'woocommerce_create_refund', array( 'WC_Gateway_Bachs', 'remember_native_refund' ), 10, 2 );
	Bachs_Webhook_Controller::register_hooks();
	Bachs_Reconciler::register_hooks();
	Bachs_Subscriptions::register_hooks();
	Bachs_Alerts::register_hooks();
	Bachs_Billing_Portal::register_hooks();
	Bachs_Blocks_Support::register_hooks();
	Bachs_Admin_Order_Actions::register_hooks();
	Bachs_Admin_Refund_Panel::register_hooks();
	Bachs_Admin_Tools::register_hooks();
	add_filter( 'plugin_action_links_' . plugin_basename( BACHS_WC_FILE ), 'bachs_wc_action_links' );
	add_action( 'admin_init', 'bachs_wc_privacy_policy' );
}
add_action( 'plugins_loaded', 'bachs_wc_initialize', 11 );
register_deactivation_hook( __FILE__, array( 'Bachs_Reconciler', 'unschedule' ) );

/**
 * Load translations at the time WordPress expects them.
 *
 * @return void
 */
function bachs_wc_load_translations() {
	load_plugin_textdomain( 'bachs-woocommerce', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
add_action( 'init', 'bachs_wc_load_translations', 0 );

/**
 * Link to setup and settings from the Plugins screen.
 *
 * @param array $links Existing links.
 * @return array
 */
function bachs_wc_action_links( $links ) {
	return array_merge(
		array(
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . Bachs_Admin_Tools::PAGE_SLUG ) ) . '">' . esc_html__( 'Setup', 'bachs-woocommerce' ) . '</a>',
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=bachs' ) ) . '">' . esc_html__( 'Settings', 'bachs-woocommerce' ) . '</a>',
		),
		$links
	);
}

/**
 * Suggest privacy policy text that describes the data sent to Bachs.
 *
 * @return void
 */
function bachs_wc_privacy_policy() {
	if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
		wp_add_privacy_policy_content(
			'Bachs Payments for WooCommerce',
			'<p>' . esc_html__( 'When you pay with Bachs, we send Bachs your order total, currency, and order reference, plus your name, email address, and phone number when you provide them. You enter payment details on a page hosted by Bachs, and this site never receives your full card number. If you subscribe, Bachs saves your card so renewals can be charged, and this site keeps its brand, last four digits, and expiry date. If you dispute a payment, we may send Bachs your order details, address, delivery information, and IP address as evidence. See the Bachs privacy policy at https://bachs.io/privacy.', 'bachs-woocommerce' ) . '</p>'
		);
	}
}

/**
 * Add the Bachs gateway to WooCommerce's gateway registry.
 *
 * @param array $gateways Registered gateway class names.
 * @return array
 */
function bachs_wc_register_gateway( $gateways ) {
	$gateways[] = 'WC_Gateway_Bachs';
	return $gateways;
}

/**
 * Tell WooCommerce this plugin uses order CRUD APIs and supports HPOS.
 *
 * @return void
 */
function bachs_wc_declare_compatibility() {
	if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		return;
	}

	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BACHS_WC_FILE, true );
	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', BACHS_WC_FILE, true );
}
add_action( 'before_woocommerce_init', 'bachs_wc_declare_compatibility' );

/**
 * Show a helpful admin notice when WooCommerce is not active.
 *
 * @return void
 */
function bachs_wc_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	echo '<div class="notice notice-warning"><p>' . esc_html__( 'Bachs Payments for WooCommerce requires WooCommerce to be installed and active.', 'bachs-woocommerce' ) . '</p></div>';
}
