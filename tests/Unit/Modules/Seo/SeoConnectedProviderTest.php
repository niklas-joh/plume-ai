<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Seo;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Seo\SeoModule;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\SdkDoubles;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tests\Helpers\WorkerAnswers;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:disable Squiz.Commenting.FunctionComment.Missing

/**
 * Builder double returned by wp_ai_client_prompt().
 *
 * Shared static answer queue so the stub closure and each builder instance stay in
 * step without passing state through closures.
 *
 * @since NEXT_VERSION
 */
final class ConnectedProviderBuilderDouble {

	/** @var array<int, mixed> Queue of generate_text_result() returns, in order. */
	public static array $answers = [];

	/** @var mixed The prompt this instance was constructed with. */
	private mixed $prompt;

	public function __construct( mixed $prompt ) {
		$this->prompt = $prompt;
	}

	public function is_supported_for_text_generation(): bool {
		return true;
	}

	public function using_provider( string $p ): self {
		return $this;
	}

	public function using_system_instruction( string $s ): self {
		return $this;
	}

	public function using_max_tokens( int $n ): self {
		return $this;
	}

	public function using_model_preference( ...$m ): self {
		return $this;
	}

	public function using_model_config( $c ): self {
		return $this;
	}

	public function generate_text_result(): mixed {
		$answer = array_shift( self::$answers );
		if ( $answer instanceof \WP_Error ) {
			return $answer;
		}
		if ( $answer instanceof \Throwable ) {
			throw $answer;
		}
		return $answer;
	}
}

/**
 * Result double that works for both the one-shot (toText) and conversation
 * (getCandidates) paths, so the same object serves the happy path and the retry.
 *
 * @since NEXT_VERSION
 */
final class ConnectedProviderResultDouble {

	public function __construct(
		private string $text,
		private int $in = 50,
		private int $out = 100,
		private string $finish = 'stop',
	) {}

	public function toText(): string {
		return $this->text;
	}

	public function getCandidates(): array {
		$text   = $this->text;
		$finish = $this->finish;
		return [
			new class ( $text, $finish ) {
				public function __construct( private string $text, private string $finish ) {}
				public function getFinishReason(): object {
					return (object) [ 'value' => $this->finish ];
				}
				public function getMessage(): object {
					$text = $this->text;
					return new class ( $text ) {
						public function __construct( private string $text ) {}
						public function toArray(): array {
							return [
								'role'  => 'model',
								'parts' => [
									[
										'channel' => 'content',
										'type'    => 'text',
										'text'    => $this->text,
									],
								],
							];
						}
					};
				}
			},
		];
	}

	public function getModelMetadata(): object {
		return new class {
			public function getId(): string {
				return 'claude-sonnet-4-6';
			}
		};
	}

	public function getTokenUsage(): object {
		return new class ( $this->in, $this->out ) {
			public function __construct( private int $in, private int $out ) {}
			public function getPromptTokens(): int { return $this->in; }
			public function getCompletionTokens(): int { return $this->out; }
		};
	}
}

// phpcs:enable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

/**
 * SeoModule::generate_for_post() with the connected WordPress AI Client provider.
 *
 * The connected route returns a WordPressAiProvider pinned to Claude ('anthropic').
 * The featured image goes with the single SEO request (not to a second vision
 * provider). An image-rejection HTTP 400 retries once without the image, returning
 * alt_text_source = 'post'.
 *
 * @since NEXT_VERSION
 */
class SeoConnectedProviderTest extends TestCase {

	private const THUMB_ID = 42;

	/**
	 * The featured image: the smallest JPEG around a text to look for.
	 */
	private const JPEG = "\xFF\xD8\xFF\xDA\x00\x02JPEGBYTES\xFF\xD9";

	private const SEO_JSON = [
		'meta_title'     => 'Herons of the Thames',
		'og_description' => 'Where to see herons.',
		'excerpt'        => 'A short walk.',
		'alt_text'       => 'A grey heron standing in shallow water.',
	];

	/**
	 * Temporary uploads folder holding the featured image.
	 *
	 * @var string
	 */
	private string $uploads;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		WorkerAnswers::unreachable();
		Functions\when( 'get_transient' )->justReturn( false );
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.

		$this->uploads = sys_get_temp_dir() . '/plume-seo-connected-' . uniqid();
		mkdir( $this->uploads . '/2026/11', 0777, true );
		file_put_contents( $this->uploads . '/2026/11/heron-768x512.jpg', self::JPEG );

