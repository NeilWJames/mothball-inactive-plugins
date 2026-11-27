<?php
/**
 * Mothball Inactive Plugins: the activity log (archive, unarchive, update, zips added or removed by hand).
 *
 * @package mothball-inactive-plugins
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Activity log, kept in one option (newest first, at most LIMIT entries).
 *
 * Each entry: 'time', 'user' (ID, 0 for none), 'action' (archive, unarchive, update, found, missing),
 * 'plugin' (basename), 'name', 'version', 'from' (previous version, for an update), 'result' (ok or
 * error) and 'message'.
 */
class Mothball_Inactive_Plugins_Log {

	/**
	 * Option holding the log.
	 */
	const OPTION = 'mothball_inactive_plugins_log';

	/**
	 * Most entries kept.
	 */
	const LIMIT = 500;

	/**
	 * Entries shown per page on the log screen.
	 */
	const PER_PAGE = 50;

	/**
	 * Entries kept when the log is cleared with "Keep the latest entries".
	 */
	const KEEP = 100;

	/**
	 * Add hooks: entries for zips added to or removed from the archive folder by hand.
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( 'mothball_inactive_plugins_found', array( $this, 'log_found' ), 10, 2 );
		add_action( 'mothball_inactive_plugins_missing', array( $this, 'log_missing' ), 10, 2 );
	}

	/**
	 * Add an entry.
	 *
	 * @param string $action  archive, unarchive, update, found or missing.
	 * @param string $plugin  Plugin basename.
	 * @param string $name    Plugin name.
	 * @param string $version Plugin version (after the action).
	 * @param string $result  ok or error.
	 * @param string $message Error message, or ''.
	 * @param string $from    Previous version, for an update.
	 * @return void
	 */
	public function add( $action, $plugin, $name, $version, $result = 'ok', $message = '', $from = '' ) {
		$entries = $this->get_entries();
		array_unshift(
			$entries,
			array(
				'time'    => time(),
				'user'    => get_current_user_id(),
				'action'  => $action,
				'plugin'  => $plugin,
				'name'    => $name,
				'version' => $version,
				'from'    => $from,
				'result'  => 'error' === $result ? 'error' : 'ok',
				'message' => $message,
			)
		);
		$this->save( array_slice( $entries, 0, self::LIMIT ) );
	}

	/**
	 * Log a zip that appeared in the archive folder without being archived here.
	 *
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $entry       Cache entry.
	 * @return void
	 */
	public function log_found( $plugin_file, $entry ) {
		$this->add( 'found', $plugin_file, self::entry_field( $entry, 'Name' ), self::entry_field( $entry, 'Version' ) );
	}

	/**
	 * Log a zip that disappeared from the archive folder without being unarchived here.
	 *
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $entry       Cache entry it had.
	 * @return void
	 */
	public function log_missing( $plugin_file, $entry ) {
		$this->add( 'missing', $plugin_file, self::entry_field( $entry, 'Name' ), self::entry_field( $entry, 'Version' ) );
	}

	/**
	 * A header field of a cache entry.
	 *
	 * @param array<string, mixed> $entry Cache entry.
	 * @param string               $field Header field.
	 * @return string
	 */
	private static function entry_field( $entry, $field ) {
		$data = isset( $entry['data'] ) && is_array( $entry['data'] ) ? $entry['data'] : array();
		return isset( $data[ $field ] ) && is_string( $data[ $field ] ) ? $data[ $field ] : '';
	}

	/**
	 * All entries, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_entries() {
		$entries = get_site_option( self::OPTION, array() );
		return is_array( $entries ) ? array_values( array_filter( $entries, 'is_array' ) ) : array();
	}

	/**
	 * Empty the log.
	 *
	 * @return void
	 */
	public function clear() {
		delete_site_option( self::OPTION );
		delete_option( self::OPTION );
	}

	/**
	 * Keep only the newest entries.
	 *
	 * @param int $count Entries to keep.
	 * @return void
	 */
	public function keep_latest( $count ) {
		$entries = $this->get_entries();
		if ( count( $entries ) > $count ) {
			$this->save( array_slice( $entries, 0, max( 0, $count ) ) );
		}
	}

	/**
	 * Save the entries (not autoloaded on a single site).
	 *
	 * @param array<int, array<string, mixed>> $entries Entries.
	 * @return void
	 */
	private function save( $entries ) {
		if ( is_multisite() ) {
			update_site_option( self::OPTION, $entries );
		} else {
			update_option( self::OPTION, $entries, false );
		}
	}

