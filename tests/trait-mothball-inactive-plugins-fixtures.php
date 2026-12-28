<?php
/**
 * Shared fixtures for Mothball Inactive Plugins tests.
 *
 * @package mothball-inactive-plugins
 */

/**
 * Dummy plugins, a test archive folder, an admin user and request helpers.
 *
 * Tests never touch real plugins: they create their own under a `mip-test-` prefix
 * and the archive folder is `mip-test-archive`.
 */
trait Mothball_Inactive_Plugins_Fixtures {

	/**
	 * Mothball Inactive Plugins instance under test.
	 *
	 * @var Mothball_Inactive_Plugins
	 */
	protected $mip;

	/**
	 * Archive folder used by the tests. Empty until set up has set it.
	 *
	 * @var string
	 */
	protected $archive_dir = '';

	/**
	 * Paths created by the test, removed in tear down.
	 *
	 * @var string[]
	 */
	protected $created = array();

	/**
	 * Set up: test archive folder, filesystem, Plugins screen and a fresh instance.
	 *
	 * @return void
	 */
	protected function mip_set_up() {
		add_filter( 'mothball_inactive_plugins_folder', fn() => 'mip-test-archive' );
		add_filter( 'filesystem_method', fn() => 'direct' );
		WP_Filesystem();

		$this->archive_dir = WP_CONTENT_DIR . '/mip-test-archive';
		$this->remove_path( $this->archive_dir );
		delete_site_option( Mothball_Inactive_Plugins_Store::CACHE_OPTION );
		delete_option( Mothball_Inactive_Plugins_Store::CACHE_OPTION );
		delete_site_option( Mothball_Inactive_Plugins_Updates::OPTION );
		delete_option( Mothball_Inactive_Plugins_Updates::OPTION );
		delete_site_option( Mothball_Inactive_Plugins_Log::OPTION );
		delete_option( Mothball_Inactive_Plugins_Log::OPTION );
		delete_site_transient( 'update_plugins' );

		// Core checks for its own updates after an upgrade; tests have no network.
		remove_action( 'upgrader_process_complete', 'wp_version_check', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_plugins', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_themes', 10 );
		remove_action( 'upgrader_process_complete', array( 'Language_Pack_Upgrader', 'async_upgrade' ), 20 );

		set_current_screen( 'plugins' );
		$this->mip = new Mothball_Inactive_Plugins();
		wp_clean_plugins_cache( false );
	}

	/**
	 * Tear down: remove dummy plugins, the archive folder and request data.
	 *
	 * @return void
	 */
	protected function mip_tear_down() {
		foreach ( $this->created as $path ) {
			$this->remove_path( $path );
		}
		foreach ( glob( WP_PLUGIN_DIR . '/mip-test-*' ) as $path ) {
			$this->remove_path( $path );
		}
		// Set up can fail before it sets the archive folder (e.g. a broken test install): nothing to remove then.
		if ( '' !== $this->archive_dir ) {
			$this->remove_path( $this->archive_dir );
		}
		$this->created = array();
		$_GET          = array();
		$_POST         = array();
		$_REQUEST      = array();
		wp_clean_plugins_cache( false );
		set_current_screen( 'front' );
	}

	/**
	 * Create a dummy plugin in the plugins folder.
	 *
	 * @param string                $slug    Folder (or file, without .php) name; must start with mip-test-.
	 * @param string                $version Version header.
	 * @param bool                  $single  Single-file plugin.
	 * @param array<string, string> $headers Extra headers (header name => value).
	 * @return string Plugin basename.
	 */
	protected function make_plugin( $slug, $version = '1.0', $single = false, $headers = array() ) {
		$code = $this->plugin_code( $slug, $version, $headers );
		if ( $single ) {
			$this->write_file( WP_PLUGIN_DIR . '/' . $slug . '.php', $code );
			$file = $slug . '.php';
		} else {
			$dir = WP_PLUGIN_DIR . '/' . $slug;
			wp_mkdir_p( $dir . '/includes/empty' );
			$this->write_file( $dir . '/' . $slug . '.php', $code );
			$this->write_file( $dir . '/readme.txt', "=== $slug ===\n" );
			$this->write_file( $dir . '/includes/helper.php', "<?php\n// Helper.\n" );
			$file = $slug . '/' . $slug . '.php';
		}
		wp_clean_plugins_cache( false );
		$this->mip->store->reset();
		return $file;
	}

