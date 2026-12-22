<?php
/**
 * Differences the install and upgrade check accepts: finding key => reason.
 *
 * A failed comparison prints the key to add. Keep an entry until the change has been released.
 * After that the check prints it as unused, so remove it then.
 *
 * @package Plume
 */

defined( 'WP_CLI' ) || exit;

return array(
	'known:uninstall-removes-pro-options' => 'uninstall.php deletes every plume_% option and user meta key, which includes plume_pro_*.',
	'known:uninstall-keeps-prompt-meta'   => 'uninstall.php does not delete _plume_prompt post meta.',
);
