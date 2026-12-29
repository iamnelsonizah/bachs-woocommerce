<?php
/**
 * Safe, structured exception for Bachs API failures.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Api_Exception extends RuntimeException {
	/** @var int */
	private $http_status;

	/** @var string */
	private $error_code;

	/** @var string */
	private $detail;

	/**
	 * @param string $message Safe message for merchant-facing notices.
	 * @param int    $http_status HTTP response status, if known.
	 * @param string $error_code Provider error code, if known.
	 * @param string $detail Provider explanation. Show it to store managers only.
	 */
	public function __construct( $message, $http_status = 0, $error_code = '', $detail = '' ) {
		parent::__construct( $message );
		$this->http_status = (int) $http_status;
		$this->error_code  = sanitize_key( $error_code );
		$this->detail      = is_scalar( $detail ) ? substr( sanitize_text_field( (string) $detail ), 0, 300 ) : '';
	}

	/**
	 * Return Bachs's own explanation, for authorized store managers.
	 *
	 * @return string
	 */
	public function get_detail() {
		return $this->detail;
	}

	/**
	 * Tell a refused request apart from one whose outcome is unknown.
	 *
	 * A timeout, 5xx, conflict, or rate limit may hide a completed write, so the
	 * original idempotency key must be kept. Other 4xx responses, and requests
	 * that never left this site, changed nothing at Bachs.
	 *
	 * @return bool
	 */
	public function is_definitive_rejection() {
		if ( 'not_sent' === $this->error_code ) {
			return true;
		}
		return $this->http_status >= 400 && $this->http_status < 500 && ! in_array( $this->http_status, array( 408, 409, 425, 429 ), true );
	}

	/**
	 * @return int
	 */
	public function get_http_status() {
		return $this->http_status;
	}

	/**
	 * @return string
	 */
	public function get_error_code() {
		return $this->error_code;
	}
}
