<?php
/**
 * Mothball Inactive Plugins: update information for archived plugins, and updating them.
 *
 * @package mothball-inactive-plugins
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Checks for, counts and applies updates to archived plugins.
 *
 * The check runs alongside core's own plugin update check: on core's twice-daily
 * `wp_update_plugins` event and when the Plugins or Updates screen loads, with
 * the same intervals core uses. Core's own update data is never changed:
 * results are kept in this plugin's option and only added to the Updates counts.
 *
 * Plugins that WordPress.org's answer does not mention are then looked up in its plugin
 * directory, to find those that have been closed there: archived ones from this plugin's
 * own check, installed ones from the answer core has saved (read only, no second check).
 */
class Mothball_Inactive_Plugins_Updates {

	/**
	 * Option holding the last check and the updates found.
	 */
	const OPTION = 'mothball_inactive_plugins_updates';

	/**
	 * Time between checks of the same archived plugins (as core: 12 hours).
	 */
	const CHECK_INTERVAL = 12 * HOUR_IN_SECONDS;

	/**
	 * Time between checks when the Updates screen is opened (as core: 1 minute).
	 */
	const UPDATES_SCREEN_INTERVAL = MINUTE_IN_SECONDS;

	/**
	 * WordPress.org update API.
	 */
	const API_URL = 'https://api.wordpress.org/plugins/update-check/1.1/';

	/**
	 * WordPress.org plugin information API.
	 */
	const INFO_URL = 'https://api.wordpress.org/plugins/info/1.2/';

	/**
	 * Time before trying again after WordPress.org could not be reached (the Updates screen tries sooner).
	 */
	const RETRY_INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Time a plugin directory lookup stays current.
	 */
	const LOOKUP_INTERVAL = DAY_IN_SECONDS;

	/**
	 * The archive.
	 *
	 * @var Mothball_Inactive_Plugins_Store
	 */
	private $store;

	/**
	 * Hook the check to core's update-check events, and the counts.
	 *
	 * @param Mothball_Inactive_Plugins_Store $store The archive.
	 */
	public function __construct( Mothball_Inactive_Plugins_Store $store ) {
		$this->store = $store;

		add_action( 'wp_update_plugins', array( $this, 'scheduled_check' ), 20 );
		add_action( 'load-plugins.php', array( $this, 'scheduled_check' ), 20 );
		add_action( 'load-update.php', array( $this, 'scheduled_check' ), 20 );
		add_action( 'load-update-core.php', array( $this, 'updates_screen_check' ), 20 );
		add_filter( 'wp_get_update_data', array( $this, 'update_data' ), 10, 2 );
	}

	/**
	 * Core's scheduled check, or the Plugins screen: check if the last check is old.
	 *
	 * @return void
	 */
	public function scheduled_check() {
		$this->maybe_check( self::CHECK_INTERVAL );
		$this->look_up_unlisted();
	}

	/**
	 * The Updates screen: check unless checked within the last minute, as core does there.
	 *
	 * @return void
	 */
	public function updates_screen_check() {
		$this->maybe_check( self::UPDATES_SCREEN_INTERVAL );
		$this->look_up_unlisted();
	}

	/**
	 * Check, unless the same archived plugins were checked less than $max_age ago.
	 *
	 * A change in the archived plugins or their versions triggers a check, unless the
	 * last check failed a short time ago (so an unreachable WordPress.org does not slow every screen).
	 *
	 * @param int $max_age Seconds a check stays current.
	 * @return void
	 */
	public function maybe_check( $max_age = self::CHECK_INTERVAL ) {
		$saved = $this->get_saved();
		if ( $saved['failed'] ) {
			if ( time() - $saved['failed'] < min( $max_age, self::RETRY_INTERVAL ) ) {
				return;
			}
		} elseif ( $saved['signature'] === $this->signature() && time() - $saved['checked'] < $max_age ) {
			return;
		}
		$this->check();
	}

