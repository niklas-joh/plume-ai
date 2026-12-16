<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\DashboardPage;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\TelemetryHarness;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}
if ( ! defined( 'PLUME_WEBSITE_URL' ) ) {
	define( 'PLUME_WEBSITE_URL', 'https://wpaimind.com' );
}

/**
 * Unit tests for DashboardPage's data-assembly logic (get_dashboard_data()).
 *
 * Exercised indirectly via enqueue_assets()'s wp_localize_script() call, since
 * get_dashboard_data() is private — the test captures the localised payload.
 */
class DashboardPageTest extends TestCase {

	/** @var array<int, array<int, string>> Captured wp_set_script_translations() calls. */
	private array $translations = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// Credit limits come from the hardcoded fallbacks, not a memoised Worker response.
		\Plume\Tiers\WorkerConfig::reset_memo();
		Functions\when( '__' )->returnArg();
		// The payload reports Telemetry::is_available() and UTM-tagged website links.
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $v ) ) );
		TelemetryHarness::stub_url_functions();
	}

	protected function tearDown(): void {
		Telemetry::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub the WordPress functions DashboardPage::render()/enqueue_assets() call,
	 * for a given site tier, and capture the localised dashboard payload.
	 *
	 * @param string $tier             Site tier slug.
	 * @param bool   $manage_options   Whether the current user can see usage figures.
	 * @param int    $used             Simulated credits used this month.
	 * @param array  $modules          Stored plume_modules value.
	 * @return array<string, mixed> The captured `plumeDashboard` payload.
	 */
	private function render_and_capture_payload( string $tier, bool $manage_options = true, int $used = 0, array $modules = [] ): array {
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_unslash' )->alias( fn( $v ) => $v );
		Functions\when( 'current_user_can' )->justReturn( $manage_options );
		Functions\when( 'wp_create_nonce' )->justReturn( 'test-nonce' );
		Functions\when( 'esc_url_raw' )->alias( fn( $v ) => $v );
		Functions\when( 'rest_url' )->alias( fn( $v ) => 'http://example.test/wp-json/' . $v );
		Functions\when( 'wp_nonce_url' )->alias( fn( $url ) => $url );
		Functions\when( 'admin_url' )->alias( fn( $path ) => 'http://example.test/wp-admin/' . $path );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->alias(
			function ( $uid, $key ) use ( $month_key, $used ) {
				return $month_key === $key ? (string) $used : '';
			}
		);
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		// HomeSignals reads core's cached post counts and the newest post.
		Functions\when( 'wp_count_posts' )->justReturn( (object) [ 'publish' => 0 ] );
		Functions\when( 'get_posts' )->justReturn( [] );
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) use ( $tier, $modules ) {
				if ( 'plume_site_tier' === $key ) {
					return $tier;
				}
				if ( 'plume_modules' === $key ) {
					return $modules;
				}
				return $default;
			}
		);
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		$this->translations = [];
		Functions\when( 'wp_set_script_translations' )->alias(
			function ( string $handle, string $domain, string $path ): bool {
				$this->translations[] = [ $handle, $domain, $path ];
				return true;
			}
		);

		$captured = null;
		Functions\when( 'wp_localize_script' )->alias(
			function ( $handle, $object_name, $data ) use ( &$captured ) {
				$captured = $data;
			}
		);

		ob_start();
		DashboardPage::render();
		ob_end_clean();

		$this->assertIsArray( $captured );
		return $captured;
	}

	public function test_dashboard_data_lists_home_actions_by_category(): void {
		$data = $this->render_and_capture_payload( 'free' );

		$this->assertSame( [ 'content', 'images' ], array_column( $data['homeActions']['categories'], 'id' ) );
		$this->assertCount( 6, $data['homeActions']['actions'] );
	}

	public function test_dashboard_data_carries_the_home_signals_and_the_users_prefs(): void {
		$data = $this->render_and_capture_payload( 'free' );

		$this->assertTrue( $data['home']['actionLed'] );
		$this->assertSame( [ 'canManage', 'canAsk', 'voiceSet', 'posts', 'meter', 'connected', 'creditsLeft', 'resetAt', 'averages', 'voiceUrl', 'proBox' ], array_keys( $data['home']['signals'] ) );
		$this->assertFalse( $data['home']['signals']['connected'] );
		$this->assertSame( 0, $data['home']['signals']['posts']['publish'] );
		$this->assertNull( $data['home']['signals']['posts']['daysSincePublished'] );
		$this->assertSame( \Plume\Admin\HomePrefs::defaults(), $data['home']['prefs'] );
		$this->assertSame( 'http://example.test/wp-admin/admin.php?page=plume-upgrade', $data['home']['signals']['proBox']['upgradeUrl'] );
	}

	public function test_a_paid_site_gets_no_pro_box(): void {
		$paid = $this->render_and_capture_payload( 'pro_byok' );
		$this->assertNull( $paid['home']['signals']['proBox'] );
	}

	public function test_an_editor_gets_no_voice_link_credit_figure_or_pro_box(): void {
		$editor  = $this->render_and_capture_payload( 'free', false );
		$signals = $editor['home']['signals'];

		$this->assertFalse( $signals['canManage'] );
		$this->assertSame( '', $signals['voiceUrl'] );
		$this->assertNull( $signals['creditsLeft'] );
		$this->assertNull( $signals['proBox'] );
	}

	public function test_dashboard_data_includes_is_paid_field(): void {
		$data = $this->render_and_capture_payload( 'free' );
		$this->assertArrayHasKey( 'isPaid', $data );
		$this->assertFalse( $data['isPaid'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_usage_carries_a_plan_label_for_admins(): void {
		$data = $this->render_and_capture_payload( 'pro_managed' );
		$this->assertSame( 'pro_managed', $data['usage']['tier'] );
		$this->assertSame( 'Pro', $data['usage']['tier_label'] );

		$data = $this->render_and_capture_payload( 'free' );
		$this->assertSame( 'Free plan', $data['usage']['tier_label'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_usage_stays_null_for_non_admins(): void {
		$data = $this->render_and_capture_payload( 'free', false );
		$this->assertNull( $data['usage'] );
	}

	public function test_dashboard_data_is_paid_true_for_pro_managed(): void {
		$data = $this->render_and_capture_payload( 'pro_managed' );
		$this->assertTrue( $data['isPaid'] );
	}

	public function test_dashboard_data_banner_state_none_for_paid_tier(): void {
		$data = $this->render_and_capture_payload( 'pro_managed' );
		$this->assertSame( 'none', $data['bannerState'] );
	}

	public function test_dashboard_data_banner_state_none_for_free_tier_under_80_percent(): void {
		// 50/100 = 50% — below the 80% threshold.
		$data = $this->render_and_capture_payload( 'free', true, 50 );
		$this->assertSame( 'none', $data['bannerState'] );
	}

	public function test_dashboard_data_banner_state_low_credits_above_80_percent(): void {
		// 85/100 = 85% — above the 80% threshold.
		$data = $this->render_and_capture_payload( 'free', true, 85 );
		$this->assertSame( 'low_credits', $data['bannerState'] );
	}

	/**
	 * One threshold everywhere: exactly 80% shows the banner (it used to need > 80).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_data_banner_state_low_credits_at_exactly_80_percent(): void {
		$data = $this->render_and_capture_payload( 'free', true, 80 );
		$this->assertSame( 'low_credits', $data['bannerState'] );

		$data = $this->render_and_capture_payload( 'free', true, 79 );
		$this->assertSame( 'none', $data['bannerState'] );
	}

	/**
	 * Pro Managed has a monthly ceiling too, so it gets the banner as well.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_data_banner_state_low_credits_for_pro_managed(): void {
		// 425/500 = 85%; pro_managed falls back to PRO_MANAGED_CREDITS without a Worker.
		$data = $this->render_and_capture_payload( 'pro_managed', true, 425 );
		$this->assertSame( 'low_credits', $data['bannerState'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_data_banner_state_none_for_pro_byok(): void {
		$data = $this->render_and_capture_payload( 'pro_byok', true, 99999 );
		$this->assertSame( 'none', $data['bannerState'] );
		$this->assertNull( $data['creditStatus'] );
	}

	/**
	 * An own-key default provider is not metered, so there is no banner.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_data_banner_state_none_for_own_key_default(): void {
		$original = getenv( 'CLAUDE_API_KEY' );
		putenv( 'CLAUDE_API_KEY=sk-test' );
		try {
			$data = $this->render_and_capture_payload( 'free', true, 85 );
		} finally {
			false === $original ? putenv( 'CLAUDE_API_KEY' ) : putenv( 'CLAUDE_API_KEY=' . $original );
		}

		$this->assertSame( 'none', $data['bannerState'] );
		$this->assertSame( 85, $data['creditStatus']['percent_used'] );
		$this->assertFalse( $data['creditStatus']['is_low'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_data_carries_credit_status_and_no_usage_reset_at(): void {
		$data = $this->render_and_capture_payload( 'free', true, 85 );

		$this->assertSame( [ 'percent_used', 'is_low', 'reset_at' ], array_keys( $data['creditStatus'] ) );
		$this->assertSame( 85, $data['creditStatus']['percent_used'] );
		$this->assertTrue( $data['creditStatus']['is_low'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-01T00:00:00Z$/', $data['creditStatus']['reset_at'] );
		$this->assertArrayNotHasKey( 'reset_at', $data['usage'], 'The reset moment is sent once, in creditStatus.' );
	}

	/**
	 * Editors must not be linked to Settings, which they cannot open.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_settings_url_is_empty_for_editors(): void {
		$data = $this->render_and_capture_payload( 'free', false, 85 );
		$this->assertSame( '', $data['settingsUrl'] );
		$this->assertSame( 'low_credits', $data['bannerState'] );

		$data = $this->render_and_capture_payload( 'free', true );
		$this->assertSame( 'http://example.test/wp-admin/admin.php?page=plume-settings', $data['settingsUrl'] );
	}

	/**
	 * The briefing deep-links into the SEO and Images screens.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_data_includes_flow_urls(): void {
		$data = $this->render_and_capture_payload( 'free' );
		$this->assertSame(
			[
				'seo'    => 'http://example.test/wp-admin/admin.php?page=plume-seo',
				'images' => 'http://example.test/wp-admin/admin.php?page=plume-images',
			],
			$data['flowUrls']
		);

		// current_user_can() is stubbed for every capability, so this is a user without edit_posts.
		$data = $this->render_and_capture_payload( 'free', false );
		$this->assertSame( [ 'seo' => '', 'images' => '' ], $data['flowUrls'] );
	}

	public function test_dashboard_data_does_not_include_is_pro_key(): void {
		$data = $this->render_and_capture_payload( 'free' );
		$this->assertArrayNotHasKey( 'isPro', $data, 'isPro must be renamed to isPaid entirely, not kept alongside it.' );
	}

	/**
	 * The Dashboard's script must load the plugin's JSON translations.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_enqueue_loads_script_translations(): void {
		$this->render_and_capture_payload( 'free' );
		$this->assertContains( [ 'plume-admin', 'plume', PLUME_DIR . 'languages' ], $this->translations );
	}

	public function test_website_links_carry_utm_tags(): void {
		$data = $this->render_and_capture_payload( 'free' );
		$this->assertSame( 'https://wpaimind.com/pricing?utm_source=plugin&utm_medium=dashboard', $data['urls']['upgrade'] );
		$this->assertSame( 'https://wpaimind.com/docs?utm_source=plugin&utm_medium=dashboard', $data['urls']['docs'] );
		$this->assertSame(
			'https://wpaimind.com/docs/getting-started?utm_source=plugin&utm_medium=dashboard&utm_content=getting_started',
			$data['resourceUrls']['gettingStarted']
		);
		$this->assertSame( 'http://example.test/wp-admin/admin.php?page=plume-chat', $data['urls']['chat'], 'Admin links are untouched.' );
	}

	/**
	 * SEO and Images are on by default, so their tiles link to the screens.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_urls_include_seo_and_images_by_default(): void {
		$data = $this->render_and_capture_payload( 'free' );

		$this->assertSame( 'http://example.test/wp-admin/admin.php?page=plume-seo', $data['urls']['seo'] );
		$this->assertSame( 'http://example.test/wp-admin/admin.php?page=plume-images', $data['urls']['images'] );
	}

	/**
	 * A disabled module's screen is not registered, so its URL is left out and
	 * the dashboard drops the tile (#1106).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_dashboard_urls_omit_disabled_modules(): void {
		$data = $this->render_and_capture_payload( 'free', true, 0, [ 'seo' => false, 'images' => false ] );

		$this->assertArrayNotHasKey( 'seo', $data['urls'] );
		$this->assertArrayNotHasKey( 'images', $data['urls'] );
		$this->assertArrayHasKey( 'chat', $data['urls'] );
	}

	public function test_dashboard_data_includes_telemetry_keys(): void {
		$data = $this->render_and_capture_payload( 'free' );
		$this->assertSame( 'unset', $data['telemetryConsent'] );
		$this->assertTrue( $data['telemetryAvailable'] );
	}

	public function test_consent_card_is_not_offered_to_users_who_cannot_save_it(): void {
		$data = $this->render_and_capture_payload( 'free', false );
		$this->assertFalse( $data['telemetryAvailable'] );
	}
}
