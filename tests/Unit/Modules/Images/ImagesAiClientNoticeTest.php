<?php
/**
 * Tests that handle_generate() wires aspect_ratio_notice() into the response body
 * when the AI Client route handles a non-square request.
 *
 * @package Plume\Tests\Unit\Modules\Images
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ImagesModule;
use Plume\Providers\ProviderFactory;
use Plume\Tests\Helpers\TestImages;

/**
 * `handle_generate()` must call `aspect_ratio_notice()` and include its result in the
 * response body when the route resolves to the WordPress AI Client and the caller asks
 * for a non-square shape.
 *
 * Both ends of the seam — the builder (`aspect_ratio_notice`) and the JS renderer — are
 * already unit-tested. This test covers the two-line join between them so the wiring
 * cannot be dropped in a refactor without a test failure.
 *
 * Runs in separate processes because stubbing `wp_ai_client_prompt` makes it a real global
 * for the rest of the PHPUnit process, which would make `function_exists()` true for every
 * later test that expects the AI Client to be absent.
 *
 * @since NEXT_VERSION
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ImagesAiClientNoticeTest extends TestCase {

	/** @var string Throwaway uploads base directory written by ImageDrafts. */
	private string $uploads = '';

	/** @var array<string, mixed> In-memory transients shared across stubs. */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->uploads    = sys_get_temp_dir() . '/plume-notice-test-' . uniqid();
		$this->transients = [
			// Mirrors ProviderFactory::AI_CLIENT_IMAGE_TRANSIENT (private); cached as yes so
			// the factory never calls Client::probe_ai_client_image() during the test.
			'plume_wp_ai_image_available' => '1',
		];

		Functions\stubs(
			[
				'get_current_user_id' => 7,
				'__'                  => null,
				'esc_url_raw'         => null,
			]
		);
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
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a minimal generate request.
	 *
	 * @param string $aspect_ratio Aspect ratio to request.
	 * @return \WP_REST_Request
	 */
	private function request( string $aspect_ratio ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/plume/v1/images/generate' );
		$request->set_body_params(
			[
				'prompt'       => 'a lighthouse at dusk',
				'aspect_ratio' => $aspect_ratio,
				'count'        => 1,
			]
		);
		return $request;
	}

	/**
	 * Wire up all stubs needed for a successful AI Client generate round-trip.
	 *
	 * Uses a real temp directory so ImageDrafts can write the file; everything else
	 * is in-memory or no-op.
	 */
	private function wire_happy_path(): void {
		$transients = &$this->transients;
		$uploads    = $this->uploads;

		// Options: AI Client as the stored provider; no saved API keys; no image Look.
		Functions\when( 'get_option' )->alias(
			static function ( string $name, $default = false ) {
				return match ( $name ) {
					'plume_image_provider' => ProviderFactory::AI_CLIENT_SLUG,
					'plume_provider_keys'  => [],
					'plume_image_look'     => [],
					default                => $default,
				};
			}
		);

		// Transient store shared between the availability check, the rate-limit window
		// and the ImageDrafts transient written by create().
		Functions\when( 'get_transient' )->alias(
			static function ( string $key ) use ( &$transients ) {
				return $transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value ) use ( &$transients ): bool {
				$transients[ $key ] = $value;
				return true;
			}
		);

		// Filesystem helpers needed by ImageDrafts::create().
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
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( null );

		// Core's AI Client: builder that accepts any prompt and returns a valid 1×1 PNG.
		$png_b64 = TestImages::PNG_B64;
		$builder = new class( $png_b64 ) {
			public function __construct( private string $b64 ) {}
			public function is_supported_for_image_generation(): bool {
				return true;
			}
			public function generate_image_result(): object {
				$b64 = $this->b64;
				return new class( $b64 ) {
					public function __construct( private string $b64 ) {}
					public function toFiles(): array {
						$b64 = $this->b64;
						return [
							new class( $b64 ) {
								public function __construct( private string $b64 ) {}
								public function getBase64Data(): string {
									return $this->b64;
								}
							},
						];
					}
					public function getModelMetadata(): ?object {
						return null;
					}
				};
			}
		};
		Functions\when( 'wp_ai_client_prompt' )->justReturn( $builder );

		// is_wp_error() is called on the builder result; the result is not a WP_Error.
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
	}

	/**
	 * `handle_generate()` includes `notice` in the body for a non-square AI Client request.
	 *
	 * The two-line join under test is:
	 *   $notice = self::aspect_ratio_notice( $details['slug'], (string) $aspect_ratio );
	 *   if ( null !== $notice ) { $body['notice'] = $notice; }
	 *
	 * @since NEXT_VERSION
	 */
	public function test_handle_generate_includes_notice_for_ai_client_non_square(): void {
		$this->wire_happy_path();

		$response = ImagesModule::handle_generate( $this->request( '16:9' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayHasKey( 'notice', $response->data );
		$this->assertStringContainsString( '16:9', $response->data['notice'] );
	}

	/**
	 * `handle_generate()` omits `notice` for a square AI Client request.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_handle_generate_omits_notice_for_ai_client_square(): void {
		$this->wire_happy_path();

		$response = ImagesModule::handle_generate( $this->request( '1:1' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayNotHasKey( 'notice', $response->data );
	}
}
