<?php
namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\AbstractProvider;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\GeminiProvider;
use Plume\Providers\GeneratedImage;
use Plume\Providers\HttpTimeout;
use Plume\Providers\OllamaProvider;
use Plume\Providers\OpenAIProvider;
use Plume\Providers\ProviderException;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Telemetry\ErrorCodes;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\FakeClock;
use Plume\Tests\Helpers\StreamingHttpFake;
use Plume\Tests\Helpers\TelemetryHarness;
use Plume\Tests\Helpers\TestImages;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;
use Plume\Tiers\WorkerConfig;

/**
 * Stop, idle, error, retry and managed-route behaviour of provider streaming.
 */
class StreamingProviderTest extends TestCase {

	private const DIR = __DIR__ . '/../../fixtures/streaming/';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		WorkerAnswers::unreachable();
		// A successful managed call asks whether a region refusal is on record (RegionRefusal::clear_if_flagged()).
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\stubs( [ '__' => fn( $s ) => $s ] );
	}

	protected function tearDown(): void { Telemetry::reset(); Monkey\tearDown(); parent::tearDown(); }

	private function fixture( string $name ): string {
		return (string) file_get_contents( self::DIR . $name );
	}

	private function request( int $timeout = 0 ): CompletionRequest {
		return new CompletionRequest( [ [ 'role' => 'user', 'content' => 'Hello' ] ], '', '', 0.7, 1024, [ 'feature' => 'chat' ], [], $timeout );
	}

	// ── Stop ──────────────────────────────────────────────────────────────────

	public function test_stop_returns_a_partial_response_with_the_text_so_far(): void {
		$fake    = StreamingHttpFake::install( $this->fixture( 'claude-text.stream' ), [ 7 ] );
		$text    = '';
		$control = new StreamControl( function () use ( &$text ): bool { return '' !== $text; } );
		$res     = ( new ClaudeProvider( 'sk' ) )->stream(
			$this->request(),
			function ( StreamEvent $e ) use ( &$text ): void {
				if ( StreamEvent::TEXT_DELTA === $e->kind ) {
					$text .= $e->text;
				}
			},
			$control
		);
		$this->assertTrue( $res->partial );
		$this->assertSame( 'Hello', $text );
		$this->assertSame( $text, $res->content );
		$this->assertNull( $res->tool_call );
		$this->assertSame( 1, $fake->calls );
	}

	public function test_stop_takes_effect_at_the_next_tick_and_no_further_chunk_is_fed(): void {
		$bytes   = $this->fixture( 'openai-text.stream' );
		$fake    = StreamingHttpFake::install( $bytes, [ 40 ] );
		$control = new StreamControl();
		$fed     = 0;
		( new OpenAIProvider( 'sk' ) )->stream(
			$this->request(),
			function () use ( $control, &$fed, $fake ): void {
				$fed = $fake->delivered + 1;
				$control->request_stop();
			},
			$control
		);
		$this->assertSame( 1, end( $fake->tick_results ) );
		$this->assertSame( $fed, $fake->delivered, 'No chunk after the stop tick' );
		$this->assertLessThan( count( StreamingHttpFake::split( $bytes, [ 40 ] ) ), $fake->delivered );
	}

	public function test_stop_drops_an_open_tool_block_without_throwing(): void {
		StreamingHttpFake::install( $this->fixture( 'claude-tool-eager.stream' ), [ 11 ] );
		$args    = '';
		$control = new StreamControl( function () use ( &$args ): bool { return str_contains( $args, 'It is' ); } );
		$res     = ( new ClaudeProvider( 'sk' ) )->stream(
			$this->request(),
			function ( StreamEvent $e ) use ( &$args ): void {
				if ( StreamEvent::TOOL_ARGS_DELTA === $e->kind ) {
					$args .= $e->text;
				}
			},
			$control
		);
		$this->assertTrue( $res->partial );
		$this->assertNull( $res->tool_call );
		$this->assertSame( "Okay, let's check the weather for San Francisco, CA:", $res->content );
		$this->assertCount( 1, $res->raw['content'] );
	}

	public function test_stop_records_one_ok_ai_request(): void {
		$h = TelemetryHarness::install();
		$h->consent_yes();
		StreamingHttpFake::install( $this->fixture( 'ollama-text.stream' ), [ 30 ], 200, [], false );
		$control = new StreamControl();
		$res     = ( new OllamaProvider() )->stream( $this->request(), fn() => $control->request_stop(), $control );
		$this->assertTrue( $res->partial );
		$queue = $h->flush();
		$this->assertCount( 1, $queue );
		$this->assertSame( 'ok', $queue[0]['outcome'] );
		$this->assertSame( 1, $queue[0]['attempts'] );
	}

	// ── Idle and transport ───────────────────────────────────────────────────

	public function test_idle_timeout_throws_request_timeout(): void {
		// The clock jumps 1.05 s between chunks, past the 1 s idle timeout.
		StreamingHttpFake::install( $this->fixture( 'ollama-text.stream' ), [ 30 ], 200, [ 1 => 1 ] );
		$control = new StreamControl( null, null );
		try {
			( new OllamaProvider() )->stream( $this->request( 1 ), fn() => FakeClock::sleep( 1_050_000 ), $control );
			$this->fail( 'Expected exception.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( HttpTimeout::ERROR_CODE, $e->get_error_code() );
			$this->assertSame( 'timeout', ErrorCodes::normalise( $e ) );
		}
	}

	public function test_on_event_throw_is_rethrown_after_one_http_call(): void {
		$fake = StreamingHttpFake::install( $this->fixture( 'claude-text.stream' ), [ 9 ] );
		$boom = new \RuntimeException( 'caller failed' );
		try {
			( new ClaudeProvider( 'sk' ) )->stream( $this->request(), function () use ( $boom ): void { throw $boom; } );
			$this->fail( 'Expected exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( $boom, $e );
		}
		$this->assertSame( 1, $fake->calls );
	}

	public function test_network_error_before_streaming_maps_like_complete(): void {
		StreamingHttpFake::install( 'x' );
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ) );
		try {
			( new OpenAIProvider( 'sk' ) )->stream( $this->request(), fn() => null );
			$this->fail( 'Expected exception.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'http_request_failed', $e->get_error_code() );
		}
	}

	// ── Errors and retry ─────────────────────────────────────────────────────

	/**
	 * @dataProvider claude_midstream_errors
	 */
	public function test_claude_mid_stream_error_is_never_retried( string $type, int $status ): void {
		$bytes = str_replace( 'overloaded_error', $type, $this->fixture( 'claude-error-midstream.stream' ) );
		$fake  = StreamingHttpFake::install( $bytes, [ 13 ] );
		try {
			( new ClaudeProvider( 'sk' ) )->stream( $this->request(), fn() => null );
			$this->fail( 'Expected exception.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'stream_error', $e->get_error_code() );
			$this->assertSame( $status, $e->get_http_status() );
			$this->assertSame( $type, $e->get_raw_response()['error']['type'] );
		}
		$this->assertSame( 1, $fake->calls );
	}

	public static function claude_midstream_errors(): array {
		return [
			'overloaded (529)' => [ 'overloaded_error', 529 ],
			'api_error (500)'  => [ 'api_error', 500 ],
			'rate limit (429)' => [ 'rate_limit_error', 429 ],
		];
	}

	public function test_openai_role_only_chunk_commits_so_a_500_frame_is_not_retried(): void {
		$fake   = StreamingHttpFake::install( $this->fixture( 'openai-role-then-500.stream' ) );
		$events = 0;
		try {
			( new OpenAIProvider( 'sk' ) )->stream( $this->request(), function () use ( &$events ): void { ++$events; } );
			$this->fail( 'Expected exception.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 500, $e->get_http_status() );
			$this->assertTrue( $e->is_retryable(), 'Retryable by status alone' );
		}
		$this->assertSame( 0, $events );
		$this->assertSame( 1, $fake->calls );
	}

	public function test_a_500_frame_before_any_protocol_frame_is_retried(): void {
		$error = "data: {\"error\":{\"message\":\"Sorry\",\"type\":\"server_error\",\"param\":null,\"code\":null}}\n\n";
		$fake  = StreamingHttpFake::install( $error );
		$fake->then( $this->fixture( 'openai-text.stream' ) );
		$res = ( new OpenAIProvider( 'sk' ) )->stream( $this->request(), fn() => null );
		$this->assertSame( 2, $fake->calls );
		$this->assertSame( 'Hello café 😀!', $res->content );
	}

	public function test_http_429_error_body_is_retried_then_succeeds(): void {
		$fake = StreamingHttpFake::install( '{"type":"error","error":{"type":"rate_limit_error","message":"Slow down"}}', [], 429 );
		$fake->then( $this->fixture( 'claude-text.stream' ), [ 7 ] );
		$res = ( new ClaudeProvider( 'sk' ) )->stream( $this->request(), fn() => null );
		$this->assertSame( 2, $fake->calls );
		$this->assertSame( 'Hello café 😀!', $res->content );
	}

	public function test_ollama_error_body_throws_its_message(): void {
		$fake = StreamingHttpFake::install( $this->fixture( 'ollama-error.stream' ), [], 404 );
		try {
			( new OllamaProvider() )->stream( $this->request(), fn() => null );
			$this->fail( 'Expected exception.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( "model 'x' not found", $e->getMessage() );
			$this->assertSame( 404, $e->get_http_status() );
		}
		$this->assertSame( 1, $fake->calls );
	}

	public function test_invalid_tool_json_throws_tool_input_invalid_once(): void {
		$bytes = str_replace( '.\"}"', '.\""', $this->fixture( 'claude-tool-eager.stream' ) );
		$this->assertNotSame( $this->fixture( 'claude-tool-eager.stream' ), $bytes );
		$fake = StreamingHttpFake::install( $bytes, [ 7 ] );
		try {
			( new ClaudeProvider( 'sk' ) )->stream( $this->request(), fn() => null );
			$this->fail( 'Expected exception.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'tool_input_invalid', $e->get_error_code() );
			$this->assertSame( 'invalid_response', ErrorCodes::normalise( $e ) );
			$this->assertSame( [ 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'name' => 'chat_response' ], $e->get_raw_response() );
		}
		$this->assertSame( 1, $fake->calls );
	}

	/**
	 * @dataProvider retry_guards
	 */
	public function test_retry_guard( string $before_throw, int $expected_calls ): void {
		$provider = $this->scripted_stream_provider( $before_throw );
		try {
			$provider->stream( $this->request(), fn() => null, new StreamControl() );
		} catch ( ProviderException $e ) {
			$this->assertSame( 429, $e->get_http_status() );
		}
		$this->assertSame( $expected_calls, $provider->calls );
	}

	public static function retry_guards(): array {
		return [
			'nothing happened: retried' => [ 'none', 2 ],
			'stopped: not retried'      => [ 'stop', 1 ],
			'committed: not retried'    => [ 'commit', 1 ],
			'emitted: not retried'      => [ 'emit', 1 ],
		];
	}

	private function scripted_stream_provider( string $before_throw ): AbstractProvider {
		return new class( $before_throw ) extends AbstractProvider {
			public int $calls = 0;
			public function __construct( private string $mode ) {}
			public function get_slug(): string          { return 'test'; }
			public function get_models(): array         { return []; }
			public function get_default_model(): string { return 'm'; }
			public function is_available(): bool        { return true; }
			protected function do_generate_image( string $p, array $o ): GeneratedImage { return TestImages::png(); }
			protected function do_complete( CompletionRequest $r ): CompletionResponse { return new CompletionResponse( 'ok', 'm', 1, 1 ); }
			protected function do_stream( CompletionRequest $r, callable $on_event, ?StreamControl $control ): CompletionResponse {
				if ( 1 < ++$this->calls ) {
					return new CompletionResponse( 'ok', 'm', 1, 1 );
				}
				match ( $this->mode ) {
					'stop'   => $control->request_stop(),
					'commit' => $this->mark_stream_committed(),
					'emit'   => $on_event( StreamEvent::text_delta( 'x' ) ),
					default  => null,
				};
				throw new ProviderException( 'slow down', 'test', 429 );
			}
		};
	}

	// ── Managed route, capability, telemetry ─────────────────────────────────

	private function stub_proxy( array $result ): void {
		global $wpdb;
		$wpdb = new class extends \stdClass {
			public string $usermeta      = 'wp_usermeta';
			public int    $rows_affected = 1;
			public string $prefix        = 'wp_';
			public function insert(): int { return 1; }
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function query( string $sql ): int { return 1; }
		};
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		// A Worker that does not report streaming: the managed route falls back to one burst.
		self::worker( false, 'mock-site-token' );
		Functions\when( 'wp_remote_post' )->justReturn( [ 'response' => [ 'code' => 200 ], 'body' => json_encode( $result ) ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v, $f = 0 ) => json_encode( $v, $f ) );
	}

	public function test_managed_route_streams_one_burst_of_the_complete_result(): void {
		$this->stub_proxy(
			[
				'content'    => 'Hi from the proxy',
				'usage'      => [ 'input_tokens' => 20, 'output_tokens' => 10 ],
				'tool_calls' => [ [ 'id' => 'toolu_01', 'name' => 'get_post_content', 'arguments' => [ 'post_id' => 42 ] ] ],
			]
		);
		$provider = new ClaudeProvider( '' );
		$this->assertFalse( $provider->supports_streaming() );
		$events   = [];
		$res      = $provider->stream( $this->request(), function ( StreamEvent $e ) use ( &$events ): void { $events[] = $e; } );
		$expected = $provider->complete( $this->request() );

		$this->assertEquals( $expected, $res );
		$this->assertSame( [ StreamEvent::USAGE, StreamEvent::TOOL_START, StreamEvent::TOOL_ARGS_DELTA, StreamEvent::TEXT_DELTA ], array_map( fn( $e ) => $e->kind, $events ) );
		$this->assertSame( [ 'input_tokens' => 20, 'output_tokens' => 10 ], $events[0]->usage );
		$this->assertSame( [ 0, 'toolu_01', 'get_post_content' ], [ $events[1]->index, $events[1]->id, $events[1]->name ] );
		$this->assertSame( '{"post_id":42}', $events[2]->text );
		$this->assertSame( 'Hi from the proxy', $events[3]->text );
	}

	/**
	 * Remember what the Worker said about streaming.
	 *
	 * @param bool   $streaming Whether it reported streaming.
	 * @param string $token     Site token; every other option read gets it too, as before.
	 */
	private static function worker( bool $streaming, string $token ): void {
		$stored = WorkerAnswers::remembered( 'free', [ 'streaming' => $streaming ], [ 'enabled_providers' => [ 'claude', 'openai', 'gemini' ] ] );
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => 'plume_worker_config' === $key ? $stored : $token );
	}

	public function test_supports_streaming_by_route(): void {
		$stored = WorkerAnswers::remembered( 'free', [ 'streaming' => false ] );
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => 'plume_worker_config' === $key ? $stored : $fallback );
		$curl = StreamingHttp::is_supported();
		$this->assertSame( $curl, ( new ClaudeProvider( 'sk' ) )->supports_streaming() );
		$this->assertSame( $curl, ( new OpenAIProvider( 'sk' ) )->supports_streaming() );
		$this->assertSame( $curl, ( new GeminiProvider( 'k' ) )->supports_streaming() );
		$this->assertSame( $curl, ( new OllamaProvider() )->supports_streaming() );
		$this->assertFalse( ( new ClaudeProvider( '' ) )->supports_streaming() );
		$this->assertFalse( ( new OpenAIProvider( '' ) )->supports_streaming() );
		$this->assertFalse( ( new GeminiProvider( '' ) )->supports_streaming() );

		// Keyless providers stream once the Worker reports it (and cURL is there).
		$streaming = WorkerAnswers::remembered( 'free', [ 'streaming' => true ], [ 'enabled_providers' => [ 'claude', 'openai', 'gemini' ] ] );
		Functions\when( 'get_option' )->alias(
			fn( $key, $fallback = false ) => match ( $key ) {
				'plume_site_token'    => 'mock-site-token',
				'plume_worker_config' => $streaming,
				default               => $fallback,
			}
		);
		WorkerConfig::reset_memo();
		$this->assertSame( $curl, ( new ClaudeProvider( '' ) )->supports_streaming() );
		$this->assertSame( $curl, ( new OpenAIProvider( '' ) )->supports_streaming() );
		$this->assertSame( $curl, ( new GeminiProvider( '' ) )->supports_streaming() );
	}

	public function test_stream_records_the_same_single_ai_request_as_complete(): void {
		$turn = '11111111-2222-4333-8444-555555555555';
		$req  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'Hello' ] ], '', '', 0.7, 1024, [ 'feature' => 'chat', 'turn_id' => $turn ] );

		$h = TelemetryHarness::install();
		$h->consent_yes();
		Functions\when( 'wp_remote_post' )->justReturn( [ 'response' => [ 'code' => 200 ], 'body' => $this->fixture( 'claude-text.json' ) ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		( new ClaudeProvider( 'sk' ) )->complete( $req );
		$complete_events = $h->flush();

		StreamingHttpFake::install( $this->fixture( 'claude-text.stream' ), [ 7 ], 200, [], false );
		( new ClaudeProvider( 'sk' ) )->stream( $req, fn() => null );
		$queue         = $h->flush(); // The queue is cumulative: [ complete, stream ].
		$stream_events = array_slice( $queue, 1 );

		$this->assertCount( 1, $complete_events );
		$this->assertCount( 2, $queue );
		// The two requests can fall in different seconds, so neither the time taken nor the time sent is compared.
		unset( $complete_events[0]['latency_ms'], $stream_events[0]['latency_ms'], $complete_events[0]['ts'], $stream_events[0]['ts'] );
		$this->assertSame( array_keys( $complete_events[0] ), array_keys( $stream_events[0] ) );
		$this->assertEquals( $complete_events[0], $stream_events[0] );
		$this->assertSame( 25, $stream_events[0]['input_tokens'] );
	}
}
