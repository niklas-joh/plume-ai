<?php
namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Providers\AbstractProvider;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\GeminiProvider;
use Plume\Providers\OpenAIProvider;
use Plume\Providers\ProviderException;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Proxy\SiteRegistration;
use Plume\Tests\Helpers\StreamingHttpFake;
use Plume\Tests\Helpers\WpdbStubFactory;

/**
 * Managed route: stream() through the Worker gives the same CompletionResponse as complete().
 *
 * The fixtures in tests/fixtures/streaming/managed are recorded from the Worker's own wire
 * output (see the README there). `.stream` is what the Worker sends for a streaming request
 * and `.json` is its `done` body, which is also what a JSON request returns.
 *
 * The `done` event is the result: for Gemini and OpenAI a reply with text and a tool call
 * streams text that `done` does not contain, and the response must follow `done`.
 */
class ManagedStreamParityTest extends TestCase {

	private const DIR = __DIR__ . '/../../fixtures/streaming/managed/';

	/** @var int $wpdb->query() calls (UsageTracker::log_usage()). */
	public int $queries = 0;

	/** @var array<int, string> update_option() keys. */
	private array $updated = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		// A successful managed call asks whether a region refusal is on record (RegionRefusal::clear_if_flagged()).
		Functions\when( 'get_transient' )->justReturn( false );
		$this->queries = 0;
		$this->updated = [];
		$test          = $this;
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'test-token' : $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $key ) use ( $test ): bool {
				$test->updated[] = $key;
				return true;
			}
		);
		$this->worker_reports_streaming( true );
		global $wpdb;
		$wpdb = new class( $this ) extends \stdClass { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			public string $usermeta   = 'wp_usermeta';
			public int $rows_affected = 1;
			public function __construct( private ManagedStreamParityTest $test ) {}
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function query( string $sql ): int { ++$this->test->queries; return 1; }
		};
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Remember what the Worker said about streaming, for the free plan.
	 *
	 * @param bool $streaming Whether /v1/config said `streaming: true`.
	 */
	private function worker_reports_streaming( bool $streaming ): void {
		\Plume\Tiers\WorkerConfig::reset_memo();
		$stored = WorkerAnswers::remembered( 'free', [ 'streaming' => $streaming ], [ 'enabled_providers' => [ 'claude', 'openai', 'gemini' ] ] );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => match ( $key ) {
				SiteRegistration::OPTION_TOKEN => 'test-token',
				'plume_worker_config'          => $stored,
				default                        => $fallback,
			}
		);
	}

	public static function provider_for( string $fixture ): AbstractProvider {
		return match ( strtok( $fixture, '-' ) ) {
			'claude', 'internal', 'old' => new ClaudeProvider( '' ),
			'openai' => new OpenAIProvider( '' ),
			'gemini' => new GeminiProvider( '' ),
		};
	}

	private function request(): CompletionRequest {
		return new CompletionRequest( [ [ 'role' => 'user', 'content' => 'Hello' ] ], 'Be brief.', '', 0.7, 1024, [ 'feature' => 'chat' ] );
	}

	private function fixture( string $name ): string {
		return (string) file_get_contents( self::DIR . $name );
	}

	/**
	 * complete() over the JSON body.
	 */
	private function complete( string $fixture, ?array &$sent = null ): CompletionResponse {
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( $fixture, &$sent ) {
				$sent = json_decode( $args['body'], true );
				return [ 'response' => [ 'code' => 200 ], 'body' => $this->fixture( $fixture . '.json' ) ];
			}
		);
		return self::provider_for( $fixture )->complete( $this->request() );
	}

	public static function fixtures(): array {
		$cases = [];
		foreach ( [ 'claude-text', 'claude-text-and-tool', 'claude-cache-hit', 'openai-text', 'openai-text-and-tool', 'gemini-text', 'gemini-tool', 'gemini-text-and-tool', 'old-worker-json' ] as $fixture ) {
			foreach ( [ 'whole' => [], '7-byte' => [ 7 ], 'random' => 1044 ] as $label => $chunks ) {
				$cases[ "{$fixture} / {$label}" ] = [ $fixture, $chunks ];
			}
		}
		return $cases;
	}

	/**
	 * @dataProvider fixtures
	 * @param string         $fixture Fixture name.
	 * @param array<int>|int $chunks  Network chunking.
	 */
	public function test_stream_equals_complete( string $fixture, array|int $chunks ): void {
		$expected = $this->complete( $fixture );

		$fake   = StreamingHttpFake::install( $this->fixture( $fixture . '.stream' ), $chunks );
		$events = [];
		$actual = self::provider_for( $fixture )->stream( $this->request(), function ( StreamEvent $e ) use ( &$events ): void { $events[] = $e; } );

		$this->assertSame( 1, $fake->calls, 'One Worker request, no retry.' );
		$this->assertFalse( $actual->partial );
		$this->assertEquals( $expected, $actual, 'The whole CompletionResponse, raw included.' );
		$this->assertSame( $expected->credits_charged, $actual->credits_charged );
		$this->assertSame( 0, $this->queries, 'Chat credits are logged once, by the controller.' );
		if ( 'old-worker-json' === $fixture ) {
			$this->assertSame( [], $events, 'A JSON reply has no events.' );
		}
	}

	/**
	 * @dataProvider providers
	 * @param string $fixture A fixture naming the provider.
	 */
	public function test_stream_sends_the_same_body_as_complete_plus_the_stream_field( string $fixture ): void {
		$sent_complete = null;
		$this->complete( $fixture, $sent_complete );

		$fake = StreamingHttpFake::install( $this->fixture( $fixture . '.stream' ) );
		self::provider_for( $fixture )->stream( $this->request(), fn() => null );
		$sent_stream = json_decode( $fake->requests[0]['args']['body'], true );

		$this->assertArrayNotHasKey( 'stream', $sent_complete );
		$this->assertTrue( $sent_stream['stream'] );
		unset( $sent_stream['stream'] );
		$this->assertSame( $sent_complete, $sent_stream );
	}

	/**
	 * Gemini and OpenAI stream text before a tool call, but done.content is empty: the response
	 * follows done. Claude keeps its first text block.
	 *
	 * @dataProvider text_and_tool_fixtures
	 * @param string $fixture Fixture name.
	 * @param string $content Expected response content.
	 */
	public function test_done_decides_the_result_when_text_is_streamed_next_to_a_tool_call( string $fixture, string $content ): void {
		StreamingHttpFake::install( $this->fixture( $fixture . '.stream' ), [ 11 ] );
		$preview = '';
		$tools   = [];

		$actual = self::provider_for( $fixture )->stream(
			$this->request(),
			function ( StreamEvent $e ) use ( &$preview, &$tools ): void {
				if ( StreamEvent::TEXT_DELTA === $e->kind ) {
					$preview .= $e->text;
				} elseif ( StreamEvent::TOOL_START === $e->kind ) {
					$tools[] = $e->name;
				}
			}
		);

		$this->assertSame( 'Let me look that post up.', $preview, 'The text was shown as a preview.' );
		$this->assertSame( $content, $actual->content );
		$this->assertTrue( $actual->is_tool_call() );
		$this->assertSame( 'get_post_content', $actual->tool_call['name'] );
		$this->assertSame( [ 'post_id' => 7 ], $actual->tool_call['arguments'] );
		$this->assertSame( [ 'get_post_content' ], $tools );
		$this->assertSame( $content, $actual->raw['content'] );
		$this->assertEquals( $this->complete( $fixture ), $actual );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function text_and_tool_fixtures(): array {
		return [
			'gemini drops the text' => [ 'gemini-text-and-tool', '' ],
			'openai drops the text' => [ 'openai-text-and-tool', '' ],
			'claude keeps the text' => [ 'claude-text-and-tool', 'Let me look that post up.' ],
		];
	}

	public function test_a_cache_hit_keeps_its_token_counts_and_credits(): void {
		StreamingHttpFake::install( $this->fixture( 'claude-cache-hit.stream' ) );

		$actual = self::provider_for( 'claude-cache-hit' )->stream( $this->request(), fn() => null );

		$this->assertSame( 2000, $actual->cache_read_tokens );
		$this->assertSame( 0, $actual->cache_write_tokens );
		$this->assertSame( 1, $actual->credits_charged );
		$this->assertSame( 2, $actual->raw['credits_used'] );
	}

	// ── Errors ────────────────────────────────────────────────────────────────

	/**
	 * @dataProvider midstream_errors
	 * @param string $fixture  Fixture name.
	 * @param string $expected Expected error code.
	 */
	public function test_a_midstream_error_is_a_provider_exception_and_is_never_retried( string $fixture, string $expected ): void {
		$fake   = StreamingHttpFake::install( $this->fixture( $fixture . '.stream' ) );
		$events = [];

		try {
			self::provider_for( $fixture )->stream( $this->request(), function ( StreamEvent $e ) use ( &$events ): void { $events[] = $e; } );
			$this->fail( 'Expected a ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( $expected, $e->get_error_code() );
			$this->assertSame( 'claude', $e->get_provider() );
		}

		$this->assertSame( 1, $fake->calls, 'A started stream is not replayed (it would bill twice).' );
		$this->assertNotEmpty( $events );
		$this->assertSame( 0, $this->queries );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function midstream_errors(): array {
		return [
			'provider_unavailable' => [ 'claude-error-midstream', 'provider_unavailable' ],
			'internal_error'       => [ 'internal-error-midstream', 'service_error' ],
		];
	}

	// ── Stop ──────────────────────────────────────────────────────────────────

	public function test_a_stop_gives_a_partial_response_with_estimated_credits(): void {
		$wire = array_map( fn( string $e ) => $e . "\n\n", array_filter( explode( "\n\n", $this->fixture( 'claude-cancelled.stream' ) ) ) );
		$fake = StreamingHttpFake::install( implode( '', $wire ), array_map( 'strlen', $wire ) );
		$seen = 0;
		$text = '';
		$control = new StreamControl( function () use ( &$seen ): bool { return $seen >= 4; } );

		$actual = self::provider_for( 'claude-cancelled' )->stream(
			$this->request(),
			function ( StreamEvent $e ) use ( &$seen, &$text ): void {
				++$seen;
				if ( StreamEvent::TEXT_DELTA === $e->kind ) {
					$text .= $e->text;
				}
			},
			$control
		);

		$this->assertSame( 1, $fake->calls, 'A stopped stream is not retried.' );
		$this->assertTrue( $actual->partial );
		$this->assertSame( 'Let me check ', $actual->content );
		$this->assertSame( $text, $actual->content );
		$this->assertNull( $actual->tool_call, 'A tool call cut off mid-arguments is dropped.' );
		$this->assertSame( 2, $actual->credits_charged, 'The last credits estimate; tokens and credits are estimates.' );
		$this->assertSame( 1200, $actual->prompt_tokens );
		$this->assertSame( 'claude-haiku-4-5-20251001', $actual->model );
		$this->assertSame( 0, $this->queries );
		$this->assertSame( [], $this->updated, 'Nothing is recorded locally for a partial reply.' );
	}

	// ── Gate ──────────────────────────────────────────────────────────────────

	/**
	 * @dataProvider providers
	 * @param string $fixture A fixture naming the provider.
	 */
	public function test_a_worker_that_does_not_report_streaming_never_sees_the_stream_field( string $fixture ): void {
		$this->worker_reports_streaming( false );
		$sent = [];
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$sent, $fixture ) {
				$sent[] = $args['body'];
				return [ 'response' => [ 'code' => 200 ], 'body' => $this->fixture( $fixture . '.json' ) ];
			}
		);

		$provider = self::provider_for( $fixture );
		$events   = [];
		$actual   = $provider->stream( $this->request(), function ( StreamEvent $e ) use ( &$events ): void { $events[] = $e; } );

		$this->assertFalse( $provider->supports_streaming() );
		$this->assertCount( 1, $sent, 'One plain JSON request.' );
		$this->assertStringNotContainsString( 'stream', $sent[0] );
		$this->assertEquals( $this->complete( $fixture ), $actual );
		$this->assertNotEmpty( $events, 'The completion is still delivered as events, in one burst.' );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function providers(): array {
		return [
			'claude' => [ 'claude-text' ],
			'openai' => [ 'openai-text' ],
			'gemini' => [ 'gemini-text' ],
		];
	}

	/**
	 * @dataProvider providers
	 * @param string $fixture A fixture naming the provider.
	 */
	public function test_supports_streaming_follows_the_worker_flag( string $fixture ): void {
		$this->assertTrue( self::provider_for( $fixture )->supports_streaming() );

		$this->worker_reports_streaming( false );
		$this->assertFalse( self::provider_for( $fixture )->supports_streaming() );
	}

	public function test_a_cold_cache_asks_the_worker_once_and_a_failed_fetch_keeps_it_off(): void {
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'test-token' : $fallback );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\expect( 'wp_remote_get' )->once()->andReturn( new \WP_Error( 'http_request_failed', 'timeout' ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		\Plume\Tiers\WorkerConfig::reset_memo();

		$provider = new ClaudeProvider( '' );

		$this->assertFalse( $provider->supports_streaming() );
		$this->assertFalse( $provider->supports_streaming(), 'The per-request memo answers the second call.' );
	}

	public function test_a_cached_streaming_false_costs_no_config_fetch(): void {
		$this->worker_reports_streaming( false );
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertFalse( ( new ClaudeProvider( '' ) )->supports_streaming() );
	}
}