	/**
	 * Label of an action.
	 *
	 * @param string $action Action key.
	 * @return string
	 */
	public static function action_label( $action ) {
		$labels = array(
			'archive'   => __( 'Archived', 'mothball-inactive-plugins' ),
			'unarchive' => __( 'Unarchived', 'mothball-inactive-plugins' ),
			'update'    => __( 'Updated', 'mothball-inactive-plugins' ),
			'found'     => __( 'Zip added to the archive folder by hand', 'mothball-inactive-plugins' ),
			'missing'   => __( 'Zip removed from the archive folder by hand', 'mothball-inactive-plugins' ),
		);
		return $labels[ $action ] ?? $action;
	}

	/**
	 * Name of the user who made an entry.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function user_name( $user_id ) {
		if ( ! $user_id ) {
			return __( 'WordPress', 'mothball-inactive-plugins' );
		}
		$user = get_userdata( $user_id );
		/* translators: %d: User ID. */
		return $user ? $user->display_name : sprintf( __( 'Deleted user (ID %d)', 'mothball-inactive-plugins' ), $user_id );
	}

	/**
	 * Version column text: "1.2" or "1.1 → 1.2" for an update.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return string
	 */
	public static function version_text( $entry ) {
		$version = isset( $entry['version'] ) && is_string( $entry['version'] ) ? $entry['version'] : '';
		$from    = isset( $entry['from'] ) && is_string( $entry['from'] ) ? $entry['from'] : '';
		return '' !== $from ? $from . ' → ' . $version : $version;
	}

	/**
	 * Version column HTML: as version_text(), but the arrow is hidden from screen readers,
	 * which read "1.1 to 1.2" instead.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return string Escaped HTML.
	 */
	public static function version_html( $entry ) {
		$version = isset( $entry['version'] ) && is_string( $entry['version'] ) ? $entry['version'] : '';
		$from    = isset( $entry['from'] ) && is_string( $entry['from'] ) ? $entry['from'] : '';
		if ( '' === $from ) {
			return esc_html( $version );
		}
		return esc_html( $from )
			. ' <span aria-hidden="true">→</span><span class="screen-reader-text">'
			/* translators: Read between two version numbers by screen readers, as in "1.1 to 1.2". */
			. esc_html_x( 'to', 'version change', 'mothball-inactive-plugins' )
			. '</span> ' . esc_html( $version );
	}

	/**
	 * The log as CSV (UTF-8, header row first, newest entry first).
	 *
	 * Cells that a spreadsheet would read as a formula are prefixed with an apostrophe.
	 *
	 * @return string
	 */
	public function csv() {
		$rows = array(
			array(
				__( 'Date (UTC)', 'mothball-inactive-plugins' ),
				__( 'User', 'mothball-inactive-plugins' ),
				__( 'Action', 'mothball-inactive-plugins' ),
				__( 'Plugin', 'mothball-inactive-plugins' ),
				__( 'Plugin file', 'mothball-inactive-plugins' ),
				__( 'Version', 'mothball-inactive-plugins' ),
				__( 'Result', 'mothball-inactive-plugins' ),
				__( 'Message', 'mothball-inactive-plugins' ),
			),
		);
		foreach ( $this->get_entries() as $entry ) {
			$rows[] = array(
				gmdate( 'Y-m-d H:i:s', (int) ( $entry['time'] ?? 0 ) ),
				self::user_name( (int) ( $entry['user'] ?? 0 ) ),
				self::action_label( (string) ( $entry['action'] ?? '' ) ),
				(string) ( $entry['name'] ?? '' ),
				(string) ( $entry['plugin'] ?? '' ),
				self::version_text( $entry ),
				'error' === ( $entry['result'] ?? '' ) ? __( 'Failed', 'mothball-inactive-plugins' ) : __( 'Done', 'mothball-inactive-plugins' ),
				(string) ( $entry['message'] ?? '' ),
			);
		}

		$csv = '';
		foreach ( $rows as $row ) {
			$csv .= implode( ',', array_map( array( __CLASS__, 'csv_cell' ), $row ) ) . "\r\n";
		}
		return $csv;
	}

	/**
	 * One CSV cell, quoted, with formula-like values neutralised.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	private static function csv_cell( $value ) {
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}
		return '"' . str_replace( '"', '""', $value ) . '"';
	}
}
