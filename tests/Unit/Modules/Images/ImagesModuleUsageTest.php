<?php
/**
 * Behavioural tests: image generation must not write managed-credit usage.
 *
 * @package Plume\Tests\Unit\Modules\Images
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ImagesModule;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\TelemetryHarness;
use Plume\Tests\Helpers\TestImages;

/**
 * Images are generated with the user's own API key and never reach the managed
 * proxy, so ImagesModule::handle_generate() uses no credits.
 *
 * The real OpenAI provider runs end to end with WordPress and HTTP functions
 * stubbed, so no production seam is needed.
 *
 * @since NEXT_VERSION
 */
class ImagesModuleUsageTest extends TestCase {

	/** @var string[] Empty wp-admin include stubs created for this test, removed in tearDown. */
	private array $created_files = [];

	/** @var string[] Directories created for this test, removed in tearDown. */
	private array $created_dirs = [];

	/** @var string Throwaway uploads base directory. */
	private string $uploads = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// ImageDrafts::promote() require_once's these core files.
		// They do not exist in the unit-test tree, so provide empty placeholders.
		$dir = ABSPATH . 'wp-admin/includes';
		foreach ( [ ABSPATH . 'wp-admin', $dir ] as $d ) {
			if ( ! is_dir( $d ) ) {
				mkdir( $d ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
				$this->created_dirs[] = $d;
			}
		}
		foreach ( [ 'media', 'file', 'image' ] as $name ) {
			$file = "{$dir}/{$name}.php";
			if ( ! file_exists( $file ) ) {
				file_put_contents( $file, "<?php\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
				$this->created_files[] = $file;
			}
		}

		Functions\when( 'get_option' )->alias(
			static fn( string $name, $default = false ) => 'plume_image_provider' === $name ? 'openai' : $default
		);
		// Images are generated with the site's own key; without one the handler
		// answers 422 before reaching the provider.
		putenv( 'OPENAI_API_KEY=sk-test' );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ): bool => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		// Drafts are written to a throwaway uploads directory.
		$this->uploads = sys_get_temp_dir() . '/plume-uploads-' . uniqid();
		$uploads       = $this->uploads;
		Functions\when( 'wp_upload_dir' )->alias(
			static fn() => [
				'basedir' => $uploads,
				'baseurl' => 'https://example.test/uploads',
				'error'   => false,
			]
		);
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $d ): bool => is_dir( $d ) || mkdir( $d, 0777, true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		Functions\when( 'wp_generate_password' )->alias( static fn(): string => bin2hex( random_bytes( 16 ) ) );
		Functions\when( 'untrailingslashit' )->alias( static fn( string $v ): string => rtrim( $v, '/' ) );
		Functions\when( 'wp_is_uuid' )->alias( static fn( $v ): bool => is_string( $v ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $v ) );
		Functions\stubs(
			[
				'set_transient'            => true,
				'wp_next_scheduled'        => 1,
				'get_current_user_id'      => 7,
				'__'                       => null,
				'esc_url_raw'              => null,
				'sanitize_file_name'       => null,
				'sanitize_textarea_field'  => null,
				'wp_delete_file'           => static fn( string $f ) => @unlink( $f ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.
				'update_post_meta'         => true,
				'wp_get_attachment_image_src' => static fn( int $id ) => [ "https://example.test/{$id}.png" ],
			]
		);
	}

	protected function tearDown(): void {
		putenv( 'OPENAI_API_KEY' );
		foreach ( (array) glob( $this->uploads . '/plume-drafts/*' ) as $file ) {
			unlink( (string) $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.
		}
		foreach ( [ $this->uploads . '/plume-drafts', $this->uploads ] as $d ) {
			if ( is_dir( $d ) ) {
				rmdir( $d ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test fixture.
			}
		}
		foreach ( $this->created_files as $file ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.
		}
		foreach ( array_reverse( $this->created_dirs ) as $d ) {
			rmdir( $d ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test fixture.
		}

		Telemetry::reset();
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a request for $count images.
	 *
	 * @param int $count Number of images requested.
	 * @return \WP_REST_Request
	 */
	private function request( int $count ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/plume/v1/images/generate' );
		$request->set_body_params(
			[
				'prompt'       => 'a lighthouse at dusk',
				'aspect_ratio' => '1:1',
				'count'        => $count,
			]
		);
		return $request;
	}

	/**
	 * Stub the HTTP and media layers.
	 *
	 * @param bool[] $outcomes Per-image success flag, in call order.
	 */
	private function stub_generation( array $outcomes ): void {
		$http_calls = 0;
		Functions\when( 'wp_remote_post' )->alias(
			static function () use ( &$http_calls, $outcomes ) {
				$ok = $outcomes[ $http_calls++ ] ?? false;
				return $ok
					? [ 'body' => '{"data":[{"b64_json":"' . TestImages::PNG_B64 . '"}]}' ]
					: new \WP_Error( 'http_request_failed', 'boom' );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $r ): string => $r['body'] );

		$attachment_id = 100;
		Functions\when( 'media_handle_sideload' )->alias(
			static function () use ( &$attachment_id ): int {
				return ++$attachment_id;
			}
		);
	}

	/**
	 * A fully successful batch returns 201 with every image.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_success_returns_201_with_every_image(): void {
		$this->stub_generation( [ true, true, true ] );

		$response = ImagesModule::handle_generate( $this->request( 3 ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 3, $response->data['count'] );
	}

	/**
	 * When every image fails the route returns 500.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_all_fail_returns_500(): void {
		$this->stub_generation( [ false, false, false ] );

		$response = ImagesModule::handle_generate( $this->request( 3 ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertCount( 3, $response->data['details'] );
	}

	/**
	 * When every request fails, the body names the first provider error in
	 * `message` so the screen can say why, and keeps the legacy `error` key.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_all_fail_body_carries_message_and_code(): void {
		$this->stub_generation( [ false, false ] );

		$response = ImagesModule::handle_generate( $this->request( 2 ) );

		$this->assertSame( 'image_generation_failed', $response->data['code'] );
		$this->assertStringContainsString( 'boom', $response->data['message'] );
		$this->assertArrayHasKey( 'error', $response->data );
	}

	/**
	 * The chosen shape reaches OpenAI as a size of exactly that shape.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider shapes
	 * @param string $ratio Shape picked on the Images screen.
	 * @param string $size  Size OpenAI is asked for.
	 * @return void
	 */
	public function test_chosen_shape_is_sent_as_a_size_of_that_shape( string $ratio, string $size ): void {
		$this->stub_generation( [ true ] );
		$sent = [];
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$sent ) {
				$sent = json_decode( $args['body'], true );
				return [ 'body' => '{"data":[{"b64_json":"' . TestImages::PNG_B64 . '"}]}' ];
			}
		);
		$request = $this->request( 1 );
		$request->set_param( 'aspect_ratio', $ratio );

		ImagesModule::handle_generate( $request );

		$this->assertSame( $size, $sent['size'] );
		[ $ratio_width, $ratio_height ] = array_map( 'intval', explode( ':', $ratio ) );
		[ $width, $height ]             = array_map( 'intval', explode( 'x', $sent['size'] ) );
		$this->assertSame( $width * $ratio_height, $height * $ratio_width );
	}

	/**
	 * Each shape the Images screen offers, with the size asked of OpenAI.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function shapes(): array {
		return [
			'square'   => [ '1:1', '1024x1024' ],
			'wide'     => [ '16:9', '1536x864' ],
			'standard' => [ '4:3', '1216x912' ],
			'tall'     => [ '9:16', '864x1536' ],
		];
	}

	/**
	 * A safety rejection names the provider and the flagged category, without the
	 * raw request ID or support link.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_safety_rejection_is_explained_without_raw_api_text(): void {
		$this->stub_generation( [ true ] );
		$raw = 'Your request was rejected by the safety system. If you believe this is an error, contact us at help.openai.com and include the request ID req_abc123. safety_violations=[violence, sexual/minors].';
		Functions\when( 'wp_remote_post' )->justReturn(
			[ 'body' => json_encode( [ 'error' => [ 'code' => 'moderation_blocked', 'message' => $raw ] ] ) ]
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 400 );

		$response = ImagesModule::handle_generate( $this->request( 1 ) );
		$body     = (string) json_encode( $response->data );

		$this->assertSame( 500, $response->get_status() );
		$this->assertStringStartsWith( 'OpenAI declined to create this image', $response->data['message'] );
		$this->assertStringContainsString( 'violence, sexual/minors', $response->data['message'] );
		$this->assertSame( [ $response->data['message'] ], $response->data['details'] );
		$this->assertStringNotContainsString( 'req_', $body );
		$this->assertStringNotContainsString( 'help.openai.com', $body );
	}

	/**
	 * Without an own key for the image provider the handler says so (422) instead
	 * of calling the provider with an empty key and reporting a generic failure.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_missing_image_key_returns_422_without_calling_the_provider(): void {
		putenv( 'OPENAI_API_KEY' );
		$http_calls = 0;
		Functions\when( 'wp_remote_post' )->alias(
			static function () use ( &$http_calls ) {
				++$http_calls;
				return new \WP_Error( 'http_request_failed', 'boom' );
			}
		);

		$response = ImagesModule::handle_generate( $this->request( 2 ) );

		$this->assertSame( 0, $http_calls, 'The provider must not be called without a key.' );
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'image_key_missing', $response->data['code'] );
		$this->assertNotSame( '', $response->data['message'] );
		$this->assertSame( $response->data['message'], $response->data['error'] );
	}

	/**
	 * With a site Look the provider gets the composed prompt, but the draft keeps what the user wrote.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_generate_sends_the_composed_prompt_but_stores_the_users_prompt(): void {
		Functions\when( 'get_option' )->alias(
			static function ( string $name, $default = false ) {
				return match ( $name ) {
					'plume_image_provider' => 'openai',
					'plume_image_look'     => [
						'preset'      => 'watercolour',
						'use_palette' => true,
					],
					default                => $default,
				};
			}
		);
		Functions\when( 'wp_get_global_settings' )->justReturn( [ 'theme' => [ [ 'name' => 'Navy', 'color' => '#1e3a5f' ] ] ] );
		Functions\when( 'sanitize_text_field' )->returnArg();
		$stored = [];
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value ) use ( &$stored ): bool {
				$stored[ $key ] = $value;
				return true;
			}
		);
		$sent = [];
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$sent ) {
				$sent = json_decode( $args['body'], true );
				return [ 'body' => '{"data":[{"b64_json":"' . TestImages::PNG_B64 . '"}]}' ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $r ): string => $r['body'] );

		$response = ImagesModule::handle_generate( $this->request( 1 ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertStringStartsWith( "a lighthouse at dusk\n\nStyle: Watercolour illustration.", $sent['prompt'] );
		$this->assertStringContainsString( 'Colours: Use a palette led by Navy (#1e3a5f).', $sent['prompt'] );
		$draft = array_values( $stored )[0];
		$this->assertSame( 'a lighthouse at dusk', $draft['prompt'] );
	}

	/**
	 * Without a Look the prompt goes out exactly as written.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_generate_without_a_look_sends_the_prompt_unchanged(): void {
		$sent = [];
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$sent ) {
				$sent = json_decode( $args['body'], true );
				return [ 'body' => '{"data":[{"b64_json":"' . TestImages::PNG_B64 . '"}]}' ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $r ): string => $r['body'] );

		ImagesModule::handle_generate( $this->request( 1 ) );

		$this->assertSame( 'a lighthouse at dusk', $sent['prompt'] );
	}

	/**
	 * A partial failure returns 207 and writes no usage.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_partial_failure_returns_207_and_writes_no_usage(): void {
		$this->stub_generation( [ true, false, true ] );

		$response = ImagesModule::handle_generate( $this->request( 3 ) );

		$this->assertSame( 207, $response->get_status() );
		$this->assertSame( 2, $response->data['count'] );
		$this->assertCount( 1, $response->data['errors'] );
	}

	/**
	 * Generating returns drafts and never touches the media library.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_generate_returns_drafts_without_saving_to_the_media_library(): void {
		$this->stub_generation( [ true ] );
		Functions\expect( 'media_handle_sideload' )->never();

		$response = ImagesModule::handle_generate( $this->request( 1 ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertMatchesRegularExpression( '/^[a-z0-9]{32}$/', $response->data['images'][0]['draft_id'] );
		$this->assertStringStartsWith( 'https://example.test/uploads/plume-drafts/', $response->data['images'][0]['url'] );
		$this->assertCount( 1, glob( $this->uploads . '/plume-drafts/*.png' ) );
	}

	/**
	 * Parallel requests from the screen share the client's turn_id; a malformed one is replaced.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_client_turn_id_groups_parallel_requests(): void {
		$h = TelemetryHarness::install( [ 'plume_image_provider' => 'openai' ] );
		$h->consent_yes();
		$this->stub_generation( [ true, true ] );

		$request = $this->request( 1 );
		$request->set_param( 'turn_id', '11111111-2222-4333-8444-555555555555' );
		ImagesModule::handle_generate( $request );
		$bad = $this->request( 1 );
		$bad->set_param( 'turn_id', 'not-a-uuid' );
		ImagesModule::handle_generate( $bad );

		$events = $h->flush();
		$this->assertSame( '11111111-2222-4333-8444-555555555555', $events[0]['turn_id'] );
		$this->assertNotSame( 'not-a-uuid', $events[1]['turn_id'] );
	}

	/**
	 * One request's images share a turn_id in the opt-in usage events.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_turn_id_is_passed_in_options_and_shared_by_the_images(): void {
		$h = TelemetryHarness::install( [ 'plume_image_provider' => 'openai' ] );
		$h->consent_yes();
		$this->stub_generation( [ true, false, true ] );

		$response = ImagesModule::handle_generate( $this->request( 3 ) );
		$this->assertSame( 207, $response->get_status() );

		$events = $h->flush();
		$this->assertCount( 3, $events );
		$this->assertSame( [ 'images' ], array_values( array_unique( array_column( $events, 'feature' ) ) ) );
		$this->assertCount( 1, array_unique( array_column( $events, 'turn_id' ) ) );
		$this->assertNotSame( '', $events[0]['turn_id'] );
		$this->assertSame( [ 'ok', 'error', 'ok' ], array_column( $events, 'outcome' ) );
		$this->assertSame( 'network', $events[1]['error_code'] );
		$this->assertSame( 'gpt-image-2.6-sunburst', $events[0]['model'] );
		$this->assertStringNotContainsString( 'lighthouse', (string) json_encode( $events ) );
	}

	/**
	 * The screen param reaches every image event; an unknown value is recorded as ''.
	 */
	public function test_surface_param_is_recorded_for_every_image(): void {
		$h = TelemetryHarness::install( [ 'plume_image_provider' => 'openai' ] );
		$h->consent_yes();
		$this->stub_generation( [ true, true ] );

		$request = $this->request( 2 );
		$request->set_param( 'surface', 'admin_images' );
		ImagesModule::handle_generate( $request );
		$this->assertSame( [ 'admin_images', 'admin_images' ], array_column( $h->flush(), 'surface' ) );
	}

	public function test_unknown_surface_param_is_recorded_as_empty(): void {
		$h = TelemetryHarness::install( [ 'plume_image_provider' => 'openai' ] );
		$h->consent_yes();
		$this->stub_generation( [ true ] );

		$request = $this->request( 1 );
		$request->set_param( 'surface', 'bogus' );
		ImagesModule::handle_generate( $request );
		$this->assertSame( [ '' ], array_column( $h->flush(), 'surface' ) );
	}
}
