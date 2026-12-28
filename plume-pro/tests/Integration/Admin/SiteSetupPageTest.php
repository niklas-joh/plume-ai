<?php
/**
 * Integration tests for the screen that sets up a new site, its card and its links.
 *
 * @package Plume\Pro\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Admin;

use Plume\Admin\AdminMenu;
use Plume\Core\Access;
use Plume\Pro\Admin\Menu;
use Plume\Pro\Admin\SiteSetupPage;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\Tests\Integration\SiteSetup\SetupTestCase;

/**
 * Who is offered the set-up, and where the way back to it is.
 */
class SiteSetupPageTest extends SetupTestCase {

	public function test_the_chat_home_offers_the_set_up_of_an_empty_site(): void {
		$card = Menu::home_links( [] )['card'];

		$this->assertSame( 'Set up my new site', $card['title'] );
		$this->assertSame( SiteSetupPage::url(), $card['url'] );
		$this->assertStringEndsWith( '/assets/img/site-setup-card.webp', $card['image'] );
	}

	public function test_no_card_without_the_right_to_publish_pages(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$this->assertArrayNotHasKey( 'card', Menu::home_links( [] ) );
	}

	public function test_the_screen_asks_whether_the_person_may_use_plume(): void {
		global $menu, $submenu;
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		Access::set( 'administrator' );
		$menu    = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		AdminMenu::register();
		SiteSetupPage::add_menu();
		Access::lock_menu();

		$this->assertSame( Access::CAPABILITY, array_column( $submenu['plume'], 1, 2 )[ SiteSetupPage::SLUG ] );
	}

	public function test_the_plugins_row_links_back_only_while_there_is_something_to_finish(): void {
		$pro = plugin_basename( PLUME_PRO_FILE );
		$this->assertSame( [], SiteSetupPage::action_links( [], $pro ) );

		SetupStore::save( SetupStore::blank( get_current_user_id() ) );

		$this->assertStringContainsString( SiteSetupPage::SLUG, implode( '', SiteSetupPage::action_links( [], $pro ) ) );
		$this->assertSame( [], SiteSetupPage::action_links( [], 'akismet/akismet.php' ) );
	}

	public function test_the_page_has_no_menu_entry_and_highlights_chat(): void {
		global $plugin_page;
		$plugin_page = SiteSetupPage::SLUG;

		$this->assertSame( 'plume', Menu::hide_unlisted( null ) );

		$plugin_page = null;
	}
}
