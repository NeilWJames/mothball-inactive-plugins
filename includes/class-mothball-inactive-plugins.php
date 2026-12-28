<?php
/**
 * Mothball Inactive Plugins: Plugins screen integration and admin actions.
 *
 * @package mothball-inactive-plugins
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Main class: shows archived plugins on the Plugins screen and handles Archive, Unarchive and Update.
 */
class Mothball_Inactive_Plugins {

	/**
	 * List-table status (view) for archived plugins.
	 */
	const STATUS = 'archived';

	/**
	 * Page slug of the log screen (under Plugins).
	 */
	const LOG_PAGE = 'mothball-inactive-plugins-log';

	/**
	 * The archive.
	 *
	 * @var Mothball_Inactive_Plugins_Store
	 */
	public $store;

	/**
	 * Updates for archived plugins.
	 *
	 * @var Mothball_Inactive_Plugins_Updates
	 */
	public $updates;

	/**
	 * Activity log.
	 *
	 * @var Mothball_Inactive_Plugins_Log
	 */
	public $log;

	/**
	 * Site Health test.
	 *
	 * @var Mothball_Inactive_Plugins_Health
	 */
	public $health;

	/**
	 * Set up and hook in.
	 */
	public function __construct() {
		$this->store   = new Mothball_Inactive_Plugins_Store();
		$this->updates = new Mothball_Inactive_Plugins_Updates( $this->store );
		$this->log     = new Mothball_Inactive_Plugins_Log();
		$this->health  = new Mothball_Inactive_Plugins_Health( $this->store, $this->updates );
		// Zips added or removed by hand can be noticed by the scheduled update check too.
		$this->log->hooks();

		if ( ! is_admin() ) {
			return;
		}

		$this->health->hooks();
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'network_admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_post_mothball_inactive_plugins_log_csv', array( $this, 'handle_log_csv' ) );
		add_action( 'admin_post_mothball_inactive_plugins_log_clear', array( $this, 'handle_log_clear' ) );

		add_action( 'admin_post_mothball_inactive_plugins_archive', array( $this, 'handle_archive' ) );
		add_action( 'admin_post_mothball_inactive_plugins_unarchive', array( $this, 'handle_unarchive' ) );
		add_action( 'admin_post_mothball_inactive_plugins_update', array( $this, 'handle_update' ) );

