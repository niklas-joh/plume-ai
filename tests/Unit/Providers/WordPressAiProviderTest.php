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
use Plume\Tests\Helpers\SdkDoubles;
use Plume\Tests\Helpers\SdkMessageDouble;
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

	public static bool $text_supported = true;

	/** @var string[]|null Providers connected for text, or null to answer $text_supported alone. */
	public static ?array $connected = null;

	/** @var string[] The provider pinned at each text support check, '' for none. */
	public static array $checked = [];

	private string $pinned = '';

	/** @var mixed What generate_text_result() answers with, or a Throwable it raises. */
	public static $text_answer = null;

	/** @var array<string, mixed> What the text builder was told, by builder method. */
	public static array $text_calls = [];

	/** @var int How many text prompts were started. */
	public static int $text_prompts = 0;

	public function is_supported_for_image_generation(): bool {
		return self::$supported;
	}

	public function generate_image_result() {
		return self::$answer;
	}

	public function is_supported_for_text_generation(): bool {
		self::$checked[] = $this->pinned;
		if ( null !== self::$connected && '' !== $this->pinned ) {
			return in_array( $this->pinned, self::$connected, true );
		}
		return self::$text_supported;
	}

	public function using_system_instruction( string $system ): self {
		self::$text_calls['system'] = $system;
		return $this;
	}

	public function using_temperature( float $temperature ): self {
		self::$text_calls['temperature'] = $temperature;
		return $this;
	}

	public function using_max_tokens( int $max_tokens ): self {
		self::$text_calls['max_tokens'] = $max_tokens;
		return $this;
	}

	public function using_model_preference( ...$models ): self {
		self::$text_calls['model'] = $models;
		return $this;
	}

	public function using_provider( string $provider ): self {
		self::$text_calls['provider'] = $provider;
		$this->pinned                 = $provider;
		return $this;
	}

	public function using_function_declarations( ...$declarations ): self {
		self::$text_calls['declarations'] = $declarations;
		return $this;
	}

	public function generate_text_result() {
		if ( self::$text_answer instanceof \Throwable ) {
			throw self::$text_answer;
		}
		return self::$text_answer;
	}
}

/** Shaped like a GenerativeAiResult that carries text, token usage and a model. */
final class ProviderTextResultDouble {

	public function __construct( private string $text, private string $model_id = 'claude-sonnet-4', private int $in = 12, private int $out = 34, private ?\Throwable $raises = null ) {}

	public function toText(): string {
		if ( null !== $this->raises ) {
			throw $this->raises;
		}
		return $this->text;
	}

	public function getTokenUsage(): object {
		return new class( $this->in, $this->out ) {
			public function __construct( private int $in, private int $out ) {}

			public function getPromptTokens(): int {
				return $this->in;
			}

			public function getCompletionTokens(): int {
				return $this->out;
			}
		};
	}

