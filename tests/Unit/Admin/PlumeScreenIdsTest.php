<?php
/**
 * Guards the rule that recognises Plume's own admin screens.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\AdminMenu;
use Plume\Tiers\TierSync;

/**
 * `TierSync::is_plume_screen()` decides which admin screens trigger the daily tier
 * sync. Plume Pro keeps a deliberate copy of the same rule in
 * `ManagedLink::is_plume_screen()`, because the two plugins talk only through the
 * Extension API. This test fails when the menu slugs registered by `AdminMenu` stop
 * matching the rule, so the rule cannot drift away from the real screens unnoticed.
 *
 * The expected screen ids are built from the slugs `AdminMenu::register()` really
 * registers, in the way WordPress builds them, not from a list kept in this file.
 *
 * @since NEXT_VERSION
 */
class PlumeScreenIdsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		// Defaults give a free site with every module on, so every screen is registered.
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );
		Functions\when( 'sanitize_title' )->alias(
			static fn( string $title ): string => trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $title ) ), '-' )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Register the menu and build the screen id WordPress gives each page.
	 *
	 * A top-level page is `toplevel_page_{slug}`, and so is the first sub-menu entry,
	 * which reuses the parent slug. Any other sub-menu page is
	 * `{sanitised top-level menu title}_page_{slug}`.
	 *
	 * @param string $parent_title Menu title of the top-level entry, as a site language may translate it.
	 * @return array<string, string> Screen id keyed by menu slug.
	 */
	private function registered_screen_ids( string $parent_title = '' ): array {
		$parent_slug = '';
		$prefix      = '';
		$ids         = [];

		Functions\when( 'add_menu_page' )->alias(
			static function ( $page_title, $menu_title, $capability, $menu_slug ) use ( &$parent_slug, &$prefix, &$ids, $parent_title ): void {
				$parent_slug         = (string) $menu_slug;
				$prefix              = sanitize_title( '' !== $parent_title ? $parent_title : (string) $menu_title );
				$ids[ $parent_slug ] = 'toplevel_page_' . $parent_slug;
			}
		);
		Functions\when( 'add_submenu_page' )->alias(
			static function ( $parent, $page_title, $menu_title, $capability, $menu_slug ) use ( &$parent_slug, &$prefix, &$ids ): void {
				$ids[ (string) $menu_slug ] = $parent_slug === $menu_slug
					? 'toplevel_page_' . $menu_slug
					: $prefix . '_page_' . $menu_slug;
			}
		);

		// The menu asks whether this person manages the site before it lists Activity. Nobody does here.
		Functions\when( 'current_user_can' )->justReturn( false );

		AdminMenu::register();

		return $ids;
	}

	public function test_every_registered_plume_screen_is_recognised(): void {
		$ids = $this->registered_screen_ids();

		// A menu that registered nothing would pass the loop below for no reason.
		foreach ( [ 'plume', 'plume-chat', 'plume-generator', 'plume-settings', 'plume-upgrade', 'plume-usage' ] as $expected ) {
			$this->assertArrayHasKey( $expected, $ids, "AdminMenu no longer registers '{$expected}'. Update this test and ManagedLink::is_plume_screen() in plume-pro together." );
		}

		foreach ( $ids as $slug => $screen_id ) {
			$this->assertTrue(
				TierSync::is_plume_screen( $screen_id ),
				"The Plume screen '{$slug}' has the id '{$screen_id}', which TierSync::is_plume_screen() does not recognise. Change it and ManagedLink::is_plume_screen() in plume-pro together."
			);
		}
	}

	public function test_a_translated_menu_title_does_not_change_the_answer(): void {
		foreach ( $this->registered_screen_ids( 'Plume KI' ) as $slug => $screen_id ) {
			$this->assertTrue( TierSync::is_plume_screen( $screen_id ), "'{$screen_id}' ('{$slug}') is not recognised with a translated menu title." );
		}
	}

	public function test_a_non_plume_screen_is_not_recognised(): void {
		foreach ( [ '', 'dashboard', 'toplevel_page_other', 'edit-post', 'toplevel_page_plumage' ] as $screen_id ) {
			$this->assertFalse( TierSync::is_plume_screen( $screen_id ), "'{$screen_id}' should not be a Plume screen." );
		}
	}
}
