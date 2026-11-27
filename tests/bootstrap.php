<?php
/**
 * Bootstrap the PHPUnit test environment.
 *
 * @package mothball-inactive-plugins
 */

$mothball_inactive_plugins_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $mothball_inactive_plugins_tests_dir ) {
	$mothball_inactive_plugins_tests_dir = '/tmp/wordpress-tests-lib';
}

require_once $mothball_inactive_plugins_tests_dir . '/includes/functions.php';

/**
 * Load Mothball Inactive Plugins. Its classes normally load only in the admin, so load them here as well.
 *
 * @return void
 */
function mothball_inactive_plugins_tests_load_plugin() {
	require dirname( __DIR__ ) . '/mothball-inactive-plugins.php';
	require_once dirname( __DIR__ ) . '/includes/class-mothball-inactive-plugins-store.php';
	require_once dirname( __DIR__ ) . '/includes/class-mothball-inactive-plugins-updates.php';
	require_once dirname( __DIR__ ) . '/includes/class-mothball-inactive-plugins-log.php';
	require_once dirname( __DIR__ ) . '/includes/class-mothball-inactive-plugins-health.php';
	require_once dirname( __DIR__ ) . '/includes/class-mothball-inactive-plugins.php';
}
tests_add_filter( 'muplugins_loaded', 'mothball_inactive_plugins_tests_load_plugin' );

require $mothball_inactive_plugins_tests_dir . '/includes/bootstrap.php';

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

// Shared fixtures and base class (need the WP test classes loaded above).
require_once __DIR__ . '/class-mothball-inactive-plugins-redirect-exception.php';
require_once __DIR__ . '/trait-mothball-inactive-plugins-fixtures.php';
require_once __DIR__ . '/class-mothball-inactive-plugins-testcase.php';
