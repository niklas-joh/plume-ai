<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\UsageWidget;

class UsageWidgetTest extends TestCase {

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
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->alias(
			function ( int $user_id, string $key ) use ( $month_key ): string {
				if ( $month_key === $key ) {
					return '25';
				}
				return '';
			}
		);
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();

		ob_start();
		UsageWidget::render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Free', $output );
		$this->assertStringContainsString( '25', $output );
		$this->assertStringContainsString( (string) \Plume\Tiers\UsageTracker::FALLBACK_LIMIT, $output );
		$this->assertStringContainsString( 'plume-progress-track', $output );
		$this->assertStringContainsString( 'credits', $output );
	}

	public function test_render_shows_upgrade_notice_when_above_80_percent(): void {
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->alias(
			function ( int $user_id, string $key ) use ( $month_key ): string {
				// FALLBACK_LIMIT is 100 — 92 used crosses the 80% threshold.
				if ( $month_key === $key ) {
					return '92';
				}
				return '';
			}
		);
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();

		ob_start();
		UsageWidget::render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'You’ve used 92% of this month’s credits.', $output );
		$this->assertStringContainsString( 'notice-warning', $output );
		$this->assertStringNotContainsString( 'Over 80%', $output );
		$this->assertStringContainsString( 'plume-progress-bar--danger', $output );
	}

	/**
	 * Render the widget for a free site with $used of 100 credits this month.
	 *
	 * @param int $used Credits used.
	 * @return string Widget HTML.
	 */
	private function render_with_used( int $used ): string {
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->alias(
			fn( int $user_id, string $key ): string => $month_key === $key ? (string) $used : ''
		);
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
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
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		// pro_byok lives on the site option now.
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) =>
				'plume_site_tier' === $key ? 'pro_byok' : $default
		);
		Functions\when( 'get_user_meta' )->alias(
			function ( int $user_id, string $key ) use ( $month_key ): string {
				if ( $month_key === $key ) {
					return '0';
				}
				return '';
			}
		);
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) number_format( (int) $n ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();

		ob_start();
		UsageWidget::render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'No credit limit', $output );
		$this->assertStringNotContainsString( 'plume-progress-track', $output );
	}
}
