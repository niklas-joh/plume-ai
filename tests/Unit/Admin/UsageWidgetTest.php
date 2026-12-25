<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Admin\UsageWidget;
use Plume\Tiers\UsageBreakdown;

class UsageWidgetTest extends TestCase {

	use ProducedBreakdownFixture;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// Default site-tier lookup returns the supplied default; individual tests
		// override when they need a paid site tier.
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		// A site on UTC: the reset sentence names the day only.
		Functions\when( 'wp_date' )->alias( fn( $format, $ts ) => gmdate( $format, $ts ) );
		\Plume\Tiers\WorkerConfig::reset_memo();
		$this->original_env = getenv( 'CLAUDE_API_KEY' );
		putenv( 'CLAUDE_API_KEY' );
	}

	/** @var string|false Original CLAUDE_API_KEY environment value. */
	private string|false $original_env;

	protected function tearDown(): void {
		if ( false === $this->original_env ) {
			putenv( 'CLAUDE_API_KEY' );
		} else {
			putenv( 'CLAUDE_API_KEY=' . $this->original_env );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Store the figure the Worker last reported for this month.
	 *
	 * @param int $used Credits used site-wide.
	 */
	private function stub_used( int $used ): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'plume_site_used' === $key
				? [
					'month' => gmdate( 'Y-m' ),
					'used'  => $used,
				]
				: $default
		);
	}

	// ── Hook registration ────────────────────────────────────────────────────

	public function test_register_hooks_adds_dashboard_setup_action(): void {
		$action_added = false;

		Functions\when( 'add_action' )->alias(
			function ( string $hook, $callback ) use ( &$action_added ): void {
				if ( 'wp_dashboard_setup' === $hook ) {
					$action_added = true;
				}
			}
		);

		UsageWidget::register_hooks();

		$this->assertTrue( $action_added, 'add_action was not called with wp_dashboard_setup' );
	}

	public function test_add_dashboard_widget_registers_widget_with_correct_id(): void {
		$registered_id = null;

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( '__' )->andReturnFirstArg();
		Functions\when( 'wp_add_dashboard_widget' )->alias(
			function ( string $id ) use ( &$registered_id ): void {
				$registered_id = $id;
			}
		);

		UsageWidget::add_dashboard_widget();

		$this->assertSame( 'plume_usage', $registered_id );
	}

	public function test_add_dashboard_widget_skipped_without_manage_options(): void {
		$widget_registered = false;

		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_add_dashboard_widget' )->alias(
			function () use ( &$widget_registered ): void {
				$widget_registered = true;
			}
		);

		UsageWidget::add_dashboard_widget();

		$this->assertFalse( $widget_registered, 'Widget must not be registered for users without manage_options' );
	}

	// ── render() — limited tier (free) ───────────────────────────────────────

	public function test_render_shows_plan_label_and_progress_bar_for_free_tier(): void {
		$this->stub_used( 25 );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();

		ob_start();
		UsageWidget::render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Free', $output );
		$this->assertStringContainsString( '25', $output );
		$this->assertStringContainsString( '100', $output );
		$this->assertStringContainsString( '<progress class="plume-progress" max="100" value="25"', $output );
		$this->assertStringContainsString( 'credits', $output );
	}

	public function test_render_shows_upgrade_notice_when_above_80_percent(): void {
		$this->stub_used( 92 );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();

		ob_start();
		UsageWidget::render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'You’ve used 92% of this month’s credits.', $output );
		$this->assertStringContainsString( 'notice-warning', $output );
		$this->assertStringNotContainsString( 'Over 80%', $output );
		$this->assertStringContainsString( '<progress class="plume-progress" max="100" value="92"', $output );
	}

	public function test_the_low_credits_warning_offers_claude_through_wordpress_where_new_keys_are_not_taken(): void {
		\Patchwork\redefine( 'Plume\Core\OwnKeyEnding::for_credit_actions', fn() => [ 'useConnector' => true, 'needsUpdate' => '' ] );

		$output = $this->render_with_used( 92 );

		$this->assertStringContainsString( 'Use your own Claude account through WordPress (no Plume credits, Anthropic bills you)', $output );
		$this->assertStringNotContainsString( 'API key', $output );
	}

	public function test_an_old_wordpress_hears_what_the_next_version_needs_beside_get_more_credits(): void {
		\Patchwork\redefine( 'Plume\Core\OwnKeyEnding::for_credit_actions', fn() => [ 'useConnector' => false, 'needsUpdate' => 'Version 3.0, which is still to come, will need WordPress 7.0.' ] );

		$this->assertStringContainsString( 'or get more credits. Version 3.0, which is still to come, will need WordPress 7.0.', $this->render_with_used( 92 ) );
	}

	/**
	 * Render the widget for a free site with $used of 100 credits this month.
	 *
	 * @param int $used Credits used.
	 * @return string Widget HTML.
	 */
	private function render_with_used( int $used ): string {
		$this->stub_used( $used );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();

		ob_start();
		UsageWidget::render();
		return (string) ob_get_clean();
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_the_reset_date(): void {
		$output = $this->render_with_used( 25 );

		$this->assertStringContainsString( \Plume\Tiers\UsageTracker::format_reset_sentence(), $output );
		$this->assertMatchesRegularExpression( '/Credits reset on 1 [A-Z][a-z]+\./', $output );
	}

	/**
	 * The warning follows CreditStatus: exactly 80% shows it and states the real figure.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_the_notice_at_exactly_80_percent(): void {
		$output = $this->render_with_used( 80 );

		$this->assertStringContainsString( 'notice-warning', $output );
		$this->assertStringContainsString( 'You’ve used 80% of this month’s credits.', $output );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_notice_at_79_percent(): void {
		$this->assertStringNotContainsString( 'notice-warning', $this->render_with_used( 79 ) );
	}

	public function test_the_bar_turns_red_once_the_credits_are_used_up(): void {
		$this->assertStringContainsString( 'plume-progress--exhausted', $this->render_with_used( 100 ) );
	}

	/**
	 * An own-key default is not metered, so no warning even at 92%.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_notice_for_an_own_key_default(): void {
		putenv( 'CLAUDE_API_KEY=sk-test' );

		$this->assertStringNotContainsString( 'notice-warning', $this->render_with_used( 92 ) );
	}

	// ── render() — unlimited tier (pro_byok) ─────────────────────────────────

	public function test_render_shows_no_credit_limit_message_for_pro_byok(): void {
		// pro_byok lives on the site option now.
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) =>
				'plume_site_tier' === $key ? 'pro_byok' : $default
		);
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();

		ob_start();
		UsageWidget::render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'No credit limit', $output );
		$this->assertStringNotContainsString( 'plume-progress', $output );
	}

	// ── render() — what this month produced (#1134) ──────────────────────────

	/**
	 * Stub a registered site without touching the network.
	 *
	 * A non-empty token lets WorkerConfig ask the Worker, so an answer is remembered
	 * here and any request fails the test.
	 *
	 * @param string     $tier      Site tier.
	 * @param array|null $breakdown Value of UsageBreakdown::LAST_GOOD_TRANSIENT, or null for none.
	 * @param int        $used      Credits used this month.
	 */
	private function stub_registered_site( string $tier, ?array $breakdown, int $used = 25 ): void {
		$stored = WorkerAnswers::remembered( $tier );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => match ( $key ) {
				'plume_worker_config' => $stored,
				'plume_site_used'    => [
					'month' => gmdate( 'Y-m' ),
					'used'  => $used,
				],
				'plume_site_token' => 'test-site-token',
				'plume_site_tier'  => $tier,
				default            => $default,
			}
		);
		Functions\when( 'get_transient' )->alias(
			fn( $key ) => match ( $key ) {
				UsageBreakdown::LAST_GOOD_TRANSIENT => $breakdown ?? false,
				default                             => false,
			}
		);
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\expect( 'wp_remote_get' )->never();
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( '_n' )->alias( fn( $single, $plural, $n ) => 1 === $n ? $single : $plural );
		Functions\when( '_x' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
	}

	/**
	 * @return string Widget HTML.
	 */
	private function render_widget(): string {
		ob_start();
		UsageWidget::render();
		return (string) ob_get_clean();
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_what_this_month_produced_after_the_reset_date(): void {
		$this->stub_registered_site( 'free', $this->breakdown(), 92 );

		$output = $this->render_widget();
		$line   = '<p class="plume-meta-text">This month on this site: 12 drafts, 30 SEO suggestions.</p>';

		$this->assertStringContainsString( $line, $output );
		$this->assertGreaterThan( strpos( $output, 'Credits reset on' ), strpos( $output, $line ) );
		$this->assertLessThan( strpos( $output, 'notice-warning' ), strpos( $output, $line ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_produced_line_without_a_cached_breakdown(): void {
		$this->stub_registered_site( 'free', null );

		$this->assertStringNotContainsString( 'This month on this site', $this->render_widget() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_produced_line_for_last_months_copy(): void {
		$last_month = gmdate( 'Y-m', (int) strtotime( 'first day of last month' ) );
		$this->stub_registered_site( 'free', $this->breakdown( $last_month ) );

		$this->assertStringNotContainsString( 'This month on this site', $this->render_widget() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_shows_no_produced_line_for_pro_byok(): void {
		$this->stub_registered_site( 'pro_byok', $this->breakdown() );

		$output = $this->render_widget();

		$this->assertStringContainsString( 'No credit limit', $output );
		$this->assertStringNotContainsString( 'This month on this site', $output );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_escapes_the_produced_line(): void {
		$this->stub_registered_site( 'free', $this->breakdown() );
		Functions\when( 'esc_html' )->alias( fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( '__' )->alias( fn( $s ) => 'This month on this site: %s.' === $s ? '<b>%s</b>' : $s );

		$output = $this->render_widget();

		$this->assertStringContainsString( '&lt;b&gt;12 drafts, 30 SEO suggestions&lt;/b&gt;', $output );
		$this->assertStringNotContainsString( '<b>', $output );
	}
}
