<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;
use Plume\Admin\TierStatusPage;
use Plume\Tiers\UsageBreakdown;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}

class TierStatusPageTest extends TestCase {

	use ProducedBreakdownFixture;

	/** @var list<string> URLs passed to wp_remote_get() during the test. */
	private array $requested_urls = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		WorkerAnswers::unreachable();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Stub all WP display functions used by render().
	 */
	private function stub_display_functions(): void {
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html_e' )->echoArg();
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'get_admin_page_title' )->justReturn( 'Plume AI - Write and Design - Plan &amp; Usage' );
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'http://example.com/wp-admin/' . ltrim( $path, '/' ) );
		Functions\when( 'wp_nonce_url' )->alias( fn( $url, $action ) => $url . '&_wpnonce=nonce-' . $action );
		// A site on UTC: the reset sentence names the day only.
		Functions\when( 'wp_date' )->alias( fn( $format, $ts ) => gmdate( $format, $ts ) );
	}

	/**
	 * Stub get_option and get_user_meta for a given tier and registration state.
	 *
	 * On a credit-limit cache miss for a registered, limited tier, render() reaches
	 * UsageTracker::get_cached_credit_limit(), which fetches the live limit from the
	 * Worker via wp_remote_get(). That network call is stubbed to a WP_Error here so
	 * the fetch falls back to the hardcoded constants these assertions expect, without
	 * hitting the network during unit tests.
	 *
	 * @param string $tier       One of: free, pro_managed, pro_byok.
	 * @param bool   $registered Whether the site has a stored token.
	 * @param int    $used       Credits used this month (ignored for unlimited tiers).
	 * @param array|null $breakdown Value of UsageBreakdown::LAST_GOOD_TRANSIENT, or null for none.
	 * @param bool       $usage_on  Whether the Usage module is on. Off by default, so the credit rows are printed.
	 */
	private function stub_tier_and_registration( string $tier, bool $registered, int $used = 0, ?array $breakdown = null, bool $usage_on = false ): void {
		$month_key = 'plume_usage_' . gmdate( 'Y_m' );
		$token     = $registered ? 'test-site-token' : '';

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->alias(
			function ( int $user_id, string $key, bool $single = false ) use ( $month_key, $used ): string {
				if ( $month_key === $key ) {
					return (string) $used;
				}
				return '';
			}
		);
		Functions\when( 'get_transient' )->alias(
			fn( $key ) => UsageBreakdown::LAST_GOOD_TRANSIENT === $key ? ( $breakdown ?? false ) : false
		);
		Functions\when( 'set_transient' )->justReturn( true );
		$this->requested_urls = [];
		Functions\when( 'wp_remote_get' )->alias(
			function ( string $url ) {
				$this->requested_urls[] = $url;
				return new \WP_Error( 'http_request_failed', 'stubbed' );
			}
		);
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_option' )->alias(
			function ( string $key, $default = null ) use ( $token, $tier, $usage_on ) {
				if ( 'plume_modules' === $key ) {
					return [ 'usage' => $usage_on ];
				}
				if ( 'plume_connection' === $key ) {
					return '' !== $token ? 'managed' : $default;
				}
				if ( 'plume_site_token' === $key ) {
					return $token;
				}
				if ( 'plume_site_tier' === $key ) {
					return $tier;
				}
				return $default;
			}
		);
	}

	/**
	 * The key that wrote has gone and nobody has chosen since.
	 */
	public function test_a_site_waiting_for_a_choice_is_sent_to_make_one(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );
		$options = [
			'plume_connection' => 'managed',
			'plume_own_writer' => 1,
			'plume_modules'    => [ 'usage' => true ],
		];
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = null ) => $options[ $key ] ?? $default );

		ob_start();
		TierStatusPage::render_sections();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Waiting for a choice of connection', $html );
		$this->assertStringContainsString( 'The larger allowance applies when Plume uses Plume credits.', $html );
		$this->assertStringContainsString( 'http://example.com/wp-admin/admin.php?page=plume', $html );
		$this->assertStringNotContainsString( 'Not connected yet', $html );
	}

	public function test_a_site_writing_with_its_own_key_is_told_where_the_allowance_applies(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );
		$options = [
			'plume_default_provider' => 'ollama',
			'plume_modules'          => [ 'usage' => true ],
		];
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = null ) => $options[ $key ] ?? $default );

		ob_start();
		TierStatusPage::render_sections();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'The larger allowance applies when Plume uses Plume credits.', $html );
	}

	/**
	 * The site chose Claude through WordPress, then made Ollama its default provider.
	 */
	public function test_a_site_that_bypasses_its_claude_connection_is_not_called_unconnected(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );
		$options = [
			'plume_connection'       => 'connected',
			'plume_default_provider' => 'ollama',
			'plume_modules'          => [ 'usage' => true ],
		];
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = null ) => $options[ $key ] ?? $default );

		ob_start();
		TierStatusPage::render_sections();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Using your own API key or Ollama', $html );
		$this->assertStringNotContainsString( 'Not connected yet', $html );
	}

	// ── Capability guard ─────────────────────────────────────────────────────

	public function test_render_produces_no_output_when_user_lacks_manage_options(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		// No display stubs needed — render() must exit before any output.

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	// ── Licence card ──────────────────────────────────────────────────────────

	/**
	 * @dataProvider provide_tiers
	 * @param string $tier Tier to render.
	 */
	public function test_render_shows_the_licence_card_on_every_tier( string $tier ): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( $tier, true );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Already bought Plume Pro?', $output );
		$this->assertStringContainsString( 'https://customers.freemius.com/store/23302/', $output );
	}

	/** @return array<string, array{string}> */
	public static function provide_tiers(): array {
		return [
			'free'        => [ 'free' ],
			'pro_managed' => [ 'pro_managed' ],
			'pro_byok'    => [ 'pro_byok' ],
		];
	}

	// ── Proxy connection status row ───────────────────────────────────────────

	public function test_render_shows_connected_status_when_registered(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Connected', $output );
		$this->assertStringNotContainsString( 'Not connected', $output );
	}

	public function test_render_shows_not_connected_status_when_not_registered(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', false );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Not connected', $output );
		$this->assertStringNotContainsString( 'plume-status--active', $output );
	}

	// ── Upgrade section — checkout URLs ──────────────────────────────────────

	public function test_render_replaces_the_pro_managed_buttons_with_plume_pro_for_free_tier(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 1000 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Get Plume Pro', $output );
		$this->assertStringContainsString( 'admin-post.php?action=plume_upgrade&plan=pro&_wpnonce=nonce-plume_upgrade', $output );
		$this->assertStringNotContainsString( 'plan=monthly', $output );
		$this->assertStringNotContainsString( 'plan=annual', $output );
		$this->assertStringNotContainsString( 'Pro Managed', $output );
		// The link goes through the redirect, so the checkout address is not in the page.
		$this->assertStringNotContainsString( 'checkout.freemius.com', $output );
	}

	public function test_render_hides_the_plume_pro_button_when_the_link_is_switched_off(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 1000 );
		Filters\expectApplied( 'plume_checkout_pro_enabled' )->andReturn( false );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'Get Plume Pro', $output );
		$this->assertStringNotContainsString( 'plan=pro', $output );
		// The own-key route stays, so the card never ends up with no way forward.
		$this->assertStringContainsString( 'Use your own API key', $output );
	}

	public function test_render_makes_no_promise_about_credits_for_plume_pro(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 1000 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'managed credits', $output );
		$this->assertStringNotContainsString( '500 credits', $output );
	}

	public function test_render_does_not_offer_plume_pro_to_a_pro_managed_site(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'pro_managed', true, 100000 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'Get Plume Pro', $output );
		$this->assertStringNotContainsString( 'plan=pro', $output );
	}

	public function test_render_offers_own_api_key_settings_link_instead_of_byok_checkout(): void {
		// BYOK is free on every plan (WP.org Guideline 5), so the upgrade card
		// links to Settings rather than a checkout.
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 1000 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Use your own API key', $output );
		$this->assertStringContainsString( 'page=plume-settings', $output );
	}

	public function test_the_upgrade_card_offers_claude_through_wordpress_where_new_keys_are_not_taken(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 1000 );
		\Patchwork\redefine( 'Plume\Core\OwnKeyEnding::for_credit_actions', fn() => [ 'useConnector' => true, 'needsUpdate' => '' ] );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Use your own Claude account', $output );
		$this->assertStringContainsString( 'your own Claude account, connected in WordPress, uses no Plume credits', $output );
		$this->assertStringNotContainsString( 'API key', $output );
		$this->assertStringContainsString( 'Get Plume Pro', $output );
	}

	public function test_an_old_wordpress_is_told_what_plume_pro_will_need_instead_of_being_sold_it(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 1000 );
		\Patchwork\redefine( 'Plume\Core\OwnKeyEnding::for_credit_actions', fn() => [ 'useConnector' => false, 'needsUpdate' => 'Version 3.0, which is still to come, will need WordPress 7.0.' ] );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Plume Pro will require WordPress 7.0 from version 3.0, which is still to come.', $output );
		$this->assertStringNotContainsString( 'plan=pro', $output );
		$this->assertStringContainsString( 'Use your own API key', $output );
	}

	public function test_render_omits_upgrade_section_for_pro_managed_tier(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'pro_managed', true, 100000 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'plume_upgrade', $output );
	}

	public function test_site_token_is_not_printed_in_the_page(): void {
		// The checkout redirect is built server-side by UpgradeRedirect::handle() after
		// its manage_options check, so the token never appears in the page markup.
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 0 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'test-site-token', $output );
	}

	// ── Credits copy (renamed from tokens) ────────────────────────────────────

	public function test_render_shows_credits_used_and_remaining_labels_for_limited_tier(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 50 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Credits used this month', $output );
		$this->assertStringContainsString( 'Credits remaining', $output );
		$this->assertStringNotContainsString( 'Tokens used', $output );
		$this->assertStringNotContainsString( 'Tokens remaining', $output );
	}

	public function test_the_plan_table_shows_the_same_bar_as_the_usage_screen(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );

		$this->assertStringContainsString(
			'<progress class="plume-progress" max="100" value="0" aria-label="Monthly credit usage">0%</progress>',
			$this->sections()
		);
	}

	public function test_render_shows_no_credit_limit_copy_for_pro_byok(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'pro_byok', true );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'No credit limit', $output );
	}

	public function test_render_upgrade_card_points_to_the_own_key_route_without_a_credit_limit(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 50 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'no credit limit', $output );
	}

	// ── "Manage your API keys" link ───────────────────────────────────────────

	public function test_render_shows_api_keys_link_for_pro_byok_tier(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'pro_byok', true );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Manage your API keys', $output );
		$this->assertStringContainsString( 'plume-settings', $output );
	}

	public function test_render_omits_api_keys_link_for_free_tier(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', false );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'Manage your API keys', $output );
	}

	public function test_render_shows_api_keys_link_for_pro_managed_tier(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'pro_managed', true );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Manage your API keys', $output );
		$this->assertStringContainsString( 'plume-settings', $output );
	}

	// ── Credits reset row ─────────────────────────────────────────────────────

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_when_credits_reset_for_a_limited_tier(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Credits reset', $output );
		$this->assertStringContainsString( \Plume\Tiers\UsageTracker::format_reset_sentence(), $output );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_reset_row_without_a_limit(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'pro_byok', true );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'Credits reset', $output );
	}

	// ── What this month produced (#1134) ─────────────────────────────────────

	/**
	 * Render the page with the formatter's gettext functions stubbed.
	 *
	 * @return string Page HTML.
	 */
	private function render_page(): string {
		Functions\when( '_n' )->alias( fn( $single, $plural, $n ) => 1 === $n ? $single : $plural );
		Functions\when( '_x' )->returnArg();

		ob_start();
		TierStatusPage::render_sections();
		$output = (string) ob_get_clean();

		$this->assertSame( [], preg_grep( '#/v1/usage-breakdown#', $this->requested_urls ), 'The page must read the breakdown from cache only.' );
		return $output;
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_what_this_month_produced_under_the_credits_meter(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 37, $this->breakdown() );

		$output = $this->render_page();

		$this->assertMatchesRegularExpression(
			'#Credits used this month</th>\s*<td>(?:(?!</td>).)*</progress>\s*<p class="description">This month on this site: 12 drafts, 30 SEO suggestions\.</p>\s*</td>#s',
			$output
		);
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_produced_line_without_a_cached_breakdown(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 37 );

		$this->assertStringNotContainsString( 'This month on this site', $this->render_page() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_produced_line_for_last_months_copy(): void {
		$this->stub_display_functions();
		$last_month = gmdate( 'Y-m', (int) strtotime( 'first day of last month' ) );
		$this->stub_tier_and_registration( 'free', true, 37, $this->breakdown( $last_month ) );

		$this->assertStringNotContainsString( 'This month on this site', $this->render_page() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_produced_line_for_pro_byok(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'pro_byok', true, 0, $this->breakdown() );

		$output = $this->render_page();

		$this->assertStringContainsString( 'No credit limit', $output );
		$this->assertStringNotContainsString( 'This month on this site', $output );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_escapes_the_produced_line(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 37, $this->breakdown() );
		Functions\when( 'esc_html' )->alias( fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( '__' )->alias( fn( $s ) => 'This month on this site: %s.' === $s ? '<b>%s</b>' : $s );

		$output = $this->render_page();

		$this->assertStringContainsString( '&lt;b&gt;12 drafts, 30 SEO suggestions&lt;/b&gt;', $output );
		$this->assertStringNotContainsString( '<b>', $output );
	}

	// ── Shared page header and screen layout ─────────────────────────────────

	public function test_render_uses_the_shared_screen_and_page_header(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 50 );

		ob_start();
		TierStatusPage::render_sections();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'plume-screen plume-screen--page', $output );
		$this->assertStringContainsString( '<header class="plume-page-header">', $output );
		$this->assertStringContainsString( 'class="plume-screen__body"', $output );
		$this->assertStringContainsString( 'Your plan, credits and connection to the Plume service.', $output );
		$this->assertSame( 1, substr_count( $output, '<h1' ) );
		// No .wrap: core's common.js would move notices under `.wrap h1`.
		$this->assertStringNotContainsString( 'class="wrap"', $output );
	}

	public function test_render_never_prints_a_plan_slug(): void {
		$this->stub_display_functions();

		foreach ( [ 'free', 'pro_managed', 'pro_byok' ] as $tier ) {
			$this->stub_tier_and_registration( $tier, true, 50 );

			ob_start();
			TierStatusPage::render_sections();
			$output = ob_get_clean();

			$this->assertStringNotContainsString( 'pro_managed', $output, "Slug printed for tier {$tier}." );
			$this->assertStringNotContainsString( 'pro_byok', $output, "Slug printed for tier {$tier}." );
		}
	}

	// ── Plan and usage: order, upgrade text and the connection link ──────────

	/**
	 * Render the sections with Plume Pro's licence page filter answering, or not.
	 *
	 * @param bool $pro_active Whether Plume Pro is active.
	 * @return string
	 */
	private function sections( bool $pro_active = false ): string {
		Functions\when( '_n' )->alias( fn( $single, $plural, $n ) => 1 === $n ? $single : $plural );
		Functions\when( '_x' )->returnArg();
		if ( $pro_active ) {
			Filters\expectApplied( 'plume_licence_account_url' )->andReturn( 'http://example.com/wp-admin/admin.php?page=plume-pro-account' );
		}
		ob_start();
		TierStatusPage::render_sections();
		return (string) ob_get_clean();
	}

	public function test_sections_come_in_the_agreed_order(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', false );

		$output = $this->sections();

		$positions = array_map(
			fn( string $text ): int => (int) strpos( $output, $text ),
			[ 'Current plan', 'plume-upgrade-card', 'Service connection', 'Credits used this month', 'plume-licence-card' ]
		);
		$sorted    = $positions;
		sort( $sorted );
		$this->assertNotContains( 0, $positions );
		$this->assertSame( $sorted, $positions );
	}

	public function test_the_upgrade_card_says_what_plume_pro_gives(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );

		$this->assertStringContainsString(
			'Plume Pro adds a calendar for your posts, Plan my week, which drafts posts for your free days and waits for your approval, and a larger monthly allowance. Plume AI stays free either way, and your own API key has no credit limit.',
			$this->sections()
		);
	}

	public function test_no_upgrade_card_while_plume_pro_is_active(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );

		$this->assertStringNotContainsString( 'Upgrade your plan', $this->sections( true ) );
	}

	public function test_the_credit_rows_and_header_are_left_to_the_usage_screen(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true, 50, null, true );

		$output = $this->sections();

		$this->assertStringNotContainsString( 'Credits used this month', $output );
		$this->assertStringNotContainsString( '<h1', $output );
		$this->assertStringContainsString( 'Service connection', $output );
	}

	public function test_an_unconnected_site_is_offered_the_connection(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', false );

		$output = $this->sections();

		$this->assertStringContainsString( 'admin.php?page=plume&connect=1', $output );
		$this->assertStringContainsString( 'Connect to Plume', $output );
		// The class that makes the link a tap target.
		$this->assertStringContainsString( '<a class="plume-upgrade-connect"', $output );
	}

	public function test_a_buyer_with_an_own_key_is_offered_the_licence_allowance(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', false );

		$output = $this->sections( true );

		$this->assertStringContainsString( 'admin.php?page=plume&connect=1', $output );
		$this->assertStringContainsString( 'Choose Plume credits to use your Plume Pro allowance', $output );
		$this->assertStringNotContainsString( 'Connect to Plume<', $output );
	}

	public function test_no_connection_link_once_chosen(): void {
		$this->stub_display_functions();
		$this->stub_tier_and_registration( 'free', true );

		$this->assertStringNotContainsString( 'connect=1', $this->sections() );
	}

	// ── Stylesheet enqueue ───────────────────────────────────────────────────

	/**
	 * Hook suffixes of the Upgrade page; the prefix follows the (translated)
	 * parent menu title.
	 *
	 * @return array<string, array{string}>
	 */
	public static function upgrade_hook_provider(): array {
		return [
			'English menu title'    => [ 'plume-ai_page_plume-usage' ],
			'translated menu title' => [ 'plume-ki_page_plume-usage' ],
		];
	}

	/**
	 * @dataProvider upgrade_hook_provider
	 */
	public function test_enqueue_styles_loads_the_usage_stylesheet_on_the_upgrade_page( string $hook ): void {
		Functions\expect( 'wp_enqueue_style' )
			->once()
			->with( 'plume-usage', PLUME_URL . 'assets/usage/index.css', [], \Mockery::type( 'string' ) );
		Functions\expect( 'wp_style_add_data' )->once()->with( 'plume-usage', 'rtl', 'replace' );
		Functions\expect( 'wp_enqueue_script' )->never();

		TierStatusPage::enqueue_styles( $hook );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Hook suffixes of other Plume pages.
	 *
	 * @return array<string, array{string}>
	 */
	public static function other_hook_provider(): array {
		return [
			'dashboard' => [ 'toplevel_page_plume' ],
			'old upgrade' => [ 'plume-ai_page_plume-upgrade' ],
		];
	}

	/**
	 * @dataProvider other_hook_provider
	 */
	public function test_enqueue_styles_does_nothing_on_other_pages( string $hook ): void {
		Functions\expect( 'wp_enqueue_style' )->never();

		TierStatusPage::enqueue_styles( $hook );

		$this->addToAssertionCount( 1 );
	}
}
