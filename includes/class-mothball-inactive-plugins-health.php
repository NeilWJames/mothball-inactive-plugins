<?php
/**
 * Mothball Inactive Plugins: Site Health tests of the archive folder and of the archived plugins.
 *
 * @package mothball-inactive-plugins
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Site Health test: archived zips must not be downloadable.
 *
 * The archive folder has deny rules for Apache, LiteSpeed and IIS, but nginx (and some
 * hosts) ignore them. The test asks the site's own web server for a harmless file in the
 * folder (Mothball_Inactive_Plugins_Store::ACCESS_CHECK_FILE): if it is served, the zips
 * can be too. This is a request to the site itself, as core's own loopback tests make.
 *
 * A second test lists archived plugins closed on WordPress.org. It reads what the
 * update check last found and makes no request.
 */
class Mothball_Inactive_Plugins_Health {

	/**
	 * The archive store.
	 *
	 * @var Mothball_Inactive_Plugins_Store
	 */
	private $store;

	/**
	 * What WordPress.org says about archived plugins.
	 *
	 * @var Mothball_Inactive_Plugins_Updates
	 */
	private $updates;

	/**
	 * Constructor.
	 *
	 * @param Mothball_Inactive_Plugins_Store   $store   The archive store.
	 * @param Mothball_Inactive_Plugins_Updates $updates Updates and closed plugins.
	 */
	public function __construct( Mothball_Inactive_Plugins_Store $store, Mothball_Inactive_Plugins_Updates $updates ) {
		$this->store   = $store;
		$this->updates = $updates;
	}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * Register the tests.
	 *
	 * @param array<string, array<string, mixed>> $tests Site Health tests by type.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_test( $tests ) {
		$tests['direct']['mothball_inactive_plugins_archive_access'] = array(
			'label' => __( 'Archived plugins cannot be downloaded', 'mothball-inactive-plugins' ),
			'test'  => array( $this, 'test' ),
		);
		$tests['direct']['mothball_inactive_plugins_closed']         = array(
			'label' => __( 'Archived plugins closed on WordPress.org', 'mothball-inactive-plugins' ),
			'test'  => array( $this, 'test_closed' ),
		);
		return $tests;
	}

	/**
	 * Run the test.
	 *
	 * @return array<string, mixed> Site Health result.
	 */
	public function test() {
		$result = array(
			'label'       => __( 'Archived plugins cannot be downloaded', 'mothball-inactive-plugins' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'mothball-inactive-plugins' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Mothball Inactive Plugins keeps archived plugins as zip files in a folder that the web server must refuse to serve.', 'mothball-inactive-plugins' ) . '</p>',
			'actions'     => '',
			'test'        => 'mothball_inactive_plugins_archive_access',
		);

		$dir = $this->store->get_dir();
		if ( ! is_dir( $dir ) ) {
			$result['description'] .= '<p>' . esc_html__( 'No plugins have been archived yet, so there is nothing to check.', 'mothball-inactive-plugins' ) . '</p>';
			return $result;
		}
		if ( ! is_file( $dir . '/' . Mothball_Inactive_Plugins_Store::ACCESS_CHECK_FILE ) ) {
			// Written with the guards; an archive folder from an earlier version may not have it yet.
			$this->store->prepare( false );
		}

		$url      = content_url( $this->store->get_folder() . '/' . Mothball_Inactive_Plugins_Store::ACCESS_CHECK_FILE );
		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter for requests to the site itself.
			)
		);

		if ( is_wp_error( $response ) ) {
			$result['status']       = 'recommended';
			$result['label']        = __( 'Could not check whether archived plugins can be downloaded', 'mothball-inactive-plugins' );
			$result['description'] .= '<p>' . esc_html(
				sprintf(
					/* translators: %s: Error message. */
					__( 'The site could not ask its own web server for a file in the archive folder: %s', 'mothball-inactive-plugins' ),
					$response->get_error_message()
				)
			) . '</p>';
			$result['actions'] = $this->docs_link();
			return $result;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			$result['status']         = 'critical';
			$result['badge']['color'] = 'red';
			$result['label']          = __( 'Archived plugins can be downloaded from the web', 'mothball-inactive-plugins' );
			$result['description']   .= '<p>' . esc_html__( 'The web server served a file from the archive folder, so anyone who finds its address can download archived plugins, including their code. On nginx, add the deny rule from the documentation to the site\'s configuration; on other servers, check that .htaccess or web.config files are honoured.', 'mothball-inactive-plugins' ) . '</p>';
			$result['actions']        = $this->docs_link();
			return $result;
		}

		$result['description'] .= '<p>' . esc_html(
			sprintf(
				/* translators: %d: HTTP status code, such as 403. */
				__( 'The web server refused a request for a file in the archive folder (HTTP %d).', 'mothball-inactive-plugins' ),
				$code
			)
		) . '</p>';
		return $result;
	}

	/**
	 * Run the test for archived plugins closed on WordPress.org.
	 *
	 * Never critical: an archived plugin has no code on disk that could run. A closed plugin
	 * with another name (perhaps an unrelated one) is only mentioned on the Plugins screen.
	 *
	 * @return array<string, mixed> Site Health result.
	 */
	public function test_closed() {
		$result = array(
			'label'       => __( 'No archived plugin is known to be closed on WordPress.org', 'mothball-inactive-plugins' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'mothball-inactive-plugins' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'WordPress.org closes plugins that have a security problem or are withdrawn. A closed plugin gets no updates, so check it before you unarchive and activate it. This is looked up with the update check for archived plugins; plugins that do not come from WordPress.org cannot be checked.', 'mothball-inactive-plugins' ) . '</p>',
			'actions'     => '',
			'test'        => 'mothball_inactive_plugins_closed',
		);

		$closed = array_filter( $this->updates->get_closed(), static fn( $entry ) => $entry['same'] );
		if ( ! $closed ) {
			return $result;
		}

		$archived = $this->store->get_plugins();
		$items    = '';
		foreach ( $closed as $file => $entry ) {
			$items .= '<li>' . esc_html( Mothball_Inactive_Plugins_Updates::closed_message( wp_strip_all_tags( (string) $archived[ $file ]['data']['Name'] ), $entry ) ) . '</li>';
		}
		$result['status']         = 'recommended';
		$result['badge']['color'] = 'orange';
		$result['label']          = sprintf(
			/* translators: %s: Number of plugins. */
			_n( '%s archived plugin is closed on WordPress.org', '%s archived plugins are closed on WordPress.org', count( $closed ), 'mothball-inactive-plugins' ),
			number_format_i18n( count( $closed ) )
		);
		$result['description'] .= '<ul>' . $items . '</ul>';
		$result['actions']      = sprintf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( add_query_arg( 'plugin_status', Mothball_Inactive_Plugins::STATUS, network_admin_url( 'plugins.php' ) ) ),
			esc_html__( 'View archived plugins', 'mothball-inactive-plugins' )
		);
		return $result;
	}

	/**
	 * Link to the documentation about protecting the archive folder.
	 *
	 * @return string
	 */
	private function docs_link() {
		return sprintf(
			'<p><a href="%1$s" target="_blank" rel="noopener">%2$s<span class="screen-reader-text"> %3$s</span></a></p>',
			esc_url( 'https://github.com/NeilWJames/mothball-inactive-plugins/blob/main/docs/usage.md#the-archive-folder' ),
			esc_html__( 'How to protect the archive folder', 'mothball-inactive-plugins' ),
			/* translators: Hidden accessibility text. */
			esc_html__( '(opens in a new tab)', 'mothball-inactive-plugins' )
		);
	}
}
