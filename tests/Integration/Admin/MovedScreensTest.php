<?php
/**
 * Integration tests for the addresses of the screens that moved to the add-on.
 *
 * @package Plume\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Admin;

use Plume\Admin\MovedScreens;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * A bookmarked Calendar or Activity address leads somewhere useful on every WordPress version.
 *
 * @since NEXT_VERSION
 */
class MovedScreensTest extends IntegrationTestCase {

	/**
	 * Leave the request and the page list as they were.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_GET['page'], $GLOBALS['_registered_pages']['plume_page_plume-calendar'] );
		parent::tear_down();
	}

	/**
	 * Both ways core refuses an address, with both old addresses.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{string, string, string}>
	 */
	public static function refusals(): array {
		$posts = 'edit.php?post_type=post&post_status=future&plume_calendar=moved';
		return [
			'calendar, WordPress 7.2 and later' => [ 'wp_admin_page_not_found', 'plume-calendar', $posts ],
			'calendar, before WordPress 7.2'    => [ 'admin_page_access_denied', 'plume-calendar', $posts ],
			'activity, WordPress 7.2 and later' => [ 'wp_admin_page_not_found', 'plume-activity', 'admin.php?page=plume' ],
			'activity, before WordPress 7.2'    => [ 'admin_page_access_denied', 'plume-activity', 'admin.php?page=plume' ],
		];
	}

	/**
	 * An author who opens an old address is sent on instead of seeing an error page.
	 *
	 * @dataProvider refusals
	 * @since NEXT_VERSION
	 * @param string $action   Action core fires before it refuses the page.
	 * @param string $page     Old page slug.
	 * @param string $expected Where the person ends up, relative to wp-admin.
	 * @return void
	 */
	public function test_an_old_address_leads_somewhere_useful( string $action, string $page, string $expected ): void {
		wp_set_current_user( self::$editor_user_id );

		$this->assertSame( admin_url( $expected ), $this->refuse( $action, $page ) );
	}

	/**
	 * Someone who may not edit posts gets core's own refusal.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_reader_is_not_sent_on(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertNull( $this->refuse( 'wp_admin_page_not_found', 'plume-calendar' ) );
	}

	/**
	 * The add-on's own screen is never redirected away from, whoever is refused there.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_registered_screen_keeps_its_address(): void {
		wp_set_current_user( self::$editor_user_id );
		$GLOBALS['_registered_pages']['plume_page_plume-calendar'] = true;

		$this->assertNull( $this->refuse( 'admin_page_access_denied', 'plume-calendar' ) );
	}

	/**
	 * Have core refuse a page, and return where the person was sent, or null.
	 *
	 * @since NEXT_VERSION
	 * @param string $action Action core fires.
	 * @param string $page   Page slug asked for.
	 * @return string|null
	 */
	private function refuse( string $action, string $page ): ?string {
		$_GET['page'] = $page;
		// The redirect ends the request, so stop at the address instead.
		add_filter(
			'wp_redirect',
			static function ( $location ): void {
				throw new \RuntimeException( $location );
			}
		);
		MovedScreens::register();

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- core's own actions.
			do_action( $action );
		} catch ( \RuntimeException $sent ) {
			return $sent->getMessage();
		}
		return null;
	}
}
