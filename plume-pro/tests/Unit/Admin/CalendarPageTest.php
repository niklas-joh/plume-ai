<?php
/**
 * Unit tests for the Calendar admin page.
 *
 * @package Plume\Pro\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Admin\CalendarPage;
use Plume\Pro\Tests\Helpers\RequiresEngine;

/**
 * Covers the mount point, the capability check and the data handed to the bundle.
 *
 * @since NEXT_VERSION
 */
class CalendarPageTest extends TestCase {

	use RequiresEngine;

	protected function setUp(): void {
		parent::setUp();
		$this->require_engine();
		Monkey\setUp();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'http://example.test/wp-admin/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'plugins_url' )->alias( static fn( string $path ): string => 'http://example.test/wp-content/plugins/plume-pro/' . $path );
		\Patchwork\redefine( 'Plume\Content\PostDrafting::is_allowed', static fn(): bool => \current_user_can( 'edit_posts' ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub everything data() reads for one user.
	 *
	 * @param string[]            $caps       Capabilities the user holds.
	 * @param array<string, bool> $modules    Stored plume_modules option.
	 * @param string              $inbox_used Stored `plume_inbox_used` option: '1' once a run has been stored.
	 */
	private function stub_user( array $caps, array $modules = [], string $inbox_used = '0' ): void {
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $caps, true ) );
		Functions\when( 'user_can' )->alias( fn( $user, $cap ) => in_array( $cap, $caps, true ) );
		Functions\when( 'get_option' )->alias(
			function ( string $key, $default = false ) use ( $modules, $inbox_used ) {
				if ( 'plume_inbox_used' === $key ) {
					return $inbox_used;
				}
				return 'plume_modules' === $key ? $modules : $default;
			}
		);
		Functions\when( 'get_post_type_object' )->justReturn(
			(object) [
				'cap' => (object) [
					'create_posts'  => 'edit_posts',
					'publish_posts' => 'publish_posts',
				],
			]
		);
	}

	public function test_data_gives_nonce_admin_url_and_the_users_edit_rights(): void {
		$this->stub_user( [ 'edit_posts', 'edit_others_posts', 'publish_posts' ] );

		$this->assertSame(
			[
				'nonce'       => 'nonce123',
				'adminUrl'    => 'http://example.test/wp-admin/',
				'websiteUrl'  => 'https://wpaimind.com',
				'settingsUrl' => '',
				'calendar'    => [
					'userId'         => 7,
					'canEditOthers'  => true,
					'writeUrl'       => 'http://example.test/wp-admin/admin.php?page=plume&plume_starter=write_post',
					'canMove'        => true,
					'minLeadMinutes' => 5,
					'proposals'      => null,
				],
			],
			CalendarPage::data()
		);
	}

	public function test_data_reports_a_user_who_cannot_edit_others_posts(): void {
		$this->stub_user( [] );

		$this->assertFalse( CalendarPage::data()['calendar']['canEditOthers'] );
	}

	public function test_an_editor_may_move_posts(): void {
		$this->stub_user( [ 'edit_posts', 'edit_others_posts', 'publish_posts' ] );

		$this->assertTrue( CalendarPage::data()['calendar']['canMove'] );
	}

	public function test_a_contributor_may_not_move_posts(): void {
		$this->stub_user( [ 'edit_posts' ] );

		$this->assertFalse( CalendarPage::data()['calendar']['canMove'] );
	}

	public function test_the_lead_time_is_five_minutes(): void {
		$this->stub_user( [] );

		$this->assertSame(
			intdiv( \Plume\Extension\ScheduledPosts::LEAD_SECONDS, 60 ),
			CalendarPage::data()['calendar']['minLeadMinutes']
		);
		$this->assertSame( 5, CalendarPage::data()['calendar']['minLeadMinutes'] );
	}

	public function test_write_url_is_empty_for_a_user_who_cannot_publish(): void {
		$this->stub_user( [ 'edit_posts' ] );

		$this->assertSame( '', CalendarPage::data()['calendar']['writeUrl'] );
	}

	public function test_write_url_is_empty_without_edit_posts(): void {
		$this->stub_user( [ 'publish_posts' ] );

		$this->assertSame( '', CalendarPage::data()['calendar']['writeUrl'] );
	}

	public function test_write_url_is_empty_while_the_chat_module_is_off(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ], [ 'chat' => false ] );

		$this->assertSame( '', CalendarPage::data()['calendar']['writeUrl'] );
	}

	public function test_write_url_is_set_for_an_editor(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts', 'edit_others_posts' ] );

		$this->assertSame(
			'http://example.test/wp-admin/admin.php?page=plume&plume_starter=write_post',
			CalendarPage::data()['calendar']['writeUrl']
		);
	}

	public function test_settings_url_is_given_to_an_administrator(): void {
		$this->stub_user( [ 'manage_options', 'edit_posts' ] );

		$this->assertSame(
			'http://example.test/wp-admin/admin.php?page=plume-settings',
			CalendarPage::data()['settingsUrl']
		);
	}

	public function test_render_prints_the_mount_point_and_enqueues_the_bundle(): void {
		$scripts = [];
		$styles  = [];
		$this->stub_user( [ 'edit_posts', 'manage_options', 'publish_posts' ] );
		Functions\when( 'wp_enqueue_script' )->alias(
			function ( $handle, $src, $deps ) use ( &$scripts ): void {
				$scripts[ $handle ] = $deps;
			}
		);
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		\Patchwork\redefine( \Plume\Pro\Runs\Inbox::class . '::listed', static fn() => true );
		Functions\when( 'wp_set_script_translations' )->justReturn( true );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'wp_style_add_data' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->alias(
			function ( $handle, $src, $deps ) use ( &$styles ): void {
				$styles[ $handle ] = $deps;
			}
		);

		ob_start();
		CalendarPage::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( '<div id="plume-calendar" class="plume-screen__body"></div>', $html );
		$this->assertStringContainsString( 'href="http://example.test/wp-admin/admin.php?page=plume-calendar" aria-current="page"', $html );
		$this->assertContains( 'wp-date', $scripts['plume-calendar'] );
		$this->assertSame( [ 'wp-components' ], $styles['plume-calendar'] );
	}

	public function test_render_refuses_a_user_who_cannot_edit_posts(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( 'wp_die' )->once()->andReturnUsing(
			function (): void {
				throw new \RuntimeException( 'died' );
			}
		);

		$this->expectException( \RuntimeException::class );
		CalendarPage::render();
	}

	public function test_proposals_are_not_asked_for_while_no_run_has_ever_been_stored(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ] );

		$this->assertNull( CalendarPage::data()['calendar']['proposals'] );
	}

	public function test_proposals_are_asked_for_once_the_inbox_is_in_use_by_someone_who_may_schedule(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ], [], '1' );

		$this->assertSame(
			[ 'activityUrl' => 'http://example.test/wp-admin/admin.php?page=plume-activity' ],
			CalendarPage::data()['calendar']['proposals']
		);
	}

	public function test_a_contributor_is_not_shown_proposals(): void {
		$this->stub_user( [ 'edit_posts' ], [], '1' );

		$this->assertNull( CalendarPage::data()['calendar']['proposals'] );
	}

	public function test_proposals_follow_the_inbox_kill_switch(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ], [], '1' );
		\Brain\Monkey\Filters\expectApplied( 'plume_review_inbox_enabled' )->andReturn( false );

		$this->assertNull( CalendarPage::data()['calendar']['proposals'] );
	}
}
