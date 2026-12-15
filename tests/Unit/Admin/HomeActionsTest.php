<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\AdminMenu;
use Plume\Admin\HomeActions;
use Plume\Telemetry\EventSchema;

/**
 * Unit tests for HomeActions: which home screen actions a user can see.
 */
class HomeActionsTest extends TestCase {

	private const RECORD_KEYS = [ 'id', 'category', 'title', 'description', 'url', 'icon', 'step' ];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'admin_url' )->alias(
			function ( string $path ): string {
				return 'http://example.test/wp-admin/' . $path;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub the current user's capabilities and the stored module state.
	 *
	 * @param string[]            $caps    Capabilities the user holds.
	 * @param array<string, bool> $modules Stored `plume_modules` value.
	 */
	private function as_user( array $caps, array $modules = [] ): void {
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap ) use ( $caps ): bool {
				return in_array( $cap, $caps, true );
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( string $key, $default = false ) use ( $modules ) {
				return 'plume_modules' === $key ? $modules : $default;
			}
		);
	}

	/**
	 * @param array<int, array<string, string>> $actions Resolved records.
	 * @return string[] Their ids.
	 */
	private function ids( array $actions ): array {
		return array_column( $actions, 'id' );
	}

	public function test_an_editor_sees_all_six_actions_in_order(): void {
		$this->as_user( [ 'edit_posts' ] );

		$this->assertSame(
			[ 'write-post', 'plan-calendar', 'rewrite-post', 'fill-seo-fields', 'review-seo', 'create-image' ],
			$this->ids( HomeActions::resolve() )
		);
	}

	public function test_every_record_has_the_agreed_shape_and_a_full_admin_url(): void {
		$this->as_user( [ 'edit_posts' ] );
		$actions = HomeActions::resolve();

		foreach ( $actions as $action ) {
			$this->assertSame( self::RECORD_KEYS, array_keys( $action ) );
			foreach ( $action as $value ) {
				$this->assertNotSame( '', $value );
			}
			$this->assertStringStartsWith( 'http://example.test/wp-admin/', $action['url'] );
		}
		$this->assertSame(
			'http://example.test/wp-admin/admin.php?page=plume-seo&filter=missing',
			$actions[ array_search( 'fill-seo-fields', $this->ids( $actions ), true ) ]['url']
		);
	}

	public function test_a_user_without_edit_posts_sees_nothing(): void {
		$this->as_user( [] );

		$this->assertSame( [], HomeActions::resolve() );
		$this->assertSame(
			[
				'categories' => [],
				'actions'    => [],
			],
			HomeActions::payload()
		);
	}

	public function test_a_disabled_module_removes_its_actions_and_empty_categories(): void {
		$this->as_user(
			[ 'edit_posts' ],
			[
				'seo'    => false,
				'images' => false,
			]
		);

		$payload = HomeActions::payload();

		$this->assertSame( [ 'write-post', 'plan-calendar', 'rewrite-post' ], $this->ids( $payload['actions'] ) );
		$this->assertSame( [ 'content' ], array_column( $payload['categories'], 'id' ) );
		$this->assertSame( HomeActions::CATEGORY_IDS, array_keys( HomeActions::categories() ) );
	}

	/**
	 * @return array<string, array{0: array<string, bool>}>
	 */
	public static function module_states(): array {
		return [
			'defaults'      => [ [] ],
			'seo off'       => [ [ 'seo' => false ] ],
			'images off'    => [ [ 'images' => false ] ],
			'generator off' => [ [ 'generator' => false ] ],
			'chat off'      => [ [ 'chat' => false ] ],
		];
	}

	/**
	 * @dataProvider module_states
	 * @param array<string, bool> $modules Stored module state.
	 */
	public function test_visibility_follows_the_module_each_screen_needs( array $modules ): void {
		$this->as_user( [ 'edit_posts' ], $modules );

		$urls = AdminMenu::flow_urls();
		$ids  = $this->ids( HomeActions::resolve() );
		$on   = fn( string $module ): bool => false !== ( $modules[ $module ] ?? true );

		$this->assertSame( '' !== $urls['seo'], in_array( 'review-seo', $ids, true ) );
		$this->assertSame( '' !== $urls['seo'], in_array( 'fill-seo-fields', $ids, true ) );
		$this->assertSame( '' !== $urls['images'], in_array( 'create-image', $ids, true ) );
		$this->assertSame( $on( 'generator' ), in_array( 'write-post', $ids, true ) );
		$this->assertSame( $on( 'chat' ), in_array( 'rewrite-post', $ids, true ) );
	}

	public function test_capability_is_checked_per_definition(): void {
		$definition = [
			'id'         => 'admin-only',
			'category'   => 'content',
			'title'      => 'Admin only',
			'path'       => 'admin.php?page=x',
			'capability' => 'manage_options',
		];

		$this->as_user( [ 'edit_posts' ] );
		$this->assertSame( [], HomeActions::resolve( [ $definition ] ) );

		$this->as_user( [ 'edit_posts', 'manage_options' ] );
		$this->assertSame( [ 'admin-only' ], $this->ids( HomeActions::resolve( [ $definition ] ) ) );
	}

	public function test_incomplete_or_unknown_definitions_are_dropped(): void {
		$this->as_user( [ 'edit_posts' ] );
		$good = [
			'id'       => 'ok',
			'category' => 'content',
			'title'    => 'Ok',
			'path'     => 'edit.php',
		];

		$resolved = HomeActions::resolve(
			[
				$good,
				array_merge( $good, [ 'id' => 'a', 'category' => 'nope' ] ),
				array_merge( $good, [ 'id' => 'b', 'title' => '' ] ),
				array_merge( $good, [ 'id' => 'c', 'path' => '' ] ),
				[ 'title' => 'No id' ],
			]
		);

		$this->assertSame( [ 'ok' ], $this->ids( $resolved ) );
	}

	public function test_click_tracking_steps_already_exist_in_the_event_schema(): void {
		$this->as_user( [ 'edit_posts' ] );
		$allowed = EventSchema::SPEC['next_step_click']['step']['values'];

		foreach ( HomeActions::resolve() as $action ) {
			$this->assertContains( $action['step'], $allowed, $action['id'] );
		}
	}

	public function test_ids_are_unique_kebab_case_and_copy_has_no_dashes(): void {
		$this->as_user( [ 'edit_posts' ] );
		$actions = HomeActions::resolve();

		$this->assertSame( $this->ids( $actions ), array_values( array_unique( $this->ids( $actions ) ) ) );
		foreach ( $actions as $action ) {
			$this->assertMatchesRegularExpression( '/^[a-z]+(-[a-z]+)*$/', $action['id'] );
			$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', $action['title'] . $action['description'] );
		}
	}
}
