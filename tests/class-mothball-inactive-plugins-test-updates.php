<?php
/**
 * Tests for Mothball_Inactive_Plugins_Updates: finding, counting and applying updates to archived plugins.
 *
 * @package mothball-inactive-plugins
 */

/**
 * Updates tests.
 */
class Mothball_Inactive_Plugins_Test_Updates extends Mothball_Inactive_Plugins_TestCase {

	/**
	 * Archive a dummy plugin.
	 *
	 * @param string                $slug    Slug.
	 * @param string                $version Version.
	 * @param array<string, string> $headers Extra headers.
	 * @return string Plugin basename.
	 */
	private function archived( $slug, $version = '1.0', $headers = array() ) {
		$file = $this->make_plugin( $slug, $version, false, $headers );
		$this->assertTrue( $this->mip->store->archive( $file ) );
		return $file;
	}

	/**
	 * The check runs with core's update-check events, at core's intervals; a change in the archive re-checks.
	 *
	 * @return void
	 */
	public function test_check_follows_core_schedule() {
		$file = $this->archived( 'mip-test-upd' );
		$this->fake_api(
			array(
				$file => array(
					'slug'        => 'mip-test-upd',
					'new_version' => '2.0',
					'package'     => 'https://example.com/mip-test-upd.zip',
				),
			),
			$calls
		);
		$updates = $this->mip->updates;
		$this->assertSame( 20, has_action( 'wp_update_plugins', array( $updates, 'scheduled_check' ) ) );
		$this->assertSame( 20, has_action( 'load-plugins.php', array( $updates, 'scheduled_check' ) ) );
		$this->assertSame( 20, has_action( 'load-update-core.php', array( $updates, 'updates_screen_check' ) ) );

		$updates->scheduled_check();
		$this->assertSame( 1, $calls );
		$this->assertSame( '2.0', $updates->get_update( $file )->new_version );

		// Checked just now: neither the next scheduled check nor the Updates screen asks again.
		$updates->scheduled_check();
		$updates->updates_screen_check();
		$this->assertSame( 1, $calls );

		// The Updates screen asks again after a minute, as core does.
		$saved            = get_site_option( Mothball_Inactive_Plugins_Updates::OPTION );
		$saved['checked'] = time() - 2 * MINUTE_IN_SECONDS;
		update_site_option( Mothball_Inactive_Plugins_Updates::OPTION, $saved );
		$updates->updates_screen_check();
		$this->assertSame( 2, $calls );

		// Archiving another plugin changes what is archived: checked at once.
		$this->archived( 'mip-test-upd2' );
		$updates->scheduled_check();
		$this->assertSame( 3, $calls );
	}

	/**
	 * Archiving and unarchiving clear core's plugin update data, so core checks again.
	 *
	 * @return void
	 */
	public function test_archive_and_unarchive_refresh_core_updates() {
		$file = $this->make_plugin( 'mip-test-refresh' );
		$this->fake_api( array(), $calls );

		set_site_transient( 'update_plugins', (object) array( 'last_checked' => time() ) );
		$this->mip->store->archive( $file );
		$this->assertFalse( get_site_transient( 'update_plugins' ) );

		set_site_transient( 'update_plugins', (object) array( 'last_checked' => time() ) );
		$this->mip->store->unarchive( $file );
		$this->assertFalse( get_site_transient( 'update_plugins' ) );
	}

	/**
	 * An update not newer than the archived version is not offered.
	 *
	 * @return void
	 */
	public function test_older_or_same_version_is_ignored() {
		$file = $this->archived( 'mip-test-same', '2.0' );
		$this->fake_api(
			array(
				$file => array(
					'new_version' => '2.0',
					'package'     => 'https://example.com/x.zip',
				),
			),
			$calls
		);
		$this->mip->updates->check();
		$this->assertNull( $this->mip->updates->get_update( $file ) );
	}

	/**
	 * A plugin whose Update URI names another host is neither sent to WordPress.org nor
	 * passed to core's update_plugins_{hostname} filter: archived, it gets no update.
	 *
	 * @return void
	 */
	public function test_other_hosts_not_checked() {
		$file  = $this->archived( 'mip-test-third', '1.0', array( 'Update URI' => 'https://updates.example.com/mip-test-third' ) );
		$asked = 0;
		$this->fake_api( array(), $calls );
		add_filter(
			'update_plugins_updates.example.com',
			function () use ( &$asked ) {
				++$asked;
				return array(
					'version' => '1.5',
					'package' => 'https://updates.example.com/mip-test-third-1.5.zip',
				);
			}
		);

		$this->mip->updates->check();
		$this->assertSame( 0, $calls, 'Not sent to WordPress.org.' );
		$this->assertSame( 0, $asked, 'The other host is not asked.' );
		$this->assertNull( $this->mip->updates->get_update( $file ) );
	}

