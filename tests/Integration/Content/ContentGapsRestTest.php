<?php
/**
 * Integration tests for GET /plume/v1/content-gaps.
 *
 * @package Plume\Tests\Integration\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Content;

use Plume\Content\ContentGaps;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * End-to-end REST tests for the content gaps route.
 *
 * @since NEXT_VERSION
 */
class ContentGapsRestTest extends IntegrationTestCase {

	private const ROUTE = '/plume/v1/content-gaps';

	/**
	 * Start every test with an empty cache, a reset request guard and no posts or pages.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		ContentGaps::reset_request_state();
		delete_transient( ContentGaps::TRANSIENT );

		global $wpdb;
		// Inside the per-test transaction, so the default install content comes back afterwards.
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type IN ( 'post', 'page' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Subscribers get 403 and logged-out requests 401.
	 *
	 * @return void
	 */
	public function test_permissions(): void {
		wp_set_current_user( self::$subscriber_user_id );
		$this->assertSame( 403, $this->rest_do( 'GET', self::ROUTE )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest_do( 'GET', self::ROUTE )->get_status() );
	}

	/**
	 * Editors get the documented shape with a plain-text title and an edit link.
	 *
	 * @return void
	 */
	public function test_editor_response_shape(): void {
		self::factory()->post->create( [ 'post_date' => '2026-01-01 10:00:00' ] );
		$newest = self::factory()->post->create(
			[
				'post_date'  => '2026-02-01 10:00:00',
				'post_title' => 'Spring <em>garden</em> &amp; update',
			]
		);

		wp_set_current_user( self::$editor_user_id );
		$response = $this->rest_do( 'GET', self::ROUTE );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'scope', 'post_types', 'total', 'gaps', 'computed_at' ], array_keys( $data ) );
		$this->assertSame( 'site', $data['scope'] );
		$this->assertSame( [ 'post', 'page' ], $data['post_types'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( ContentGaps::GAP_TYPES, array_keys( $data['gaps'] ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $data['computed_at'] );

		foreach ( $data['gaps'] as $type => $gap ) {
			$this->assertSame( [ 'count', 'screen', 'first_post' ], array_keys( $gap ), $type );
			$this->assertSame( 2, $gap['count'], $type );
			$this->assertSame( 'featured_image' === $type ? 'images' : 'seo', $gap['screen'], $type );
			$this->assertSame( $newest, $gap['first_post']['id'], $type );
			$this->assertSame( 'post', $gap['first_post']['type'], $type );
			$this->assertSame( 'Spring garden & update', $gap['first_post']['title'], $type );
			$this->assertStringContainsString( 'post.php?post=' . $newest, $gap['first_post']['edit_url'], $type );
		}
	}

	/**
	 * Authors never see another author's post as the first post.
	 *
	 * @return void
	 */
	public function test_author_never_sees_another_authors_post(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$other  = self::factory()->user->create( [ 'role' => 'author' ] );

		$own = self::factory()->post->create(
			[
				'post_author' => $author,
				'post_date'   => '2026-01-01 10:00:00',
			]
		);
		self::factory()->post->create(
			[
				'post_author' => $other,
				'post_date'   => '2026-03-01 10:00:00',
				'post_title'  => 'Not yours',
			]
		);

		wp_set_current_user( $author );
		$data = $this->rest_do( 'GET', self::ROUTE )->get_data();

		$this->assertSame( 'own', $data['scope'] );
		$this->assertSame( 1, $data['total'] );
		foreach ( $data['gaps'] as $type => $gap ) {
			$this->assertSame( $own, $gap['first_post']['id'], $type );
			$this->assertNotSame( 'Not yours', $gap['first_post']['title'], $type );
		}
	}

	/**
	 * Gaps fixed on a disabled module's screen are left out of the response and
	 * the schema; the cached counts and the total are unchanged (#1106).
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_gaps_of_disabled_modules_are_omitted(): void {
		self::factory()->post->create();
		wp_set_current_user( self::$editor_user_id );

		update_option( 'plume_modules', [ 'seo' => false ] );
		$data = $this->rest_do( 'GET', self::ROUTE )->get_data();

		$this->assertSame( [ 'featured_image' ], array_keys( $data['gaps'] ) );
		$this->assertSame( 1, $data['total'] );
		$schema = $this->rest_do( 'OPTIONS', self::ROUTE )->get_data()['schema'];
		$this->assertSame( [ 'featured_image' ], array_keys( $schema['properties']['gaps']['properties'] ) );

		update_option( 'plume_modules', [ 'images' => false ] );
		$data = $this->rest_do( 'GET', self::ROUTE )->get_data();

		$this->assertSame( [ 'seo_fields', 'meta_description', 'seo_title' ], array_keys( $data['gaps'] ) );
	}

	/**
	 * OPTIONS exposes the route-level schema.
	 *
	 * @return void
	 */
	public function test_options_exposes_the_schema(): void {
		wp_set_current_user( self::$editor_user_id );

		$data = $this->rest_do( 'OPTIONS', self::ROUTE )->get_data();

		$this->assertArrayHasKey( 'schema', $data );
		$this->assertSame( 'plume-content-gaps', $data['schema']['title'] );
		foreach ( [ 'scope', 'post_types', 'total', 'gaps', 'computed_at' ] as $property ) {
			$this->assertArrayHasKey( $property, $data['schema']['properties'] );
		}
	}
}