	/**
	 * Signature of the archived plugins and their versions.
	 *
	 * @return string
	 */
	private function signature() {
		$versions = array();
		foreach ( $this->store->get_plugins() as $file => $entry ) {
			$versions[ $file ] = $entry['data']['Version'];
		}
		return md5( (string) wp_json_encode( $versions ) );
	}

	/**
	 * Saved check: 'checked' (time of the last good check), 'failed' (time of a failed check since then, or 0),
	 * 'signature', 'response' (updates by plugin basename), 'unlisted' (basenames WordPress.org's answer did not
	 * mention), 'lookups' (what the plugin directory says about those) and 'lookup_failed' (time, or 0).
	 *
	 * @return array{checked: int, failed: int, signature: string, response: array<string, stdClass>, unlisted: string[], lookups: array<string, array<string, mixed>>, lookup_failed: int}
	 */
	private function get_saved() {
		$saved = Mothball_Inactive_Plugins_Store::get_shared_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'checked'       => (int) ( $saved['checked'] ?? 0 ),
			'failed'        => (int) ( $saved['failed'] ?? 0 ),
			'signature'     => (string) ( $saved['signature'] ?? '' ),
			'response'      => is_array( $saved['response'] ?? null ) ? $saved['response'] : array(),
			'unlisted'      => is_array( $saved['unlisted'] ?? null ) ? $saved['unlisted'] : array(),
			'lookups'       => is_array( $saved['lookups'] ?? null ) ? $saved['lookups'] : array(),
			'lookup_failed' => (int) ( $saved['lookup_failed'] ?? 0 ),
		);
	}

	/**
	 * Save the check result.
	 *
	 * @param array{checked: int, failed: int, signature: string, response: array<string, stdClass>, unlisted: string[], lookups: array<string, array<string, mixed>>, lookup_failed: int} $saved As get_saved().
	 * @return void
	 */
	private function save( $saved ) {
		Mothball_Inactive_Plugins_Store::update_shared_option( self::OPTION, $saved );
	}

	/**
	 * Ask for updates to the archived plugins, as wp_update_plugins() does for installed ones.
	 *
	 * Only WordPress.org is asked, in one request, and only about plugins that come
	 * from it: a plugin whose Update URI names another host is left out (as core
	 * leaves it out of its own WordPress.org check) and gets no update while archived.
	 *
	 * If WordPress.org can't be reached, or its answer can't be read, what the last good
	 * check found is kept, as core does.
	 *
	 * @return void
	 */
	public function check() {
		$archived = $this->store->get_plugins();
		$saved    = $this->get_saved();
		$response = array();
		$unlisted = array();

		$wporg = array();
		foreach ( $archived as $file => $entry ) {
			if ( self::is_wporg_plugin( $entry['data'] ) ) {
				$wporg[ $file ] = $entry['data'];
			}
		}

		if ( $wporg ) {
			$answer = $this->ask_wporg( $wporg, array( get_user_locale() ) );
			if ( null === $answer ) {
				$saved['failed'] = time();
				$this->save( $saved );
				return;
			}
			$response = $answer['updates'];
			$unlisted = $answer['unlisted'];
		}

		/**
		 * Filters the updates found for archived plugins.
		 *
		 * @param stdClass[] $response Update objects (as in core's update_plugins transient), keyed by plugin basename.
		 * @param array[]  $archived Archived plugins (see Mothball_Inactive_Plugins_Store::get_plugins()).
		 */
		$response = (array) apply_filters( 'mothball_inactive_plugins_updates', $response, $archived );

		$saved['checked']   = time();
		$saved['failed']    = 0;
		$saved['signature'] = $this->signature();
		$saved['response']  = $response;
		$saved['unlisted']  = $unlisted;
		$saved['lookups']   = array_intersect_key( $saved['lookups'], array_flip( $unlisted ) + self::installed() );
		$this->save( $saved );
	}

	/**
	 * Whether a plugin's headers leave its updates to WordPress.org: no Update URI, or one of WordPress.org's.
	 *
	 * @param array<string, mixed> $data Plugin headers.
	 * @return bool
	 */
	private static function is_wporg_plugin( $data ) {
		if ( empty( $data['UpdateURI'] ) ) {
			return true;
		}
		$hostname = (string) wp_parse_url( sanitize_url( $data['UpdateURI'] ), PHP_URL_HOST );
		return in_array( $hostname, array( '', 'wordpress.org', 'w.org' ), true );
	}

	/**
	 * Ask WordPress.org about some archived plugins.
	 *
	 * @param array<string, array<string, mixed>> $plugins Plugin headers keyed by basename.
	 * @param string[]                            $locales Locales.
	 * @return array{updates: array<string, stdClass>, unlisted: string[]}|null Updates keyed by basename, and the plugins the answer does not mention; null if there is no usable answer.
	 */
	private function ask_wporg( $plugins, $locales ) {
		$args = array(
			'timeout'    => wp_doing_cron() ? 30 : 5,
			'body'       => array(
				'plugins'      => wp_json_encode(
					array(
						'plugins' => $plugins,
						'active'  => array(),
					)
				),
				'translations' => wp_json_encode( array() ),
				'locale'       => wp_json_encode( $locales ),
				'all'          => wp_json_encode( false ),
			),
			'user-agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
		);

		$raw = wp_remote_post( self::API_URL, $args );
		if ( is_wp_error( $raw ) || 200 !== wp_remote_retrieve_response_code( $raw ) ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $raw ), true );
		if ( ! is_array( $body ) || ! is_array( $body['plugins'] ?? null ) ) {
			return null;
		}

		$updates = array();
		foreach ( $body['plugins'] as $file => $update ) {
			if ( isset( $plugins[ $file ], $update['new_version'] ) && version_compare( $update['new_version'], $plugins[ $file ]['Version'], '>' ) ) {
				$updates[ $file ] = (object) $update;
			}
		}

		// A plugin WordPress.org has is in 'plugins' or in 'no_update'; one in neither is closed, or was never there.
		$unlisted = array();
		if ( is_array( $body['no_update'] ?? null ) ) {
			$unlisted = array_keys( array_diff_key( $plugins, $body['plugins'], $body['no_update'] ) );
		}
		return array(
			'updates'  => $updates,
			'unlisted' => $unlisted,
		);
	}

	/**
	 * Look up in the plugin directory the plugins WordPress.org's update answer did not mention:
	 * archived ones first, then installed ones.
	 *
	 * Each is looked up once a day, a few at a time so that no screen waits long: the rest
	 * follow at the next event. A failure stops the run, changes nothing already known and is
	 * never taken to mean that a plugin is closed.
	 *
	 * @return void
	 */
	public function look_up_unlisted() {
		$saved = $this->get_saved();
		if ( time() - $saved['lookup_failed'] < self::RETRY_INTERVAL ) {
			return;
		}
		$plugins  = array();
		$archived = $this->store->get_plugins();
		foreach ( $saved['unlisted'] as $file ) {
			if ( isset( $archived[ $file ] ) ) {
				$plugins[ $file ] = $archived[ $file ]['data'];
			}
		}
		$plugins += $this->installed_unlisted();

		$left    = wp_doing_cron() ? 20 : 5;
		$changed = false;
		foreach ( $plugins as $file => $data ) {
			if ( time() - (int) ( $saved['lookups'][ $file ]['time'] ?? 0 ) < self::LOOKUP_INTERVAL ) {
				continue;
			}
			if ( 0 === $left ) {
				break;
			}
			--$left;
			$changed = true;
			$lookup  = $this->look_up( $file, $data );
			if ( null === $lookup ) {
				$saved['lookup_failed'] = time();
				break;
			}
			$saved['lookup_failed']    = 0;
			$saved['lookups'][ $file ] = $lookup;
		}
		if ( $changed ) {
			$this->save( $saved );
		}
	}

	/**
	 * Installed plugins.
	 *
	 * @return array<string, array<string, mixed>> Plugin headers keyed by basename.
	 */
	private static function installed() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugins();
	}

	/**
	 * WordPress.org's last answer about installed plugins, as core saved it. Only read, never changed.
	 *
	 * @return array{checked: array<string, mixed>, listed: array<string, mixed>}|null Plugins core asked about, and those the answer mentions; null if core has no usable answer.
	 */
	private static function core_answer() {
		$current = get_site_transient( 'update_plugins' );
		if ( ! is_object( $current ) || ! is_array( $current->checked ?? null ) ) {
			return null;
		}
		$listed = (array) ( $current->response ?? array() ) + (array) ( $current->no_update ?? array() );
		// Core saves an unreadable answer as one that mentions no plugin at all.
		return $listed ? array(
			'checked' => $current->checked,
			'listed'  => $listed,
		) : null;
	}

	/**
	 * Installed plugins WordPress.org's last answer to core did not mention.
	 *
	 * @return array<string, array<string, mixed>> Plugin headers keyed by basename.
	 */
	private function installed_unlisted() {
		$answer = self::core_answer();
		if ( null === $answer ) {
			return array();
		}
		return array_filter(
			array_diff_key( array_intersect_key( self::installed(), $answer['checked'] ), $answer['listed'] ),
			static fn( $data ) => self::is_wporg_plugin( $data )
		);
	}

	/**
	 * Ask the WordPress.org plugin directory whether a plugin is closed.
	 *
	 * Core's plugins_api() is not used: it turns the answer for a closed plugin into a
	 * plain error, without the date and the reason.
	 *
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $data        Plugin headers.
	 * @return array{time: int, closed: bool, same?: bool, name?: string, date?: string, reason?: string, reason_text?: string}|null Null if there is no usable answer.
	 */
	private function look_up( $plugin_file, $data ) {
		$url = self::INFO_URL . '?' . http_build_query(
			array(
				'action'  => 'plugin_information',
				'request' => array(
					'slug'   => self::slug( $plugin_file ),
					'fields' => array(
						'sections' => 0,
						'versions' => 0,
					),
				),
			),
			'',
			'&'
		);
		$raw = wp_remote_get(
			$url,
			array(
				'timeout'    => wp_doing_cron() ? 15 : 3,
				'user-agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
			)
		);
		if ( is_wp_error( $raw ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $raw );
		$body = json_decode( wp_remote_retrieve_body( $raw ), true );
		// 200: in the directory. 404 with an error: closed, or not there. Anything else says nothing about the plugin.
		if ( ! is_array( $body ) || ! ( 200 === $code || ( 404 === $code && isset( $body['error'] ) ) ) ) {
			return null;
		}

		$lookup = array(
			'time'   => time(),
			'closed' => 'closed' === ( $body['error'] ?? '' ),
		);
		if ( $lookup['closed'] ) {
			$text = static fn( $key ) => is_string( $body[ $key ] ?? null ) ? sanitize_text_field( $body[ $key ] ) : '';
			$name = html_entity_decode( $text( 'name' ), ENT_QUOTES, 'UTF-8' );

			$lookup['name']        = $name;
			$lookup['date']        = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $text( 'closed_date' ) ) ? $text( 'closed_date' ) : '';
			$lookup['reason']      = $text( 'reason' );
			$lookup['reason_text'] = $text( 'reason_text' );
			// A plugin of one's own can have the folder name of an unrelated closed one.
			$lookup['same'] = ! empty( $data['UpdateURI'] )
				|| 0 === strcasecmp( $name, trim( html_entity_decode( wp_strip_all_tags( (string) $data['Name'] ), ENT_QUOTES, 'UTF-8' ) ) );
		}
		return $lookup;
	}

	/**
	 * Slug WordPress.org would know a plugin by: its folder, or a single file's name.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return string
	 */
	public static function slug( $plugin_file ) {
		$folder = dirname( $plugin_file );
		return '.' === $folder ? basename( $plugin_file, '.php' ) : $folder;
	}

	/**
	 * Archived plugins closed on WordPress.org, as last looked up.
	 *
	 * 'same' is false when the closed plugin has another name, so it may be a different
	 * plugin that happens to have the same folder name.
	 *
	 * @return array<string, array{same: bool, name: string, date: string, reason: string, reason_text: string}> Keyed by basename.
	 */
	public function get_closed() {
		$saved = $this->get_saved();
		return self::closed_among( $saved['lookups'], array_intersect_key( $this->store->get_plugins(), array_flip( $saved['unlisted'] ) ) );
	}

	/**
	 * Installed plugins closed on WordPress.org, as last looked up.
	 *
	 * Core clears its saved answer when plugins change, so a plugin stays reported until
	 * an answer mentions it again.
	 *
	 * @return array<string, array{same: bool, name: string, date: string, reason: string, reason_text: string}> Keyed by basename, as get_closed().
	 */
	public function get_closed_installed() {
		$lookups = $this->get_saved()['lookups'];
		if ( ! $lookups ) {
			return array();
		}
		$answer = self::core_answer();
		return self::closed_among( $lookups, array_diff_key( array_filter( self::installed(), static fn( $data ) => self::is_wporg_plugin( $data ) ), $answer['listed'] ?? array() ) );
	}

	/**
	 * The closed ones among some plugins.
	 *
	 * @param array<string, array<string, mixed>> $lookups Saved lookups.
	 * @param array<string, mixed>                $plugins Plugins, keyed by basename.
	 * @return array<string, array{same: bool, name: string, date: string, reason: string, reason_text: string}>
	 */
	private static function closed_among( $lookups, $plugins ) {
		$closed = array();
		foreach ( array_intersect_key( $lookups, $plugins ) as $file => $lookup ) {
			if ( ! empty( $lookup['closed'] ) ) {
				$closed[ $file ] = array(
					'same'        => ! empty( $lookup['same'] ),
					'name'        => (string) ( $lookup['name'] ?? '' ),
					'date'        => (string) ( $lookup['date'] ?? '' ),
					'reason'      => (string) ( $lookup['reason'] ?? '' ),
					'reason_text' => (string) ( $lookup['reason_text'] ?? '' ),
				);
			}
		}
		return $closed;
	}

	/**
	 * What to say about a closed plugin (plain text).
	 *
	 * @param string                                                                             $name     Name of the plugin.
	 * @param array{same: bool, name: string, date: string, reason: string, reason_text: string} $closed   As get_closed().
	 * @param bool                                                                               $archived Whether the plugin is archived, rather than installed.
	 * @return string
	 */
	public static function closed_message( $name, $closed, $archived = true ) {
		$date = '' === $closed['date'] ? '' : (string) mysql2date( (string) get_option( 'date_format' ), $closed['date'] . ' 00:00:00' );
		if ( $closed['same'] ) {
			$parts = array(
				'' === $date
					/* translators: %s: Plugin name. */
					? sprintf( __( '%s has been closed on WordPress.org.', 'mothball-inactive-plugins' ), $name )
					/* translators: 1: Plugin name, 2: Date. */
					: sprintf( __( '%1$s was closed on WordPress.org on %2$s.', 'mothball-inactive-plugins' ), $name, $date ),
			);
		} else {
			$parts = array(
				'' === $date
					/* translators: %s: Name of the closed plugin. */
					? sprintf( __( 'A plugin with this folder name, %s, has been closed on WordPress.org.', 'mothball-inactive-plugins' ), $closed['name'] )
					/* translators: 1: Name of the closed plugin, 2: Date. */
					: sprintf( __( 'A plugin with this folder name, %1$s, was closed on WordPress.org on %2$s.', 'mothball-inactive-plugins' ), $closed['name'], $date ),
			);
		}
		$reason = self::closed_reason( $closed );
		if ( '' !== $reason ) {
			/* translators: %s: Why the plugin was closed, such as "Security issue". */
			$parts[] = sprintf( __( 'Reason: %s.', 'mothball-inactive-plugins' ), $reason );
		} elseif ( $closed['same'] ) {
			// Either way a security issue can't be ruled out, so don't let the message sound harmless.
			$parts[] = 'unknown' === $closed['reason']
				? __( 'WordPress.org has no reason on record, so it could have been a security issue.', 'mothball-inactive-plugins' )
				: __( 'WordPress.org has not made the reason public, so it could be a security issue.', 'mothball-inactive-plugins' );
		}
		if ( ! $closed['same'] ) {
			$parts[] = __( 'If yours is a different plugin, this does not concern it.', 'mothball-inactive-plugins' );
			return implode( ' ', $parts );
		}
		$parts[] = __( 'It gets no updates while it is closed.', 'mothball-inactive-plugins' );
		if ( 'security-issue' === $closed['reason'] ) {
			$parts[] = $archived
				? __( 'Consider replacing it rather than activating it again. To remove it, unarchive it and then delete it.', 'mothball-inactive-plugins' )
				: __( 'Consider replacing it, or deleting it if it is not needed.', 'mothball-inactive-plugins' );
		}
		return implode( ' ', $parts );
	}

	/**
	 * Why a plugin was closed, translated where the reason is a known one.
	 *
	 * WordPress.org gives no reason for the first 60 days unless it is a harmless one, and
	 * 'unknown' for (mostly old) closures it has no reason for.
	 *
	 * @param array{same: bool, name: string, date: string, reason: string, reason_text: string} $closed As get_closed().
	 * @return string Empty if WordPress.org gives no reason, or doesn't know it.
	 */
	private static function closed_reason( $closed ) {
		if ( 'unknown' === $closed['reason'] ) {
			return '';
		}
		$reasons = array(
			'security-issue'                => __( 'Security issue', 'mothball-inactive-plugins' ),
			'author-request'                => __( 'Author request', 'mothball-inactive-plugins' ),
			'guideline-violation'           => __( 'Guideline violation', 'mothball-inactive-plugins' ),
			'licensing-trademark-violation' => __( 'Licensing or trademark violation', 'mothball-inactive-plugins' ),
			'merged-into-core'              => __( 'Merged into WordPress', 'mothball-inactive-plugins' ),
		);
		return $reasons[ $closed['reason'] ] ?? rtrim( $closed['reason_text'], '.' );
	}

	/**
	 * Updates available for archived plugins (only those still newer than the archived copy).
	 *
	 * @return array<string, stdClass>
	 */
	public function get_updates() {
		$archived = $this->store->get_plugins();
		$updates  = array();
		foreach ( $this->get_saved()['response'] as $file => $update ) {
			$update = (object) $update;
			if ( isset( $archived[ $file ], $update->new_version ) && version_compare( $update->new_version, $archived[ $file ]['data']['Version'], '>' ) ) {
				$updates[ $file ] = $update;
			}
		}
		return $updates;
	}

	/**
	 * The update available for an archived plugin.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return stdClass|null
	 */
	public function get_update( $plugin_file ) {
		return $this->get_updates()[ $plugin_file ] ?? null;
	}

	/**
	 * Forget the update for a plugin.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return stdClass|null The update that was removed.
	 */
	private function forget( $plugin_file ) {
		$saved  = $this->get_saved();
		$update = $saved['response'][ $plugin_file ] ?? null;
		if ( null !== $update ) {
			unset( $saved['response'][ $plugin_file ] );
			$this->save( $saved );
		}
		return null === $update ? null : (object) $update;
	}

	/**
	 * Count archived plugins' updates in the admin Updates counts (archived plugins are installed).
	 *
	 * @param array<string, mixed> $update_data Counts and title.
	 * @param array<string, mixed> $titles      Title parts.
	 * @return array<string, mixed>
	 */
	public function update_data( $update_data, $titles = array() ) {
		$count = count( $this->get_updates() );
		if ( ! $count || ! current_user_can( 'update_plugins' ) ) {
			return $update_data;
		}
		$update_data['counts']['plugins'] += $count;
		$update_data['counts']['total']   += $count;

		$plugins = $update_data['counts']['plugins'];
		// Core's own string, so no text domain: it is translated by WordPress, exactly as in wp_get_update_data().
		/* translators: %d: Number of available plugin updates. */
		$titles['plugins']    = sprintf( _n( '%d Plugin Update', '%d Plugin Updates', $plugins ), $plugins ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core string, see above.
		$update_data['title'] = esc_attr( implode( ', ', (array) $titles ) );
		return $update_data;
	}

	/**
	 * Whether an update package is a download from WordPress.org.
	 *
	 * The updates found come from WordPress.org, but the `mothball_inactive_plugins_updates`
	 * filter could add others: those are never installed.
	 *
	 * @param string $package Package URL.
	 * @return bool
	 */
	public static function is_wporg_package( $package ) {
		$parts = wp_parse_url( (string) $package );
		return is_array( $parts )
			&& 'https' === ( $parts['scheme'] ?? '' )
			&& 'downloads.wordpress.org' === strtolower( $parts['host'] ?? '' );
	}

	/**
	 * Update an archived plugin: install the new version, then archive it in place of the old zip.
	 *
	 * This is the unarchive, update, archive workflow without unzipping the old
	 * version first (the update would replace it anyway). The new version is
	 * installed into the plugins folder with core's plugin installer, never
	 * activated, and archived straight away. If the install fails, nothing is
	 * left in the plugins folder and the old zip is untouched. If archiving the
	 * new version fails, it is left, inactive, in the plugins folder and the
	 * error says so.
	 *
	 * @param string           $plugin_file Plugin basename.
	 * @param WP_Upgrader_Skin $skin        Upgrader skin; default a silent one.
	 * @return string|WP_Error Basename of the updated plugin.
	 */
	public function upgrade( $plugin_file, $skin = null ) {
		$update = $this->get_update( $plugin_file );
		if ( null === $update || empty( $update->package ) ) {
			return new WP_Error( 'mothball_inactive_plugins_no_update', __( 'There is no update available for this archived plugin.', 'mothball-inactive-plugins' ) );
		}
		if ( ! self::is_wporg_package( $update->package ) ) {
			return new WP_Error( 'mothball_inactive_plugins_not_wporg', __( 'Archived plugins are only updated from WordPress.org. Unarchive this plugin to update it.', 'mothball-inactive-plugins' ) );
		}

		$ready = $this->store->prepare();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$target = Mothball_Inactive_Plugins_Store::plugin_path( $plugin_file );
		if ( file_exists( $target ) ) {
			return new WP_Error(
				'mothball_inactive_plugins_target_exists',
				/* translators: %s: Plugin folder or file name. */
				sprintf( __( 'The plugins folder already holds %s, so the update was not installed.', 'mothball-inactive-plugins' ), basename( $target ) )
			);
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$skin     = $skin ?? new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );

		$level  = ob_get_level();
		$result = $upgrader->install( $update->package, array( 'clear_update_cache' => false ) );
		// Automatic_Upgrader_Skin can leave its output buffer open when a download fails.
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}

		$new_file = $upgrader->plugin_info();
		if ( ! $result || is_wp_error( $result ) || ! $new_file || ! file_exists( Mothball_Inactive_Plugins_Store::plugins_dir() . '/' . $new_file ) ) {
			// Remove anything the failed install left; the old zip stays.
			$this->store->remove_extracted( $new_file ? $new_file : $plugin_file );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$messages = method_exists( $skin, 'get_upgrade_messages' ) ? $skin->get_upgrade_messages() : array();
			return new WP_Error( 'mothball_inactive_plugins_update_failed', trim( __( 'The update failed; the archived copy is unchanged.', 'mothball-inactive-plugins' ) . ' ' . html_entity_decode( wp_strip_all_tags( implode( ' ', $messages ) ), ENT_QUOTES, 'UTF-8' ) ) );
		}

		$this->store->reset();
		$archived = $this->store->archive( $new_file, $plugin_file );
		if ( is_wp_error( $archived ) ) {
			return new WP_Error(
				'mothball_inactive_plugins_rearchive_failed',
				/* translators: %s: Error message. */
				sprintf( __( 'The plugin was updated but could not be archived again, so it has been left (inactive) in the plugins folder: %s', 'mothball-inactive-plugins' ), $archived->get_error_message() )
			);
		}
		$this->forget( $plugin_file );
		return $new_file;
	}
}
