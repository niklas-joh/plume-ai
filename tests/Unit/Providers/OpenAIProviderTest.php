<?php
namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\OpenAIProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use PHPUnit\Framework\TestCase;

class OpenAIProviderTest extends TestCase {

	protected function setUp(): void    {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
	}
	protected function tearDown(): void { Monkey\tearDown(); parent::tearDown(); }

	private function mock_wpdb(): void {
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
		// Tier is now site-level, so we stub the SITE_OPTION not user meta.
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) =>
				'plume_site_tier' === $key ? 'pro_byok' : $default
		);
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->alias( fn($v) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn($v) => $v );
	}

	public function test_get_slug_returns_openai(): void {
		$provider = new OpenAIProvider( 'sk-test' );
		$this->assertSame( 'openai', $provider->get_slug() );
	}

	public function test_is_available_false_without_key(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		$this->assertFalse( ( new OpenAIProvider( '' ) )->is_available() );
	}

	public function test_complete_parses_chat_response(): void {
		$this->mock_wpdb();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'choices' => [ [ 'message' => [ 'content' => 'Hello from GPT' ] ] ],
				'usage'   => [ 'prompt_tokens' => 8, 'completion_tokens' => 4 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new OpenAIProvider( 'sk-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 'Hello from GPT', $response->content );
		$this->assertSame( 8, $response->prompt_tokens );
	}

	public function test_complete_throws_on_api_error(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) =>
				'plume_site_tier' === $key ? 'pro_byok' : $default
		);
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 401 ],
			'body'     => json_encode( [ 'error' => [ 'message' => 'Invalid API key' ] ] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 401 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new OpenAIProvider( 'sk-bad' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$this->expectException( ProviderException::class );
		$provider->complete( $request );
	}

	public function test_tool_calls_response_detected(): void {
		$this->mock_wpdb();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'choices' => [
					[
						'finish_reason' => 'tool_calls',
						'message'       => [
							'role'       => 'assistant',
							'tool_calls' => [
								[
									'id'       => 'call_abc123',
									'type'     => 'function',
									'function' => [
										'name'      => 'get_recent_posts',
										'arguments' => json_encode( [ 'count' => 5 ] ),
									],
								],
							],
						],
					],
				],
				'model' => 'gpt-6-sol',
				'usage' => [ 'prompt_tokens' => 15, 'completion_tokens' => 6 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new OpenAIProvider( 'sk-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'list posts' ] ] );
		$response = $provider->complete( $request );

		$this->assertTrue( $response->is_tool_call() );
		$this->assertSame( 'get_recent_posts', $response->tool_call['name'] );
		$this->assertSame( 'call_abc123', $response->tool_call['id'] );
		$this->assertSame( [ 'count' => 5 ], $response->tool_call['arguments'] );
		$this->assertSame( '', $response->content );
	}

	// ── Model list (#983: must match the Worker's allow-list) ────────────────

	public function test_get_models_matches_worker_allow_lists(): void {
		// Union of plume-proxy/src/index.ts DEFAULT_TIER_MODELS.openai free + pro_managed.
		$models = ( new OpenAIProvider( 'sk-test' ) )->get_models();
		$this->assertEqualsCanonicalizing( [ 'gpt-6-luna', 'gpt-6-sol' ], array_keys( $models ) );
	}

	public function test_get_models_does_not_offer_stale_model_ids(): void {
		$models = ( new OpenAIProvider( 'sk-test' ) )->get_models();
		foreach ( [ 'gpt-4o', 'gpt-4o-mini', 'o3', 'o4-mini' ] as $stale_id ) {
			$this->assertArrayNotHasKey( $stale_id, $models );
		}
	}

	public function test_get_default_model_is_a_currently_offered_model(): void {
		$provider = new OpenAIProvider( 'sk-test' );
		$this->assertArrayHasKey( $provider->get_default_model(), $provider->get_models() );
	}

	public function test_default_model_is_gpt_6_sol(): void {
		$this->assertSame( 'gpt-6-sol', ( new OpenAIProvider( 'sk-test' ) )->get_default_model() );
	}

	// ── Request body shape (#1006) ───────────────────────────────────────────

	public function test_direct_body_uses_max_completion_tokens_and_reasoning_effort_none(): void {
		$this->mock_wpdb();
		$captured_url  = null;
		$captured_body = null;
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$captured_url, &$captured_body ) {
			$captured_url  = $url;
			$captured_body = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'choices' => [ [ 'message' => [ 'content' => 'ok' ] ] ],
					'usage'   => [ 'prompt_tokens' => 1, 'completion_tokens' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new OpenAIProvider( 'sk-test' );
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'hi' ] ],
			max_tokens: 321,
		);
		$provider->complete( $request );

		$this->assertSame( 'https://api.openai.com/v1/chat/completions', $captured_url );
		$this->assertSame( 'gpt-6-sol', $captured_body['model'] );
		$this->assertSame( 321, $captured_body['max_completion_tokens'] );
		$this->assertSame( 'none', $captured_body['reasoning_effort'] );
		$this->assertArrayNotHasKey( 'max_tokens', $captured_body );
	}

	// ── Proxy path tests ─────────────────────────────────────────────────────

	private function mock_free_tier_proxy(): void {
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
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'test-site-token' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
	}

	public function test_is_available_true_for_free_tier_when_registered(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'test-site-token' );
		$this->assertTrue( ( new OpenAIProvider( '' ) )->is_available() );
	}

	public function test_complete_via_proxy_happy_path(): void {
		$this->mock_free_tier_proxy();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => 'OpenAI proxy says hi',
				'usage'   => [ 'input_tokens' => 8, 'output_tokens' => 4 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 'OpenAI proxy says hi', $response->content );
		$this->assertSame( 8, $response->prompt_tokens );
		$this->assertSame( 4, $response->completion_tokens );
		$this->assertFalse( $response->is_tool_call() );
	}

	public function test_complete_via_proxy_maps_cached_tokens(): void {
		$this->mock_free_tier_proxy();
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		$request = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );

		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => 'ok',
				'usage'   => [
					'input_tokens'            => 200,
					'output_tokens'           => 10,
					'cache_read_input_tokens' => 800,
				],
			] ),
		] );
		$cached = ( new OpenAIProvider( '' ) )->complete( $request );

		$this->assertSame( 200, $cached->prompt_tokens );
		$this->assertSame( 800, $cached->cache_read_tokens );
		$this->assertSame( 0, $cached->cache_write_tokens );
	}

	public function test_complete_via_proxy_tool_call(): void {
		$this->mock_free_tier_proxy();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content'    => '',
				'usage'      => [ 'input_tokens' => 15, 'output_tokens' => 6 ],
				'tool_calls' => [
					[ 'id' => 'call_abc123', 'name' => 'get_posts', 'arguments' => [ 'count' => 5 ] ],
				],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'list posts' ] ] );
		$response = $provider->complete( $request );

		// The Worker now emits tool_calls (plural); the provider exposes the first entry.
		$this->assertTrue( $response->is_tool_call() );
		$this->assertSame( 'get_posts', $response->tool_call['name'] );
		$this->assertSame( 'call_abc123', $response->tool_call['id'] );
		$this->assertSame( [ 'count' => 5 ], $response->tool_call['arguments'] );
	}

	public function test_complete_via_proxy_tool_call_singular_fallback(): void {
		// Backward-compat: any in-flight response may still carry the old singular tool_call shape.
		$this->mock_free_tier_proxy();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content'   => '',
				'usage'     => [ 'input_tokens' => 15, 'output_tokens' => 6 ],
				'tool_call' => [ 'id' => 'call_abc123', 'name' => 'get_posts', 'arguments' => [ 'count' => 5 ] ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'list posts' ] ] );
		$response = $provider->complete( $request );

		$this->assertTrue( $response->is_tool_call() );
		$this->assertSame( 'get_posts', $response->tool_call['name'] );
		$this->assertSame( 'call_abc123', $response->tool_call['id'] );
		$this->assertSame( [ 'count' => 5 ], $response->tool_call['arguments'] );
	}

	public function test_complete_via_proxy_forwards_feature_from_request_metadata(): void {
		$this->mock_free_tier_proxy();
		$captured_body = null;
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$captured_body ) {
			$captured_body = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'content' => 'ok',
					'usage'   => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'Write a meta description' ] ],
			metadata: [ 'feature' => 'seo' ],
		);
		$provider->complete( $request );

		$this->assertNotNull( $captured_body );
		$this->assertSame( 'seo', $captured_body['feature'] );
	}

	public function test_complete_via_proxy_keeps_max_tokens_for_the_worker_contract(): void {
		// The plugin→Worker contract is `max_tokens`; only the Worker translates it
		// into OpenAI's `max_completion_tokens`.
		$this->mock_free_tier_proxy();
		$captured_body = null;
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$captured_body ) {
			$captured_body = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'content' => 'ok',
					'usage'   => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'hi' ] ],
			max_tokens: 321,
		);
		$provider->complete( $request );

		$this->assertNotNull( $captured_body );
		$this->assertSame( 321, $captured_body['max_tokens'] );
		$this->assertArrayNotHasKey( 'max_completion_tokens', $captured_body );
		$this->assertArrayNotHasKey( 'reasoning_effort', $captured_body );
	}

	public function test_complete_via_proxy_forwards_surface_from_request_metadata(): void {
		$this->mock_free_tier_proxy();
		$captured_body = null;
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$captured_body ) {
			$captured_body = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'content' => 'ok',
					'usage'   => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		$provider->complete(
			new CompletionRequest(
				messages: [ [ 'role' => 'user', 'content' => 'Shorten this' ] ],
				metadata: [ 'feature' => 'chat', 'surface' => 'editor_block' ],
			)
		);
		$this->assertSame( 'editor_block', $captured_body['surface'] ?? null );

		$captured_body = null;
		$provider->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ) );
		$this->assertNotNull( $captured_body );
		$this->assertArrayNotHasKey( 'surface', $captured_body );
	}

	public function test_complete_via_proxy_defaults_feature_to_chat_when_metadata_absent(): void {
		$this->mock_free_tier_proxy();
		$captured_body = null;
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$captured_body ) {
			$captured_body = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'content' => 'ok',
					'usage'   => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$provider->complete( $request );

		$this->assertNotNull( $captured_body );
		$this->assertSame( 'chat', $captured_body['feature'] );
	}

	public function test_complete_via_proxy_wp_error_throws_provider_exception(): void {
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
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'test-site-token' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'Connection refused' ) );
		Functions\when( 'is_wp_error' )->justReturn( true );

		$provider = new OpenAIProvider( '' );
		$this->expectException( ProviderException::class );
		$provider->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ) );
	}

	public function test_proxy_logged_suppresses_parent_log(): void {
		global $wpdb;
		$wpdb = new class extends \stdClass {
			public string $usermeta      = 'wp_usermeta';
			public int    $rows_affected = 1;
			public string $prefix        = 'plume_';
			public int    $query_calls   = 0;
			public function __construct() {}
			public function insert(): int { return 1; }
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function query( string $sql ): int { $this->query_calls++; return 1; }
		};
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'test-site-token' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content'         => 'ok',
				'usage'           => [ 'input_tokens' => 2, 'output_tokens' => 1 ],
				'credits_charged' => 1,
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		// Use a non-chat feature so ProxyClient logs the credit; the proxy_logged flag must
		// then prevent maybe_log() from issuing a second query (chat credits skip ProxyClient
		// logging and are recorded once by ChatRestController instead).
		$provider->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], metadata: [ 'feature' => 'seo' ] ) );

		// ProxyClient::chat() logs once; proxy_logged suppresses the parent maybe_log() call.
		$this->assertSame( 1, $wpdb->query_calls );
	}

	public function test_normal_response_not_tool_call(): void {
		$this->mock_wpdb();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'choices' => [ [ 'message' => [ 'content' => 'Hello from GPT' ] ] ],
				'usage'   => [ 'prompt_tokens' => 8, 'completion_tokens' => 4 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new OpenAIProvider( 'sk-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertFalse( $response->is_tool_call() );
		$this->assertNull( $response->tool_call );
	}

	// ── Opt-in usage events (NEXT_VERSION) ────────────────────────────────────

	private function telemetry_route_of( OpenAIProvider $provider ): string {
		return ( new \ReflectionMethod( $provider, 'telemetry_route' ) )->invoke( $provider );
	}

	public function test_telemetry_route_is_proxy_without_a_key_and_byok_with_one(): void {
		$this->assertSame( 'proxy', $this->telemetry_route_of( new OpenAIProvider( '' ) ) );
		$this->assertSame( 'byok', $this->telemetry_route_of( new OpenAIProvider( 'sk-test' ) ) );
	}

	public function test_network_failure_carries_the_wp_error_code(): void {
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new OpenAIProvider( 'sk-test' );
		try {
			$provider->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ) );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'http_request_failed', $e->get_error_code() );
			$this->assertSame( 'openai', $e->get_provider() );
		}
	}

	public function test_missing_image_data_is_invalid_response(): void {
		Functions\when( 'wp_remote_post' )->justReturn( [ 'response' => [ 'code' => 200 ], 'body' => '{"data":[]}' ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		try {
			( new OpenAIProvider( 'sk-test' ) )->generate_image( 'a cat' );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'invalid_response', $e->get_error_code() );
		}
	}

	public function test_generate_image_sends_gpt_image_request_and_saves_b64(): void {
		$stub     = $this->stub_media_layer();
		$captured = [];
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = [ 'url' => $url, 'args' => $args ];
				return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'data' => [ [ 'b64_json' => base64_encode( 'png-bytes' ) ] ] ] ) ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		$saved = '';
		Functions\when( 'media_handle_sideload' )->alias(
			function ( $file ) use ( &$saved ) {
				$saved = (string) file_get_contents( $file['tmp_name'] );
				return 55;
			}
		);

		try {
			$id = ( new OpenAIProvider( 'sk-test' ) )->generate_image( 'a cat', [ 'size' => '1536x1024' ] );
		} finally {
			$this->remove_media_layer( $stub );
		}

		$body = json_decode( $captured['args']['body'], true );
		$this->assertSame( 55, $id );
		$this->assertStringEndsWith( '/images/generations', $captured['url'] );
		$this->assertSame( 'gpt-image-2.6-sunburst', $body['model'] );
		$this->assertSame( 'medium', $body['quality'] );
		$this->assertSame( '1536x1024', $body['size'] );
		$this->assertArrayNotHasKey( 'response_format', $body );
		$this->assertSame( 120, $captured['args']['timeout'] );
		$this->assertSame( 'png-bytes', $saved );
	}

	public function test_generate_image_falls_back_to_square_for_unsupported_size(): void {
		$stub     = $this->stub_media_layer();
		$captured = [];
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = json_decode( $args['body'], true );
				return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'data' => [ [ 'b64_json' => base64_encode( 'x' ) ] ] ] ) ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'media_handle_sideload' )->justReturn( 9 );

		try {
			( new OpenAIProvider( 'sk-test' ) )->generate_image( 'a cat', [ 'size' => '1792x1024' ] );
		} finally {
			$this->remove_media_layer( $stub );
		}

		$this->assertSame( '1024x1024', $captured['size'] );
	}

	/**
	 * Stub the media layer used by save_base64_image_to_media_library().
	 *
	 * @return array{dir: string, created: string[]} Placeholder include files to remove afterwards.
	 */
	private function stub_media_layer(): array {
		$dir     = ABSPATH . 'wp-admin/includes';
		$created = [];
		foreach ( [ ABSPATH . 'wp-admin', $dir ] as $d ) {
			if ( ! is_dir( $d ) ) {
				mkdir( $d ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
				$created[] = $d;
			}
		}
		foreach ( [ 'media', 'file', 'image' ] as $name ) {
			$file = "{$dir}/{$name}.php";
			if ( ! file_exists( $file ) ) {
				file_put_contents( $file, "<?php\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
				$created[] = $file;
			}
		}
		Functions\when( 'wp_tempnam' )->alias( static fn(): string => (string) tempnam( sys_get_temp_dir(), 'plume_test_' ) );
		Functions\when( 'wp_delete_file' )->alias( static fn( string $f ) => @unlink( $f ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.
		Functions\when( 'sanitize_file_name' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'update_post_meta' )->justReturn( true );
		return [ 'dir' => $dir, 'created' => $created ];
	}

	/**
	 * Remove placeholder files created by stub_media_layer().
	 *
	 * @param array{dir: string, created: string[]} $stub Return value of stub_media_layer().
	 */
	private function remove_media_layer( array $stub ): void {
		foreach ( array_reverse( $stub['created'] ) as $path ) {
			is_dir( $path ) ? rmdir( $path ) : unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.
		}
	}

	// ── Image input for alt text (#1155) ─────────────────────────────────────

	public function test_image_message_builds_a_low_detail_data_url_part_after_the_text(): void {
		$message = ( new OpenAIProvider( 'sk-test' ) )->image_message( 'Describe it', 'image/webp', 'QUJD' );

		$this->assertSame(
			[
				'role'    => 'user',
				'content' => [
					[
						'type' => 'text',
						'text' => 'Describe it',
					],
					[
						'type'      => 'image_url',
						'image_url' => [
							'url'    => 'data:image/webp;base64,QUJD',
							'detail' => 'low',
						],
					],
				],
			],
			$message
		);
	}

	public function test_image_message_reaches_the_direct_request_body_unchanged(): void {
		$this->mock_wpdb();
		$captured = null;
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$captured ) {
			$captured = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'choices' => [ [ 'message' => [ 'content' => 'ok' ] ] ],
					'usage'   => [ 'prompt_tokens' => 1, 'completion_tokens' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new OpenAIProvider( 'sk-test' );
		$message  = $provider->image_message( 'Describe it', 'image/jpeg', 'QUJD' );
		$provider->complete( new CompletionRequest( messages: [ $message ] ) );

		$this->assertSame( [ $message ], $captured['messages'] );
	}

	public function test_image_message_reaches_the_proxy_unchanged(): void {
		$this->mock_free_tier_proxy();
		$captured = null;
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$captured ) {
			$captured = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'content' => 'ok',
					'usage'   => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new OpenAIProvider( '' );
		$message  = $provider->image_message( 'Describe it', 'image/jpeg', 'QUJD' );
		$provider->complete( new CompletionRequest( messages: [ $message ], metadata: [ 'feature' => 'seo' ] ) );

		$this->assertSame( [ $message ], $captured['messages'] );
	}
}
