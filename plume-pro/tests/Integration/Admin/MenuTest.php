<?php
/**
 * Integration tests for Plume Pro's place in the Plume AI menu.
 *
 * @package Plume\Pro\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Admin;

use Plume\Pro\Admin\Menu;
use Plume\Pro\Admin\PlanMyWeekPage;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Runs against core's own menu functions, which decide the order and who may open an unlisted page.
 *
 * @since NEXT_VERSION
 */
class MenuTest extends IntegrationTestCase {

	/**
	 * Start from an empty admin menu as an administrator.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		foreach ( [ 'submenu', 'menu', '_registered_pages', '_parent_pages', 'admin_page_hooks' ] as $name ) {
			$GLOBALS[ $name ] = [];
		}
		add_menu_page( 'Plume AI', 'Plume AI', 'edit_posts', 'plume' );
		foreach ( [ 'plume' => 'Chat', 'plume-seo' => 'SEO', 'plume-settings' => 'Settings' ] as $slug => $title ) {
			add_submenu_page( 'plume', $title, $title, 'edit_posts', $slug, '__return_null' );
		}
	}

	/**
	 * Restore the screen.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		unset( $GLOBALS['pagenow'], $GLOBALS['plugin_page'] );
		parent::tear_down();
	}

	/**
	 * Plume Pro adds one entry, after Chat, and its other pages stay open to those who may use them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_only_the_calendar_is_listed_and_the_other_pages_still_open(): void {
		global $submenu;
		PlanMyWeekPage::add_menu();
		Menu::add_pages();
		// As the SDK does it while its page is open.
		add_submenu_page( 'plume', 'Account', 'Account', 'manage_options', 'plume-pro-account', '__return_null' );

		foreach ( [ 'plume-plan-week', 'plume-pro-account' ] as $page ) {
			$GLOBALS['pagenow']     = 'admin.php';
			$GLOBALS['plugin_page'] = $page;
			$this->assertTrue( user_can_access_admin_page(), $page );
		}
		Menu::hide_unlisted( null );

		$this->assertSame( [ 'plume', 'plume-calendar', 'plume-seo', 'plume-settings' ], array_column( $submenu['plume'], 2 ) );
	}

	/**
	 * An editor gets the Calendar but may not open Plan my week.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_editor_may_not_open_plan_my_week(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		PlanMyWeekPage::add_menu();
		Menu::add_pages();
		$GLOBALS['pagenow']     = 'admin.php';
		$GLOBALS['plugin_page'] = 'plume-plan-week';

		$this->assertFalse( user_can_access_admin_page() );
	}
}
