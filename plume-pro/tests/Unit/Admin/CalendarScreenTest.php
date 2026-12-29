<?php
/**
 * Unit tests for the header and tabs of the Calendar pages.
 *
 * @package Plume\Pro\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Admin\CalendarScreen;
use Plume\Pro\Runs\Inbox;
use Plume\Pro\Skills\Skills;

/**
 * Covers which tabs a person is offered, and which one is marked as open.
 */
class CalendarScreenTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'admin_url' )->alias( static fn( string $path ) => 'https://example.test/' . $path );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Draw the screen for one person.
	 *
	 * @param string $current  The open page.
	 * @param bool   $admin    Whether they manage the site.
	 * @param bool   $activity Whether there is an Activity screen.
	 * @param bool   $plan     Whether Plume AI can run Plan my week.
	 * @return string
	 */
	private function screen( string $current, bool $admin, bool $activity, bool $plan = true ): string {
		\Patchwork\redefine( Skills::class . '::plan_my_week_available', static fn() => $plan );
		Functions\when( 'current_user_can' )->justReturn( $admin );
		\Patchwork\redefine( Inbox::class . '::listed', static fn() => $activity );
		ob_start();
		CalendarScreen::open( $current );
		CalendarScreen::close();
		return (string) ob_get_clean();
	}

	/**
	 * The addresses of the tabs.
	 *
	 * @param string $html The screen.
	 * @return string[]
	 */
	private function tabs( string $html ): array {
		preg_match_all( '/href="https:\/\/example\.test\/admin\.php\?page=([a-z-]+)"/', $html, $tabs );
		return $tabs[1];
	}

	public function test_an_administrator_gets_all_three_tabs_and_the_open_one_is_marked(): void {
		$html = $this->screen( 'plume-plan-week', true, true );

		$this->assertSame( [ 'plume-calendar', 'plume-plan-week', 'plume-activity' ], $this->tabs( $html ) );
		$this->assertSame( 1, substr_count( $html, 'aria-current="page"' ) );
		$this->assertStringContainsString( 'page=plume-plan-week" aria-current="page"', $html );
		$this->assertSame( 1, substr_count( $html, '<h1' ) );
		$this->assertSame( substr_count( $html, '<div' ), substr_count( $html, '</div>' ) );
	}

	public function test_an_editor_is_not_offered_plan_my_week(): void {
		$this->assertSame( [ 'plume-calendar', 'plume-activity' ], $this->tabs( $this->screen( 'plume-calendar', false, true ) ) );
	}

	public function test_there_is_no_plan_my_week_tab_while_plume_ai_cannot_run_it(): void {
		$this->assertSame( [ 'plume-calendar', 'plume-activity' ], $this->tabs( $this->screen( 'plume-calendar', true, true, false ) ) );
	}

	public function test_a_single_tab_is_not_a_row_of_tabs(): void {
		$this->assertStringNotContainsString( '<nav', $this->screen( 'plume-calendar', false, false ) );
	}
}
