<?php
/**
 * Mothball Inactive Plugins: Site Health test that the archive folder cannot be read from the web.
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
 */
class Mothball_Inactive_Plugins_Health {

	/**
	 * The archive store.
	 *
	 * @var Mothball_Inactive_Plugins_Store
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param Mothball_Inactive_Plugins_Store $store The archive store.
	 */
	public function __construct( Mothball_Inactive_Plugins_Store $store ) {
		$this->store = $store;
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
	 * Register the test.
	 *
	 * @param array<string, array<string, mixed>> $tests Site Health tests by type.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_test( $tests ) {
		$tests['direct']['mothball_inactive_plugins_archive_access'] = array(
			'label' => __( 'Archived plugins cannot be downloaded', 'mothball-inactive-plugins' ),
			'test'  => array( $this, 'test' ),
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
