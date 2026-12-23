<?php
/**
 * Differences the install and upgrade check accepts: finding key => reason.
 *
 * A failed comparison prints the key to add. Keep an entry until the change has been released.
 * After that the check prints it as unused, so remove it then. An entry for lasting behaviour,
 * such as what uninstall keeps, stays and is not reported.
 *
 * @package Plume
 */

defined( 'WP_CLI' ) || exit;

return array(
	'left:table:runs'                     => 'Deleting Plume AI keeps the run tables while Plume Pro has settings on the site.',
	'left:table:proposals'                => 'Deleting Plume AI keeps the run tables while Plume Pro has settings on the site.',
	'known:uninstall-keeps-prompt-meta'   => 'uninstall.php does not delete _plume_prompt post meta.',
);