	public function getModelMetadata(): object {
		return new class( $this->model_id ) {
			public function __construct( private string $id ) {}

			public function getId(): string {
				return $this->id;
			}
		};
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

		ProviderBuilderDouble::$supported      = true;
		ProviderBuilderDouble::$answer         = null;
		ProviderBuilderDouble::$text_supported = true;
		ProviderBuilderDouble::$text_answer    = null;
		ProviderBuilderDouble::$text_calls     = [];
		ProviderBuilderDouble::$text_prompts   = 0;
		ProviderBuilderDouble::$connected      = null;
		ProviderBuilderDouble::$checked        = [];

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'wp_ai_client_prompt' )->alias(
			static function ( $prompt = null ) {
				ProviderBuilderDouble::$text_calls['prompt'] = $prompt;
				++ProviderBuilderDouble::$text_prompts;
				return new ProviderBuilderDouble();
			}
		);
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
		$this->assertTrue( $provider->supports_tools() );
		$this->assertFalse( $provider->supports_streaming() );
		$this->assertNull( $provider->image_message( 'describe', 'image/png', 'AAAA' ) );
		$this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $this->reported( $provider, 'telemetry_route' ) );
	}

	/** An unpinned instance would leave core to pick who makes, and bills, the picture. */
	public function test_a_picture_needs_a_pinned_provider(): void {
		$refusal = $this->refusal( static fn() => ( new WordPressAiProvider() )->generate_image( 'A lighthouse' ) );

		$this->assertSame( 'ai_client_unsupported', $refusal['code'] );
	}

	private function one_shot( string $content = 'Write a post.', string $system = 'You are an editor.', int $timeout = 90 ): CompletionRequest {
		return new CompletionRequest( [ [ 'role' => 'user', 'content' => $content ] ], $system, '', 0.4, 1500, [ 'feature' => 'generator' ], [], $timeout );
	}

	/** TP1: one user message becomes core's prompt, and the answer carries text, tokens and the model that ran. */
	public function test_a_one_shot_prompt_is_written_through_the_ai_client(): void {
		ProviderBuilderDouble::$text_answer = new ProviderTextResultDouble( 'Hello.', 'claude-sonnet-4', 12, 34 );

		$response = ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() );

		$this->assertSame( 'Hello.', $response->content );
		$this->assertSame( 'claude-sonnet-4', $response->model );
		$this->assertSame( 12, $response->prompt_tokens );
		$this->assertSame( 34, $response->completion_tokens );
		$this->assertSame( 0, $response->credits_charged );
		$this->assertSame( 'Write a post.', ProviderBuilderDouble::$text_calls['prompt'] );
		$this->assertSame( 'You are an editor.', ProviderBuilderDouble::$text_calls['system'] );
		$this->assertArrayNotHasKey( 'temperature', ProviderBuilderDouble::$text_calls );
		$this->assertSame( \Plume\Providers\WordPressAi\ModelChoice::MODELS['claude'], ProviderBuilderDouble::$text_calls['model'], "Plume's balanced models are preferred" );
	}

	/**
	 * A connected model thinks before it answers, out of the same limit, so a short limit is raised.
	 *
	 * @testWith [512, 4096]
	 *           [1500, 4096]
	 *           [8192, 8192]
	 */
	public function test_a_connected_model_is_given_room_to_think_before_it_answers( int $wanted, int $sent ): void {
		ProviderBuilderDouble::$text_answer = new ProviderTextResultDouble( 'Hello.', 'claude-sonnet-4', 12, 34 );

		( new WordPressAiProvider( 'anthropic' ) )->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'Write a title.' ] ], '', '', 0.4, $wanted ) );

		$this->assertSame( $sent, ProviderBuilderDouble::$text_calls['max_tokens'] );
	}

	/** On the connected route both one-shot text and chat are pinned to Claude, whatever else is connected. */
	public function test_the_connected_route_pins_claude_for_text_and_chat(): void {
		SdkDoubles::install();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );
		ProviderBuilderDouble::$connected = [ 'anthropic', 'openai' ];
		$claude                           = \Plume\Providers\WordPressAi\ModelChoice::MODELS['claude'];
		$conversation                     = new CompletionRequest(
			[
				[ 'role' => 'user', 'content' => 'Go' ],
				[ 'role' => 'user', 'content' => 'More' ],
			]
		);

		foreach ( [ 'one-shot' => $this->one_shot(), 'chat' => $conversation ] as $name => $request ) {
			ProviderBuilderDouble::$text_calls  = [];
			ProviderBuilderDouble::$checked     = [];
			ProviderBuilderDouble::$text_answer = new \WP_Error( 'prompt_builder_error', 'stop' );

			$this->refusal( static fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $request ) );

			$this->assertSame( [ 'anthropic' ], ProviderBuilderDouble::$checked, $name );
			$this->assertSame( 'anthropic', ProviderBuilderDouble::$text_calls['provider'], $name );
			$this->assertSame( $claude, ProviderBuilderDouble::$text_calls['model'], $name );
		}
	}

	/** A chosen model the site may pick is asked for first, and the balanced ones stay behind it. */
	public function test_a_chosen_claude_model_is_asked_for_first(): void {
		SdkDoubles::install();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );
		ProviderBuilderDouble::$connected = [ 'anthropic' ];
		$claude                           = \Plume\Providers\WordPressAi\ModelChoice::MODELS['claude'];
		$ask                              = function ( WordPressAiProvider $provider, string $model ): array {
			ProviderBuilderDouble::$text_answer = new \WP_Error( 'prompt_builder_error', 'stop' );
			$request                            = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'Go' ] ], '', $model );
			$this->refusal( static fn() => $provider->complete( $request ) );
			return ProviderBuilderDouble::$text_calls['model'];
		};

		$this->assertSame( array_merge( [ 'claude-haiku-5-5' ], $claude ), $ask( new WordPressAiProvider( 'anthropic' ), 'claude-haiku-5-5' ) );
		$this->assertSame( $claude, $ask( new WordPressAiProvider( 'anthropic' ), 'claude-opus-5-6' ) );
	}

	/** Only Claude connected in WordPress is sent a picture, as a file part before the text. */
	public function test_only_claude_is_sent_a_picture(): void {
		$message = ( new WordPressAiProvider( 'anthropic' ) )->image_message( 'Describe it', 'image/png', 'QUJD' );

		$this->assertSame(
			[
				[
					'channel' => 'content',
					'type'    => 'file',
					'file'    => [
						'fileType'   => 'inline',
						'mimeType'   => 'image/png',
						'base64Data' => 'QUJD',
					],
				],
				[
					'channel' => 'content',
					'type'    => 'text',
					'text'    => 'Describe it',
				],
			],
			$message['wp_ai']['parts']
		);
		$this->assertNull( ( new WordPressAiProvider( 'openai' ) )->image_message( 'Describe it', 'image/png', 'QUJD' ) );
		$this->assertNull( ( new WordPressAiProvider() )->image_message( 'Describe it', 'image/png', 'QUJD' ) );

		// Sent, both parts reach Claude, on the recommended model.
		SdkDoubles::install();
		ProviderBuilderDouble::$connected   = [ 'anthropic' ];
		ProviderBuilderDouble::$text_answer = new \WP_Error( 'prompt_builder_error', 'stop' );
		$this->refusal( static fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( new CompletionRequest( [ $message ] ) ) );

		$this->assertSame( $message['wp_ai'], ProviderBuilderDouble::$text_calls['prompt'][0]->toArray() );
		$this->assertSame( \Plume\Providers\WordPressAi\ModelChoice::MODELS['claude'], ProviderBuilderDouble::$text_calls['model'] );
	}

	/** An unpinned instance is for pictures: asked for text, it never leaves core to pick a provider. */
	public function test_text_without_a_pin_is_refused_before_core_is_asked(): void {
		ProviderBuilderDouble::$connected = [ 'openai' ];

		$refusal = $this->refusal( fn() => ( new WordPressAiProvider() )->complete( $this->one_shot() ) );

		$this->assertNotEmpty( $refusal['code'] );
		$this->assertSame( [], ProviderBuilderDouble::$checked );
		$this->assertSame( [], ProviderBuilderDouble::$text_calls );
	}

	/** With Claude gone the pinned request is refused before a prompt is run, naming Claude. */
	public function test_a_pinned_request_is_refused_when_only_another_provider_is_connected(): void {
		ProviderBuilderDouble::$connected = [ 'openai' ];

		$refusal = $this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );

		$this->assertSame( 'ai_client_unavailable', $refusal['code'] );
		$this->assertStringStartsWith( 'Claude is not available through WordPress', $refusal['message'] );
	}

	/** TP2: an empty system prompt is not sent, and a stream arrives as one piece. */
	public function test_an_empty_system_prompt_is_left_out_and_a_stream_is_one_piece(): void {
		ProviderBuilderDouble::$text_answer = new ProviderTextResultDouble( 'Whole.' );
		$events                             = [];

		$response = ( new WordPressAiProvider( 'anthropic' ) )->stream(
			$this->one_shot( 'Hi', '' ),
			static function ( $event ) use ( &$events ): void {
				$events[] = $event;
			}
		);

		$this->assertSame( 'Whole.', $response->content );
		$this->assertArrayNotHasKey( 'system', ProviderBuilderDouble::$text_calls );
		$this->assertNotSame( [], $events );
	}

	/** TP3: the request timeout reaches core through its own filter at the latest priority, and the filter does not outlive the call. */
	public function test_the_request_timeout_is_given_to_core_for_the_call_only(): void {
		ProviderBuilderDouble::$text_answer = new ProviderTextResultDouble( 'ok' );
		$added                              = [];
		$removed                            = [];
		Functions\when( 'add_filter' )->alias(
			static function ( $name, $callback, $priority = 10 ) use ( &$added ): bool {
				$added[] = [ $name, $callback, $priority ];
				return true;
			}
		);
		Functions\when( 'remove_filter' )->alias(
			static function ( $name, $callback, $priority = 10 ) use ( &$removed ): bool {
				$removed[] = [ $name, $callback, $priority ];
				return true;
			}
		);

		( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot( 'Write a post.', 'Sys', 90 ) );

		$this->assertCount( 1, $added );
		$this->assertSame( 'wp_ai_client_default_request_timeout', $added[0][0] );
		$this->assertSame( 90.0, ( $added[0][1] )() );
		$this->assertSame( PHP_INT_MAX, $added[0][2] );
		$this->assertSame( $added[0], $removed[0], 'the same callback and priority are removed' );
	}

	/** TP3b: a one-message request with the site voice, no model and a 0.7 temperature is served, and with no request timeout the plugin default is passed on. */
	public function test_a_one_shot_idea_request_is_served(): void {
		ProviderBuilderDouble::$text_answer = new ProviderTextResultDouble( '{"ideas":[]}' );
		$added                              = [];
		$removed                            = [];
		Functions\when( 'add_filter' )->alias(
			static function ( $name, $callback, $priority = 10 ) use ( &$added ): bool {
				$added[] = [ $name, $callback, $priority ];
				return true;
			}
		);
		Functions\when( 'remove_filter' )->alias(
			static function ( $name, $callback, $priority = 10 ) use ( &$removed ): bool {
				$removed[] = [ $name, $callback, $priority ];
				return true;
			}
		);
		// A one-shot ideas call: one user message, the site voice as system, no model, 0.7, a timeout, feature chat.
		$request = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'Ideas please' ] ], 'Voice', '', 0.7, 3000, [ 'feature' => 'chat' ], [], 0 );

		$response = ( new WordPressAiProvider( 'anthropic' ) )->complete( $request );

		$this->assertSame( '{"ideas":[]}', $response->content );
		$this->assertArrayNotHasKey( 'temperature', ProviderBuilderDouble::$text_calls );
		$this->assertCount( 1, $added );
		$this->assertSame( 'wp_ai_client_default_request_timeout', $added[0][0] );
		$this->assertSame( (float) PLUME_HTTP_TIMEOUT, ( $added[0][1] )() );
		$this->assertSame( PHP_INT_MAX, $added[0][2] );
		$this->assertSame( $added[0], $removed[0], 'the plugin default is removed after the call' );
	}

	/** TP4: what neither path can send is refused, final, and never sent to core. */
	public function test_requests_the_route_cannot_serve_are_refused_before_any_call(): void {
		SdkDoubles::install();
		$cases = [
			'image block' => new CompletionRequest( [ [ 'role' => 'user', 'content' => [ [ 'type' => 'text', 'text' => 'x' ] ] ] ] ),
			'no messages' => new CompletionRequest( [] ),
		];

		foreach ( $cases as $name => $request ) {
			$refusal = $this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $request ) );

			$this->assertSame( 'ai_client_unsupported', $refusal['code'], $name );
			$this->assertSame( 422, $refusal['status'], $name );
			$this->assertFalse( $refusal['retryable'], $name );
		}

		$this->assertSame( 0, ProviderBuilderDouble::$text_prompts );
	}

	/** A history or a tool goes the conversation way: no temperature, pinned to the last model that answered. */
	public function test_a_conversation_is_sent_to_the_model_that_last_answered(): void {
		SdkDoubles::install();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );
		ProviderBuilderDouble::$text_answer = new class() {
			public function getCandidates(): array {
				return [
					new class() {
						public function getMessage(): object {
							return new SdkMessageDouble( [ 'role' => 'model', 'parts' => [ [ 'channel' => 'content', 'type' => 'text', 'text' => 'Done.' ] ] ] );
						}
					},
				];
			}
		};
		$shape   = [ 'role' => 'model', 'parts' => [ [ 'channel' => 'content', 'type' => 'text', 'text' => 'x' ] ] ];
		$request = new CompletionRequest(
			[
				[ 'role' => 'user', 'content' => 'Go' ],
				[ 'role' => 'assistant', 'wp_ai' => $shape, 'wp_ai_model' => [ 'openai', 'old' ] ],
				[ 'role' => 'assistant', 'wp_ai' => $shape, 'wp_ai_model' => [ 'google', 'new' ] ],
				[ 'role' => 'user', 'content' => 'More' ],
			],
			'Sys',
			'ignored'
		);

		$response = ( new WordPressAiProvider( 'anthropic' ) )->complete( $request );

		$this->assertSame( 'Done.', $response->content );
		$this->assertSame( 'google', ProviderBuilderDouble::$text_calls['provider'] );
		$this->assertSame( [ [ 'google', 'new' ] ], ProviderBuilderDouble::$text_calls['model'] );
		$this->assertArrayNotHasKey( 'temperature', ProviderBuilderDouble::$text_calls );
		$this->assertSame( 4096, ProviderBuilderDouble::$text_calls['max_tokens'], 'A conversation gets the same room' );
	}

	/** Without a named writer the SDK could hand the conversation to any connected provider. */
	public function test_an_answer_without_a_named_writer_is_not_replayed(): void {
		SdkDoubles::install();
		ProviderBuilderDouble::$text_prompts = 0;
		$shape   = [ 'role' => 'model', 'parts' => [ [ 'channel' => 'content', 'type' => 'text', 'text' => 'x' ] ] ];
		$request = new CompletionRequest(
			[
				[ 'role' => 'user', 'content' => 'Go' ],
				[ 'role' => 'assistant', 'wp_ai' => $shape ],
				[ 'role' => 'user', 'wp_ai' => [ 'role' => 'user' ] + $shape ],
			]
		);

		$refusal = $this->refusal( static fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $request ) );

		$this->assertSame( 'ai_client_unsupported', $refusal['code'] );
		$this->assertSame( 0, ProviderBuilderDouble::$text_prompts );
	}

	/** A server error may follow a charge on the owner's own bill, so only a rate limit is sent again. */
	public function test_only_a_rate_limit_is_sent_again(): void {
		foreach ( [ 500, 502, 503, 504 ] as $status ) {
			ProviderBuilderDouble::$text_prompts = 0;
			ProviderBuilderDouble::$text_answer  = new \WP_Error( 'prompt_upstream_server_error', 'x', [ 'status' => $status ] );

			$this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );

			// One builder for the support check and one for the request.
			$this->assertSame( 2, ProviderBuilderDouble::$text_prompts, (string) $status );
		}

		ProviderBuilderDouble::$text_prompts = 0;
		$answers                             = [ new \WP_Error( 'prompt_client_error', 'x', [ 'status' => 429 ] ), new ProviderTextResultDouble( 'ok' ) ];
		Functions\when( 'wp_ai_client_prompt' )->alias(
			static function ( $prompt = null ) use ( &$answers ) {
				++ProviderBuilderDouble::$text_prompts;
				if ( null !== $prompt ) {
					ProviderBuilderDouble::$text_answer = array_shift( $answers );
				}
				return new ProviderBuilderDouble();
			}
		);

		$this->assertSame( 'ok', ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() )->content );
		$this->assertSame( 4, ProviderBuilderDouble::$text_prompts );
	}

	/** TP5: a stale yes in the factory cannot reach a paid call, because the client asks again. */
	public function test_text_is_refused_when_core_cannot_write_it(): void {
		ProviderBuilderDouble::$text_supported = false;

		$refusal = $this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );

		$this->assertSame( 'ai_client_unavailable', $refusal['code'] );
		$this->assertSame( 422, $refusal['status'] );
		$this->assertFalse( $refusal['retryable'] );
	}

	/** TP5b: a connection that has gone, or a key core's provider refused, clears the kept yes so the next request is not sent here; other failures do not. */
	public function test_a_gone_connection_clears_the_kept_answer_and_other_failures_do_not(): void {
		$cleared = 0;
		Functions\when( 'delete_option' )->alias(
			static function ( $name ) use ( &$cleared ): bool {
				if ( ProviderFactory::AI_CLIENT_TEXT_OPTION === $name ) {
					++$cleared;
				}
				return true;
			}
		);

		ProviderBuilderDouble::$text_supported = false;
		$this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );
		$this->assertSame( 1, $cleared, 'not configured any more' );

		ProviderBuilderDouble::$text_supported = true;
		foreach ( [ 401, 403 ] as $status ) {
			ProviderBuilderDouble::$text_answer = new \WP_Error( 'prompt_client_error', 'x', [ 'status' => $status ] );
			$this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );
		}
		$this->assertSame( 3, $cleared, 'key refused' );

		ProviderBuilderDouble::$text_answer = new \WP_Error( 'prompt_network_error', 'x', [ 'status' => 503 ] );
		$this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );
		ProviderBuilderDouble::$text_answer = new \WP_Error( 'prompt_client_error', 'x', [ 'status' => 400 ] );
		$this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );
		$this->assertSame( 3, $cleared, 'a slow or bad request leaves the connection alone' );
	}

	/** TP6: core's errors become Plume's sentences, a timeout is never re-sent, and core's message never passes on. */
	public function test_core_errors_are_mapped_and_a_network_failure_is_final(): void {
		$cases = [
			'network'   => [ 'prompt_network_error', 503, 'http_request_failed', 0, false, 'The AI service could not be reached. Please try again.' ],
			'prevented' => [ 'prompt_prevented', 503, 'provider_unavailable', 403, false, 'AI features are switched off on this site.' ],
			'refused'   => [ 'prompt_client_error', 401, 'prompt_client_error', 401, false, 'The AI provider connected in WordPress refused the request. Check its key under Settings → Connectors in WordPress.' ],
			'bad input' => [ 'prompt_client_error', 400, 'prompt_client_error', 400, false, 'The AI could not write this text. Please try again.' ],
			'strange'   => [ 'sk-live-secret', 400, 'prompt_builder_error', 400, false, 'The AI could not write this text. Please try again.' ],
		];

		foreach ( $cases as $name => [ $core_code, $core_status, $code, $status, $retryable, $message ] ) {
			ProviderBuilderDouble::$text_answer = new \WP_Error( $core_code, 'Model gpt-x at https://internal.example said: <prompt text>', [ 'status' => $core_status ] );

			$refusal = $this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );

			$this->assertSame( $code, $refusal['code'], $name );
			$this->assertSame( $status, $refusal['status'], $name );
			$this->assertSame( $message, $refusal['message'], $name );
			$this->assertSame( $retryable, $refusal['retryable'], $name );
		}
	}

	/** TP7: anything unreadable is final, so a provider that may already have charged is never asked again. */
	public function test_a_malformed_or_unreadable_answer_is_final(): void {
		$answers = [
			'an Error from the builder'  => new \TypeError( 'boom' ),
			'not an object'              => 'plain string',
			'no toText'                  => new \stdClass(),
			'toText throws'              => new ProviderTextResultDouble( '', 'm', 1, 1, new \RuntimeException( 'No text content found in first candidate' ) ),
			'over the cap'               => new ProviderTextResultDouble( str_repeat( 'a', \Plume\Providers\WordPressAi\ResultMapper::MAX_TEXT_BYTES + 1 ) ),
		];

		foreach ( $answers as $name => $answer ) {
			ProviderBuilderDouble::$text_answer = $answer;

			$refusal = $this->refusal( fn() => ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() ) );

			$this->assertSame( 'invalid_response', $refusal['code'], $name );
			$this->assertSame( 0, $refusal['status'], $name );
			$this->assertFalse( $refusal['retryable'], $name );
		}
	}

	/** TP8: the text is handed over as written, so callers sanitise it exactly as for the native providers; a bad model id and bad token counts are dropped. */
	public function test_text_is_returned_unaltered_and_odd_metadata_is_tamed(): void {
		$html = '<script>alert(1)</script>{"prompt": "x", broken';
		ProviderBuilderDouble::$text_answer = new ProviderTextResultDouble( $html, 'acme prod/<b>', -5, 7 );

		$response = ( new WordPressAiProvider( 'anthropic' ) )->complete( $this->one_shot() );

		$this->assertSame( $html, $response->content );
		$this->assertSame( '', $response->model );
		$this->assertSame( 0, $response->prompt_tokens );
		$this->assertSame( 7, $response->completion_tokens );
	}

	public function test_an_image_is_generated_and_the_model_that_ran_is_reported(): void {
		$this->answer( 'gemini-2.5-flash-image' );

		$provider = new WordPressAiProvider( 'google' );

		$this->assertSame( 'image/png', $provider->generate_image( 'a cat' )->mime );
		$this->assertSame( 'gemini-2.5-flash-image', $this->reported( $provider, 'telemetry_image_model' ) );
	}

	public function test_a_model_id_without_the_shape_of_one_is_reported_as_custom(): void {
		$this->answer( 'acme image (site 42)' );

		$provider = new WordPressAiProvider( 'google' );
		$provider->generate_image( 'a cat' );

		$this->assertSame( 'custom', $this->reported( $provider, 'telemetry_image_model' ) );
		$this->assertSame( '', $this->reported( new WordPressAiProvider(), 'telemetry_image_model' ) );
	}

	/** A well-formed id outside the first-party families could be an operator's own name, so it is not sent. */
	public function test_a_model_id_outside_the_known_families_is_reported_as_custom(): void {
		foreach ( [ 'acme-corp-finetune', 'stable-diffusion-xl', 'ft:gpt-image-1:acme', 'GEMINI-x', 'gpt-image-acme-prod', 'gemini-2.5-flash-acme', 'dall-e-3-acme', 'gemini-acme' ] as $id ) {
			$this->answer( $id );

			$provider = new WordPressAiProvider( 'google' );
			$provider->generate_image( 'a cat' );

			$this->assertSame( 'custom', $this->reported( $provider, 'telemetry_image_model' ), $id );
		}
	}

	public function test_the_first_party_image_families_are_reported_by_name(): void {
		foreach ( [ 'gemini-2.5-flash-image', 'gemini-2.0-flash-preview-image-generation', 'gemini-3-pro-image-preview', 'imagen-4.0-generate-001', 'imagen-4.0-fast-generate-001', 'gpt-image-1', 'gpt-image-1-mini', 'gpt-image-1.5', 'dall-e-3' ] as $id ) {
			$this->answer( $id );

			$provider = new WordPressAiProvider( 'google' );
			$provider->generate_image( 'a cat' );

			$this->assertSame( $id, $this->reported( $provider, 'telemetry_image_model' ) );
		}
	}

	/** The second call is refused before core answers, so only the reset can clear the first id. */
	public function test_a_failed_image_does_not_report_an_earlier_model(): void {
		$this->answer( 'gemini-2.5-flash-image' );

		$provider = new WordPressAiProvider( 'google' );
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

			$provider = new WordPressAiProvider( 'google' );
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

		$provider = new WordPressAiProvider( 'google' );
		$refusal  = $this->refusal( static fn() => $provider->generate_image( 'a cat' ) );

		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertSame( 0, $refusal['status'] );
		$this->assertFalse( $refusal['retryable'] );
		$this->assertSame( 'gemini-2.5-flash-image', $this->reported( $provider, 'telemetry_image_model' ) );
	}
}

