<?php
/**
 * Plugin Name:       Mothball Inactive Plugins
 * Plugin URI:        https://github.com/NeilWJames/mothball-inactive-plugins
 * Description:       Keeps inactive plugins out of the plugins folder by archiving them as zip files, and puts them back when they are needed. Archived plugins stay listed and can still be updated.
 * Version:           0.2.1
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Author:            Neil James
 * License:           GPLv3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       mothball-inactive-plugins
 *
 * @package           mothball-inactive-plugins
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/*
Copyright 2026 Neil James (neil@familyjames.com)

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, see <https://www.gnu.org/licenses/>.
*/

define( 'MOTHBALL_INACTIVE_PLUGINS_VERSION', '0.2.1' );
define( 'MOTHBALL_INACTIVE_PLUGINS_FILE', __FILE__ );

// Admin screens, admin-post actions and the WP-Cron update check only. Nothing runs on the front end.
if ( is_admin() || wp_doing_cron() ) {
	require_once __DIR__ . '/includes/class-mothball-inactive-plugins-store.php';
	require_once __DIR__ . '/includes/class-mothball-inactive-plugins-updates.php';
	require_once __DIR__ . '/includes/class-mothball-inactive-plugins-log.php';
	require_once __DIR__ . '/includes/class-mothball-inactive-plugins-health.php';
	require_once __DIR__ . '/includes/class-mothball-inactive-plugins.php';

	global $mothball_inactive_plugins;
	$mothball_inactive_plugins = new Mothball_Inactive_Plugins();
}
