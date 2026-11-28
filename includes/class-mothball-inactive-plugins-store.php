<?php
/**
 * Mothball Inactive Plugins: the archive folder, its zips and the header cache.
 *
 * @package mothball-inactive-plugins
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Moves plugins between the plugins folder and zips in the archive folder.
 *
 * The zips are the source of truth. Their plugin headers are cached in a
 * (network) option so the Plugins screen never has to open them; the cache
 * is checked against the folder (names, sizes, times) and corrected.
 */
class Mothball_Inactive_Plugins_Store {

	/**
	 * Option holding the archive folder name, relative to the content folder.
	 */
	const FOLDER_OPTION = 'mothball_inactive_plugins_folder';

	/**
	 * File in the archive folder that the Site Health test requests over HTTP.
	 */
	const ACCESS_CHECK_FILE = 'access-check.txt';

	/**
	 * Start of the archive folder name. A random part is added the first time the
	 * folder is needed, so the address of an archived zip cannot be guessed.
	 */
	const DEFAULT_FOLDER = 'mothball-archive';

	/**
	 * Option holding the header cache.
	 */
	const CACHE_OPTION = 'mothball_inactive_plugins_plugins';

	/**
	 * Plugin headers read from an archived plugin's main file (as get_plugin_data()).
	 *
	 * @var array<string, string>
	 */
	const HEADERS = array(
		'Name'            => 'Plugin Name',
		'PluginURI'       => 'Plugin URI',
		'Version'         => 'Version',
		'Description'     => 'Description',
		'Author'          => 'Author',
		'AuthorURI'       => 'Author URI',
		'TextDomain'      => 'Text Domain',
		'DomainPath'      => 'Domain Path',
		'Network'         => 'Network',
		'RequiresWP'      => 'Requires at least',
		'RequiresPHP'     => 'Requires PHP',
		'UpdateURI'       => 'Update URI',
		'RequiresPlugins' => 'Requires Plugins',
	);

	/**
	 * Archived plugins, once synchronised with the folder in this request.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private $plugins = null;

	/**
	 * On multisite: IDs of the sites each plugin is active on, once read in this request.
	 *
	 * @var array<string, int[]>|null
	 */
	private $site_active = null;

	/**
	 * Archive folder name, relative to the content folder.
	 *
	 * The first call creates the name, `mothball-archive-` and 12 random letters
	 * and digits, and keeps it in the option, so the address of an archived zip
	 * cannot be guessed. A bad name (from the option or the filter) falls back to
	 * that stored random name, never to a predictable one.
	 *
	 * @return string
	 */
	public function get_folder() {
		$stored = get_site_option( self::FOLDER_OPTION, '' );
		$stored = is_string( $stored ) ? self::clean_folder( $stored ) : '';
		if ( '' === $stored ) {
			$stored = self::DEFAULT_FOLDER . '-' . strtolower( wp_generate_password( 12, false ) );
			update_site_option( self::FOLDER_OPTION, $stored );
		}

		/**
		 * Filters the archive folder name (relative to the content folder).
		 *
		 * @param string $folder Folder name. Default 'mothball-archive-' and 12 random letters and digits.
		 */
		$folder = self::clean_folder( (string) apply_filters( 'mothball_inactive_plugins_folder', $stored ) );
		return '' === $folder ? $stored : $folder;
	}

	/**
	 * A folder name if it is usable for the archive, otherwise ''.
	 *
	 * A single folder level, never one that climbs out of the content folder or is the plugins folder.
	 *
	 * @param string $folder Folder name.
	 * @return string
	 */
	private static function clean_folder( $folder ) {
		$folder = trim( str_replace( '\\', '/', $folder ), '/' );
		if ( '' === $folder || 0 !== validate_file( $folder ) || str_contains( $folder, '/' ) || 'plugins' === $folder ) {
			return '';
		}
		return $folder;
	}

	/**
	 * Full path of the archive folder (no trailing slash).
	 *
	 * @return string
	 */
	public function get_dir() {
		return self::content_dir() . '/' . $this->get_folder();
	}

	/**
	 * The content folder (no trailing slash), as the WordPress filesystem sees it.
	 *
	 * @return string
	 */
	public static function content_dir() {
		global $wp_filesystem;
		if ( $wp_filesystem instanceof WP_Filesystem_Direct ) {
			$dir = $wp_filesystem->wp_content_dir();
			if ( is_string( $dir ) ) {
				return untrailingslashit( $dir );
			}
		}
		// No direct filesystem yet (or none at all: then nothing is written, see can_write()).
		return untrailingslashit( WP_CONTENT_DIR );
	}

