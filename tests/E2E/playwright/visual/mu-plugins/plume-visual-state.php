<?php
/**
 * Plugin Name: Plume visual-state fixture (test only)
 * Description: Pins server-side state for one admin request during the PR screenshot capture.
 *
 * Installed into wp-env's mu-plugins by tests/E2E/playwright/visual/visual-setup.js.
 * Never shipped (tests/ is in .distignore).
 *
 * Why it exists: the Upgrade page (TierStatusPage::render()) is rendered in PHP
 * and is only registered while the site tier is `free`, but the visual run pins
 * the whole site to `pro_managed`. Its values (tier, connection, credits used,
 * credit limit) are server state that would otherwise differ between a PR run
 * and a baseline run. The browser's `prepare()` sets the cookie
 * `plume_visual_state` on its own context only, so the override applies to the
 * Upgrade shots alone and is safe with parallel workers.
 *
 * Inert unless all of these hold: a `local` environment, an admin request, and
 * a cookie naming one of the known states.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Tests\Visual;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Known states, keyed by cookie value. `used` is credits used this month.
 */
const STATES = [
	'upgrade'                => [ 'used' => 37 ],
	'upgrade-out-of-credits' => [ 'used' => 100 ],
];

if ( 'local' !== wp_get_environment_type() || ! is_admin() || ! isset( $_COOKIE['plume_visual_state'] ) ) {
	return;
}

$plume_visual_name = sanitize_key( wp_unslash( $_COOKIE['plume_visual_state'] ) );
if ( ! isset( STATES[ $plume_visual_name ] ) ) {
	return;
}
$plume_visual_used = STATES[ $plume_visual_name ]['used'];

// Literals, not class constants: the plugin's classes are not loaded yet when
// mu-plugins run.

// TierManager::SITE_OPTION. For `free`, is_site_tier_verified() is not consulted.
add_filter( 'pre_option_plume_site_tier', static fn() => 'free' );

// SiteRegistration::OPTION_TOKEN, so "Service connection" reads "Connected".
add_filter( 'pre_option_plume_site_token', static fn() => 'visual-fixture-token' );

// 'plume_credit_limit_' . $tier in UsageTracker::get_cached_credit_limit(), so
// WorkerConfig::fetch() is never reached.
add_filter( 'pre_transient_plume_credit_limit_free', static fn() => 100 );

// UsageTracker::SITE_USED_OPTION (#1107), for the current UTC month.
add_filter(
	'pre_option_plume_site_used',
	static fn() => [
		'month' => gmdate( 'Y_m' ),
		'used'  => $plume_visual_used,
	]
);
// Arrow functions capture by value, so the file-scope helpers can go.
unset( $plume_visual_name, $plume_visual_used );

// UsageTracker::get_current_month_key(): the per-user counter reads 0, so the
// site-wide figure above is what the page shows.
add_filter(
	'get_user_metadata',
	static function ( $value, $object_id, $meta_key, $single ) {
		if ( true === $single && 'plume_credits_' . gmdate( 'Y_m' ) === $meta_key ) {
			return [ 0 ];
		}
		return $value;
	},
	10,
	4
);

// Safety net: the faked token must never reach the Worker or anything else.
add_filter(
	'pre_http_request',
	static fn() => new \WP_Error( 'plume_visual_offline', 'Outbound HTTP is disabled during the screenshot capture.' )
);
