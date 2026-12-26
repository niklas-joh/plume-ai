<?php
/**
 * Tests for the Images prompt, apply and discard routes and the provider error wording.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ImageDrafts;
use Plume\Modules\Images\ImageLook;
use Plume\Modules\Images\ImagesModule;
use Plume\Providers\ProviderException;
use Plume\Tests\Helpers\TestImages;
use Plume\Tests\Helpers\WpdbStubFactory;

/**
 * The Images screen writes prompts from posts, and only a chosen draft reaches the media library.
 */
class ImagesRoutesTest extends TestCase {

	/** @var string Throwaway uploads base directory. */
	private string $uploads = '';

	/** @var array<string, mixed> In-memory transients. */
	private array $transients = [];

	/** @var array<string, mixed> In-memory post meta, keyed "post_id:key". */
	private array $meta = [];

	/** @var string[] Placeholder wp-admin include files created for this test. */
	private array $created = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->uploads = sys_get_temp_dir() . '/plume-routes-test-' . uniqid();
		$uploads       = $this->uploads;
		Functions\when( 'wp_upload_dir' )->alias(
			static fn() => [
				'basedir' => $uploads,
				'baseurl' => 'https://example.test/uploads',
				'error'   => false,
			]
		);
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $d ): bool => is_dir( $d ) || mkdir( $d, 0777, true ) );
		Functions\when( 'wp_generate_password' )->alias( static fn(): string => bin2hex( random_bytes( 16 ) ) );
		Functions\when( 'untrailingslashit' )->alias( static fn( string $v ): string => rtrim( $v, '/' ) );
		Functions\when( 'set_transient' )->alias(
			function ( string $k, $v ): bool {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( string $k ) => $this->transients[ $k ] ?? false );
		Functions\when( 'delete_transient' )->alias(
			function ( string $k ): bool {
				unset( $this->transients[ $k ] );
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key ) => $this->meta[ "{$id}:{$key}" ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, $value ): bool {
				$this->meta[ "{$id}:{$key}" ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ): bool {
				unset( $this->meta[ "{$id}:{$key}" ] );
				return true;
			}
		);
		Functions\when( 'wp_delete_file' )->alias( static fn( string $f ) => is_file( $f ) && unlink( $f ) );
		Functions\when( 'wp_next_scheduled' )->justReturn( 1 );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ): bool => $v instanceof \WP_Error );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'sanitize_file_name' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_title' )->alias(
			static fn( string $v ): string => trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $v ) ), '-' )
		);
		Functions\when( 'get_post' )->alias( static fn( int $id ) => self::post( $id ) );
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->uploads . '/plume-drafts/*' ) as $file ) {
			unlink( (string) $file );
		}
		foreach ( [ $this->uploads . '/plume-drafts', $this->uploads ] as $d ) {
			if ( is_dir( $d ) ) {
				rmdir( $d );
			}
		}
		foreach ( array_reverse( $this->created ) as $path ) {
			is_dir( $path ) ? rmdir( $path ) : unlink( $path );
		}
		putenv( 'CLAUDE_API_KEY' );
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── permissions ──────────────────────────────────────────────────────────

	public function test_permission_needs_upload_files_and_edit_rights_on_a_named_post(): void {
		$caps = [];
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap, ...$args ) use ( &$caps ): bool {
				$caps[] = trim( $cap . ' ' . implode( ' ', $args ) );
				return 'edit_post' !== $cap;
			}
		);

		$this->assertTrue( ImagesModule::check_permission( $this->request( '/images/discard', [] ) ) );
		$this->assertFalse( ImagesModule::check_permission( $this->request( '/images/apply', [ 'post_id' => 12 ] ) ) );
		$this->assertContains( 'edit_post 12', $caps );
	}

	// ── /images/prompt ───────────────────────────────────────────────────────

	public function test_prompt_from_alt_brief_makes_no_ai_call(): void {
		$this->meta[ '12:' . ImagesModule::ALT_BRIEF_META ] = 'A calm lake at dawn';
		Functions\expect( 'wp_remote_post' )->never();

		$response = ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'alt' ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'A calm lake at dawn', $response->data['prompt'] );
		$this->assertSame( 'A calm lake at dawn', $response->data['alt_text'] );
	}

	public function test_prompt_from_alt_without_a_brief_is_404(): void {
		$response = ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'alt' ] ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'no_alt_brief', $response->data['code'] );
	}

	public function test_prompt_from_post_returns_prompt_and_alt_text(): void {
		$sent = $this->stub_claude( json_encode( [ 'prompt' => 'A wooden cabin by a lake at sunrise.', 'alt_text' => 'Cabin by a lake' ] ) );

		$response = ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'post' ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'A wooden cabin by a lake at sunrise.', $response->data['prompt'] );
		$this->assertSame( 'Cabin by a lake', $response->data['alt_text'] );
		$this->assertStringContainsString( 'Lakeside living', (string) json_encode( $sent() ) );
	}

	public function test_prompt_writer_leaves_style_out_only_with_a_look(): void {
		$sent = $this->stub_claude( json_encode( [ 'prompt' => 'A cabin.', 'alt_text' => 'Cabin' ] ), [ 'preset' => 'duotone', 'use_palette' => true ] );
		ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'post' ] ) );
		$this->assertStringContainsString( 'Do not name an art style', (string) json_encode( $sent() ) );

		$sent = $this->stub_claude( json_encode( [ 'prompt' => 'A cabin.', 'alt_text' => 'Cabin' ] ) );
		ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'post' ] ) );
		$this->assertStringNotContainsString( 'Do not name an art style', (string) json_encode( $sent() ) );
	}

	public function test_prompt_asks_for_alt_text_in_the_site_language_and_an_english_prompt(): void {
		$sent = $this->stub_claude( json_encode( [ 'prompt' => 'A cabin.', 'alt_text' => 'Hütte am See' ] ) );
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );

		ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'post' ] ) );

		$ask = (string) json_encode( $sent() );
		$this->assertStringContainsString( 'The alt text is written in German.', $ask );
		$this->assertStringContainsString( 'Keep the prompt itself in English', $ask );
	}

	public function test_prompt_asks_for_alt_text_with_locale_code_for_unmapped_locale(): void {
		$sent = $this->stub_claude( json_encode( [ 'prompt' => 'A cabin.', 'alt_text' => '...' ] ) );
		Functions\when( 'get_locale' )->justReturn( 'ckb' );

		ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'post' ] ) );

		$this->assertStringContainsString(
			'The alt text is written in the language with the locale code ckb.',
			(string) json_encode( $sent() )
		);
	}

	public function test_prompt_from_post_with_unusable_output_is_502(): void {
		$this->stub_claude( 'sorry, no JSON today' );

		$response = ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'post' ] ) );

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'invalid_json', $response->data['code'] );
	}

	public function test_prompt_that_times_out_is_502_request_timeout(): void {
		$this->stub_claude( '' );
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );

		$response = ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'post' ] ) );

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'request_timeout', $response->data['code'] );
	}

	public function test_prompt_without_a_key_for_the_default_provider_is_422(): void {
		// A site with its own Claude key, set to a provider it has no key for.
		$this->stub_claude( '' );
		\Plume\Tiers\WorkerConfig::reset_memo();
		\Plume\Tests\Helpers\WorkerAnswers::unreachable();
		Functions\when( 'get_option' )->alias(
			static fn( string $key, $default = null ) => match ( $key ) {
				'plume_default_provider' => 'openai',
				'plume_provider_settings' => [],
				'plume_site_tier' => 'free',
				default => $default,
			}
		);

		$response = ImagesModule::handle_prompt( $this->request( '/images/prompt', [ 'post_id' => 12, 'source' => 'post' ] ) );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'provider_key_missing', $response->data['code'] );
	}

	// ── /images/apply ────────────────────────────────────────────────────────

	public function test_apply_saves_the_draft_sets_it_featured_and_discards_the_rest(): void {
		$this->stub_admin_includes();
		$chosen = ImageDrafts::create( TestImages::png(), 7, 12, 'a cabin by a lake at sunrise' );
		$other  = ImageDrafts::create( TestImages::png(), 7, 12, 'a cabin by a lake at sunrise' );
		$this->meta[ '12:' . ImagesModule::ALT_BRIEF_META ] = 'Old brief';

		$sideload = [];
		Functions\when( 'wp_tempnam' )->alias( static fn(): string => (string) tempnam( sys_get_temp_dir(), 'plume_test_' ) );
		Functions\when( 'media_handle_sideload' )->alias(
			static function ( array $file, int $post_id, string $title, array $data ) use ( &$sideload ): int {
				$sideload = compact( 'post_id', 'title', 'data' ) + [ 'name' => $file['name'] ];
				return 99;
			}
		);
		Functions\expect( 'set_post_thumbnail' )->once()->with( 12, 99 );
		Functions\when( 'wp_get_attachment_image_src' )->alias( static fn( int $id, string $size ) => [ "https://example.test/{$id}-{$size}.png" ] );

		$response = ImagesModule::handle_apply(
			$this->request(
				'/images/apply',
				[
					'post_id'  => 12,
					'draft_id' => $chosen['draft_id'],
					'alt_text' => 'A wooden cabin beside a calm mountain lake at sunrise, with mist on the water',
					'discard'  => [ $other['draft_id'] ],
				]
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 99, $response->data['attachment_id'] );
		$this->assertSame( 'https://example.test/99-thumbnail.png', $response->data['thumbnail_url'] );
		$this->assertStringStartsWith( 'a-wooden-cabin-beside-a-calm-mountain-lake', $sideload['name'] );
		$this->assertStringEndsWith( '.png', $sideload['name'] );
		$this->assertLessThanOrEqual( 60, mb_strlen( $sideload['title'] ) );
		$this->assertSame( [ 'post_content' => 'a cabin by a lake at sunrise' ], $sideload['data'] );
		$this->assertSame( 'A wooden cabin beside a calm mountain lake at sunrise, with mist on the water', $this->meta['99:_wp_attachment_image_alt'] );
		$this->assertArrayNotHasKey( '12:' . ImagesModule::ALT_BRIEF_META, $this->meta );
		$this->assertSame( [], glob( $this->uploads . '/plume-drafts/*.png' ) );
	}

	public function test_apply_falls_back_to_the_alt_brief(): void {
		$this->stub_admin_includes();
		$draft = ImageDrafts::create( TestImages::png(), 7, 12, 'p' );
		$this->meta[ '12:' . ImagesModule::ALT_BRIEF_META ] = 'Brief alt';
		Functions\when( 'wp_tempnam' )->alias( static fn(): string => (string) tempnam( sys_get_temp_dir(), 'plume_test_' ) );
		Functions\when( 'media_handle_sideload' )->justReturn( 99 );
		Functions\when( 'set_post_thumbnail' )->justReturn( true );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( false );

		$response = ImagesModule::handle_apply( $this->request( '/images/apply', [ 'post_id' => 12, 'draft_id' => $draft['draft_id'] ] ) );

		$this->assertSame( 'Brief alt', $response->data['alt_text'] );
		$this->assertSame( 'Brief alt', $this->meta['99:_wp_attachment_image_alt'] );
	}

	public function test_apply_with_someone_elses_draft_is_404_and_saves_nothing(): void {
		$draft = ImageDrafts::create( TestImages::png(), 8, 12, 'p' );
		Functions\expect( 'media_handle_sideload' )->never();
		Functions\expect( 'set_post_thumbnail' )->never();

		$response = ImagesModule::handle_apply( $this->request( '/images/apply', [ 'post_id' => 12, 'draft_id' => $draft['draft_id'] ] ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'draft_not_found', $response->data['code'] );
	}

	public function test_apply_with_a_draft_made_for_another_post_is_404(): void {
		$draft = ImageDrafts::create( TestImages::png(), 7, 99, 'p' );
		Functions\expect( 'media_handle_sideload' )->never();

		$response = ImagesModule::handle_apply( $this->request( '/images/apply', [ 'post_id' => 12, 'draft_id' => $draft['draft_id'] ] ) );

		$this->assertSame( 404, $response->get_status() );
	}

	public function test_alt_brief_field_is_false_once_the_post_has_an_image(): void {
		$this->meta[ '12:' . ImagesModule::ALT_BRIEF_META ] = 'Brief';
		Functions\when( 'current_user_can' )->justReturn( true );

		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		$this->assertTrue( ImagesModule::get_has_alt_brief( [ 'id' => 12 ] ) );

		Functions\when( 'get_post_thumbnail_id' )->justReturn( 55 );
		$this->assertFalse( ImagesModule::get_has_alt_brief( [ 'id' => 12 ] ) );
	}

	// ── /images/look ─────────────────────────────────────────────────────────

	public function test_look_route_needs_manage_options(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'upload_files' === $cap );

		$this->assertFalse( ImagesModule::check_manage_permission() );

		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertTrue( ImagesModule::check_manage_permission() );
	}

	public function test_look_route_saves_and_returns_the_look(): void {
		$stored = null;
		Functions\when( 'update_option' )->alias(
			static function ( string $key, $value ) use ( &$stored ): bool {
				$stored = [ $key, $value ];
				return true;
			}
		);

		$response = ImagesModule::handle_look(
			$this->request(
				'/images/look',
				[
					'preset'      => 'line-art',
					'use_palette' => false,
				]
			)
		);

		$expected = [
			'preset'      => 'line-art',
			'use_palette' => false,
		];
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, $response->data );
		$this->assertSame( [ 'plume_image_look', $expected ], $stored );
	}

	public function test_look_route_arg_rejects_unknown_presets(): void {
		$routes = [];
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $namespace, string $route, array $args ) use ( &$routes ): void {
				$routes[ $route ] = $args;
			}
		);
		Functions\when( 'register_rest_field' )->justReturn( true );
		Functions\when( 'apply_filters' )->returnArg( 2 );

		ImagesModule::register_routes();

		$route = $routes['/images/look'];
		$this->assertSame( array_merge( [ '' ], ImageLook::slugs() ), $route['args']['preset']['enum'] );
		$this->assertTrue( $route['args']['preset']['required'] );
		$this->assertTrue( $route['args']['use_palette']['required'] );
		$this->assertSame( 'boolean', $route['args']['use_palette']['type'] );
		$this->assertSame( [ ImagesModule::class, 'check_manage_permission' ], $route['permission_callback'] );
	}

	// ── theme crop sizes ─────────────────────────────────────────────────────

	public function test_crop_sizes_pick_post_thumbnail_thumbnail_and_largest(): void {
		Functions\when( 'wp_get_registered_image_subsizes' )->justReturn(
			[
				'thumbnail'      => [ 'width' => 150, 'height' => 150, 'crop' => true ],
				'medium'         => [ 'width' => 300, 'height' => 300, 'crop' => false ],
				'post-thumbnail' => [ 'width' => 1200, 'height' => 675, 'crop' => true ],
				'card'           => [ 'width' => 600, 'height' => 400, 'crop' => true ],
				'hero'           => [ 'width' => 1600, 'height' => 900, 'crop' => [ 'left', 'top' ] ],
				'zero'           => [ 'width' => 0, 'height' => 200, 'crop' => true ],
			]
		);

		$sizes = ImagesModule::theme_registered_crops();

		$this->assertSame( [ 'post-thumbnail', 'thumbnail', 'hero' ], array_column( $sizes, 'name' ) );
		$this->assertSame( [ 1200, 150, 1600 ], array_column( $sizes, 'width' ) );
		$this->assertSame( [ 675, 150, 900 ], array_column( $sizes, 'height' ) );
		$this->assertSame(
			[ [ 'center', 'center' ], [ 'center', 'center' ], [ 'left', 'top' ] ],
			array_column( $sizes, 'position' )
		);
	}

	public function test_crop_positions_outside_the_allowed_words_become_centre(): void {
		Functions\when( 'wp_get_registered_image_subsizes' )->justReturn(
			[ 'wide' => [ 'width' => 800, 'height' => 400, 'crop' => [ 'middle', 'bottom' ] ] ]
		);

		$this->assertSame( [ 'center', 'bottom' ], ImagesModule::theme_registered_crops()[0]['position'] );
	}

	public function test_crop_sizes_are_empty_without_cropped_sizes(): void {
		Functions\when( 'wp_get_registered_image_subsizes' )->justReturn(
			[
				'medium' => [ 'width' => 300, 'height' => 300, 'crop' => false ],
				'large'  => [ 'width' => 1024, 'height' => 1024, 'crop' => false ],
			]
		);

		$this->assertSame( [], ImagesModule::theme_registered_crops() );
	}

	// ── /images/discard ──────────────────────────────────────────────────────

	public function test_discard_deletes_the_users_drafts(): void {
		$a = ImageDrafts::create( TestImages::png(), 7, 12, 'p' );
		$b = ImageDrafts::create( TestImages::png(), 7, 12, 'p' );

		$response = ImagesModule::handle_discard( $this->request( '/images/discard', [ 'draft_ids' => [ $a['draft_id'], $b['draft_id'] ] ] ) );

		$this->assertSame( 2, $response->data['deleted'] );
		$this->assertSame( [], glob( $this->uploads . '/plume-drafts/*.png' ) );
	}

	// ── provider error wording ───────────────────────────────────────────────

	public function test_quota_error_names_the_provider_and_drops_links(): void {
		$e = new ProviderException(
			'Rate limit exceeded for model gemini-nano-banana-2.1 (limit: 0 requests per day on Free Tier). Please upgrade your tier at https://ai.dev/rate-limit.',
			'gemini',
			429
		);

		$message = $this->friendly( $e, 'Gemini' );

		$this->assertStringStartsWith( 'Gemini rejected the request: this API key has reached its usage limit or quota.', $message );
		$this->assertStringContainsString( 'limit: 0 requests per day on Free Tier', $message );
		$this->assertStringNotContainsString( 'ai.dev', $message );
	}

	public function test_auth_error_points_to_settings(): void {
		$message = $this->friendly( new ProviderException( 'Incorrect API key provided: sk-abc', 'openai', 401 ), 'OpenAI' );

		$this->assertSame( 'OpenAI rejected the API key. Check it in Plume AI → Settings.', $message );
	}

	public function test_auth_error_through_wordpress_points_to_connectors(): void {
		$e       = new ProviderException( 'Incorrect API key provided: sk-abc', 'wordpress-ai', 401 );
		$message = ( new \ReflectionMethod( ImagesModule::class, 'friendly_provider_message' ) )->invoke( null, $e, 'OpenAI', true );

		$this->assertSame( 'OpenAI rejected the API key. Check it in WordPress under Settings → Connectors.', $message );
	}

	public function test_other_errors_keep_the_raw_message(): void {
		$this->assertSame( '', $this->friendly( new ProviderException( 'Server exploded', 'openai', 500 ), 'OpenAI' ) );
	}

	// ── helpers ──────────────────────────────────────────────────────────────

	/**
	 * A post stand-in.
	 *
	 * @param int $id Post ID.
	 * @return \WP_Post|null
	 */
	private static function post( int $id ): ?object {
		if ( 12 !== $id ) {
			return null;
		}
		$post               = new \stdClass();
		$post->ID           = 12;
		$post->post_title   = 'Lakeside living';
		$post->post_excerpt = '';
		$post->post_content = 'Why we moved to a cabin by the lake.';
		return $post;
	}

	/**
	 * Build a REST request with params.
	 *
	 * @param string               $route  Route under plume/v1.
	 * @param array<string, mixed> $params Params.
	 * @return \WP_REST_Request
	 */
	private function request( string $route, array $params ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/plume/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	/**
	 * Route the default provider to Claude with its own key, answering with $text.
	 *
	 * @param string                                        $text Model output.
	 * @param array{preset: string, use_palette: bool}|null $look Site Look stored for the test, if any.
	 * @return callable Returns the last request body sent.
	 */
	private function stub_claude( string $text, ?array $look = null ): callable {
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) use ( $look ) {
				return match ( $key ) {
					'plume_image_look' => $look ?? $default,
					'plume_default_provider' => 'claude',
					'plume_provider_settings' => [],
					'plume_site_tier' => 'pro_byok',
					default => $default,
				};
			}
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		$sent = null;
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$sent, $text ) {
				$sent = json_decode( $args['body'], true );
				return [
					'response' => [ 'code' => 200 ],
					'body'     => json_encode(
						[
							'content' => [
								[
									'type' => 'text',
									'text' => $text,
								],
							],
							'model'   => 'claude-sonnet-4-6',
							'usage'   => [
								'input_tokens'  => 10,
								'output_tokens' => 5,
							],
						]
					),
				];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		putenv( 'CLAUDE_API_KEY=sk-ant-test' );
		return static function () use ( &$sent ) {
			return $sent;
		};
	}

	/**
	 * Call the private friendly_provider_message().
	 *
	 * @param \Throwable $e     Error.
	 * @param string     $label Provider label.
	 * @return string
	 */
	private function friendly( \Throwable $e, string $label ): string {
		return ( new \ReflectionMethod( ImagesModule::class, 'friendly_provider_message' ) )->invoke( null, $e, $label );
	}

	/**
	 * Empty placeholders for the wp-admin files promote() requires.
	 */
	private function stub_admin_includes(): void {
		$dir = ABSPATH . 'wp-admin/includes';
		foreach ( [ ABSPATH . 'wp-admin', $dir ] as $d ) {
			if ( ! is_dir( $d ) ) {
				mkdir( $d );
				$this->created[] = $d;
			}
		}
		foreach ( [ 'media', 'file', 'image' ] as $name ) {
			$file = "{$dir}/{$name}.php";
			if ( ! file_exists( $file ) ) {
				file_put_contents( $file, "<?php\n" );
				$this->created[] = $file;
			}
		}
	}
}
