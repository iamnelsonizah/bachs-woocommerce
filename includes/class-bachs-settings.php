<?php
/**
 * Central access to merchant configuration and secret precedence.
 *
 * Constants allow hosting providers to keep credentials outside the database.
 * Dashboard fields are provided for stores that do not have a secrets manager.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Settings {
	const OPTION_NAME = 'woocommerce_bachs_settings';

	/**
	 * Return the saved gateway options.
	 *
	 * @return array
	 */
	public static function all() {
		$options = get_option( self::OPTION_NAME, array() );
		return is_array( $options ) ? $options : array();
	}

	/**
	 * Return the currently selected environment.
	 *
	 * @return string
	 */
	public static function environment() {
		$environment = defined( 'BACHS_WC_ENVIRONMENT' )
			? constant( 'BACHS_WC_ENVIRONMENT' )
			: self::option( 'environment', 'sandbox' );

		return in_array( $environment, array( 'sandbox', 'live' ), true ) ? $environment : 'sandbox';
	}

	/**
	 * Resolve the secret API key for an environment.
	 *
	 * @param string|null $environment Environment, or null for the active one.
	 * @return string
	 */
	public static function api_key( $environment = null ) {
		$environment = null === $environment ? self::environment() : $environment;
		$constant    = 'live' === $environment ? 'BACHS_WC_LIVE_SECRET_KEY' : 'BACHS_WC_SANDBOX_SECRET_KEY';
		$option      = 'live' === $environment ? 'live_secret_key' : 'sandbox_secret_key';
		$key         = defined( $constant ) ? constant( $constant ) : self::option( $option, '' );

		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * Return the active webhook signing secrets, newest first.
	 *
	 * During Bachs secret rotation, both the current and previous secret may be
	 * used to sign deliveries. Testing each signature against both preserves
	 * webhook delivery while the merchant changes the configured secret.
	 *
	 * @param string|null $environment Environment, or null for the active one.
	 * @return array
	 */
	public static function webhook_secrets( $environment = null ) {
		$environment = null === $environment ? self::environment() : $environment;
		$current_name = 'live' === $environment ? 'BACHS_WC_LIVE_WEBHOOK_SECRET' : 'BACHS_WC_SANDBOX_WEBHOOK_SECRET';
		$previous_name = 'live' === $environment ? 'BACHS_WC_LIVE_WEBHOOK_SECRET_PREVIOUS' : 'BACHS_WC_SANDBOX_WEBHOOK_SECRET_PREVIOUS';
		$current_option = 'live' === $environment ? 'live_webhook_secret' : 'sandbox_webhook_secret';
		$previous_option = 'live' === $environment ? 'live_webhook_secret_previous' : 'sandbox_webhook_secret_previous';

		$current  = defined( $current_name ) ? constant( $current_name ) : self::option( $current_option, '' );
		$previous = defined( $previous_name ) ? constant( $previous_name ) : self::option( $previous_option, '' );
		$secrets  = array_filter(
			array_map(
				'trim',
				array( is_string( $current ) ? $current : '', is_string( $previous ) ? $previous : '' )
			)
		);

		return array_values( array_unique( $secrets ) );
	}

	/**
	 * Check that the active environment has its current webhook secret configured.
	 *
	 * @return bool
	 */
	public static function has_current_webhook_secret() {
		$environment = self::environment();
		$constant    = 'live' === $environment ? 'BACHS_WC_LIVE_WEBHOOK_SECRET' : 'BACHS_WC_SANDBOX_WEBHOOK_SECRET';
		$option      = 'live' === $environment ? 'live_webhook_secret' : 'sandbox_webhook_secret';
		$secret      = defined( $constant ) ? constant( $constant ) : self::option( $option, '' );
		return is_string( $secret ) && '' !== trim( $secret );
	}

	/**
	 * Check that the active API key has the prefix its environment requires.
	 *
	 * @return bool
	 */
	public static function has_valid_api_key() {
		return 0 === strpos( self::api_key(), 'live' === self::environment() ? 'sk_live_' : 'sk_sandbox_' );
	}

	/**
	 * Check whether Bachs can price a checkout in a currency.
	 *
	 * @param string $currency ISO 4217 currency code.
	 * @return bool
	 */
	public static function is_supported_currency( $currency ) {
		/**
		 * Filter the currencies Bachs accepts as a checkout price.
		 *
		 * @param array $currencies ISO 4217 currency codes.
		 */
		$currencies = apply_filters( 'bachs_wc_supported_currencies', array( 'USD', 'NGN', 'GBP', 'EUR', 'CAD', 'AUD', 'GHS', 'KES', 'MWK', 'RWF', 'TZS', 'UGX', 'XAF', 'XOF', 'ZMW' ) );
		return in_array( strtoupper( (string) $currency ), (array) $currencies, true );
	}

	/**
	 * Check every requirement for offering Bachs to a customer.
	 *
	 * Classic checkout and Checkout Blocks share this so they cannot disagree.
	 *
	 * @return bool
	 */
	public static function is_ready_for_checkout() {
		return self::has_valid_api_key()
			&& self::has_current_webhook_secret()
			&& self::is_supported_currency( get_woocommerce_currency() )
			&& ( 'live' !== self::environment() || is_ssl() );
	}

	/**
	 * Return the merchant's checkout display preference.
	 *
	 * @return string
	 */
	public static function checkout_presentation() {
		$presentation = self::option( 'checkout_presentation', 'redirect' );
		return in_array( $presentation, array( 'redirect', 'overlay' ), true ) ? $presentation : 'redirect';
	}

	/**
	 * Read an option with a safe string fallback.
	 *
	 * @param string $key Option key.
	 * @param string $default Default value.
	 * @return string
	 */
	private static function option( $key, $default ) {
		$options = self::all();
		$value   = isset( $options[ $key ] ) ? $options[ $key ] : $default;
		return is_string( $value ) ? $value : $default;
	}
}
