<?php
namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\AbstractProvider;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\GeminiProvider;
use Plume\Providers\OllamaProvider;
use Plume\Providers\OpenAIProvider;
use Plume\Providers\StreamEvent;
use Plume\Tests\Helpers\StreamingHttpFake;
use PHPUnit\Framework\TestCase;

/**
 * S1 acceptance: stream() over a documented provider transcript gives the same
 * CompletionResponse as complete() over the equivalent non-streaming body.
 */
class StreamParityTest extends TestCase {

	private const DIR = __DIR__ . '/../../fixtures/streaming/';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
	}

	protected function tearDown(): void { Monkey\tearDown(); parent::tearDown(); }

	public static function fixtures(): array {
		$cases = [];
		foreach ( [ 'claude-text', 'claude-tool-eager', 'claude-two-tools', 'openai-text', 'openai-tool', 'gemini-text', 'gemini-tool', 'gemini-tool-noid', 'ollama-text' ] as $fixture ) {
			foreach ( [ 'whole' => [], '7-byte' => [ 7 ], 'random' => 1044 ] as $label => $chunks ) {
				$cases[ "{$fixture} / {$label}" ] = [ $fixture, $chunks ];
			}
		}
		return $cases;
	}

	public static function provider_for( string $fixture ): AbstractProvider {
		return match ( strtok( $fixture, '-' ) ) {
			'claude' => new ClaudeProvider( 'sk-test' ),
			'openai' => new OpenAIProvider( 'sk-test' ),
			'gemini' => new GeminiProvider( 'g-test' ),
			'ollama' => new OllamaProvider(),
		};
	}

	private function request(): CompletionRequest {
		return new CompletionRequest( [ [ 'role' => 'user', 'content' => 'Hello' ] ], '', '', 0.7, 1024, [ 'feature' => 'chat' ] );
	}

	private function complete( string $fixture ): CompletionResponse {
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'wp_remote_post' )->justReturn(
			[
				'response' => [ 'code' => 200 ],
				'body'     => file_get_contents( self::DIR . $fixture . '.json' ),
			]
		);
		return self::provider_for( $fixture )->complete( $this->request() );
	}

	/**
	 * @dataProvider fixtures
	 */
	public function test_stream_equals_complete( string $fixture, array|int $chunks ): void {
		$expected = $this->complete( $fixture );

		$fake   = StreamingHttpFake::install( file_get_contents( self::DIR . $fixture . '.stream' ), $chunks );
		$events = [];
		$actual = self::provider_for( $fixture )->stream( $this->request(), function ( StreamEvent $e ) use ( &$events ): void { $events[] = $e; } );

		$this->assertSame( 1, $fake->calls );
		$this->assertFalse( $actual->partial );
		foreach ( [ 'content', 'model', 'prompt_tokens', 'completion_tokens', 'total_tokens', 'cache_read_tokens', 'cache_write_tokens', 'credits_charged' ] as $field ) {
			$this->assertSame( $expected->$field, $actual->$field, $field );
		}

		if ( 'gemini-tool-noid' === $fixture ) {
			// Gemini sent no call ID, so one is generated per parse: compare the shape only.
			$this->assertMatchesRegularExpression( '/^gemini_/', $actual->raw['call_id'] );
			$this->assertSame( $actual->raw['call_id'], $actual->tool_call['id'] );
			$this->assertSame( $expected->tool_call['name'], $actual->tool_call['name'] );
			$this->assertSame( $expected->tool_call['arguments'], $actual->tool_call['arguments'] );
			$this->assertEquals( $expected->raw['data'], $actual->raw['data'] );
		} else {
			$this->assertSame( $expected->tool_call, $actual->tool_call );
			$this->assertEquals( $this->consumed_view( $fixture, $expected->raw ), $this->consumed_view( $fixture, $actual->raw ) );
			$this->assertEquals( $expected->raw, $actual->raw, 'Full raw body' );
		}

		$this->assert_events_match( $fixture, $events, $actual );
	}

	/**
	 * The parts of raw that the plugin reads after the call.
	 */
	private function consumed_view( string $fixture, array $raw ): array {
		return match ( strtok( $fixture, '-' ) ) {
			'claude' => array_map(
				fn( $b ) => array_intersect_key( $b, array_flip( [ 'type', 'id', 'name', 'input', 'text' ] ) ),
				$raw['content']
			),
			'openai' => [ $raw['choices'][0]['message']['tool_calls'] ?? null, $raw['choices'][0]['finish_reason'] ],
			'gemini' => [
				array_values( array_filter( ( $raw['data'] ?? $raw )['candidates'][0]['content']['parts'], fn( $p ) => isset( $p['functionCall'] ) ) ),
				$raw['call_id'] ?? null,
			],
			'ollama' => [ $raw['message']['content'] ],
		};
	}

	private function assert_events_match( string $fixture, array $events, CompletionResponse $actual ): void {
		$text = '';
		$args = [];
		$tools = [];
		foreach ( $events as $e ) {
			if ( StreamEvent::TEXT_DELTA === $e->kind ) {
				$text .= $e->text;
			} elseif ( StreamEvent::TOOL_START === $e->kind ) {
				$tools[ $e->index ] = $e->name;
				$args[ $e->index ]  = '';
			} elseif ( StreamEvent::TOOL_ARGS_DELTA === $e->kind ) {
				$args[ $e->index ] .= $e->text;
			}
		}

		if ( null === $actual->tool_call ) {
			$this->assertSame( $actual->content, $text, 'Concatenated text deltas' );
		} else {
			$first = array_key_first( $args );
			$this->assertSame( $actual->tool_call['name'], $tools[ $first ] );
			$this->assertEquals( $actual->tool_call['arguments'], json_decode( $args[ $first ], true ) );
		}
		if ( 'claude-two-tools' === $fixture ) {
			$this->assertSame( [ 1 => 'get_weather', 2 => 'get_weather' ], $tools );
			$this->assertSame( [ 'location' => 'New York, NY' ], json_decode( $args[2], true ) );
		}

		$first_kind = $events[0]->kind;
		$expected   = match ( strtok( $fixture, '-' ) ) {
			'claude', 'gemini' => [ StreamEvent::USAGE ],
			'openai', 'ollama' => [ StreamEvent::TEXT_DELTA, StreamEvent::TOOL_START ],
		};
		$this->assertContains( $first_kind, $expected );
		if ( 'gemini' !== strtok( $fixture, '-' ) ) { // Gemini reports usage at the start of each chunk.
			$this->assertSame( StreamEvent::USAGE, end( $events )->kind, 'Final usage is reported last' );
		}
	}

	public function test_claude_streaming_body_adds_stream_and_eager_tools_only(): void {
		$tools = [
			[ 'name' => 'chat_response', 'description' => '', 'input_schema' => [] ],
			[ 'name' => 'search_posts', 'description' => '', 'input_schema' => [] ],
			[ 'name' => 'plan_post', 'description' => '', 'input_schema' => [] ],
		];
		$req   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'x' ] ], '', '', 0.7, 100, [], $tools, true );

		$fake = StreamingHttpFake::install( file_get_contents( self::DIR . 'claude-text.stream' ) );
		( new ClaudeProvider( 'sk-test' ) )->stream( $req, fn() => null );
		$body = json_decode( $fake->requests[0]['args']['body'], true );
		$this->assertSame( 'https://api.anthropic.com/v1/messages', $fake->requests[0]['url'] );
		$this->assertTrue( $body['stream'] );
		$this->assertTrue( $body['tools'][0]['eager_input_streaming'] );
		$this->assertArrayNotHasKey( 'eager_input_streaming', $body['tools'][1] );
		$this->assertTrue( $body['tools'][2]['eager_input_streaming'] );
		$this->assertSame( [ 'type' => 'ephemeral' ], $body['tools'][2]['cache_control'] );
		$this->assertSame( [ 'type' => 'any' ], $body['tool_choice'] );

		$captured = null;
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = json_decode( $args['body'], true );
				return [ 'response' => [ 'code' => 200 ], 'body' => file_get_contents( self::DIR . 'claude-text.json' ) ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		( new ClaudeProvider( 'sk-test' ) )->complete( $req );
		$this->assertArrayNotHasKey( 'stream', $captured );
		foreach ( $captured['tools'] as $tool ) {
			$this->assertArrayNotHasKey( 'eager_input_streaming', $tool );
		}
	}

	public function test_openai_gemini_and_ollama_request_shapes(): void {
		$fake = StreamingHttpFake::install( file_get_contents( self::DIR . 'openai-text.stream' ) );
		( new OpenAIProvider( 'sk-test' ) )->stream( $this->request(), fn() => null );
		$body = json_decode( $fake->requests[0]['args']['body'], true );
		$this->assertTrue( $body['stream'] );
		$this->assertSame( [ 'include_usage' => true ], $body['stream_options'] );
		$this->assertSame( 'Bearer sk-test', $fake->requests[0]['args']['headers']['Authorization'] );

		Monkey\tearDown();
		Monkey\setUp();
		$fake = StreamingHttpFake::install( file_get_contents( self::DIR . 'gemini-text.stream' ) );
		( new GeminiProvider( 'g key' ) )->stream( $this->request(), fn() => null );
		$this->assertStringContainsString( '/models/gemini-3.6-flash:streamGenerateContent?alt=sse&key=g%20key', $fake->requests[0]['url'] );

		Monkey\tearDown();
		Monkey\setUp();
		$fake = StreamingHttpFake::install( file_get_contents( self::DIR . 'ollama-text.stream' ) );
		( new OllamaProvider() )->stream( $this->request(), fn() => null );
		$this->assertTrue( json_decode( $fake->requests[0]['args']['body'], true )['stream'] );
		$this->assertSame( 'http://localhost:11434/api/chat', $fake->requests[0]['url'] );
	}
}
