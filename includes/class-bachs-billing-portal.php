<?php
/**
 * Optional "Billing" link in My Account that opens the Bachs customer portal.
 *
 * Bachs finds customers by email address, and WordPress does not check that a
 * user owns the address they registered with. The portal shows invoices and
 * saved cards, so the first visit must be confirmed from that mailbox.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Billing_Portal {
	const ITEM          = 'bachs-billing';
	const META_VERIFIED = '_bachs_billing_email';
	const META_TOKEN    = '_bachs_billing_token';

	/**
	 * Register the menu link and its handler.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_menu_item' ) );
		add_filter( 'woocommerce_get_endpoint_url', array( __CLASS__, 'menu_url' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Check whether the store offers the link.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$options = Bachs_Settings::all();
		return isset( $options['account_billing'] ) && 'yes' === $options['account_billing'] && Bachs_Settings::has_valid_api_key();
	}

	/**
	 * Add the link above "Log out".
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function add_menu_item( $items ) {
		if ( ! self::is_enabled() ) {
			return $items;
		}
		$logout = isset( $items['customer-logout'] ) ? array( 'customer-logout' => $items['customer-logout'] ) : array();
		unset( $items['customer-logout'] );
		$items[ self::ITEM ] = __( 'Billing', 'bachs-woocommerce' );
		return $items + $logout;
	}

	/**
	 * Point the menu item at the handler. A session is only made on click.
	 *
	 * @param string $url Endpoint URL.
	 * @param string $endpoint Endpoint name.
	 * @return string
	 */
	public static function menu_url( $url, $endpoint ) {
		if ( self::ITEM !== $endpoint ) {
			return $url;
		}
		return add_query_arg( array( 'bachs_billing' => 'open', '_wpnonce' => wp_create_nonce( 'bachs_billing' ) ), wc_get_page_permalink( 'myaccount' ) );
	}

	/**
	 * Open the portal, or ask the customer to confirm their email first.
	 *
	 * @return void
	 */
	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- Checked below for each action.
		$action = isset( $_GET['bachs_billing'] ) && is_scalar( $_GET['bachs_billing'] ) ? sanitize_key( wp_unslash( $_GET['bachs_billing'] ) ) : '';
		if ( ! in_array( $action, array( 'open', 'confirm' ), true ) || ! self::is_enabled() ) {
			return;
		}
		nocache_headers();
		if ( ! is_user_logged_in() ) {
			self::leave( __( 'Log in first, then open the link again.', 'bachs-woocommerce' ), 'notice' );
		}

		$user = wp_get_current_user();
		if ( 'confirm' === $action ) {
			$token = isset( $_GET['token'] ) && is_scalar( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
			if ( ! self::confirm( $user, $token ) ) {
				self::leave( __( 'That link has expired or was sent to a different account. Choose Billing to get a new one.', 'bachs-woocommerce' ), 'error' );
			}
		} elseif ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'bachs_billing' ) ) {
			self::leave( __( 'That link has expired. Choose Billing again.', 'bachs-woocommerce' ), 'error' );
		}
		// phpcs:enable

		if ( ! self::is_verified( $user ) ) {
			$sent = self::send_confirmation( $user );
			/* translators: %s: email address. */
			self::leave( $sent ? sprintf( __( 'To protect your billing details, we sent a link to %s. Open it on this device to continue.', 'bachs-woocommerce' ), $user->user_email ) : __( 'We could not send the confirmation email. Please try again later.', 'bachs-woocommerce' ), $sent ? 'success' : 'error' );
		}

		try {
			$api      = new Bachs_Api_Client();
			$customer = Bachs_Customers::find( $user, Bachs_Settings::environment(), $api );
			if ( '' === $customer ) {
				self::leave( __( 'You have no billing details with us yet. They appear here after your first payment.', 'bachs-woocommerce' ), 'notice' );
			}
			$url = self::portal_url( $api->create_customer_portal_session( $customer ) );
		} catch ( Bachs_Api_Exception $exception ) {
			wc_get_logger()->warning( 'Billing portal could not be opened (' . $exception->get_error_code() . ').', array( 'source' => 'bachs-woocommerce' ) );
			self::leave( __( 'Billing could not be opened. Please try again later.', 'bachs-woocommerce' ), 'error' );
		}

		// This address signs the customer in, so it is never stored or logged.
		if ( ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- Host checked in portal_url().
		exit;
	}

	/**
	 * Accept only a portal address on the Bachs host.
	 *
	 * @param array $session Portal session response.
	 * @return string
	 * @throws Bachs_Api_Exception When the address is not a Bachs portal.
	 */
	public static function portal_url( $session ) {
		$url   = isset( $session['url'] ) && is_string( $session['url'] ) ? esc_url_raw( $session['url'] ) : '';
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) || 'portal.bachs.io' !== strtolower( isset( $parts['host'] ) ? $parts['host'] : '' ) ) {
			throw new Bachs_Api_Exception( __( 'Bachs returned an invalid customer portal URL.', 'bachs-woocommerce' ), 0, 'invalid_response' );
		}
		return $url;
	}

	/**
	 * Check whether the user has confirmed their current email address.
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	private static function is_verified( $user ) {
		return '' !== $user->user_email && strtolower( $user->user_email ) === (string) get_user_meta( $user->ID, self::META_VERIFIED, true );
	}

	/**
	 * Use up a confirmation link.
	 *
	 * @param WP_User $user Signed-in user.
	 * @param string  $token Token from the link.
	 * @return bool
	 */
	private static function confirm( $user, $token ) {
		$saved = get_user_meta( $user->ID, self::META_TOKEN, true );
		$email = strtolower( $user->user_email );
		if ( '' === $token || ! is_array( $saved ) || $saved['expires'] < time() || $saved['email'] !== $email || ! hash_equals( $saved['hash'], hash( 'sha256', $token ) ) ) {
			return false;
		}
		delete_user_meta( $user->ID, self::META_TOKEN );
		update_user_meta( $user->ID, self::META_VERIFIED, $email );
		return true;
	}

	/**
	 * Email a link that only works for the signed-in user.
	 *
	 * @param WP_User $user User.
	 * @return bool Whether a link is on its way.
	 */
	private static function send_confirmation( $user ) {
		$throttle = 'bachs_wc_billing_mail_' . $user->ID;
		if ( get_transient( $throttle ) ) {
			return true;
		}
		$token = wp_generate_password( 40, false );
		update_user_meta( $user->ID, self::META_TOKEN, array( 'hash' => hash( 'sha256', $token ), 'email' => strtolower( $user->user_email ), 'expires' => time() + 30 * MINUTE_IN_SECONDS ) );

		$link    = add_query_arg( array( 'bachs_billing' => 'confirm', 'token' => $token ), wc_get_page_permalink( 'myaccount' ) );
		$heading = __( 'Open your billing details', 'bachs-woocommerce' );
		$body    = '<p>' . esc_html__( 'You asked to see your invoices, subscriptions, and saved cards. Use this link within 30 minutes, in the browser where you are logged in:', 'bachs-woocommerce' ) . '</p>'
			. '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Open billing', 'bachs-woocommerce' ) . '</a></p>'
			. '<p>' . esc_html__( 'If you did not ask for this, ignore this email. Nobody can see your billing details without it.', 'bachs-woocommerce' ) . '</p>';
		$mailer  = WC()->mailer();
		/* translators: %s: store name. */
		$sent = $mailer->send( $user->user_email, sprintf( __( 'Your %s billing link', 'bachs-woocommerce' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), $mailer->wrap_message( $heading, $body ) );
		if ( $sent ) {
			set_transient( $throttle, 1, MINUTE_IN_SECONDS );
		}
		return (bool) $sent;
	}

	/**
	 * Return to My Account with a message.
	 *
	 * @param string $message Message.
	 * @param string $type WooCommerce notice type.
	 * @return void
	 */
	private static function leave( $message, $type ) {
		wc_add_notice( $message, $type );
		wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
		exit;
	}
}
