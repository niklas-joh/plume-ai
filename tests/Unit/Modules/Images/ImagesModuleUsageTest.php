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

/**
 * Images are generated with the user's own API key and never reach the managed
 * proxy, so ImagesModule::handle_generate() must never write to the credit meter
 * (UsageTracker::log_usage writes via $wpdb->query and add_user_meta).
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

	/** @var mixed Original $wpdb global, restored in tearDown. */
	private mixed $original_wpdb = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;

		// AbstractProvider::save_base64_image_to_media_library() require_once's these core files.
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

		// Any write to the credit meter would go through one of these two calls.
		$wpdb = Mockery::mock( 'stdClass' );
		$wpdb->shouldNotReceive( 'query' );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\expect( 'add_user_meta' )->never();

		Functions\when( 'get_option' )->alias(
			static fn( string $name, $default = false ) => 'plume_image_provider' === $name ? 'openai' : $default
		);
		// Images are generated with the site's own key; without one the handler
		// answers 422 before reaching the provider.
		putenv( 'OPENAI_API_KEY=sk-test' );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ): bool => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\stubs(
			[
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
		foreach ( $this->created_files as $file ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.
		}
		foreach ( array_reverse( $this->created_dirs ) as $d ) {
			rmdir( $d ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test fixture.
		}

		if ( null === $this->original_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->original_wpdb;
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
					? [ 'body' => '{"data":[{"b64_json":"' . base64_encode( 'png-bytes' ) . '"}]}' ]
					: new \WP_Error( 'http_request_failed', 'boom' );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $r ): string => $r['body'] );
		Functions\when( 'wp_tempnam' )->alias( static fn(): string => (string) tempnam( sys_get_temp_dir(), 'plume_test_' ) );

		$attachment_id = 100;
		Functions\when( 'media_handle_sideload' )->alias(
			static function () use ( &$attachment_id ): int {
				return ++$attachment_id;
			}
		);
	}

	/**
	 * A fully successful batch returns 201 and writes no usage.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_success_writes_no_usage(): void {
		$this->stub_generation( [ true, true, true ] );

		$response = ImagesModule::handle_generate( $this->request( 3 ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 3, $response->data['count'] );
		// The never() expectations on $wpdb->query and add_user_meta are verified in tearDown.
	}

	/**
	 * When every image fails the route returns 500 and writes no usage.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_all_fail_returns_500_and_writes_no_usage(): void {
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
	 * A 16:9 request reaches OpenAI as the closest documented wide size.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_wide_aspect_ratio_is_sent_as_wide_size(): void {
		$this->stub_generation( [ true ] );
		$sent = [];
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$sent ) {
				$sent = json_decode( $args['body'], true );
				return [ 'body' => '{"data":[{"b64_json":"' . base64_encode( 'png-bytes' ) . '"}]}' ];
			}
		);
		$request = $this->request( 1 );
		$request->set_param( 'aspect_ratio', '16:9' );

		ImagesModule::handle_generate( $request );

		$this->assertSame( '1536x1024', $sent['size'] );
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
