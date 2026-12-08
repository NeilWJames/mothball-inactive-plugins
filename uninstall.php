<?php
/**
 * Mothball Inactive Plugins uninstall: remove its cached data and its log, unless plugins are archived.
 *
 * Deleting Mothball Inactive Plugins is never refused. Archived plugins stay as zips in the
 * archive folder; while there are any, all its data is kept too, so reinstalling it lists them
 * again. Its row on the Plugins screen says so while it is active. The archive folder and the
 * folder name option are always kept. See Mothball_Inactive_Plugins_Store::uninstall().
 *
 * @package mothball-inactive-plugins
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-mothball-inactive-plugins-store.php';

( new Mothball_Inactive_Plugins_Store() )->uninstall();