	/**
	 * An Update URI that names no host (`Update URI: false` asks for no updates) keeps the plugin
	 * out of the WordPress.org check; plugins without one, or with a WordPress.org one, are sent.
	 *
	 * @return void
	 */
	public function test_update_uri_without_host_not_checked() {
		$none  = $this->archived( 'mip-test-noupdates', '1.0', array( 'Update URI' => 'false' ) );
		$wporg = $this->archived( 'mip-test-wporg', '1.0', array( 'Update URI' => 'https://wordpress.org/plugins/mip-test-wporg/' ) );
		$plain = $this->archived( 'mip-test-plain' );
		$sent  = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$sent ) {
				if ( Mothball_Inactive_Plugins_Updates::API_URL === $url ) {
					$sent = array_keys( json_decode( $args['body']['plugins'], true )['plugins'] );
				}
				return $pre;
			},
			5,
			3
		);
		$this->fake_api( array(), $calls );

		$this->mip->updates->check();
		$this->assertSame( 1, $calls );
		sort( $sent );
		$this->assertSame( array( $plain, $wporg ), $sent );
		$this->assertNotContains( $none, $sent );
	}

	/**
	 * Only packages from downloads.wordpress.org are installed, even if a filter adds another.
	 *
	 * @return void
	 */
	public function test_upgrade_only_from_wporg() {
		$this->assertTrue( Mothball_Inactive_Plugins_Updates::is_wporg_package( 'https://downloads.wordpress.org/plugin/hello-dolly.1.7.2.zip' ) );
		$this->assertFalse( Mothball_Inactive_Plugins_Updates::is_wporg_package( 'http://downloads.wordpress.org/plugin/hello-dolly.zip' ) );
		$this->assertFalse( Mothball_Inactive_Plugins_Updates::is_wporg_package( 'https://downloads.wordpress.org.example.com/x.zip' ) );
		$this->assertFalse( Mothball_Inactive_Plugins_Updates::is_wporg_package( get_temp_dir() . 'x.zip' ) );

		$file = $this->archived( 'mip-test-elsewhere', '1.0' );
		$zip  = $this->archive_dir . '/mip-test-elsewhere.zip';
		$md5  = md5_file( $zip );
		$this->fake_api( array(), $calls );
		add_filter(
			'mothball_inactive_plugins_updates',
			fn( $response ) => $response + array(
				$file => (object) array(
					'plugin'      => $file,
					'slug'        => 'mip-test-elsewhere',
					'new_version' => '2.0',
					'package'     => 'https://example.com/mip-test-elsewhere.2.0.zip',
				),
			)
		);
		$this->mip->updates->check();

		$this->assertSame( 'mothball_inactive_plugins_not_wporg', $this->mip->updates->upgrade( $file )->get_error_code() );
		$this->assertSame( $md5, md5_file( $zip ) );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/mip-test-elsewhere' );
	}

	/**
	 * Archived updates are added to the admin Updates counts and title.
	 *
	 * @return void
	 */
	public function test_update_counts_include_archived() {
		$this->login_admin();
		$file = $this->archived( 'mip-test-count' );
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

		$data = wp_get_update_data();
		$this->assertSame( 1, $data['counts']['plugins'] );
		$this->assertSame( 1, $data['counts']['total'] );
		$this->assertStringContainsString( '1 Plugin Update', $data['title'] );
	}

	/**
	 * Updating: the new version is installed from the package and archived in place of the old zip. Never activated.
	 *
	 * @return void
	 */
	public function test_upgrade_round_trip() {
		$file    = $this->archived( 'mip-test-up', '1.0' );
		$package = 'https://downloads.wordpress.org/plugin/mip-test-up.2.0.zip';
		$this->serve_package( $package, $this->make_package( 'mip-test-up', '2.0', get_temp_dir() . 'mip-test-up-2.0.zip' ) );
		$this->fake_api(
			array(
				$file => array(
					'slug'        => 'mip-test-up',
					'new_version' => '2.0',
					'package'     => $package,
				),
			),
			$calls
		);
		$this->mip->updates->check();

		$result = $this->mip->updates->upgrade( $file );

		$this->assertSame( $file, $result );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/mip-test-up' );
		$this->mip->store->reset();
		$this->assertSame( '2.0', $this->mip->store->get_plugins()[ $file ]['data']['Version'] );
		$this->assertNull( $this->mip->updates->get_update( $file ) );
		$this->assertFalse( is_plugin_active( $file ) );
		$this->assertSame( array( 'mip-test-up.zip' ), array_values( preg_grep( '/\.zip/', scandir( $this->archive_dir ) ) ) );
	}

	/**
	 * A failed update leaves the archived copy as it was and nothing in the plugins folder.
	 *
	 * @return void
	 */
	public function test_upgrade_failure_keeps_archive() {
		$file = $this->archived( 'mip-test-fail', '1.0' );
		$zip  = $this->archive_dir . '/mip-test-fail.zip';
		$md5  = md5_file( $zip );
		// Not a zip: the install fails. Core deletes the "downloaded" file afterwards.
		$broken = get_temp_dir() . 'mip-test-broken.zip';
		$this->write_file( $broken, 'not a zip' );
		$this->serve_package( 'https://downloads.wordpress.org/plugin/mip-test-fail.2.0.zip', $broken );
		$this->fake_api(
			array(
				$file => array(
					'new_version' => '2.0',
					'package'     => 'https://downloads.wordpress.org/plugin/mip-test-fail.2.0.zip',
				),
			),
			$calls
		);
		$this->mip->updates->check();

		$result = $this->mip->updates->upgrade( $file );

		$this->assertWPError( $result );
		$this->assertSame( $md5, md5_file( $zip ) );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/mip-test-fail' );
		$this->assertNotNull( $this->mip->updates->get_update( $file ), 'The update is still offered.' );
	}

	/**
	 * Without an update there is nothing to do.
	 *
	 * @return void
	 */
	public function test_upgrade_without_update() {
		$file = $this->archived( 'mip-test-noup' );
		$this->assertSame( 'mothball_inactive_plugins_no_update', $this->mip->updates->upgrade( $file )->get_error_code() );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/mip-test-noup' );
	}

	/**
	 * An update is not installed over a plugin of the same name in the plugins folder.
	 *
	 * @return void
	 */
	public function test_upgrade_refuses_when_target_exists() {
		$file = $this->archived( 'mip-test-busy', '1.0' );
		$this->fake_api(
			array(
				$file => array(
					'new_version' => '2.0',
					'package'     => 'https://downloads.wordpress.org/plugin/mip-test-busy.2.0.zip',
				),
			),
			$calls
		);
		$this->mip->updates->check();
		$this->make_plugin( 'mip-test-busy', '5.0' );

		$this->assertSame( 'mothball_inactive_plugins_target_exists', $this->mip->updates->upgrade( $file )->get_error_code() );
		$this->assertStringContainsString( 'Version: 5.0', $this->read_file( WP_PLUGIN_DIR . '/' . $file ) );
		$this->assertFileExists( $this->archive_dir . '/mip-test-busy.zip' );
	}

	/**
	 * An updated plugin keeps the date it was first archived.
	 *
	 * @return void
	 */
	public function test_update_keeps_archive_date() {
		$file                       = $this->archived( 'mip-test-olddate', '1.0' );
		$cache                      = get_site_option( Mothball_Inactive_Plugins_Store::CACHE_OPTION );
		$cache[ $file ]['archived'] = 1000000000;
		update_site_option( Mothball_Inactive_Plugins_Store::CACHE_OPTION, $cache );
		$this->mip->store->reset();

		$package = 'https://downloads.wordpress.org/plugin/mip-test-olddate.2.0.zip';
		$this->serve_package( $package, $this->make_package( 'mip-test-olddate', '2.0', get_temp_dir() . 'mip-test-olddate-2.0.zip' ) );
		$this->fake_api(
			array(
				$file => array(
					'slug'        => 'mip-test-olddate',
					'new_version' => '2.0',
					'package'     => $package,
				),
			),
			$calls
		);
		$this->mip->updates->check();
		$this->assertSame( $file, $this->mip->updates->upgrade( $file ) );

		$this->mip->store->reset();
		$this->assertSame( '2.0', $this->mip->store->get_plugins()[ $file ]['data']['Version'] );
		$this->assertSame( 1000000000, $this->mip->store->archived_time( $file ) );
	}

	/**
	 * A failed, refused or unreadable answer from WordPress.org finds no updates.
	 *
	 * @return void
	 */
	public function test_bad_api_answers_find_nothing() {
		$file    = $this->archived( 'mip-test-badapi' );
		$answers = array(
			new WP_Error( 'http_request_failed', 'No network.' ),
			array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 500,
					'message' => 'Error',
				),
				'cookies'  => array(),
				'filename' => null,
			),
			array(
				'headers'  => array(),
				'body'     => 'not JSON',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			),
		);
		foreach ( $answers as $i => $answer ) {
			add_filter( 'pre_http_request', fn() => $answer );
			$this->mip->updates->check();
			remove_all_filters( 'pre_http_request' );
			$this->assertSame( array(), $this->mip->updates->get_updates(), "Answer $i." );
			$this->assertNull( $this->mip->updates->get_update( $file ) );
		}
	}

	/**
	 * A failed download stops Update now: the error says the archived copy is unchanged and gives
	 * the download's reason (core's installer reports it through the skin, not as a WP_Error).
	 *
	 * @return void
	 */
	public function test_upgrade_download_error() {
		$file    = $this->archived( 'mip-test-dlfail' );
		$zip     = $this->archive_dir . '/mip-test-dlfail.zip';
		$md5     = md5_file( $zip );
		$package = 'https://downloads.wordpress.org/plugin/mip-test-dlfail.2.0.zip';
		$this->fake_api(
			array(
				$file => array(
					'new_version' => '2.0',
					'package'     => $package,
				),
			),
			$calls
		);
		$this->mip->updates->check();
		add_filter( 'upgrader_pre_download', fn() => new WP_Error( 'mip_test_download', 'Download failed.' ) );

		$result = $this->mip->updates->upgrade( $file );

		$this->assertSame( 'mothball_inactive_plugins_update_failed', is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertStringContainsString( 'Download failed.', is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $md5, md5_file( $zip ) );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/mip-test-dlfail' );
	}

	/**
	 * If the new version installs but can't be archived again (here, it holds a second plugin),
	 * it is left inactive in the plugins folder, the error says so, and the old zip and the update stay.
	 *
	 * @return void
	 */
	public function test_upgrade_rearchive_failure() {
		$file    = $this->archived( 'mip-test-rearch' );
		$zip     = $this->archive_dir . '/mip-test-rearch.zip';
		$md5     = md5_file( $zip );
		$package = 'https://downloads.wordpress.org/plugin/mip-test-rearch.2.0.zip';
		$path    = get_temp_dir() . 'mip-test-rearch-2.0.zip';
		$new     = new ZipArchive();
		$new->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$new->addEmptyDir( 'mip-test-rearch' );
		$new->addFromString( 'mip-test-rearch/mip-test-rearch.php', $this->plugin_code( 'mip-test-rearch', '2.0' ) );
		$new->addFromString( 'mip-test-rearch/mip-test-rearch-b.php', $this->plugin_code( 'mip-test-rearch-b', '2.0' ) );
		$new->close();
		$this->created[] = $path;
		$this->serve_package( $package, $path );
		$this->fake_api(
			array(
				$file => array(
					'new_version' => '2.0',
					'package'     => $package,
				),
			),
			$calls
		);
		$this->mip->updates->check();

		$result = $this->mip->updates->upgrade( $file );

		$this->assertSame( 'mothball_inactive_plugins_rearchive_failed', is_wp_error( $result ) ? $result->get_error_code() : '' );
		$message = is_wp_error( $result ) ? $result->get_error_message() : '';
		$this->assertStringContainsString( 'left (inactive) in the plugins folder', $message );
		$this->assertStringContainsString( 'Its folder also holds mip-test-rearch/mip-test-rearch-b.php', $message );
		$this->assertFileExists( WP_PLUGIN_DIR . '/mip-test-rearch/mip-test-rearch.php' );
		$this->assertFalse( is_plugin_active( $file ) );
		$this->assertSame( $md5, md5_file( $zip ) );
		$this->assertNotNull( $this->mip->updates->get_update( $file ), 'The update is still offered.' );
	}
}
