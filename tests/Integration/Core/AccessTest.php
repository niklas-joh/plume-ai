<?php
/**
 * Integration tests for the site's "Who can use Plume" setting.
 *
 * @package Plume\Tests\Integration\Core
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Core;

use Plume\Admin\AdminMenu;
use Plume\Admin\CommandPalette;
use Plume\Core\Access;
use Plume\Extension\BackgroundText;
use Plume\Modules\Editor\EditorModule;
use Plume\PageMake\PageCreation;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Tests Access through capabilities, the REST server, the menu, tools and the settings route.
 *
 * @since NEXT_VERSION
 */
class AccessTest extends IntegrationTestCase {

	/**
	 * One user of each role.
	 *
	 * @var array<string,int>
	 */
	private static array $users = [];

	/**
	 * Create one user of each role.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		foreach ( [ 'subscriber', 'contributor', 'author', 'editor', 'administrator' ] as $role ) {
			self::$users[ $role ] = self::factory()->user->create( [ 'role' => $role ] );
		}
	}

	/**
	 * Start from the default.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( Access::OPTION );
	}

	/**
	 * Every role the setting lets through, at each level.
	 *
	 * @return array<string,array{0:string,1:string[]}>
	 */
	public static function levels(): array {
		return [
			'everyone who can write' => [ 'contributor', [ 'subscriber', 'contributor', 'author', 'editor', 'administrator' ] ],
			'authors and up'         => [ 'author', [ 'author', 'editor', 'administrator' ] ],
			'editors and up'         => [ 'editor', [ 'editor', 'administrator' ] ],
			'administrators only'    => [ 'administrator', [ 'administrator' ] ],
		];
	}

	/**
	 * The level decides who holds the capability. At the default nobody is turned away.
	 *
	 * @dataProvider levels
	 * @param string   $level   Chosen level.
	 * @param string[] $allowed Roles let through.
	 * @return void
	 */
	public function test_the_level_decides_who_may_use_plume( string $level, array $allowed ): void {
		$this->assertTrue( Access::set( $level ) );

		foreach ( self::$users as $role => $user_id ) {
			$this->assertSame( in_array( $role, $allowed, true ), Access::allows( $user_id ), $role );
		}
		$this->assertFalse( Access::allows( 0 ), 'Nobody signed out.' );
	}

	/**
	 * A role editor plugin that sets the capability on a role has decided for that role.
	 *
	 * @return void
	 */
	public function test_a_role_with_the_capability_set_by_hand_wins(): void {
		Access::set( 'editor' );
		get_role( 'author' )->add_cap( Access::CAPABILITY );
		get_role( 'editor' )->add_cap( Access::CAPABILITY, false );

		try {
			$this->assertTrue( Access::allows( self::factory()->user->create( [ 'role' => 'author' ] ) ) );
			$this->assertFalse( Access::allows( self::factory()->user->create( [ 'role' => 'editor' ] ) ) );
			$this->assertTrue( Access::allows( self::$users['administrator'] ) );
		} finally {
			get_role( 'author' )->remove_cap( Access::CAPABILITY );
			get_role( 'editor' )->remove_cap( Access::CAPABILITY );
		}
	}

