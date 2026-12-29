<?php
/**
 * Links WordPress users to Bachs customers and remembers their saved cards.
 *
 * Bachs keeps one customer per email address, and WordPress does not prove that
 * a user owns theirs. A customer ID alone must therefore never open a billing
 * portal or choose a card: see Bachs_Billing_Portal and Bachs_Subscriptions.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Customers {
	const META_CUSTOMER = '_bachs_customer_';
	const META_EMAIL    = '_bachs_customer_email_';
	const META_CARDS    = '_bachs_saved_cards_';
	const MAX_CARDS     = 20;

	/**
	 * Return the Bachs customer for a user, creating it when needed.
	 *
	 * @param int              $user_id WordPress user ID.
	 * @param string           $environment Environment.
	 * @param Bachs_Api_Client $api Client for that environment.
	 * @return string Customer ID.
	 * @throws Bachs_Api_Exception When Bachs cannot create or find the customer.
	 */
	public static function ensure( $user_id, $environment, $api ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			throw new Bachs_Api_Exception( __( 'This customer account has no valid email address.', 'bachs-woocommerce' ), 0, 'not_sent' );
		}
		$known = self::stored_id( $user, $environment );
		if ( '' !== $known ) {
			return $known;
		}

		$payload = array(
			'email'    => $user->user_email,
			'metadata' => array( 'integration' => 'woocommerce' ),
		);
		$name = trim( $user->first_name . ' ' . $user->last_name );
		if ( '' !== $name ) {
			$payload['name'] = $name;
		}

		try {
			$response = $api->create_customer( $payload );
			$id       = isset( $response['customer_id'] ) ? self::clean_id( $response['customer_id'] ) : '';
		} catch ( Bachs_Api_Exception $exception ) {
			// The address may already belong to a customer made outside this store.
			$id = in_array( $exception->get_http_status(), array( 400, 409, 422 ), true ) ? self::find_by_email( $user->user_email, $api ) : '';
			if ( '' === $id ) {
				throw $exception;
			}
		}
		if ( '' === $id ) {
			throw new Bachs_Api_Exception( __( 'Bachs did not return a customer ID.', 'bachs-woocommerce' ), 0, 'invalid_response' );
		}

		update_user_meta( $user_id, self::META_CUSTOMER . $environment, $id );
		update_user_meta( $user_id, self::META_EMAIL . $environment, strtolower( $user->user_email ) );
		return $id;
	}

	/**
	 * Return the linked customer while the user's email is still the same.
	 *
	 * @param WP_User $user WordPress user.
	 * @param string  $environment Environment.
	 * @return string Customer ID, or an empty string.
	 */
	public static function stored_id( $user, $environment ) {
		$same_email = strtolower( $user->user_email ) === (string) get_user_meta( $user->ID, self::META_EMAIL . $environment, true );
		return $same_email ? (string) get_user_meta( $user->ID, self::META_CUSTOMER . $environment, true ) : '';
	}

	/**
	 * Return a user's existing customer without creating one.
	 *
	 * Only call this once the user has proven that they own their email address.
	 *
	 * @param WP_User          $user WordPress user.
	 * @param string           $environment Environment.
	 * @param Bachs_Api_Client $api Client.
	 * @return string Customer ID, or an empty string.
	 * @throws Bachs_Api_Exception When the API request fails.
	 */
	public static function find( $user, $environment, $api ) {
		$known = self::stored_id( $user, $environment );
		return '' === $known ? self::find_by_email( $user->user_email, $api ) : $known;
	}

	/**
	 * Find a customer whose email matches exactly.
	 *
	 * @param string           $email Email address.
	 * @param Bachs_Api_Client $api Client.
	 * @return string Customer ID, or an empty string.
	 * @throws Bachs_Api_Exception When the API request fails.
	 */
	public static function find_by_email( $email, $api ) {
		$response = $api->list_customers( array( 'search' => $email, 'limit' => 50 ) );
		foreach ( isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array() as $item ) {
			// Search also matches names and partial addresses.
			if ( isset( $item['email'], $item['customer_id'] ) && is_string( $item['email'] ) && 0 === strcasecmp( $email, $item['email'] ) ) {
				return self::clean_id( $item['customer_id'] );
			}
		}
		return '';
	}

	/**
	 * Remember a card announced by a `payment_method.saved` webhook.
	 *
	 * @param array  $data Event data.
	 * @param string $environment Environment.
	 * @return array IDs of the users linked to the customer.
	 */
	public static function remember_card( $data, $environment ) {
		$customer = isset( $data['customer'] ) && is_array( $data['customer'] ) ? $data['customer'] : array();
		$id       = isset( $customer['customer_id'] ) ? self::clean_id( $customer['customer_id'] ) : '';
		$card_id  = isset( $data['payment_method_id'] ) ? self::clean_id( $data['payment_method_id'] ) : '';
		if ( '' === $id || '' === $card_id || ! isset( $data['type'] ) || 'card' !== $data['type'] ) {
			return array();
		}

		$users = get_users(
			array(
				'meta_key'   => self::META_CUSTOMER . $environment, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'     => 'ID',
				'number'     => 10,
			)
		);
		$saved = isset( $data['created_at'] ) ? strtotime( (string) $data['created_at'] ) : false;
		// After an email change, the old customer no longer belongs to that user.
		$users = array_filter( $users, static function ( $user_id ) use ( $id, $environment ) { return $id === self::stored_id( get_userdata( $user_id ), $environment ); } );
		foreach ( $users as $user_id ) {
			$cards             = self::cards( $user_id, $environment );
			$cards[ $card_id ] = array_merge(
				isset( $cards[ $card_id ] ) ? $cards[ $card_id ] : array( 'used' => false ),
				self::describe_card( $data, 'card_' ),
				array( 'time' => $saved ? $saved : time() )
			);
			update_user_meta( $user_id, self::META_CARDS . $environment, array_slice( $cards, -self::MAX_CARDS, null, true ) );
		}
		return array_map( 'intval', $users );
	}

	/**
	 * Return the cards Bachs announced for a user, keyed by payment method ID.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $environment Environment.
	 * @return array
	 */
	public static function cards( $user_id, $environment ) {
		$cards = get_user_meta( $user_id, self::META_CARDS . $environment, true );
		return is_array( $cards ) ? $cards : array();
	}

	/**
	 * Mark a card as proven to belong to this user.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $environment Environment.
	 * @param string $card_id Payment method ID.
	 * @return void
	 */
	public static function mark_used( $user_id, $environment, $card_id ) {
		$cards = self::cards( $user_id, $environment );
		if ( isset( $cards[ $card_id ] ) && empty( $cards[ $card_id ]['used'] ) ) {
			$cards[ $card_id ]['used'] = true;
			update_user_meta( $user_id, self::META_CARDS . $environment, $cards );
		}
	}

	/**
	 * Reduce provider card data to what is needed to recognize the card.
	 *
	 * @param array  $data Card data.
	 * @param string $prefix Field prefix used by webhooks.
	 * @return array
	 */
	public static function describe_card( $data, $prefix = '' ) {
		$card = array();
		foreach ( array( 'brand', 'last4', 'exp_month', 'exp_year' ) as $field ) {
			$value          = isset( $data[ $prefix . $field ] ) && is_scalar( $data[ $prefix . $field ] ) ? sanitize_text_field( (string) $data[ $prefix . $field ] ) : '';
			$card[ $field ] = strtolower( $value );
		}
		return $card;
	}

	/**
	 * Accept only identifiers in the format Bachs documents.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_id( $value ) {
		return is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $value ) ? $value : '';
	}
}
