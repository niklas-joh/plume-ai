<?php
/**
 * Unit tests for the Calendar and Activity menu entries and home links.
 *
 * @package Plume\Pro\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Admin\Menu;
use Plume\Pro\Runs\Inbox;

/**
 * Covers what is listed, and how many waiting changes are reported.
 */
class MenuTest extends TestCase {

	/**
	 * Menu entries added, as slug => menu title.
	 *
	 * @var array<string,string>
	 */
	private array $pages = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->pages = [];
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ) => 1 === $count ? $one : $many );
		Functions\when( 'number_format_i18n' )->alias( static fn( $number ) => (string) $number );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'add_submenu_page' )->alias(
			function ( string $parent_slug, string $page_title, string $menu_title, string $capability, string $slug ): string {
				$this->pages[ $slug ] = $menu_title;
				return $slug;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Say what the review list holds.
	 *
	 * @param bool $listed  Whether there is an Activity screen.
	 * @param int  $waiting Changes waiting.
	 */
	private function inbox( bool $listed, int $waiting ): void {
		\Patchwork\redefine( Inbox::class . '::listed', static fn() => $listed );
		\Patchwork\redefine( Inbox::class . '::waiting_count', static fn() => $waiting );
	}

	public function test_the_calendar_entry_counts_the_changes_waiting(): void {
		$this->inbox( true, 3 );

		Menu::add_pages();

		$this->assertStringContainsString( '3 changes waiting for your review', $this->pages['plume-calendar'] );
		$this->assertArrayHasKey( 'plume-activity', $this->pages );
	}

	public function test_the_calendar_is_highlighted_while_activity_is_open(): void {
		Functions\when( 'remove_submenu_page' )->justReturn( false );
		$original = $GLOBALS['plugin_page'] ?? null;

		$GLOBALS['plugin_page'] = 'plume-activity';
		$this->assertSame( 'plume-calendar', Menu::hide_activity( null ) );
		$GLOBALS['plugin_page'] = 'plume-seo';
		$this->assertSame( 'plume-seo', Menu::hide_activity( 'plume-seo' ) );

		$GLOBALS['plugin_page'] = $original;
	}

	public function test_without_anything_to_review_there_is_only_a_plain_calendar_entry(): void {
		$this->inbox( false, 0 );

		Menu::add_pages();

		$this->assertSame( [ 'plume-calendar' => 'Calendar' ], $this->pages );
	}

	public function test_the_home_page_gets_both_links_and_the_waiting_notice(): void {
		$this->inbox( true, 1 );

		$home = Menu::home_links(
			[
				'links'  => [],
				'notice' => null,
			]
		);

		$this->assertSame( [ 'Calendar', 'Activity' ], array_column( $home['links'], 'label' ) );
		$this->assertSame( '1 change waiting for your review', $home['notice']['text'] );
	}

	public function test_someone_who_cannot_edit_posts_gets_no_links(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->inbox( true, 2 );

		$home = Menu::home_links(
			[
				'links'  => [],
				'notice' => null,
			]
		);

		$this->assertSame( [], $home['links'] );
		$this->assertNull( $home['notice'] );
	}
}
