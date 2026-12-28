<?php
/**
 * Tests for Mothball_Inactive_Plugins: the Plugins screen and the admin actions.
 *
 * @package mothball-inactive-plugins
 */

/**
 * Admin tests.
 */
class Mothball_Inactive_Plugins_Test_Admin extends Mothball_Inactive_Plugins_TestCase {

	/**
	 * Set up: an administrator on the (network) Plugins screen.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->login_admin();
		set_current_screen( is_multisite() ? 'plugins-network' : 'plugins' );
	}

	/**
	 * Archive a dummy plugin.
	 *
	 * @param string $slug Slug.
	 * @return string Plugin basename.
	 */
	private function archived( $slug ) {
		$file = $this->make_plugin( $slug );
		$this->assertTrue( $this->mip->store->archive( $file ) );
		return $file;
	}

	/**
	 * Archived plugins get their own view and are added to All.
	 *
	 * @return void
	 */
	public function test_plugins_list_adds_archived() {
		$file    = $this->archived( 'mip-test-list' );
		$plugins = $this->mip->plugins_list(
			array(
				'all'    => array(),
				'search' => array(),
			)
		);
		$this->assertArrayHasKey( $file, $plugins['archived'] );
		$this->assertArrayHasKey( $file, $plugins['all'] );
		$this->assertTrue( $plugins['archived'][ $file ]['mothball_inactive_plugins'] );
		$this->assertSame( 'Test mip-test-list', $plugins['all'][ $file ]['Name'] );
	}

