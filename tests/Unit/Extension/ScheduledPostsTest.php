<?php
/**
 * Unit tests for scheduling a new post for an add-on.
 *
 * @package Plume\Tests\Unit\Extension
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Extension;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Extension\ScheduledPosts;
use Plume\Tools\ToolGate;
use Plume\Tools\ToolPermissions;

/**
 * Covers who and what Plume\Extension\ScheduledPosts refuses, on a check and again when creating.
 * The tool gate has its own tests, so here it lets the arguments through.
 */
class ScheduledPostsTest extends TestCase {

	private const POST = [
		'title'   => 'A title',
		'content' => 'Some content.',
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => $value );
		Functions\when( 'get_post_type_object' )->justReturn(
			(object) [
				'cap' => (object) [
					'create_posts'  => 'edit_posts',
					'publish_posts' => 'publish_posts',
				],
			]
		);
		Functions\expect( 'wp_insert_post' )->never();
		\Patchwork\redefine( ToolGate::class . '::check', fn( string $tool, array $args ) => [ 'args' => $args ] );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_a_post_that_may_not_be_scheduled_is_refused_on_check_create_and_create_draft( bool $may_publish, bool $publishing_off, string $post_type, string $code ): void {
		Functions\when( 'user_can' )->alias( static fn( int $user, string $cap ) => 'publish_posts' !== $cap || $may_publish );
		Functions\when( 'get_option' )->alias( static fn( string $name, $default_value = false ) => $default_value );
		\Patchwork\redefine( ToolPermissions::class . '::publishing_is_off', static fn() => $publishing_off );
		$post = self::POST + [ 'post_type' => $post_type ];

		$this->assertSame( $code, ScheduledPosts::check( $post, '2099-01-01T09:00', 5 )['code'] );
		$this->assertSame( $code, ScheduledPosts::create( $post, '2099-01-01T09:00', 5 )['code'] );
		$this->assertSame( $code, ScheduledPosts::create_draft( $post, '2099-01-01T09:00', 5 )['code'] );
	}

	/**
	 * Who or what is refused.
	 *
	 * @return array<string,array{bool,bool,string,string}>
	 */
	public static function refusals(): array {
		return [
			'an editor without publish rights' => [ false, false, 'post', 'forbidden_publish' ],
			'publishing switched off'          => [ true, true, 'post', 'publishing_off' ],
			'a post type that is not ticked'   => [ true, false, 'product', 'post_type_not_allowed' ],
		];
	}
}