		ConnectedProviderBuilderDouble::$answers = [];
	}

	protected function tearDown(): void {
		unlink( $this->uploads . '/2026/11/heron-768x512.jpg' );
		rmdir( $this->uploads . '/2026/11' );
		rmdir( $this->uploads . '/2026' );
		rmdir( $this->uploads );
		Telemetry::reset();
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build the SEO JSON string for a fake provider reply.
	 *
	 * @param array<string, mixed> $overrides Keys to override in the base fixture.
	 * @return string
	 */
	private static function seo_json( array $overrides = [] ): string {
		return (string) json_encode( array_merge( self::SEO_JSON, $overrides ) );
	}

	/**
	 * Stub a site on the connected route.
	 *
	 * Answers to generate_text_result() are taken from $answers in the order given.
	 * The prompts passed for actual text requests (non-availability checks) are
	 * collected in $request_prompts: array items for conversation calls, strings for
	 * one-shot text calls.
	 *
	 * @param array<int, mixed>      $answers         Queue of generate_text_result() returns.
	 * @param array<int, mixed>|null $request_prompts Receives each non-null prompt argument.
	 */
	private function stub_connected_site( array $answers, ?array &$request_prompts ): void {
		SdkDoubles::install();

		ConnectedProviderBuilderDouble::$answers = $answers;

		$request_prompts = [];
		$prompts_ref     = &$request_prompts;

		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Herons of the Thames';
		$post->post_excerpt = '';
		$post->post_content = 'Grey herons fish along the river.';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( self::THUMB_ID );
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => trim( (string) $v ) );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'update_option' )->justReturn( true );

		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				return match ( $key ) {
					'plume_connection'       => 'connected',
					'plume_default_provider' => 'claude',
					'plume_site_tier'        => 'free',
					'plume_image_provider'   => 'gemini',
					'plume_site_voice'       => [],
					default                  => $default,
				};
			}
		);

		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'basedir' => $this->uploads ] );
		Functions\when( 'image_get_intermediate_size' )->alias(
			static function ( $id, $size ) {
				return 'medium_large' === $size ? [ 'path' => '2026/11/heron-768x512.jpg' ] : false;
			}
		);
		Functions\when( 'get_attached_file' )->justReturn( false );
		Functions\when( 'wp_get_image_mime' )->justReturn( 'image/jpeg' );

		Functions\when( 'wp_ai_client_prompt' )->alias(
			static function ( $prompt = null ) use ( &$prompts_ref ) {
				if ( null !== $prompt ) {
					$prompts_ref[] = $prompt;
				}
				return new ConnectedProviderBuilderDouble( $prompt );
			}
		);
	}

	/** A reply that hit the limit says so, so it is not mistaken for a model that ignored the format. */
	public function test_a_reply_cut_off_at_the_limit_says_so(): void {
		$this->stub_connected_site(
			[ new ConnectedProviderResultDouble( '{"meta_title":"Half a', 50, 100, 'length' ) ],
			$request_prompts
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_json', $result->get_error_code() );
		$this->assertStringContainsString( 'cut short', $result->get_error_message() );
	}

	/**
	 * When the default provider is the connected WordPress AI Client pinned to Claude,
	 * the featured image is included in the single SEO request using the wp_ai format.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_connected_provider_sends_the_image_in_the_seo_request(): void {
		$this->stub_connected_site(
			[ new ConnectedProviderResultDouble( self::seo_json() ) ],
			$request_prompts
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertIsArray( $result );
		$this->assertSame( 'image', $result['alt_text_source'] );
		$this->assertTrue( $result['has_featured_image'] );

		// One actual text request was made (availability checks pass null and are skipped).
		$this->assertCount( 1, $request_prompts );

		// The prompt is an array of SDK message objects built by Conversation::to_messages().
		$first_message = $request_prompts[0][0]->toArray();
		$this->assertSame( 'user', $first_message['role'] );

		$file_part = $first_message['parts'][0];
		$this->assertSame( 'file', $file_part['type'] );
		$this->assertSame( base64_encode( self::JPEG ), $file_part['file']['base64Data'] );
		$this->assertSame( 'image/jpeg', $file_part['file']['mimeType'] );
	}

	/**
	 * When Claude rejects the image with an HTTP 400, complete_seo() retries once
	 * without the image and returns alt_text_source = 'post'.
	 *
	 * For the wp_ai slug, is_image_rejection() checks the HTTP status (not the
	 * managed-route error code), because wp_ai is not in PROXY_CAPABLE.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_connected_provider_http_400_retries_once_without_the_image(): void {
		$this->stub_connected_site(
			[
				new \WP_Error( 'prompt_client_error', 'image rejected', [ 'status' => 400 ] ),
				new ConnectedProviderResultDouble( self::seo_json( [ 'alt_text' => 'Alt text from the post' ] ) ),
			],
			$request_prompts
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertIsArray( $result );
		$this->assertSame( 'post', $result['alt_text_source'] );
		$this->assertSame( 'Alt text from the post', $result['alt_text'] );

		// Two actual text requests: the first with the image (rejected), the second without it.
		$this->assertCount( 2, $request_prompts );

		// The first prompt is an array of SDK messages (conversation path with the image).
		$this->assertIsArray( $request_prompts[0] );
		// The retry is a plain string (one-shot path without the image).
		$this->assertIsString( $request_prompts[1] );
	}
}
