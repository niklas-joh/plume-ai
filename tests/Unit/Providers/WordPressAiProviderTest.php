<?php
/**
 * Tests for the provider backed by the WordPress AI Client.
 *
 * @package Plume\Tests\Unit\Providers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAiProvider;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\TestImages;

/**
 * The builder core's `wp_ai_client_prompt()` hands back. Static state, because the
 * production code asks for a fresh one each time.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
 * phpcs:disable Squiz.Commenting.FunctionComment.Missing
 */
final class ProviderBuilderDouble {

	public static bool $supported = true;

	/** @var mixed What generate_image_result() answers with. */
	public static $answer = null;

	public function is_supported_for_image_generation(): bool {
		return self::$supported;
	}

	public function generate_image_result() {
		return self::$answer;
	}
}

/** Shaped like a GenerativeAiResult that names its model; `toFiles()` can be told to raise. */
final class ProviderResultDouble {

	public function __construct( private string $model_id, private string $b64, private ?\Throwable $raises = null ) {}

	public function toFiles(): array {
		if ( null !== $this->raises ) {
			throw $this->raises;
		}
		$b64 = $this->b64;
		return [
			new class( $b64 ) {
				public function __construct( private string $b64 ) {}

				public function getBase64Data(): ?string {
					return $this->b64;
				}
			},
		];
	}

	public function getModelMetadata(): object {
		$id = $this->model_id;
		return new class( $id ) {
			public function __construct( private string $id ) {}

			public function getId(): string {
				return $this->id;
			}
		};
	}
}

// phpcs:enable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

/**
 * The provider turns core's answer into an image and labels the usage event, and its
 * refusals must stay final, so each of those is pinned.
 */
class WordPressAiProviderTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		ProviderBuilderDouble::$supported = true;
		ProviderBuilderDouble::$answer    = null;

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'wp_ai_client_prompt' )->alias( static fn( $prompt = null ) => new ProviderBuilderDouble() );
	}

	protected function tearDown(): void {
		Telemetry::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	/** What the provider reports for the usage event, which the parent reads after an image. */
	private function reported( WordPressAiProvider $provider, string $method ): string {
		$reflection = new \ReflectionMethod( $provider, $method );
		$reflection->setAccessible( true );

		return (string) $reflection->invoke( $provider );
	}

	/**
	 * Run a callable that must throw a ProviderException, and describe it.
	 *
	 * @return array{code: string, message: string, status: int, provider: string, retryable: bool}
	 */
	private function refusal( callable $fn ): array {
		try {
			$fn();
		} catch ( ProviderException $e ) {
			return [
				'code'      => $e->get_error_code(),
				'message'   => $e->getMessage(),
				'status'    => $e->get_http_status(),
				'provider'  => $e->get_provider(),
				'retryable' => $e->is_retryable(),
			];
		}

		$this->fail( 'Expected a ProviderException' );
	}

	private function answer( string $model, string $b64 = TestImages::PNG_B64, ?\Throwable $raises = null ): void {
		ProviderBuilderDouble::$answer = new ProviderResultDouble( $model, $b64, $raises );
	}

	public function test_it_describes_itself(): void {
		$provider = new WordPressAiProvider();

		$this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $provider->get_slug() );
		$this->assertSame( [], $provider->get_models() );
		$this->assertSame( '', $provider->get_default_model() );
		$this->assertFalse( $provider->supports_tools() );
		$this->assertFalse( $provider->supports_streaming() );
		$this->assertNull( $provider->image_message( 'describe', 'image/png', 'AAAA' ) );
		$this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $this->reported( $provider, 'telemetry_route' ) );
	}

	/** `complete()` and `stream()` retry on status alone, so a 429 or 5xx here would be re-sent. */
	public function test_text_is_refused_and_is_not_retried(): void {
		$provider = new WordPressAiProvider();
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hello' ] ], '', '', 0.7, 2048, [ 'feature' => 'chat' ] );

		foreach ( [
			$this->refusal( fn() => $provider->complete( $request ) ),
			$this->refusal( fn() => $provider->stream( $request, static function (): void {} ) ),
		] as $refusal ) {
			$this->assertSame( 'ai_client_unavailable', $refusal['code'] );
			$this->assertSame( 422, $refusal['status'] );
			$this->assertFalse( $refusal['retryable'] );
			$this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $refusal['provider'] );
		}
	}

	public function test_an_image_is_generated_and_the_model_that_ran_is_reported(): void {
		$this->answer( 'gemini-2.5-flash-image' );

		$provider = new WordPressAiProvider();

		$this->assertSame( 'image/png', $provider->generate_image( 'a cat' )->mime );
		$this->assertSame( 'gemini-2.5-flash-image', $this->reported( $provider, 'telemetry_image_model' ) );
	}

	public function test_a_model_id_without_the_shape_of_one_is_reported_as_custom(): void {
		$this->answer( 'acme image (site 42)' );

		$provider = new WordPressAiProvider();
		$provider->generate_image( 'a cat' );

		$this->assertSame( 'custom', $this->reported( $provider, 'telemetry_image_model' ) );
		$this->assertSame( '', $this->reported( new WordPressAiProvider(), 'telemetry_image_model' ) );
	}

	/** A well-formed id outside the first-party families could be an operator's own name, so it is not sent. */
	public function test_a_model_id_outside_the_known_families_is_reported_as_custom(): void {
		foreach ( [ 'acme-corp-finetune', 'stable-diffusion-xl', 'ft:gpt-image-1:acme', 'GEMINI-x', 'gpt-image-acme-prod', 'gemini-2.5-flash-acme', 'dall-e-3-acme', 'gemini-acme' ] as $id ) {
			$this->answer( $id );

			$provider = new WordPressAiProvider();
			$provider->generate_image( 'a cat' );

			$this->assertSame( 'custom', $this->reported( $provider, 'telemetry_image_model' ), $id );
		}
	}

	public function test_the_first_party_image_families_are_reported_by_name(): void {
		foreach ( [ 'gemini-2.5-flash-image', 'gemini-2.0-flash-preview-image-generation', 'gemini-3-pro-image-preview', 'imagen-4.0-generate-001', 'imagen-4.0-fast-generate-001', 'gpt-image-1', 'gpt-image-1-mini', 'gpt-image-1.5', 'dall-e-3' ] as $id ) {
			$this->answer( $id );

			$provider = new WordPressAiProvider();
			$provider->generate_image( 'a cat' );

			$this->assertSame( $id, $this->reported( $provider, 'telemetry_image_model' ) );
		}
	}

	/** The second call is refused before core answers, so only the reset can clear the first id. */
	public function test_a_failed_image_does_not_report_an_earlier_model(): void {
		$this->answer( 'gemini-2.5-flash-image' );

		$provider = new WordPressAiProvider();
		$provider->generate_image( 'a cat' );

		ProviderBuilderDouble::$supported = false;
		$refusal                          = $this->refusal( static fn() => $provider->generate_image( 'a dog' ) );

		$this->assertSame( 'ai_client_unavailable', $refusal['code'] );
		$this->assertSame( 422, $refusal['status'] );
		$this->assertFalse( $refusal['retryable'] );
		$this->assertSame( '', $this->reported( $provider, 'telemetry_image_model' ) );
	}

	/** The caller prints a provider's message into a REST response, and the provider may already have charged. */
	public function test_a_throwable_raised_while_reading_the_result_is_replaced_and_final(): void {
		foreach ( [ new \RuntimeException( 'key sk-abc123' ), new \TypeError( 'key sk-abc123' ) ] as $raised ) {
			$this->answer( 'gemini-2.5-flash-image', TestImages::PNG_B64, $raised );

			$provider = new WordPressAiProvider();
			$refusal  = $this->refusal( static fn() => $provider->generate_image( 'a cat' ) );

			$this->assertSame( 'invalid_response', $refusal['code'] );
			$this->assertSame( 0, $refusal['status'] );
			$this->assertFalse( $refusal['retryable'] );
			$this->assertStringNotContainsString( 'sk-abc123', $refusal['message'] );
			// Read before the mapping, so an unreadable result still reports what ran.
			$this->assertSame( 'gemini-2.5-flash-image', $this->reported( $provider, 'telemetry_image_model' ) );
		}
	}

	public function test_a_mapper_refusal_keeps_its_code(): void {
		$this->answer( 'gemini-2.5-flash-image', '!!!!' );

		$provider = new WordPressAiProvider();
		$refusal  = $this->refusal( static fn() => $provider->generate_image( 'a cat' ) );

		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertSame( 0, $refusal['status'] );
		$this->assertFalse( $refusal['retryable'] );
		$this->assertSame( 'gemini-2.5-flash-image', $this->reported( $provider, 'telemetry_image_model' ) );
	}
}

