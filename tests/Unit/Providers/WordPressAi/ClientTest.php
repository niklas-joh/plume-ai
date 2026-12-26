<?php
/**
 * Tests for Plume's one point of contact with the WordPress AI Client.
 *
 * @package Plume\Tests\Unit\Providers\WordPressAi
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers\WordPressAi;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ProviderException;
use Plume\Providers\WordPressAi\Client;
use Plume\Tests\Helpers\SdkDoubles;

/**
 * The builder core's `wp_ai_client_prompt()` hands back.
 *
 * Static state rather than instance state, because the production code asks for a
 * fresh builder each time and the test still needs to steer the one it gets.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
 * phpcs:disable Squiz.Commenting.FunctionComment.Missing
 *
 * @since NEXT_VERSION
 */
final class BuilderDouble {

	/** @var mixed True, false, or a Throwable the support check should raise. */
	public static $supported = true;

	/** @var mixed What generate_image_result() answers with, or a Throwable it raises. */
	public static $answer = null;

	/** @var string[] Every model id passed to using_model_preference(). */
	public static array $models = [];

	/** @var array<int, mixed> Every prompt a builder was asked for. */
	public static array $prompts = [];

	/** @var array<string, array<int, mixed>> Arguments of each conversation builder call. */
	public static array $calls = [];

	/** @var array<int, mixed> Answers to hand out in turn, before $answer. */
	public static array $answers = [];

	/** @var array<int, array<string, mixed>|null> Custom options of each text prompt that ran. */
	public static array $sent = [];

	private ?object $config = null;

	public static function reset(): void {
		self::$supported = true;
		self::$answer    = null;
		self::$models    = [];
		self::$prompts   = [];
		self::$calls     = [];
		self::$answers   = [];
		self::$sent      = [];
	}

	public function is_supported_for_text_generation(): bool {
		return (bool) self::$supported;
	}

	public function __call( string $name, array $arguments ) {
		self::$calls[ $name ] = $arguments;
		if ( 'using_model_config' === $name ) {
			$this->config = $arguments[0];
		}
		if ( 'generate_text_result' === $name ) {
			self::$sent[] = $this->config?->options;
			if ( [] !== self::$answers ) {
				return array_shift( self::$answers );
			}
			if ( self::$answer instanceof \Throwable ) {
				throw self::$answer;
			}
			return self::$answer;
		}
		return $this;
	}

	public function is_supported_for_image_generation(): bool {
		if ( self::$supported instanceof \Throwable ) {
			throw self::$supported;
		}
		return (bool) self::$supported;
	}

	/**
	 * Capture preferred model ids so tests can assert which were requested.
	 */
	// Deliberately no `using_model()`. The SDK's `usingModel()` takes a model object,
	// so a string passed to it is a TypeError, and a double that accepted one would
	// let the production code call a method that cannot work.
	public function using_model_preference( ...$preferred_models ): self {
		foreach ( $preferred_models as $model ) {
			self::$models[] = $model;
		}
		return $this;
	}

	public function generate_image_result() {
		if ( self::$answer instanceof \Throwable ) {
			throw self::$answer;
		}
		return self::$answer;
	}

}

// phpcs:enable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

/**
 * Stands in for the SDK's `AiClient`, aliased under its real name inside a separate process.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
 * phpcs:disable Squiz.Commenting.FunctionComment.Missing
 *
 * @since NEXT_VERSION
 */
final class SdkDouble {

	/** @var mixed True, false, or a Throwable isConfigured() should raise. */
	public static $answer = true;

	/** @var string[] Every id isConfigured() was asked about. */
	public static array $asked = [];

	public static function isConfigured( $id ): bool {
		self::$asked[] = $id;
		if ( self::$answer instanceof \Throwable ) {
			throw self::$answer;
		}
		return (bool) self::$answer;
	}
}

// phpcs:enable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