	/**
	 * Someone who may not use Plume is refused on every route of Plume and its add-on.
	 *
	 * @return void
	 */
	public function test_routes_refuse_someone_who_may_not_use_plume(): void {
		Access::set( 'editor' );
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route(
					'plume-addon/v1',
					'/anything',
					[
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => [ self::class, 'answer' ],
					]
				);
				register_rest_route(
					'someone-else/v1',
					'/anything',
					[
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => '__return_true',
					]
				);
			}
		);

		wp_set_current_user( self::$users['author'] );
		foreach ( [ '/plume/v1/conversations', '/Plume/V1/conversations', '/plume-addon/v1/anything' ] as $route ) {
			$response = $this->rest_do( 'GET', $route );
			$this->assertSame( 403, $response->get_status(), $route );
			$this->assertSame( 'plume_no_access', $response->as_error()->get_error_code(), $route );
		}

		$this->assertSame( 200, $this->rest_do( 'GET', '/someone-else/v1/anything' )->get_status() );

		wp_set_current_user( self::$users['editor'] );
		$this->assertSame( 200, $this->rest_do( 'GET', '/plume/v1/conversations' )->get_status() );
		$this->assertSame( 200, $this->rest_do( 'GET', '/plume-addon/v1/anything' )->get_status() );

		// The Plume service calls signed out; each route's own rule still decides.
		wp_set_current_user( 0 );
		$this->assertSame( 200, $this->rest_do( 'GET', '/plume-addon/v1/anything' )->get_status() );
	}

	/**
	 * The handler of the add-on route: a class in Plume's namespace.
	 *
	 * @return bool
	 */
	public static function answer(): bool {
		return true;
	}

	/**
	 * The menu asks for the capability and leaves the sidebar. Settings keeps its own rule.
	 *
	 * @return void
	 */
	public function test_the_menu_asks_for_the_capability(): void {
		global $menu, $submenu;
		Access::set( 'administrator' );
		wp_set_current_user( self::$users['editor'] );
		set_current_screen( 'dashboard' );
		$menu    = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		AdminMenu::register();
		Access::lock_menu();

		$this->assertSame( [ Access::CAPABILITY ], array_column( $menu, 1 ) );
		$this->assertSame( [ Access::CAPABILITY ], array_values( array_unique( array_column( $submenu['plume'], 1 ) ) ) );
		$this->assertSame( '', AdminMenu::flow_urls()['seo'] );
		$this->assertSame( [ 'x' ], AdminMenu::action_links( [ 'x' ] ) );

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		Access::hide_menu();
		$this->assertSame( [], $menu );
	}

	/**
	 * A tool call is refused like a route is.
	 *
	 * @return void
	 */
	public function test_tools_refuse_someone_who_may_not_use_plume(): void {
		$executor = new ToolExecutor( new ToolRegistry() );
		$this->assertArrayHasKey( 'posts', $executor->execute( 'get_recent_posts', [], self::$users['author'] ) );

		Access::set( 'editor' );

		$this->assertArrayHasKey( 'error', $executor->execute( 'get_recent_posts', [], self::$users['author'] ) );
		$this->assertArrayHasKey( 'posts', $executor->execute( 'get_recent_posts', [], self::$users['editor'] ) );
	}

	/**
	 * The editor, the command palette, background text and page making ask too, of someone who may edit.
	 *
	 * @return void
	 */
	public function test_the_other_ways_in_ask_too(): void {
		$editor = self::$users['editor'];
		wp_set_current_user( $editor );
		set_current_screen( 'dashboard' );
		$offered = static function (): array {
			wp_dequeue_script( 'plume-editor' );
			wp_dequeue_script( 'plume-commands' );
			EditorModule::enqueue_assets();
			CommandPalette::enqueue_assets();
			return [ wp_script_is( 'plume-editor' ), wp_script_is( 'plume-commands' ) ];
		};
		$this->assertSame( [ true, true ], $offered() );
		$this->assertNull( PageCreation::refusal( $editor ) );
		$write = static fn(): array => BackgroundText::write( [ 'kind' => 'text', 'prompt' => 'T' ], $editor, 1, 100 );
		$this->assertNotSame( 'background_unavailable', $write()['error'] ?? '' );

		Access::set( 'administrator' );

		$this->assertSame( [ false, false ], $offered() );
		$this->assertSame( PageCreation::NOT_PERMITTED, PageCreation::refusal( $editor ) );
		$this->assertSame( 'background_unavailable', $write()['error'] );
	}

	/**
	 * Only an administrator changes the level, and only to one of the four.
	 *
	 * @return void
	 */
	public function test_settings_route_saves_and_validates_the_level(): void {
		$post = function ( string $role, string $level ): int {
			wp_set_current_user( self::$users[ $role ] );
			$request = new \WP_REST_Request( 'POST', '/plume/v1/settings' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( [ 'who_can_use' => $level ] ) );
			return rest_do_request( $request )->get_status();
		};

		$this->assertSame( 403, $post( 'editor', 'editor' ) );
		$this->assertSame( 400, $post( 'administrator', 'nobody' ) );
		$this->assertSame( 'contributor', Access::level() );
		$this->assertSame( 200, $post( 'administrator', 'editor' ) );
		$this->assertSame( 'editor', Access::level() );
		$this->assertSame( 'editor', $this->rest_do( 'GET', '/plume/v1/settings' )->get_data()['who_can_use'] );
	}
}
