<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Content\ContentGaps;
use Plume\Content\ContentGapsRestController;
use PHPUnit\Framework\TestCase;

class ContentGapsRestControllerTest extends TestCase {

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// These tests are about a site running Yoast SEO and Rank Math.
		\Patchwork\redefine( 'Plume\Content\SeoPlugins::active', static fn() => [ 'yoast', 'rank-math' ] );
		ContentGaps::reset_request_state();
		Functions\when( '__' )->returnArg();
		$this->stub_modules( [] );

		global $wpdb;
		$this->previous_wpdb = $wpdb;
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Serve a cached entry so handle() reads it without a query.
	 *
	 * @param array<string, array{count: int, first_post_id: int|null}> $gaps Gap overrides.
	 */
	private function serve_cached( array $gaps, int $computed_at ): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_post_type_object' )->alias(
			static function ( string $type ) {
				$plural = 'page' === $type ? 'pages' : 'posts';
				return (object) [
					'cap' => (object) [
						'edit_posts'           => "edit_{$plural}",
						'edit_others_posts'    => "edit_others_{$plural}",
						'edit_published_posts' => "edit_published_{$plural}",
						'edit_private_posts'   => "edit_private_{$plural}",
					],
				];
			}
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		$entry = [
			'scope'       => 'site',
			'post_types'  => [ 'post', 'page' ],
			'total'       => 40,
			'gaps'        => array_merge( ContentGaps::parse_row( null )['gaps'], $gaps ),
			'computed_at' => $computed_at,
		];
		$key   = md5( (string) json_encode( [ ContentGaps::build_scope( 1 ), [ '_yoast_wpseo_title', 'rank_math_title' ] ] ) );
		Functions\when( 'get_transient' )->justReturn( [ $key => $entry ] );
	}

	/**
	 * Stub the plume_modules option.
	 *
	 * @param array<string, bool> $modules Stored module state.
	 */
	private function stub_modules( array $modules ): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'plume_modules' === $key ? $modules : $default
		);
	}

	private function stub_posts( array $titles ): void {
		Functions\when( 'get_post' )->alias(
			static function ( $id ) use ( $titles ) {
				if ( ! isset( $titles[ $id ] ) ) {
					return null;
				}
				$post             = new \WP_Post();
				$post->ID         = (int) $id;
				$post->post_type  = 812 === $id ? 'post' : 'page';
				$post->post_title = $titles[ $id ];
				return $post;
			}
		);
		Functions\when( 'get_the_title' )->alias( fn( $post ) => $post->post_title );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $text ) => strip_tags( (string) $text ) );
	}

	private function handle(): array {
		$response = ContentGapsRestController::handle( new \WP_REST_Request( 'GET', '/plume/v1/content-gaps' ) );
		$this->assertSame( 200, $response->get_status() );
		return $response->data;
	}

	public function test_permission_denied_without_edit_posts(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 401 );

		$error = ContentGapsRestController::check_permission();

		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'rest_forbidden', $error->get_error_code() );
		$this->assertSame( [ 'status' => 401 ], $error->get_error_data() );
	}

	public function test_permission_granted_with_edit_posts(): void {
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => 'edit_posts' === $cap );

		$this->assertTrue( ContentGapsRestController::check_permission() );
	}

	public function test_handle_shapes_every_gap(): void {
		// Relative to now: a fixed timestamp would expire and turn this hit into a query.
		$computed_at = time() - 10;
		$this->serve_cached(
			[
				'seo_fields'       => [ 'count' => 5, 'first_post_id' => 812 ],
				'meta_description' => [ 'count' => 3, 'first_post_id' => 812 ],
				'seo_title'        => [ 'count' => 2, 'first_post_id' => 790 ],
			],
			$computed_at
		);
		$this->stub_posts( [ 812 => 'Spring <em>garden</em> &amp; update', 790 => 'About' ] );
		Functions\when( 'get_edit_post_link' )->alias( fn( $id ) => "http://example.test/wp-admin/post.php?post={$id}&action=edit" );
		Functions\expect( '_prime_post_caches' )->once()->with( [ 812, 790 ], false, false );

		$data = $this->handle();

		$this->assertSame( 'site', $data['scope'] );
		$this->assertSame( [ 'post', 'page' ], $data['post_types'] );
		$this->assertSame( 40, $data['total'] );
		$this->assertSame( ContentGaps::GAP_TYPES, array_keys( $data['gaps'] ) );
		$this->assertSame( gmdate( 'c', $computed_at ), $data['computed_at'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $data['computed_at'] );

		$this->assertSame( 'seo', $data['gaps']['seo_fields']['screen'] );
		$this->assertSame( 'seo', $data['gaps']['meta_description']['screen'] );
		$this->assertSame( 'seo', $data['gaps']['seo_title']['screen'] );
		$this->assertSame( 'images', $data['gaps']['featured_image']['screen'] );

		$this->assertSame(
			[
				'id'       => 812,
				'type'     => 'post',
				'title'    => 'Spring garden & update',
				'edit_url' => 'http://example.test/wp-admin/post.php?post=812&action=edit',
			],
			$data['gaps']['seo_fields']['first_post']
		);
		$this->assertSame( 790, $data['gaps']['seo_title']['first_post']['id'] );
		$this->assertSame( 0, $data['gaps']['featured_image']['count'] );
		$this->assertNull( $data['gaps']['featured_image']['first_post'] );
	}

	public function test_first_post_is_null_when_the_user_cannot_edit_it(): void {
		$this->serve_cached( [ 'seo_title' => [ 'count' => 1, 'first_post_id' => 790 ] ], time() );
		$this->stub_posts( [ 790 => 'About' ] );
		Functions\when( 'get_edit_post_link' )->justReturn( null );
		Functions\when( '_prime_post_caches' )->justReturn( null );

		$data = $this->handle();

		$this->assertSame( 1, $data['gaps']['seo_title']['count'] );
		$this->assertNull( $data['gaps']['seo_title']['first_post'] );
	}

	public function test_first_post_is_null_when_the_post_was_deleted(): void {
		$this->serve_cached( [ 'seo_title' => [ 'count' => 1, 'first_post_id' => 790 ] ], time() );
		$this->stub_posts( [] );
		Functions\when( '_prime_post_caches' )->justReturn( null );

		$data = $this->handle();

		$this->assertSame( 1, $data['gaps']['seo_title']['count'] );
		$this->assertNull( $data['gaps']['seo_title']['first_post'] );
	}

	public function test_no_priming_when_every_count_is_zero(): void {
		$this->serve_cached( [], time() );
		Functions\expect( '_prime_post_caches' )->never();

		$data = $this->handle();

		foreach ( $data['gaps'] as $gap ) {
			$this->assertSame( 0, $gap['count'] );
			$this->assertNull( $gap['first_post'] );
		}
	}

	public function test_schema_properties_match_the_response_keys(): void {
		$this->serve_cached( [ 'seo_title' => [ 'count' => 1, 'first_post_id' => 790 ] ], time() );
		$this->stub_posts( [ 790 => 'About' ] );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.test/wp-admin/post.php?post=790&action=edit' );
		Functions\when( '_prime_post_caches' )->justReturn( null );

		$data   = $this->handle();
		$schema = ContentGapsRestController::get_schema();

		$this->assertSame( 'plume-content-gaps', $schema['title'] );
		$this->assertSame( 'object', $schema['type'] );
		$this->assertEqualsCanonicalizing( array_keys( $data ), array_keys( $schema['properties'] ) );
		$this->assertEqualsCanonicalizing( array_keys( $data['gaps'] ), array_keys( $schema['properties']['gaps']['properties'] ) );
		foreach ( $data['gaps'] as $type => $gap ) {
			$gap_schema = $schema['properties']['gaps']['properties'][ $type ];
			$this->assertEqualsCanonicalizing( array_keys( $gap ), array_keys( $gap_schema['properties'] ) );
		}
		$this->assertEqualsCanonicalizing(
			array_keys( $data['gaps']['seo_title']['first_post'] ),
			array_keys( $schema['properties']['gaps']['properties']['seo_title']['properties']['first_post']['properties'] )
		);
	}

	public function test_route_schema_is_a_sibling_of_the_endpoint(): void {
		Functions\expect( 'register_rest_route' )
			->once()
			->with(
				'plume/v1',
				'/content-gaps',
				\Mockery::on(
					static function ( $args ): bool {
						return isset( $args[0], $args['schema'] )
							&& [ ContentGapsRestController::class, 'get_schema' ] === $args['schema']
							&& ! isset( $args[0]['schema'] )
							&& 'GET' === $args[0]['methods']
							&& [ ContentGapsRestController::class, 'handle' ] === $args[0]['callback']
							&& [ ContentGapsRestController::class, 'check_permission' ] === $args[0]['permission_callback'];
					}
				)
			);

		ContentGapsRestController::register_routes();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Gaps fixed on a disabled module's screen are left out, so the dashboard
	 * never links to a screen that is not registered (#1106).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_seo_gaps_are_omitted_when_the_seo_module_is_disabled(): void {
		$this->serve_cached(
			[
				'seo_title'      => [ 'count' => 2, 'first_post_id' => 790 ],
				'featured_image' => [ 'count' => 1, 'first_post_id' => 812 ],
			],
			time()
		);
		$this->stub_modules( [ 'seo' => false ] );
		$this->stub_posts( [ 812 => 'Spring', 790 => 'About' ] );
		Functions\when( 'get_edit_post_link' )->alias( fn( $id ) => "http://example.test/wp-admin/post.php?post={$id}&action=edit" );
		// Only the post linked from a returned gap is primed.
		Functions\expect( '_prime_post_caches' )->once()->with( [ 812 ], false, false );

		$data = $this->handle();

		$this->assertSame( [ 'featured_image' ], array_keys( $data['gaps'] ) );
		$this->assertSame( 812, $data['gaps']['featured_image']['first_post']['id'] );
		$this->assertSame( 40, $data['total'] );
		$this->assertSame( [ 'featured_image' ], array_keys( ContentGapsRestController::get_schema()['properties']['gaps']['properties'] ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_featured_image_gap_is_omitted_when_the_images_module_is_disabled(): void {
		$this->serve_cached( [], time() );
		$this->stub_modules( [ 'images' => false ] );

		$data = $this->handle();

		$this->assertSame( [ 'seo_fields', 'meta_description', 'seo_title' ], array_keys( $data['gaps'] ) );
		$this->assertEqualsCanonicalizing(
			array_keys( $data['gaps'] ),
			array_keys( ContentGapsRestController::get_schema()['properties']['gaps']['properties'] )
		);
	}

	/**
	 * With both modules off there is nothing to fix: an empty gaps object.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_gaps_are_empty_when_seo_and_images_are_disabled(): void {
		$this->serve_cached( [ 'seo_title' => [ 'count' => 2, 'first_post_id' => 790 ] ], time() );
		$this->stub_modules( [ 'seo' => false, 'images' => false ] );
		Functions\expect( '_prime_post_caches' )->never();

		$data = $this->handle();

		$this->assertEquals( new \stdClass(), $data['gaps'] );
		$this->assertSame( '{}', wp_json_encode( $data['gaps'] ) );
		$this->assertSame( 40, $data['total'] );
	}
}