/**
 * The Client decides whether Plume talks to core's AI Client at all, and is the only
 * place core's own error text could reach a site owner, so both are pinned here.
 *
 * @since NEXT_VERSION
 */
class ClientTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		BuilderDouble::reset();

		Functions\when( '__' )->returnArg();
		// What core's own is_wp_error() does. Stubbed once here rather than per test,
		// so no test can accidentally assert against a stub that always says no.
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => $thing instanceof \WP_Error );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Put core's AI Client in place for this test.
	 *
	 * Per test rather than in `setUp()`, so the pre-7.0 test runs in a process where
	 * nothing has defined the function. Brain Monkey cannot un-define one.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function given_core_ai_client(): void {
		Functions\when( 'wp_ai_client_prompt' )->alias(
			static function ( $prompt = null ) {
				BuilderDouble::$prompts[] = $prompt;
				return new BuilderDouble();
			}
		);
	}

	/**
	 * What the ProviderException a callable raises carries.
	 *
	 * @since NEXT_VERSION
	 * @param callable $fn Callable expected to throw.
	 * @return array{code: string, message: string, status: int, provider: string, retryable: bool}
	 */
	private function refusal( callable $fn ): array {
		try {
			$fn();
		} catch ( ProviderException $e ) {
			// The message is not the only way core's text could escape. Asserted here
			// rather than per test, so no case can quietly start carrying one.
			$this->assertNull( $e->getPrevious() );
			$this->assertSame( [], $e->get_raw_response() );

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

	/**
	 * Returns false on a pre-7.0 install where the core wrapper function does not exist.
	 *
	 * Run in a separate process so that `function_exists( 'wp_ai_client_prompt' )`
	 * genuinely returns false: Brain Monkey cannot un-define a global function once
	 * it has been defined in the same PHP process.
	 *
	 * @since NEXT_VERSION
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_returns_false_when_core_function_absent(): void {
		$this->assertFalse( Client::is_available() );
	}

	/**
	 * Availability follows the builder's own support check.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_availability_follows_the_support_check(): void {
		$this->given_core_ai_client();

		$this->assertTrue( Client::is_available() );

		BuilderDouble::$supported = false;

		$this->assertFalse( Client::is_available() );
	}

	/**
	 * A support check that raises answers false rather than propagating.
	 *
	 * The SDK's own check catches only InvalidArgumentException, so anything else
	 * escapes it. An availability check that can throw is not an availability check.
	 * Both an Exception and an Error are covered, because narrowing the catch to
	 * `\Exception` would still pass the first.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider provide_throwables
	 * @param \Throwable $raised What the support check raises.
	 */
	public function test_a_raising_support_check_is_not_available( \Throwable $raised ): void {
		$this->given_core_ai_client();

		BuilderDouble::$supported = $raised;

		$this->assertFalse( Client::is_available() );
	}

	/**
	 * Throwables the support check might raise.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: \Throwable}>
	 */
	public static function provide_throwables(): array {
		return [
			'an exception' => [ new \RuntimeException( 'boom' ) ],
			'an error'     => [ new \TypeError( 'boom' ) ],
		];
	}

	/**
	 * A successful call hands back the result object untouched.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_successful_call_returns_the_result(): void {
		$this->given_core_ai_client();

		$result                = new \stdClass();
		BuilderDouble::$answer = $result;

		$this->assertSame( $result, Client::generate_image( 'a cat', 'gemini-x' ) );
		$this->assertSame( [ 'gemini-x' ], BuilderDouble::$models );
		// Two builders, not one: is_available() takes a bare one for the support
		// check, then the generate call takes one carrying the prompt.
		$this->assertSame( [ null, 'a cat' ], BuilderDouble::$prompts );
	}

	/**
	 * Without a model id the choice is left to core, and no preference is sent.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_no_model_id_leaves_the_choice_to_core(): void {
		$this->given_core_ai_client();

		$result                = new \stdClass();
		BuilderDouble::$answer = $result;

		$this->assertSame( $result, Client::generate_image( 'a cat' ) );
		$this->assertSame( [], BuilderDouble::$models );
	}

	/**
	 * An unavailable site is refused before any prompt is built.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_unavailable_site_is_refused(): void {
		$this->given_core_ai_client();

		BuilderDouble::$supported = false;

		$refusal = $this->refusal( static fn() => Client::generate_image( 'a cat', 'gemini-x' ) );

		$this->assertSame( 'ai_client_unavailable', $refusal['code'] );
		$this->assertSame( 422, $refusal['status'] );
		$this->assertFalse( $refusal['retryable'] );
		$this->assertSame( 'wp_ai', $refusal['provider'] );
		// Only the support check's bare builder, so no prompt was built to be sent.
		$this->assertSame( [ null ], BuilderDouble::$prompts );
	}

	/**
	 * Core's prompt errors become Plume's, and core's words are left behind.
	 *
	 * Core's message is a developer string that can carry a model id, a URL or prompt
	 * text, so each case asserts the leaked fragment is absent, not merely that some
	 * message exists. Retryability is asserted on every case too: it comes from the
	 * status alone, and the owner's kill switch arrives from core as a 503.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider provide_core_errors
	 * @param string       $core_code      Code core raised.
	 * @param string       $core_message   Core's message, which must not be passed on.
	 * @param array<mixed> $data           The WP_Error data.
	 * @param string       $leak           Fragment of core's message that must not appear.
	 * @param string       $want_code      Code Plume should raise.
	 * @param int          $want_status    Status Plume should carry.
	 * @param bool         $want_retryable Whether re-sending the prompt is allowed.
	 */
	public function test_core_errors_are_mapped_without_their_text(
		string $core_code,
		string $core_message,
		array $data,
		string $leak,
		string $want_code,
		int $want_status,
		bool $want_retryable
	): void {
		$this->given_core_ai_client();

		BuilderDouble::$answer = new \WP_Error( $core_code, $core_message, $data );

		$refusal = $this->refusal( static fn() => Client::generate_image( 'a cat', 'gemini-x' ) );

		$this->assertSame( $want_code, $refusal['code'] );
		$this->assertSame( $want_status, $refusal['status'] );
		$this->assertSame( $want_retryable, $refusal['retryable'] );
		$this->assertStringNotContainsString( $leak, $refusal['message'] );
	}

	/**
	 * Every code core's exception_to_wp_error() can raise, plus the kill switch.
	 *
	 * Read from `class-wp-ai-client-prompt-builder.php` in the WordPress 7.0 and 7.1
	 * trees, which are identical in this method.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: string, 1: string, 2: array<mixed>, 3: string, 4: string, 5: int, 6: bool}>
	 */
	public static function provide_core_errors(): array {
		// Columns: core's code, core's message, the WP_Error data, the fragment of that
		// message which must not survive, Plume's code, Plume's status, retryable.
		return [
			'the kill switch'               => [ 'prompt_prevented', 'Prompt execution was prevented by a filter.', [ 'status' => 503 ], 'prevented by a filter', 'provider_unavailable', 403, false ],
			'a network failure'             => [ 'prompt_network_error', 'Connection to api.example.com refused', [ 'status' => 503 ], 'api.example.com', 'http_request_failed', 503, true ],
			'an upstream 4xx'               => [ 'prompt_client_error', 'model gpt-whatever is not available to your key', [ 'status' => 404 ], 'gpt-whatever', 'prompt_client_error', 404, false ],
			'an upstream 5xx'               => [ 'prompt_upstream_server_error', 'provider returned 502 from https://api.example.com/v1/images', [ 'status' => 502 ], 'api.example.com', 'prompt_upstream_server_error', 502, true ],
			'a token limit'                 => [ 'prompt_token_limit_reached', 'prompt of 9000 tokens exceeds the limit', [ 'status' => 400 ], '9000 tokens', 'prompt_token_limit_reached', 400, false ],
			'a bad argument'                => [ 'prompt_invalid_argument', 'aspect ratio 21:9 is not one of 1:1, 16:9', [ 'status' => 400 ], '21:9', 'prompt_invalid_argument', 400, false ],
			'anything else'                 => [ 'prompt_builder_error', 'unexpected', [ 'status' => 500 ], 'unexpected', 'prompt_builder_error', 500, true ],
			'no status in the data'         => [ 'prompt_builder_error', 'unexpected', [], 'unexpected', 'prompt_builder_error', 0, false ],
			'a status outside 4xx-5xx'      => [ 'prompt_builder_error', 'unexpected', [ 'status' => 200 ], 'unexpected', 'prompt_builder_error', 0, false ],
			'a status that is not a number' => [ 'prompt_builder_error', 'unexpected', [ 'status' => 'nonsense' ], 'unexpected', 'prompt_builder_error', 0, false ],
			'a code that is not core\'s'     => [ 'something_from_a_filter', 'unexpected', [ 'status' => 500 ], 'unexpected', 'prompt_builder_error', 500, true ],
		];
	}

	/**
	 * A raw throwable from the SDK is caught, final, and its message dropped.
	 *
	 * Core's wrapper catches `Exception` to build its WP_Error, so what reaches here is
	 * an `Error`: a broken integration, and its message is not Plume's to show.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_raw_throwable_does_not_reach_the_caller(): void {
		$this->given_core_ai_client();

		BuilderDouble::$answer = new \RuntimeException( 'SDK internals: key sk-abc123' );

		$refusal = $this->refusal( static fn() => Client::generate_image( 'a cat', 'gemini-x' ) );

		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertStringNotContainsString( 'sk-abc123', $refusal['message'] );
		// The provider may already have answered and charged, so a retry would be
		// billed again for a fault no retry can fix.
		$this->assertFalse( $refusal['retryable'] );
	}

	/**
	 * An answer that is not an object is refused rather than handed on.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_non_object_answer_is_refused(): void {
		$this->given_core_ai_client();

		BuilderDouble::$answer = 'not an object';

		$refusal = $this->refusal( static fn() => Client::generate_image( 'a cat', 'gemini-x' ) );

		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertFalse( $refusal['retryable'] );
	}

	/**
	 * A pre-7.0 install has no wrapper function, so nothing is asked and nothing is named.
	 *
	 * Separate process for the reason given above.
	 *
	 * @since NEXT_VERSION
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_configured_is_false_without_the_core_function(): void {
		$this->assertFalse( Client::provider_configured( 'openai' ) );
	}

	/**
	 * Core's wrapper without the SDK class (another plugin's half-load) answers false.
	 *
	 * Separate process, so the class stays undefined for every other test.
	 *
	 * @since NEXT_VERSION
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_configured_is_false_without_the_sdk_class(): void {
		$this->given_core_ai_client();

		$this->assertFalse( Client::provider_configured( 'openai' ) );
	}

	/**
	 * With the SDK class present, Plume passes the connector id straight through and
	 * answers with the SDK's own yes or no.
	 *
	 * The class is a stand-in aliased in this process only. What the real SDK answers was
	 * checked against WordPress 7.0's own source before merge (output on the pull request);
	 * this pins Plume's side of the call.
	 *
	 * @since NEXT_VERSION
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_configured_passes_the_id_to_the_sdk(): void {
		$this->given_core_ai_client();
		class_alias( SdkDouble::class, 'WordPress\\AiClient\\AiClient' );
		SdkDouble::$answer = true;

		$this->assertTrue( Client::provider_configured( 'openai' ) );
		$this->assertSame( [ 'openai' ], SdkDouble::$asked );

		SdkDouble::$answer = false;

		$this->assertFalse( Client::provider_configured( 'google' ) );
	}

	/**
	 * An SDK that raises answers false, and never propagates.
	 *
	 * @since NEXT_VERSION
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_configured_swallows_an_sdk_failure(): void {
		$this->given_core_ai_client();
		class_alias( SdkDouble::class, 'WordPress\\AiClient\\AiClient' );
		SdkDouble::$answer = new \RuntimeException( 'provider exploded' );

		$this->assertFalse( Client::provider_configured( 'openai' ) );
	}

	private const TOOLS = [ [ 'name' => 'x', 'parameters' => [] ] ];

	private const REUSE = [ 'cache_control' => [ 'type' => 'ephemeral' ] ];

	private function converse( array|string $model = '', array $messages = [ [ 'role' => 'user', 'content' => 'Hi' ] ], array $tools = [], string $provider = '' ): object {
		return Client::generate_conversation( $messages, $tools, 'Sys', 8192, 0, $model, $provider );
	}

	/** @dataProvider provide_reuse_requests */
	public function test_reuse_is_asked_only_of_claude_with_tools( array|string $model, string $provider, array $tools, ?array $want ): void {
		$this->given_core_ai_client();
		SdkDoubles::install();
		BuilderDouble::$answer = new \stdClass();

		$this->converse( $model, tools: $tools, provider: $provider );

		$this->assertSame( [ $want ], BuilderDouble::$sent );
	}

	public static function provide_reuse_requests(): array {
		return [
			'Claude pinned by name' => [ '', 'anthropic', self::TOOLS, self::REUSE ],
			'Claude pinned by pair' => [ [ 'anthropic', 'claude-x' ], '', self::TOOLS, self::REUSE ],
			'no tools'              => [ '', 'anthropic', [], null ],
			'another provider'      => [ '', 'google', self::TOOLS, null ],
			'no pinned provider'    => [ 'gpt-x', '', self::TOOLS, null ],
		];
	}

	public function test_one_shot_text_never_asks_for_reuse(): void {
		$this->given_core_ai_client();
		SdkDoubles::install();
		BuilderDouble::$answer = new \stdClass();

		Client::generate_text( 'Hi', 'Sys', 100, 0, '', 'anthropic' );

		$this->assertSame( [ null ], BuilderDouble::$sent );
	}

	/** @dataProvider provide_reuse_refusals */
	public function test_a_refused_reuse_option_is_dropped_and_the_prompt_sent_once_more( string $code ): void {
		$this->given_core_ai_client();
		SdkDoubles::install();
		$result                 = new \stdClass();
		BuilderDouble::$answers = [ new \WP_Error( $code, 'cache_control: not permitted', [ 'status' => 400 ] ), $result ];

		$this->assertSame( $result, $this->converse( tools: self::TOOLS, provider: 'anthropic' ) );
		$this->assertSame( [ self::REUSE, null ], BuilderDouble::$sent );
	}

	public static function provide_reuse_refusals(): array {
		return [
			'Claude refused it'       => [ 'prompt_client_error' ],
			'the plugin already sets' => [ 'prompt_invalid_argument' ],
		];
	}

	public function test_a_second_refusal_is_reported_rather_than_sent_again(): void {
		$this->given_core_ai_client();
		SdkDoubles::install();
		BuilderDouble::$answer = new \WP_Error( 'prompt_client_error', 'cache_control: not permitted', [ 'status' => 400 ] );

		$refusal = $this->refusal( fn() => $this->converse( tools: self::TOOLS, provider: 'anthropic' ) );

		$this->assertSame( 400, $refusal['status'] );
		$this->assertSame( [ self::REUSE, null ], BuilderDouble::$sent );
	}

	/** @dataProvider provide_final_errors */
	public function test_any_other_error_is_not_sent_again( string $code, string $message, int $status ): void {
		$this->given_core_ai_client();
		SdkDoubles::install();
		BuilderDouble::$answer = new \WP_Error( $code, $message, [ 'status' => $status ] );

		$this->refusal( fn() => $this->converse( tools: self::TOOLS, provider: 'anthropic' ) );

		$this->assertCount( 1, BuilderDouble::$sent );
	}

	public static function provide_final_errors(): array {
		return [
			'a token limit, even naming it' => [ 'prompt_token_limit_reached', 'cache_control', 400 ],
			'a 400 about something else'    => [ 'prompt_client_error', 'Your balance is too low', 400 ],
			'a server error'                => [ 'prompt_upstream_server_error', 'Overloaded', 500 ],
			'a network error'               => [ 'prompt_network_error', 'Timed out', 503 ],
		];
	}

	/**
	 * An SDK without `ModelConfig` sends the request without the option.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_without_model_config_the_prompt_goes_out_as_before(): void {
		$this->given_core_ai_client();
		SdkDoubles::install( false );
		BuilderDouble::$answer = new \stdClass();

		$this->converse( tools: self::TOOLS, provider: 'anthropic' );

		$this->assertSame( [ null ], BuilderDouble::$sent );
	}

	public function test_a_follow_up_names_the_provider_as_well_as_the_model(): void {
		$this->given_core_ai_client();
		SdkDoubles::install();
		BuilderDouble::$answer = new \stdClass();

		$this->converse( [ 'google', 'gemini-x' ], tools: [ [ 'name' => 'x', 'parameters' => [] ] ] );

		$this->assertSame( [ 'google' ], BuilderDouble::$calls['using_provider'] );
		$this->assertSame( [ [ 'google', 'gemini-x' ] ], BuilderDouble::$models );
		$this->assertCount( 1, BuilderDouble::$calls['using_function_declarations'] );
		$this->assertSame( [ 'Sys' ], BuilderDouble::$calls['using_system_instruction'] );
		$this->assertSame( [ 8192 ], BuilderDouble::$calls['using_max_tokens'] );
		$this->assertArrayNotHasKey( 'using_temperature', BuilderDouble::$calls );
		$this->assertSame( [ 'user' ], array_map( static fn( $m ) => $m->toArray()['role'], BuilderDouble::$prompts[1] ) );
	}

	public function test_a_first_call_leaves_the_provider_to_core(): void {
		$this->given_core_ai_client();
		SdkDoubles::install();
		BuilderDouble::$answer = new \stdClass();

		$this->converse( 'gpt-x' );

		$this->assertSame( [ 'gpt-x' ], BuilderDouble::$models );
		$this->assertArrayNotHasKey( 'using_provider', BuilderDouble::$calls );
		$this->assertArrayNotHasKey( 'using_function_declarations', BuilderDouble::$calls );
	}

	/** @dataProvider provide_throwables */
	public function test_a_raw_conversation_throwable_is_replaced_and_final( \Throwable $raised ): void {
		$this->given_core_ai_client();
		SdkDoubles::install();
		BuilderDouble::$answer = $raised;

		$refusal = $this->refusal( fn() => $this->converse() );

		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertSame( 0, $refusal['status'] );
	}

	public function test_an_empty_history_is_refused_before_any_prompt(): void {
		$this->given_core_ai_client();
		SdkDoubles::install();

		$refusal = $this->refusal( fn() => $this->converse( messages: [ [ 'role' => 'user', 'content' => ' ' ] ] ) );

		$this->assertSame( 'ai_client_unsupported', $refusal['code'] );
		$this->assertSame( [], BuilderDouble::$prompts );
	}

	/**
	 * Without the SDK classes, converting the history fails before any request.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_failed_conversion_is_unsupported(): void {
		$this->given_core_ai_client();

		$refusal = $this->refusal( fn() => $this->converse() );

		$this->assertSame( 'ai_client_unsupported', $refusal['code'] );
		$this->assertSame( 422, $refusal['status'] );
		$this->assertSame( [], BuilderDouble::$prompts );
	}
}
