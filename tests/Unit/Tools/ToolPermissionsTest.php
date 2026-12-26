<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;
use PHPUnit\Framework\TestCase;

class ToolPermissionsTest extends TestCase {

	/**
	 * In-memory stand-in for the options table.
	 *
	 * @var array<string,mixed>
	 */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = [];
		Functions\when( '__' )->alias( static fn( $text ) => $text );
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $this->options[ $key ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Give every update plan a post to change, in the given status.
	 */
	private function post_being_changed_is( string $status ): void {
		$post              = new \WP_Post();
		$post->post_status = $status;
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
		Functions\when( 'get_post' )->justReturn( $post );
	}

	public function test_posts_ask_and_seo_details_are_allowed_by_default(): void {
		$this->assertSame(
			[
				ToolPermissions::CREATE_POST  => 'ask',
				ToolPermissions::UPDATE_POST  => 'ask',
				ToolPermissions::PUBLISH_POST => 'ask',
				ToolPermissions::SEO_META     => 'allow',
			],
			ToolPermissions::all()
		);
	}

	public function test_seo_details_can_be_set_to_ask_and_back_to_the_default(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$this->assertSame( 'ask', ToolPermissions::mode( ToolPermissions::SEO_META ) );
		$this->assertSame( [ 'seo_meta' => 'ask' ], $this->options[ ToolPermissions::OPTION ] );

		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ALLOW );
		$this->assertSame( [], $this->options[ ToolPermissions::OPTION ], 'Allow is the default, so it is stored as unset.' );
	}

	public function test_the_kind_of_change_a_plan_makes(): void {
		$this->assertSame( 'create_post', ToolPermissions::action_for_plan( [ 'plan_type' => 'create' ] ) );
		$this->assertSame( 'create_post', ToolPermissions::action_for_plan( [] ) );
		$this->assertSame( 'update_post', ToolPermissions::action_for_plan( [ 'plan_type' => 'update' ] ) );
		$this->assertSame( 'seo_meta', ToolPermissions::action_for_plan( [ 'plan_type' => 'seo' ] ) );
	}

	public function test_always_allow_on_an_seo_plan_covers_seo_details_only(): void {
		$plan = [ 'plan_type' => 'seo', 'post_status' => 'publish', 'post_id' => 7 ];
		$this->post_being_changed_is( 'publish' );

		$this->assertSame( [ 'seo_meta' ], ToolPermissions::actions_for_plan( $plan ), 'A live post is not publishing when only its SEO details change.' );
	}

	public function test_a_saved_mode_is_returned(): void {
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ALLOW );

