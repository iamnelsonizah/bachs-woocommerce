<?php
/** Choose the order storage engine before WordPress loads. Used by tests/run.sh. */
WP_CLI::add_wp_hook( 'pre_option_woocommerce_custom_orders_table_enabled', static function () {
	return 'legacy' === getenv( 'BACHS_TEST_STORAGE' ) ? 'no' : 'yes';
} );
