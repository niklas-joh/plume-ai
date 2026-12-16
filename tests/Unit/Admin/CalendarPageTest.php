<?php
/**
 * Unit tests for the Calendar admin page.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\CalendarPage;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_WEBSITE_URL' ) ) {
	define( 'PLUME_WEBSITE_URL', 'https://wpaimind.com' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}

/**
 * Covers the mount point, the capability check and the data handed to the bundle.
 *
 * @since NEXT_VERSION
 */
class CalendarPageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'http://example.test/wp-admin/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub everything data() reads for one user.
	 *
	 * @param string[]             $caps      Capabilities the user holds.
	 * @param string               $tier      Site tier option value ('' for none stored).
	 * @param array<string, bool>  $modules   Stored plume_modules option.
	 * @param mixed                $dismissed User meta value for the dismissal.
	 * @param string               $inbox_used Stored `plume_inbox_used` option: '1' once a run has been stored.
	 */
	private function stub_user( array $caps, string $tier = 'free', array $modules = [], $dismissed = '', string $inbox_used = '0' ): void {
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $caps, true ) );
		Functions\when( 'get_option' )->alias(
			function ( string $key, $default = false ) use ( $tier, $modules, $inbox_used ) {
				if ( 'plume_site_tier' === $key && '' !== $tier ) {
					return $tier;
				}
				if ( 'plume_inbox_used' === $key ) {
					return $inbox_used;
				}
				return 'plume_modules' === $key ? $modules : $default;
			}
		);
		Functions\when( 'get_user_meta' )->justReturn( $dismissed );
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
				'websiteUrl'  => PLUME_WEBSITE_URL,
				'settingsUrl' => '',
				'calendar'    => [
					'userId'         => 7,
					'canEditOthers'  => true,
					'writeUrl'       => 'http://example.test/wp-admin/admin.php?page=plume-generator',
					'canMove'        => true,
					'minLeadMinutes' => 5,
					'suggest'        => [ 'estimatedCredits' => 3, 'connected' => false ],
					'proBox'         => null,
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

	public function test_the_lead_time_is_the_generators_five_minutes(): void {
		$this->stub_user( [] );

		$this->assertSame(
			intdiv( \Plume\Tools\ScheduleDate::MIN_LEAD_SECONDS, 60 ),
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

	public function test_write_url_is_empty_while_the_generator_module_is_off(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ], 'free', [ 'generator' => false ] );

		$this->assertSame( '', CalendarPage::data()['calendar']['writeUrl'] );
	}

	public function test_write_url_is_set_for_an_editor(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts', 'edit_others_posts' ] );

		$this->assertSame(
			'http://example.test/wp-admin/admin.php?page=plume-generator',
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

	public function test_suggestions_are_offered_with_the_credit_estimate_on_the_managed_service(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ] );

		$this->assertSame( [ 'estimatedCredits' => 3, 'connected' => false ], CalendarPage::data()['calendar']['suggest'] );
	}

	public function test_suggestions_are_free_when_the_site_uses_its_own_key(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ], 'pro_byok' );

		$this->assertSame( [ 'estimatedCredits' => 0, 'connected' => false ], CalendarPage::data()['calendar']['suggest'] );
	}

	public function test_suggestions_are_hidden_from_a_user_who_cannot_publish(): void {
		$this->stub_user( [ 'edit_posts' ] );

		$this->assertNull( CalendarPage::data()['calendar']['suggest'] );
	}

	public function test_suggestions_are_hidden_while_the_generator_module_is_off(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ], 'free', [ 'generator' => false ] );

		$this->assertNull( CalendarPage::data()['calendar']['suggest'] );
	}

	public function test_pro_box_is_offered_to_an_administrator_on_the_free_plan(): void {
		$this->stub_user( [ 'manage_options', 'edit_posts' ] );

		$this->assertSame(
			[ 'upgradeUrl' => 'http://example.test/wp-admin/admin.php?page=plume-upgrade' ],
			CalendarPage::data()['calendar']['proBox']
		);
	}

	public function test_pro_box_is_offered_when_no_tier_is_stored(): void {
		$this->stub_user( [ 'manage_options' ], '' );

		$this->assertNotNull( CalendarPage::data()['calendar']['proBox'] );
	}

	/**
	 * @dataProvider paid_tiers
	 */
	public function test_pro_box_is_hidden_on_a_paid_plan( string $tier ): void {
		$this->stub_user( [ 'manage_options' ], $tier );

		$this->assertNull( CalendarPage::data()['calendar']['proBox'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function paid_tiers(): array {
		return [
			'pro_managed' => [ 'pro_managed' ],
			'pro_byok'    => [ 'pro_byok' ],
		];
	}

	public function test_pro_box_treats_an_unknown_tier_as_free(): void {
		$this->stub_user( [ 'manage_options' ], 'enterprise' );

		$this->assertNotNull( CalendarPage::data()['calendar']['proBox'] );
	}

	public function test_pro_box_is_hidden_from_a_user_who_cannot_manage_options(): void {
		$this->stub_user( [ 'edit_posts', 'edit_others_posts', 'publish_posts' ] );

		$this->assertNull( CalendarPage::data()['calendar']['proBox'] );
	}

	public function test_pro_box_is_hidden_once_dismissed(): void {
		$this->stub_user( [ 'manage_options' ], 'free', [], '1' );

		$this->assertNull( CalendarPage::data()['calendar']['proBox'] );
	}

	public function test_register_hooks_the_meta_registration_on_init(): void {
		CalendarPage::register();

		$this->assertNotFalse( has_action( 'init', [ CalendarPage::class, 'register_meta' ] ) );
	}

	public function test_register_meta_exposes_the_dismissal_through_rest_for_users(): void {
		$captured = [];
		Functions\when( 'register_meta' )->alias(
			function ( $type, $key, $args ) use ( &$captured ): bool {
				$captured = [ $type, $key, $args ];
				return true;
			}
		);

		CalendarPage::register_meta();

		[ $type, $key, $args ] = $captured;
		$this->assertSame( 'user', $type );
		$this->assertSame( 'plume_calendar_pro_box_dismissed', $key );
		$this->assertSame( 'boolean', $args['type'] );
		$this->assertTrue( $args['single'] );
		$this->assertFalse( $args['default'] );
		$this->assertTrue( $args['show_in_rest'] );
		$this->assertSame( 'rest_sanitize_boolean', $args['sanitize_callback'] );
		$this->assertSame( [ CalendarPage::class, 'can_write_dismissal' ], $args['auth_callback'] );
	}

	public function test_the_dismissal_is_writable_only_for_a_user_the_current_user_may_edit(): void {
		Functions\when( 'current_user_can' )->alias(
			fn( $cap, $user_id = 0 ) => 'edit_user' === $cap && 7 === $user_id
		);

		$this->assertTrue( CalendarPage::can_write_dismissal( false, 'plume_calendar_pro_box_dismissed', 7 ) );
		$this->assertFalse( CalendarPage::can_write_dismissal( true, 'plume_calendar_pro_box_dismissed', 8 ) );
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
		Functions\when( 'wp_set_script_translations' )->justReturn( true );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->alias(
			function ( $handle, $src, $deps ) use ( &$styles ): void {
				$styles[ $handle ] = $deps;
			}
		);

		ob_start();
		CalendarPage::render();
		$html = ob_get_clean();

		$this->assertSame( '<div id="plume-calendar" class="plume-page"></div>', $html );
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
		$this->stub_user( [ 'edit_posts', 'publish_posts' ], 'free', [], '', '1' );

		$this->assertSame(
			[ 'activityUrl' => 'http://example.test/wp-admin/admin.php?page=plume-activity' ],
			CalendarPage::data()['calendar']['proposals']
		);
	}

	public function test_a_contributor_is_not_shown_proposals(): void {
		$this->stub_user( [ 'edit_posts' ], 'free', [], '', '1' );

		$this->assertNull( CalendarPage::data()['calendar']['proposals'] );
	}

	public function test_proposals_follow_the_inbox_kill_switch(): void {
		$this->stub_user( [ 'edit_posts', 'publish_posts' ], 'free', [], '', '1' );
		\Brain\Monkey\Filters\expectApplied( 'plume_review_inbox_enabled' )->andReturn( false );

		$this->assertNull( CalendarPage::data()['calendar']['proposals'] );
	}
}