	/**
	 * Add a second plugin file to a dummy folder plugin made by make_plugin() (a folder holding two plugins).
	 *
	 * @param string $slug Folder of the existing dummy plugin.
	 * @param string $name File name of the added plugin, without .php.
	 * @return string Basename of the added plugin.
	 */
	protected function add_plugin_file( $slug, $name ) {
		$this->write_file( WP_PLUGIN_DIR . '/' . $slug . '/' . $name . '.php', $this->plugin_code( $name, '1.0' ) );
		wp_clean_plugins_cache( false );
		$this->mip->store->reset();
		return $slug . '/' . $name . '.php';
	}

	/**
	 * Main file code of a dummy plugin.
	 *
	 * @param string                $slug    Plugin slug.
	 * @param string                $version Version.
	 * @param array<string, string> $headers Extra headers.
	 * @return string
	 */
	protected function plugin_code( $slug, $version, $headers = array() ) {
		$lines = "<?php\n/**\n * Plugin Name: Test $slug\n * Version: $version\n * Description: Dummy plugin for Mothball Inactive Plugins tests.\n";
		foreach ( $headers as $name => $value ) {
			$lines .= " * $name: $value\n";
		}
		return $lines . " */\n";
	}

	/**
	 * Build a zip of a plugin folder outside the plugins folder (e.g. an update package).
	 *
	 * @param string $slug    Plugin slug.
	 * @param string $version Version.
	 * @param string $path    Zip to create.
	 * @return string The zip path.
	 */
	protected function make_package( $slug, $version, $path ) {
		$zip = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addEmptyDir( $slug );
		$zip->addFromString( $slug . '/' . $slug . '.php', $this->plugin_code( $slug, $version ) );
		$zip->addFromString( $slug . '/readme.txt', "=== $slug $version ===\n" );
		$zip->close();
		$this->created[] = $path;
		return $path;
	}

