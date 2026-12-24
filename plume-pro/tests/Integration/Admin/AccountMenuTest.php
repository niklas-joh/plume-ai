<?php
/**
 * Integration test for the Account entry in the Plume AI menu.
 *
 * @package Plume\Pro\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Admin;

use Plume\Pro\Licensing\Freemius;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Runs against core's own menu functions, because the hidden page's hook name changes with the screen.
 *
 * @since NEXT_VERSION
 */
class AccountMenuTest extends IntegrationTestCase {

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
		add_menu_page( 'Dashboard', 'Dashboard', 'read', 'index.php' );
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
	 * The screens an administrator may be on when the menu is built.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{string, string}> Page file and plugin page.
	 */
	public static function screens(): array {
		return [
			'the dashboard'    => [ 'index.php', '' ],
			'a Plume screen'   => [ 'admin.php', 'plume' ],
			'the plugins list' => [ 'plugins.php', '' ],
		];
	}

	/**
	 * A registered but unlisted Account page is listed on every screen.
	 *
	 * @dataProvider screens
	 * @since NEXT_VERSION
	 * @param string $pagenow     Page file.
	 * @param string $plugin_page Plugin page.
	 * @return void
	 */
	public function test_an_unlisted_account_page_is_listed_under_plume( string $pagenow, string $plugin_page ): void {
		$GLOBALS['pagenow']     = $pagenow;
		$GLOBALS['plugin_page'] = $plugin_page;
		// As the SDK does it: a page with no parent.
		add_submenu_page( '', 'Account', 'Account', 'manage_options', 'plume-pro-account', '__return_null' );

		Freemius::add_account_link();

		$this->assertSame( [ 'manage_options' ], $this->account_entries( 'admin.php?page=plume-pro-account' ) );
	}

	/**
	 * On the Account page the SDK lists the item itself, so none is added.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_item_is_not_listed_twice(): void {
		add_submenu_page( 'plume', 'Account', 'Account', 'manage_options', 'plume-pro-account', '__return_null' );

		Freemius::add_account_link();

		$this->assertSame( [], $this->account_entries( 'admin.php?page=plume-pro-account' ) );
		$this->assertCount( 1, $this->account_entries( 'plume-pro-account' ) );
	}

	/**
	 * With no active licence there is no Account page to link to.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_nothing_is_listed_while_there_is_no_account_page(): void {
		Freemius::add_account_link();

		$this->assertSame( [], $this->account_entries( 'admin.php?page=plume-pro-account' ) );
	}

	/**
	 * Someone who may not manage the site cannot open the page, so sees no link to it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_editor_is_not_offered_the_account_page(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		add_submenu_page( '', 'Account', 'Account', 'manage_options', 'plume-pro-account', '__return_null' );

		Freemius::add_account_link();

		$this->assertSame( [], $this->account_entries( 'admin.php?page=plume-pro-account' ) );
	}

	/**
	 * The link hardcodes manage_options (the Freemius default). A page registered under a
	 * lower capability would be accessible to users without manage_options, but those users
	 * would see no menu link — documenting the assumed capability alignment.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_link_always_requires_manage_options_regardless_of_the_page_capability(): void {
		add_submenu_page( '', 'Account', 'Account', 'edit_posts', 'plume-pro-account', '__return_null' );

		Freemius::add_account_link();

		$this->assertSame( [ 'manage_options' ], $this->account_entries( 'admin.php?page=plume-pro-account' ) );
	}

	/**
	 * The SDK builds its own menu pages at priority 999999999, so the link has to be added after that.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_link_is_added_after_the_sdk_has_built_its_pages(): void {
		Freemius::configure( $this->createMock( \Freemius::class ) );

		$this->assertGreaterThan( 999999999, has_action( 'admin_menu', [ Freemius::class, 'add_account_link' ] ) );
	}

	/**
	 * The capabilities of the Plume AI menu entries with a slug.
	 *
	 * @param string $slug Menu slug.
	 * @return string[]
	 */
	private function account_entries( string $slug ): array {
		$entries = array_filter( $GLOBALS['submenu']['plume'] ?? [], static fn( array $item ): bool => $slug === $item[2] );
		return array_values( array_column( $entries, 1 ) );
	}
}
