<?php
/**
 * Plugin Name:       Plume AI Agent - Writing, Pages and SEO
 * Plugin URI:        https://wpaimind.com
 * Description:       AI writer for WordPress: ask for a page in your theme's look or a blog post, review it before it is saved, and write SEO titles and descriptions.
 * Version:           2.7.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Niklas Johansson
 * Author URI:        https://github.com/niklas-joh
 * License:           GPL-2.0-or-later
 * Text Domain:       plume
 * Domain Path:       /languages
 *
 * @package Plume
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Lowest WordPress version Plume runs on. The same number as "Requires at least" above.
define( 'PLUME_MIN_WP_VERSION', '6.9' );

// WordPress checks the header on install and update, but not when files are copied by hand or
// WordPress is rolled back. Stop here, before any Plume class loads.
if ( ! is_wp_version_compatible( PLUME_MIN_WP_VERSION ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'update_core' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				/* translators: %s: WordPress version number. */
				esc_html( sprintf( __( 'Plume needs WordPress %s. Update WordPress to go on.', 'plume' ), PLUME_MIN_WP_VERSION ) )
			);
		}
	);
	return;
}

// Composer autoloader — loads Plume classes via PSR-4.
require_once __DIR__ . '/vendor/autoload.php';

define( 'PLUME_VERSION', '2.7.0' );
define( 'PLUME_FILE', __FILE__ );
define( 'PLUME_DIR', plugin_dir_path( __FILE__ ) );
define( 'PLUME_URL', plugin_dir_url( __FILE__ ) );
define( 'PLUME_BASENAME', plugin_basename( __FILE__ ) );
define( 'PLUME_HTTP_TIMEOUT', 60 ); // Seconds — LLM calls can be slow.
define( 'PLUME_WEBSITE_URL', 'https://wpaimind.com' );

// Custom PSR-4 autoloader — retained as a safety net for environments where
// the Composer vendor directory is absent (e.g. a manual plugin upload without
// running `composer install`). Composer's autoloader above takes precedence
// when available.
require_once PLUME_DIR . 'includes/Core/Autoloader.php';
Plume\Core\Autoloader::register();

// Activation / deactivation hooks (must fire before plugins_loaded).
register_activation_hook( PLUME_FILE, [ 'Plume\Core\Plugin', 'activate' ] );
register_deactivation_hook( PLUME_FILE, [ 'Plume\Core\Plugin', 'deactivate' ] );

// Boot.
add_action( 'plugins_loaded', [ 'Plume\Core\Plugin', 'instance' ] );
