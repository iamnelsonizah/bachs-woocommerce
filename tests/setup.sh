#!/usr/bin/env bash
# Make a throwaway WordPress site for the tests.
# Usage: tests/setup.sh /path/to/new-site
#
# Needs PHP, WP-CLI, git, and a MySQL or MariaDB server. Settings, with defaults:
#   DB_NAME=bachs_tests DB_USER=root DB_PASSWORD= DB_HOST=127.0.0.1
#   WP_VERSION=latest WC_VERSION= (empty for the newest)
#   WCS_PATH= (a local copy of the subscriptions engine, cloned when empty)
set -euo pipefail
site="${1:?Give the path of the site to create}"
plugin="$(cd "$(dirname "$0")/.." && pwd)"
if [ -e "$site" ]; then
	echo "$site already exists. Choose a new path." >&2
	exit 1
fi

mkdir -p "$site"
site="$(cd "$site" && pwd)"
run() { php -d memory_limit=1G "$(command -v wp)" --path="$site" "$@"; }

run core download --version="${WP_VERSION:-latest}" --skip-content
run config create --dbname="${DB_NAME:-bachs_tests}" --dbuser="${DB_USER:-root}" --dbpass="${DB_PASSWORD:-}" --dbhost="${DB_HOST:-127.0.0.1}" --skip-check
run config set BACHS_WC_TEST_SITE true --raw
run config set DISABLE_WP_CRON true --raw
# This stops when the database exists, so a real one is never reused.
run db create
run core install --url=http://localhost --title=Tests --admin_user=admin --admin_password="$(openssl rand -hex 16)" --admin_email=admin@example.test --skip-email

if [ -n "${WC_VERSION:-}" ]; then
	run plugin install woocommerce --version="$WC_VERSION" --activate
else
	run plugin install woocommerce --activate
fi

# The free engine inside WooCommerce Subscriptions. The paid plugin adds the schedule.
engine="${WCS_PATH:-}"
if [ -z "$engine" ]; then
	engine="$site/wp-content/plugins/subscriptions-engine"
	git clone --quiet --depth 1 https://github.com/Automattic/woocommerce-subscriptions-core.git "$engine"
fi
mkdir -p "$site/wp-content/mu-plugins"
cat >"$site/wp-content/mu-plugins/subscriptions-engine.php" <<PHP
<?php
add_action( 'plugins_loaded', static function () {
	if ( class_exists( 'WooCommerce' ) ) {
		require_once '$engine/includes/class-wc-subscriptions-core-plugin.php';
		new WC_Subscriptions_Core_Plugin();
	}
}, 5 );
PHP

ln -s "$plugin" "$site/wp-content/plugins/bachs-woocommerce"
# WooCommerce opens its setup wizard once, which would end the next command early.
run eval 'delete_transient( "_wc_activation_redirect" );'
run plugin activate bachs-woocommerce
run plugin is-active bachs-woocommerce || { echo 'The plugin could not be activated.' >&2; exit 1; }
# A new site has only one kind of order table, and the tests use both.
run eval 'wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();'
echo "Ready. Run: tests/run.sh $site"
