<?php
/**
 * Tests for Mothball_Inactive_Plugins_Log: the activity log, what is logged, its screen, CSV and Clear.
 *
 * @package mothball-inactive-plugins
 */

/**
 * Activity log tests.
 */
class Mothball_Inactive_Plugins_Test_Log extends Mothball_Inactive_Plugins_TestCase {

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
	 * Entries are newest first, and only the newest LIMIT are kept.
	 *
	 * @return void
	 */
	public function test_add_keeps_newest() {
		for ( $i = 1; $i <= Mothball_Inactive_Plugins_Log::LIMIT + 5; $i++ ) {
			$this->mip->log->add( 'archive', "mip-test-$i/mip-test-$i.php", "Test $i", '1.0' );
		}
		$entries = $this->mip->log->get_entries();
		$this->assertCount( Mothball_Inactive_Plugins_Log::LIMIT, $entries );
		$this->assertSame( 'Test ' . ( Mothball_Inactive_Plugins_Log::LIMIT + 5 ), $entries[0]['name'] );
		$this->assertSame( 'Test 6', $entries[ Mothball_Inactive_Plugins_Log::LIMIT - 1 ]['name'] );
		$this->assertSame( get_current_user_id(), $entries[0]['user'] );
		$this->assertSame( 'ok', $entries[0]['result'] );
	}

	/**
	 * Archive and Unarchive (here in bulk) are logged with the plugin's name, version and the user.
	 *
	 * @return void
	 */
	public function test_archive_and_unarchive_logged() {
		$file = $this->make_plugin( 'mip-test-logged', '1.3' );
		$this->set_request( array( '_wpnonce' => wp_create_nonce( 'bulk-plugins' ) ) );

		$this->mip->handle_bulk( 'x', 'mothball-inactive-plugins-archive', array( $file ) );
		$this->mip->handle_bulk( 'x', 'mothball-inactive-plugins-unarchive', array( $file ) );

		$entries = $this->mip->log->get_entries();
		$this->assertCount( 2, $entries, 'Archiving logs no "zip added by hand" entry.' );
		$this->assertSame( array( 'unarchive', 'archive' ), array_column( $entries, 'action' ) );
		$this->assertSame( 'Test mip-test-logged', $entries[1]['name'] );
		$this->assertSame( '1.3', $entries[1]['version'] );
		$this->assertSame( $file, $entries[0]['plugin'] );
		$this->assertSame( get_current_user_id(), $entries[0]['user'] );
	}

	/**
	 * A failed action is logged with its message.
	 *
	 * @return void
	 */
	public function test_failure_logged() {
		$this->set_request( array( '_wpnonce' => wp_create_nonce( 'bulk-plugins' ) ) );
		$this->mip->handle_bulk( 'x', 'mothball-inactive-plugins-archive', array( 'mip-test-none/mip-test-none.php' ) );

		$entry = $this->mip->log->get_entries()[0];
		$this->assertSame( 'archive', $entry['action'] );
		$this->assertSame( 'error', $entry['result'] );
		$this->assertSame( 'The plugin is not installed.', $entry['message'] );
	}

	/**
	 * Update now is logged with the old and new versions.
	 *
	 * @return void
	 */
	public function test_update_logged() {
		$file = $this->make_plugin( 'mip-test-logup', '1.0' );
		$this->assertTrue( $this->mip->store->archive( $file ) );
		$package = 'https://downloads.wordpress.org/plugin/mip-test-logup.2.0.zip';
		$this->serve_package( $package, $this->make_package( 'mip-test-logup', '2.0', get_temp_dir() . 'mip-test-logup-2.0.zip' ) );
		$this->fake_api(
			array(
				$file => array(
					'slug'        => 'mip-test-logup',
					'new_version' => '2.0',
					'package'     => $package,
				),
			),
			$calls
		);
		$this->mip->updates->check();

		$this->set_request(
			array(
				'plugin'   => $file,
				'_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_update_' . $file ),
			)
		);
		$this->expect_redirect();
		try {
			$this->mip->handle_update();
			$this->fail( 'Expected a redirect.' );
		} catch ( Mothball_Inactive_Plugins_Redirect_Exception $e ) {
			unset( $e );
		}

