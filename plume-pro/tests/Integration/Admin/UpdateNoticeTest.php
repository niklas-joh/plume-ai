<?php
/**
 * Integration tests for the note Plume AI shows a site whose Plume Pro is too old for the Calendar.
 *
 * @package Plume\Pro\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Admin;

use Plume\Admin\MovedScreens;
use Plume\Extension\Hooks;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Tested beside Plume Pro, because the note depends on it being active.
 *
 * @since NEXT_VERSION
 */
class UpdateNoticeTest extends IntegrationTestCase {

	/**
	 * Allow plugin updates, because the test site turns file changes off and then nobody may update a plugin.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'file_mod_allowed', '__return_true' );
	}

	/**
	 * Leave the request as it was. The test case puts the filters back.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_GET['page'], $_GET['plume_calendar'] );
		$GLOBALS['pagenow'] = 'index.php';
		parent::tear_down();
	}

	/**
	 * What the notices print for the current user and request.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	private function notices(): string {
		return get_echo( [ MovedScreens::class, 'render_notices' ] );
	}

	/**
	 * A Plume Pro that brings the Calendar needs no note.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_current_plume_pro_shows_no_note(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( Hooks::HOME_LINKS, '__return_empty_array' );
		$_GET['page'] = 'plume';

		$this->assertSame( '', $this->notices() );
	}

	/**
	 * An older one is named on the Plume screens and where the old Calendar address leads, to those who can update it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_older_plume_pro_is_named_to_those_who_can_update_it(): void {
		remove_all_filters( Hooks::HOME_LINKS );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$this->assertSame( '', $this->notices(), 'Other admin screens stay as they are.' );

		$_GET['page'] = 'plume';
		$this->assertStringContainsString( 'Update Plume Pro.', $this->notices() );

		unset( $_GET['page'] );
		$GLOBALS['pagenow']     = 'edit.php';
		$_GET['plume_calendar'] = 'moved';
		$this->assertStringContainsString( 'The Calendar is now part of Plume Pro.', $this->notices() );
		$this->assertStringContainsString( 'Update Plume Pro.', $this->notices() );

		wp_set_current_user( self::$editor_user_id );
		$this->assertStringNotContainsString( 'Update Plume Pro.', $this->notices() );
	}
}
