<?php
/**
 * Exception thrown in place of a redirect.
 *
 * @package mothball-inactive-plugins
 */

/**
 * Thrown by the wp_redirect filter from Mothball_Inactive_Plugins_Fixtures::expect_redirect().
 *
 * The message is the redirect location.
 */
class Mothball_Inactive_Plugins_Redirect_Exception extends Exception {
}
