<?php
/**
 * Base class for Mothball Inactive Plugins tests.
 *
 * @package mothball-inactive-plugins
 */

/**
 * Test case with the Mothball Inactive Plugins fixtures.
 */
abstract class Mothball_Inactive_Plugins_TestCase extends WP_UnitTestCase {

	use Mothball_Inactive_Plugins_Fixtures;

	/**
	 * Set up a clean archive and plugins folder.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->mip_set_up();
	}

	/**
	 * Remove everything the test created.
	 *
	 * @return void
	 */
	public function tear_down() {
		$this->mip_tear_down();
		parent::tear_down();
	}
}
