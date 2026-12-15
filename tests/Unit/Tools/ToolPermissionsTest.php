<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\ToolPermissions;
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
		$plan = [ 'plan_type' => 'seo', 'post_status' => 'publish' ];

		$this->assertSame( [ 'seo_meta' ], ToolPermissions::actions_for_plan( $plan ) );
		$this->assertSame( [ 'seo_meta' ], ToolPermissions::actions_for_plan( $plan, true ), 'A live post is not publishing when only its SEO details change.' );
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

		$this->assertSame( 'allow', ToolPermissions::mode_for_change( ToolPermissions::CREATE_POST, 'draft' ) );
		$this->assertSame( 'ask', ToolPermissions::mode_for_change( ToolPermissions::CREATE_POST, 'publish' ) );
		$this->assertSame( 'ask', ToolPermissions::mode_for_change( ToolPermissions::CREATE_POST, 'future' ) );

		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ALLOW );
		$this->assertSame( 'allow', ToolPermissions::mode_for_change( ToolPermissions::CREATE_POST, 'publish' ) );
	}

	public function test_the_strictest_mode_wins(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->assertSame( 'allow', ToolPermissions::mode_for_change( ToolPermissions::UPDATE_POST, '' ) );
		$this->assertSame( 'never', ToolPermissions::mode_for_change( ToolPermissions::UPDATE_POST, 'publish' ) );
	}

	public function test_always_allow_on_a_publish_plan_covers_publishing_too(): void {
		$this->assertSame( [ 'create_post' ], ToolPermissions::actions_for_plan( [ 'plan_type' => 'create', 'post_status' => 'draft' ] ) );
		$this->assertSame( [ 'update_post', 'publish_post' ], ToolPermissions::actions_for_plan( [ 'plan_type' => 'update', 'post_status' => 'publish' ] ) );
	}

	public function test_changing_a_post_that_is_already_live_counts_as_publishing(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );

		$this->assertSame( 'allow', ToolPermissions::mode_for_change( ToolPermissions::UPDATE_POST, '', false ) );
		$this->assertSame( 'ask', ToolPermissions::mode_for_change( ToolPermissions::UPDATE_POST, '', true ) );
		$this->assertSame( [ 'update_post', 'publish_post' ], ToolPermissions::actions_for_plan( [ 'plan_type' => 'update', 'post_status' => '' ], true ) );
	}

	public function test_publishing_is_off_only_for_a_public_status_when_publish_is_never(): void {
		$this->assertFalse( ToolPermissions::publishing_is_off( 'publish' ) );

		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->assertTrue( ToolPermissions::publishing_is_off( 'publish' ) );
		$this->assertTrue( ToolPermissions::publishing_is_off( 'future' ) );
		$this->assertFalse( ToolPermissions::publishing_is_off( 'draft' ) );
	}
}
