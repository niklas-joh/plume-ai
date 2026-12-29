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
use Plume\Pro\Runs\PlannedPosts;
use Plume\Pro\SiteSetup\SiteSetup;
use Plume\Pro\SiteWords\SiteWords;

/**
 * Covers what is listed, and how many planned drafts are reported.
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
		// No set-up or open change card: which sites get one is those features' own tests.
		\Patchwork\redefine( SiteSetup::class . '::card', static fn() => null );
		\Patchwork\redefine( SiteWords::class . '::card', static fn() => null );
		Functions\when( 'add_submenu_page' )->alias(
			function ( string $parent_slug, string $page_title, string $menu_title, string $capability, string $slug, $callback ): string {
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
	 * Say whether Activity is listed and how many planned drafts wait.
	 *
	 * @param bool $listed  Whether there is an Activity screen.
	 * @param int  $waiting Drafts waiting.
	 */
	private function site( bool $listed, int $waiting ): void {
		\Patchwork\redefine( Inbox::class . '::listed', static fn() => $listed );
		\Patchwork\redefine( PlannedPosts::class . '::waiting_count', static fn() => $waiting );
	}

	public function test_the_calendar_entry_counts_the_drafts_waiting(): void {
		$this->site( true, 3 );

		Menu::add_pages();

		$this->assertStringContainsString( '3 drafts to review', $this->pages['plume-calendar'] );
		$this->assertArrayHasKey( 'plume-activity', $this->pages );
	}

	/**
	 * @dataProvider open_pages
	 *
	 * @param string      $open      The page that is open.
	 * @param string|null $listed    What WordPress would highlight.
	 * @param string|null $highlight What is highlighted instead.
	 */
	public function test_a_page_without_an_entry_highlights_the_one_it_belongs_to( string $open, ?string $listed, ?string $highlight ): void {
		$removed = [];
		Functions\when( 'remove_submenu_page' )->alias(
			static function ( string $parent_slug, string $slug ) use ( &$removed ) {
				$removed[] = $slug;
				return false;
			}
		);
		$original               = $GLOBALS['plugin_page'] ?? null;
		$GLOBALS['plugin_page'] = $open;

		$this->assertSame( $highlight, Menu::hide_unlisted( $listed ) );
		$this->assertSame( [ 'plume-activity', 'plume-plan-week', 'plume-pro-account', 'plume-site-setup', 'plume-site-words', 'plume-site-check' ], $removed );

		$GLOBALS['plugin_page'] = $original;
	}

	/**
	 * @return array<string,array{0:string,1:string|null,2:string|null}>
	 */
	public static function open_pages(): array {
		return [
			'Activity'          => [ 'plume-activity', null, 'plume-calendar' ],
			'Plan my week'      => [ 'plume-plan-week', null, 'plume-calendar' ],
			'the account'       => [ 'plume-pro-account', null, 'plume-settings' ],
			'a page of its own' => [ 'plume-seo', 'plume-seo', 'plume-seo' ],
		];
	}

	public function test_without_anything_to_review_there_is_only_a_plain_calendar_entry(): void {
		$this->site( false, 0 );

		Menu::add_pages();

		$this->assertSame( [ 'plume-calendar' => 'Calendar' ], $this->pages );
	}

	/**
	 * The drafts are on the Calendar, so switching Activity off does not hide them.
	 */
	public function test_the_home_page_says_how_many_drafts_wait_and_leads_to_the_calendar(): void {
		$this->site( false, 1 );

		$home = Menu::home_links( [ 'notice' => null ] );

		$this->assertSame( '1 draft to review', $home['notice']['text'] );
		$this->assertStringEndsWith( 'admin.php?page=plume-calendar', $home['notice']['url'] );
	}

	public function test_someone_who_cannot_edit_posts_hears_of_nothing_waiting(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->site( true, 2 );

		$home = Menu::home_links( [ 'notice' => null ] );

		$this->assertNull( $home['notice'] );
	}
}
