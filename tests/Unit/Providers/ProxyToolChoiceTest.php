<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\GeminiProvider;
use Plume\Providers\OpenAIProvider;

/**
 * Plume never forces a tool call: a keyless (managed) site sends the Worker no
 * tool choice, whichever provider serves the request. Newer Claude models answer
 * a forced choice with a 400, and the chat loop does not depend on one.
 */
class ProxyToolChoiceTest extends TestCase {

	private const TOOLS = [
		[
			'name'        => 'plan_update',
			'description' => 'Stage an update.',
			'parameters'  => [ 'type' => 'object', 'properties' => [] ],
		],
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// A successful managed call asks whether a region refusal is on record (RegionRefusal::clear_if_flagged()).
		Functions\when( 'get_transient' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Complete a request through the proxy and return the body sent to the Worker.
	 *
	 * @param object            $provider A keyless provider, so it routes via the proxy.
	 * @param CompletionRequest $request  Request to send.
	 * @return array<string, mixed>
	 */
	private function sent_body( object $provider, CompletionRequest $request ): array {
		global $wpdb;
		$wpdb = new class extends \stdClass {
			public string $usermeta      = 'wp_usermeta';
			public int    $rows_affected = 1;
			public string $prefix        = 'plume_';
			public function insert(): int { return 1; }
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function query( string $sql ): int { return 1; }
		};
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		// The providers pass the Worker's model name through this after the call returns.
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		$captured = null;
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = json_decode( $args['body'], true );
				return [
					'response' => [ 'code' => 200 ],
					'body'     => json_encode( [
						'content' => 'ok',
						'usage'   => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
					] ),
				];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider->complete( $request );

		$this->assertIsArray( $captured );
		return $captured;
	}

	/**
	 * @return array<string, array{0: class-string}>
	 */
	public static function providers(): array {
		return [
			'claude' => [ ClaudeProvider::class ],
			'openai' => [ OpenAIProvider::class ],
			'gemini' => [ GeminiProvider::class ],
		];
	}

	/**
	 * @dataProvider providers
	 */
	public function test_a_request_with_tools_asks_the_worker_to_force_nothing( string $class ): void {
		$body = $this->sent_body(
			new $class( '' ),
			new CompletionRequest(
				messages: [ [ 'role' => 'user', 'content' => 'Improve post 5' ] ],
				tools:    self::TOOLS,
			)
		);
		$this->assertArrayNotHasKey( 'tool_choice', $body );
		$this->assertSame( 'plan_update', $body['tools'][0]['name'] );
	}

	/**
	 * @dataProvider providers
	 */
	public function test_a_request_without_tools_sends_no_tool_choice_and_no_tools( string $class ): void {
		$body = $this->sent_body(
			new $class( '' ),
			new CompletionRequest(
				messages: [ [ 'role' => 'user', 'content' => 'Hello' ] ],
			)
		);
		$this->assertArrayNotHasKey( 'tool_choice', $body );
		$this->assertArrayNotHasKey( 'tools', $body );
	}

	/**
	 * With a key of their own, each provider's native body carries no forcing field
	 * either: Claude no tool_choice, OpenAI no tool_choice (it was 'required'), Gemini no tool_config.
	 */
	public function test_own_key_bodies_carry_no_forcing_field(): void {
		$request = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'Improve post 5' ] ],
			tools:    self::TOOLS,
		);
		$providers = [
			[ new ClaudeProvider( 'sk-test' ), [] ],
			[ new OpenAIProvider( 'sk-test' ), [ 'gpt-6-luna' ] ], // Its builder also takes the resolved model.
			[ new GeminiProvider( 'sk-test' ), [] ],
		];
		foreach ( $providers as [ $provider, $extra ] ) {
			$method = new \ReflectionMethod( $provider, 'build_body' );
			$body   = $method->invoke( $provider, $request, ...$extra );
			$this->assertArrayNotHasKey( 'tool_choice', $body, $provider::class );
			$this->assertArrayNotHasKey( 'tool_config', $body, $provider::class );
			$this->assertArrayNotHasKey( 'toolConfig', $body, $provider::class );
		}
	}
}
