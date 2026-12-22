<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Tests\Helpers\StreamingHttpFake;
use Plume\Tests\Helpers\WpdbStubFactory;

/**
 * ProxyClient::chat_stream(): the request it sends, the errors it maps, and how it ends.
 */
class ProxyClientStreamTest extends TestCase {

	/** @var int Number of $wpdb->query() calls (UsageTracker::log_usage()). */
	private int $queries = 0;

	/** @var array<int, array{string, mixed}> update_option() calls. */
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
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'test-token' : $fallback
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( '__' )->alias( static fn( $s ) => $s );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) use ( $test ): bool {
				$test->updated[] = [ $key, $value ];
				return true;
			}
		);
		global $wpdb;
		$wpdb = new class( $this ) extends \stdClass { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			public string $usermeta      = 'wp_usermeta';
			public int $rows_affected    = 1;
			public function __construct( private ProxyClientStreamTest $test ) {}
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function query( string $sql ): int { $this->test->count_query(); return 1; }
		};
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Called by the $wpdb stub.
	 *
	 * @return void
	 */
	public function count_query(): void {
		++$this->queries;
	}

	/**
	 * Encode Worker events as an SSE body.
	 *
	 * @param array<int, array{string, array<string, mixed>}> $events Event name and data.
	 * @return string
	 */
	private static function sse( array $events ): string {
		$out = '';
		foreach ( $events as [ $name, $data ] ) {
			$out .= "event: {$name}\ndata: " . json_encode( $data ) . "\n\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		}
		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function done_body( array $extra = [] ): array {
		return array_merge(
			[
				'content'         => 'Hello',
				'usage'           => [ 'input_tokens' => 10, 'output_tokens' => 5 ],
				'credits_charged' => 3,
				'model'           => 'claude-haiku-4-5',
				'credits_used'    => 40,
				'credits_month'   => gmdate( 'Y-m' ),
			],
			$extra
		);
	}

	/**
	 * Run chat_stream() and collect its events.
	 *
	 * @param string             $feature Feature tag.
	 * @param StreamControl|null $control Stop control.
	 * @param array<int, mixed>  $events  Collected StreamEvents (by reference).
	 * @param int                $commits Times on_commit ran (by reference).
	 * @return array<string, mixed>|\WP_Error
	 */
	private function stream( string $feature = 'chat', ?StreamControl $control = null, array &$events = [], int &$commits = 0 ): array|\WP_Error {
		return ProxyClient::chat_stream(
			[ [ 'role' => 'user', 'content' => 'hi' ] ],
			$feature,
			[ 'model' => 'claude-haiku-4-5' ],
			'claude',
			static function ( StreamEvent $e ) use ( &$events ): void {
				$events[] = $e;
			},
			$control,
			static function () use ( &$commits ): void {
				++$commits;
			}
		);
	}

	// ── Request ───────────────────────────────────────────────────────────────

	public function test_it_sends_the_stream_field_and_asks_for_an_event_stream(): void {
		$fake = StreamingHttpFake::install( self::sse( [ [ 'done', self::done_body() ] ] ) );

		$this->stream();

		$args = $fake->requests[0]['args'];
		$this->assertStringEndsWith( '/v1/chat', $fake->requests[0]['url'] );
		$this->assertTrue( json_decode( $args['body'], true )['stream'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$this->assertSame( 'text/event-stream', $args['headers']['Accept'] );
		$this->assertSame( 'application/json', $args['headers']['Content-Type'] );
		$this->assertSame( 'Bearer test-token', $args['headers']['Authorization'] );
		$this->assertSame( [ 'messages', 'provider', 'feature', 'model', 'stream' ], array_keys( json_decode( $args['body'], true ) ) );
	}

	public function test_chat_never_sends_the_stream_field(): void {
		$sent = '';
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$sent ) {
				$sent = $args['body'];
				return [];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{"content":"x"}' );

		ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'hi' ] ], 'chat' );

		$this->assertStringNotContainsString( 'stream', $sent );
	}

	public function test_it_sends_the_no_stats_header_when_the_site_opted_out(): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => match ( $key ) {
				SiteRegistration::OPTION_TOKEN => 'test-token',
				ProxyClient::OPTION_SHARE_USAGE_STATS => '',
				default => $fallback,
			}
		);
		$fake = StreamingHttpFake::install( self::sse( [ [ 'done', self::done_body() ] ] ) );

		$this->stream();

		$this->assertSame( '1', $fake->requests[0]['args']['headers']['X-Plume-No-Stats'] ?? null );
	}

	public function test_it_returns_not_registered_without_a_request_and_schedules_registration(): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => 'plume_connection' === $key ? 'managed' : ( SiteRegistration::OPTION_TOKEN === $key ? '' : $fallback )
		);
		Functions\when( 'has_action' )->justReturn( false );
		Functions\expect( 'add_action' )->once()->with( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] );
		Functions\expect( 'wp_remote_post' )->never();

		$result = $this->stream();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'not_registered', $result->get_error_code() );
	}

	// ── Failures the Worker answers before it streams ─────────────────────────

	/**
	 * The transport streams the body to the progress hook AND keeps it, so a JSON error body is
	 * still readable through wp_remote_retrieve_body(); the status mapping depends on it.
	 *
	 * @dataProvider failure_responses
	 * @param int    $status Status code.
	 * @param string $body   JSON body.
	 * @param string $code   Expected WP_Error code.
	 */
	public function test_non_2xx_json_bodies_are_buffered_and_map_like_chat( int $status, string $body, string $code ): void {
		Functions\when( 'has_action' )->justReturn( true );
		Functions\when( 'delete_option' )->justReturn( true );
		$fake   = StreamingHttpFake::install( $body, [ 5 ], $status );
		$events = [];
		$commit = 0;

		$result = $this->stream( 'chat', null, $events, $commit );

		$this->assertSame( 1, $fake->calls );
		$this->assertGreaterThan( 1, $fake->delivered, 'The body was streamed chunk by chunk.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( [], $events );
		$this->assertSame( 0, $commit, 'A failed request is not a committed stream.' );
	}

	/**
	 * @return array<string, array{int, string, string}>
	 */
	public static function failure_responses(): array {
		return [
			'429 rate limit'       => [ 429, '{"error":"limit","used":50,"credits_month":"' . gmdate( 'Y-m' ) . '"}', 'rate_limit_exceeded' ],
			'401 stale token'      => [ 401, '{"error":"Unauthorized"}', 'auth_failed' ],
			'503 provider down'    => [ 503, '{"error":"x","code":"provider_unavailable"}', 'provider_unavailable' ],
			'500 legacy pair'      => [ 500, '{"error":"Internal proxy error"}', 'provider_unavailable' ],
			'500 internal_error'   => [ 500, '{"error":"boom","code":"internal_error"}', 'service_error' ],
			'502 other'            => [ 502, '{"error":"bad gateway"}', 'service_error' ],
			'403 not json'         => [ 403, 'Forbidden', 'service_error' ],
		];
	}

	public function test_a_429_records_the_site_wide_total(): void {
		StreamingHttpFake::install( '{"error":"limit","used":50,"credits_month":"' . gmdate( 'Y-m' ) . '"}', [], 429 );

		$this->stream();

		$this->assertCount( 1, $this->updated );
		$this->assertSame( 50, $this->updated[0][1]['used'] );
	}

	public function test_a_401_clears_the_token_and_schedules_registration(): void {
		Functions\when( 'has_action' )->justReturn( false );
		Actions\expectAdded( 'shutdown' )->once()->with( [ SiteRegistration::class, 'maybe_register' ] );
		Functions\expect( 'delete_option' )->once()->with( SiteRegistration::OPTION_TOKEN );
		StreamingHttpFake::install( '{}', [], 401 );

		$this->assertSame( 'auth_failed', $this->stream()->get_error_code() );
	}

	public function test_a_transport_error_passes_through_and_a_timeout_gets_the_timeout_code(): void {
		StreamingHttpFake::install_no_curl( '' );
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'Connection refused' ) );
		$result = $this->stream();
		$this->assertSame( 'http_request_failed', $result->get_error_code() );

		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds' ) );
		$result = $this->stream();
		$this->assertSame( \Plume\Providers\HttpTimeout::ERROR_CODE, $result->get_error_code() );
	}

	// ── Finished streams ──────────────────────────────────────────────────────

	public function test_it_returns_the_done_body_and_forwards_events_for_display_only(): void {
		$done = self::done_body( [ 'content' => '', 'tool_calls' => [ [ 'id' => 't1', 'name' => 'get_post', 'arguments' => [ 'post_id' => 7 ] ] ] ] );
		StreamingHttpFake::install(
			self::sse(
				[
					[ 'start', [ 'model' => 'claude-haiku-4-5', 'usage' => [ 'input_tokens' => 10, 'output_tokens' => 1 ] ] ],
					[ 'text', [ 'delta' => 'Let me ' ] ],
					[ 'text', [ 'delta' => 'look.' ] ],
					[ 'tool_start', [ 'index' => 0, 'id' => 't1', 'name' => 'get_post' ] ],
					[ 'tool_delta', [ 'index' => 0, 'partial_json' => '{"post_id":7}' ] ],
					[ 'credits', [ 'so_far' => 2 ] ],
					[ 'done', $done ],
				]
			),
			[ 9 ]
		);
		$events  = [];
		$commits = 0;

		$result = $this->stream( 'chat', null, $events, $commits );

		$this->assertSame( $done, $result, 'The done body is the result, text deltas or not.' );
		$this->assertSame( 1, $commits );
		$this->assertSame(
			[ StreamEvent::USAGE, StreamEvent::TEXT_DELTA, StreamEvent::TEXT_DELTA, StreamEvent::TOOL_START, StreamEvent::TOOL_ARGS_DELTA ],
			array_map( static fn( StreamEvent $e ) => $e->kind, $events )
		);
		$this->assertSame( 0, $this->queries, 'Chat credits are logged once by ChatRestController.' );
		$this->assertSame( 40, $this->updated[0][1]['used'], 'The site-wide figure is kept current.' );
	}

	public function test_a_thinking_models_assistant_turn_comes_back_in_the_done_body_unchanged(): void {
		$turn = [
			[ 'type' => 'redacted_thinking', 'data' => 'opaque' ],
			[ 'type' => 'thinking', 'thinking' => '', 'signature' => 'EqQBsig' ],
			[ 'type' => 'tool_use', 'id' => 't1', 'name' => 'get_post', 'input' => [ 'post_id' => 7 ] ],
		];
		$done = self::done_body(
			[
				'content'           => '',
				'tool_calls'        => [ [ 'id' => 't1', 'name' => 'get_post', 'arguments' => [ 'post_id' => 7 ] ] ],
				'assistant_content' => $turn,
			]
		);
		StreamingHttpFake::install( self::sse( [ [ 'done', $done ] ] ), [ 9 ] );

		$result = $this->stream();

		$this->assertSame( $turn, $result['assistant_content'] );
	}

	public function test_a_non_chat_feature_logs_its_credits_once(): void {
		StreamingHttpFake::install( self::sse( [ [ 'done', self::done_body() ] ] ) );

		$this->stream( 'generator' );

		$this->assertSame( 1, $this->queries );
	}

	public function test_unknown_events_are_ignored(): void {
		StreamingHttpFake::install( self::sse( [ [ 'ping', [ 'x' => 1 ] ], [ 'text', [ 'delta' => 'a' ] ], [ 'done', self::done_body() ] ] ) );
		$events = [];

		$result = $this->stream( 'chat', null, $events );

		$this->assertSame( 'Hello', $result['content'] );
		$this->assertCount( 1, $events );
	}

	public function test_a_200_json_reply_is_taken_as_the_done_body(): void {
		$body = self::done_body();
		StreamingHttpFake::install( json_encode( $body ), [ 6 ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$events  = [];
		$commits = 0;

		$result = $this->stream( 'generator', null, $events, $commits );

		$this->assertSame( $body, $result );
		$this->assertSame( [], $events );
		$this->assertSame( 0, $commits );
		$this->assertSame( 1, $this->queries, 'It is recorded as chat() would record it.' );
	}

	// ── Errors inside the stream ──────────────────────────────────────────────

	/**
	 * @dataProvider stream_errors
	 * @param string $worker_code Code in the Worker's error event.
	 * @param string $expected    Expected WP_Error code.
	 */
	public function test_an_error_event_maps_to_the_same_codes_as_the_status( string $worker_code, string $expected ): void {
		StreamingHttpFake::install(
			self::sse( [ [ 'start', [ 'model' => 'm' ] ], [ 'text', [ 'delta' => 'par' ] ], [ 'error', [ 'code' => $worker_code, 'error' => 'Raw developer text' ] ] ] )
		);
		$commits = 0;
		$events  = [];

		$result = $this->stream( 'generator', null, $events, $commits );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $expected, $result->get_error_code() );
		$this->assertStringNotContainsString( 'Raw developer text', $result->get_error_message() );
		$this->assertSame( 1, $commits );
		$this->assertSame( 0, $this->queries, 'An errored stream is unbilled.' );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function stream_errors(): array {
		return [
			'provider_unavailable' => [ 'provider_unavailable', 'provider_unavailable' ],
			'internal_error'       => [ 'internal_error', 'service_error' ],
			'empty_answer'         => [ 'empty_answer', 'empty_answer' ],
			'something new'        => [ 'brand_new_code', 'service_error' ],
		];
	}

	public function test_an_empty_answer_event_says_nothing_was_charged(): void {
		StreamingHttpFake::install(
			self::sse( [ [ 'start', [ 'model' => 'm' ] ], [ 'error', [ 'code' => 'empty_answer', 'error' => 'Raw developer text' ] ] ] )
		);

		$result = $this->stream( 'generator' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'The AI model returned no text, so nothing was charged. Please try again.', $result->get_error_message() );
	}

	public function test_a_connection_that_ends_without_a_terminal_event_is_an_error(): void {
		StreamingHttpFake::install( self::sse( [ [ 'text', [ 'delta' => 'cut off' ] ] ] ) );

		$result = $this->stream();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'service_error', $result->get_error_code() );
	}

	public function test_an_undecodable_frame_is_not_taken_for_a_result(): void {
		StreamingHttpFake::install( "event: text\ndata: {not json\n\n" );

		$result = $this->stream();

		$this->assertSame( 'service_error', $result->get_error_code() );
	}

	public function test_what_the_event_callback_throws_is_not_swallowed(): void {
		StreamingHttpFake::install( self::sse( [ [ 'text', [ 'delta' => 'a' ] ], [ 'done', self::done_body() ] ] ) );

		$this->expectException( \RuntimeException::class );
		ProxyClient::chat_stream(
			[],
			'chat',
			[],
			'claude',
			static function (): void {
				throw new \RuntimeException( 'caller failed' );
			}
		);
	}

	// ── Stop ──────────────────────────────────────────────────────────────────

	public function test_a_stop_returns_a_partial_body_built_from_the_preview_and_records_nothing(): void {
		$wire = [
			self::sse(
				[
					[ 'start', [ 'model' => 'claude-haiku-4-5', 'usage' => [ 'input_tokens' => 12, 'output_tokens' => 1, 'cache_read_input_tokens' => 4 ] ] ],
				]
			),
			self::sse( [ [ 'text', [ 'delta' => 'Hel' ] ] ] ),
			self::sse( [ [ 'credits', [ 'so_far' => 2 ] ] ] ),
			self::sse( [ [ 'tool_start', [ 'index' => 0, 'id' => 'a', 'name' => 'complete_tool' ] ] ] ),
			self::sse( [ [ 'tool_delta', [ 'index' => 0, 'partial_json' => '{"x":1}' ] ] ] ),
			self::sse( [ [ 'tool_start', [ 'index' => 1, 'id' => 'b', 'name' => 'cut_tool' ] ] ] ),
			self::sse( [ [ 'tool_delta', [ 'index' => 1, 'partial_json' => '{"y":' ] ] ] ),
			self::sse( [ [ 'text', [ 'delta' => 'never seen' ] ] ] ),
		];
		// One network chunk per event, so the stop lands between two of them.
		StreamingHttpFake::install( implode( '', $wire ), array_map( 'strlen', $wire ) );
		$events  = [];
		$control = new StreamControl( static function () use ( &$events ): bool {
			return count( $events ) >= 6; // After the usage, the text and both tool calls' start and first fragment.
		} );

		$result = $this->stream( 'generator', $control, $events );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['partial'] );
		$this->assertSame( 'Hel', $result['content'] );
		$this->assertSame( 2, $result['credits_charged'], 'The last credits estimate.' );
		$this->assertSame( 'claude-haiku-4-5', $result['model'] );
		$this->assertSame( 12, $result['usage']['input_tokens'] );
		$this->assertSame( 4, $result['usage']['cache_read_input_tokens'] );
		$this->assertSame( [ [ 'id' => 'a', 'name' => 'complete_tool', 'arguments' => [ 'x' => 1 ] ] ], $result['tool_calls'], 'A cut-off call is dropped, never repaired.' );
		$this->assertSame( 0, $this->queries );
		$this->assertSame( [], $this->updated );
	}

	public function test_a_stop_before_any_event_gives_an_empty_partial_body(): void {
		StreamingHttpFake::install( self::sse( [ [ 'text', [ 'delta' => 'x' ] ] ] ), [ 1000 ], 200, [ 0 => 1 ] );

		$result = $this->stream( 'chat', new StreamControl( static fn(): bool => true ) );

		$this->assertTrue( $result['partial'] );
		$this->assertSame( '', $result['content'] );
		$this->assertSame( 0, $result['credits_charged'] );
		$this->assertArrayNotHasKey( 'tool_calls', $result );
	}
}
