<?php
/**
 * Unit tests for the "Plan and usage" page.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\UsagePage;

/**
 * Covers what the page is made of.
 */
class UsagePageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The plan sections print nothing for this user, which leaves the page's own markup.
		Functions\when( 'current_user_can' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Render with the Usage module on or off.
	 *
	 * @param bool $usage_on Module state.
	 * @return string
	 */
	private function render( bool $usage_on ): string {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => 'plume_modules' === $key ? [ 'usage' => $usage_on ] : $fallback
		);
		ob_start();
		UsagePage::render();
		return (string) ob_get_clean();
	}

	public function test_the_usage_screen_comes_before_the_plan_sections(): void {
		$this->assertSame( '<div id="plume-usage" class="plume-page"></div><section id="plume-plan"></section>', $this->render( true ) );
	}

	public function test_without_the_usage_module_only_the_plan_sections_are_printed(): void {
		$this->assertSame( '<section id="plume-plan"></section>', $this->render( false ) );
	}
}