		$entry = $this->mip->log->get_entries()[0];
		$this->assertSame( 'update', $entry['action'] );
		$this->assertSame( 'ok', $entry['result'] );
		$this->assertSame( '1.0', $entry['from'] );
		$this->assertSame( '2.0', $entry['version'] );
		$this->assertSame( '1.0 → 2.0', Mothball_Inactive_Plugins_Log::version_text( $entry ) );
		$this->assertSame(
			'1.0 <span aria-hidden="true">→</span><span class="screen-reader-text">to</span> 2.0',
			Mothball_Inactive_Plugins_Log::version_html( $entry ),
			'Screen readers read "1.0 to 2.0".'
		);
		$this->assertSame( '2.0', Mothball_Inactive_Plugins_Log::version_html( array( 'version' => '2.0' ) ) );
	}

	/**
	 * Zips added to or removed from the archive folder by hand are logged when the folder is next read.
	 *
	 * @return void
	 */
	public function test_zips_added_and_removed_by_hand() {
		$this->assertTrue( $this->mip->store->prepare() );
		$zip = $this->make_package( 'mip-test-byhand', '4.1', $this->archive_dir . '/mip-test-byhand.zip' );
		$this->mip->store->reset();
		$this->assertTrue( $this->mip->store->is_archived( 'mip-test-byhand/mip-test-byhand.php' ) );

		$entry = $this->mip->log->get_entries()[0];
		$this->assertSame( 'found', $entry['action'] );
		$this->assertSame( '4.1', $entry['version'] );
		$this->assertSame( (int) filemtime( $zip ), $this->mip->store->archived_time( 'mip-test-byhand/mip-test-byhand.php' ), 'A zip added by hand is dated by its file time.' );

		$this->remove_path( $zip );
		$this->mip->store->reset();
		$this->mip->store->get_plugins();
		$entries = $this->mip->log->get_entries();
		$this->assertSame( 'missing', $entries[0]['action'] );
		$this->assertCount( 2, $entries );

		// Reading the folder again logs nothing more.
		$this->mip->store->reset();
		$this->mip->store->get_plugins();
		$this->assertCount( 2, $this->mip->log->get_entries() );
	}

	/**
	 * The CSV has a header row, quotes every cell and neutralises formula-like values.
	 *
	 * @return void
	 */
	public function test_csv() {
		$this->mip->log->add( 'archive', 'mip-test-csv/mip-test-csv.php', '=HYPERLINK("x")', '1.0' );
		$this->mip->log->add( 'update', 'mip-test-csv/mip-test-csv.php', 'Say "hi"', '2.0', 'error', 'Broken, badly', '1.0' );

		$lines = explode( "\r\n", trim( $this->mip->log->csv() ) );
		$this->assertCount( 3, $lines );
		$this->assertStringStartsWith( '"Date (UTC)","User",', $lines[0] );
		$this->assertStringContainsString( '"Say ""hi"""', $lines[1] );
		$this->assertStringContainsString( '"1.0 → 2.0","Failed","Broken, badly"', $lines[1] );
		$this->assertStringContainsString( '"\'=HYPERLINK(""x"")"', $lines[2] );
	}

	/**
	 * Download the log: a dated .csv file name, and the log's CSV after a UTF-8 byte-order mark.
	 *
	 * @return void
	 */
	public function test_log_csv_file() {
		$this->mip->log->add( 'archive', 'mip-test-dl/mip-test-dl.php', 'Downloaded', '1.0' );
		$this->set_request( array( '_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_log_csv' ) ) );

		$file = $this->mip->log_csv_file();
		$this->assertSame( 'mothball-inactive-plugins-log-' . gmdate( 'Y-m-d' ) . '.csv', $file['name'] );
		$this->assertStringStartsWith( "\xEF\xBB\xBF\"Date (UTC)\"", $file['content'] );
		$this->assertSame( "\xEF\xBB\xBF" . $this->mip->log->csv(), $file['content'] );
		$this->assertStringContainsString( '"Downloaded"', $file['content'] );
	}

	/**
	 * A bad nonce stops the download.
	 *
	 * @return void
	 */
	public function test_log_csv_bad_nonce() {
		$this->set_request( array( '_wpnonce' => 'bad' ) );
		$this->expectException( WPDieException::class );
		$this->mip->log_csv_file();
	}

	/**
	 * Users who cannot activate plugins cannot download the log, even with a valid nonce.
	 *
	 * @return void
	 */
	public function test_log_csv_needs_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->set_request( array( '_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_log_csv' ) ) );
		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'Sorry, you are not allowed to see the archive log.' );
		$this->mip->log_csv_file();
	}

	/**
	 * Clear with "Delete all entries" empties the log after checking its nonce, and goes back to the log screen.
	 *
	 * @return void
	 */
	public function test_clear_all() {
		$this->mip->log->add( 'archive', 'mip-test-clear/mip-test-clear.php', 'Test', '1.0' );
		$this->clear( 'all' );
		$this->assertSame( array(), $this->mip->log->get_entries() );
	}

	/**
	 * Clear with "Keep the latest entries" keeps the newest KEEP entries.
	 *
	 * @return void
	 */
	public function test_clear_keep_latest() {
		for ( $i = 1; $i <= Mothball_Inactive_Plugins_Log::KEEP + 20; $i++ ) {
			$this->mip->log->add( 'archive', "mip-test-$i/mip-test-$i.php", "Test $i", '1.0' );
		}
		$this->clear( 'keep' );
		$entries = $this->mip->log->get_entries();
		$this->assertCount( Mothball_Inactive_Plugins_Log::KEEP, $entries );
		$this->assertSame( 'Test ' . ( Mothball_Inactive_Plugins_Log::KEEP + 20 ), $entries[0]['name'] );
		$this->assertSame( 'Test 21', $entries[ Mothball_Inactive_Plugins_Log::KEEP - 1 ]['name'] );
	}

	/**
	 * Without a choice (or with an unknown one), Clear keeps the log.
	 *
	 * @return void
	 */
	public function test_clear_needs_choice() {
		$this->mip->log->add( 'archive', 'mip-test-clear/mip-test-clear.php', 'Test', '1.0' );
		$this->clear( '' );
		$this->clear( 'everything' );
		$this->assertCount( 1, $this->mip->log->get_entries() );
	}

	/**
	 * Post Clear the log with a choice ('' for none); it must go back to the log screen.
	 *
	 * @param string $choice all, keep, or anything else.
	 * @return void
	 */
	private function clear( $choice ) {
		$args = array( '_wpnonce' => wp_create_nonce( 'mothball_inactive_plugins_log_clear' ) );
		if ( '' !== $choice ) {
			$args['mothball_inactive_plugins_clear'] = $choice;
		}
		$_POST    = $args;
		$_REQUEST = $args;
		$this->expect_redirect();
		try {
			$this->mip->handle_log_clear();
			$this->fail( 'Expected a redirect.' );
		} catch ( Mothball_Inactive_Plugins_Redirect_Exception $e ) {
			$this->assertStringContainsString( 'page=' . Mothball_Inactive_Plugins::LOG_PAGE, $e->getMessage() );
		}
	}

	/**
	 * A bad nonce stops Clear.
	 *
	 * @return void
	 */
	public function test_clear_bad_nonce() {
		$this->mip->log->add( 'archive', 'mip-test-clear/mip-test-clear.php', 'Test', '1.0' );
		$args     = array( '_wpnonce' => 'bad' );
		$_POST    = $args;
		$_REQUEST = $args;
		$this->expectException( WPDieException::class );
		try {
			$this->mip->handle_log_clear();
		} finally {
			$this->assertCount( 1, $this->mip->log->get_entries() );
		}
	}

	/**
	 * The log screen lists entries a page at a time, with Download and Clear; empty, it says so.
	 *
	 * @return void
	 */
	public function test_render_log() {
		ob_start();
		$this->mip->render_log();
		$empty = (string) ob_get_clean();
		$this->assertStringContainsString( 'Nothing has been logged yet.', $empty );
		$this->assertStringNotContainsString( 'mothball_inactive_plugins_log_csv', $empty );

		for ( $i = 1; $i <= Mothball_Inactive_Plugins_Log::PER_PAGE + 1; $i++ ) {
			$this->mip->log->add( 'archive', "mip-test-r$i/mip-test-r$i.php", "Shown $i", '1.0', 1 === $i ? 'error' : 'ok', 1 === $i ? 'It <b>broke</b>' : '' );
		}
		ob_start();
		$this->mip->render_log();
		$out = (string) ob_get_clean();
		$this->assertStringContainsString( 'Shown ' . ( Mothball_Inactive_Plugins_Log::PER_PAGE + 1 ), $out );
		$this->assertStringNotContainsString( '>Shown 1<', $out, 'The oldest entry is on page 2.' );
		$this->assertStringContainsString( 'paged=2', $out );
		$this->assertStringContainsString( '<caption class="screen-reader-text">Archive log, newest first</caption>', $out );
		$this->assertStringContainsString( '<nav class="tablenav-pages" aria-label="Archive log pages">', $out );
		$this->assertStringContainsString( 'action=mothball_inactive_plugins_log_csv', $out );
		$this->assertStringContainsString( 'mothball_inactive_plugins_log_clear', $out );
		$this->assertMatchesRegularExpression( '/<div class="mothball-inactive-plugins-clear"><fieldset><legend class="screen-reader-text">[^<]+<\/legend><label><input type="radio" name="mothball_inactive_plugins_clear" value="all" required \/>.*<\/fieldset> <input type="submit" class="button" value="Clear the log" \/><\/div>/s', $out, 'The choices come before the button, grouped with a legend, and one is required.' );
		$this->assertStringContainsString( 'value="keep" required />', $out );
		$this->assertStringNotContainsString( 'checked', $out, 'Neither choice is preselected.' );

		$this->set_request( array( 'paged' => '2' ) );
		ob_start();
		$this->mip->render_log();
		$two = (string) ob_get_clean();
		$this->assertStringContainsString( '>Shown 1<', $two );
		$this->assertStringContainsString( 'It &lt;b&gt;broke&lt;/b&gt;', $two, 'Messages are escaped.' );
	}

	/**
	 * The log screen is under Plugins: in the site admin on a single site, only in Network Admin on multisite.
	 *
	 * @return void
	 */
	public function test_menu() {
		global $submenu;
		$this->mip->admin_menu();
		$this->assertContains( Mothball_Inactive_Plugins::LOG_PAGE, array_column( $submenu['plugins.php'] ?? array(), 2 ) );

		if ( is_multisite() ) {
			remove_submenu_page( 'plugins.php', Mothball_Inactive_Plugins::LOG_PAGE );
			set_current_screen( 'plugins' );
			$this->mip->admin_menu();
			$this->assertNotContains( Mothball_Inactive_Plugins::LOG_PAGE, array_column( $submenu['plugins.php'] ?? array(), 2 ), 'Not in a site admin on multisite.' );
		}
	}

	/**
	 * The log screen's styles are added to core's admin stylesheet on that screen only.
	 *
	 * @return void
	 */
	public function test_log_styles() {
		$this->mip->log_styles();
		$this->assertSame( 10, has_action( 'admin_enqueue_scripts', array( $this->mip, 'add_log_styles' ) ) );

		wp_enqueue_style( 'common' );
		$this->mip->add_log_styles();
		$inline = implode( '', (array) wp_styles()->get_data( 'common', 'after' ) );
		$this->assertStringContainsString( '.mothball-inactive-plugins-clear input[type=radio]{margin:0}', $inline );
		$this->assertStringContainsString( 'align-items:center', $inline );
	}

	/**
	 * Entries made without a user (cron, WP-CLI) show "WordPress".
	 *
	 * @return void
	 */
	public function test_user_name_without_user() {
		$this->assertSame( 'WordPress', Mothball_Inactive_Plugins_Log::user_name( 0 ) );
	}

	/**
	 * Users who cannot activate plugins cannot see or clear the log, even with a valid nonce.
	 *
	 * @return void
	 */
	public function test_log_screen_and_clear_need_capability() {
		$this->mip->log->add( 'archive', 'mip-test-cap/mip-test-cap.php', 'Test', '1.0' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		try {
			$this->mip->render_log();
			$this->fail( 'Expected wp_die().' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'Sorry, you are not allowed to see the archive log.', $e->getMessage() );
		}

		$args     = array(
			'_wpnonce'                        => wp_create_nonce( 'mothball_inactive_plugins_log_clear' ),
			'mothball_inactive_plugins_clear' => 'all',
		);
		$_POST    = $args;
		$_REQUEST = $args;
		try {
			$this->mip->handle_log_clear();
			$this->fail( 'Expected wp_die().' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'Sorry, you are not allowed to clear the archive log.', $e->getMessage() );
		}
		$this->assertCount( 1, $this->mip->log->get_entries() );
	}

	/**
	 * Set the query arguments of a request.
	 *
	 * @param array<string, string> $args Query arguments.
	 * @return void
	 */
	private function set_request( $args ) {
		$_GET     = $args;
		$_REQUEST = $args;
	}
}