	/**
	 * Log in as an administrator (a super admin on multisite).
	 *
	 * @return int User ID.
	 */
	protected function login_admin() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		wp_set_current_user( $user );
		return $user;
	}

	/**
	 * Turn redirects into Mothball_Inactive_Plugins_Redirect_Exception (whose message is the location).
	 *
	 * @return void
	 */
	protected function expect_redirect() {
		add_filter(
			'wp_redirect',
			function ( $location ): never {
				throw new Mothball_Inactive_Plugins_Redirect_Exception( esc_url_raw( (string) $location ) );
			}
		);
	}

	/**
	 * Notices queued for the current user.
	 *
	 * @return array<int, array<string, string>>
	 */
	protected function queued_notices() {
		$notices = get_transient( 'mothball_inactive_plugins_notice_' . get_current_user_id() );
		return is_array( $notices ) ? $notices : array();
	}

	/**
	 * Fake WordPress.org update API answers. As the real one does, it lists the plugins it was
	 * asked about that have no update under 'no_update', except those WordPress.org doesn't have.
	 *
	 * @param array<string, array<string, mixed>> $plugins Update data keyed by plugin basename (as the API's 'plugins').
	 * @param int                                 $calls Set to the number of API requests made.
	 * @param string[]                            $unlisted Basenames WordPress.org doesn't have (closed, or never there): in neither list.
	 * @return void
	 */
	protected function fake_api( $plugins, &$calls, $unlisted = array() ) {
		$calls = 0;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $plugins, &$calls, $unlisted ) {
				if ( Mothball_Inactive_Plugins_Updates::API_URL !== $url ) {
					return $pre;
				}
				++$calls;
				$asked = json_decode( $args['body']['plugins'], true )['plugins'];
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode(
						array(
							'plugins'   => $plugins,
							'no_update' => array_diff_key( $asked, $plugins, array_flip( $unlisted ) ),
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/**
	 * Save WordPress.org's answer about the installed plugins, as core does after its own update check.
	 *
	 * @param string[] $unlisted Basenames the answer does not mention.
	 * @return void
	 */
	protected function core_checked( $unlisted = array() ) {
		$plugins = get_plugins();
		set_site_transient(
			'update_plugins',
			(object) array(
				'last_checked' => time(),
				'checked'      => wp_list_pluck( $plugins, 'Version' ),
				'response'     => array(),
				'no_update'    => array_diff_key( $plugins, array_flip( $unlisted ) ) + array( 'mip-test-listed/x.php' => new stdClass() ),
			)
		);
	}

	/**
	 * Fake WordPress.org plugin directory answers.
	 *
	 * @param array<string, array<string, mixed>|int|WP_Error> $answers Answer by slug: the 404 body of a closed plugin, another status code, or an error. A slug not given is "Plugin not found.".
	 * @param string[]                                         $slugs   Set to the slugs asked for, in order.
	 * @return void
	 */
	protected function fake_directory( $answers, &$slugs ) {
		$slugs = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answers, &$slugs ) {
				if ( ! str_starts_with( $url, Mothball_Inactive_Plugins_Updates::INFO_URL ) ) {
					return $pre;
				}
				wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$slug    = $query['request']['slug'];
				$slugs[] = $slug;
				$answer  = $answers[ $slug ] ?? array( 'error' => 'Plugin not found.' );
				if ( is_wp_error( $answer ) ) {
					return $answer;
				}
				return array(
					'headers'  => array(),
					'body'     => is_int( $answer ) ? '{}' : wp_json_encode( $answer ),
					'response' => array(
						'code'    => is_int( $answer ) ? $answer : 404,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/**
	 * The plugin directory's answer for a closed plugin made by make_plugin().
	 *
	 * @param string $slug   Slug.
	 * @param string $reason Reason code; empty for a closure without one.
	 * @return array<string, mixed>
	 */
	protected function closed_answer( $slug, $reason = 'security-issue' ) {
		return array(
			'error'       => 'closed',
			'name'        => "Test $slug",
			'slug'        => $slug,
			'closed'      => true,
			'closed_date' => '2026-01-30',
			'reason'      => '' === $reason ? false : $reason,
			'reason_text' => '' === $reason ? false : 'Reason text',
		);
	}

	/**
	 * Serve a local zip for a WordPress.org package URL, so core's installer needs no network.
	 *
	 * @param string $url  Package URL on downloads.wordpress.org.
	 * @param string $path Local zip (core deletes it after the install).
	 * @return void
	 */
	protected function serve_package( $url, $path ) {
		add_filter(
			'upgrader_pre_download',
			fn( $reply, $package ) => $package === $url ? $path : $reply,
			10,
			2
		);
	}

	/**
	 * Remove a file or folder.
	 *
	 * @param string $path Path.
	 * @return void
	 */
	protected function remove_path( $path ) {
		global $wp_filesystem;
		if ( file_exists( $path ) || is_link( $path ) ) {
			$wp_filesystem->delete( $path, true );
		}
	}

	/**
	 * Write a file through the WordPress filesystem.
	 *
	 * @param string $path    Path.
	 * @param string $content Content.
	 * @return void
	 */
	protected function write_file( $path, $content ) {
		global $wp_filesystem;
		$wp_filesystem->put_contents( $path, $content, FS_CHMOD_FILE );
	}

	/**
	 * Read a file through the WordPress filesystem.
	 *
	 * @param string $path Path.
	 * @return string|false
	 */
	protected function read_file( $path ) {
		global $wp_filesystem;
		return $wp_filesystem->get_contents( $path );
	}
}
