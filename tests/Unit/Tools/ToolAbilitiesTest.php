<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\ToolAbilities;
use Plume\Tools\ToolRegistry;
use PHPUnit\Framework\TestCase;

/**
 * What Plume hands to core when it registers its tools as abilities.
 *
 * Core's own validation and permission handling are covered on a real WordPress in
 * tests/Integration/Tools/ToolAbilitiesTest.php.
 */
class ToolAbilitiesTest extends TestCase {

	private const TOOLS = [
		'get_recent_posts',
		'get_post_content',
		'search_posts',
		'plan_post',
		'plan_update',
		'submit_post_content',
		'get_pages',
		'get_site_info',
		'generate_seo_meta',
		'find_pictures',
		'plan_page',
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_ability_name_swaps_underscores_for_dashes(): void {
		$this->assertSame( 'plume/get-recent-posts', ToolAbilities::ability_name( 'get_recent_posts' ) );
		$this->assertSame( 'plume/generate-seo-meta', ToolAbilities::ability_name( 'generate_seo_meta' ) );
	}

	public function test_every_tool_is_registered_under_a_name_core_accepts(): void {
		$registrations = ToolAbilities::registrations();

		$this->assertCount( count( self::TOOLS ), $registrations );
		foreach ( array_keys( $registrations ) as $name ) {
			$this->assertMatchesRegularExpression( '#^[a-z0-9-]+/[a-z0-9-]+$#', $name );
		}
		foreach ( self::TOOLS as $tool ) {
			$this->assertArrayHasKey( ToolAbilities::ability_name( $tool ), $registrations, $tool );
		}
	}

	public function test_no_tool_exists_only_to_reply(): void {
		$registrations = ToolAbilities::registrations();

		$this->assertCount( 11, $registrations );
		$this->assertArrayNotHasKey( 'plume/chat-response', $registrations );
		$this->assertArrayNotHasKey( 'plume-chat', ToolAbilities::categories() );
		foreach ( $registrations as $name => $args ) {
			$this->assertStringNotContainsString( 'chat_response', $args['description'], $name );
		}
		$this->assertStringContainsString( 'do not reply first to ask permission', $registrations['plume/plan-update']['description'] );
		$this->assertStringContainsString( 'never write the post in your reply', $registrations['plume/plan-post']['description'] );
	}

	public function test_every_category_used_is_registered_and_has_a_valid_slug(): void {
		$slugs = array_keys( ToolAbilities::categories() );

		foreach ( $slugs as $slug ) {
			$this->assertMatchesRegularExpression( '#^[a-z0-9]+(-[a-z0-9]+)*$#', $slug );
		}
		foreach ( ToolAbilities::registrations() as $name => $args ) {
			$this->assertContains( $args['category'], $slugs, $name );
		}
	}

	public function test_every_ability_has_what_core_requires(): void {
		foreach ( ToolAbilities::registrations() as $name => $args ) {
			foreach ( [ 'label', 'description', 'category' ] as $key ) {
				$this->assertIsString( $args[ $key ], $name . ' ' . $key );
				$this->assertNotSame( '', $args[ $key ], $name . ' ' . $key );
			}
			$this->assertIsCallable( $args['execute_callback'], $name );
			$this->assertIsCallable( $args['permission_callback'], $name );
			// Core rejects any input to an ability that has no input schema.
			$this->assertSame( 'object', $args['input_schema']['type'], $name );
			$this->assertIsArray( $args['input_schema']['properties'], $name );
			$this->assertSame( 'object', $args['output_schema']['type'], $name );
			$this->assertArrayNotHasKey( 'required', $args['output_schema'], $name . ': the error result must still fit.' );
			$this->assertArrayHasKey( 'error', $args['output_schema']['properties'], $name );
			$this->assertFalse( $args['meta']['show_in_rest'], $name );
		}
	}

	public function test_plume_metadata_names_the_tool_and_the_four_flags(): void {
		foreach ( self::TOOLS as $tool ) {
			$plume = ToolAbilities::registrations()[ ToolAbilities::ability_name( $tool ) ]['meta']['plume'];

			$this->assertSame( $tool, $plume['tool'] );
			$this->assertIsString( $plume['capability'] );
			foreach ( [ 'writes', 'reversible', 'personal_data', 'untrusted_input' ] as $flag ) {
				$this->assertIsBool( $plume[ $flag ], $tool . ' ' . $flag );
			}
		}
	}

	public function test_the_write_tools_are_flagged_as_writing(): void {
		$meta = array_column(
			array_map( static fn( array $args ): array => $args['meta']['plume'], ToolAbilities::registrations() ),
			'writes',
			'tool'
		);

		$writing = array_keys( array_filter( $meta ) );
		sort( $writing );
		$this->assertSame( [ 'generate_seo_meta', 'plan_page', 'plan_post', 'plan_update', 'submit_post_content' ], $writing );
	}

	public function test_only_the_tools_that_can_write_over_something_are_marked_destructive(): void {
		$destructive = array_keys(
			array_filter( ToolAbilities::registrations(), static fn( array $args ): bool => $args['meta']['annotations']['destructive'] )
		);

		sort( $destructive );
		$this->assertSame( [ 'plume/generate-seo-meta', 'plume/plan-update', 'plume/submit-post-content' ], $destructive );
	}

	public function test_advisory_arguments_are_not_required_by_the_ability(): void {
		$schema = ToolAbilities::registrations()['plume/plan-post']['input_schema'];

		$this->assertArrayHasKey( 'analysis', $schema['properties'] );
		$this->assertSame( [ 'title', 'content' ], $schema['required'] );
	}

	public function test_registers_categories_before_abilities_on_the_core_actions(): void {
		ToolAbilities::register_hooks();

		$this->assertNotFalse( has_action( 'wp_abilities_api_categories_init', [ ToolAbilities::class, 'register_categories' ] ) );
		$this->assertNotFalse( has_action( 'wp_abilities_api_init', [ ToolAbilities::class, 'register' ] ) );
	}

	public function test_register_hands_every_ability_to_core(): void {
		$registered = [];
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name, array $args ) use ( &$registered ) {
				$registered[ $name ] = $args;
				return null;
			}
		);
		$categories = [];
		Functions\when( 'wp_register_ability_category' )->alias(
			static function ( string $slug, array $args ) use ( &$categories ) {
				$categories[ $slug ] = $args;
				return null;
			}
		);