		add_action( 'load-plugins.php', array( $this, 'load_plugins_screen' ) );
		add_filter( 'plugins_list', array( $this, 'plugins_list' ) );
		add_filter( 'views_plugins', array( $this, 'views' ) );
		add_filter( 'views_plugins-network', array( $this, 'views' ) );
		add_filter( 'plugin_action_links', array( $this, 'action_links' ), 20, 4 );
		add_filter( 'network_admin_plugin_action_links', array( $this, 'action_links' ), 20, 4 );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 4 );
		add_filter( 'plugin_auto_update_setting_html', array( $this, 'auto_update_html' ), 10, 2 );
		add_action( 'after_plugin_row', array( $this, 'update_row' ), 10, 3 );
		add_action( 'after_plugin_row', array( $this, 'closed_row' ), 10, 3 );
		add_filter( 'bulk_actions-plugins', array( $this, 'bulk_actions' ) );
		add_filter( 'bulk_actions-plugins-network', array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-plugins', array( $this, 'handle_bulk' ), 10, 3 );
		add_filter( 'handle_bulk_actions-plugins-network', array( $this, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'network_admin_notices', array( $this, 'notices' ) );
		add_action( 'core_upgrade_preamble', array( $this, 'updates_screen_section' ) );
	}

	/**
	 * Whether archived plugins are shown and managed on this screen.
	 *
	 * Plugins are network-wide, so on multisite only in Network Admin.
	 *
	 * @return bool
	 */
	public function is_managed_here() {
		return ! is_multisite() || is_network_admin();
	}

	/**
	 * Whether a plugin is archived and not also in the plugins folder.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return bool
	 */
	public function is_archived_only( $plugin_file ) {
		return $this->store->is_archived( $plugin_file ) && ! file_exists( Mothball_Inactive_Plugins_Store::plugins_dir() . '/' . $plugin_file );
	}

	/**
	 * Whether a list-table row is an archived plugin.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @param string $context     List-table status.
	 * @return bool
	 */
	private function is_archived_row( $plugin_file, $context ) {
		return $this->is_managed_here() && ( ( self::STATUS === $context && $this->store->is_archived( $plugin_file ) ) || $this->is_archived_only( $plugin_file ) );
	}

	/**
	 * Plugins screen loading: read the archive and keep archived plugins out of core's bulk actions.
	 *
	 * Archived rows have checkboxes like any other row. Core's own bulk actions
	 * (activate, delete, ...) must never be applied to them, so they are taken out
	 * of the selection; only this plugin's bulk actions use them.
	 *
	 * @return void
	 */
	public function load_plugins_screen() {
		$this->store->sync();

		if ( ! isset( $_POST['checked'], $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'bulk-plugins' ) ) {
			return;
		}
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		if ( '-1' === $action || '' === $action ) {
			$action = isset( $_POST['action2'] ) ? sanitize_key( wp_unslash( $_POST['action2'] ) ) : '';
		}
		if ( str_starts_with( $action, 'mothball-inactive-plugins-' ) ) {
			return;
		}
		$checked = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['checked'] ) );
		$kept    = array_values( array_filter( $checked, fn( $file ) => ! $this->is_archived_only( $file ) ) );
		if ( count( $kept ) !== count( $checked ) ) {
			$_POST['checked']    = $kept;
			$_REQUEST['checked'] = $kept;
		}
	}

	/**
	 * Add archived plugins to the list table: their own view, and All (and Search).
	 *
	 * @param array<string, array<string, array<string, mixed>>> $plugins Plugin data by status.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function plugins_list( $plugins ) {
		global $s, $status;

		if ( ! $this->is_managed_here() ) {
			return $plugins;
		}
		$archived = $this->store->get_plugins();
		if ( ! $archived ) {
			return $plugins;
		}

		// Before WP 7.0 the list table only accepts its own statuses and falls back to 'all'.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a view selector, as core reads it.
		if ( 'all' === $status && isset( $_REQUEST['plugin_status'] ) && self::STATUS === sanitize_key( wp_unslash( $_REQUEST['plugin_status'] ) ) ) {
			$status = self::STATUS; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the list table's own status global.
		}

		$search = isset( $s ) && is_string( $s ) ? urldecode( $s ) : '';
		$closed = $this->updates->get_closed();
		foreach ( $archived as $file => $entry ) {
			$data                              = $entry['data'];
			$data['mothball_inactive_plugins'] = true;
			// Core joins a row to the notice row under it when 'update' is set.
			if ( $this->updates->get_update( $file ) || isset( $closed[ $file ] ) ) {
				$data['update'] = true;
			}
			$plugins[ self::STATUS ][ $file ] = $data;
			if ( ! isset( $plugins['all'][ $file ] ) ) {
				$plugins['all'][ $file ] = $data;
			}
			if ( '' !== $search && isset( $plugins['search'] ) && ! isset( $plugins['search'][ $file ] ) && $this->matches( $data, $search ) ) {
				$plugins['search'][ $file ] = $data;
			}
		}
		return $plugins;
	}

	/**
	 * Whether plugin data matches a search, as core's list table does.
	 *
	 * @param array<string, mixed> $data   Plugin data.
	 * @param string               $search Search text.
	 * @return bool
	 */
	private function matches( $data, $search ) {
		foreach ( $data as $value ) {
			if ( is_string( $value ) && false !== stripos( wp_strip_all_tags( $value ), $search ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Give the Archived view its label (core only has labels for its own views before WP 7.0).
	 *
	 * @param string[] $views View links keyed by status.
	 * @return string[]
	 */
	public function views( $views ) {
		global $totals, $status;

		if ( ! isset( $views[ self::STATUS ] ) ) {
			return $views;
		}
		$count                 = (int) ( $totals[ self::STATUS ] ?? count( $this->store->get_plugins() ) );
		$current               = ( self::STATUS === $status );
		$views[ self::STATUS ] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( add_query_arg( 'plugin_status', self::STATUS, self_admin_url( 'plugins.php' ) ) ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html_x( 'Archived', 'plugins view', 'mothball-inactive-plugins' ),
			esc_html( number_format_i18n( $count ) )
		);
		return $views;
	}

	/**
	 * Row actions: Unarchive only for archived plugins; Archive added for inactive ones
	 * (or a plain Non-archivable label when the plugin's folder holds another plugin, another plugin requires it
	 * or it is closed on WordPress.org).
	 *
	 * @param string[]             $actions     Action links.
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $plugin_data Plugin data.
	 * @param string               $context List-table status.
	 * @return string[]
	 */
	public function action_links( $actions, $plugin_file, $plugin_data, $context ) {
		if ( ! $this->is_managed_here() ) {
			return $actions;
		}

		if ( $this->is_archived_row( $plugin_file, $context ) ) {
			$actions = array();
			if ( current_user_can( 'install_plugins' ) && ! is_wp_error( $this->store->can_write() ) ) {
				$actions['mothball-inactive-plugins-unarchive'] = sprintf(
					'<a href="%1$s" aria-label="%2$s">%3$s</a>',
					esc_url( $this->action_url( 'unarchive', $plugin_file ) ),
					/* translators: %s: Plugin name. */
					esc_attr( sprintf( _x( 'Unarchive %s', 'plugin', 'mothball-inactive-plugins' ), $plugin_data['Name'] ) ),
					esc_html__( 'Unarchive', 'mothball-inactive-plugins' )
				);
			}
			return $actions;
		}

		$check = $this->archive_check( $plugin_file, $context );
		if ( true === $check ) {
			$actions['mothball-inactive-plugins-archive'] = sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( $this->action_url( 'archive', $plugin_file ) ),
				/* translators: %s: Plugin name. */
				esc_attr( sprintf( _x( 'Archive %s', 'plugin', 'mothball-inactive-plugins' ), $plugin_data['Name'] ) ),
				esc_html__( 'Archive', 'mothball-inactive-plugins' )
			);
		} elseif ( $this->is_non_archivable( $check ) ) {
			// Its folder holds another plugin, another plugin requires it, or it is closed: say so, as plain text rather than a link.
			// The reason is shown in the row's details line (see row_meta()), where everyone can read it.
			$actions['mothball-inactive-plugins-non-archivable'] = '<span class="mothball-inactive-plugins-non-archivable">' . esc_html__( 'Non-archivable', 'mothball-inactive-plugins' ) . '</span>';
		}
		return $actions;
	}

	/**
	 * Whether an archive_check() result marks the plugin Non-archivable: its folder holds
	 * another plugin, another installed plugin requires it, or it is closed on WordPress.org. Deactivating it would not help,
	 * so the row says so rather than offering nothing.
	 *
	 * @param bool|WP_Error $check archive_check() result.
	 * @phpstan-assert-if-true WP_Error $check
	 * @return bool
	 */
	private function is_non_archivable( $check ) {
		return is_wp_error( $check ) && in_array( $check->get_error_code(), array( 'mothball_inactive_plugins_shared', 'mothball_inactive_plugins_required', 'mothball_inactive_plugins_closed' ), true );
	}

	/**
	 * Whether a plugin row can offer Archive.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @param string $context     List-table status.
	 * @return bool|WP_Error True: offer Archive. False: not for this user, row or site. WP_Error: why the plugin itself can't be archived.
	 */
	private function archive_check( $plugin_file, $context ) {
		if ( in_array( $context, array( 'mustuse', 'dropins' ), true ) || ! current_user_can( 'install_plugins' ) || ! current_user_can( 'delete_plugins' ) ) {
			return false;
		}
		if ( is_wp_error( $this->store->can_write() ) ) {
			return false;
		}
		$check = $this->store->check_archivable( $plugin_file );
		return true === $check ? $this->check_not_closed( $plugin_file ) : $check;
	}

	/**
	 * Whether a plugin may be archived as far as WordPress.org is concerned: not if it is closed there.
	 *
	 * The archive is for plugins worth keeping, which a closed one, without updates, seldom is.
	 * A closed plugin of another name may be an unrelated one, so it doesn't count.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return true|WP_Error
	 */
	private function check_not_closed( $plugin_file ) {
		if ( empty( $this->updates->get_closed_installed()[ $plugin_file ]['same'] ) ) {
			return true;
		}
		return new WP_Error( 'mothball_inactive_plugins_closed', __( 'It is closed on WordPress.org, so it is not archived.', 'mothball-inactive-plugins' ) );
	}

	/**
	 * Archive a plugin for the user, unless it is closed on WordPress.org.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return true|WP_Error
	 */
	private function archive_plugin( $plugin_file ) {
		$check = $this->check_not_closed( $plugin_file );
		return is_wp_error( $check ) ? $check : $this->store->archive( $plugin_file );
	}

	/**
	 * Mark archived rows (in the All and Search views they sit among installed plugins).
	 *
	 * @param string[]             $meta        Row meta.
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $plugin_data Plugin data.
	 * @param string               $status List-table status.
	 * @return string[]
	 */
	public function row_meta( $meta, $plugin_file, $plugin_data, $status ) {
		if ( $this->is_archived_row( $plugin_file, (string) $status ) ) {
			$archived = $this->store->archived_time( $plugin_file );
			if ( $archived ) {
				array_unshift(
					$meta,
					esc_html(
						sprintf(
							/* translators: 1: Date, 2: Time since then, such as "3 months". */
							__( 'Archived on %1$s (%2$s ago)', 'mothball-inactive-plugins' ),
							wp_date( (string) get_option( 'date_format' ), $archived ),
							human_time_diff( $archived )
						)
					)
				);
			}
			array_unshift( $meta, '<strong>' . esc_html_x( 'Archived', 'plugin state', 'mothball-inactive-plugins' ) . '</strong>' );
			return $meta;
		}

		// Mothball Inactive Plugins' own row: while plugins are archived, say what deactivating or deleting it means for them.
		if ( plugin_basename( MOTHBALL_INACTIVE_PLUGINS_FILE ) === $plugin_file && $this->is_managed_here() ) {
			$count = count( $this->store->get_plugins() );
			if ( $count ) {
				$meta[] = '<span class="mothball-inactive-plugins-own-note">' . esc_html(
					sprintf(
						/* translators: %s: Number of archived plugins. */
						_n(
							'%s plugin is archived. If Mothball Inactive Plugins is deactivated or deleted, it is no longer listed but stays as a zip file in the archive folder in wp-content; reactivating or reinstalling Mothball Inactive Plugins lists it again. Unarchive it first if you want it back in the plugins folder.',
							'%s plugins are archived. If Mothball Inactive Plugins is deactivated or deleted, they are no longer listed but stay as zip files in the archive folder in wp-content; reactivating or reinstalling Mothball Inactive Plugins lists them again. Unarchive any you want back in the plugins folder first.',
							$count,
							'mothball-inactive-plugins'
						),
						number_format_i18n( $count )
					)
				) . '</span>';
			}
			return $meta;
		}

		// A plugin marked Non-archivable (see action_links()): give the reason as visible text,
		// so it can be read without a mouse, by keyboard, touch and screen-reader users alike.
		if ( $this->is_managed_here() ) {
			$check = $this->archive_check( $plugin_file, (string) $status );
			if ( $this->is_non_archivable( $check ) ) {
				$meta[] = '<span class="mothball-inactive-plugins-non-archivable-reason">' . esc_html(
					sprintf(
						/* translators: %s: Why the plugin cannot be archived. */
						__( 'Non-archivable: %s', 'mothball-inactive-plugins' ),
						$check->get_error_message()
					)
				) . '</span>';
			}
		}
		return $meta;
	}

	/**
	 * No auto-update toggle for archived plugins: they are updated through the archive.
	 *
	 * @param string $html        Toggle HTML.
	 * @param string $plugin_file Plugin basename.
	 * @return string
	 */
	public function auto_update_html( $html, $plugin_file ) {
		global $status;
		return $this->is_archived_row( $plugin_file, (string) $status ) ? '' : $html;
	}

	/**
	 * Update notice under an archived plugin with an update available.
	 *
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $plugin_data Plugin data.
	 * @param string               $status List-table status.
	 * @return void
	 */
	public function update_row( $plugin_file, $plugin_data, $status ) {
		if ( ! $this->is_archived_row( $plugin_file, (string) $status ) ) {
			return;
		}
		$update = $this->updates->get_update( $plugin_file );
		if ( null === $update ) {
			return;
		}

		$message = sprintf(
			/* translators: 1: Plugin name, 2: Version number. */
			esc_html__( 'There is a new version of %1$s available: %2$s.', 'mothball-inactive-plugins' ),
			esc_html( wp_strip_all_tags( $plugin_data['Name'] ) ),
			esc_html( $update->new_version )
		);
		if ( current_user_can( 'update_plugins' ) && ! is_wp_error( $this->store->can_write() ) ) {
			$message .= ' ' . sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a> %4$s',
				esc_url( $this->action_url( 'update', $plugin_file ) ),
				/* translators: %s: Plugin name. */
				esc_attr( sprintf( _x( 'Update %s now', 'plugin', 'mothball-inactive-plugins' ), wp_strip_all_tags( $plugin_data['Name'] ) ) ),
				esc_html__( 'Update now', 'mothball-inactive-plugins' ),
				esc_html__( '(the new version is installed and archived again).', 'mothball-inactive-plugins' )
			);
		}

		$this->notice_row( 'mothball-inactive-plugins-update', 'update-message notice-warning', $message );
	}

	/**
	 * Warning under a plugin, archived or installed, that has been closed on WordPress.org.
	 *
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $plugin_data Plugin data.
	 * @param string               $status List-table status.
	 * @return void
	 */
	public function closed_row( $plugin_file, $plugin_data, $status ) {
		if ( ! $this->is_managed_here() || in_array( $status, array( 'mustuse', 'dropins' ), true ) ) {
			return;
		}
		$archived = $this->is_archived_row( $plugin_file, (string) $status );
		$closed   = ( $archived ? $this->updates->get_closed() : $this->updates->get_closed_installed() )[ $plugin_file ] ?? null;
		if ( null === $closed ) {
			return;
		}
		$name    = wp_strip_all_tags( $plugin_data['Name'] );
		$message = sprintf(
			'%1$s <a href="%2$s" aria-label="%3$s">%4$s</a>',
			esc_html( Mothball_Inactive_Plugins_Updates::closed_message( $name, $closed, $archived ) ),
			esc_url( 'https://wordpress.org/plugins/' . rawurlencode( Mothball_Inactive_Plugins_Updates::slug( $plugin_file ) ) . '/' ),
			/* translators: %s: Plugin name. */
			esc_attr( sprintf( __( 'View %s on WordPress.org', 'mothball-inactive-plugins' ), '' === $closed['name'] ? $name : $closed['name'] ) ),
			esc_html__( 'View on WordPress.org', 'mothball-inactive-plugins' )
		);
		$type = $closed['same'] && 'security-issue' === $closed['reason'] ? 'notice-error' : 'notice-warning';
		// As core's update rows: 'active' gives the notice row the background of the active plugin above it.
		$active = ! $archived && ( is_network_admin() ? is_plugin_active_for_network( $plugin_file ) : is_plugin_active( $plugin_file ) );
		$this->notice_row( 'mothball-inactive-plugins-closed' . ( $active ? ' active' : '' ), $type, $message );
	}

	/**
	 * Print a notice in a row of its own under a plugin's row, as core does for updates.
	 *
	 * @param string $row_class    Class of the row.
	 * @param string $notice_class Classes of the notice.
	 * @param string $message      Message: escaped text and links.
	 * @return void
	 */
	private function notice_row( $row_class, $notice_class, $message ) {
		$columns = 4;
		$screen  = get_current_screen();
		$table   = $screen ? _get_list_table( 'WP_Plugins_List_Table', array( 'screen' => $screen->id ) ) : false;
		if ( $table ) {
			$columns = $table->get_column_count();
		}

		printf(
			'<tr class="plugin-update-tr %1$s"><td colspan="%2$d" class="plugin-update colspanchange"><div class="notice inline notice-alt %3$s"><p>%4$s</p></div></td></tr>',
			esc_attr( $row_class ),
			(int) $columns,
			esc_attr( $notice_class ),
			wp_kses(
				$message,
				array(
					'a' => array(
						'href'       => array(),
						'aria-label' => array(),
					),
				)
			)
		);
	}

	/**
	 * Dashboard → Updates: list archived plugins with updates, below core's own lists.
	 *
	 * The Updates counts include archived plugins (see Mothball_Inactive_Plugins_Updates::update_data()),
	 * but core's Plugins list on this screen only shows plugins in the plugins folder,
	 * so without this the count would point at nothing to update.
	 *
	 * @return void
	 */
	public function updates_screen_section() {
		if ( ! $this->is_managed_here() || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$updates = $this->updates->get_updates();
		if ( ! $updates ) {
			return;
		}
		$archived  = $this->store->get_plugins();
		$can_write = $this->store->can_write();

		echo '<h2>' . esc_html__( 'Archived plugins', 'mothball-inactive-plugins' ) . '</h2>';
		echo '<p>' . esc_html__( 'These archived plugins have new versions available. They are not in the Plugins list above because they are kept in the archive, not in the plugins folder. Update now installs the new version from WordPress.org and archives it again; it is never activated.', 'mothball-inactive-plugins' ) . '</p>';
		if ( is_wp_error( $can_write ) ) {
			wp_admin_notice(
				esc_html( $can_write->get_error_message() ),
				array(
					'type'               => 'warning',
					'additional_classes' => array( 'inline' ),
				)
			);
		}

		// A caption, and the plugin name as each row's header, so screen readers say what each cell is.
		echo '<table class="widefat updates-table" id="mothball-inactive-plugins-updates"><caption class="screen-reader-text">' . esc_html__( 'Archived plugins with updates', 'mothball-inactive-plugins' ) . '</caption><tbody>';
		foreach ( $updates as $file => $update ) {
			$data = (array) ( $archived[ $file ]['data'] ?? array() );
			$name = wp_strip_all_tags( (string) ( $data['Name'] ?? $file ) );
			echo '<tr><th scope="row" class="plugin-title"><p><strong>' . esc_html( $name ) . '</strong><br />';
			echo esc_html(
				sprintf(
					/* translators: 1: Archived version number, 2: New version number. */
					__( 'Archived version: %1$s. New version: %2$s.', 'mothball-inactive-plugins' ),
					(string) ( $data['Version'] ?? '' ),
					(string) $update->new_version
				)
			);
			echo '</p></th><td>';
			if ( ! is_wp_error( $can_write ) ) {
				printf(
					'<a class="button" href="%1$s" aria-label="%2$s">%3$s</a>',
					esc_url( $this->action_url( 'update', $file ) ),
					/* translators: %s: Plugin name. */
					esc_attr( sprintf( _x( 'Update %s now', 'plugin', 'mothball-inactive-plugins' ), $name ) ),
					esc_html__( 'Update now', 'mothball-inactive-plugins' )
				);
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		printf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( add_query_arg( 'plugin_status', self::STATUS, self_admin_url( 'plugins.php' ) ) ),
			esc_html__( 'View archived plugins', 'mothball-inactive-plugins' )
		);
	}

	/**
	 * Bulk actions: only Unarchive in the Archived view; Archive and Unarchive elsewhere.
	 *
	 * @param string[] $actions Bulk actions.
	 * @return string[]
	 */
	public function bulk_actions( $actions ) {
		global $status;

		if ( ! $this->is_managed_here() ) {
			return $actions;
		}
		$unarchive = current_user_can( 'install_plugins' ) && ! is_wp_error( $this->store->can_write() ) ? array( 'mothball-inactive-plugins-unarchive' => __( 'Unarchive', 'mothball-inactive-plugins' ) ) : array();
		if ( self::STATUS === $status ) {
			return $unarchive;
		}
		if ( current_user_can( 'install_plugins' ) && current_user_can( 'delete_plugins' ) && ! is_wp_error( $this->store->can_write() ) ) {
			$actions['mothball-inactive-plugins-archive'] = __( 'Archive', 'mothball-inactive-plugins' );
		}
		if ( $this->store->get_plugins() ) {
			$actions += $unarchive;
		}
		return $actions;
	}

	/**
	 * Handle this plugin's bulk actions (after checking the bulk-plugins nonce).
	 *
	 * @param string   $sendback Redirect URL.
	 * @param string   $action   Bulk action.
	 * @param string[] $plugins  Selected plugin basenames.
	 * @return string
	 */
	public function handle_bulk( $sendback, $action, $plugins ) {
		if ( ! in_array( $action, array( 'mothball-inactive-plugins-archive', 'mothball-inactive-plugins-unarchive' ), true ) || ! $this->is_managed_here() ) {
			return $sendback;
		}
		// Core's plugins.php has checked this nonce before calling the filter; check it here too, so this
		// handler never relies on its caller.
		check_admin_referer( 'bulk-plugins' );
		$archive = ( 'mothball-inactive-plugins-archive' === $action );
		if ( ! current_user_can( 'install_plugins' ) || ( $archive && ! current_user_can( 'delete_plugins' ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage archived plugins.', 'mothball-inactive-plugins' ), 403 );
		}

		$done = 0;
		foreach ( (array) $plugins as $file ) {
			$file = $this->clean_plugin_file( $file );
			if ( '' === $file ) {
				continue;
			}
			if ( $archive && $this->store->is_archived( $file ) && $this->is_archived_only( $file ) ) {
				continue;
			}
			if ( ! $archive && ! $this->store->is_archived( $file ) ) {
				continue;
			}
			$name    = $this->plugin_name( $file );
			$version = $this->plugin_version( $file );
			$result  = $archive ? $this->archive_plugin( $file ) : $this->store->unarchive( $file );
			$this->log_result( $archive ? 'archive' : 'unarchive', $file, $name, $version, $result );
			if ( is_wp_error( $result ) ) {
				$this->add_notice( 'error', $this->plugin_name( $file ) . ': ' . $result->get_error_message() );
			} else {
				++$done;
			}
		}
		if ( $done ) {
			$this->add_notice(
				'success',
				$archive
					/* translators: %s: Number of plugins. */
					? sprintf( _n( '%s plugin archived.', '%s plugins archived.', $done, 'mothball-inactive-plugins' ), number_format_i18n( $done ) )
					/* translators: %s: Number of plugins. */
					: sprintf( _n( '%s plugin unarchived. It is in the plugins folder, inactive.', '%s plugins unarchived. They are in the plugins folder, inactive.', $done, 'mothball-inactive-plugins' ), number_format_i18n( $done ) )
			);
		}
		return $sendback ? $sendback : self_admin_url( 'plugins.php' );
	}

	/**
	 * Admin action: archive one plugin.
	 *
	 * @return void
	 */
	public function handle_archive() {
		$file = $this->request_plugin( 'archive' );
		if ( ! current_user_can( 'install_plugins' ) || ! current_user_can( 'delete_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to archive plugins.', 'mothball-inactive-plugins' ), 403 );
		}
		$name    = $this->plugin_name( $file );
		$version = $this->plugin_version( $file );
		$result  = $this->archive_plugin( $file );
		$this->log_result( 'archive', $file, $name, $version, $result );
		if ( is_wp_error( $result ) ) {
			$this->add_notice( 'error', $name . ': ' . $result->get_error_message() );
		} else {
			/* translators: %s: Plugin name. */
			$this->add_notice( 'success', sprintf( __( '%s archived.', 'mothball-inactive-plugins' ), $name ) );
		}
		$this->redirect_back();
	}

	/**
	 * Admin action: unarchive one plugin.
	 *
	 * @return void
	 */
	public function handle_unarchive() {
		$file = $this->request_plugin( 'unarchive' );
		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to unarchive plugins.', 'mothball-inactive-plugins' ), 403 );
		}
		$name    = $this->plugin_name( $file );
		$version = $this->plugin_version( $file );
		$result  = $this->store->unarchive( $file );
		$this->log_result( 'unarchive', $file, $name, $version, $result );
		if ( is_wp_error( $result ) ) {
			$this->add_notice( 'error', $name . ': ' . $result->get_error_message() );
		} else {
			/* translators: %s: Plugin name. */
			$this->add_notice( 'success', sprintf( __( '%s unarchived. It is in the plugins folder, inactive.', 'mothball-inactive-plugins' ), $name ) );
		}
		$this->redirect_back();
	}

	/**
	 * Admin action: update one archived plugin (install the new version, archive it again).
	 *
	 * @return void
	 */
	public function handle_update() {
		$file = $this->request_plugin( 'update' );
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to update plugins.', 'mothball-inactive-plugins' ), 403 );
		}
		$name   = $this->plugin_name( $file );
		$from   = $this->plugin_version( $file );
		$result = $this->updates->upgrade( $file );
		if ( is_wp_error( $result ) ) {
			$this->log->add( 'update', $file, $name, $from, 'error', $result->get_error_message() );
			$this->add_notice( 'error', $name . ': ' . $result->get_error_message() );
		} else {
			$this->store->reset();
			$version = $this->store->get_plugins()[ $result ]['data']['Version'] ?? '';
			$this->log->add( 'update', $result, $name, $version, 'ok', '', $from );
			/* translators: 1: Plugin name, 2: Version number. */
			$this->add_notice( 'success', sprintf( __( '%1$s updated to version %2$s and archived again.', 'mothball-inactive-plugins' ), $name, $version ) );
		}
		$this->redirect_back();
	}

	/**
	 * URL of one of this plugin's admin actions.
	 *
	 * @param string $action      archive, unarchive or update.
	 * @param string $plugin_file Plugin basename.
	 * @return string
	 */
	public function action_url( $action, $plugin_file ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'mothball_inactive_plugins_' . $action,
					'plugin' => rawurlencode( $plugin_file ),
				),
				admin_url( 'admin-post.php' )
			),
			'mothball_inactive_plugins_' . $action . '_' . $plugin_file
		);
	}

	/**
	 * The plugin named in an admin action request, after checking its nonce.
	 *
	 * @param string $action archive, unarchive or update.
	 * @return string Plugin basename.
	 */
	private function request_plugin( $action ) {
		$file = isset( $_GET['plugin'] ) ? $this->clean_plugin_file( sanitize_text_field( wp_unslash( $_GET['plugin'] ) ) ) : '';
		check_admin_referer( 'mothball_inactive_plugins_' . $action . '_' . $file );
		if ( '' === $file ) {
			wp_die( esc_html__( 'No plugin was given.', 'mothball-inactive-plugins' ), 400 );
		}
		return $file;
	}

	/**
	 * A plugin basename from a request, or '' if it isn't a valid one.
	 *
	 * @param string $file Plugin basename.
	 * @return string
	 */
	private function clean_plugin_file( $file ) {
		$file = str_replace( '\\', '/', (string) $file );
		if ( 0 !== validate_file( $file ) || ! str_ends_with( $file, '.php' ) || substr_count( $file, '/' ) > 1 ) {
			return '';
		}
		return $file;
	}

	/**
	 * Display name of an installed or archived plugin.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return string
	 */
	private function plugin_name( $plugin_file ) {
		$archived = $this->store->get_plugins();
		if ( isset( $archived[ $plugin_file ] ) ) {
			return $archived[ $plugin_file ]['data']['Name'];
		}
		$installed = get_plugins();
		return $installed[ $plugin_file ]['Name'] ?? $plugin_file;
	}

	/**
	 * Version of an installed or archived plugin.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return string
	 */
	private function plugin_version( $plugin_file ) {
		$archived = $this->store->get_plugins();
		if ( isset( $archived[ $plugin_file ] ) ) {
			return (string) $archived[ $plugin_file ]['data']['Version'];
		}
		$installed = get_plugins();
		return (string) ( $installed[ $plugin_file ]['Version'] ?? '' );
	}

	/**
	 * Log the result of an archive or unarchive.
	 *
	 * @param string               $action  archive or unarchive.
	 * @param string               $file    Plugin basename before the action.
	 * @param string               $name    Plugin name.
	 * @param string               $version Plugin version.
	 * @param string|true|WP_Error $result  Result (unarchive returns the basename now).
	 * @return void
	 */
	private function log_result( $action, $file, $name, $version, $result ) {
		if ( is_wp_error( $result ) ) {
			$this->log->add( $action, $file, $name, $version, 'error', $result->get_error_message() );
			return;
		}
		$this->log->add( $action, is_string( $result ) ? $result : $file, $name, $version );
	}

	/**
	 * Queue a notice for the current user's next Plugins screen.
	 *
	 * @param string $type    success or error.
	 * @param string $message Plain-text message.
	 * @return void
	 */
	private function add_notice( $type, $message ) {
		$key     = 'mothball_inactive_plugins_notice_' . get_current_user_id();
		$notices = get_transient( $key );
		$notices = is_array( $notices ) ? $notices : array();

		$notices[] = array(
			'type'    => $type,
			'message' => $message,
		);
		set_transient( $key, $notices, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Show queued notices on the Plugins and Updates screens, and on the Plugins screen why archiving is unavailable if it is.
	 *
	 * Update now can be used from Dashboard → Updates (see updates_screen_section()),
	 * which is where it returns to, so its result is shown there too.
	 *
	 * @return void
	 */
	public function notices() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network', 'update-core', 'update-core-network' ), true ) || ! $this->is_managed_here() ) {
			return;
		}

		$key     = 'mothball_inactive_plugins_notice_' . get_current_user_id();
		$notices = get_transient( $key );
		if ( is_array( $notices ) ) {
			delete_transient( $key );
			foreach ( $notices as $notice ) {
				wp_admin_notice(
					esc_html( $notice['message'] ),
					array(
						'type'        => 'error' === $notice['type'] ? 'error' : 'success',
						'dismissible' => true,
					)
				);
			}
		}

		if ( ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
			return;
		}
		$can = $this->store->can_write();
		// activate_plugins, not install_plugins: core removes install_plugins when file changes are disabled.
		if ( is_wp_error( $can ) && current_user_can( 'activate_plugins' ) ) {
			wp_admin_notice(
				esc_html( $can->get_error_message() ),
				array(
					'type'        => 'warning',
					'dismissible' => false,
				)
			);
		}
	}

	/**
	 * Go back to the Plugins screen the action came from.
	 *
	 * @return void
	 */
	private function redirect_back() {
		$back = wp_get_referer();
		if ( ! $back ) {
			$back = is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * The log screen's address.
	 *
	 * @return string
	 */
	public function log_url() {
		$url = is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
		return add_query_arg( 'page', self::LOG_PAGE, $url );
	}

	/**
	 * Add the log screen under Plugins (in Network Admin on multisite, where archived plugins are managed).
	 *
	 * @return void
	 */
	public function admin_menu() {
		if ( is_multisite() !== is_network_admin() ) {
			return;
		}
		$hook = add_submenu_page(
			'plugins.php',
			__( 'Archive log', 'mothball-inactive-plugins' ),
			__( 'Archive log', 'mothball-inactive-plugins' ),
			// The log changes no files, so it stays visible when core removes install_plugins (DISALLOW_FILE_MODS).
			'activate_plugins',
			self::LOG_PAGE,
			array( $this, 'render_log' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'log_styles' ) );
		}
	}

	/**
	 * Styles for the log screen: the Clear button and its two choices on one line, centred.
	 *
	 * Core's admin CSS gives radio buttons a negative top margin and the button its own height,
	 * so as inline content their text sits at three heights. A few rules, added to core's own
	 * admin stylesheet on this screen only, are not worth a separate stylesheet and build step.
	 *
	 * @return void
	 */
	public function log_styles() {
		add_action( 'admin_enqueue_scripts', array( $this, 'add_log_styles' ) );
	}

	/**
	 * Add the log screen's rules to core's admin stylesheet (see log_styles()).
	 *
	 * @return void
	 */
	public function add_log_styles() {
		wp_add_inline_style(
			'common',
			'.mothball-inactive-plugins-clear,.mothball-inactive-plugins-clear fieldset{display:flex;flex-wrap:wrap;align-items:center;gap:.5em 1.5em}'
			. '.mothball-inactive-plugins-clear{margin:1em 0}.mothball-inactive-plugins-clear fieldset{margin:0;padding:0;border:0}'
			. '.mothball-inactive-plugins-clear label{display:inline-flex;align-items:center;gap:.4em}'
			. '.mothball-inactive-plugins-clear input[type=radio]{margin:0}'
		);
	}

	/**
	 * The log screen: newest entries first, a page at a time, with CSV download and Clear.
	 *
	 * @return void
	 */
	public function render_log() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see the archive log.', 'mothball-inactive-plugins' ), 403 );
		}
		$entries = $this->log->get_entries();
		$pages   = max( 1, (int) ceil( count( $entries ) / Mothball_Inactive_Plugins_Log::PER_PAGE ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the page number only selects which entries to show.
		$page   = isset( $_GET['paged'] ) ? min( $pages, max( 1, absint( $_GET['paged'] ) ) ) : 1;
		$shown  = array_slice( $entries, ( $page - 1 ) * Mothball_Inactive_Plugins_Log::PER_PAGE, Mothball_Inactive_Plugins_Log::PER_PAGE );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		echo '<div class="wrap"><h1>' . esc_html__( 'Archive log', 'mothball-inactive-plugins' ) . '</h1>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: Number of entries kept. */
				__( 'Plugins archived, unarchived and updated, and zips added to or removed from the archive folder by hand. The newest %d entries are kept.', 'mothball-inactive-plugins' ),
				Mothball_Inactive_Plugins_Log::LIMIT
			)
		) . '</p>';

		if ( $entries ) {
			printf(
				'<p><a class="button" href="%1$s">%2$s</a></p>',
				esc_url( wp_nonce_url( add_query_arg( 'action', 'mothball_inactive_plugins_log_csv', admin_url( 'admin-post.php' ) ), 'mothball_inactive_plugins_log_csv' ) ),
				esc_html__( 'Download as CSV', 'mothball-inactive-plugins' )
			);
		}

		echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Archive log, newest first', 'mothball-inactive-plugins' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Date', 'mothball-inactive-plugins' ), __( 'User', 'mothball-inactive-plugins' ), __( 'Action', 'mothball-inactive-plugins' ), __( 'Plugin', 'mothball-inactive-plugins' ), __( 'Version', 'mothball-inactive-plugins' ), __( 'Result', 'mothball-inactive-plugins' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $shown ) {
			echo '<tr><td colspan="6">' . esc_html__( 'Nothing has been logged yet.', 'mothball-inactive-plugins' ) . '</td></tr>';
		}
		foreach ( $shown as $entry ) {
			$failed = 'error' === ( $entry['result'] ?? '' );
			$date   = wp_date( $format, (int) ( $entry['time'] ?? 0 ) );
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s<br /><code>%5$s</code></td><td>%6$s</td><td>%7$s</td></tr>',
				esc_html( false === $date ? '' : $date ),
				esc_html( Mothball_Inactive_Plugins_Log::user_name( (int) ( $entry['user'] ?? 0 ) ) ),
				esc_html( Mothball_Inactive_Plugins_Log::action_label( (string) ( $entry['action'] ?? '' ) ) ),
				esc_html( (string) ( $entry['name'] ?? '' ) ),
				esc_html( (string) ( $entry['plugin'] ?? '' ) ),
				wp_kses(
					Mothball_Inactive_Plugins_Log::version_html( $entry ),
					array(
						'span' => array(
							'aria-hidden' => array(),
							'class'       => array(),
						),
					)
				),
				$failed
					? '<strong>' . esc_html__( 'Failed', 'mothball-inactive-plugins' ) . '</strong>: ' . esc_html( (string) ( $entry['message'] ?? '' ) )
					: esc_html__( 'Done', 'mothball-inactive-plugins' )
			);
		}
		echo '</tbody></table>';

		if ( $pages > 1 ) {
			echo '<div class="tablenav"><nav class="tablenav-pages" aria-label="' . esc_attr__( 'Archive log pages', 'mothball-inactive-plugins' ) . '">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', $this->log_url() ),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					)
				)
			) . '</nav></div>';
		}

		if ( $entries ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mothball_inactive_plugins_log_clear" />';
			wp_nonce_field( 'mothball_inactive_plugins_log_clear' );
			// Clearing can't be undone: one of the choices must be picked (the browser insists, and handle_log_clear() checks).
			// The choices come before the button, so keyboard and screen-reader users meet them first.
			echo '<div class="mothball-inactive-plugins-clear">';
			echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'How much of the log to clear', 'mothball-inactive-plugins' ) . '</legend>';
			echo '<label><input type="radio" name="mothball_inactive_plugins_clear" value="all" required /> ' . esc_html__( 'Delete all entries', 'mothball-inactive-plugins' ) . '</label> ';
			echo '<label><input type="radio" name="mothball_inactive_plugins_clear" value="keep" required /> ' . esc_html(
				sprintf(
					/* translators: %d: Number of entries. */
					__( 'Keep the latest %d entries', 'mothball-inactive-plugins' ),
					Mothball_Inactive_Plugins_Log::KEEP
				)
			) . '</label></fieldset> ';
			echo '<input type="submit" class="button" value="' . esc_attr__( 'Clear the log', 'mothball-inactive-plugins' ) . '" /></div></form>';
		}
		echo '</div>';
	}

	/**
	 * Admin action: download the log as CSV.
	 *
	 * Only sends what log_csv_file() returns, then exits, which would end a test run:
	 * the checks and the file are tested through log_csv_file().
	 *
	 * @codeCoverageIgnore
	 * @return void
	 */
	public function handle_log_csv() {
		$file = $this->log_csv_file();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file['name'] . '"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV download, not HTML; every cell is quoted by Mothball_Inactive_Plugins_Log::csv().
		echo $file['content'];
		exit;
	}

	/**
	 * The log download, after checking the nonce and the user's capability.
	 *
	 * @return array{name: string, content: string} File name and contents.
	 */
	public function log_csv_file() {
		check_admin_referer( 'mothball_inactive_plugins_log_csv' );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see the archive log.', 'mothball-inactive-plugins' ), 403 );
		}
		return array(
			'name'    => 'mothball-inactive-plugins-log-' . gmdate( 'Y-m-d' ) . '.csv',
			// A byte-order mark so spreadsheets read the file as UTF-8.
			'content' => "\xEF\xBB\xBF" . $this->log->csv(),
		);
	}

	/**
	 * Admin action: empty the log, or keep only its latest entries, as chosen next to the button.
	 *
	 * @return void
	 */
	public function handle_log_clear() {
		check_admin_referer( 'mothball_inactive_plugins_log_clear' );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to clear the archive log.', 'mothball-inactive-plugins' ), 403 );
		}
		$choice = isset( $_POST['mothball_inactive_plugins_clear'] ) ? sanitize_key( wp_unslash( $_POST['mothball_inactive_plugins_clear'] ) ) : '';
		if ( 'all' === $choice ) {
			$this->log->clear();
		} elseif ( 'keep' === $choice ) {
			$this->log->keep_latest( Mothball_Inactive_Plugins_Log::KEEP );
		}
		wp_safe_redirect( $this->log_url() );
		exit;
	}
}
