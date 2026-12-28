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

	/**
	 * When WordPress.org can't be reached, updates already found stay, and the next try waits:
	 * an hour, or a minute on the Updates screen.
	 *
	 * @return void
	 */
	public function test_failed_check_keeps_updates() {
		$file = $this->archived( 'mip-test-keep' );
		$this->fake_api(
			array(
				$file => array(
					'new_version' => '2.0',
					'package'     => 'https://downloads.wordpress.org/plugin/mip-test-keep.2.0.zip',
				),
			),
			$calls
		);
		$updates = $this->mip->updates;
		$updates->check();
		$good = $this->saved( 'checked' );
		remove_all_filters( 'pre_http_request' );

		$tries = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$tries ) {
				++$tries;
				return new WP_Error( 'http_request_failed', 'No network.' );
			}
		);
		$updates->check();
		$this->assertSame( 1, $tries );
		$this->assertSame( '2.0', $updates->get_update( $file )->new_version, 'The update found before is kept.' );
		$this->assertSame( $good, $this->saved( 'checked' ), 'A failed check is not a check.' );

		// Not asked again at once, even when the archive has changed.
		$this->archived( 'mip-test-keep2' );
		$updates->scheduled_check();
		$updates->updates_screen_check();
		$this->assertSame( 1, $tries );

		$this->save( 'failed', time() - 2 * MINUTE_IN_SECONDS );
		$updates->scheduled_check();
		$this->assertSame( 1, $tries );
		$updates->updates_screen_check();
		$this->assertSame( 2, $tries );

		$this->save( 'failed', time() - 2 * HOUR_IN_SECONDS );
		$updates->scheduled_check();
		$this->assertSame( 3, $tries );

		// A good answer ends it, and here says there is no update any more.
		remove_all_filters( 'pre_http_request' );
		$this->fake_api( array(), $calls );
		$this->save( 'failed', time() - 2 * HOUR_IN_SECONDS );
		$updates->scheduled_check();
		$this->assertSame( 0, $this->saved( 'failed' ) );
		$this->assertNull( $updates->get_update( $file ) );
	}

	/**
	 * Only plugins WordPress.org's update answer does not mention are looked up, once a day; a closed one is reported.
	 *
	 * @return void
	 */
	public function test_closed_plugin_found() {
		$fine   = $this->archived( 'mip-test-fine' );
		$closed = $this->archived( 'mip-test-closed' );
		$own    = $this->archived( 'mip-test-own' );
		$this->fake_api( array(), $calls, array( $closed, $own ) );
		$this->fake_directory( array( 'mip-test-closed' => $this->closed_answer( 'mip-test-closed' ) ), $slugs );
		$updates = $this->mip->updates;

		$updates->scheduled_check();
		sort( $slugs );
		$this->assertSame( array( 'mip-test-closed', 'mip-test-own' ), $slugs );
		$this->assertSame( array( $closed ), array_keys( $updates->get_closed() ) );
		$this->assertArrayNotHasKey( $fine, $updates->get_closed() );
		$this->assertSame(
			array(
				'same'        => true,
				'name'        => 'Test mip-test-closed',
				'date'        => '2026-01-30',
				'reason'      => 'security-issue',
				'reason_text' => 'Reason text',
			),
			$updates->get_closed()[ $closed ]
		);

		$updates->scheduled_check();
		$this->assertCount( 2, $slugs, 'Not looked up again the same day.' );

		$lookups                    = $this->saved( 'lookups' );
		$lookups[ $closed ]['time'] = time() - 2 * DAY_IN_SECONDS;
		$this->save( 'lookups', $lookups );
		$updates->scheduled_check();
		$this->assertCount( 3, $slugs );

		// Reopened: the update answer mentions it again.
		remove_all_filters( 'pre_http_request' );
		$this->fake_api( array(), $calls, array( $own ) );
		$updates->check();
		$this->assertSame( array(), $updates->get_closed() );

		// Unarchived: no longer this plugin's business.
		remove_all_filters( 'pre_http_request' );
		$this->fake_api( array(), $calls, array( $closed, $own ) );
		$this->fake_directory( array( 'mip-test-closed' => $this->closed_answer( 'mip-test-closed' ) ), $slugs );
		$updates->check();
		$updates->look_up_unlisted();
		$this->assertCount( 1, $updates->get_closed() );
		$this->assertSame( $closed, $this->mip->store->unarchive( $closed ) );
		$this->assertSame( array(), $updates->get_closed() );
	}

	/**
	 * A failed or unreadable directory answer never reports a plugin closed, keeps what was known, and waits an hour.
	 *
	 * @return void
	 */
	public function test_failed_lookup_says_nothing() {
		$file    = $this->archived( 'mip-test-lookfail' );
		$updates = $this->mip->updates;
		foreach ( array( new WP_Error( 'http_request_failed', 'No network.' ), 503, 404 ) as $answer ) {
			$this->fake_api( array(), $calls, array( $file ) );
			$this->fake_directory( array( 'mip-test-lookfail' => $answer ), $slugs );
			$updates->check();
			$this->save( 'lookup_failed', 0 );
			$updates->look_up_unlisted();
			$this->assertSame( array(), $updates->get_closed() );
			$this->assertSame( array(), $this->saved( 'lookups' ) );
			$updates->look_up_unlisted();
			$this->assertCount( 1, $slugs, 'Not tried again at once.' );
			remove_all_filters( 'pre_http_request' );
		}

		$this->fake_directory( array( 'mip-test-lookfail' => $this->closed_answer( 'mip-test-lookfail' ) ), $slugs );
		$this->save( 'lookup_failed', time() - 2 * HOUR_IN_SECONDS );
		$updates->look_up_unlisted();
		$this->assertCount( 1, $updates->get_closed() );

		remove_all_filters( 'pre_http_request' );
		$this->fake_directory( array( 'mip-test-lookfail' => 503 ), $slugs );
		$lookups                  = $this->saved( 'lookups' );
		$lookups[ $file ]['time'] = 1;
		$this->save( 'lookups', $lookups );
		$updates->look_up_unlisted();
		$this->assertCount( 1, $slugs );
		$this->assertCount( 1, $updates->get_closed(), 'Still known to be closed.' );
	}

	/**
	 * At most five lookups per screen; the rest follow at the next one.
	 *
	 * @return void
	 */
	public function test_lookups_a_few_at_a_time() {
		$files = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$files[] = $this->archived( "mip-test-many$i" );
		}
		$this->fake_api( array(), $calls, $files );
		$this->fake_directory( array(), $slugs );
		$this->mip->updates->scheduled_check();
		$this->assertCount( 5, $slugs );
		$this->mip->updates->scheduled_check();
		$this->assertCount( 7, $slugs );
		$this->assertCount( 7, array_unique( $slugs ) );
		$this->mip->updates->scheduled_check();
		$this->assertCount( 7, $slugs );
		$this->assertSame( 1, $calls );
	}

	/**
	 * A closed plugin with another name may be an unrelated one, and the message says so.
	 * The date is left out when WordPress.org gives none; without a reason, the message says it could be a security issue.
	 *
	 * @return void
	 */
	public function test_closed_messages() {
		$file = $this->archived( 'mip-test-namesake' );
		$this->fake_api( array(), $calls, array( $file ) );
		$this->fake_directory( array( 'mip-test-namesake' => array( 'name' => 'Something &amp; Else' ) + $this->closed_answer( 'mip-test-namesake' ) ), $slugs );
		$this->mip->updates->scheduled_check();
		$closed = $this->mip->updates->get_closed()[ $file ];
		$this->assertFalse( $closed['same'] );
		$message = Mothball_Inactive_Plugins_Updates::closed_message( 'Mine', $closed );
		$this->assertStringContainsString( 'A plugin with this folder name, Something & Else, was closed on WordPress.org on January 30, 2026.', $message );
		$this->assertStringContainsString( 'If yours is a different plugin', $message );
		$this->assertStringNotContainsString( 'Mine', $message );

		$closed = array(
			'same'        => true,
			'name'        => 'Mine',
			'date'        => '',
			'reason'      => '',
			'reason_text' => '',
		);
		$this->assertSame( 'Mine has been closed on WordPress.org. WordPress.org has not made the reason public, so it could be a security issue. It gets no updates while it is closed.', Mothball_Inactive_Plugins_Updates::closed_message( 'Mine', $closed ) );
		$closed['reason']      = 'unknown';
		$closed['reason_text'] = 'Unknown';
		$this->assertSame( 'Mine has been closed on WordPress.org. WordPress.org has no reason on record, so it could have been a security issue. It gets no updates while it is closed.', Mothball_Inactive_Plugins_Updates::closed_message( 'Mine', $closed ) );
		$closed['same'] = false;
		$this->assertStringNotContainsString( 'security issue', Mothball_Inactive_Plugins_Updates::closed_message( 'Mine', $closed ) );
		$closed['same']        = true;
		$closed['reason']      = 'something-new';
		$closed['reason_text'] = 'Something new.';
		$this->assertStringContainsString( 'Reason: Something new. It gets', Mothball_Inactive_Plugins_Updates::closed_message( 'Mine', $closed ) );

		$this->assertSame( 'hello', Mothball_Inactive_Plugins_Updates::slug( 'hello.php' ) );
		$this->assertSame( 'folder', Mothball_Inactive_Plugins_Updates::slug( 'folder/main.php' ) );
	}

	/**
	 * One value of the saved check.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	private function saved( $key ) {
		return get_site_option( Mothball_Inactive_Plugins_Updates::OPTION )[ $key ];
	}

	/**
	 * Change one value of the saved check.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	private function save( $key, $value ) {
		$saved         = get_site_option( Mothball_Inactive_Plugins_Updates::OPTION );
		$saved[ $key ] = $value;
		update_site_option( Mothball_Inactive_Plugins_Updates::OPTION, $saved );
	}

	/**
	 * Installed plugins that WordPress.org's answer to core does not mention are looked up too, without
	 * another update check. A closed one stays reported when core's data is cleared, until an answer mentions it.
	 *
	 * @return void
	 */
	public function test_closed_installed_plugin_found() {
		$closed = $this->make_plugin( 'mip-test-iclosed' );
		$other  = $this->make_plugin( 'mip-test-iother', '1.0', false, array( 'Update URI' => 'https://updates.example.com/x' ) );
		$this->make_plugin( 'mip-test-ifine' );
		$this->fake_api( array(), $calls );
		$this->fake_directory( array( 'mip-test-iclosed' => $this->closed_answer( 'mip-test-iclosed' ) ), $slugs );
		$updates = $this->mip->updates;

		// Core has no answer yet, or one that mentions no plugin at all (unreadable): nothing to go on.
		$updates->look_up_unlisted();
		set_site_transient(
			'update_plugins',
			(object) array(
				'checked'   => array( $closed => '1.0' ),
				'response'  => array(),
				'no_update' => array(),
			)
		);
		$updates->look_up_unlisted();
		$this->assertSame( array(), $slugs );

		$this->core_checked( array( $closed, $other ) );
		$before = get_site_transient( 'update_plugins' );
		$updates->scheduled_check();
		$this->assertSame( array( 'mip-test-iclosed' ), $slugs );
		$this->assertSame( array( $closed ), array_keys( $updates->get_closed_installed() ) );
		$this->assertSame( array(), $updates->get_closed() );
		$this->assertSame( 0, $calls );
		$this->assertEquals( $before, get_site_transient( 'update_plugins' ), 'Core\'s data is only read.' );

		// Cleared (as archiving another plugin does), and after the archive has been checked: still known.
		delete_site_transient( 'update_plugins' );
		$this->archived( 'mip-test-iarch' );
		$updates->check();
		$this->assertCount( 1, $updates->get_closed_installed() );
		$this->assertCount( 1, $slugs );

		$this->core_checked();
		$this->assertSame( array(), $updates->get_closed_installed(), 'Reopened.' );
	}
}
