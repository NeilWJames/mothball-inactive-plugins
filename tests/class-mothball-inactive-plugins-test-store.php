<?php
/**
 * Tests for Mothball_Inactive_Plugins_Store: archiving, unarchiving, the zips and the header cache.
 *
 * @package mothball-inactive-plugins
 */

/**
 * Store tests.
 */
class Mothball_Inactive_Plugins_Test_Store extends Mothball_Inactive_Plugins_TestCase {

	/**
	 * The archive folder is created with an empty index.php and a deny-all .htaccess.
	 *
	 * @return void
	 */
	public function test_prepare_creates_folder_and_guards() {
		$this->assertTrue( $this->mip->store->prepare() );
		$this->assertDirectoryExists( $this->archive_dir );
		$this->assertFileExists( $this->archive_dir . '/index.php' );
		$this->assertStringContainsString( 'Require all denied', $this->read_file( $this->archive_dir . '/.htaccess' ) );
	}

	/**
	 * Without any setting, the folder is `mothball-archive-` and 12 random characters, created once and kept.
	 *
	 * @return void
	 */
	public function test_default_folder_is_random_and_kept() {
		remove_all_filters( 'mothball_inactive_plugins_folder' );
		delete_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION );

		$folder = $this->mip->store->get_folder();
		$this->assertMatchesRegularExpression( '/^mothball-archive-[a-z0-9]{12}$/', $folder );
		$this->assertSame( $folder, get_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION ) );
		$this->assertSame( $folder, ( new Mothball_Inactive_Plugins_Store() )->get_folder(), 'The same name next time.' );

		delete_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION );
		$this->assertNotSame( $folder, $this->mip->store->get_folder(), 'Another site gets another name.' );
		delete_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION );
	}

	/**
	 * A bad folder name (option or filter) is never used, so the archive never leaves wp-content;
	 * it falls back to a random name, never to a predictable one.
	 *
	 * @return void
	 */
	public function test_folder_name_is_checked() {
		remove_all_filters( 'mothball_inactive_plugins_folder' );
		foreach ( array( '../outside', 'a/b', 'plugins', '' ) as $bad ) {
			update_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION, $bad );
			$this->assertMatchesRegularExpression( '/^mothball-archive-[a-z0-9]{12}$/', $this->mip->store->get_folder(), $bad );
		}

		update_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION, 'my-archive' );
		$this->assertSame( 'my-archive', $this->mip->store->get_folder() );
		add_filter( 'mothball_inactive_plugins_folder', fn() => '../outside' );
		$this->assertSame( 'my-archive', $this->mip->store->get_folder(), 'A bad filtered name falls back to the stored one.' );
		delete_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION );
	}

	/**
	 * If a guard cannot be written, nothing is archived; unarchiving still works.
	 *
	 * @return void
	 */
	public function test_archive_refused_without_guards() {
		$out = $this->make_plugin( 'mip-test-guard-out' );
		$this->assertTrue( $this->mip->store->archive( $out ) );
		$file = $this->make_plugin( 'mip-test-guard' );

		// A folder where .htaccess should be: the file cannot be written.
		$this->remove_path( $this->archive_dir . '/.htaccess' );
		wp_mkdir_p( $this->archive_dir . '/.htaccess' );

		$result = $this->mip->store->archive( $file );
		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_guard', $result->get_error_code() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-guard.zip' );

		$this->assertSame( $out, $this->mip->store->unarchive( $out ), 'Taking a plugin out of the archive is not blocked.' );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $out );
	}

	/**
	 * Archiving a folder plugin: zip made, folder removed, headers cached, action fired.
	 *
	 * @return void
	 */
	public function test_archive_folder_plugin() {
		$file  = $this->make_plugin( 'mip-test-one', '1.2' );
		$fired = array();
		add_action(
			'mothball_inactive_plugins_archived',
			function ( $archived ) use ( &$fired ) {
				$fired[] = $archived;
			}
		);

		$this->assertTrue( $this->mip->store->archive( $file ) );

		$this->assertFileExists( $this->archive_dir . '/mip-test-one.zip' );
		$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-one.zip.tmp' );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/mip-test-one' );
		$this->assertArrayNotHasKey( $file, get_plugins() );
		$plugins = $this->mip->store->get_plugins();
		$this->assertArrayHasKey( $file, $plugins );
		$this->assertSame( 'Test mip-test-one', $plugins[ $file ]['data']['Name'] );
		$this->assertSame( '1.2', $plugins[ $file ]['data']['Version'] );
		$this->assertSame( array( $file ), $fired );
		$this->assertArrayHasKey( $file, get_site_option( Mothball_Inactive_Plugins_Store::CACHE_OPTION ) );
	}

	/**
	 * A single-file plugin is archived as <name>.zip holding just that file.
	 *
	 * @return void
	 */
	public function test_archive_single_file_plugin() {
		$file = $this->make_plugin( 'mip-test-single', '2.0', true );
		$this->assertTrue( $this->mip->store->archive( $file ) );
		$this->assertFileDoesNotExist( WP_PLUGIN_DIR . '/mip-test-single.php' );

		$zip = new ZipArchive();
		$zip->open( $this->archive_dir . '/mip-test-single.zip' );
		$this->assertSame( 1, count( $zip ) );
		$this->assertSame( 'mip-test-single.php', $zip->getNameIndex( 0 ) );
		$zip->close();
		$this->assertTrue( $this->mip->store->is_archived( 'mip-test-single.php' ) );
	}

	/**
	 * Active plugins are not archived.
	 *
	 * @return void
	 */
	public function test_archive_refuses_active_plugin() {
		$file = $this->make_plugin( 'mip-test-active' );
		update_option( 'active_plugins', array( $file ) );
		$result = $this->mip->store->archive( $file );
		update_option( 'active_plugins', array() );

		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_active', $result->get_error_code() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-active.zip' );
	}

	/**
	 * On multisite, a plugin active on any other site is not archived.
	 *
	 * @return void
	 */
	public function test_archive_refuses_plugin_active_on_another_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$file    = $this->make_plugin( 'mip-test-subsite' );
		$site_id = self::factory()->blog->create();
		update_blog_option( $site_id, 'active_plugins', array( $file ) );

		$this->assertSame( array( $site_id ), $this->mip->store->active_on_sites( $file ) );
		$result = $this->mip->store->archive( $file );

		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_active_site', $result->get_error_code() );
		$this->assertStringContainsString( 'active on 1 site:', $result->get_error_message() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-subsite.zip' );

		update_blog_option( $site_id, 'active_plugins', array() );
		$this->mip->store->reset();
		$this->assertTrue( $this->mip->store->archive( $file ), 'Once deactivated there, it can be archived.' );
	}

	/**
	 * On a multi-network installation, a plugin network-active on another network, or active on
	 * a site of another network, is not archived: all networks share the plugins folder.
	 *
	 * @return void
	 */
	public function test_archive_refuses_plugin_active_on_another_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$file       = $this->make_plugin( 'mip-test-network' );
		$network_id = self::factory()->network->create( array( 'domain' => 'mip-other.example.org' ) );

		// Network-active on the other network.
		update_network_option( $network_id, 'active_sitewide_plugins', array( $file => time() ) );
		$this->assertFalse( is_plugin_active_for_network( $file ), 'Not network-active on the current network.' );
		$this->assertSame( array( $network_id ), $this->mip->store->active_on_networks( $file ) );
		$result = $this->mip->store->archive( $file );

		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_active_network', $result->get_error_code() );
		$this->assertStringContainsString( '1 other network', $result->get_error_message() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-network.zip' );

		// Active on a site of the other network.
		update_network_option( $network_id, 'active_sitewide_plugins', array() );
		$site_id = self::factory()->blog->create( array( 'network_id' => $network_id ) );
		update_blog_option( $site_id, 'active_plugins', array( $file ) );
		$this->mip->store->reset();

		$this->assertSame( array(), $this->mip->store->active_on_networks( $file ) );
		$this->assertSame( array( $site_id ), $this->mip->store->active_on_sites( $file ) );
		$result = $this->mip->store->archive( $file );

		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_active_site', $result->get_error_code() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );

		update_blog_option( $site_id, 'active_plugins', array() );
		$this->mip->store->reset();
		$this->assertTrue( $this->mip->store->archive( $file ), 'Once inactive everywhere, it can be archived.' );
	}

	/**
	 * A plugin that another installed plugin requires (Requires Plugins, WP 6.5) is not archived,
	 * as core does not offer to delete it. Once the plugin that needs it is archived, it can be.
	 *
	 * @return void
	 */
	public function test_archive_refuses_plugin_required_by_another() {
		$file   = $this->make_plugin( 'mip-test-dep' );
		$needs  = $this->make_plugin( 'mip-test-needs', '1.0', false, array( 'Requires Plugins' => 'some-other-plugin, mip-test-dep' ) );
		$result = $this->mip->store->archive( $file );

		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_required', $result->get_error_code() );
		$this->assertStringContainsString( 'Test mip-test-needs', $result->get_error_message() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-dep.zip' );

		// Core's wp_plugin_dependencies_slug filter is applied, as core applies it.
		add_filter( 'wp_plugin_dependencies_slug', fn( $slug ) => 'mip-test-dep' === $slug ? 'mip-test-dep-premium' : $slug );
		$this->assertTrue( true === $this->mip->store->check_archivable( $file ), 'Filtered to another slug: not required.' );
		remove_all_filters( 'wp_plugin_dependencies_slug' );

		$this->assertTrue( $this->mip->store->archive( $needs ) );
		$this->assertTrue( $this->mip->store->archive( $file ), 'An archived plugin requires nothing.' );
	}

	/**
	 * On a multi-network installation every network sees the same archive (folder name, cache):
	 * all networks share the plugins folder.
	 *
	 * @return void
	 */
	public function test_archive_shared_by_all_networks() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$file = $this->make_plugin( 'mip-test-shared' );
		$this->assertTrue( $this->mip->store->archive( $file ) );
		// The stored (random) name; the tests' own folder comes from a filter on top of it.
		$folder = get_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION );
		$this->assertIsString( $folder );

		$main       = get_main_network_id();
		$network_id = self::factory()->network->create( array( 'domain' => 'mip-shared.example.org' ) );
		$saved      = $GLOBALS['current_site'];
		// Look from the other network.
		$GLOBALS['current_site'] = WP_Network::get_instance( $network_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test switches network; restored below.
		try {
			$this->assertSame( $network_id, get_current_network_id() );
			$this->assertSame( $main, get_main_network_id() );
			$store = new Mothball_Inactive_Plugins_Store();

			$this->assertSame( $this->archive_dir, $store->get_dir() );
			$this->assertFalse( get_site_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION ), 'No folder name of its own.' );
			$this->assertSame( $folder, Mothball_Inactive_Plugins_Store::get_shared_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION ), 'The same stored folder name.' );
			$this->assertArrayHasKey( $file, $store->get_plugins(), 'The archived plugin is listed.' );
			$this->assertArrayHasKey( $file, get_network_option( $main, Mothball_Inactive_Plugins_Store::CACHE_OPTION ) );
		} finally {
			$GLOBALS['current_site'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
		}
	}

	/**
	 * A folder holding another plugin is never archived, whether that plugin is active or not.
	 *
	 * @return void
	 */
	public function test_archive_refuses_folder_with_another_plugin() {
		$file  = $this->make_plugin( 'mip-test-pair' );
		$other = $this->add_plugin_file( 'mip-test-pair', 'mip-test-pair-b' );

		foreach ( array( array(), array( $other ) ) as $active ) {
			update_option( 'active_plugins', $active );
			$result = $this->mip->store->archive( $file );

			$this->assertWPError( $result );
			$this->assertSame( 'mothball_inactive_plugins_shared', $result->get_error_code() );
			$this->assertStringContainsString( $other, $result->get_error_message() );
			$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
			$this->assertFileExists( WP_PLUGIN_DIR . '/' . $other );
			$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-pair.zip' );
		}
		update_option( 'active_plugins', array() );

		// The other plugin is refused the same way.
		$result = $this->mip->store->check_archivable( $other );
		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_shared', $result->get_error_code() );
		$this->assertStringContainsString( $file, $result->get_error_message() );
	}

	/**
	 * Mothball Inactive Plugins never archives itself; unknown plugins are refused.
	 *
	 * @return void
	 */
	public function test_archive_refuses_self_and_unknown() {
		$this->assertSame( 'mothball_inactive_plugins_not_found', $this->mip->store->archive( 'mip-test-none/mip-test-none.php' )->get_error_code() );

		// Make Mothball Inactive Plugins' own basename look installed.
		$self = plugin_basename( MOTHBALL_INACTIVE_PLUGINS_FILE );
		$this->assertSame( 'mothball_inactive_plugins_self', $this->check_with_installed( $self ) );
	}

	/**
	 * The check result for a basename, with that basename forced into get_plugins().
	 *
	 * @param string $file Plugin basename.
	 * @return string Error code, or 'ok'.
	 */
	private function check_with_installed( $file ) {
		wp_cache_set( 'plugins', array( '' => array( $file => array( 'Name' => 'Mothball Inactive Plugins' ) ) ), 'plugins' );
		$result = $this->mip->store->check_archivable( $file );
		wp_cache_delete( 'plugins', 'plugins' );
		return is_wp_error( $result ) ? $result->get_error_code() : 'ok';
	}

	/**
	 * An existing zip of the same name is never overwritten.
	 *
	 * @return void
	 */
	public function test_archive_refuses_existing_zip() {
		$file = $this->make_plugin( 'mip-test-dup' );
		$this->mip->store->prepare();
		$this->write_file( $this->archive_dir . '/mip-test-dup.zip', 'not a zip' );

		$result = $this->mip->store->archive( $file );
		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_exists', $result->get_error_code() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		$this->assertSame( 'not a zip', $this->read_file( $this->archive_dir . '/mip-test-dup.zip' ) );
	}

	/**
	 * Unarchiving restores every file (and empty folders), inactive, and deletes the zip.
	 *
	 * @return void
	 */
	public function test_unarchive_restores_plugin() {
		$file     = $this->make_plugin( 'mip-test-round' );
		$original = $this->read_file( WP_PLUGIN_DIR . '/' . $file );
		$this->mip->store->archive( $file );

		$fired = array();
		add_action(
			'mothball_inactive_plugins_unarchived',
			function ( $archived, $restored ) use ( &$fired ) {
				$fired[] = array( $archived, $restored );
			},
			10,
			2
		);
		$this->assertSame( $file, $this->mip->store->unarchive( $file ) );

		$this->assertSame( $original, $this->read_file( WP_PLUGIN_DIR . '/' . $file ) );
		$this->assertFileExists( WP_PLUGIN_DIR . '/mip-test-round/includes/helper.php' );
		$this->assertDirectoryExists( WP_PLUGIN_DIR . '/mip-test-round/includes/empty' );
		$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-round.zip' );
		$this->assertFalse( $this->mip->store->is_archived( $file ) );
		$this->assertArrayHasKey( $file, get_plugins() );
		$this->assertFalse( is_plugin_active( $file ) );
		$this->assertSame( array( array( $file, $file ) ), $fired );
	}

	/**
	 * A single-file plugin comes back through core's installer in a folder of its own.
	 *
	 * @return void
	 */
	public function test_unarchive_single_file_plugin_into_folder() {
		$file     = $this->make_plugin( 'mip-test-lone', '1.0', true );
		$original = $this->read_file( WP_PLUGIN_DIR . '/' . $file );
		$this->mip->store->archive( $file );

		$this->assertSame( 'mip-test-lone/mip-test-lone.php', $this->mip->store->unarchive( $file ) );
		$this->assertSame( $original, $this->read_file( WP_PLUGIN_DIR . '/mip-test-lone/mip-test-lone.php' ) );
		$this->assertFileDoesNotExist( WP_PLUGIN_DIR . '/mip-test-lone.php' );
		$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-lone.zip' );
		$this->assertArrayHasKey( 'mip-test-lone/mip-test-lone.php', get_plugins() );
	}

	/**
	 * Unarchive never overwrites a plugin of the same name; the zip is kept.
	 *
	 * @return void
	 */
	public function test_unarchive_refuses_when_target_exists() {
		$file = $this->make_plugin( 'mip-test-clash', '1.0' );
		$this->mip->store->archive( $file );
		$this->make_plugin( 'mip-test-clash', '9.0' );

		$result = $this->mip->store->unarchive( $file );
		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_target_exists', $result->get_error_code() );
		$this->assertFileExists( $this->archive_dir . '/mip-test-clash.zip' );
		$this->assertStringContainsString( 'Version: 9.0', $this->read_file( WP_PLUGIN_DIR . '/' . $file ) );
	}

	/**
	 * Zips copied in or deleted by hand are picked up; the cache follows the folder.
	 *
	 * @return void
	 */
	public function test_sync_follows_the_folder() {
		$this->mip->store->prepare();
		$this->make_package( 'mip-test-manual', '3.1', $this->archive_dir . '/mip-test-manual.zip' );
		$this->mip->store->reset();

		$plugins = $this->mip->store->get_plugins();
		$this->assertArrayHasKey( 'mip-test-manual/mip-test-manual.php', $plugins );
		$this->assertSame( '3.1', $plugins['mip-test-manual/mip-test-manual.php']['data']['Version'] );

		$this->remove_path( $this->archive_dir . '/mip-test-manual.zip' );
		$this->mip->store->reset();
		$this->assertSame( array(), $this->mip->store->get_plugins() );
		$this->assertSame( array(), get_site_option( Mothball_Inactive_Plugins_Store::CACHE_OPTION ) );
	}

	/**
	 * A zip with files outside its plugin folder, or without a plugin, is ignored.
	 *
	 * @return void
	 */
	public function test_bad_zips_are_ignored() {
		$this->mip->store->prepare();

		$zip = new ZipArchive();
		$zip->open( $this->archive_dir . '/mip-test-evil.zip', ZipArchive::CREATE );
		$zip->addFromString( 'mip-test-evil/mip-test-evil.php', $this->plugin_code( 'mip-test-evil', '1.0' ) );
		$zip->addFromString( 'other/shell.php', '<?php // Outside the folder.' );
		$zip->close();

		$zip = new ZipArchive();
		$zip->open( $this->archive_dir . '/mip-test-empty.zip', ZipArchive::CREATE );
		$zip->addFromString( 'mip-test-empty/readme.txt', 'No plugin here.' );
		$zip->close();

		$this->assertWPError( $this->mip->store->read_zip( $this->archive_dir . '/mip-test-evil.zip' ) );
		$this->assertWPError( $this->mip->store->read_zip( $this->archive_dir . '/mip-test-empty.zip' ) );
		$this->mip->store->reset();
		$this->assertSame( array(), $this->mip->store->get_plugins() );
	}

	/**
	 * Uninstalling is never refused: with plugins archived all data is kept (so a reinstall lists
	 * them again); with the archive empty the cache, updates and log are removed. The folder name is always kept.
	 *
	 * @return void
	 */
	public function test_uninstall_keeps_data_while_archived() {
		$file = $this->make_plugin( 'mip-test-keep' );
		$this->mip->store->archive( $file );
		$this->mip->log->add( 'archive', $file, 'Test mip-test-keep', '1.0' );
		Mothball_Inactive_Plugins_Store::update_shared_option( Mothball_Inactive_Plugins_Updates::OPTION, array( 'checked' => 1 ) );
		Mothball_Inactive_Plugins_Store::update_shared_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION, 'mothball-archive-keepthisname' );
		$this->mip->store->reset();

		$this->assertFalse( $this->mip->store->uninstall(), 'Kept while plugins are archived.' );
		$this->assertArrayHasKey( $file, Mothball_Inactive_Plugins_Store::get_shared_option( Mothball_Inactive_Plugins_Store::CACHE_OPTION ) );
		$this->assertNotFalse( Mothball_Inactive_Plugins_Store::get_shared_option( Mothball_Inactive_Plugins_Updates::OPTION ) );
		$this->assertNotEmpty( $this->mip->log->get_entries() );
		$this->assertFileExists( $this->archive_dir . '/mip-test-keep.zip' );

		$this->mip->store->unarchive( $file );
		$this->mip->store->reset();
		$this->assertTrue( $this->mip->store->uninstall(), 'Removed once the archive is empty.' );
		foreach ( array( Mothball_Inactive_Plugins_Store::CACHE_OPTION, Mothball_Inactive_Plugins_Updates::OPTION, Mothball_Inactive_Plugins_Log::OPTION ) as $option ) {
			$this->assertFalse( Mothball_Inactive_Plugins_Store::get_shared_option( $option ), $option );
		}
		$this->assertSame( 'mothball-archive-keepthisname', Mothball_Inactive_Plugins_Store::get_shared_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION ), 'The folder name is kept.' );
		Mothball_Inactive_Plugins_Store::delete_shared_option( Mothball_Inactive_Plugins_Store::FOLDER_OPTION );
	}

	/**
	 * Header parsing matches core's get_plugin_data() for the same file.
	 *
	 * @return void
	 */
	public function test_headers_match_core() {
		$file = $this->make_plugin(
			'mip-test-headers',
			'4.5.6',
			false,
			array(
				'Update URI'        => 'https://example.com/mip-test-headers',
				'Requires PHP'      => '8.2',
				'Requires at least' => '6.5',
				'Network'           => 'true',
			)
		);
		$core = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
		$this->mip->store->archive( $file );
		$parsed = $this->mip->store->get_plugins()[ $file ]['data'];
		foreach ( array_keys( Mothball_Inactive_Plugins_Store::HEADERS ) as $field ) {
			$this->assertSame( $core[ $field ], $parsed[ $field ], $field );
		}
	}

	/**
	 * With file changes disabled (DISALLOW_FILE_MODS), nothing can be written and nothing is archived.
	 *
	 * @return void
	 */
	public function test_file_mods_disallowed() {
		$file = $this->make_plugin( 'mip-test-nomods' );
		add_filter( 'file_mod_allowed', '__return_false' );

		$can = $this->mip->store->can_write();
		$this->assertWPError( $can );
		$this->assertSame( 'mothball_inactive_plugins_file_mods', $can->get_error_code() );
		$this->assertSame( 'mothball_inactive_plugins_file_mods', $this->mip->store->archive( $file )->get_error_code() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
		$this->assertDirectoryDoesNotExist( $this->archive_dir );
	}

	/**
	 * The archive folder gets index.php, .htaccess, web.config (IIS) and the Site Health access-check file.
	 *
	 * @return void
	 */
	public function test_guard_files() {
		$this->assertTrue( $this->mip->store->prepare() );
		foreach ( array( 'index.php', '.htaccess', 'web.config', Mothball_Inactive_Plugins_Store::ACCESS_CHECK_FILE ) as $name ) {
			$this->assertFileExists( $this->archive_dir . '/' . $name );
		}
		$this->assertStringContainsString( 'allowUnlisted="false"', $this->read_file( $this->archive_dir . '/web.config' ) );
		$this->assertStringContainsString( 'Require all denied', $this->read_file( $this->archive_dir . '/.htaccess' ) );
	}

	/**
	 * The web.config file is required like the other guards.
	 *
	 * @return void
	 */
	public function test_archive_refused_without_web_config() {
		$file = $this->make_plugin( 'mip-test-iis' );
		wp_mkdir_p( $this->archive_dir . '/web.config' );

		$result = $this->mip->store->archive( $file );
		$this->assertWPError( $result );
		$this->assertSame( 'mothball_inactive_plugins_guard', $result->get_error_code() );
		$this->assertStringContainsString( 'web.config', $result->get_error_message() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
	}

	/**
	 * Archiving records when the plugin was archived.
	 *
	 * @return void
	 */
	public function test_archived_time() {
		$file   = $this->make_plugin( 'mip-test-when' );
		$before = time();
		$this->assertTrue( $this->mip->store->archive( $file ) );
		$when = $this->mip->store->archived_time( $file );
		$this->assertGreaterThanOrEqual( $before, $when );
		$this->assertLessThanOrEqual( time(), $when );
		$this->assertSame( $when, get_site_option( Mothball_Inactive_Plugins_Store::CACHE_OPTION )[ $file ]['archived'] );
		$this->assertSame( 0, $this->mip->store->archived_time( 'mip-test-none/mip-test-none.php' ) );
	}

	/**
	 * Zip names must be valid; in a zip with several plugin files the main one is <slug>/<slug>.php, else the first alphabetically.
	 *
	 * @return void
	 */
	public function test_read_zip_name_and_main_file() {
		$bad = $this->mip->store->read_zip( $this->archive_dir . '/x.zip', '../evil' );
		$this->assertSame( 'mothball_inactive_plugins_bad_zip', is_wp_error( $bad ) ? $bad->get_error_code() : '' );

		$path = $this->zip_with(
			'mip-test-sort',
			array(
				'aaa.php'           => $this->plugin_code( 'mip-test-sort-aaa', '1.0' ),
				'mip-test-sort.php' => $this->plugin_code( 'mip-test-sort', '2.0' ),
				'zzz.php'           => "<?php\n// No header.\n",
			)
		);
		$read = $this->mip->store->read_zip( $path );
		$this->assertSame( 'mip-test-sort/mip-test-sort.php', is_array( $read ) ? $read['file'] : $read->get_error_message() );

		$path = $this->zip_with(
			'mip-test-sort2',
			array(
				'bbb.php' => $this->plugin_code( 'mip-test-sort2-bbb', '1.0' ),
				'aaa.php' => $this->plugin_code( 'mip-test-sort2-aaa', '1.0' ),
			)
		);
		$read = $this->mip->store->read_zip( $path );
		$this->assertSame( 'mip-test-sort2/aaa.php', is_array( $read ) ? $read['file'] : $read->get_error_message() );
	}

	/**
	 * A plugin that is a symbolic link, or that contains one, is not archived, and nothing moves.
	 *
	 * @return void
	 */
	public function test_symbolic_links_are_not_archived() {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Symbolic links are not tested on Windows.' );
		}
		$target = get_temp_dir() . 'mip-test-link-target';
		$this->remove_path( $target );
		wp_mkdir_p( $target );
		$this->created[] = $target;
		$this->write_file( $target . '/mip-test-link.php', $this->plugin_code( 'mip-test-link', '1.0' ) );

		$link   = WP_PLUGIN_DIR . '/mip-test-link';
		$inside = WP_PLUGIN_DIR . '/mip-test-inlink/includes/linked';
		$file   = $this->make_plugin( 'mip-test-inlink' );
		$this->assertTrue( symlink( $target, $link ) );
		$this->assertTrue( symlink( $target, $inside ) );
		try {
			wp_clean_plugins_cache( false );
			$this->mip->store->reset();

			$result = $this->mip->store->archive( 'mip-test-link/mip-test-link.php' );
			$this->assertSame( 'The plugin is a symbolic link, so it is not archived.', is_wp_error( $result ) ? $result->get_error_message() : '' );
			$this->assertFileExists( $target . '/mip-test-link.php' );

			$result = $this->mip->store->archive( $file );
			$this->assertSame( 'The plugin contains a symbolic link, so it is not archived.', is_wp_error( $result ) ? $result->get_error_message() : '' );
			$this->assertFileExists( WP_PLUGIN_DIR . '/' . $file );
			$this->assertFileDoesNotExist( $this->archive_dir . '/mip-test-inlink.zip' );
		} finally {
			// Remove the links themselves first: a recursive delete would follow them.
			// wp_delete_file() unlinks, which removes a link, not what it points to.
			wp_delete_file( $link );
			wp_delete_file( $inside );
		}
	}

	/**
	 * Build a plugin folder zip with the given top-level files.
	 *
	 * @param string                $slug  Plugin folder.
	 * @param array<string, string> $files File contents keyed by name in the folder.
	 * @return string Path of the zip (removed in tear down).
	 */
	private function zip_with( $slug, $files ) {
		$path = get_temp_dir() . $slug . '.zip';
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addEmptyDir( $slug );
		foreach ( $files as $name => $content ) {
			$zip->addFromString( $slug . '/' . $name, $content );
		}
		$zip->close();
		$this->created[] = $path;
		return $path;
	}

	/**
	 * A plugin WordPress may not remove is not archived: nothing is written and all its files stay.
	 *
	 * @return void
	 */
	public function test_archive_refuses_undeletable_plugin() {
		if ( 'Windows' === PHP_OS_FAMILY || ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) ) {
			$this->markTestSkipped( 'Needs a user that folder permissions apply to (not root, not Windows).' );
		}
		global $wp_filesystem;
		$file = $this->make_plugin( 'mip-test-locked' );
		$dir  = WP_PLUGIN_DIR . '/mip-test-locked';

		// An empty folder that can't be written to can still be removed; one with something in it can't.
		$wp_filesystem->chmod( $dir . '/includes/empty', 0555 );
		$wp_filesystem->chmod( $dir . '/includes', 0555 );
		$result = $this->mip->store->archive( $file );
		$wp_filesystem->chmod( $dir . '/includes', 0755 );

		$this->assertSame( 'mothball_inactive_plugins_not_deletable', is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertStringContainsString( 'mip-test-locked/includes,', is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertFileExists( $dir . '/includes/helper.php' );
		$this->assertFileExists( $dir . '/mip-test-locked.php' );
		$this->assertSame( array(), glob( $this->archive_dir . '/*.zip*' ) );
		$this->assertFalse( $this->mip->store->is_archived( $file ) );

		$this->assertTrue( $this->mip->store->archive( $file ) );
		$this->assertDirectoryDoesNotExist( $dir );
	}
}