	/**
	 * The plugins folder (no trailing slash), as the WordPress filesystem sees it.
	 *
	 * @return string
	 */
	public static function plugins_dir() {
		global $wp_filesystem;
		if ( $wp_filesystem instanceof WP_Filesystem_Direct ) {
			$dir = $wp_filesystem->wp_plugins_dir();
			if ( is_string( $dir ) ) {
				return untrailingslashit( $dir );
			}
		}
		// No direct filesystem yet (or none at all: then nothing is written, see can_write()).
		return untrailingslashit( WP_PLUGIN_DIR );
	}

	/**
	 * Path of an installed plugin's folder, or of its file for a single-file plugin.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return string
	 */
	public static function plugin_path( $plugin_file ) {
		return self::plugins_dir() . '/' . ( str_contains( $plugin_file, '/' ) ? self::get_slug( $plugin_file ) : $plugin_file );
	}

	/**
	 * Whether this site can archive and unarchive.
	 *
	 * Zips are written with ZipArchive straight to disk, so both the zip extension
	 * and direct file access are needed.
	 *
	 * @return true|WP_Error
	 */
	public function can_write() {
		if ( ! wp_is_file_mod_allowed( 'mothball_inactive_plugins' ) ) {
			return new WP_Error( 'mothball_inactive_plugins_file_mods', __( 'File changes are disabled on this site (DISALLOW_FILE_MODS), so plugins cannot be archived, unarchived or updated.', 'mothball-inactive-plugins' ) );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'mothball_inactive_plugins_no_zip', __( 'The PHP zip extension is not available, so plugins cannot be archived.', 'mothball-inactive-plugins' ) );
		}
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( 'direct' !== get_filesystem_method( array(), self::content_dir() ) ) {
			return new WP_Error( 'mothball_inactive_plugins_not_direct', __( 'WordPress cannot write directly to the wp-content folder, so plugins cannot be archived.', 'mothball-inactive-plugins' ) );
		}
		return true;
	}

	/**
	 * Archived plugins, keyed by plugin basename.
	 *
	 * Each entry: 'file' (basename), 'zip' (zip file name), 'size', 'mtime', 'data' (headers),
	 * 'archived' (time it was archived; kept when it is updated).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_plugins() {
		if ( null === $this->plugins ) {
			$this->sync();
		}
		return $this->plugins ?? array();
	}

	/**
	 * Whether a plugin basename is archived.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return bool
	 */
	public function is_archived( $plugin_file ) {
		return isset( $this->get_plugins()[ $plugin_file ] );
	}

	/**
	 * Whether Mothball Inactive Plugins can be uninstalled: only when no plugins are archived.
	 *
	 * Once Mothball Inactive Plugins is gone, nothing shows the archived plugins any more, so they
	 * must be unarchived first. Called from uninstall.php.
	 *
	 * @return true|WP_Error Error with a plain-text message (plugin names unescaped).
	 */
	public function uninstall_check() {
		$plugins = $this->get_plugins();
		if ( ! $plugins ) {
			return true;
		}
		$names = array_map( fn( $plugin ) => '' !== ( $plugin['data']['Name'] ?? '' ) ? $plugin['data']['Name'] : $plugin['file'], $plugins );
		return new WP_Error(
			'mothball_inactive_plugins_not_empty',
			sprintf(
				/* translators: 1: Number of archived plugins, 2: Comma-separated plugin names. */
				_n(
					'Mothball Inactive Plugins cannot be deleted while %1$s plugin is archived (%2$s). Unarchive it first, then delete Mothball Inactive Plugins.',
					'Mothball Inactive Plugins cannot be deleted while %1$s plugins are archived (%2$s). Unarchive them first, then delete Mothball Inactive Plugins.',
					count( $plugins ),
					'mothball-inactive-plugins'
				),
				number_format_i18n( count( $plugins ) ),
				implode( ', ', $names )
			)
		);
	}

	/**
	 * Forget what was read in this request, so the next call re-reads the folder.
	 *
	 * @return void
	 */
	public function reset() {
		$this->plugins     = null;
		$this->site_active = null;
	}

	/**
	 * Folder name (or file name without .php for a single-file plugin) of a plugin.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return string
	 */
	public static function get_slug( $plugin_file ) {
		if ( str_contains( $plugin_file, '/' ) ) {
			return dirname( $plugin_file );
		}
		return basename( $plugin_file, '.php' );
	}

	/**
	 * Bring the header cache in line with the zips in the archive folder.
	 *
	 * New or changed zips are read; entries for zips that have gone are dropped. Zips
	 * archived or unarchived here update the cache themselves, so a zip that appears or
	 * disappears here was added or removed by hand: the mothball_inactive_plugins_found
	 * and mothball_inactive_plugins_missing actions report it.
	 *
	 * @return void
	 */
	public function sync() {
		$cache = get_site_option( self::CACHE_OPTION, array() );
		$cache = is_array( $cache ) ? $cache : array();

		// Index the cache by zip name.
		$by_zip = array();
		foreach ( $cache as $entry ) {
			if ( isset( $entry['zip'], $entry['file'] ) ) {
				$by_zip[ $entry['zip'] ] = $entry;
			}
		}

		$plugins = array();
		$found   = array();
		$kept    = array();
		$dir     = $this->get_dir();
		$names   = is_dir( $dir ) ? scandir( $dir ) : false;
		foreach ( false === $names ? array() : $names as $name ) {
			if ( ! str_ends_with( strtolower( $name ), '.zip' ) ) {
				continue;
			}
			$kept[] = $name;
			$path   = $dir . '/' . $name;
			$size   = (int) filesize( $path );
			$mtime  = (int) filemtime( $path );
			if ( isset( $by_zip[ $name ] ) && $size === $by_zip[ $name ]['size'] && $mtime === $by_zip[ $name ]['mtime'] ) {
				$entry = $by_zip[ $name ];
			} else {
				$read = $this->read_zip( $path );
				if ( is_wp_error( $read ) ) {
					// Without the zip extension nothing can be read: keep what was cached.
					if ( 'mothball_inactive_plugins_no_zip' === $read->get_error_code() && isset( $by_zip[ $name ] ) ) {
						$plugins[ $by_zip[ $name ]['file'] ] = $by_zip[ $name ];
					}
					continue;
				}
				$entry = array(
					'file'     => $read['file'],
					'zip'      => $name,
					'size'     => $size,
					'mtime'    => $mtime,
					'data'     => $read['data'],
					// A zip changed by hand keeps its archive date; one added by hand gets its file time.
					'archived' => (int) ( $by_zip[ $name ]['archived'] ?? $mtime ),
				);
				if ( ! isset( $by_zip[ $name ] ) ) {
					$found[ $entry['file'] ] = $entry;
				}
			}
			$plugins[ $entry['file'] ] = $entry;
		}
		ksort( $plugins );

		if ( $plugins !== $cache ) {
			$this->save_cache( $plugins );
		}
		$this->plugins = $plugins;

		foreach ( $found as $file => $entry ) {
			/**
			 * Fires when a zip has appeared in the archive folder without being archived by this plugin.
			 *
			 * @param string               $file  Plugin basename.
			 * @param array<string, mixed> $entry Its cache entry.
			 */
			do_action( 'mothball_inactive_plugins_found', $file, $entry );
		}
		foreach ( $cache as $file => $entry ) {
			if ( is_array( $entry ) && ! isset( $plugins[ $file ] ) && ! in_array( $entry['zip'] ?? '', $kept, true ) ) {
				/**
				 * Fires when a zip has disappeared from the archive folder without being unarchived by this plugin.
				 *
				 * @param string               $file  Plugin basename.
				 * @param array<string, mixed> $entry The cache entry it had.
				 */
				do_action( 'mothball_inactive_plugins_missing', (string) $file, $entry );
			}
		}
	}

	/**
	 * Save the header cache (not autoloaded on a single site).
	 *
	 * @param array<string, array<string, mixed>> $plugins Cache entries.
	 * @return void
	 */
	private function save_cache( $plugins ) {
		if ( is_multisite() ) {
			update_site_option( self::CACHE_OPTION, $plugins );
		} else {
			update_option( self::CACHE_OPTION, $plugins, false );
		}
	}

	/**
	 * Read the plugin basename and headers from an archive zip, checking its layout.
	 *
	 * A folder plugin's zip holds only `<slug>/...`; a single-file plugin's zip holds only `<slug>.php`.
	 *
	 * @param string      $path Full path of the zip.
	 * @param string|null $slug Plugin folder name; default from the zip name (`<slug>.zip`).
	 * @return array{file: string, data: array<string, string|bool>}|WP_Error
	 */
	public function read_zip( $path, $slug = null ) {
		if ( null === $slug ) {
			$slug = substr( basename( $path ), 0, -4 );
		}
		if ( '' === $slug || 0 !== validate_file( $slug ) ) {
			return new WP_Error( 'mothball_inactive_plugins_bad_zip', __( 'The archive file name is not valid.', 'mothball-inactive-plugins' ) );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'mothball_inactive_plugins_no_zip', __( 'The PHP zip extension is not available, so plugins cannot be archived.', 'mothball-inactive-plugins' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
			return new WP_Error( 'mothball_inactive_plugins_bad_zip', __( 'The archive file cannot be opened.', 'mothball-inactive-plugins' ) );
		}

		$candidates = array();
		$single     = false;
		$entries    = count( $zip );
		$valid      = $entries > 0;
		for ( $i = 0; $valid && $i < $entries; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( 0 !== validate_file( $name ) ) {
				$valid = false;
			} elseif ( $name === $slug . '.php' ) {
				$single       = true;
				$candidates[] = $name;
			} elseif ( ! str_starts_with( $name, $slug . '/' ) ) {
				$valid = false;
			} elseif ( 1 === substr_count( $name, '/' ) && str_ends_with( strtolower( $name ), '.php' ) ) {
				$candidates[] = $name;
			}
		}
		// A single-file plugin's zip holds that one file and nothing else.
		if ( $single && 1 !== $entries ) {
			$valid = false;
		}
		if ( ! $valid ) {
			$zip->close();
			return new WP_Error( 'mothball_inactive_plugins_bad_zip', __( 'The archive holds files outside the plugin folder.', 'mothball-inactive-plugins' ) );
		}

		// As get_plugins(): the first PHP file at the top of the folder with a Plugin Name.
		// Prefer <slug>/<slug>.php, then alphabetical order.
		usort(
			$candidates,
			function ( $a, $b ) use ( $slug ) {
				$main = $slug . '/' . $slug . '.php';
				return array( $a !== $main, $a ) <=> array( $b !== $main, $b );
			}
		);
		foreach ( $candidates as $name ) {
			$contents = $zip->getFromName( $name, 8 * KB_IN_BYTES );
			$data     = is_string( $contents ) ? self::parse_headers( $contents ) : array();
			if ( ! empty( $data['Name'] ) ) {
				// As get_plugin_data(): a folder plugin's text domain defaults to its folder name.
				if ( '' === $data['TextDomain'] && str_contains( $name, '/' ) ) {
					$data['TextDomain'] = $slug;
				}
				$zip->close();
				return array(
					'file' => $name,
					'data' => $data,
				);
			}
		}
		$zip->close();
		return new WP_Error( 'mothball_inactive_plugins_bad_zip', __( 'The archive does not hold a plugin.', 'mothball-inactive-plugins' ) );
	}

	/**
	 * Parse plugin headers from the start of a file, as get_file_data() does.
	 *
	 * @param string $contents File contents (the first 8 KB is enough).
	 * @return array<string, string|bool> Header strings, and Network as a bool.
	 */
	public static function parse_headers( $contents ) {
		$contents = str_replace( "\r", "\n", substr( $contents, 0, 8 * KB_IN_BYTES ) );
		$data     = array();
		foreach ( self::HEADERS as $field => $header ) {
			$value = '';
			if ( preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':(.*)$/mi', $contents, $match ) && $match[1] ) {
				$value = trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] ) );
			}
			$data[ $field ] = $value;
		}
		// The same extra fields as get_plugin_data() adds.
		$data['Network']    = ( 'true' === strtolower( $data['Network'] ) );
		$data['Title']      = $data['Name'];
		$data['AuthorName'] = $data['Author'];
		return $data;
	}

	/**
	 * Archive an inactive plugin: zip it into the archive folder, then remove it from plugins.
	 *
	 * The plugin is only removed once the zip is complete and checked; if anything
	 * fails before that, the plugin is left untouched.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @param string $replace     Internal: basename of an archived plugin whose zip this one replaces (after an update).
	 * @return true|WP_Error
	 */
	public function archive( $plugin_file, $replace = '' ) {
		$ready = $this->prepare();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$check = $this->check_archivable( $plugin_file );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$slug   = self::get_slug( $plugin_file );
		$zip    = $this->get_dir() . '/' . $slug . '.zip';
		$old    = '';
		$cached = $this->get_plugins();
		if ( '' !== $replace && isset( $cached[ $replace ] ) ) {
			$old = $this->get_dir() . '/' . $cached[ $replace ]['zip'];
		}
		if ( file_exists( $zip ) && $zip !== $old ) {
			return new WP_Error(
				'mothball_inactive_plugins_exists',
				/* translators: %s: Archive file name. */
				sprintf( __( 'The archive already holds %s.', 'mothball-inactive-plugins' ), $slug . '.zip' )
			);
		}

		$tmp   = $zip . '.tmp';
		$built = $this->build_zip( $plugin_file, $tmp );
		if ( is_wp_error( $built ) ) {
			$this->delete_path( $tmp );
			return $built;
		}

		global $wp_filesystem;
		if ( '' !== $old && $old !== $zip ) {
			$wp_filesystem->delete( $old );
		}
		if ( ! $wp_filesystem->move( $tmp, $zip, true ) ) {
			$this->delete_path( $tmp );
			return new WP_Error( 'mothball_inactive_plugins_move', __( 'The archive file could not be saved.', 'mothball-inactive-plugins' ) );
		}

		$this->cache_archived( $zip, $replace );

		// The zip is complete: now remove the plugin from the plugins folder.
		$source = self::plugin_path( $plugin_file );
		$this->delete_path( $source );

		$this->reset();
		// Core's update data may still list the plugin: clear it so core checks again.
		wp_clean_plugins_cache( true );

		if ( file_exists( $source ) ) {
			return new WP_Error(
				'mothball_inactive_plugins_not_removed',
				/* translators: %s: Plugin folder or file name. */
				sprintf( __( 'The plugin was archived, but %s could not be completely removed from the plugins folder. Remove it by hand.', 'mothball-inactive-plugins' ), basename( $source ) )
			);
		}

		/**
		 * Fires after a plugin has been archived.
		 *
		 * @param string $plugin_file Plugin basename.
		 */
		do_action( 'mothball_inactive_plugins_archived', $plugin_file );
		return true;
	}

	/**
	 * Record a zip just written by archive() in the cache, with its archive date.
	 *
	 * An updated plugin keeps the date it was first archived.
	 *
	 * @param string $zip     Full path of the zip.
	 * @param string $replace Basename of the archived plugin it replaces, or ''.
	 * @return void
	 */
	private function cache_archived( $zip, $replace ) {
		$read = $this->read_zip( $zip );
		if ( is_wp_error( $read ) ) {
			return;
		}
		$plugins  = $this->get_plugins();
		$archived = time();
		if ( '' !== $replace && isset( $plugins[ $replace ]['archived'] ) ) {
			$archived = (int) $plugins[ $replace ]['archived'];
			unset( $plugins[ $replace ] );
		}
		clearstatcache( true, $zip );
		$plugins[ $read['file'] ] = array(
			'file'     => $read['file'],
			'zip'      => basename( $zip ),
			'size'     => (int) filesize( $zip ),
			'mtime'    => (int) filemtime( $zip ),
			'data'     => $read['data'],
			'archived' => $archived,
		);
		ksort( $plugins );
		$this->save_cache( $plugins );
	}

	/**
	 * When an archived plugin was archived (its zip's time for entries from before dates were kept).
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return int Unix time, 0 if not archived.
	 */
	public function archived_time( $plugin_file ) {
		$entry = $this->get_plugins()[ $plugin_file ] ?? null;
		if ( null === $entry ) {
			return 0;
		}
		return (int) ( $entry['archived'] ?? $entry['mtime'] ?? 0 );
	}

	/**
	 * Check a plugin can be archived.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return true|WP_Error
	 */
	public function check_archivable( $plugin_file ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		if ( ! isset( $plugins[ $plugin_file ] ) ) {
			return new WP_Error( 'mothball_inactive_plugins_not_found', __( 'The plugin is not installed.', 'mothball-inactive-plugins' ) );
		}
		if ( plugin_basename( MOTHBALL_INACTIVE_PLUGINS_FILE ) === $plugin_file ) {
			return new WP_Error( 'mothball_inactive_plugins_self', __( 'Mothball Inactive Plugins cannot archive itself.', 'mothball-inactive-plugins' ) );
		}
		if ( is_plugin_active( $plugin_file ) || is_plugin_active_for_network( $plugin_file ) ) {
			return new WP_Error( 'mothball_inactive_plugins_active', __( 'Only inactive plugins can be archived. Deactivate it first.', 'mothball-inactive-plugins' ) );
		}
		// is_plugin_active() only knows the current site: a plugin can be active on any other site of the network.
		$sites = count( $this->active_on_sites( $plugin_file ) );
		if ( $sites ) {
			return new WP_Error(
				'mothball_inactive_plugins_active_site',
				sprintf(
					/* translators: %d: Number of sites. */
					_n( 'Only inactive plugins can be archived. It is active on %d site of the network: deactivate it there first.', 'Only inactive plugins can be archived. It is active on %d sites of the network: deactivate it there first.', $sites, 'mothball-inactive-plugins' ),
					$sites
				)
			);
		}
		if ( is_link( self::plugin_path( $plugin_file ) ) ) {
			return new WP_Error( 'mothball_inactive_plugins_link', __( 'The plugin is a symbolic link, so it is not archived.', 'mothball-inactive-plugins' ) );
		}
		// A folder can hold more than one plugin. Archiving zips and removes the whole folder,
		// which would take the others with it (active or not), so such a folder is never archived.
		$others = $this->folder_neighbours( $plugin_file, array_keys( $plugins ) );
		if ( $others ) {
			return new WP_Error(
				'mothball_inactive_plugins_shared',
				sprintf(
					/* translators: %s: Comma-separated list of plugin files. */
					__( 'Its folder also holds %s. Archiving removes the whole folder, so it is not archived.', 'mothball-inactive-plugins' ),
					implode( ', ', $others )
				)
			);
		}
		return true;
	}

	/**
	 * The other installed plugins in a plugin's folder (none for a single-file plugin).
	 *
	 * @param string   $plugin_file Plugin basename.
	 * @param string[] $installed   Basenames of the installed plugins.
	 * @return string[]
	 */
	private function folder_neighbours( $plugin_file, $installed ) {
		if ( ! str_contains( $plugin_file, '/' ) ) {
			return array();
		}
		$prefix = self::get_slug( $plugin_file ) . '/';
		$others = array();
		foreach ( $installed as $file ) {
			$file = (string) $file;
			if ( $file !== $plugin_file && str_starts_with( $file, $prefix ) ) {
				$others[] = $file;
			}
		}
		return $others;
	}

	/**
	 * On multisite, the IDs of the network's sites a plugin is active on (empty on a single site).
	 *
	 * Every site's `active_plugins` is read once per request (Archive links are shown for every row).
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return int[]
	 */
	public function active_on_sites( $plugin_file ) {
		if ( ! is_multisite() ) {
			return array();
		}
		if ( null === $this->site_active ) {
			$this->site_active = array();
			$site_ids          = get_sites(
				array(
					'fields'     => 'ids',
					'number'     => 0,
					'network_id' => get_current_network_id(),
				)
			);
			foreach ( $site_ids as $site_id ) {
				foreach ( (array) get_blog_option( $site_id, 'active_plugins', array() ) as $file ) {
					$this->site_active[ $file ][] = (int) $site_id;
				}
			}
		}
		return $this->site_active[ $plugin_file ] ?? array();
	}

	/**
	 * Zip a plugin from the plugins folder and check the result.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @param string $target      Full path of the zip to write.
	 * @return true|WP_Error
	 */
	private function build_zip( $plugin_file, $target ) {
		$slug  = self::get_slug( $plugin_file );
		$files = array();
		$dirs  = array();
		if ( str_contains( $plugin_file, '/' ) ) {
			$base   = self::plugins_dir() . '/' . $slug;
			$iter   = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);
			$dirs[] = $slug;
			foreach ( $iter as $item ) {
				$name = $slug . '/' . str_replace( '\\', '/', substr( $item->getPathname(), strlen( $base ) + 1 ) );
				if ( $item->isLink() ) {
					return new WP_Error( 'mothball_inactive_plugins_link', __( 'The plugin contains a symbolic link, so it is not archived.', 'mothball-inactive-plugins' ) );
				}
				if ( $item->isDir() ) {
					$dirs[] = $name;
				} else {
					$files[ $name ] = $item->getPathname();
				}
			}
		} else {
			$files[ $plugin_file ] = self::plugins_dir() . '/' . $plugin_file;
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $target, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'mothball_inactive_plugins_zip', __( 'The archive file could not be created.', 'mothball-inactive-plugins' ) );
		}
		foreach ( $dirs as $dir ) {
			$zip->addEmptyDir( $dir );
		}
		foreach ( $files as $name => $path ) {
			if ( ! $zip->addFile( $path, $name ) ) {
				$zip->close();
				return new WP_Error( 'mothball_inactive_plugins_zip', __( 'The archive file could not be created.', 'mothball-inactive-plugins' ) );
			}
		}
		if ( ! $zip->close() ) {
			return new WP_Error( 'mothball_inactive_plugins_zip', __( 'The archive file could not be written.', 'mothball-inactive-plugins' ) );
		}

		// Check: it opens, holds every entry, and its main file is the plugin being archived.
		$check = new ZipArchive();
		if ( true !== $check->open( $target, ZipArchive::RDONLY ) ) {
			return new WP_Error( 'mothball_inactive_plugins_zip', __( 'The archive file could not be checked.', 'mothball-inactive-plugins' ) );
		}
		$count = count( $check );
		$main  = $check->statName( $plugin_file );
		$check->close();
		if ( count( $files ) + count( $dirs ) !== $count || false === $main || filesize( self::plugins_dir() . '/' . $plugin_file ) !== $main['size'] ) {
			return new WP_Error( 'mothball_inactive_plugins_zip', __( 'The archive file is incomplete.', 'mothball-inactive-plugins' ) );
		}
		$read = $this->read_zip( $target, $slug );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		if ( $read['file'] !== $plugin_file ) {
			return new WP_Error( 'mothball_inactive_plugins_zip', __( 'The archive file does not hold the expected plugin.', 'mothball-inactive-plugins' ) );
		}
		return true;
	}

	/**
	 * Install an archived plugin into the plugins folder with core's plugin installer, leaving the zip in place.
	 *
	 * The zip is passed to Plugin_Upgrader::install() as a local package, so the
	 * plugin is put back the way WordPress installs any plugin zip (and core's
	 * install hooks run). A single-file plugin is put into a folder of its own,
	 * so `hello.php` comes back as `hello/hello.php`: core would name that folder
	 * after its working folder, which has a random suffix since WP 7.1.4, so
	 * extract() wraps the file in `<slug>/` itself with a temporary
	 * `upgrader_source_selection` filter.
	 *
	 * Refuses if the plugins folder already holds that folder or file; never overwrites.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return string|WP_Error Basename of the installed plugin.
	 */
	public function extract( $plugin_file ) {
		$ready = $this->prepare( false );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$plugins = $this->get_plugins();
		if ( ! isset( $plugins[ $plugin_file ] ) ) {
			return new WP_Error( 'mothball_inactive_plugins_not_archived', __( 'The plugin is not in the archive.', 'mothball-inactive-plugins' ) );
		}
		$slug    = self::get_slug( $plugin_file );
		$targets = array( self::plugins_dir() . '/' . $slug );
		if ( ! str_contains( $plugin_file, '/' ) ) {
			$targets[] = self::plugins_dir() . '/' . $plugin_file;
		}
		foreach ( $targets as $target ) {
			if ( file_exists( $target ) ) {
				return new WP_Error(
					'mothball_inactive_plugins_target_exists',
					/* translators: %s: Plugin folder or file name. */
					sprintf( __( 'The plugins folder already holds %s, so the archived copy was not restored.', 'mothball-inactive-plugins' ), basename( $target ) )
				);
			}
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );

		// A single-file plugin: put it in `<slug>/` before core picks the destination folder name.
		$wrap = null;
		if ( ! str_contains( $plugin_file, '/' ) ) {
			$wrap = function ( $source, $remote_source, $current ) use ( $upgrader, $plugin_file, $slug ) {
				global $wp_filesystem;
				if ( $current !== $upgrader || is_wp_error( $source ) ) {
					return $source;
				}
				$from = trailingslashit( $source ) . $plugin_file;
				if ( ! $wp_filesystem->is_file( $from ) ) {
					return $source;
				}
				// Move the file into `<working folder>/<slug>/` and install from there.
				$folder = trailingslashit( $remote_source ) . $slug;
				if ( ( ! $wp_filesystem->is_dir( $folder ) && ! $wp_filesystem->mkdir( $folder, FS_CHMOD_DIR ) )
					|| ! $wp_filesystem->move( $from, $folder . '/' . $plugin_file ) ) {
					return new WP_Error( 'mothball_inactive_plugins_unzip', __( 'The plugin could not be restored from the archive.', 'mothball-inactive-plugins' ) );
				}
				return trailingslashit( $folder );
			};
			add_filter( 'upgrader_source_selection', $wrap, 10, 3 );
		}

		$level = ob_get_level();
		try {
			$result = $upgrader->install( $this->get_dir() . '/' . $plugins[ $plugin_file ]['zip'], array( 'clear_update_cache' => false ) );
		} finally {
			if ( $wrap ) {
				remove_filter( 'upgrader_source_selection', $wrap, 10 );
			}
			// Automatic_Upgrader_Skin can leave its output buffer open when an install fails.
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}

		$new_file = $upgrader->plugin_info();
		if ( ! $result || is_wp_error( $result ) || ! $new_file || ! file_exists( self::plugins_dir() . '/' . $new_file ) ) {
			$this->delete_path( self::plugins_dir() . '/' . $slug );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return new WP_Error( 'mothball_inactive_plugins_unzip', __( 'The plugin could not be restored from the archive.', 'mothball-inactive-plugins' ) );
		}
		wp_clean_plugins_cache( false );
		return $new_file;
	}

	/**
	 * Unarchive a plugin: install it into the plugins folder, then delete its zip.
	 *
	 * The plugin is left inactive. A single-file plugin comes back in a folder of
	 * its own (see extract()), so the basename returned can differ.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return string|WP_Error Basename of the unarchived plugin.
	 */
	public function unarchive( $plugin_file ) {
		$new_file = $this->extract( $plugin_file );
		if ( is_wp_error( $new_file ) ) {
			return $new_file;
		}
		$this->delete_zip( $plugin_file );
		// Let core check the plugin, now installed, for updates.
		wp_clean_plugins_cache( true );

		/**
		 * Fires after a plugin has been unarchived (put back in the plugins folder, inactive).
		 *
		 * @param string $plugin_file Plugin basename while archived.
		 * @param string $new_file    Plugin basename now (differs for a single-file plugin, which comes back in a folder).
		 */
		do_action( 'mothball_inactive_plugins_unarchived', $plugin_file, $new_file );
		return $new_file;
	}

	/**
	 * Remove a plugin extracted by extract() from the plugins folder (the zip is kept).
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return void
	 */
	public function remove_extracted( $plugin_file ) {
		if ( is_wp_error( $this->prepare( false ) ) ) {
			return;
		}
		$this->delete_path( self::plugin_path( $plugin_file ) );
		wp_clean_plugins_cache( false );
	}

	/**
	 * Delete an archived plugin's zip and its cache entry.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return void
	 */
	private function delete_zip( $plugin_file ) {
		$plugins = $this->get_plugins();
		if ( isset( $plugins[ $plugin_file ] ) ) {
			$this->delete_path( $this->get_dir() . '/' . $plugins[ $plugin_file ]['zip'] );
			unset( $plugins[ $plugin_file ] );
			$this->save_cache( $plugins );
		}
		$this->reset();
	}

	/**
	 * Set up the filesystem and the archive folder (with its index.php, .htaccess and web.config).
	 *
	 * @param bool $protect Whether the guards must be in place. True before anything is written
	 *                      to the archive; false when only taking a plugin out of it (that never
	 *                      makes things worse, and an unprotected archive should still be emptied).
	 * @return true|WP_Error
	 */
	public function prepare( $protect = true ) {
		$can = $this->can_write();
		if ( is_wp_error( $can ) ) {
			return $can;
		}

		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem && ! WP_Filesystem() ) {
			return new WP_Error( 'mothball_inactive_plugins_fs', __( 'The filesystem could not be accessed.', 'mothball-inactive-plugins' ) );
		}

		$dir = $this->get_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'mothball_inactive_plugins_mkdir', __( 'The archive folder could not be created.', 'mothball-inactive-plugins' ) );
		}
		// Archived zips must not be downloadable. nginx ignores .htaccess and needs its own rule (see readme.txt).
		$guards = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			// Apache and LiteSpeed.
			'.htaccess'  => "# Mothball Inactive Plugins: archived plugins are not served.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
			// IIS: request filtering (built in, unlike URL authorization) refuses every file extension not listed.
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- Mothball Inactive Plugins: archived plugins are not served. -->\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
		);
		foreach ( $guards as $name => $content ) {
			$guard = $dir . '/' . $name;
			if ( ! is_file( $guard ) ) {
				$wp_filesystem->put_contents( $guard, $content, FS_CHMOD_FILE );
			}
			// Without its guards the folder could serve the zips: refuse rather than archive into it.
			if ( $protect && ! is_file( $guard ) ) {
				return new WP_Error(
					'mothball_inactive_plugins_guard',
					/* translators: %s: File name (index.php, .htaccess or web.config). */
					sprintf( __( 'The archive folder could not be protected (%s could not be written), so nothing was changed.', 'mothball-inactive-plugins' ), $name )
				);
			}
		}
		// A harmless file the Site Health test asks the web server for (see Mothball_Inactive_Plugins_Health).
		if ( ! is_file( $dir . '/' . self::ACCESS_CHECK_FILE ) ) {
			$wp_filesystem->put_contents( $dir . '/' . self::ACCESS_CHECK_FILE, "Mothball Inactive Plugins: if this text can be read from the web, archived plugins can be downloaded too.\n", FS_CHMOD_FILE );
		}
		return true;
	}

	/**
	 * Delete a file or folder (recursively) if it exists.
	 *
	 * @param string $path Full path.
	 * @return void
	 */
	private function delete_path( $path ) {
		global $wp_filesystem;
		if ( $wp_filesystem && file_exists( $path ) ) {
			$wp_filesystem->delete( $path, true );
		}
	}
}
