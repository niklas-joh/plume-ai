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
 * Upgrade shots alone and is safe with parallel workers. It also pins the cached
 * usage breakdown (#1134), so the "This month on this site: …" line renders.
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
 * Known states, keyed by cookie value. `used` is credits used this month;
 * `features` is this month's breakdown (credits / actions), whose credits sum
 * to `used`. Images stay 0 while they are hidden (#996).
 */
const STATES = [
	'upgrade'                => [
		'used'     => 37,
		'features' => [
			'chat'      => [
				'credits' => 3,
				'actions' => 3,
			],
			'generator' => [
				'credits' => 24,
				'actions' => 4,
			],
			'seo'       => [
				'credits' => 10,
				'actions' => 10,
			],
			'images'    => [
				'credits' => 0,
				'actions' => 0,
			],
		],
	],
	'upgrade-out-of-credits' => [
		'used'     => 100,
		'features' => [
			'chat'      => [
				'credits' => 10,
				'actions' => 10,
			],
			'generator' => [
				'credits' => 60,
				'actions' => 10,
			],
			'seo'       => [
				'credits' => 30,
				'actions' => 30,
			],
			'images'    => [
				'credits' => 0,
				'actions' => 0,
			],
		],
	],
];

/*
 * The Calendar and Activity screens, which Plume Pro owns. The capture runs Plume AI alone, so the
 * cookie `plume_visual_runs` loads those screens from the checkout (plume-pro/ sits inside the mapped
 * plugin folder) without Freemius or Composer, and registers a background skill that is never run:
 * Activity and the proposed posts only show once a skill can run, and every Plume REST call the
 * screens make is mocked by the browser. It is its own cookie so it can sit beside a
 * `plume_visual_state` one, and it is inert outside a `local` admin request.
 */
if ( 'local' === wp_get_environment_type() && is_admin() && isset( $_COOKIE['plume_visual_runs'] ) ) {
	add_action(
		'plume_loaded',
		static function () {
			// An installed and active Plume Pro has already loaded its own screens.
			if ( ! defined( 'PLUME_PRO_VERSION' ) ) {
				$pro = PLUME_DIR . 'plume-pro/';
				if ( ! is_dir( $pro . 'includes' ) ) {
					return;
				}
				define( 'PLUME_PRO_VERSION', PLUME_VERSION );
				define( 'PLUME_PRO_FILE', $pro . 'plume-pro.php' );
				define( 'PLUME_PRO_DIR', $pro );
				spl_autoload_register(
					static function ( $class_name ) use ( $pro ) {
						if ( str_starts_with( $class_name, 'Plume\\Pro\\' ) ) {
							$file = $pro . 'includes/' . str_replace( '\\', '/', substr( $class_name, strlen( 'Plume\\Pro\\' ) ) ) . '.php';
							if ( is_readable( $file ) ) {
								require_once $file;
							}
						}
					}
				);
				if ( ! \Plume\Pro\Runs\Setup::available() ) {
					return;
				}
				\Plume\Pro\Runs\Setup::register();
			}

			// The anonymous class is built here, once Pro's classes can be loaded.
			\Plume\Pro\Runs\RunEngine::add_handler(
				'weekly-briefing',
				new class() implements \Plume\Pro\Runs\StepHandler {
					/**
					 * Capability needed to run the skill.
					 *
					 * @return string
					 */
					public function capability(): string {
						return 'edit_posts';
					}

					/**
					 * Never called: the capture mocks every run request.
					 *
					 * @param \Plume\Pro\Runs\RunContext $context Run context.
					 * @return \Plume\Pro\Runs\StepResult
					 * @throws \LogicException Always.
					 */
					public function step( \Plume\Pro\Runs\RunContext $context ): \Plume\Pro\Runs\StepResult {
						throw new \LogicException( 'The visual fixture handler never runs.' );
					}
				}
			);
		},
		// After Plume Pro's own start, when it is active.
		20
	);
}

if ( 'local' !== wp_get_environment_type() || ! is_admin() || ! isset( $_COOKIE['plume_visual_state'] ) ) {
	return;
}

$plume_visual_name = sanitize_key( wp_unslash( $_COOKIE['plume_visual_state'] ) );
if ( ! isset( STATES[ $plume_visual_name ] ) ) {
	return;
}
$plume_visual_used     = STATES[ $plume_visual_name ]['used'];
$plume_visual_features = STATES[ $plume_visual_name ]['features'];

// Literals, not class constants: the plugin's classes are not loaded yet when
// mu-plugins run.

// TierManager::SITE_OPTION. For `free`, is_site_tier_verified() is not consulted.
add_filter( 'pre_option_plume_site_tier', static fn() => 'free' );

// SiteRegistration::OPTION_TOKEN, so "Service connection" reads "Connected".
add_filter( 'pre_option_plume_site_token', static fn() => 'visual-fixture-token' );

// WorkerConfig::OPTION. A fresh entry with no facts, so the built-in figures are used, no switch is
// on and /v1/config is never asked.
add_filter( 'pre_option_plume_worker_config', static fn() => [ 'free' => [ 'expires' => time() + 60 ] ] );

// UsageTracker::SITE_USED_OPTION (#1107), for the current UTC month.
add_filter(
	'pre_option_plume_site_used',
	static fn() => [
		'month' => gmdate( 'Y_m' ),
		'used'  => $plume_visual_used,
	]
);

// UsageBreakdown::LAST_GOOD_TRANSIENT, read by UsageBreakdown::get_cached() (#1134).
add_filter(
	'pre_transient_plume_usage_breakdown_last',
	static fn() => [
		'months' => [
			[
				// Server clock, so get_cached()'s current-month check passes.
				'month'    => gmdate( 'Y-m' ),
				'recorded' => true,
				// Dense: all four features, as UsageBreakdown::normalise() writes it.
				'features' => $plume_visual_features,
				'total'    => [
					'credits' => $plume_visual_used,
					'actions' => array_sum( array_column( $plume_visual_features, 'actions' ) ),
				],
			],
		],
	]
);
// Arrow functions capture by value, so the file-scope helpers can go.
unset( $plume_visual_name, $plume_visual_used, $plume_visual_features );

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