		$this->assertSame( 'allow', ToolPermissions::mode( ToolPermissions::CREATE_POST ) );
		$this->assertSame( 'ask', ToolPermissions::mode( ToolPermissions::UPDATE_POST ) );
	}

	public function test_setting_the_default_removes_the_saved_value(): void {
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_NEVER );
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ASK );

		$this->assertSame( [], $this->options[ ToolPermissions::OPTION ] );
	}

	public function test_an_unknown_action_or_mode_is_ignored(): void {
		$this->assertFalse( ToolPermissions::set( 'delete_everything', 'allow' ) );
		$this->assertFalse( ToolPermissions::set( ToolPermissions::CREATE_POST, 'sometimes' ) );
		$this->assertArrayNotHasKey( ToolPermissions::OPTION, $this->options );
	}

	public function test_a_corrupt_stored_value_falls_back_to_the_default(): void {
		$this->options[ ToolPermissions::OPTION ] = [ ToolPermissions::CREATE_POST => 'yes please' ];
		$this->assertSame( 'ask', ToolPermissions::mode( ToolPermissions::CREATE_POST ) );

		$this->options[ ToolPermissions::OPTION ] = 'not an array';
		$this->assertSame( 'ask', ToolPermissions::mode( ToolPermissions::CREATE_POST ) );
	}

	public function test_publishing_needs_its_own_permission_on_top_of_the_action(): void {
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ALLOW );

		$this->assertSame( 'allow', ToolPermissions::decide( [ 'plan_type' => 'create', 'post_status' => 'draft' ] ) );
		$this->assertSame( 'ask', ToolPermissions::decide( [ 'plan_type' => 'create', 'post_status' => 'publish' ] ) );
		$this->assertSame( 'ask', ToolPermissions::decide( [ 'plan_type' => 'create', 'post_status' => 'future' ] ) );

		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ALLOW );
		$this->assertSame( 'allow', ToolPermissions::decide( [ 'plan_type' => 'create', 'post_status' => 'publish' ] ) );
	}

	public function test_the_strictest_mode_wins(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->post_being_changed_is( 'draft' );

		$this->assertSame( 'allow', ToolPermissions::decide( [ 'plan_type' => 'update', 'post_id' => 7, 'post_status' => '' ] ) );
		$this->assertSame( 'never', ToolPermissions::decide( [ 'plan_type' => 'update', 'post_id' => 7, 'post_status' => 'publish' ] ) );
	}

	public function test_always_allow_on_a_publish_plan_covers_publishing_too(): void {
		$this->post_being_changed_is( 'draft' );

		$this->assertSame( [ 'create_post' ], ToolPermissions::actions_for_plan( [ 'plan_type' => 'create', 'post_status' => 'draft' ] ) );
		$this->assertSame( [ 'update_post', 'publish_post' ], ToolPermissions::actions_for_plan( [ 'plan_type' => 'update', 'post_id' => 7, 'post_status' => 'publish' ] ) );
	}

	public function test_changing_a_post_that_is_already_live_counts_as_publishing(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );

		$plan = [ 'plan_type' => 'update', 'post_id' => 7, 'post_status' => '' ];

		$this->post_being_changed_is( 'draft' );
		$this->assertSame( 'allow', ToolPermissions::decide( $plan ) );

		$this->post_being_changed_is( 'publish' );
		$this->assertSame( 'ask', ToolPermissions::decide( $plan ) );
		$this->assertSame( [ 'update_post', 'publish_post' ], ToolPermissions::actions_for_plan( $plan ) );
	}

	public function test_publishing_is_off_only_for_a_public_status_when_publish_is_never(): void {
		$this->assertFalse( ToolPermissions::publishing_is_off( 'publish' ) );

		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->assertTrue( ToolPermissions::publishing_is_off( 'publish' ) );
		$this->assertTrue( ToolPermissions::publishing_is_off( 'future' ) );
		$this->assertFalse( ToolPermissions::publishing_is_off( 'draft' ) );
	}

	public function test_nobody_may_create_or_publish_an_unregistered_post_type(): void {
		Functions\when( 'get_post_type_object' )->justReturn( null );
		Functions\expect( 'current_user_can' )->never();
		Functions\expect( 'user_can' )->never();

		$this->assertFalse( ToolPermissions::may_create( 'nope' ) );
		$this->assertFalse( ToolPermissions::may_create( 'nope', 3 ) );
		$this->assertFalse( ToolPermissions::may_publish( 'nope' ) );
		$this->assertFalse( ToolPermissions::may_publish( 'nope', 3 ) );
	}

	public function test_a_post_type_with_a_capability_switched_off_is_refused_without_an_error(): void {
		Functions\when( 'get_post_type_object' )->justReturn(
			(object) [
				'cap' => (object) [
					'create_posts'  => false,
					'publish_posts' => false,
				],
			]
		);
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'user_can' )->justReturn( false );

		$this->assertFalse( ToolPermissions::may_create( 'locked' ) );
		$this->assertFalse( ToolPermissions::may_create( 'locked', 3 ) );
		$this->assertFalse( ToolPermissions::may_publish( 'locked' ) );
		$this->assertFalse( ToolPermissions::may_publish( 'locked', 3 ) );
	}

	public function test_a_refused_tool_gives_writing_off_before_never_before_module_off(): void {
		$this->options['plume_enable_write_tools'] = false;
		$this->options['plume_modules']            = [ 'seo' => false ];
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_NEVER );
		$refusal = static fn(): ?string => ToolPermissions::tool_refusal( true, ToolPermissions::SEO_META, 'seo' );

		$this->assertSame( ToolRegistry::UNAVAILABLE_WRITE_TOOLS_OFF, $refusal() );

		$this->options['plume_enable_write_tools'] = true;
		$this->assertSame( ToolRegistry::UNAVAILABLE_PERMISSION_NEVER, $refusal() );

		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ALLOW );
		$this->assertSame( ToolRegistry::UNAVAILABLE_MODULE_OFF, $refusal() );

		$this->options['plume_modules'] = [ 'seo' => true ];
		$this->assertNull( $refusal() );
	}
}
