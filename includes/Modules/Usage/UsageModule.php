<?php
/**
 * Usage module — REST routes and asset enqueuing for the usage dashboard.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Usage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Admin\AdminMenu;
use Plume\Admin\ChatPage;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierConfig;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageBreakdown;
use Plume\Tiers\UsageTracker;

/**
 * Registers the Usage admin page assets and REST endpoint.
 */
class UsageModule {

	/**
	 * Register WordPress hooks for this module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	/**
	 * Enqueue usage-module assets on the usage admin page only.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Localises websiteUrl and settingsUrl for the credit actions.
	 * @param string $hook Current admin page hook suffix (unused; page detection uses $_GET).
	 * @return void
	 */
	public static function enqueue_assets( string $hook ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by admin_enqueue_scripts hook signature.
		if ( ! isset( $_GET['page'] ) || 'plume-usage' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$asset_file = PLUME_DIR . 'assets/usage/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		\wp_enqueue_script(
			'plume-usage',
			PLUME_URL . 'assets/usage/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-usage', 'plume', PLUME_DIR . 'languages' );

		\wp_localize_script(
			'plume-usage',
			'plumeData',
			[
				'nonce'         => \wp_create_nonce( 'wp_rest' ),
				'restUrl'       => \esc_url_raw( \rest_url( 'plume/v1' ) ),
				'currentPostId' => 0,
				'isPaid'        => TierManager::is_paid(),
				'siteTitle'     => \get_bloginfo( 'name' ),
				// For the credit actions (own key, more credits) on the quota card.
				'websiteUrl'    => PLUME_WEBSITE_URL,
				'settingsUrl'   => AdminMenu::settings_url(),
				'connection'    => ChatPage::connection_data(),
			]
		);

		\wp_enqueue_style(
			'plume-usage',
			PLUME_URL . 'assets/usage/index.css',
			[],
			$asset['version']
		);
	}

	/**
	 * Register the /plume/v1/usage REST route.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register_routes(): void {
		\register_rest_route(
			'plume/v1',
			'/usage',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ self::class, 'get_usage' ],
				'permission_callback' => fn() => \current_user_can( 'manage_options' ),
			]
		);
	}

	/**
	 * Return the current user's token usage summary.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Adds reset_at, is_low and the site-wide per-feature 'breakdown' (null when unavailable).
	 * @param \WP_REST_Request $request Incoming REST request (unused).
	 * @return \WP_REST_Response
	 */
	public static function get_usage( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP_REST_Server callback signature.
		// Fetched first: a fresh breakdown records the Worker's site-wide figure (#1107),
		// which get_usage() below then reflects in the headline on this same load.
		$breakdown = UsageBreakdown::get();
		$usage     = UsageTracker::get_usage();
		$status    = CreditStatus::from_usage( $usage );

		return new \WP_REST_Response(
			[
				'tier'       => $usage['tier'],
				'tier_label' => TierConfig::tier_label( (string) $usage['tier'] ),
				'used'       => $usage['used'],
				'limit'      => $usage['limit'],
				'remaining'  => $usage['remaining'],
				'can_use'    => $usage['can_use'],
				// The fallback only runs for pro_byok (no limit), where the screen shows ∞ and no date.
				'reset_at'   => $status['reset_at'] ?? UsageTracker::get_reset_at_iso(),
				'is_low'     => (bool) ( $status['is_low'] ?? false ),
				// Only here, never in UsageTracker::get_usage(): that runs on every admin
				// load and must not gain a network call.
				'breakdown'  => $breakdown,
			]
		);
	}
}
