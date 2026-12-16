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
 * A keyless (managed) site asks the Worker to force a tool call whenever the
 * request offers tools and asks for one, on every provider (#1132).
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
	public function test_forced_tool_use_asks_the_worker_to_force_a_tool( string $class ): void {
		$body = $this->sent_body(
			new $class( '' ),
			new CompletionRequest(
				messages:       [ [ 'role' => 'user', 'content' => 'Improve post 5' ] ],
				tools:          self::TOOLS,
				force_tool_use: true,
			)
		);
		$this->assertSame( 'any', $body['tool_choice'] ?? null );
		$this->assertSame( 'plan_update', $body['tools'][0]['name'] );
	}

	/**
	 * @dataProvider providers
	 */
	public function test_nothing_is_forced_when_the_request_does_not_ask( string $class ): void {
		$body = $this->sent_body(
			new $class( '' ),
			new CompletionRequest(
				messages: [ [ 'role' => 'user', 'content' => 'Improve post 5' ] ],
				tools:    self::TOOLS,
			)
		);
		$this->assertArrayNotHasKey( 'tool_choice', $body );
	}

	/**
	 * @dataProvider providers
	 */
	public function test_nothing_is_forced_without_tools( string $class ): void {
		$body = $this->sent_body(
			new $class( '' ),
			new CompletionRequest(
				messages:       [ [ 'role' => 'user', 'content' => 'Hello' ] ],
				force_tool_use: true,
			)
		);
		$this->assertArrayNotHasKey( 'tool_choice', $body );
		$this->assertArrayNotHasKey( 'tools', $body );
	}
}
