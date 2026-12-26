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
 * Pictures made through WordPress: the chosen AI is the only one asked, it is asked for the
 * chosen shape or the nearest one it takes, and the owner is told when the shape differs.
 *
 * Runs in separate processes because stubbing `wp_ai_client_prompt` and requiring the
 * stand-in SDK would otherwise leak into every later test.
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

	/** @var object|null The prompt builder core handed out. */
	private ?object $builder = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__, 3 ) . '/Helpers/fake-ai-client.php';

		$this->uploads    = sys_get_temp_dir() . '/plume-notice-test-' . uniqid();
		$this->transients = [];

		Functions\stubs(
			[
				'get_current_user_id' => 7,
				'__'                  => null,
				'esc_url_raw'         => null,
				'sanitize_text_field' => null,
				'wp_get_connectors'   => [
					'openrouter' => [
						'name'           => 'OpenRouter',
						'type'           => 'ai_provider',
						'authentication' => [ 'method' => 'none' ],
					],
				],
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

		// Options: a connected AI chosen for pictures; no saved API keys; no image Look.
		Functions\when( 'get_option' )->alias(
			static function ( string $name, $default = false ) {
				return match ( $name ) {
					'plume_image_provider' => ProviderFactory::CONNECTOR_PREFIX . 'openrouter',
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
			/** @var string[] What the builder was told. */
			public array $asked = [];
			public function __construct( private string $b64 ) {}
			public function using_provider( string $id ): self {
				$this->asked['provider'] = $id;
				return $this;
			}
			public function as_output_media_aspect_ratio( string $ratio ): self {
				$this->asked['ratio'] = $ratio;
				return $this;
			}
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
		$this->builder = $builder;
		Functions\when( 'wp_ai_client_prompt' )->justReturn( $builder );

		// is_wp_error() is called on the builder result; the result is not a WP_Error.
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
	}

	/**
	 * @return array<string, array{0: string[], 1: string, 2: string|null, 3: string|null}>
	 *         Shapes the model takes, shape chosen, shape sent, text the note must hold.
	 */
	public static function shapes(): array {
		return [
			'the chosen shape'       => [ [ '1:1', '16:9' ], '16:9', '16:9', null ],
			'the nearest wide shape' => [ [ '1:1', '3:2' ], '16:9', '3:2', 'asked it for 3:2' ],
			'the nearest tall shape' => [ [ '2:3' ], '9:16', '2:3', 'asked it for 2:3' ],
			'no shape it takes'      => [ [ '1:1' ], '16:9', null, 'chooses its own' ],
		];
	}

	/**
	 * @dataProvider shapes
	 * @param string[]    $takes  Shapes the model takes.
	 * @param string      $chosen Shape the owner chose.
	 * @param string|null $sent   Shape the AI must be asked for.
	 * @param string|null $note   Text the note must hold, or null for no note.
	 */
	public function test_the_chosen_ai_is_asked_for_the_closest_shape_it_takes( array $takes, string $chosen, ?string $sent, ?string $note ): void {
		$GLOBALS['plume_fake_shapes'] = $takes;
		$this->wire_happy_path();

		$response = ImagesModule::handle_generate( $this->request( $chosen ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'openrouter', $this->builder->asked['provider'] );
		$this->assertSame( $sent, $this->builder->asked['ratio'] ?? null );
		if ( null === $note ) {
			$this->assertArrayNotHasKey( 'notice', $response->data );
		} else {
			$this->assertStringContainsString( $note, $response->data['notice'] );
		}
	}
}
