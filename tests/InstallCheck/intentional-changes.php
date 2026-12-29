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
	'removed:table:proposals'             => 'Planned posts are drafts now, so Plume Pro drops its table of proposals.',
	'changed:option:plume_pro_db_version' => 'Raised by the upgrade that drops the table of proposals.',
	'removed:screen:plume-plan-week'      => 'Plan my week saves drafts through the newer Plume AI, so it is off, with a notice saying so, until Plume AI is updated too.',
	'known:uninstall-keeps-prompt-meta'   => 'uninstall.php does not delete _plume_prompt post meta.',
);
