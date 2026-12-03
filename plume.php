<?php
/**
 * Plugin Name:       Plume AI - Write and Design
 * Plugin URI:        https://wpaimind.com
 * Description:       AI-powered writing, image generation, and content design tools for WordPress.
 * Version:           2.3.0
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

if ( function_exists( 'plume_fs' ) ) {
	// A second copy of the plugin (free and paid) is loading: let Freemius deactivate the free one.
	plume_fs()->set_basename( true, __FILE__ );
} else {
	// Verify TLS for every Freemius request: the SDK defaults to not verifying it and can fall back to plain HTTP.
	if ( ! defined( 'FS_SDK__SSLVERIFY' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant name is fixed by the Freemius SDK.
		define( 'FS_SDK__SSLVERIFY', true );
	}

	/**
	 * DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE
	 * `function_exists` CALL ABOVE TO PROPERLY WORK.
	 */
	// phpcs:disable Generic.WhiteSpace.DisallowSpaceIndent, Generic.WhiteSpace.ScopeIndent, WordPress.Arrays.MultipleStatementAlignment, Modernize.FunctionCalls.Dirname, PEAR.Functions.FunctionCallSignature, Squiz.Commenting.FunctionComment -- Owner-supplied Freemius snippet, kept verbatim.
	// @phpstan-ignore booleanNot.alwaysTrue (Freemius's own guard against loading twice)
if ( ! function_exists( 'plume_fs' ) ) {
    // Create a helper function for easy SDK access.
    function plume_fs() {
        global $plume_fs;

        if ( ! isset( $plume_fs ) ) {
            // Include Freemius SDK.
            require_once dirname( __FILE__ ) . '/vendor/freemius/start.php';

            $plume_fs = fs_dynamic_init( array(
                'id'                  => '47394',
                'slug'                => 'plume',
                'premium_slug'        => 'plume-ai-pro',
                'type'                => 'plugin',
                'public_key'          => 'pk_13a5ffff46c6804c7d02f772f9eeb',
                'is_premium'          => true,
                'is_premium_only'     => true,
                'has_addons'          => false,
                'has_paid_plans'      => true,
                'is_org_compliant'    => true,
                // Automatically removed in the free version. If you're not using the
                // auto-generated free version, delete this line before uploading to wp.org.
                'wp_org_gatekeeper'   => 'OA7#BoRiBNqdf52FvzEf!!074aRLPs8fspif$7K1#4u4Csys1fQlCecVcUTOs2mcpeVHi#C2j9d09fOTvbC0HloPT7fFee5WdS3G',
                'menu'                => array(
                    'slug'           => 'plume',
                    'contact'        => false,
                ),
            ) );
        }

        return $plume_fs;
    }

    // Init Freemius.
    plume_fs();
    // Signal that SDK was initiated.
    do_action( 'plume_fs_loaded' );
}
	// phpcs:enable

	// Composer autoloader — loads Plume classes via PSR-4.
	require_once __DIR__ . '/vendor/autoload.php';

	define( 'PLUME_VERSION', '2.3.0' );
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
}