		ToolAbilities::register_categories();
		ToolAbilities::register();

		$this->assertCount( 3, $categories );
		// The chat tools, and the four abilities chat is not offered.
		$this->assertCount( count( self::TOOLS ) + 4, $registered );
		foreach ( [ 'plume/get-page-parts', 'plume/propose-page-changes', 'plume/check-suggestion', 'plume/design-kept-page' ] as $name ) {
			$this->assertArrayNotHasKey( 'tool', $registered[ $name ]['meta']['plume'] );
			$this->assertFalse( $registered[ $name ]['meta']['show_in_rest'] );
		}
	}

	public function test_permission_requires_the_capability_and_an_available_tool(): void {
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = false ) => 'plume_enable_write_tools' === $key ? false : $default );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$checked = [];
		Functions\when( 'user_can' )->alias(
			static function ( int $user_id, string $capability ) use ( &$checked ): bool {
				$checked[] = [ $user_id, $capability ];
				return true;
			}
		);

		$registrations = ToolAbilities::registrations();

		$this->assertTrue( ( $registrations['plume/get-recent-posts']['permission_callback'] )( [] ) );
		$this->assertSame( [ [ 7, 'use_plume' ], [ 7, 'edit_posts' ] ], $checked );
		// Writing is off, so a write tool is refused even for a user who holds the capability.
		$this->assertFalse( ( $registrations['plume/plan-post']['permission_callback'] )( [] ) );
	}

	public function test_permission_refuses_when_the_module_is_off(): void {
		// Write tools are on; only the SEO module is explicitly disabled.
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = [] ) => 'plume_modules' === $key ? [ 'seo' => false ] : $default );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'user_can' )->justReturn( true );

		$registrations = ToolAbilities::registrations();

		$this->assertFalse( ( $registrations['plume/generate-seo-meta']['permission_callback'] )( [] ) );
	}

	public function test_the_post_tools_name_the_action_in_the_permission_list(): void {
		$actions = [];
		foreach ( ToolAbilities::registrations() as $args ) {
			$plume = $args['meta']['plume'];
			if ( null !== $plume['action'] ) {
				$actions[ $plume['tool'] ] = $plume['action'];
			}
		}

		$this->assertSame(
			[
				'plan_post'           => 'create_post',
				'plan_update'         => 'update_post',
				'submit_post_content' => 'update_post',
				'generate_seo_meta'   => 'seo_meta',
				'plan_page'           => 'create_post',
			],
			$actions
		);
	}

	public function test_permission_refuses_a_tool_the_site_has_set_to_never(): void {
		Functions\when( 'get_option' )->alias(
			static fn( string $key, $default = false ) => 'plume_tool_permissions' === $key ? [ 'create_post' => 'never' ] : $default
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'user_can' )->justReturn( true );

		$registrations = ToolAbilities::registrations();

		$this->assertFalse( ( $registrations['plume/plan-post']['permission_callback'] )( [] ) );
		$this->assertTrue( ( $registrations['plume/plan-update']['permission_callback'] )( [] ) );
	}
}
