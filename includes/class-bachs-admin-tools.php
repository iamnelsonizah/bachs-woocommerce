<?php
/**
 * Merchant tools for Bachs resources that live outside a WooCommerce order.
 *
 * The tools are intentionally available only to WooCommerce managers. Every
 * write uses an admin-post handler, a nonce, strict input validation, and the
 * same fixed-host API client used by the payment gateway.
 *
 * @package Bachs_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bachs_Admin_Tools {
	const PAGE_SLUG   = 'bachs-tools';
	const STATE_OPTION = 'bachs_wc_admin_tool_state';

	/** Register the WooCommerce submenu and protected request handler. */
	public static function register_hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_bachs_admin_tool', array( __CLASS__, 'handle_action' ) );
	}

	/** Load the setup overview styles only on the Bachs tools screen. */
	public static function enqueue_assets( $hook_suffix ) {
		if ( false !== strpos( (string) $hook_suffix, self::PAGE_SLUG ) ) {
			self::enqueue_shared_assets();
		}
	}

	/** Add a single entry point for Bachs merchant resources. */
	public static function register_page() {
		add_submenu_page(
			'woocommerce',
			__( 'Bachs tools', 'bachs-woocommerce' ),
			__( 'Bachs tools', 'bachs-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/** Render the selected merchant tool. */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Bachs settings.', 'bachs-woocommerce' ) );
		}

		$tabs = array(
			'overview'      => __( 'Setup', 'bachs-woocommerce' ),
			'products'      => __( 'Products', 'bachs-woocommerce' ),
			'subscriptions' => __( 'Subscriptions', 'bachs-woocommerce' ),
			'disputes'      => __( 'Disputes', 'bachs-woocommerce' ),
			'payouts'       => __( 'Balances and payouts', 'bachs-woocommerce' ),
			'virtual'       => __( 'Virtual account', 'bachs-woocommerce' ),
			'checkout'      => __( 'Checkout settings', 'bachs-woocommerce' ),
			'portal'        => __( 'Customer portal', 'bachs-woocommerce' ),
		);
		$tab = isset( $_GET['tab'] ) && is_scalar( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'overview';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}

		echo '<div class="wrap bachs-tools"><h1 class="bachs-title">' . esc_html__( 'Bachs tools', 'bachs-woocommerce' ) . ' ' . self::badge( Bachs_Settings::environment() ) . '</h1><hr class="wp-header-end">'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
		self::render_notice();
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Bachs tools', 'bachs-woocommerce' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => $key ), admin_url( 'admin.php' ) );
			echo '<a class="nav-tab ' . ( $tab === $key ? 'nav-tab-active" aria-current="page' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'overview' === $tab ) {
			self::render_overview();
			echo '</div>';
			return;
		}

		if ( '' === Bachs_Settings::api_key() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Configure an API key for the selected Bachs environment in WooCommerce → Settings → Payments → Bachs before using these tools.', 'bachs-woocommerce' ) . '</p></div></div>';
			return;
		}

		$api = new Bachs_Api_Client();
		try {
			switch ( $tab ) {
				case 'products':
					self::render_products( $api );
					break;
				case 'subscriptions':
					self::render_subscriptions( $api );
					break;
				case 'disputes':
					self::render_disputes( $api );
					break;
				case 'payouts':
					self::render_payouts( $api );
					break;
				case 'virtual':
					self::render_virtual_account( $api );
					break;
				case 'checkout':
					self::render_checkout_settings( $api );
					break;
				case 'portal':
					self::render_customer_portal();
					break;
			}
		} catch ( Bachs_Api_Exception $exception ) {
			self::render_api_error( $exception );
		}

		echo '</div>';
	}

	/** Load the styles and behavior shared by every Bachs admin screen. */
	public static function enqueue_shared_assets() {
		wp_enqueue_style( 'bachs-wc-admin', BACHS_WC_URL . 'assets/css/admin-tools.css', array(), BACHS_WC_VERSION );
		wp_enqueue_script( 'bachs-wc-admin', BACHS_WC_URL . 'assets/js/admin.js', array(), BACHS_WC_VERSION, true );
		wp_localize_script( 'bachs-wc-admin', 'BachsAdmin', array( 'copied' => __( 'Copied', 'bachs-woocommerce' ) ) );
	}

	/**
	 * Render a provider status as a readable badge.
	 *
	 * @param string $status Raw status.
	 * @return string Escaped HTML.
	 */
	public static function badge( $status ) {
		$status = strtolower( (string) $status );
		$tones  = array(
			'good' => array( 'paid', 'active', 'approved', 'completed', 'succeeded', 'won', 'ready', 'enabled', 'refunded' ),
			'warn' => array( 'sandbox', 'needs_review', 'needs_response', 'past_due', 'pending', 'pending_review', 'processing', 'requesting', 'recording', 'under_review', 'trialing', 'paused', 'unpaid' ),
			'bad'  => array( 'failed', 'rejected', 'lost' ),
		);
		$tone = '';
		foreach ( $tones as $name => $statuses ) {
			if ( in_array( $status, $statuses, true ) ) {
				$tone = ' bachs-badge--' . $name;
			}
		}
		$labels = array(
			'paid'           => __( 'Paid', 'bachs-woocommerce' ),
			'unpaid'         => __( 'Not paid', 'bachs-woocommerce' ),
			'sandbox'        => __( 'Sandbox', 'bachs-woocommerce' ),
			'live'           => __( 'Live', 'bachs-woocommerce' ),
			'refunded'       => __( 'Refunded', 'bachs-woocommerce' ),
			'requesting'     => __( 'Not confirmed', 'bachs-woocommerce' ),
			'needs_review'   => __( 'Needs review', 'bachs-woocommerce' ),
			'needs_response' => __( 'Needs response', 'bachs-woocommerce' ),
		);
		$label = isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( str_replace( '_', ' ', $status ) );
		return '' === $status ? '' : '<span class="bachs-badge' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	/** Format a decimal string with its currency, keeping every digit Bachs sent. */
	private static function money( $amount, $currency ) {
		$amount = (string) $amount;
		if ( preg_match( '/^(-?)(\d+)(\.\d+)?$/', $amount, $parts ) ) {
			$amount = $parts[1] . strrev( implode( ',', str_split( strrev( $parts[2] ), 3 ) ) ) . ( isset( $parts[3] ) ? $parts[3] : '' );
		}
		return trim( $currency . ' ' . $amount );
	}

	/** Show a provider timestamp in the store's own timezone and format. */
	private static function when( $value ) {
		$time = '' === (string) $value ? false : strtotime( (string) $value );
		return $time ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : (string) $value;
	}

	/** Guide a store manager from a new install to a confirmed payment. */
	private static function render_overview() {
		$environment = Bachs_Settings::environment();
		$name        = 'live' === $environment ? __( 'Live', 'bachs-woocommerce' ) : __( 'Sandbox', 'bachs-woocommerce' );
		$options     = Bachs_Settings::all();
		$settings    = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=bachs' );
		$status      = Bachs_Webhook_Status::get( $environment );
		$verified    = isset( $status['verified']['time'] ) ? (int) $status['verified']['time'] : 0;
		$rejected    = isset( $status['rejected']['time'] ) ? (int) $status['rejected']['time'] : 0;
		$tested      = get_option( 'bachs_wc_connection_ok', array() );
		$key_print   = self::key_fingerprint();
		$key_ready   = Bachs_Settings::has_valid_api_key();
		$connected   = $key_ready && is_array( $tested ) && isset( $tested[ $environment ] ) && hash_equals( (string) $tested[ $environment ], $key_print );
		$secret      = Bachs_Settings::has_current_webhook_secret();
		$currency    = get_woocommerce_currency();
		$enabled     = isset( $options['enabled'] ) && 'yes' === $options['enabled'];
		$edit        = '<a class="button" href="' . esc_url( $settings ) . '">' . esc_html__( 'Open settings', 'bachs-woocommerce' ) . '</a>';

		echo '<section>';
		if ( ! Bachs_Settings::is_supported_currency( $currency ) ) {
			/* translators: %s: store currency code. */
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'Bachs cannot price a checkout in %s, so it is hidden from customers. Change the store currency under WooCommerce → Settings → General.', 'bachs-woocommerce' ), $currency ) ) . '</p></div>';
		}
		if ( 'live' === $environment && ! is_ssl() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Live payments need HTTPS, so Bachs is hidden from customers until this site uses it.', 'bachs-woocommerce' ) . '</p></div>';
		}
		if ( $rejected > $verified ) {
			/* translators: %s: how long ago. */
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'A webhook was rejected %s ago because its signature did not match. If it came from Bachs, copy the signing secret again: orders will not update until it matches.', 'bachs-woocommerce' ), human_time_diff( $rejected ) ) ) . '</p></div>';
		}

		/* translators: %s: environment name. */
		echo '<div class="bachs-card"><header><h2>' . esc_html( sprintf( __( '%s setup', 'bachs-woocommerce' ), $name ) ) . '</h2>' . $edit . '</header><ol class="bachs-steps">'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.

		self::step_start( $connected, __( 'Connect your Bachs account', 'bachs-woocommerce' ), $key_ready ? ( $connected ? __( 'The API key works.', 'bachs-woocommerce' ) : __( 'A key is saved. Test it to make sure Bachs accepts it.', 'bachs-woocommerce' ) ) : __( 'Create an API key in the Bachs Developer Portal, then add it in settings.', 'bachs-woocommerce' ) );
		echo '</div><div class="bachs-steps__action">';
		if ( $key_ready ) {
			self::form_start( 'overview', 'test_connection' );
			self::form_end( $connected ? __( 'Test again', 'bachs-woocommerce' ) : __( 'Test connection', 'bachs-woocommerce' ), $connected ? 'button' : 'button button-primary' );
		}
		echo '</div></li>';

		self::step_start( $secret, __( 'Connect the webhook', 'bachs-woocommerce' ), $secret ? __( 'The signing secret is saved. Bachs uses this address to tell your store about payments.', 'bachs-woocommerce' ) : __( 'Bachs uses this address to tell your store about payments. Connect it automatically, or add it in the Bachs Developer Portal and paste the signing secret in settings.', 'bachs-woocommerce' ) );
		echo '<div class="bachs-url"><code id="bachs-webhook-url">' . esc_html( self::webhook_url() ) . '</code><button type="button" class="button button-small" data-bachs-copy="bachs-webhook-url">' . esc_html__( 'Copy', 'bachs-woocommerce' ) . '</button></div>';
		$known = get_option( 'bachs_wc_webhook_events', array() );
		if ( $secret && ( ! isset( $known[ $environment ] ) || array_diff( Bachs_Webhook_Status::EVENTS, (array) $known[ $environment ] ) ) ) {
			echo '<p>' . esc_html__( 'Version 0.5.0 also needs the events checkout.completed, payment_method.saved, and payout.failed. Choose Reconnect to add them. If you added the webhook by hand, tick them in the Bachs Developer Portal.', 'bachs-woocommerce' ) . '</p>';
		}
		echo '</div><div class="bachs-steps__action">';
		if ( $key_ready && ! self::webhook_secret_is_constant() ) {
			self::form_start( 'overview', 'connect_webhook' );
			self::form_end( $secret ? __( 'Reconnect', 'bachs-woocommerce' ) : __( 'Connect automatically', 'bachs-woocommerce' ), $secret || ! $connected ? 'button' : 'button button-primary' );
		}
		echo '</div></li>';

		self::step_start( $enabled, __( 'Turn on Bachs at checkout', 'bachs-woocommerce' ), $enabled ? __( 'Customers can choose Bachs when they pay.', 'bachs-woocommerce' ) : __( 'Tick "Enable Bachs payments" in settings.', 'bachs-woocommerce' ) );
		echo '</div></li>';

		$confirmed = $verified > 0;
		self::step_start( $confirmed, 'live' === $environment ? __( 'Receive your first live payment', 'bachs-woocommerce' ) : __( 'Place a test order', 'bachs-woocommerce' ), $confirmed ? __( 'Bachs has reached this store with a signed webhook.', 'bachs-woocommerce' ) : __( 'Pay for an order and check that it moves to Processing by itself. That proves the webhook works.', 'bachs-woocommerce' ) );
		echo '</div></li></ol></div>';

		$review = count( wc_get_orders( array( 'payment_method' => 'bachs', 'status' => 'on-hold', 'limit' => 100, 'return' => 'ids' ) ) );
		echo '<div class="bachs-card"><header><h2>' . esc_html__( 'Activity', 'bachs-woocommerce' ) . '</h2></header><div class="bachs-card__body"><dl class="bachs-facts">';
		/* translators: 1: how long ago, 2: event type. */
		echo '<div><dt>' . esc_html__( 'Last webhook', 'bachs-woocommerce' ) . '</dt><dd>' . esc_html( $verified ? sprintf( __( '%1$s ago (%2$s)', 'bachs-woocommerce' ), human_time_diff( $verified ), $status['verified']['type'] ) : __( 'None received yet', 'bachs-woocommerce' ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Orders on hold for review', 'bachs-woocommerce' ) . '</dt><dd><a href="' . esc_url( self::orders_url( 'on-hold' ) ) . '">' . esc_html( number_format_i18n( $review ) . ( $review >= 100 ? '+' : '' ) ) . '</a></dd></div>';
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Bachs_Reconciler::HOOK ) : false;
		/* translators: %s: time until the next check. */
		echo '<div><dt>' . esc_html__( 'Missed payment check', 'bachs-woocommerce' ) . '</dt><dd>' . esc_html( is_int( $next ) ? ( $next > time() ? sprintf( __( 'Runs in %s', 'bachs-woocommerce' ), human_time_diff( $next ) ) : __( 'Due now', 'bachs-woocommerce' ) ) : ( true === $next ? __( 'Running now', 'bachs-woocommerce' ) : __( 'Not scheduled', 'bachs-woocommerce' ) ) ) . '</dd></div>';
		echo '</dl></div></div></section>';
	}

	/** Open one setup step. The caller closes the text column and list item. */
	private static function step_start( $done, $title, $text ) {
		$icon = $done
			? '<path d="M10 1a9 9 0 1 0 0 18 9 9 0 0 0 0-18Zm4.2 7-5 5.2a.9.9 0 0 1-1.3 0L5.7 11l1.2-1.2 1.6 1.6 4.4-4.6L14.2 8Z" fill="currentColor"/>'
			: '<circle cx="10" cy="10" r="8" fill="none" stroke="currentColor" stroke-width="1.5"/>';
		echo '<li class="' . ( $done ? 'is-done' : '' ) . '"><svg class="bachs-steps__mark" viewBox="0 0 20 20" aria-hidden="true">' . $icon . '</svg><div><strong>' . esc_html( $title ) . '</strong> <span class="screen-reader-text">' . esc_html( $done ? __( 'Done', 'bachs-woocommerce' ) : __( 'To do', 'bachs-woocommerce' ) ) . '</span><p>' . esc_html( $text ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Static icon markup.
	}

	/** Return the public webhook address for this store. */
	private static function webhook_url() {
		return rest_url( Bachs_Webhook_Controller::ROUTE_NAMESPACE . Bachs_Webhook_Controller::ROUTE );
	}

	/** Link to the order list for a status on either order storage engine. */
	private static function orders_url( $status ) {
		$util = '\\Automattic\\WooCommerce\\Utilities\\OrderUtil';
		return class_exists( $util ) && $util::custom_orders_table_usage_is_enabled()
			? admin_url( 'admin.php?page=wc-orders&status=wc-' . $status )
			: admin_url( 'edit.php?post_type=shop_order&post_status=wc-' . $status );
	}

	/** Identify the tested key without storing it, so a changed key needs a new test. */
	private static function key_fingerprint() {
		return substr( hash_hmac( 'sha256', Bachs_Settings::api_key(), wp_salt() ), 0, 32 );
	}

	/** Check whether wp-config.php controls the active webhook secret. */
	private static function webhook_secret_is_constant() {
		return defined( 'live' === Bachs_Settings::environment() ? 'BACHS_WC_LIVE_WEBHOOK_SECRET' : 'BACHS_WC_SANDBOX_WEBHOOK_SECRET' );
	}

	/** Confirm that Bachs accepts the saved key with the permission checkout needs. */
	private static function handle_test_connection( $api ) {
		$environment = Bachs_Settings::environment();
		$tested      = get_option( 'bachs_wc_connection_ok', array() );
		$tested      = is_array( $tested ) ? $tested : array();
		unset( $tested[ $environment ] );
		update_option( 'bachs_wc_connection_ok', $tested, false );
		$api->list_payments( array( 'limit' => 1 ) );
		$tested[ $environment ] = self::key_fingerprint();
		update_option( 'bachs_wc_connection_ok', $tested, false );
	}

	/** Register this store's webhook in Bachs and save its signing secret. */
	private static function handle_connect_webhook( $api ) {
		$url  = self::webhook_url();
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || 'localhost' === $host || preg_match( '/\.(local|test|localhost)$/', $host ) ) {
			throw new InvalidArgumentException( esc_html__( 'Bachs can only reach a public HTTPS address. Connect the webhook from the public site, or use a tunnel while developing.', 'bachs-woocommerce' ) );
		}
		if ( self::webhook_secret_is_constant() ) {
			throw new InvalidArgumentException( esc_html__( 'The webhook secret is set in wp-config.php, so it cannot be changed here.', 'bachs-woocommerce' ) );
		}

		// Reuse this store's endpoint when it exists, so events are not delivered twice.
		$endpoint = null;
		$offset   = 0;
		do {
			$page  = $api->list_webhook_endpoints( array( 'limit' => 50, 'offset' => $offset ) );
			$items = self::items( $page, array( 'items' ) );
			foreach ( $items as $item ) {
				if ( untrailingslashit( self::value( $item, 'url' ) ) === untrailingslashit( $url ) ) {
					$endpoint = $item;
					break 2;
				}
			}
			$offset += 50;
		} while ( ! empty( $items ) && ! empty( $page['pagination']['has_more'] ) && $offset < 500 );

		if ( $endpoint ) {
			$id      = self::value( $endpoint, 'endpoint_id' );
			$current = isset( $endpoint['event_types'] ) && is_array( $endpoint['event_types'] ) ? $endpoint['event_types'] : array();
			// Read the secret first: without that permission, nothing should change.
			$response = $api->retrieve_webhook_secret( $id );
			$secret   = self::value( $response, 'secret' );
			if ( array_diff( Bachs_Webhook_Status::EVENTS, $current ) || empty( $endpoint['enabled'] ) ) {
				$api->update_webhook_endpoint( $id, array( 'enabled' => true, 'event_types' => array_values( array_unique( array_merge( $current, Bachs_Webhook_Status::EVENTS ) ) ) ) );
			}
		} else {
			$payload  = array( 'name' => 'WooCommerce', 'url' => $url, 'event_types' => Bachs_Webhook_Status::EVENTS );
			$response = $api->create_webhook_endpoint( $payload, 'bachs-wc-webhook-' . wp_generate_uuid4() );
			$secret   = self::value( $response, 'signing_secret' );
		}
		if ( '' === $secret ) {
			throw new Bachs_Api_Exception( __( 'Bachs did not return a signing secret.', 'bachs-woocommerce' ), 0, 'invalid_response' );
		}

		$options = Bachs_Settings::all();
		$options[ 'live' === Bachs_Settings::environment() ? 'live_webhook_secret' : 'sandbox_webhook_secret' ] = $secret;
		update_option( Bachs_Settings::OPTION_NAME, $options );

		$connected = get_option( 'bachs_wc_webhook_events', array() );
		$connected = is_array( $connected ) ? $connected : array();
		$connected[ Bachs_Settings::environment() ] = Bachs_Webhook_Status::EVENTS;
		update_option( 'bachs_wc_webhook_events', $connected, false );
	}

	/** Validate and dispatch a WooCommerce manager's write action. */
	public static function handle_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Bachs resources.', 'bachs-woocommerce' ) );
		}
		check_admin_referer( 'bachs_admin_tool_action' );

		$tab    = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		$action = isset( $_POST['bachs_tool_action'] ) ? sanitize_key( wp_unslash( $_POST['bachs_tool_action'] ) ) : '';
		$api    = new Bachs_Api_Client();
		try {
			switch ( $action ) {
				case 'test_connection':
					self::handle_test_connection( $api );
					$tab = 'overview';
					break;
				case 'connect_webhook':
					self::handle_connect_webhook( $api );
					$tab = 'overview';
					break;
				case 'create_product':
					self::handle_create_product( $api );
					$tab = 'products';
					break;
				case 'retry_product':
					self::handle_retry_product( $api );
					$tab = 'products';
					break;
				case 'cancel_subscription':
					self::handle_cancel_subscription( $api );
					$tab = 'subscriptions';
					break;
				case 'save_dispute_evidence':
					self::handle_save_dispute_evidence( $api );
					$tab = 'disputes';
					break;
				case 'upload_dispute_document':
					self::handle_upload_dispute_document( $api );
					$tab = 'disputes';
					break;
				case 'submit_dispute':
					self::handle_submit_dispute( $api );
					$tab = 'disputes';
					break;
				case 'create_payout':
					self::handle_create_payout( $api );
					$tab = 'payouts';
					break;
				case 'retry_payout':
					self::handle_retry_payout( $api );
					$tab = 'payouts';
					break;
				case 'save_payout_schedule':
					self::handle_save_payout_schedule( $api );
					$tab = 'payouts';
					break;
				case 'create_virtual_account':
					self::handle_create_virtual_account( $api );
					$tab = 'virtual';
					break;
				case 'save_checkout_settings':
					self::handle_save_checkout_settings( $api );
					$tab = 'checkout';
					break;
				case 'create_portal_session':
					self::handle_create_portal_session( $api );
					$tab = 'portal';
					break;
				default:
					wp_die( esc_html__( 'The requested Bachs action is not available.', 'bachs-woocommerce' ) );
			}
			$extra = array();
			if ( 'disputes' === $tab && isset( $_POST['dispute_id'] ) ) {
				$posted_dispute_id = sanitize_text_field( wp_unslash( $_POST['dispute_id'] ) );
				if ( preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $posted_dispute_id ) ) {
					$extra['dispute_id'] = $posted_dispute_id;
				}
			}
			self::redirect( $tab, 'success', '', $extra );
		} catch ( Bachs_Api_Exception $exception ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					'Bachs admin tool request failed (' . $exception->get_error_code() . ').',
					array( 'source' => 'bachs-woocommerce' )
				);
			}
			$extra = self::posted_dispute_return_args( $tab );
			self::save_error( self::explain( $exception ) );
			self::redirect( $tab, 'api_error', $exception->get_error_code(), $extra );
		} catch ( InvalidArgumentException $exception ) {
			self::save_error( $exception->getMessage() );
			self::redirect( $tab, 'invalid', '', self::posted_dispute_return_args( $tab ) );
		} catch ( Throwable $exception ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Bachs admin tool action failed (' . get_class( $exception ) . ').', array( 'source' => 'bachs-woocommerce' ) );
			}
			self::redirect( $tab, 'api_error', '', self::posted_dispute_return_args( $tab ) );
		}
	}

	/** Render products and the form for creating a product in the Bachs catalog. */
	private static function render_products( $api ) {
		$cursor = isset( $_GET['cursor'] ) ? sanitize_text_field( wp_unslash( $_GET['cursor'] ) ) : '';
		$page = $api->list_products( array( 'limit' => 25, 'cursor' => $cursor ) );
		echo '<h2>' . esc_html__( 'Bachs product catalog', 'bachs-woocommerce' ) . '</h2>';
		$products = self::items( $page, array( 'items', 'products' ) );
		if ( empty( $products ) ) {
			echo '<p class="bachs-empty">' . esc_html__( 'No products yet. Create one below.', 'bachs-woocommerce' ) . '</p>';
		} else {
			echo '<div class="bachs-table-wrap"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Price', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Billing', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'ID', 'bachs-woocommerce' ) . '</th></tr></thead><tbody>';
			foreach ( $products as $product ) {
				$price = isset( $product['price'] ) && is_array( $product['price'] ) ? $product['price'] : array();
				$cycle = isset( $product['billing_cycle'] ) && is_array( $product['billing_cycle'] ) ? $product['billing_cycle'] : array();
				$billing = empty( $cycle ) ? __( 'One-time', 'bachs-woocommerce' ) : self::billing_label( $cycle );
				echo '<tr><td>' . esc_html( self::value( $product, 'name' ) ) . '</td><td>' . esc_html( self::money( self::value( $price, 'amount' ), self::value( $price, 'currency' ) ) ) . '</td><td>' . esc_html( $billing ) . '</td><td>' . self::badge( self::value( $product, 'status' ) ) . '</td><td><code>' . esc_html( self::value( $product, 'id' ) ) . '</code></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		$pagination = isset( $page['pagination'] ) && is_array( $page['pagination'] ) ? $page['pagination'] : array();
		self::render_cursor_pagination( 'products', $pagination );
		$pending = get_transient( self::product_operation_transient_key() );
		if ( is_array( $pending ) && isset( $pending['environment'], $pending['reference'] ) && Bachs_Settings::environment() === $pending['environment'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A product request may have reached Bachs without a response. Retry the saved request with the same reference to recover it safely.', 'bachs-woocommerce' ) . ' <code>' . esc_html( $pending['reference'] ) . '</code></p>';
			self::form_start( 'products', 'retry_product' );
			self::form_end( __( 'Retry saved product request', 'bachs-woocommerce' ) );
			echo '</div>';
		}

		echo '<h2>' . esc_html__( 'Create a Bachs product', 'bachs-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'This adds a product to the Bachs catalog. It does not change WooCommerce product prices or checkout line items.', 'bachs-woocommerce' ) . '</p>';
		self::form_start( 'products', 'create_product' );
		echo '<table class="form-table"><tr><th><label for="bachs-product-name">' . esc_html__( 'Name', 'bachs-woocommerce' ) . '</label></th><td><input required maxlength="255" class="regular-text" id="bachs-product-name" name="name"></td></tr>';
		echo '<tr><th><label for="bachs-product-reference">' . esc_html__( 'Stable reference', 'bachs-woocommerce' ) . '</label></th><td><input required class="regular-text" maxlength="80" pattern="[A-Za-z0-9_-]+" id="bachs-product-reference" name="reference"><p class="description">' . esc_html__( 'Use a unique reference for this catalog item. It is used to make retries safe.', 'bachs-woocommerce' ) . '</p></td></tr>';
		echo '<tr><th><label for="bachs-product-description">' . esc_html__( 'Description', 'bachs-woocommerce' ) . '</label></th><td><textarea class="large-text" rows="3" maxlength="5000" id="bachs-product-description" name="description"></textarea></td></tr>';
		echo '<tr><th><label for="bachs-product-currency">' . esc_html__( 'Currency', 'bachs-woocommerce' ) . '</label></th><td><input required class="small-text" maxlength="3" pattern="[A-Za-z]{3}" value="' . esc_attr( get_woocommerce_currency() ) . '" id="bachs-product-currency" name="currency"></td></tr>';
		echo '<tr><th><label for="bachs-product-amount">' . esc_html__( 'Amount', 'bachs-woocommerce' ) . '</label></th><td><input required class="regular-text" inputmode="decimal" pattern="[0-9]+(\\.[0-9]{1,6})?" id="bachs-product-amount" name="amount"></td></tr>';
		echo '<tr><th><label for="bachs-product-interval">' . esc_html__( 'Recurring cadence', 'bachs-woocommerce' ) . '</label></th><td><select id="bachs-product-interval" name="interval"><option value="">' . esc_html__( 'One-time product', 'bachs-woocommerce' ) . '</option><option value="day">' . esc_html__( 'Every N days', 'bachs-woocommerce' ) . '</option><option value="week">' . esc_html__( 'Every N weeks', 'bachs-woocommerce' ) . '</option><option value="month">' . esc_html__( 'Every N months', 'bachs-woocommerce' ) . '</option><option value="year">' . esc_html__( 'Every N years', 'bachs-woocommerce' ) . '</option></select> <input class="small-text" type="number" min="1" max="12" value="1" name="frequency" aria-label="' . esc_attr__( 'Billing frequency', 'bachs-woocommerce' ) . '"></td></tr></table>';
		self::form_end( __( 'Create product', 'bachs-woocommerce' ) );
	}

	/** Render Bachs subscriptions and safe cancellation controls. */
	private static function render_subscriptions( $api ) {
		$offset = isset( $_GET['offset'] ) ? absint( wp_unslash( $_GET['offset'] ) ) : 0;
		$page = $api->list_subscriptions( array( 'limit' => 25, 'offset' => $offset ) );
		$items = self::items( $page, array( 'items', 'subscriptions' ) );
		echo '<h2>' . esc_html__( 'Bachs subscriptions', 'bachs-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'These are Bachs subscriptions for the selected environment. This page does not create WooCommerce subscription orders or control product access.', 'bachs-woocommerce' ) . '</p>';
		if ( empty( $items ) ) {
			echo '<p class="bachs-empty">' . esc_html__( 'No subscriptions yet.', 'bachs-woocommerce' ) . '</p>';
			return;
		}
		echo '<div class="bachs-table-wrap"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Customer', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Product', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Amount', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Next billing', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Actions', 'bachs-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$customer = isset( $item['customer'] ) && is_array( $item['customer'] ) ? $item['customer'] : array();
			$product = isset( $item['product'] ) && is_array( $item['product'] ) ? $item['product'] : array();
			$can_cancel = in_array( self::value( $item, 'status' ), array( 'active', 'trialing', 'past_due', 'paused' ), true );
			echo '<tr><td>' . esc_html( self::value( $customer, 'email' ) ) . '</td><td>' . esc_html( self::value( $product, 'name' ) ) . '</td><td>' . esc_html( self::money( self::value( $item, 'amount' ), self::value( $item, 'currency' ) ) ) . '</td><td>' . self::badge( self::value( $item, 'status' ) ) . '</td><td>' . esc_html( self::when( self::value( $item, 'next_billed_at' ) ) ) . '</td><td>';
			if ( $can_cancel && '' !== self::value( $item, 'id' ) ) {
				echo '<details><summary>' . esc_html__( 'Cancel', 'bachs-woocommerce' ) . '</summary>';
				self::form_start( 'subscriptions', 'cancel_subscription' );
				echo '<input type="hidden" name="subscription_id" value="' . esc_attr( self::value( $item, 'id' ) ) . '">';
				echo '<label><input type="checkbox" name="cancel_at_period_end" value="yes" checked> ' . esc_html__( 'At period end', 'bachs-woocommerce' ) . '</label> ';
				echo '<input type="text" maxlength="255" name="reason" placeholder="' . esc_attr__( 'Reason (optional)', 'bachs-woocommerce' ) . '"> ';
				echo '<label><input required type="checkbox" name="confirm_cancel" value="yes"> ' . esc_html__( 'Confirm cancellation', 'bachs-woocommerce' ) . '</label> ';
				echo '<button class="button" type="submit">' . esc_html__( 'Cancel subscription', 'bachs-woocommerce' ) . '</button>';
				self::form_close();
				echo '</details>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		$total = isset( $page['pagination']['total'] ) ? absint( $page['pagination']['total'] ) : ( isset( $page['total'] ) ? absint( $page['total'] ) : 0 );
		self::render_offset_pagination( 'subscriptions', $offset, 25, $total );
	}

	/** Render dispute list and its text evidence editor. */
	private static function render_disputes( $api ) {
		$offset = isset( $_GET['offset'] ) ? absint( wp_unslash( $_GET['offset'] ) ) : 0;
		$page = $api->list_disputes( array( 'limit' => 25, 'offset' => $offset ) );
		$items = self::items( $page, array( 'items', 'disputes' ) );
		echo '<h2>' . esc_html__( 'Bachs disputes', 'bachs-woocommerce' ) . '</h2>';
		if ( empty( $items ) ) {
			echo '<p class="bachs-empty">' . esc_html__( 'No disputes. Nothing needs your attention.', 'bachs-woocommerce' ) . '</p>';
		} else {
			echo '<div class="bachs-table-wrap"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'ID', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Reason', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Amount', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Deadline', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Review', 'bachs-woocommerce' ) . '</th></tr></thead><tbody>';
			foreach ( $items as $item ) {
				$id = self::value( $item, 'dispute_id' );
				$detail_url = add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'disputes', 'dispute_id' => $id ), admin_url( 'admin.php' ) );
				echo '<tr><td><code>' . esc_html( $id ) . '</code></td><td>' . esc_html( ucfirst( str_replace( '_', ' ', self::value( $item, 'reason' ) ) ) ) . '</td><td>' . esc_html( self::money( self::value( $item, 'amount' ), self::value( $item, 'currency' ) ) ) . '</td><td>' . self::badge( self::value( $item, 'status' ) ) . '</td><td>' . esc_html( self::when( self::value( $item, 'response_deadline_at' ) ) ) . '</td><td><a class="button" href="' . esc_url( $detail_url ) . '">' . esc_html__( 'Review evidence', 'bachs-woocommerce' ) . '</a></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		self::render_offset_pagination( 'disputes', $offset, 25, isset( $page['total'] ) ? absint( $page['total'] ) : 0 );

		$dispute_id = isset( $_GET['dispute_id'] ) ? sanitize_text_field( wp_unslash( $_GET['dispute_id'] ) ) : '';
		if ( '' === $dispute_id ) {
			return;
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $dispute_id ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The dispute ID is invalid.', 'bachs-woocommerce' ) . '</p></div>';
			return;
		}
		$dispute = $api->retrieve_dispute( $dispute_id );
		$evidence = isset( $dispute['evidence'] ) && is_array( $dispute['evidence'] ) ? $dispute['evidence'] : array();
		if ( ! isset( $dispute['is_response_editable'] ) || true !== $dispute['is_response_editable'] ) {
			echo '<h2>' . esc_html__( 'Evidence for dispute', 'bachs-woocommerce' ) . ' <code>' . esc_html( $dispute_id ) . '</code></h2>';
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Bachs reports that a response for this dispute is no longer editable. Review its status in Bachs before taking further action.', 'bachs-woocommerce' ) . '</p></div>';
			return;
		}
		$fields = array(
			'customer_name' => __( 'Customer name', 'bachs-woocommerce' ),
			'customer_email_address' => __( 'Customer email', 'bachs-woocommerce' ),
			'billing_address' => __( 'Billing address', 'bachs-woocommerce' ),
			'product_description' => __( 'Product or service description', 'bachs-woocommerce' ),
			'service_date' => __( 'Service date', 'bachs-woocommerce' ),
			'access_activity_log' => __( 'Access or activity log', 'bachs-woocommerce' ),
			'customer_communication_attachment_id' => __( 'Customer communication upload ID', 'bachs-woocommerce' ),
			'cancellation_policy_attachment_id' => __( 'Cancellation policy upload ID', 'bachs-woocommerce' ),
			'refund_policy_attachment_id' => __( 'Refund policy upload ID', 'bachs-woocommerce' ),
			'uncategorized_attachment_id' => __( 'Other supporting document upload ID', 'bachs-woocommerce' ),
			'cancellation_policy_disclosure' => __( 'Cancellation policy disclosure', 'bachs-woocommerce' ),
			'refund_policy_disclosure' => __( 'Refund policy disclosure', 'bachs-woocommerce' ),
			'refund_refusal_explanation' => __( 'Refund refusal explanation', 'bachs-woocommerce' ),
			'notes' => __( 'Additional notes', 'bachs-woocommerce' ),
		);
		echo '<h2>' . esc_html__( 'Evidence for dispute', 'bachs-woocommerce' ) . ' <code>' . esc_html( $dispute_id ) . '</code></h2>';
		echo '<h3>' . esc_html__( 'Upload supporting document', 'bachs-woocommerce' ) . '</h3><p>' . esc_html__( 'Accepted formats: PDF, JPEG, PNG, and GIF. Maximum file size: 10 MB. The file is sent to Bachs and is not added to the WordPress media library.', 'bachs-woocommerce' ) . '</p>';
		self::form_start( 'disputes', 'upload_dispute_document' );
		echo '<input type="hidden" name="dispute_id" value="' . esc_attr( $dispute_id ) . '"><p><label for="bachs-dispute-document">' . esc_html__( 'Supporting document', 'bachs-woocommerce' ) . '</label> <input required type="file" id="bachs-dispute-document" name="document" accept=".pdf,.jpg,.jpeg,.png,.gif,application/pdf,image/jpeg,image/png,image/gif"></p><p><label for="bachs-dispute-field">' . esc_html__( 'What does it show?', 'bachs-woocommerce' ) . '</label> <select id="bachs-dispute-field" name="evidence_field">';
		foreach ( self::attachment_fields() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		self::form_end( __( 'Upload document', 'bachs-woocommerce' ) );
		$order     = Bachs_Dispute_Evidence::find_order( array( 'dispute_id' => $dispute_id ) + $dispute, Bachs_Settings::environment() );
		$suggested = $order ? array_diff_key( Bachs_Dispute_Evidence::from_order( $order ), array_filter( $evidence ) ) : array();
		if ( $suggested ) {
			/* translators: %s: order number. */
			echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( __( 'Empty fields were filled in from order #%s and are marked below. Check them, then choose Save evidence. Bachs does not have them until you save.', 'bachs-woocommerce' ), $order->get_order_number() ) ) . '</p></div>';
		}
		self::form_start( 'disputes', 'save_dispute_evidence' );
		echo '<input type="hidden" name="dispute_id" value="' . esc_attr( $dispute_id ) . '"><table class="form-table">';
		foreach ( $fields as $key => $label ) {
			$value = isset( $evidence[ $key ] ) && is_scalar( $evidence[ $key ] ) ? (string) $evidence[ $key ] : '';
			$mark  = '';
			if ( isset( $suggested[ $key ] ) ) {
				$value = $suggested[ $key ];
				$mark  = '<p class="description">' . esc_html__( 'From the order, not saved yet', 'bachs-woocommerce' ) . '</p>';
			}
			echo '<tr><th><label for="bachs-evidence-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>' . $mark . '</th><td><textarea class="large-text" rows="' . esc_attr( min( 8, max( 2, substr_count( $value, "\n" ) + 1 ) ) ) . '" maxlength="5000" id="bachs-evidence-' . esc_attr( $key ) . '" name="evidence[' . esc_attr( $key ) . ']">' . esc_textarea( $value ) . '</textarea></td></tr>';
		}
		echo '</table>';
		self::form_end( __( 'Save evidence', 'bachs-woocommerce' ), $suggested ? 'button button-primary' : 'button button-secondary' );
		if ( ! array_filter( $evidence ) ) {
			echo '<p class="description">' . esc_html__( 'Save your evidence first. You can submit the response after that.', 'bachs-woocommerce' ) . '</p>';
			return;
		}
		self::form_start( 'disputes', 'submit_dispute' );
		echo '<input type="hidden" name="dispute_id" value="' . esc_attr( $dispute_id ) . '"><p><label><input required type="checkbox" name="confirm_submit" value="yes"> ' . esc_html__( 'I have reviewed this response and want to submit it to Bachs. Submission may be final.', 'bachs-woocommerce' ) . '</label></p>';
		self::form_end( __( 'Submit dispute response', 'bachs-woocommerce' ), 'button button-primary' );
	}

	/** Render balances, approved destinations, and payout history. */
	private static function render_payouts( $api ) {
		$balances = self::read( array( $api, 'get_balances' ) );
		$destination_offset = isset( $_GET['destination_offset'] ) ? absint( wp_unslash( $_GET['destination_offset'] ) ) : 0;
		$payout_offset = isset( $_GET['offset'] ) ? absint( wp_unslash( $_GET['offset'] ) ) : 0;
		$destinations_page = self::read( static function () use ( $api, $destination_offset ) { return $api->list_payout_destinations( array( 'limit' => 50, 'offset' => $destination_offset ) ); } );
		$payouts_page = self::read( static function () use ( $api, $payout_offset ) { return $api->list_payouts( array( 'limit' => 25, 'offset' => $payout_offset ) ); } );
		$balance_items = self::items( $balances, array( 'balances', 'items' ) );
		$destinations = self::items( $destinations_page, array( 'destinations', 'items' ) );
		$payouts = self::items( $payouts_page, array( 'items', 'payouts' ) );
		echo '<h2>' . esc_html__( 'Balances', 'bachs-woocommerce' ) . '</h2>';
		if ( empty( $balance_items ) ) {
			echo '<p class="bachs-empty">' . esc_html__( 'No balances to show yet.', 'bachs-woocommerce' ) . '</p>';
		} else {
			echo '<div class="bachs-balances">';
			foreach ( $balance_items as $balance ) {
				$currency = self::value( $balance, 'currency' );
				echo '<div class="bachs-card"><p>' . esc_html__( 'Available', 'bachs-woocommerce' ) . '</p><div class="bachs-balances__amount">' . esc_html( self::money( self::value( $balance, 'available_balance' ), $currency ) ) . '</div>';
				/* translators: %s: amount. */
				echo '<p>' . esc_html( sprintf( __( '%s pending', 'bachs-woocommerce' ), self::money( self::value( $balance, 'pending_balance' ), $currency ) ) ) . '</p>';
				if ( (float) self::value( $balance, 'reserve_balance' ) > 0 ) {
					/* translators: %s: amount. */
					echo '<p>' . esc_html( sprintf( __( '%s held in reserve', 'bachs-woocommerce' ), self::money( self::value( $balance, 'reserve_balance' ), $currency ) ) ) . '</p>';
				}
				echo '</div>';
			}
			echo '</div>';
		}
		self::render_payout_schedules( $api, $balance_items );

		echo '<h2>' . esc_html__( 'Payout destinations', 'bachs-woocommerce' ) . '</h2>';
		$usable_destinations = array();
		if ( ! empty( $destinations ) ) {
			echo '<div class="bachs-table-wrap"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Destination', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Currency', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Usable', 'bachs-woocommerce' ) . '</th></tr></thead><tbody>';
			foreach ( $destinations as $destination ) {
				$name = self::value( $destination, 'name' );
				if ( '' === $name ) {
					$name = self::value( $destination, 'bank_name' );
				}
				$usable = isset( $destination['is_usable'] ) && true === $destination['is_usable'];
				if ( $usable && '' !== self::value( $destination, 'id' ) ) {
					$usable_destinations[] = $destination;
				}
				echo '<tr><td>' . esc_html( $name . ' (' . self::value( $destination, 'id' ) . ')' ) . '</td><td>' . esc_html( self::value( $destination, 'currency' ) ) . '</td><td>' . self::badge( self::value( $destination, 'status' ) ) . '</td><td>' . esc_html( $usable ? __( 'Yes', 'bachs-woocommerce' ) : __( 'No', 'bachs-woocommerce' ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p>' . esc_html__( 'No payout destinations were returned. Add and approve a destination in your Bachs account before creating a payout.', 'bachs-woocommerce' ) . '</p>';
		}
		self::render_offset_pagination( 'payouts', $destination_offset, 50, isset( $destinations_page['total'] ) ? absint( $destinations_page['total'] ) : 0, 'destination_offset' );

		echo '<h2>' . esc_html__( 'Create a payout', 'bachs-woocommerce' ) . '</h2>';
		echo '<p class="notice notice-warning inline"><strong>' . esc_html__( 'This sends money from your Bachs balance.', 'bachs-woocommerce' ) . '</strong> ' . esc_html__( 'Confirm the destination and amount in Bachs before submitting. The payout fee is charged on top of the requested amount.', 'bachs-woocommerce' ) . '</p>';
		if ( empty( $usable_destinations ) ) {
			echo '<p>' . esc_html__( 'A usable destination is required before this store can create a payout.', 'bachs-woocommerce' ) . '</p>';
		} else {
			$pending = get_transient( self::payout_operation_transient_key() );
			if ( is_array( $pending ) && isset( $pending['environment'], $pending['payload'] ) && Bachs_Settings::environment() === $pending['environment'] ) {
				$reference = self::value( $pending['payload'], 'reference' );
				$reconciled = self::read( static function () use ( $api, $reference ) { return $api->list_payouts( array( 'limit' => 1, 'offset' => 0, 'reference' => $reference ) ); } );
				$known_payouts = array_filter( self::items( $reconciled, array( 'items' ) ), static function ( $payout ) use ( $reference ) { return $reference === self::value( $payout, 'reference' ); } );
				$known_payouts = array_values( $known_payouts );
				if ( ! empty( $known_payouts ) ) {
					delete_transient( self::payout_operation_transient_key() );
					echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Bachs already has a payout with the saved reference. Its latest status is:', 'bachs-woocommerce' ) . ' <strong>' . esc_html( self::value( $known_payouts[0], 'status' ) ) . '</strong></p></div>';
				} else {
					echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A payout request may have reached Bachs without a response. Check the recent payout history, then use this retry control to repeat the exact saved request with its original idempotency key.', 'bachs-woocommerce' ) . ' <code>' . esc_html( $reference ) . '</code></p>';
					self::form_start( 'payouts', 'retry_payout' );
					echo '<p><label><input required type="checkbox" name="confirm_payout" value="yes"> ' . esc_html__( 'I have checked the payout history and confirm retrying this exact request.', 'bachs-woocommerce' ) . '</label></p>';
					self::form_end( __( 'Retry saved payout request', 'bachs-woocommerce' ), 'button button-primary' );
					echo '</div>';
				}
			}
			self::form_start( 'payouts', 'create_payout' );
			echo '<table class="form-table"><tr><th><label for="bachs-payout-destination">' . esc_html__( 'Destination', 'bachs-woocommerce' ) . '</label></th><td><select required id="bachs-payout-destination" name="destination">';
			foreach ( $usable_destinations as $destination ) {
				$label = self::value( $destination, 'name' );
				if ( '' === $label ) {
					$label = self::value( $destination, 'bank_name' );
				}
				$label .= ' — ' . self::value( $destination, 'currency' ) . ' — ' . self::value( $destination, 'id' );
				echo '<option value="' . esc_attr( self::value( $destination, 'id' ) ) . '">' . esc_html( $label ) . '</option>';
			}
			echo '</select></td></tr><tr><th><label for="bachs-payout-amount">' . esc_html__( 'Recipient amount', 'bachs-woocommerce' ) . '</label></th><td><input required class="regular-text" inputmode="decimal" pattern="[0-9]+(\\.[0-9]{1,6})?" id="bachs-payout-amount" name="amount"></td></tr>';
			echo '<tr><th><label for="bachs-payout-reference">' . esc_html__( 'Unique reference', 'bachs-woocommerce' ) . '</label></th><td><input required class="regular-text" maxlength="100" id="bachs-payout-reference" name="reference"><p class="description">' . esc_html__( 'Keep this reference unchanged when reconciling an uncertain request. A different request needs a new reference.', 'bachs-woocommerce' ) . '</p></td></tr></table>';
			echo '<p><label><input required type="checkbox" name="confirm_payout" value="yes"> ' . esc_html__( 'I confirm that this payout should be sent.', 'bachs-woocommerce' ) . '</label></p>';
			self::form_end( __( 'Create payout', 'bachs-woocommerce' ), 'button button-primary' );
		}

		echo '<h2>' . esc_html__( 'Recent payouts', 'bachs-woocommerce' ) . '</h2>';
		if ( empty( $payouts ) ) {
			echo '<p class="bachs-empty">' . esc_html__( 'No payouts yet.', 'bachs-woocommerce' ) . '</p>';
		} else {
			echo '<div class="bachs-table-wrap"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'ID', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Reference', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Amount', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Created', 'bachs-woocommerce' ) . '</th></tr></thead><tbody>';
			foreach ( $payouts as $payout ) {
				echo '<tr><td><code>' . esc_html( self::value( $payout, 'id' ) ) . '</code></td><td>' . esc_html( self::value( $payout, 'reference' ) ) . '</td><td>' . esc_html( self::money( self::value( $payout, 'amount' ), self::value( $payout, 'currency' ) ) ) . '</td><td>' . self::badge( self::value( $payout, 'status' ) ) . '</td><td>' . esc_html( self::when( self::value( $payout, 'created_at' ) ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		self::render_offset_pagination( 'payouts', $payout_offset, 25, isset( $payouts_page['total'] ) ? absint( $payouts_page['total'] ) : 0 );
	}

	/** Show and edit each balance currency's automatic payout schedule. */
	private static function render_payout_schedules( $api, $balance_items ) {
		echo '<h2>' . esc_html__( 'Automatic payout schedules', 'bachs-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Schedules can automatically send eligible settled customer collections to the account’s default payout destination. A saved schedule controls when Bachs starts a payout; it does not guarantee bank or wallet delivery time. Editing one currency leaves other currencies unchanged.', 'bachs-woocommerce' ) . '</p>';
		$schedules_response = self::read( array( $api, 'get_payout_schedule' ) );
		$schedules = isset( $schedules_response['schedule_by_currency'] ) && is_array( $schedules_response['schedule_by_currency'] )
			? $schedules_response['schedule_by_currency']
			: array();
		if ( null === $schedules_response ) {
			return;
		}
		if ( ! empty( $schedules ) ) {
			echo '<div class="bachs-table-wrap"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Currency', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Interval', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Next run', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Minimum balance', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'bachs-woocommerce' ) . '</th></tr></thead><tbody>';
			foreach ( $schedules as $currency => $schedule ) {
				if ( ! is_array( $schedule ) || ! preg_match( '/^[A-Z0-9_]{3,10}$/', (string) $currency ) ) {
					continue;
				}
				$interval = self::value( $schedule, 'interval' );
				$days = array();
				if ( isset( $schedule['weekly_payout_days'] ) && is_array( $schedule['weekly_payout_days'] ) ) {
					$days = array_map( 'sanitize_key', $schedule['weekly_payout_days'] );
				} elseif ( isset( $schedule['monthly_payout_days'] ) && is_array( $schedule['monthly_payout_days'] ) ) {
					$days = array_map( 'absint', $schedule['monthly_payout_days'] );
				}
				$details = '' !== self::value( $schedule, 'payout_currency' ) && $currency !== self::value( $schedule, 'payout_currency' )
					? ' ' . sprintf( __( '(pays out as %s)', 'bachs-woocommerce' ), self::value( $schedule, 'payout_currency' ) )
					: '';
				$next_run = self::value( $schedule, 'next_run_at' );
				$minimum = self::value( $schedule, 'minimum_amount' );
				$status = self::value( $schedule, 'disabled_reason' );
				if ( '' === $status ) {
					$status = 'manual' === $interval ? __( 'Automatic payouts off', 'bachs-woocommerce' ) : __( 'Enabled', 'bachs-woocommerce' );
				}
				$row_details = '' !== $next_run ? self::when( $next_run ) : __( 'Not scheduled', 'bachs-woocommerce' );
				if ( ! empty( $days ) ) {
					$row_details .= ' (' . implode( ', ', array_map( 'ucfirst', array_map( 'strval', $days ) ) ) . ')';
				}
				echo '<tr><td>' . esc_html( $currency . $details ) . '</td><td>' . esc_html( ucfirst( $interval ) ) . '</td><td>' . esc_html( $row_details ) . '</td><td>' . esc_html( '' === $minimum ? '—' : self::money( $minimum, $currency ) ) . '</td><td>' . esc_html( $status ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p>' . esc_html__( 'No automatic payout schedules are configured.', 'bachs-woocommerce' ) . '</p>';
		}

		if ( empty( $balance_items ) ) {
			echo '<p>' . esc_html__( 'A balance currency is required before you can configure a schedule.', 'bachs-woocommerce' ) . '</p>';
			return;
		}

		echo '<h3>' . esc_html__( 'Set a schedule for one currency', 'bachs-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'Changing a schedule replaces that currency’s settings. Select Manual to disable automatic payouts for that currency.', 'bachs-woocommerce' ) . '</p>';
		self::form_start( 'payouts', 'save_payout_schedule' );
		echo '<table class="form-table"><tr><th><label for="bachs-schedule-currency">' . esc_html__( 'Balance currency', 'bachs-woocommerce' ) . '</label></th><td><select required id="bachs-schedule-currency" name="currency">';
		foreach ( $balance_items as $balance ) {
			$currency = strtoupper( self::value( $balance, 'currency' ) );
			if ( preg_match( '/^[A-Z0-9_]{3,10}$/', $currency ) ) {
				echo '<option value="' . esc_attr( $currency ) . '">' . esc_html( $currency ) . '</option>';
			}
		}
		echo '</select></td></tr><tr><th><label for="bachs-schedule-interval">' . esc_html__( 'Interval', 'bachs-woocommerce' ) . '</label></th><td><select required id="bachs-schedule-interval" name="interval">';
		foreach ( array( 'manual' => __( 'Manual (turn automatic payouts off)', 'bachs-woocommerce' ), 'instant' => __( 'Instant after settlement', 'bachs-woocommerce' ), 'daily' => __( 'Daily', 'bachs-woocommerce' ), 'weekly' => __( 'Weekly', 'bachs-woocommerce' ), 'monthly' => __( 'Monthly', 'bachs-woocommerce' ) ) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr><tr data-bachs-intervals="daily weekly monthly"><th><label for="bachs-schedule-hour">' . esc_html__( 'Run hour (UTC)', 'bachs-woocommerce' ) . '</label></th><td><input type="number" min="0" max="23" value="10" id="bachs-schedule-hour" name="anchor_hour_utc"></td></tr><tr data-bachs-intervals="weekly"><th>' . esc_html__( 'Weekly days', 'bachs-woocommerce' ) . '</th><td>';
		foreach ( array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ) as $day ) {
			echo '<label class="bachs-choice"><input type="checkbox" name="weekly_days[]" value="' . esc_attr( $day ) . '"> ' . esc_html( ucfirst( $day ) ) . '</label>';
		}
		echo '</td></tr><tr data-bachs-intervals="monthly"><th><label for="bachs-schedule-monthly-days">' . esc_html__( 'Monthly days', 'bachs-woocommerce' ) . '</label></th><td><input type="text" class="regular-text" id="bachs-schedule-monthly-days" name="monthly_days" value="1"><p class="description">' . esc_html__( 'Comma-separated dates from 1 to 31, for example 1,15. Dates beyond a short month run on its last day.', 'bachs-woocommerce' ) . '</p></td></tr><tr data-bachs-intervals="instant daily weekly monthly"><th><label for="bachs-schedule-minimum">' . esc_html__( 'Minimum amount', 'bachs-woocommerce' ) . '</label></th><td><input type="text" inputmode="decimal" pattern="[0-9]+(\\.[0-9]{1,6})?" id="bachs-schedule-minimum" name="minimum_amount"><p class="description">' . esc_html__( 'Optional floor in the balance currency. Below this eligible total, Bachs waits for a later run.', 'bachs-woocommerce' ) . '</p></td></tr></table>';
		echo '<p><label><input required type="checkbox" name="confirm_schedule" value="yes"> ' . esc_html__( 'I understand this changes the automatic payout schedule for the selected Bachs balance currency.', 'bachs-woocommerce' ) . '</label></p>';
		self::form_end( __( 'Save payout schedule', 'bachs-woocommerce' ), 'button button-primary' );
	}

	/** Show the merchant's stored virtual account and a create/retrieve control. */
	private static function render_virtual_account( $api ) {
		echo '<h2>' . esc_html__( 'NGN virtual account', 'bachs-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Bachs issues one fixed NGN account for the merchant account in the selected environment. It is shared by your Bachs customers; it is not a separate account for each WooCommerce customer.', 'bachs-woocommerce' ) . '</p>';
		try {
			$account = $api->retrieve_virtual_account( 'NGN' );
		} catch ( Bachs_Api_Exception $exception ) {
			if ( 404 !== $exception->get_http_status() ) {
				throw $exception;
			}
			$account = array();
		}
		if ( ! empty( $account['id'] ) ) {
			echo '<div class="bachs-table-wrap"><table class="widefat striped"><tbody>';
			foreach ( array( 'account_name' => __( 'Account name', 'bachs-woocommerce' ), 'account_number' => __( 'Account number', 'bachs-woocommerce' ), 'bank_name' => __( 'Bank', 'bachs-woocommerce' ), 'currency' => __( 'Currency', 'bachs-woocommerce' ), 'status' => __( 'Status', 'bachs-woocommerce' ) ) as $key => $label ) {
				echo '<tr><th>' . esc_html( $label ) . '</th><td>' . ( 'status' === $key ? self::badge( self::value( $account, $key ) ) : esc_html( self::value( $account, $key ) ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p>' . esc_html__( 'You do not have an NGN account number in this environment yet.', 'bachs-woocommerce' ) . '</p>';
		}
		if ( ! empty( $account['id'] ) ) {
			return;
		}

		self::form_start( 'virtual', 'create_virtual_account' );
		echo '<p><label><input required type="checkbox" name="confirm_virtual_account" value="yes"> ' . esc_html__( 'I understand this creates one permanent account number for my business for the selected environment.', 'bachs-woocommerce' ) . '</label></p>';
		self::form_end( __( 'Create NGN account', 'bachs-woocommerce' ) );
	}

	/** Render and update Bachs checkout payment-method settings. */
	private static function render_checkout_settings( $api ) {
		$settings = $api->get_checkout_settings();
		$methods = isset( $settings['enabled_payment_methods'] ) && is_array( $settings['enabled_payment_methods'] ) ? $settings['enabled_payment_methods'] : array();
		echo '<h2>' . esc_html__( 'Bachs checkout settings', 'bachs-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'These are merchant-level Bachs settings. Changes may affect other integrations that use the same Bachs account.', 'bachs-woocommerce' ) . '</p>';
		if ( empty( $methods ) ) {
			echo '<p>' . esc_html__( 'Bachs did not return payment-method settings for this API key.', 'bachs-woocommerce' ) . '</p>';
			return;
		}
		self::form_start( 'checkout', 'save_checkout_settings' );
		echo '<div class="bachs-table-wrap"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Payment method', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Enabled', 'bachs-woocommerce' ) . '</th><th>' . esc_html__( 'Currencies', 'bachs-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $methods as $method => $config ) {
			if ( ! is_array( $config ) || ! preg_match( '/^[A-Z0-9_]{1,64}$/', (string) $method ) ) {
				continue;
			}
			$enabled = isset( $config['enabled'] ) && true === $config['enabled'];
			echo '<tr><td><code>' . esc_html( $method ) . '</code></td><td><label><input type="checkbox" name="methods[' . esc_attr( $method ) . '][enabled]" value="yes" ' . checked( $enabled, true, false ) . '> ' . esc_html__( 'Enabled', 'bachs-woocommerce' ) . '</label></td><td>';
			if ( isset( $config['currencies'] ) && is_array( $config['currencies'] ) ) {
				foreach ( $config['currencies'] as $currency => $currency_enabled ) {
					if ( ! preg_match( '/^[A-Z0-9_]{1,64}$/', (string) $currency ) ) {
						continue;
					}
					echo '<label class="bachs-choice"><input type="checkbox" name="methods[' . esc_attr( $method ) . '][currencies][' . esc_attr( $currency ) . ']" value="yes" ' . checked( true === $currency_enabled, true, false ) . '> ' . esc_html( $currency ) . '</label>';
				}
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div><p><label for="bachs-fee-preference">' . esc_html__( 'Fee preference', 'bachs-woocommerce' ) . '</label> <select id="bachs-fee-preference" name="fee_preference">';
		$fee = isset( $settings['fee_preference'] ) ? sanitize_key( $settings['fee_preference'] ) : 'org_pays';
		foreach ( array( 'org_pays' => __( 'Organization pays', 'bachs-woocommerce' ), 'customer_pays' => __( 'Customer pays', 'bachs-woocommerce' ) ) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $fee, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		self::form_end( __( 'Save Bachs checkout settings', 'bachs-woocommerce' ), 'button button-primary' );
	}

	/** Render a tool to create a portal session for an existing Bachs customer ID. */
	private static function render_customer_portal() {
		$transient_key = self::portal_transient_key();
		$url = get_transient( $transient_key );
		if ( is_string( $url ) && '' !== $url ) {
			delete_transient( $transient_key );
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The customer portal session is ready. It expires soon and can be used by the customer to manage their Bachs billing details.', 'bachs-woocommerce' ) . ' <a target="_blank" rel="noopener noreferrer" href="' . esc_url( $url ) . '">' . esc_html__( 'Open portal session', 'bachs-woocommerce' ) . '</a></p></div>';
		}
		echo '<h2>' . esc_html__( 'Create a customer portal session', 'bachs-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Enter a Bachs customer ID from the Bachs dashboard. Portal URLs are short-lived; share them only with the matching customer.', 'bachs-woocommerce' ) . '</p>';
		self::form_start( 'portal', 'create_portal_session' );
		echo '<p><label for="bachs-customer-id">' . esc_html__( 'Bachs customer ID', 'bachs-woocommerce' ) . '</label> <input required class="regular-text" id="bachs-customer-id" name="customer_id" pattern="[A-Za-z0-9_-]{1,128}"></p>';
		self::form_end( __( 'Create portal session', 'bachs-woocommerce' ) );
	}

	/** Create a fixed-price or recurring product in the merchant's Bachs catalog. */
	private static function handle_create_product( $api ) {
		$name = self::post_text( 'name', 255 );
		$description = self::post_textarea( 'description', 5000 );
		$currency = strtoupper( self::post_text( 'currency', 3 ) );
		$amount = self::post_decimal( 'amount' );
		$reference = self::post_text( 'reference', 80 );
		if ( '' === $name || ! preg_match( '/^[A-Z]{3}$/', $currency ) || false === $amount || ! self::is_positive_decimal( $amount ) || ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $reference ) ) {
			throw new InvalidArgumentException( esc_html__( 'Invalid product values.', 'bachs-woocommerce' ) );
		}
		$state = get_option( self::STATE_OPTION, array() );
		$references = isset( $state['product_references'][ Bachs_Settings::environment() ] ) && is_array( $state['product_references'][ Bachs_Settings::environment() ] ) ? $state['product_references'][ Bachs_Settings::environment() ] : array();
		if ( isset( $references[ $reference ] ) ) {
			throw new InvalidArgumentException( esc_html__( 'Product reference already exists.', 'bachs-woocommerce' ) );
		}
		$payload = array(
			'name'  => $name,
			'price' => array( 'currency' => $currency, 'amount' => $amount ),
			'metadata' => array( 'woocommerce_reference' => $reference ),
		);
		if ( '' !== $description ) {
			$payload['description'] = $description;
		}
		$interval = self::post_text( 'interval', 16 );
		if ( '' !== $interval ) {
			if ( ! in_array( $interval, array( 'day', 'week', 'month', 'year' ), true ) ) {
				throw new InvalidArgumentException( esc_html__( 'Invalid billing interval.', 'bachs-woocommerce' ) );
			}
			$frequency = isset( $_POST['frequency'] ) ? absint( wp_unslash( $_POST['frequency'] ) ) : 0;
			if ( $frequency < 1 || $frequency > 12 ) {
				throw new InvalidArgumentException( esc_html__( 'Invalid billing frequency.', 'bachs-woocommerce' ) );
			}
			$payload['billing_cycle'] = array( 'interval' => $interval, 'frequency' => $frequency );
		}
		$key = self::stable_operation_key( 'product', $reference );
		$pending = get_transient( self::product_operation_transient_key() );
		if ( is_array( $pending ) && isset( $pending['environment'], $pending['payload'], $pending['reference'], $pending['idempotency_key'] ) && Bachs_Settings::environment() === $pending['environment'] ) {
			if ( $reference !== $pending['reference'] || $payload !== $pending['payload'] ) {
				throw new InvalidArgumentException( esc_html__( 'An uncertain product request is already saved. Retry it exactly before starting another product.', 'bachs-woocommerce' ) );
			}
			$key = $pending['idempotency_key'];
		} else {
			set_transient( self::product_operation_transient_key(), array( 'environment' => Bachs_Settings::environment(), 'reference' => $reference, 'payload' => $payload, 'idempotency_key' => $key ), DAY_IN_SECONDS );
		}
		$product = self::send_operation( static function () use ( $api, $payload, $key ) { return $api->create_product( $payload, $key ); }, self::product_operation_transient_key() );
		self::complete_product_operation( $product, $reference );
	}

	/**
	 * Send a write whose retry details are saved, and forget them once refused.
	 *
	 * Only an unknown outcome needs the saved request. Keeping it after a refusal
	 * would block the manager from sending a corrected one.
	 *
	 * @param callable $send API call.
	 * @param string   $transient Saved operation key.
	 * @return array
	 * @throws Bachs_Api_Exception When the API request fails.
	 */
	private static function send_operation( $send, $transient ) {
		try {
			return $send();
		} catch ( Bachs_Api_Exception $exception ) {
			if ( $exception->is_definitive_rejection() ) {
				delete_transient( $transient );
			}
			throw $exception;
		}
	}

	/** Retry an uncertain product write using the exact saved payload and key. */
	private static function handle_retry_product( $api ) {
		$operation = get_transient( self::product_operation_transient_key() );
		if ( ! is_array( $operation ) || ! isset( $operation['environment'], $operation['payload'], $operation['reference'], $operation['idempotency_key'] ) || Bachs_Settings::environment() !== $operation['environment'] ) {
			throw new InvalidArgumentException( esc_html__( 'No matching product operation is available to retry.', 'bachs-woocommerce' ) );
		}
		$product = self::send_operation( static function () use ( $api, $operation ) { return $api->create_product( $operation['payload'], $operation['idempotency_key'] ); }, self::product_operation_transient_key() );
		self::complete_product_operation( $product, $operation['reference'] );
	}

	/** Cancel a Bachs subscription with an explicit timing choice. */
	private static function handle_cancel_subscription( $api ) {
		if ( ! isset( $_POST['confirm_cancel'] ) || 'yes' !== wp_unslash( $_POST['confirm_cancel'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'Subscription cancellation was not confirmed.', 'bachs-woocommerce' ) );
		}
		$id = self::post_identifier( 'subscription_id' );
		$payload = array(
			'cancel_at_period_end' => isset( $_POST['cancel_at_period_end'] ) && 'yes' === wp_unslash( $_POST['cancel_at_period_end'] ),
		);
		$reason = self::post_text( 'reason', 255 );
		if ( '' !== $reason ) {
			$payload['reason'] = $reason;
		}
		$api->cancel_subscription( $id, $payload );
	}

	/** Save only the supported text evidence fields for an open dispute. */
	private static function handle_save_dispute_evidence( $api ) {
		$id = self::post_identifier( 'dispute_id' );
		$allowed = array( 'customer_name', 'customer_email_address', 'billing_address', 'product_description', 'service_date', 'access_activity_log', 'customer_communication_attachment_id', 'cancellation_policy_attachment_id', 'cancellation_policy_disclosure', 'refund_policy_attachment_id', 'refund_policy_disclosure', 'refund_refusal_explanation', 'uncategorized_attachment_id', 'notes' );
		$posted = isset( $_POST['evidence'] ) && is_array( $_POST['evidence'] ) ? wp_unslash( $_POST['evidence'] ) : array();
		$payload = array();
		foreach ( $allowed as $key ) {
			if ( ! isset( $posted[ $key ] ) || ! is_scalar( $posted[ $key ] ) ) {
				continue;
			}
			$value = sanitize_textarea_field( (string) $posted[ $key ] );
			if ( '' !== $value ) {
				$payload[ $key ] = substr( $value, 0, 5000 );
			}
		}
		if ( empty( $payload ) ) {
			throw new InvalidArgumentException( esc_html__( 'No evidence fields were supplied.', 'bachs-woocommerce' ) );
		}
		$api->update_dispute_evidence( $id, $payload );
	}

	/** Validate and forward one uploaded document without retaining it in WordPress. */
	private static function handle_upload_dispute_document( $api ) {
		$id = self::post_identifier( 'dispute_id' );
		$field = self::post_text( 'evidence_field', 64 );
		if ( ! array_key_exists( $field, self::attachment_fields() ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose what the document shows.', 'bachs-woocommerce' ) );
		}
		if ( ! isset( $_FILES['document'] ) || ! is_array( $_FILES['document'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'Missing dispute document.', 'bachs-woocommerce' ) );
		}
		$file = $_FILES['document'];
		if ( ! isset( $file['error'], $file['tmp_name'], $file['name'], $file['size'] ) || ! is_scalar( $file['error'] ) || ! is_string( $file['tmp_name'] ) || ! is_string( $file['name'] ) || ! is_numeric( $file['size'] ) || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'The dispute document upload failed.', 'bachs-woocommerce' ) );
		}
		$size = (int) $file['size'];
		$max_size = defined( 'MB_IN_BYTES' ) ? 10 * MB_IN_BYTES : 10485760;
		if ( $size < 1 || $size > $max_size || ! is_readable( $file['tmp_name'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'The dispute document is empty or too large.', 'bachs-woocommerce' ) );
		}
		$filename = sanitize_file_name( wp_basename( (string) $file['name'] ) );
		$mimes = array(
			'pdf'  => 'application/pdf',
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
		);
		$detected = wp_check_filetype_and_ext( $file['tmp_name'], $filename, $mimes );
		if ( empty( $detected['type'] ) || ! in_array( $detected['type'], array_values( $mimes ), true ) ) {
			throw new InvalidArgumentException( esc_html__( 'The dispute document type is not allowed.', 'bachs-woocommerce' ) );
		}
		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			$actual_mime = $finfo ? finfo_file( $finfo, $file['tmp_name'] ) : false;
			if ( $finfo ) {
				finfo_close( $finfo );
			}
			if ( ! is_string( $actual_mime ) || $actual_mime !== $detected['type'] ) {
				throw new InvalidArgumentException( esc_html__( 'The uploaded file content does not match its file type.', 'bachs-woocommerce' ) );
			}
		}
		$contents = file_get_contents( $file['tmp_name'] );
		if ( ! is_string( $contents ) || strlen( $contents ) !== $size ) {
			throw new InvalidArgumentException( esc_html__( 'The dispute document could not be read.', 'bachs-woocommerce' ) );
		}
		$uploaded = $api->upload_dispute_document( $filename, $detected['type'], $contents );
		if ( empty( $uploaded['document_id'] ) || ! is_scalar( $uploaded['document_id'] ) ) {
			throw new Bachs_Api_Exception( __( 'Bachs did not return a document identifier.', 'bachs-woocommerce' ), 0, 'invalid_response' );
		}
		$api->update_dispute_evidence( $id, array( $field => sanitize_text_field( (string) $uploaded['document_id'] ) ) );
	}

	/** Require a deliberate confirmation before final dispute submission. */
	private static function handle_submit_dispute( $api ) {
		if ( ! isset( $_POST['confirm_submit'] ) || 'yes' !== wp_unslash( $_POST['confirm_submit'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'Dispute submission was not confirmed.', 'bachs-woocommerce' ) );
		}
		$api->submit_dispute( self::post_identifier( 'dispute_id' ) );
	}

	/** Create a payout with a stable key derived from the merchant reference. */
	private static function handle_create_payout( $api ) {
		if ( ! isset( $_POST['confirm_payout'] ) || 'yes' !== wp_unslash( $_POST['confirm_payout'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'Payout was not confirmed.', 'bachs-woocommerce' ) );
		}
		$destination = self::post_identifier( 'destination' );
		$amount = self::post_decimal( 'amount' );
		$reference = self::post_text( 'reference', 100 );
		if ( false === $amount || ! self::is_positive_decimal( $amount ) || ! preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $reference ) ) {
			throw new InvalidArgumentException( esc_html__( 'Invalid payout values.', 'bachs-woocommerce' ) );
		}
		$payload = array( 'destination' => $destination, 'amount' => $amount, 'reference' => $reference );
		$key = self::stable_operation_key( 'payout', $reference );
		$pending = get_transient( self::payout_operation_transient_key() );
		if ( is_array( $pending ) && isset( $pending['environment'], $pending['payload'], $pending['idempotency_key'] ) && Bachs_Settings::environment() === $pending['environment'] ) {
			if ( $payload !== $pending['payload'] ) {
				throw new InvalidArgumentException( esc_html__( 'A payout with an uncertain outcome is already saved. Retry that exact operation first.', 'bachs-woocommerce' ) );
			}
			$key = $pending['idempotency_key'];
		} else {
			set_transient( self::payout_operation_transient_key(), array( 'environment' => Bachs_Settings::environment(), 'payload' => $payload, 'idempotency_key' => $key ), DAY_IN_SECONDS );
		}
		self::send_operation( static function () use ( $api, $payload, $key ) { return $api->create_payout( $payload, $key ); }, self::payout_operation_transient_key() );
		delete_transient( self::payout_operation_transient_key() );
	}

	/** Retry a payout only after a manager confirms checking the payout history. */
	private static function handle_retry_payout( $api ) {
		if ( ! isset( $_POST['confirm_payout'] ) || 'yes' !== wp_unslash( $_POST['confirm_payout'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'Payout retry was not confirmed.', 'bachs-woocommerce' ) );
		}
		$pending = get_transient( self::payout_operation_transient_key() );
		if ( ! is_array( $pending ) || ! isset( $pending['environment'], $pending['payload'], $pending['idempotency_key'] ) || Bachs_Settings::environment() !== $pending['environment'] ) {
			throw new InvalidArgumentException( esc_html__( 'No matching payout operation is available to retry.', 'bachs-woocommerce' ) );
		}
		self::send_operation( static function () use ( $api, $pending ) { return $api->create_payout( $pending['payload'], $pending['idempotency_key'] ); }, self::payout_operation_transient_key() );
		delete_transient( self::payout_operation_transient_key() );
	}

	/** Validate and update the schedule for exactly one Bachs balance currency. */
	private static function handle_save_payout_schedule( $api ) {
		if ( ! isset( $_POST['confirm_schedule'] ) || 'yes' !== wp_unslash( $_POST['confirm_schedule'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'Payout schedule change was not confirmed.', 'bachs-woocommerce' ) );
		}
		$currency = strtoupper( self::post_text( 'currency', 10 ) );
		if ( ! preg_match( '/^[A-Z0-9_]{3,10}$/', $currency ) ) {
			throw new InvalidArgumentException( esc_html__( 'Invalid balance currency.', 'bachs-woocommerce' ) );
		}
		$balances = $api->get_balances();
		$balance_items = self::items( $balances, array( 'balances', 'items' ) );
		$available = false;
		foreach ( $balance_items as $balance ) {
			if ( $currency === strtoupper( self::value( $balance, 'currency' ) ) ) {
				$available = true;
				break;
			}
		}
		if ( ! $available ) {
			throw new InvalidArgumentException( esc_html__( 'The selected currency is not in the merchant balance.', 'bachs-woocommerce' ) );
		}

		$interval = self::post_text( 'interval', 16 );
		if ( ! in_array( $interval, array( 'manual', 'instant', 'daily', 'weekly', 'monthly' ), true ) ) {
			throw new InvalidArgumentException( esc_html__( 'Invalid payout interval.', 'bachs-woocommerce' ) );
		}
		$schedule = array( 'interval' => $interval );
		if ( in_array( $interval, array( 'daily', 'weekly', 'monthly' ), true ) ) {
			$hour = isset( $_POST['anchor_hour_utc'] ) && is_scalar( $_POST['anchor_hour_utc'] ) ? (string) wp_unslash( $_POST['anchor_hour_utc'] ) : '';
			if ( ! preg_match( '/^(?:[0-9]|1[0-9]|2[0-3])$/', $hour ) ) {
				throw new InvalidArgumentException( esc_html__( 'Invalid payout schedule hour.', 'bachs-woocommerce' ) );
			}
			$schedule['anchor_hour_utc'] = (int) $hour;
		}
		if ( 'weekly' === $interval ) {
			$posted_days = isset( $_POST['weekly_days'] ) && is_array( $_POST['weekly_days'] ) ? wp_unslash( $_POST['weekly_days'] ) : array();
			$days = array();
			foreach ( $posted_days as $day ) {
				if ( is_scalar( $day ) ) {
					$days[] = sanitize_key( (string) $day );
				}
			}
			$days = array_values( array_unique( array_intersect( $days, array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ) ) ) );
			if ( empty( $days ) ) {
				throw new InvalidArgumentException( esc_html__( 'Select at least one weekly payout day.', 'bachs-woocommerce' ) );
			}
			$schedule['weekly_payout_days'] = $days;
		}
		if ( 'monthly' === $interval ) {
			$raw_days = self::post_text( 'monthly_days', 100 );
			$days = array_map( 'trim', explode( ',', $raw_days ) );
			if ( empty( $days ) ) {
				throw new InvalidArgumentException( esc_html__( 'Select at least one monthly payout day.', 'bachs-woocommerce' ) );
			}
			$monthly_days = array();
			foreach ( $days as $day ) {
				if ( ! preg_match( '/^(?:[1-9]|[12][0-9]|3[01])$/', $day ) ) {
					throw new InvalidArgumentException( esc_html__( 'Monthly payout days must be from 1 to 31.', 'bachs-woocommerce' ) );
				}
				$monthly_days[] = (int) $day;
			}
			$schedule['monthly_payout_days'] = array_values( array_unique( $monthly_days ) );
		}
		$minimum_text = self::post_text( 'minimum_amount', 32 );
		if ( '' !== $minimum_text && 'manual' !== $interval ) {
			$minimum = self::post_decimal( 'minimum_amount' );
			if ( false === $minimum || ! self::is_positive_decimal( $minimum ) ) {
				throw new InvalidArgumentException( esc_html__( 'The minimum payout amount must be a positive decimal.', 'bachs-woocommerce' ) );
			}
			$schedule['minimum_amount'] = $minimum;
		}

		// The API replaces a supplied currency and leaves every omitted one intact.
		$api->update_payout_schedule( array( 'schedule_by_currency' => array( $currency => $schedule ) ) );
	}

	/** Create or retrieve the NGN virtual account for the selected environment. */
	private static function handle_create_virtual_account( $api ) {
		if ( ! isset( $_POST['confirm_virtual_account'] ) || 'yes' !== wp_unslash( $_POST['confirm_virtual_account'] ) ) {
			throw new InvalidArgumentException( esc_html__( 'Virtual account action was not confirmed.', 'bachs-woocommerce' ) );
		}
		$key = 'bachs-wc-virtual-account-' . Bachs_Settings::environment() . '-ngn';
		$account = $api->create_virtual_account( array( 'currency' => 'NGN' ), $key );
		if ( empty( $account['id'] ) || ! is_scalar( $account['id'] ) ) {
			throw new Bachs_Api_Exception( __( 'Bachs did not return a virtual account identifier.', 'bachs-woocommerce' ), 0, 'invalid_response' );
		}
	}

	/** Merge administrator-selected booleans into current Bachs checkout settings. */
	private static function handle_save_checkout_settings( $api ) {
		$current = $api->get_checkout_settings();
		$methods = isset( $current['enabled_payment_methods'] ) && is_array( $current['enabled_payment_methods'] ) ? $current['enabled_payment_methods'] : array();
		$posted = isset( $_POST['methods'] ) && is_array( $_POST['methods'] ) ? wp_unslash( $_POST['methods'] ) : array();
		foreach ( $methods as $method => $config ) {
			if ( ! is_array( $config ) || ! preg_match( '/^[A-Z0-9_]{1,64}$/', (string) $method ) ) {
				continue; // The form does not show this method, so leave it unchanged.
			}
			if ( ! isset( $posted[ $method ] ) || ! is_array( $posted[ $method ] ) ) {
				$methods[ $method ]['enabled'] = false;
				if ( isset( $methods[ $method ]['currencies'] ) && is_array( $methods[ $method ]['currencies'] ) ) {
					foreach ( $methods[ $method ]['currencies'] as $currency => $unused ) {
						$methods[ $method ]['currencies'][ $currency ] = false;
					}
				}
				continue;
			}
			$methods[ $method ]['enabled'] = isset( $posted[ $method ]['enabled'] ) && 'yes' === $posted[ $method ]['enabled'];
			if ( isset( $config['currencies'] ) && is_array( $config['currencies'] ) ) {
				$submitted_currencies = isset( $posted[ $method ]['currencies'] ) && is_array( $posted[ $method ]['currencies'] ) ? $posted[ $method ]['currencies'] : array();
				foreach ( $config['currencies'] as $currency => $unused ) {
					$methods[ $method ]['currencies'][ $currency ] = isset( $submitted_currencies[ $currency ] ) && 'yes' === $submitted_currencies[ $currency ];
				}
			}
		}
		$fee = isset( $_POST['fee_preference'] ) ? sanitize_key( wp_unslash( $_POST['fee_preference'] ) ) : '';
		if ( ! in_array( $fee, array( 'org_pays', 'customer_pays' ), true ) ) {
			throw new InvalidArgumentException( esc_html__( 'Invalid fee preference.', 'bachs-woocommerce' ) );
		}
		$api->update_checkout_settings( array( 'enabled_payment_methods' => $methods, 'fee_preference' => $fee ) );
	}

	/** Create and briefly retain a portal URL for display to this administrator. */
	private static function handle_create_portal_session( $api ) {
		$id = self::post_identifier( 'customer_id' );
		$session = $api->create_customer_portal_session( $id );
		set_transient( self::portal_transient_key(), Bachs_Billing_Portal::portal_url( $session ), 3 * MINUTE_IN_SECONDS );
	}

	/** Display known admin-post notices without exposing provider response bodies. */
	private static function render_notice() {
		if ( ! isset( $_GET['bachs_tool_status'] ) ) {
			return;
		}
		$status = sanitize_key( wp_unslash( $_GET['bachs_tool_status'] ) );
		if ( 'success' === $status ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Done. Bachs accepted the change.', 'bachs-woocommerce' ) . '</p></div>';
			return;
		}
		$key     = 'bachs_wc_tool_error_' . get_current_user_id();
		$message = get_transient( $key );
		delete_transient( $key );
		if ( ! is_string( $message ) || '' === $message ) {
			$message = __( 'That did not work. Check the form and the WooCommerce log, then try again.', 'bachs-woocommerce' );
		}
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}

	/** Keep an error message for the next page view of this administrator. */
	private static function save_error( $message ) {
		set_transient( 'bachs_wc_tool_error_' . get_current_user_id(), $message, 2 * MINUTE_IN_SECONDS );
	}

	/** Explain an API failure in terms of what the store manager can do. */
	private static function explain( $exception ) {
		$status = $exception->get_http_status();
		if ( 401 === $status ) {
			$message = __( 'Bachs rejected the API key. Copy it again from the Developer Portal and check that it belongs to the selected environment.', 'bachs-woocommerce' );
		} elseif ( 403 === $status ) {
			$message = __( 'This API key does not have permission for this. Add the permission in the Bachs Developer Portal, then try again.', 'bachs-woocommerce' );
		} elseif ( 429 === $status ) {
			$message = __( 'Bachs is receiving too many requests. Wait a minute, then try again.', 'bachs-woocommerce' );
		} elseif ( 0 === $status || $status >= 500 ) {
			$message = $exception->getMessage();
		} else {
			$message = __( 'Bachs did not accept the request.', 'bachs-woocommerce' );
		}
		return trim( $message . ' ' . $exception->get_detail() );
	}

	/** Show why one section could not load. */
	private static function render_api_error( $exception ) {
		echo '<div class="notice notice-error inline"><p>' . esc_html( self::explain( $exception ) ) . '</p></div>';
	}

	/**
	 * Run one read so that a missing permission only hides its own section.
	 *
	 * @param callable $read API call.
	 * @return array|null Response, or null after showing the error.
	 */
	private static function read( $read ) {
		try {
			return $read();
		} catch ( Bachs_Api_Exception $exception ) {
			self::render_api_error( $exception );
			return null;
		}
	}

	/** Start a protected admin-post form. */
	private static function form_start( $tab, $action ) {
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bachs_admin_tool"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><input type="hidden" name="bachs_tool_action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( 'bachs_admin_tool_action' );
	}

	/** Finish a form with its submit button. */
	private static function form_end( $label, $class = 'button button-secondary' ) {
		echo '<p><button class="' . esc_attr( $class ) . '" type="submit">' . esc_html( $label ) . '</button></p></form>';
	}

	/** Close an inline form that already renders its submit button. */
	private static function form_close() {
		echo '</form>';
	}

	/** Return the first array page collection from a provider response. */
	private static function items( $response, $keys ) {
		if ( ! is_array( $response ) ) {
			return array();
		}
		foreach ( $keys as $key ) {
			if ( isset( $response[ $key ] ) && is_array( $response[ $key ] ) ) {
				return array_values( array_filter( $response[ $key ], 'is_array' ) );
			}
		}
		return array();
	}

	/** Safely read a scalar provider field as text. */
	private static function value( $array, $key ) {
		return isset( $array[ $key ] ) && is_scalar( $array[ $key ] ) ? (string) $array[ $key ] : '';
	}

	/** Format a product billing cadence. */
	private static function billing_label( $cycle ) {
		$frequency = isset( $cycle['frequency'] ) ? absint( $cycle['frequency'] ) : 1;
		$interval = isset( $cycle['interval'] ) && is_scalar( $cycle['interval'] ) ? sanitize_key( $cycle['interval'] ) : '';
		return sprintf(
			/* translators: 1: interval frequency, 2: billing interval. */
			__( 'Every %1$d %2$s', 'bachs-woocommerce' ),
			$frequency,
			$interval
		);
	}

	/** Render offset-based pagination for provider lists. */
	private static function render_offset_pagination( $tab, $offset, $limit, $total, $parameter = 'offset' ) {
		if ( $total <= $limit && 0 === $offset ) {
			return;
		}
		$base = add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => $tab ), admin_url( 'admin.php' ) );
		echo '<div class="tablenav"><div class="tablenav-pages">';
		if ( $offset > 0 ) {
			$previous = add_query_arg( $parameter, max( 0, $offset - $limit ), $base );
			echo '<a class="button" href="' . esc_url( $previous ) . '">' . esc_html__( 'Previous', 'bachs-woocommerce' ) . '</a> ';
		}
		if ( $offset + $limit < $total ) {
			$next = add_query_arg( $parameter, $offset + $limit, $base );
			echo '<a class="button" href="' . esc_url( $next ) . '">' . esc_html__( 'Next', 'bachs-woocommerce' ) . '</a>';
		}
		echo '</div></div>';
	}

	/** Render cursor-based pagination for the Bachs product catalog. */
	private static function render_cursor_pagination( $tab, $pagination ) {
		if ( ! is_array( $pagination ) ) {
			return;
		}
		$base = add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => $tab ), admin_url( 'admin.php' ) );
		echo '<div class="tablenav"><div class="tablenav-pages">';
		if ( isset( $pagination['prev_cursor'] ) && is_string( $pagination['prev_cursor'] ) && '' !== $pagination['prev_cursor'] ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'cursor', $pagination['prev_cursor'], $base ) ) . '">' . esc_html__( 'Previous', 'bachs-woocommerce' ) . '</a> ';
		}
		if ( isset( $pagination['next_cursor'] ) && is_string( $pagination['next_cursor'] ) && '' !== $pagination['next_cursor'] ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'cursor', $pagination['next_cursor'], $base ) ) . '">' . esc_html__( 'Next', 'bachs-woocommerce' ) . '</a>';
		}
		echo '</div></div>';
	}

	/** Read a bounded scalar text field from an admin-post request. */
	private static function post_text( $key, $max_length ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		$value = sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) );
		return strlen( $value ) <= $max_length ? $value : '';
	}

	/** Read and bound a multiline text field. */
	private static function post_textarea( $key, $max_length ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		$value = sanitize_textarea_field( wp_unslash( (string) $_POST[ $key ] ) );
		return strlen( $value ) <= $max_length ? $value : '';
	}

	/** Read a positive, bounded decimal string without floating-point coercion. */
	private static function post_decimal( $key ) {
		$value = self::post_text( $key, 32 );
		if ( ! preg_match( '/^\d+(?:\.\d{1,6})?$/', $value ) ) {
			return false;
		}
		return false === strpos( $value, '.' ) ? $value : rtrim( rtrim( $value, '0' ), '.' );
	}

	/** Check whether an amount is greater than zero. */
	private static function is_positive_decimal( $value ) {
		return is_string( $value ) && preg_match( '/[1-9]/', $value );
	}

	/** Read an opaque provider ID using a conservative character allow-list. */
	private static function post_identifier( $key ) {
		$value = self::post_text( $key, 128 );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Invalid provider ID.', 'bachs-woocommerce' ) );
		}
		return $value;
	}

	/** Build an API idempotency key from a stable, validated token. */
	private static function stable_operation_key( $prefix, $reference ) {
		return 'bachs-wc-' . $prefix . '-' . substr( hash( 'sha256', Bachs_Settings::environment() . ':' . $reference ), 0, 48 );
	}

	/** Redirect back to the selected tool with a safe result code. */
	private static function redirect( $tab, $status, $error_code = '', $extra = array() ) {
		$allowed = array( 'overview', 'products', 'subscriptions', 'disputes', 'payouts', 'virtual', 'checkout', 'portal' );
		if ( ! in_array( $tab, $allowed, true ) ) {
			$tab = 'overview';
		}
		$args = array( 'page' => self::PAGE_SLUG, 'tab' => $tab, 'bachs_tool_status' => $status );
		if ( 'disputes' === $tab && isset( $extra['dispute_id'] ) && preg_match( '/^[A-Za-z0-9_-]{1,128}$/', (string) $extra['dispute_id'] ) ) {
			$args['dispute_id'] = (string) $extra['dispute_id'];
		}
		if ( '' !== $error_code ) {
			$args['bachs_error_code'] = sanitize_key( $error_code );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Use a user-specific, short-lived transient for a customer portal URL. */
	private static function portal_transient_key() {
		return 'bachs_wc_portal_' . absint( get_current_user_id() );
	}

	/** Evidence fields that hold an uploaded document. */
	private static function attachment_fields() {
		return array(
			'customer_communication_attachment_id' => __( 'Customer communication', 'bachs-woocommerce' ),
			'cancellation_policy_attachment_id'    => __( 'Cancellation policy', 'bachs-woocommerce' ),
			'refund_policy_attachment_id'          => __( 'Refund policy', 'bachs-woocommerce' ),
			'uncategorized_attachment_id'          => __( 'Other supporting document', 'bachs-woocommerce' ),
		);
	}

	/** Use separate short-lived operation slots for the current admin and environment. */
	private static function product_operation_transient_key() {
		return 'bachs_wc_product_op_' . absint( get_current_user_id() ) . '_' . Bachs_Settings::environment();
	}

	/** Save the completed product reference locally and remove its retry payload. */
	private static function complete_product_operation( $product, $reference ) {
		$id = isset( $product['id'] ) && is_scalar( $product['id'] ) ? sanitize_text_field( (string) $product['id'] ) : '';
		if ( '' === $id ) {
			throw new Bachs_Api_Exception( __( 'Bachs did not return a product identifier.', 'bachs-woocommerce' ), 0, 'invalid_response' );
		}
		if ( '' !== $id ) {
			$state = get_option( self::STATE_OPTION, array() );
			if ( ! is_array( $state ) ) {
				$state = array();
			}
			if ( ! isset( $state['product_references'] ) || ! is_array( $state['product_references'] ) ) {
				$state['product_references'] = array();
			}
			if ( ! isset( $state['product_references'][ Bachs_Settings::environment() ] ) || ! is_array( $state['product_references'][ Bachs_Settings::environment() ] ) ) {
				$state['product_references'][ Bachs_Settings::environment() ] = array();
			}
			$state['product_references'][ Bachs_Settings::environment() ][ $reference ] = $id;
			update_option( self::STATE_OPTION, $state, false );
		}
		delete_transient( self::product_operation_transient_key() );
	}

	/** Use separate short-lived payout retry slots for the current admin and environment. */
	private static function payout_operation_transient_key() {
		return 'bachs_wc_payout_op_' . absint( get_current_user_id() ) . '_' . Bachs_Settings::environment();
	}

	/** Preserve dispute context when an evidence action redirects back. */
	private static function posted_dispute_return_args( $tab ) {
		if ( 'disputes' !== $tab || ! isset( $_POST['dispute_id'] ) ) {
			return array();
		}
		$id = sanitize_text_field( wp_unslash( $_POST['dispute_id'] ) );
		return preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $id ) ? array( 'dispute_id' => $id ) : array();
	}
}