	/**
	 * On a multisite sub-site's Plugins screen archived plugins are not shown.
	 *
	 * @return void
	 */
	public function test_not_shown_on_sub_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->archived( 'mip-test-sub' );
		set_current_screen( 'plugins' );
		$this->assertSame( array( 'all' => array() ), $this->mip->plugins_list( array( 'all' => array() ) ) );
	}

	/**
	 * The Archived view has its own label and count.
	 *
	 * @return void
	 */
	public function test_view_label() {
		global $totals, $status;
		$totals = array( 'archived' => 3 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- list-table global set as core does.
		$status = 'archived'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- list-table global set as core does.

		$views = $this->mip->views( array( 'archived' => 'archived (3)' ) );
		$this->assertStringContainsString( '>Archived <span class="count">(3)</span>', $views['archived'] );
		$this->assertStringContainsString( 'aria-current="page"', $views['archived'] );
		$this->assertStringContainsString( 'plugin_status=archived', $views['archived'] );
	}

	/**
	 * An archived plugin's only action is Unarchive.
	 *
	 * @return void
	 */
	public function test_archived_row_only_unarchive() {
		$file    = $this->archived( 'mip-test-row' );
		$actions = $this->mip->action_links(
			array(
				'activate' => 'x',
				'delete'   => 'y',
			),
			$file,
			array( 'Name' => 'Test mip-test-row' ),
			'all'
		);
		$this->assertSame( array( 'mothball-inactive-plugins-unarchive' ), array_keys( $actions ) );
		$this->assertStringContainsString( 'action=mothball_inactive_plugins_unarchive', $actions['mothball-inactive-plugins-unarchive'] );
		$this->assertStringContainsString( '_wpnonce=', $actions['mothball-inactive-plugins-unarchive'] );
	}

	/**
	 * Inactive plugins get Archive; active ones don't.
	 *
	 * @return void
	 */
	public function test_archive_action_for_inactive_only() {
		$file    = $this->make_plugin( 'mip-test-act' );
		$actions = $this->mip->action_links( array( 'activate' => 'x' ), $file, array( 'Name' => 'Test' ), 'all' );
		$this->assertArrayHasKey( 'mothball-inactive-plugins-archive', $actions );
		$this->assertArrayHasKey( 'activate', $actions );

		update_option( 'active_plugins', array( $file ) );
		$actions = $this->mip->action_links( array( 'deactivate' => 'x' ), $file, array( 'Name' => 'Test' ), 'all' );
		update_option( 'active_plugins', array() );
		$this->assertArrayNotHasKey( 'mothball-inactive-plugins-archive', $actions );
	}

	/**
	 * A plugin whose folder holds another plugin gets a plain Non-archivable label, with the reason, instead of Archive.
	 *
	 * @return void
	 */
	public function test_non_archivable_for_folder_with_another_plugin() {
		$file    = $this->make_plugin( 'mip-test-pair' );
		$other   = $this->add_plugin_file( 'mip-test-pair', 'mip-test-pair-b' );
		$actions = $this->mip->action_links( array( 'activate' => 'x' ), $file, array( 'Name' => 'Test' ), 'all' );

		$this->assertArrayNotHasKey( 'mothball-inactive-plugins-archive', $actions );
		$this->assertArrayHasKey( 'mothball-inactive-plugins-non-archivable', $actions );
		$this->assertArrayHasKey( 'activate', $actions );
		$label = $actions['mothball-inactive-plugins-non-archivable'];
		$this->assertSame( '<span class="mothball-inactive-plugins-non-archivable">Non-archivable</span>', $label, 'Plain text, not a link, and no tooltip: there is nothing to select.' );

		// The reason is visible in the row's details line, naming the other plugin.
		$meta = $this->mip->row_meta( array( 'Version 1.0' ), $file, array(), 'all' );
		$this->assertSame( 'Version 1.0', $meta[0] );
		$this->assertStringContainsString( 'Non-archivable: Its folder also holds ' . $other . '.', $meta[1] );

		// Active: neither Archive nor the label (deactivating comes first, as for any plugin).
		update_option( 'active_plugins', array( $file ) );
		$actions = $this->mip->action_links( array( 'deactivate' => 'x' ), $file, array( 'Name' => 'Test' ), 'all' );
		update_option( 'active_plugins', array() );
		$this->assertArrayNotHasKey( 'mothball-inactive-plugins-archive', $actions );
		$this->assertArrayNotHasKey( 'mothball-inactive-plugins-non-archivable', $actions );
		update_option( 'active_plugins', array( $file ) );
		$meta = $this->mip->row_meta( array( 'Version 1.0' ), $file, array(), 'all' );
		update_option( 'active_plugins', array() );
		$this->assertSame( array( 'Version 1.0' ), $meta, 'No reason for an active plugin either.' );

		// An ordinary plugin's details line is left alone.
		$single = $this->make_plugin( 'mip-test-alone' );
		$this->assertSame( array( 'Version 1.0' ), $this->mip->row_meta( array( 'Version 1.0' ), $single, array(), 'all' ) );
	}

	/**
	 * A plugin that another installed plugin requires (Requires Plugins) gets the Non-archivable label, with the reason.
	 *
	 * @return void
	 */
	public function test_non_archivable_when_required() {
		$file = $this->make_plugin( 'mip-test-dep' );
		$this->make_plugin( 'mip-test-needs', '1.0', false, array( 'Requires Plugins' => 'mip-test-dep' ) );
		$actions = $this->mip->action_links( array( 'activate' => 'x' ), $file, array( 'Name' => 'Test' ), 'all' );

		$this->assertArrayNotHasKey( 'mothball-inactive-plugins-archive', $actions );
		$this->assertArrayHasKey( 'mothball-inactive-plugins-non-archivable', $actions );
		$meta = $this->mip->row_meta( array( 'Version 1.0' ), $file, array(), 'all' );
		$this->assertStringContainsString( 'Non-archivable: It is required by Test mip-test-needs, so it is not archived.', $meta[1] );
	}

	/**
	 * Mothball Inactive Plugins' own row says, while plugins are archived, what deactivating or deleting it means for them.
	 *
	 * @return void
	 */
	public function test_own_row_note_while_archived() {
		$self = plugin_basename( MOTHBALL_INACTIVE_PLUGINS_FILE );
		$this->assertSame( array( 'Version 1.0' ), $this->mip->row_meta( array( 'Version 1.0' ), $self, array(), 'all' ), 'Nothing archived: no note.' );

		$this->assertTrue( $this->mip->store->archive( $this->make_plugin( 'mip-test-note-a' ) ) );
		$meta = $this->mip->row_meta( array( 'Version 1.0' ), $self, array(), 'all' );
		$this->assertCount( 2, $meta );
		$this->assertStringContainsString( '1 plugin is archived.', $meta[1] );
		$this->assertStringContainsString( 'stays as a zip file in the archive folder', $meta[1] );

		$this->assertTrue( $this->mip->store->archive( $this->make_plugin( 'mip-test-note-b' ) ) );
		$this->assertStringContainsString( '2 plugins are archived.', $this->mip->row_meta( array(), $self, array(), 'all' )[0] );
	}

	/**
	 * Users who cannot install plugins get no actions.
	 *
	 * @return void
	 */
	public function test_no_actions_without_capability() {
		$file = $this->make_plugin( 'mip-test-cap' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$actions = $this->mip->action_links( array(), $file, array( 'Name' => 'Test' ), 'all' );
		$this->assertSame( array(), $actions );
	}

	/**
	 * Archived rows are labelled and have no auto-update toggle.
	 *
	 * @return void
	 */
	public function test_row_meta_and_auto_update() {
		$file = $this->archived( 'mip-test-meta' );
		$meta = $this->mip->row_meta( array( 'By me' ), $file, array(), 'all' );
		$this->assertStringContainsString( 'Archived', $meta[0] );
		$this->assertStringContainsString( 'Archived on ' . wp_date( (string) get_option( 'date_format' ) ), $meta[1] );
		$this->assertStringContainsString( 'ago)', $meta[1] );
		$this->assertSame( 'By me', $meta[2] );
		$this->assertSame( '', $this->mip->auto_update_html( '<a>toggle</a>', $file ) );
		$this->assertSame( '<a>toggle</a>', $this->mip->auto_update_html( '<a>toggle</a>', 'mip-test-other/mip-test-other.php' ) );
	}

	/**
	 * In the Archived view the only bulk action is Unarchive.
	 *
	 * @return void
	 */
	public function test_bulk_actions() {
		global $status;
		$this->archived( 'mip-test-bulkview' );

		$status = 'archived'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- list-table global set as core does.
		$this->assertSame( array( 'mothball-inactive-plugins-unarchive' ), array_keys( $this->mip->bulk_actions( array( 'delete-selected' => 'Delete' ) ) ) );

		$status  = 'all'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- list-table global set as core does.
		$actions = $this->mip->bulk_actions( array( 'delete-selected' => 'Delete' ) );
		$this->assertArrayHasKey( 'delete-selected', $actions );
		$this->assertArrayHasKey( 'mothball-inactive-plugins-archive', $actions );
		$this->assertArrayHasKey( 'mothball-inactive-plugins-unarchive', $actions );
	}

	/**
	 * Core bulk actions never receive archived plugins.
	 *
	 * @return void
	 */
	public function test_core_bulk_actions_skip_archived() {
		$archived  = $this->archived( 'mip-test-skip' );
		$installed = $this->make_plugin( 'mip-test-keep' );

		$_POST['_wpnonce'] = wp_create_nonce( 'bulk-plugins' );
		$_POST['action']   = 'delete-selected';
		$_POST['checked']  = array( $archived, $installed );
		$this->mip->load_plugins_screen();
		$this->assertSame( array( $installed ), $this->posted_checked() );

		// The same from the bottom menu (action2), with the top one left at "Bulk actions".
		$_POST['action']  = '-1';
		$_POST['action2'] = 'delete-selected';
		$_POST['checked'] = array( $archived, $installed );
		$this->mip->load_plugins_screen();
		$this->assertSame( array( $installed ), $this->posted_checked() );
		unset( $_POST['action2'] );

		// This plugin's own bulk actions keep them.
		$_POST['action']  = 'mothball-inactive-plugins-unarchive';
		$_POST['checked'] = array( $archived, $installed );
		$this->mip->load_plugins_screen();
		$this->assertSame( array( $archived, $installed ), $this->posted_checked() );
	}

	/**
	 * Bulk archive and unarchive.
	 *
	 * @return void
	 */
	public function test_handle_bulk() {
		$one = $this->make_plugin( 'mip-test-b1' );
		$two = $this->make_plugin( 'mip-test-b2' );
		$this->set_request( array( '_wpnonce' => wp_create_nonce( 'bulk-plugins' ) ) );

		$back = $this->mip->handle_bulk( 'http://example.org/wp-admin/plugins.php', 'mothball-inactive-plugins-archive', array( $one, $two ) );
		$this->assertSame( 'http://example.org/wp-admin/plugins.php', $back );
		$this->assertTrue( $this->mip->store->is_archived( $one ) );
		$this->assertTrue( $this->mip->store->is_archived( $two ) );
		$this->assertSame( '2 plugins archived.', $this->queued_notices()[0]['message'] );

		$this->mip->handle_bulk( 'x', 'mothball-inactive-plugins-unarchive', array( $one, '../evil.php' ) );
		$this->assertFalse( $this->mip->store->is_archived( $one ) );
		$this->assertTrue( $this->mip->store->is_archived( $two ) );

		// Other actions pass through untouched.
		$this->assertSame( 'y', $this->mip->handle_bulk( 'y', 'activate-selected', array( $two ) ) );
	}

	/**
	 * The Archive admin action checks its nonce, archives, queues a notice and goes back.
	 *
	 * @return void
	 */
	public function test_handle_archive() {
		$file = $this->make_plugin( 'mip-test-handle' );
		$this->set_request(
			array(
				'plugin'   => $file,
				'_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_archive_' . $file ),
			)
		);
		$this->expect_redirect();

		try {
			$this->mip->handle_archive();
			$this->fail( 'Expected a redirect.' );
		} catch ( Mothball_Inactive_Plugins_Redirect_Exception $e ) {
			$this->assertStringContainsString( 'plugins.php', $e->getMessage() );
		}
		$this->assertTrue( $this->mip->store->is_archived( $file ) );
		$this->assertSame( 'success', $this->queued_notices()[0]['type'] );
	}

	/**
	 * A bad nonce stops the action.
	 *
	 * @return void
	 */
	public function test_handle_unarchive_bad_nonce() {
		$file = $this->archived( 'mip-test-nonce' );
		$this->set_request(
			array(
				'plugin'   => $file,
				'_wpnonce' => 'bad',
			)
		);

		$this->expectException( WPDieException::class );
		try {
			$this->mip->handle_unarchive();
		} finally {
			$this->assertTrue( $this->mip->store->is_archived( $file ) );
		}
	}

	/**
	 * A bad nonce stops Archive; the plugin stays where it is.
	 *
	 * @return void
	 */
	public function test_handle_archive_bad_nonce() {
		$file = $this->make_plugin( 'mip-test-nonce-a' );
		$this->set_request(
			array(
				'plugin'   => $file,
				'_wpnonce' => 'bad',
			)
		);

		$this->expectException( WPDieException::class );
		try {
			$this->mip->handle_archive();
		} finally {
			$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
			$this->assertFalse( $this->mip->store->is_archived( $file ) );
		}
	}

	/**
	 * A nonce is only good for the plugin it was made for.
	 *
	 * @return void
	 */
	public function test_nonce_is_per_plugin() {
		$mine  = $this->make_plugin( 'mip-test-nonce-mine' );
		$other = $this->make_plugin( 'mip-test-nonce-other' );
		$this->set_request(
			array(
				'plugin'   => $other,
				'_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_archive_' . $mine ),
			)
		);

		$this->expectException( WPDieException::class );
		try {
			$this->mip->handle_archive();
		} finally {
			$this->assertFalse( $this->mip->store->is_archived( $other ) );
			$this->assertFalse( $this->mip->store->is_archived( $mine ) );
		}
	}

	/**
	 * A bad nonce stops Update now; the archived copy is untouched.
	 *
	 * @return void
	 */
	public function test_handle_update_bad_nonce() {
		$file = $this->archived( 'mip-test-nonce-u' );
		$zip  = $this->archive_dir . '/mip-test-nonce-u.zip';
		$md5  = md5_file( $zip );
		$this->set_request(
			array(
				'plugin'   => $file,
				'_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_unarchive_' . $file ),
			)
		);

		$this->expectException( WPDieException::class );
		try {
			$this->mip->handle_update();
		} finally {
			$this->assertSame( $md5, md5_file( $zip ) );
			$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/mip-test-nonce-u' );
		}
	}

	/**
	 * Bulk Archive and Unarchive check the bulk-plugins nonce themselves.
	 *
	 * @return void
	 */
	public function test_handle_bulk_bad_nonce() {
		$file = $this->make_plugin( 'mip-test-nonce-b' );
		$this->set_request( array( '_wpnonce' => 'bad' ) );

		$this->expectException( WPDieException::class );
		try {
			$this->mip->handle_bulk( 'x', 'mothball-inactive-plugins-archive', array( $file ) );
		} finally {
			$this->assertFalse( $this->mip->store->is_archived( $file ) );
			$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		}
	}

	/**
	 * Notices are shown once on the Plugins screen.
	 *
	 * @return void
	 */
	public function test_notices_shown_once() {
		$file = $this->make_plugin( 'mip-test-notice' );
		$this->set_request( array( '_wpnonce' => wp_create_nonce( 'bulk-plugins' ) ) );
		$this->mip->handle_bulk( 'x', 'mothball-inactive-plugins-archive', array( $file ) );

		ob_start();
		$this->mip->notices();
		$out = ob_get_clean();
		$this->assertStringContainsString( '1 plugin archived.', $out );

		ob_start();
		$this->mip->notices();
		$this->assertStringNotContainsString( 'archived.', ob_get_clean() );
	}

	/**
	 * The update row offers Update now for an archived plugin with an update.
	 *
	 * @return void
	 */
	public function test_update_row() {
		$file = $this->archived( 'mip-test-urow' );
		$this->fake_api(
			array(
				$file => array(
					'new_version' => '1.1',
					'package'     => 'https://example.com/x.zip',
				),
			),
			$calls
		);
		$this->mip->updates->check();

		ob_start();
		$this->mip->update_row( $file, array( 'Name' => 'Test mip-test-urow' ), 'archived' );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'There is a new version of Test mip-test-urow available: 1.1.', $out );
		$this->assertStringContainsString( 'action=mothball_inactive_plugins_update', $out );
		$this->assertStringContainsString( 'aria-label="Update Test mip-test-urow now"', $out, 'Update now names its plugin for screen readers.' );
	}

	/**
	 * Dashboard → Updates lists archived plugins with updates (they are in the Updates count), and nothing without one.
	 *
	 * @return void
	 */
	public function test_updates_screen_section() {
		$file = $this->archived( 'mip-test-ucore' );

		ob_start();
		$this->mip->updates_screen_section();
		$this->assertSame( '', ob_get_clean(), 'No update: nothing shown.' );

		$this->fake_api(
			array(
				$file => array(
					'new_version' => '1.1',
					'package'     => 'https://downloads.wordpress.org/plugin/mip-test-ucore.1.1.zip',
				),
			),
			$calls
		);
		$this->mip->updates->check();

		ob_start();
		$this->mip->updates_screen_section();
		$out = (string) ob_get_clean();
		$this->assertStringContainsString( '<h2>Archived plugins</h2>', $out );
		$this->assertStringContainsString( '<caption class="screen-reader-text">Archived plugins with updates</caption>', $out );
		$this->assertStringContainsString( '<th scope="row" class="plugin-title">', $out, 'The plugin name is the row header.' );
		$this->assertStringContainsString( 'Test mip-test-ucore', $out );
		$this->assertStringContainsString( 'Archived version: 1.0. New version: 1.1.', $out );
		$this->assertStringContainsString( 'action=mothball_inactive_plugins_update', $out );
		$this->assertStringContainsString( 'aria-label="Update Test mip-test-ucore now"', $out );
		$this->assertStringContainsString( 'plugin_status=archived', $out, 'Links to the Archived view.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$this->mip->updates_screen_section();
		$this->assertSame( '', ob_get_clean(), 'Not shown to users who cannot update plugins.' );
	}

	/**
	 * Update now started from Dashboard → Updates returns there, so its notice is shown there too.
	 *
	 * @return void
	 */
	public function test_notices_on_updates_screen() {
		$file = $this->make_plugin( 'mip-test-unotice' );
		$this->set_request( array( '_wpnonce' => wp_create_nonce( 'bulk-plugins' ) ) );
		$this->mip->handle_bulk( 'x', 'mothball-inactive-plugins-archive', array( $file ) );

		set_current_screen( is_multisite() ? 'update-core-network' : 'update-core' );
		ob_start();
		$this->mip->notices();
		$this->assertStringContainsString( '1 plugin archived.', (string) ob_get_clean() );
	}

	/**
	 * Core's Plugins list table shows archived rows with Unarchive only, in the Archived view and in All.
	 *
	 * @return void
	 */
	public function test_list_table_renders_archived_rows() {
		global $status, $s;
		$s    = ''; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- set by plugins.php before the table is built.
		$file = $this->archived( 'mip-test-table' );
		$this->make_plugin( 'mip-test-installed' );

		foreach ( array( 'archived', 'all' ) as $view ) {
			$_REQUEST['plugin_status'] = $view;
			$table                     = _get_list_table( 'WP_Plugins_List_Table', array( 'screen' => get_current_screen()->id ) );
			$table->prepare_items();
			$this->assertSame( $view, $status );

			ob_start();
			$table->views();
			$table->display_rows();
			$out = ob_get_clean();

			$this->assertStringContainsString( 'Test mip-test-table', $out, $view );
			$this->assertStringContainsString( '>Archived <span class="count">(1)</span>', $out, $view );
			$this->assertStringContainsString( 'action=mothball_inactive_plugins_unarchive', $out, $view );
			$this->assertStringNotContainsString( 'plugin=' . rawurlencode( $file ) . '&amp;plugin_status', $out, $view . ': no core action links for the archived row.' );
		}
		$this->assertStringContainsString( 'Test mip-test-installed', $out );
		$this->assertStringContainsString( 'action=mothball_inactive_plugins_archive', $out );
	}

	/**
	 * The Unarchive admin action checks its nonce, unarchives (inactive), logs it, queues a notice and goes back.
	 *
	 * @return void
	 */
	public function test_handle_unarchive() {
		$file = $this->archived( 'mip-test-unarch' );
		$this->run_action( 'unarchive', $file );

		$this->assertFalse( $this->mip->store->is_archived( $file ) );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		$this->assertFalse( is_plugin_active( $file ) );
		$notice = $this->queued_notices()[0];
		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( 'Test mip-test-unarch unarchived. It is in the plugins folder, inactive.', $notice['message'] );
		$entry = $this->mip->log->get_entries()[0];
		$this->assertSame( 'unarchive', $entry['action'] );
		$this->assertSame( 'ok', $entry['result'] );
	}

	/**
	 * Failures of the single-plugin actions are logged and shown with the plugin's name, and nothing moves.
	 *
	 * @return void
	 */
	public function test_single_actions_report_failures() {
		// Unarchive: not in the archive.
		$installed = $this->make_plugin( 'mip-test-notarch' );
		$this->run_action( 'unarchive', $installed );
		$notice = $this->queued_notices()[0];
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 'Test mip-test-notarch: The plugin is not in the archive.', $notice['message'] );
		$this->assertSame( 'error', $this->mip->log->get_entries()[0]['result'] );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $installed );
		delete_transient( 'mothball_inactive_plugins_notice_' . get_current_user_id() );

		// Archive: active.
		update_option( 'active_plugins', array( $installed ) );
		$this->run_action( 'archive', $installed );
		update_option( 'active_plugins', array() );
		$notice = $this->queued_notices()[0];
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringStartsWith( 'Test mip-test-notarch: Only inactive plugins can be archived.', $notice['message'] );
		$this->assertFalse( $this->mip->store->is_archived( $installed ) );
		delete_transient( 'mothball_inactive_plugins_notice_' . get_current_user_id() );

		// Update now: no update available.
		$archived = $this->archived( 'mip-test-noupd' );
		$this->run_action( 'update', $archived );
		$notice = $this->queued_notices()[0];
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 'Test mip-test-noupd: There is no update available for this archived plugin.', $notice['message'] );
		$entry = $this->mip->log->get_entries()[0];
		$this->assertSame( array( 'update', 'error', 'There is no update available for this archived plugin.' ), array( $entry['action'], $entry['result'], $entry['message'] ) );
		$this->assertTrue( $this->mip->store->is_archived( $archived ) );
	}

	/**
	 * Users without the capabilities are stopped (even with a valid nonce), and a request without a plugin is refused.
	 *
	 * @return void
	 */
	public function test_actions_check_capability_and_plugin() {
		$installed = $this->make_plugin( 'mip-test-capi' );
		$archived  = $this->archived( 'mip-test-capa' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$refused = array(
			'archive'   => array( $installed, 'Sorry, you are not allowed to archive plugins.' ),
			'unarchive' => array( $archived, 'Sorry, you are not allowed to unarchive plugins.' ),
			'update'    => array( $archived, 'Sorry, you are not allowed to update plugins.' ),
		);
		foreach ( $refused as $action => list( $file, $message ) ) {
			$this->assertSame( $message, $this->die_message( fn() => $this->run_action( $action, $file ) ), $action );
		}

		$this->set_request( array( '_wpnonce' => wp_create_nonce( 'bulk-plugins' ) ) );
		$this->assertSame(
			'Sorry, you are not allowed to manage archived plugins.',
			$this->die_message( fn() => $this->mip->handle_bulk( 'x', 'mothball-inactive-plugins-archive', array( $installed ) ) )
		);

		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $installed );
		$this->assertTrue( $this->mip->store->is_archived( $archived ) );
		$this->assertFalse( $this->mip->store->is_archived( $installed ) );

		$this->login_admin();
		$this->assertSame( 'No plugin was given.', $this->die_message( fn() => $this->run_action( 'archive', '' ) ) );
	}

	/**
	 * Search on the Plugins screen finds archived plugins by their headers; one with an update is flagged.
	 *
	 * @return void
	 */
	public function test_plugins_list_search_and_update_flag() {
		global $s, $status;
		$found  = $this->archived( 'mip-test-findme' );
		$hidden = $this->archived( 'mip-test-hidden' );
		$this->fake_api( array( $found => array( 'new_version' => '1.1' ) ), $calls );
		$this->mip->updates->check();

		$s      = 'FINDME'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the list table's search global.
		$status = 'search'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the list table's status global.
		try {
			$plugins = $this->mip->plugins_list(
				array(
					'all'    => array(),
					'search' => array(),
				)
			);
		} finally {
			$s      = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
			$status = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
		}
		$this->assertArrayHasKey( $found, $plugins['search'], 'Matched case-insensitively.' );
		$this->assertArrayNotHasKey( $hidden, $plugins['search'] );
		$this->assertTrue( $plugins['archived'][ $found ]['update'] );
		$this->assertArrayNotHasKey( 'update', $plugins['archived'][ $hidden ] );
	}

	/**
	 * Dashboard → Updates: when files can't be changed, the reason is shown and no Update now is offered.
	 *
	 * @return void
	 */
	public function test_updates_screen_section_without_file_changes() {
		$file = $this->archived( 'mip-test-ucore-ro' );
		$this->fake_api( array( $file => array( 'new_version' => '1.1' ) ), $calls );
		$this->mip->updates->check();
		// Only this plugin's file changes are refused, so the user keeps update_plugins.
		add_filter( 'file_mod_allowed', fn( $allowed, $context ) => 'mothball_inactive_plugins' === $context ? false : $allowed, 10, 2 );

		ob_start();
		$this->mip->updates_screen_section();
		$out = (string) ob_get_clean();
		$this->assertStringContainsString( 'Archived version: 1.0. New version: 1.1.', $out );
		$this->assertStringContainsString( 'File changes are disabled on this site (DISALLOW_FILE_MODS)', $out );
		$this->assertStringContainsString( 'notice-warning', $out );
		$this->assertStringNotContainsString( 'action=mothball_inactive_plugins_update', $out );
	}

	/**
	 * Run one of the single-plugin admin actions with a valid nonce; it ends with a redirect.
	 *
	 * @param string $action archive, unarchive or update.
	 * @param string $file   Plugin basename.
	 * @return void
	 */
	private function run_action( $action, $file ) {
		$this->set_request(
			array(
				'plugin'   => $file,
				'_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_' . $action . '_' . $file ),
			)
		);
		$this->expect_redirect();
		try {
			$this->mip->{'handle_' . $action}();
			$this->fail( 'Expected a redirect.' );
		} catch ( Mothball_Inactive_Plugins_Redirect_Exception $e ) {
			$this->assertStringContainsString( 'plugins.php', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}
	}

	/**
	 * The message of the wp_die() a call ends in.
	 *
	 * @param callable $call Code expected to die.
	 * @return string
	 */
	private function die_message( $call ) {
		$message = null;
		try {
			$call();
		} catch ( WPDieException $e ) {
			$message = $e->getMessage();
		}
		$this->assertNotNull( $message, 'Expected wp_die().' );
		return (string) $message;
	}

	/**
	 * The bulk selection left in the request, read as plugin code must read it.
	 *
	 * Impure: it reads $_POST, which tests change between calls, so PHPStan must not reuse an earlier result.
	 *
	 * @phpstan-impure
	 * @return string[]
	 */
	private function posted_checked() {
		if ( ! isset( $_POST['_wpnonce'], $_POST['checked'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'bulk-plugins' ) ) {
			return array();
		}
		return array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['checked'] ) );
	}

	/**
	 * With file changes disabled, no Archive, Unarchive or Update now is offered, and the screen says why.
	 *
	 * @return void
	 */
	public function test_no_actions_when_file_mods_disallowed() {
		global $status;
		$archived  = $this->archived( 'mip-test-locked' );
		$installed = $this->make_plugin( 'mip-test-locked2' );
		add_filter( 'file_mod_allowed', '__return_false' );

		$this->assertSame( array(), $this->mip->action_links( array(), $archived, array( 'Name' => 'Locked' ), 'all' ) );
		$this->assertArrayNotHasKey( 'mothball-inactive-plugins-archive', $this->mip->action_links( array(), $installed, array( 'Name' => 'Locked 2' ), 'all' ) );
		$status = 'all'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- list-table global set as core does.
		$this->assertSame( array( 'delete-selected' ), array_keys( $this->mip->bulk_actions( array( 'delete-selected' => 'Delete' ) ) ) );

		ob_start();
		$this->mip->notices();
		$this->assertStringContainsString( 'DISALLOW_FILE_MODS', (string) ob_get_clean() );
	}

	/**
	 * Set the query arguments of an admin action request.
	 *
	 * @param array<string, string> $args Query arguments.
	 * @return void
	 */
	private function set_request( $args ) {
		$_GET     = $args;
		$_REQUEST = $args;
	}

	/**
	 * A closed archived plugin has a warning under its row: an error for a security issue,
	 * a warning for any other reason. Installed plugins and other archived ones have none.
	 *
	 * @return void
	 */
	public function test_closed_row() {
		$this->login_admin();
		if ( is_multisite() ) {
			set_current_screen( 'plugins-network' );
		}
		$security = $this->make_plugin( 'mip-test-csec' );
		$request  = $this->make_plugin( 'mip-test-creq' );
		$fine     = $this->make_plugin( 'mip-test-cfine' );
		foreach ( array( $security, $request, $fine ) as $file ) {
			$this->assertTrue( $this->mip->store->archive( $file ) );
		}
		$this->fake_api( array(), $calls, array( $security, $request ) );
		$this->fake_directory(
			array(
				'mip-test-csec' => $this->closed_answer( 'mip-test-csec' ),
				'mip-test-creq' => $this->closed_answer( 'mip-test-creq', 'author-request' ),
			),
			$slugs
		);
		$this->mip->updates->scheduled_check();

		$row = fn( $file, $name ) => get_echo( array( $this->mip, 'closed_row' ), array( $file, array( 'Name' => $name ), 'archived' ) );

		$html = $row( $security, 'Sec <b>& Co</b>' );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Sec &amp; Co was closed on WordPress.org on January 30, 2026. Reason: Security issue.', $html );
		$this->assertStringContainsString( 'unarchive it and then delete it', $html );
		$this->assertStringContainsString( 'href="https://wordpress.org/plugins/mip-test-csec/"', $html );
		$this->assertStringContainsString( 'aria-label="View Test mip-test-csec on WordPress.org"', $html );

		$html = $row( $request, 'Req' );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Reason: Author request.', $html );
		$this->assertStringNotContainsString( 'delete it', $html );

		$this->assertSame( '', $row( $fine, 'Fine' ) );
		$installed = $this->make_plugin( 'mip-test-cinst' );
		$this->assertSame( '', get_echo( array( $this->mip, 'closed_row' ), array( $installed, array( 'Name' => 'Installed' ), 'all' ) ) );

		// Core joins the row to the notice under it.
		$list = $this->mip->plugins_list( array( 'all' => array() ) );
		$this->assertTrue( $list['archived'][ $security ]['update'] );
		$this->assertArrayNotHasKey( 'update', $list['archived'][ $fine ] );
	}

	/**
	 * An installed plugin closed on WordPress.org has the warning, and is not archived: no Archive action,
	 * the reason in its details line, and Archive refused both singly and in bulk. One of another name,
	 * perhaps unrelated, has a warning but can be archived.
	 *
	 * @return void
	 */
	public function test_closed_installed_plugin() {
		$this->login_admin();
		if ( is_multisite() ) {
			set_current_screen( 'plugins-network' );
		}
		$closed   = $this->make_plugin( 'mip-test-inclosed' );
		$namesake = $this->make_plugin( 'mip-test-innamesake' );
		$fine     = $this->make_plugin( 'mip-test-infine' );
		$this->core_checked( array( $closed, $namesake ) );
		$this->fake_api( array(), $calls );
		$this->fake_directory(
			array(
				'mip-test-inclosed'   => $this->closed_answer( 'mip-test-inclosed' ),
				'mip-test-innamesake' => array( 'name' => 'Unrelated' ) + $this->closed_answer( 'mip-test-innamesake' ),
			),
			$slugs
		);
		$this->mip->updates->scheduled_check();

		$row  = fn( $file, $status = 'all' ) => get_echo( array( $this->mip, 'closed_row' ), array( $file, array( 'Name' => 'Mine' ), $status ) );
		$html = $row( $closed );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Mine was closed on WordPress.org on January 30, 2026.', $html );
		$this->assertStringContainsString( 'deleting it if it is not needed', $html );
		$this->assertStringNotContainsString( 'unarchive', $html );
		$this->assertStringNotContainsString( 'mothball-inactive-plugins-closed active', $html );
		$this->assertStringContainsString( 'If yours is a different plugin', $row( $namesake ) );
		$this->assertSame( '', $row( $fine ) );
		$this->assertSame( '', $row( $closed, 'mustuse' ) );

		$actions = fn( $file ) => $this->mip->action_links( array(), $file, array( 'Name' => 'Mine' ), 'all' );
		$this->assertSame( array( 'mothball-inactive-plugins-non-archivable' ), array_keys( $actions( $closed ) ) );
		$this->assertStringContainsString( 'Non-archivable: It is closed on WordPress.org', implode( ' ', $this->mip->row_meta( array(), $closed, array( 'Name' => 'Mine' ), 'all' ) ) );
		$this->assertArrayHasKey( 'mothball-inactive-plugins-archive', $actions( $namesake ) );
		$this->assertArrayHasKey( 'mothball-inactive-plugins-archive', $actions( $fine ) );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-plugins' );
		$this->mip->handle_bulk( '', 'mothball-inactive-plugins-archive', array( $closed, $fine ) );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $closed );
		$this->assertFalse( $this->mip->store->is_archived( $closed ) );
		$this->assertTrue( $this->mip->store->is_archived( $fine ) );
		$this->assertStringContainsString( 'It is closed on WordPress.org, so it is not archived.', $this->queued_notices()[0]['message'] );

		$this->set_request(
			array(
				'plugin'   => $closed,
				'_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_archive_' . $closed ),
			)
		);
		$this->expect_redirect();
		try {
			$this->mip->handle_archive();
			$this->fail( 'No redirect.' );
		} catch ( Mothball_Inactive_Plugins_Redirect_Exception $e ) {
			$this->assertFalse( $this->mip->store->is_archived( $closed ) );
		}

		// Active: the warning too, with the active row's background.
		activate_plugin( $closed, '', is_multisite() );
		$this->assertStringContainsString( 'mothball-inactive-plugins-closed active', $row( $closed ) );
		deactivate_plugins( $closed, true, is_multisite() );
	}
}
