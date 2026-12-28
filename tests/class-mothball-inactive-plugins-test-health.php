<?php
/**
 * Tests for Mothball_Inactive_Plugins_Health: the Site Health test that archived plugins cannot be downloaded.
 *
 * @package mothball-inactive-plugins
 */

/**
 * Site Health test tests.
 */
class Mothball_Inactive_Plugins_Test_Health extends Mothball_Inactive_Plugins_TestCase {

	/**
	 * The test is registered as a direct Site Health test.
	 *
	 * @return void
	 */
	public function test_registered() {
		$tests = $this->mip->health->add_test( array( 'direct' => array() ) );
		$this->assertArrayHasKey( 'mothball_inactive_plugins_archive_access', $tests['direct'] );
		$this->assertIsCallable( $tests['direct']['mothball_inactive_plugins_archive_access']['test'] );
	}

	/**
	 * Before anything is archived there is nothing to check, and no request is made.
	 *
	 * @return void
	 */
	public function test_no_archive_yet() {
		$requests = $this->answer( 403 );
		$result   = $this->mip->health->test();
		$this->assertSame( 'good', $result['status'] );
		$this->assertStringContainsString( 'nothing to check', $result['description'] );
		$this->assertSame( array(), $requests->urls );
	}

	/**
	 * A refused request (403) is good; the request is a HEAD for the access-check file in the archive folder.
	 *
	 * @return void
	 */
	public function test_refused_is_good() {
		$this->assertTrue( $this->mip->store->prepare() );
		$requests = $this->answer( 403 );
		$result   = $this->mip->health->test();

		$this->assertSame( 'good', $result['status'] );
		$this->assertStringContainsString( 'HTTP 403', $result['description'] );
		$this->assertCount( 1, $requests->urls );
		$this->assertStringEndsWith( '/mip-test-archive/' . Mothball_Inactive_Plugins_Store::ACCESS_CHECK_FILE, $requests->urls[0] );
		$this->assertSame( 'HEAD', $requests->methods[0] );
	}

	/**
	 * A served file (200) is critical.
	 *
	 * @return void
	 */
	public function test_served_is_critical() {
		$this->assertTrue( $this->mip->store->prepare() );
		$this->answer( 200 );
		$result = $this->mip->health->test();
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'can be downloaded', $result['label'] );
		$this->assertStringContainsString( 'docs/usage.md', $result['actions'] );
	}

	/**
	 * A request that fails is reported as not checked.
	 *
	 * @return void
	 */
	public function test_request_failure() {
		$this->assertTrue( $this->mip->store->prepare() );
		$this->answer( new WP_Error( 'http_request_failed', 'cURL error 7' ) );
		$result = $this->mip->health->test();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'cURL error 7', $result['description'] );
	}

	/**
	 * An archive folder without the access-check file (from an earlier version) gets it before the request.
	 *
	 * @return void
	 */
	public function test_writes_missing_check_file() {
		$this->assertTrue( $this->mip->store->prepare() );
		$check = $this->archive_dir . '/' . Mothball_Inactive_Plugins_Store::ACCESS_CHECK_FILE;
		$this->remove_path( $check );
		$this->answer( 404 );
		$this->assertSame( 'good', $this->mip->health->test()['status'] );
		$this->assertFileExists( $check );
	}

	/**
	 * Archived plugins closed on WordPress.org are listed, as recommended; the test makes no request.
	 * A closed plugin with another name is left out.
	 *
	 * @return void
	 */
	public function test_closed_plugins() {
		$this->assertArrayHasKey( 'mothball_inactive_plugins_closed', $this->mip->health->add_test( array( 'direct' => array() ) )['direct'] );
		$this->assertSame( 'good', $this->mip->health->test_closed()['status'] );

		$closed = $this->make_plugin( 'mip-test-hclosed' );
		$other  = $this->make_plugin( 'mip-test-hother' );
		$this->assertTrue( $this->mip->store->archive( $closed ) );
		$this->assertTrue( $this->mip->store->archive( $other ) );
		$this->fake_api( array(), $calls, array( $closed, $other ) );
		$this->fake_directory(
			array(
				'mip-test-hclosed' => $this->closed_answer( 'mip-test-hclosed' ),
				'mip-test-hother'  => array( 'name' => 'Unrelated' ) + $this->closed_answer( 'mip-test-hother' ),
			),
			$slugs
		);
		$this->mip->updates->scheduled_check();
		$this->assertCount( 2, $slugs );

		$result = $this->mip->health->test_closed();
		$this->assertCount( 2, $slugs );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( '1 archived plugin is closed', $result['label'] );
		$this->assertStringContainsString( 'Test mip-test-hclosed was closed on WordPress.org on January 30, 2026. Reason: Security issue.', $result['description'] );
		$this->assertStringNotContainsString( 'Unrelated', $result['description'] );
		$this->assertStringContainsString( 'plugin_status=archived', $result['actions'] );
	}

	/**
	 * Answer every HTTP request with a status code (or an error), recording the requests.
	 *
	 * @param int|WP_Error $answer Status code or error.
	 * @return stdClass Recorded 'urls' and 'methods' (filled as requests are made).
	 */
	private function answer( $answer ) {
		$requests          = new stdClass();
		$requests->urls    = array();
		$requests->methods = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answer, $requests ) {
				$requests->urls[]    = $url;
				$requests->methods[] = $args['method'] ?? '';
				if ( is_wp_error( $answer ) ) {
					return $answer;
				}
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => $answer,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
		return $requests;
	}
}
