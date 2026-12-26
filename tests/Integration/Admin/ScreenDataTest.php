<?php
/**
 * The SEO and Images lists ask only for content the person can edit.
 *
 * @package Plume\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Admin;

use Plume\Admin\ScreenData;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * WordPress answers a list of a type the person cannot edit with an error, which
 * used to empty both screens for Authors and Contributors.
 */
class ScreenDataTest extends IntegrationTestCase {

	/**
	 * @return array<string, array{0: string, 1: string[]}>
	 */
	public static function roles(): array {
		return [
			'administrator' => [ 'administrator', [ 'posts', 'pages' ] ],
			'editor'        => [ 'editor', [ 'posts', 'pages' ] ],
			'author'        => [ 'author', [ 'posts' ] ],
			'contributor'   => [ 'contributor', [ 'posts' ] ],
			'subscriber'    => [ 'subscriber', [] ],
		];
	}

	/**
	 * @dataProvider roles
	 * @param string   $role     Role of the current user.
	 * @param string[] $expected REST bases the screens ask for.
	 */
	public function test_list_types_follow_what_the_role_can_edit( string $role, array $expected ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$this->assertSame( $expected, ScreenData::for_lists()['listTypes'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function writers(): array {
		return [
			'author'      => [ 'author' ],
			'contributor' => [ 'contributor' ],
		];
	}

	/**
	 * @dataProvider writers
	 * @param string $role Role of the current user.
	 */
	public function test_every_list_the_screens_ask_for_answers_with_their_own_posts( string $role ): void {
		$user = self::factory()->user->create( [ 'role' => $role ] );
		$own  = self::factory()->post->create(
			[
				'post_author' => $user,
				'post_status' => 'draft',
			]
		);
		self::factory()->post->create( [ 'post_author' => self::$editor_user_id ] );
		self::factory()->post->create(
			[
				'post_author' => self::$editor_user_id,
				'post_type'   => 'page',
			]
		);
		wp_set_current_user( $user );

		$found = [];
		foreach ( ScreenData::for_lists()['listTypes'] as $base ) {
			$request = new \WP_REST_Request( 'GET', '/wp/v2/' . $base );
			$request->set_query_params(
				[
					'context' => 'edit',
					'status'  => 'publish,draft,pending,future,private',
				]
			);
			$response = rest_get_server()->dispatch( $request );

			$this->assertSame( 200, $response->get_status(), $base );
			$found = array_merge( $found, wp_list_pluck( $response->get_data(), 'id' ) );
		}

		$this->assertSame( [ $own ], $found );
	}

	public function test_write_a_post_opens_the_chat_starter_for_someone_who_may_draft(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );

		$this->assertStringContainsString( 'page=plume&plume_starter=write_post', ScreenData::for_lists()['writeUrl'] );
	}

	public function test_write_a_post_falls_back_to_a_blank_post(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertSame( admin_url( 'post-new.php' ), ScreenData::for_lists()['writeUrl'] );
	}
}
