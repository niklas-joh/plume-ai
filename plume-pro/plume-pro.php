<?php
/**
 * Plugin Name:       Plume Pro
 * Plugin URI:        https://wpaimind.com/pro/
 * Description:       A content calendar, Plan my week, more page section layouts and a larger monthly allowance for Plume AI. Needs Plume AI to be installed and active.
 * Version:           2.7.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Requires Plugins:  plume
 * Author:            Niklas Johansson
 * Author URI:        https://github.com/niklas-joh
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:        https://api.freemius.com
 * Text Domain:       plume-pro
 * Domain Path:       /languages
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PLUME_PRO_VERSION', '2.7.0' );
define( 'PLUME_PRO_FILE', __FILE__ );
define( 'PLUME_PRO_DIR', plugin_dir_path( __FILE__ ) );
define( 'PLUME_PRO_BASENAME', plugin_basename( __FILE__ ) );

// Extension API major this version of Plume Pro is built against (Plume\Extension\Api::VERSION_MAJOR).
define( 'PLUME_PRO_REQUIRED_API_MAJOR', 1 );

// A development checkout without `composer install` has no autoloader and no
// Freemius SDK. Release zips always include both.
if ( ! is_readable( PLUME_PRO_DIR . 'vendor/autoload.php' ) ) {
	return;
}

// Loads Plume\Pro\* and the Freemius SDK (its start.php is a Composer "files" entry).
require_once PLUME_PRO_DIR . 'vendor/autoload.php';

// Action Scheduler runs the background work. It registers itself and the newest copy on the site wins,
// so it has to load while the plugin file does. WordPress also loads this file late, to activate or delete
// the plugin. It is left out then: its shutdown work would look for files that have just been deleted.
if ( ! did_action( 'plugins_loaded' ) && is_readable( PLUME_PRO_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
	require_once PLUME_PRO_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
}

if ( ! function_exists( 'plume_pro_fs' ) ) {
	/**
	 * The Freemius SDK instance for Plume Pro.
	 *
	 * @since 2.4.0
	 * @return \Freemius|null The SDK instance, or null while the Freemius product
	 *                        settings are missing on this site.
	 */
	function plume_pro_fs(): ?\Freemius {
		return \Plume\Pro\Licensing\Freemius::instance();
	}

	// Freemius must start while the plugin file loads so it can hook activation.
	plume_pro_fs();
	/**
	 * Fires once the Freemius SDK for Plume Pro has started.
	 *
	 * @since 2.4.0
	 */
	do_action( 'plume_pro_fs_loaded' );
}

\Plume\Pro\Core\Plugin::boot();
