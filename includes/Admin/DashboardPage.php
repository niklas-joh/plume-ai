<?php
/**
 * Admin page rendering the Plume dashboard.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\ModuleRegistry;
use Plume\Telemetry\Consent;
use Plume\Telemetry\Telemetry;
use Plume\Telemetry\Utm;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierConfig;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageTracker;

/**
 * Renders the Plume dashboard admin page.
 *
 * Also handles the "Run setup again" GET action, which clears the
 * onboarding-seen flag and redirects back to the dashboard root.
 *
 * @since 1.0.0
 */
class DashboardPage {

	/**
	 * Handle the optional run-setup action, then output the page markup and enqueue assets.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function render(): void {
		// Handle "Run setup again" — nonce-protected GET action.
		if (
			isset( $_GET['run_setup'], $_GET['_wpnonce'] ) &&
			wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'plume_run_setup' ) &&
			current_user_can( 'manage_options' )
		) {
			delete_option( 'plume_onboarding_seen' );
			wp_safe_redirect( admin_url( 'admin.php?page=plume' ) );
			exit;
		}

		self::enqueue_assets();
		echo '<div id="plume-dashboard" class="plume-page"></div>';
	}

	/**
	 * Enqueue the admin script and stylesheet, and localise dashboard data.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function enqueue_assets(): void {
		$asset_file = PLUME_DIR . 'assets/admin/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		wp_enqueue_script(
			'plume-admin',
			PLUME_URL . 'assets/admin/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-i18n', 'wp-api-fetch' ] ),
			$asset['version'],
			true
		);

		wp_set_script_translations( 'plume-admin', 'plume', PLUME_DIR . 'languages' );

		wp_enqueue_style(
			'plume-admin',
			PLUME_URL . 'assets/admin/index.css',
			[],
			$asset['version']
		);

		wp_localize_script(
			'plume-admin',
			'plumeDashboard',
			self::get_dashboard_data()
		);
	}

	/**
	 * Assemble the data object passed to the dashboard React app.
	 *
	 * Determines the banner state: any tier with a monthly credit limit (free,
	 * pro_managed) sees the low-credits banner once CreditStatus reports it low
	 * (UsageTracker::LOW_CREDITS_THRESHOLD, metered default provider only);
	 * pro_byok has no limit and never sees it.
	 *
	 * @since 1.0.0
	 * @since 1.11.0 Removed the ProviderSettings/own-API-key lookup — that
	 *                      signal no longer suppresses the banner on its own;
	 *                      replaced isPro with isPaid and the free_tier banner
	 *                      state with free_tier_low_credits (usage-threshold-gated).
	 * @since 2.3.0 Website links carry UTM tags; adds telemetryConsent and telemetryAvailable;
	 *                      low-credits banner from CreditStatus (state low_credits, any limited tier);
	 *                      adds creditStatus and settingsUrl; omits the seo/images URLs of disabled modules;
	 *                      adds flowUrls.
	 * @since 2.4.0 Adds homeActions, the visible actions and their categories.
	 * @since NEXT_VERSION Adds home: the action led layout switch, the ranking signals and the person's home preferences.
	 * @return array<string, mixed> Associative array of localised dashboard data.
	 */
	private static function get_dashboard_data(): array {
		$is_paid       = TierManager::is_paid();
		$usage         = UsageTracker::get_usage();
		$credit_status = CreditStatus::from_usage( $usage );

		$banner_state = ( null !== $credit_status && $credit_status['is_low'] ) ? 'low_credits' : 'none';
		$modules      = new ModuleRegistry();

		return [
			'bannerState'        => $banner_state,
			'onboardingSeen'     => (bool) get_option( 'plume_onboarding_seen', false ),
			'isPaid'             => $is_paid,
			'usage'              => current_user_can( 'manage_options' )
				? array_merge( $usage, [ 'tier_label' => TierConfig::tier_label( (string) $usage['tier'] ) ] )
				: null,
			'version'            => PLUME_VERSION,
			'nonce'              => wp_create_nonce( 'wp_rest' ),
			'restUrl'            => esc_url_raw( rest_url( 'plume/v1' ) ),
			'runSetupUrl'        => wp_nonce_url(
				admin_url( 'admin.php?page=plume&run_setup=1' ),
				'plume_run_setup'
			),
			// A disabled module's screen is not registered, so its URL is left out
			// and the dashboard drops the tile instead of linking to "not allowed".
			// Only the seo/images keys are conditional, so they are omitted
			// explicitly rather than filtering the whole array for falsy values.
			'urls'               => array_merge(
				[
					'chat'      => admin_url( 'admin.php?page=plume-chat' ),
					'generator' => admin_url( 'admin.php?page=plume-generator' ),
					'usage'     => admin_url( 'admin.php?page=plume-usage' ),
					'settings'  => admin_url( 'admin.php?page=plume-settings' ),
					'posts'     => admin_url( 'edit.php' ),
					'upgrade'   => Utm::tag( PLUME_WEBSITE_URL . '/pricing', 'dashboard' ),
					'docs'      => Utm::tag( PLUME_WEBSITE_URL . '/docs', 'dashboard' ),
					'support'   => Utm::tag( PLUME_WEBSITE_URL . '/support', 'dashboard' ),
				],
				$modules->is_enabled( 'images' ) ? [ 'images' => admin_url( 'admin.php?page=plume-images' ) ] : [],
				$modules->is_enabled( 'seo' ) ? [ 'seo' => admin_url( 'admin.php?page=plume-seo' ) ] : []
			),
			'resourceUrls'       => [
				'gettingStarted' => Utm::tag( PLUME_WEBSITE_URL . '/docs/getting-started', 'dashboard', 'getting_started' ),
				'promptTips'     => Utm::tag( PLUME_WEBSITE_URL . '/docs/prompt-tips', 'dashboard', 'prompt_tips' ),
				'apiKeySetup'    => Utm::tag( PLUME_WEBSITE_URL . '/docs/api-key-setup', 'dashboard', 'api_key_setup' ),
				'changelog'      => Utm::tag( PLUME_WEBSITE_URL . '/changelog', 'dashboard', 'changelog' ),
			],
			// Usage sharing: the onboarding consent card shows only when unset and available.
			// Saving the choice needs manage_options (POST /settings), so the card is never
			// offered to users who could not save it.
			'telemetryConsent'   => Consent::get(),
			'telemetryAvailable' => current_user_can( 'manage_options' ) && Telemetry::is_available(),
			// Percentage, low flag and reset date only, so it is safe for editors too.
			'creditStatus'       => $credit_status,
			// Empty without manage_options, so the banner never links editors to Settings.
			'settingsUrl'        => AdminMenu::settings_url(),
			// Deep links for the content briefing; the dashboard localises no plumeData.
			'flowUrls'           => AdminMenu::flow_urls(),
			// Actions grouped by category for the "Browse everything" directory.
			'homeActions'        => HomeActions::payload(),
			// Nested so the booleans and null survive wp_localize_script(), which casts top level scalars to strings.
			'home'               => [
				'actionLed' => HomeSignals::action_led(),
				'signals'   => HomeSignals::data(),
				'prefs'     => HomePrefs::get( get_current_user_id() ),
			],
		];
	}
}
