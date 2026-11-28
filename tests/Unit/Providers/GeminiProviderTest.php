<?php
namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\GeminiProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use PHPUnit\Framework\TestCase;

class GeminiProviderTest extends TestCase {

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
		// Routing is key-based; these stubs only satisfy incidental option reads.
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->alias( fn($v) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn($v) => $v );
	}

	public function test_get_slug_returns_gemini(): void {
		$this->assertSame( 'gemini', ( new GeminiProvider( 'AIza-test' ) )->get_slug() );
	}

	// ── Model list (#906: must match the Worker's allow-list) ─────────────────

	public function test_get_models_matches_worker_allow_lists(): void {
		// Mirrors the union of plume-proxy/src/index.ts DEFAULT_TIER_MODELS.gemini.free
		// and .pro_managed — keep these in sync (see the class constant's docblock).
		// Each tier currently carries exactly one model, so this asserts parity of
		// the combined set, not order or per-tier membership.
		$worker_allow_list = [ 'gemini-3.1-flash-lite', 'gemini-3.6-flash' ];

		$models = ( new GeminiProvider( 'AIza-test' ) )->get_models();

		$this->assertEqualsCanonicalizing( $worker_allow_list, array_keys( $models ) );
	}

	public function test_get_models_does_not_offer_stale_model_ids(): void {
		$models = ( new GeminiProvider( 'AIza-test' ) )->get_models();

		foreach ( [ 'gemini-2.5-pro', 'gemini-2.5-flash', 'gemini-2.0-flash', 'gemini-3.1-pro', 'gemini-3.1-pro-preview', 'gemini-3.5-flash' ] as $stale_id ) {
			$this->assertArrayNotHasKey( $stale_id, $models, "Stale/invalid model ID '{$stale_id}' must not be offered." );
		}
	}

	public function test_get_default_model_is_a_currently_offered_model(): void {
		$provider = new GeminiProvider( 'AIza-test' );
		$this->assertArrayHasKey( $provider->get_default_model(), $provider->get_models() );
	}

	public function test_is_available_false_without_key(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		$this->assertFalse( ( new GeminiProvider( '' ) )->is_available() );
	}

	public function test_complete_parses_response(): void {
		$this->mock_wpdb();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => 'Gemini says hi' ] ] ] ] ],
				'usageMetadata' => [ 'promptTokenCount' => 5, 'candidatesTokenCount' => 3 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new GeminiProvider( 'AIza-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 'Gemini says hi', $response->content );
		$this->assertSame( 5, $response->prompt_tokens );
	}

	public function test_complete_concatenates_all_text_parts(): void {
		// Gemini 3.x can prepend a signature-only part (no `text`) ahead of the
		// actual answer; reading only parts[0] previously produced an empty reply.
		$this->mock_wpdb();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'candidates'    => [ [
					'content' => [
						'parts' => [
							[ 'thoughtSignature' => 'sig_xyz' ],
							[ 'text' => 'Here is my ' ],
							[ 'text' => 'full answer.' ],
						],
					],
				] ],
				'usageMetadata' => [ 'promptTokenCount' => 5, 'candidatesTokenCount' => 3 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new GeminiProvider( 'AIza-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 'Here is my full answer.', $response->content );
	}

	public function test_complete_throws_on_api_error(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) =>
				'plume_site_tier' === $key ? 'pro_byok' : $default
		);
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 403 ],
			'body'     => json_encode( [ 'error' => [ 'message' => 'API key invalid' ] ] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 403 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new GeminiProvider( 'bad-key' );
		$this->expectException( ProviderException::class );
		$provider->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ) );
	}

	public function test_function_call_response_detected(): void {
		$this->mock_wpdb();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'candidates' => [
					[
						'content' => [
							'parts' => [
								[
									'functionCall' => [
										'name' => 'get_recent_posts',
										'args' => [ 'count' => 5 ],
									],
								],
							],
						],
					],
				],
				'modelVersion'  => 'gemini-2.5-pro',
				'usageMetadata' => [ 'promptTokenCount' => 10, 'candidatesTokenCount' => 4 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new GeminiProvider( 'AIza-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'list posts' ] ] );
		$response = $provider->complete( $request );

		$this->assertTrue( $response->is_tool_call() );
		$this->assertSame( 'get_recent_posts', $response->tool_call['name'] );
		$this->assertSame( [ 'count' => 5 ], $response->tool_call['arguments'] );
		// The generated call_id must be preserved in raw for history reconstruction.
		$this->assertArrayHasKey( 'call_id', $response->raw );
		$this->assertSame( $response->tool_call['id'], $response->raw['call_id'] );
		$this->assertSame( '', $response->content );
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
		// First call returns the tier ('free'), subsequent calls return 0 for usage count.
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
		$this->assertTrue( ( new GeminiProvider( '' ) )->is_available() );
	}

	public function test_complete_via_proxy_happy_path(): void {
		$this->mock_free_tier_proxy();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => 'Gemini proxy says hi',
				'usage'   => [ 'input_tokens' => 5, 'output_tokens' => 3 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new GeminiProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 'Gemini proxy says hi', $response->content );
		$this->assertSame( 5, $response->prompt_tokens );
		$this->assertSame( 3, $response->completion_tokens );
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
		$cached = ( new GeminiProvider( '' ) )->complete( $request );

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
				'usage'      => [ 'input_tokens' => 10, 'output_tokens' => 4 ],
				'tool_calls' => [
					[ 'id' => 'gemini_123', 'name' => 'get_posts', 'arguments' => [ 'count' => 3 ] ],
				],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new GeminiProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'list posts' ] ] );
		$response = $provider->complete( $request );

		// The Worker now emits tool_calls (plural); the provider exposes the first entry.
		$this->assertTrue( $response->is_tool_call() );
		$this->assertSame( 'get_posts', $response->tool_call['name'] );
		$this->assertSame( 'gemini_123', $response->tool_call['id'] );
		$this->assertSame( [ 'count' => 3 ], $response->tool_call['arguments'] );
	}

	public function test_complete_via_proxy_tool_call_singular_fallback(): void {
		// Backward-compat: any in-flight response may still carry the old singular tool_call shape.
		$this->mock_free_tier_proxy();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content'   => '',
				'usage'     => [ 'input_tokens' => 10, 'output_tokens' => 4 ],
				'tool_call' => [ 'id' => 'gemini_123', 'name' => 'get_posts', 'arguments' => [ 'count' => 3 ] ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		$provider = new GeminiProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'list posts' ] ] );
		$response = $provider->complete( $request );

		$this->assertTrue( $response->is_tool_call() );
		$this->assertSame( 'get_posts', $response->tool_call['name'] );
		$this->assertSame( 'gemini_123', $response->tool_call['id'] );
		$this->assertSame( [ 'count' => 3 ], $response->tool_call['arguments'] );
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

		$provider = new GeminiProvider( '' );
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'Write a post' ] ],
			metadata: [ 'feature' => 'generator' ],
		);
		$provider->complete( $request );

		$this->assertNotNull( $captured_body );
		$this->assertSame( 'generator', $captured_body['feature'] );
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

		$provider = new GeminiProvider( '' );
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

		$provider = new GeminiProvider( '' );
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
		// Simulate wp_remote_post returning a WP_Error (e.g. connection refused).
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'Connection refused' ) );
		Functions\when( 'is_wp_error' )->justReturn( true );

		$provider = new GeminiProvider( '' );
		$this->expectException( ProviderException::class );
		$provider->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ) );
	}

	public function test_proxy_logged_suppresses_parent_log(): void {
		$query_count = 0;
		global $wpdb;
		$wpdb = new class( $query_count ) extends \stdClass {
			public string $usermeta      = 'wp_usermeta';
			public int    $rows_affected = 1;
			public string $prefix        = 'plume_';
			public int    $query_calls   = 0;
			public function __construct( int $dummy ) {}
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

		$provider = new GeminiProvider( '' );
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
				'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => 'Gemini says hi' ] ] ] ] ],
				'usageMetadata' => [ 'promptTokenCount' => 5, 'candidatesTokenCount' => 3 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new GeminiProvider( 'AIza-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertFalse( $response->is_tool_call() );
		$this->assertNull( $response->tool_call );
	}

	// ── Opt-in usage events (NEXT_VERSION) ────────────────────────────────────

	private function telemetry_route_of( GeminiProvider $provider ): string {
		return ( new \ReflectionMethod( $provider, 'telemetry_route' ) )->invoke( $provider );
	}

	public function test_telemetry_route_is_proxy_without_a_key_and_byok_with_one(): void {
		$this->assertSame( 'proxy', $this->telemetry_route_of( new GeminiProvider( '' ) ) );
		$this->assertSame( 'byok', $this->telemetry_route_of( new GeminiProvider( 'AIza-test' ) ) );
	}

	public function test_network_failure_carries_the_wp_error_code(): void {
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new GeminiProvider( 'AIza-test' );
		try {
			$provider->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ) );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'http_request_failed', $e->get_error_code() );
			$this->assertSame( 'gemini', $e->get_provider() );
		}
	}

	public function test_missing_image_data_is_invalid_response(): void {
		Functions\when( 'wp_remote_post' )->justReturn( [ 'response' => [ 'code' => 200 ], 'body' => '{"object":"interaction","steps":[{"type":"model_output","content":[{"type":"text","text":"no image"}]}]}' ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		try {
			( new GeminiProvider( 'AIza-test' ) )->generate_image( 'a cat' );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'invalid_response', $e->get_error_code() );
		}
	}

	public function test_generate_image_uses_interactions_api_and_saves_image(): void {
		$stub     = $this->stub_media_layer();
		$captured = [];
		$response = [
			'object' => 'interaction',
			'status' => 'completed',
			'steps'  => [
				[ 'type' => 'model_output', 'content' => [ [ 'type' => 'text', 'text' => 'Here you go' ] ] ],
				[ 'type' => 'model_output', 'content' => [ [ 'type' => 'image', 'mime_type' => 'image/jpeg', 'data' => base64_encode( 'jpeg-bytes' ) ] ] ],
			],
		];
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured, $response ) {
				$captured = [ 'url' => $url, 'args' => $args ];
				return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( $response ) ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		$saved = [];
		Functions\when( 'media_handle_sideload' )->alias(
			function ( $file ) use ( &$saved ) {
				$saved = [ 'name' => $file['name'], 'bytes' => (string) file_get_contents( $file['tmp_name'] ) ];
				return 77;
			}
		);

		try {
			$id = ( new GeminiProvider( 'AIza-test' ) )->generate_image( 'a cat', [ 'aspect_ratio' => '16:9' ] );
		} finally {
			$this->remove_media_layer( $stub );
		}

		$body = json_decode( $captured['args']['body'], true );
		$this->assertSame( 77, $id );
		$this->assertStringContainsString( '/v1beta/interactions?key=', $captured['url'] );
		$this->assertSame( 'gemini-nano-banana-2.1', $body['model'] );
		$this->assertSame( 'a cat', $body['input'] );
		$this->assertSame( [ 'type' => 'image', 'aspect_ratio' => '16:9', 'image_size' => '1K' ], $body['response_format'] );
		$this->assertSame( 120, $captured['args']['timeout'] );
		$this->assertSame( 'jpeg-bytes', $saved['bytes'] );
		$this->assertStringEndsWith( '.jpg', $saved['name'] );
	}

	public function test_invalid_base64_image_is_invalid_response(): void {
		$stub = $this->stub_media_layer();
		Functions\when( 'wp_remote_post' )->justReturn(
			[ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'steps' => [ [ 'type' => 'model_output', 'content' => [ [ 'type' => 'image', 'data' => '!!not base64!!' ] ] ] ] ] ) ]
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\expect( 'media_handle_sideload' )->never();
		try {
			( new GeminiProvider( 'AIza-test' ) )->generate_image( 'a cat' );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'invalid_response', $e->get_error_code() );
		} finally {
			$this->remove_media_layer( $stub );
		}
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

	public function test_image_message_builds_inline_data_parts_before_the_text(): void {
		$message = ( new GeminiProvider( 'AIza-test' ) )->image_message( 'Describe it', 'image/gif', 'QUJD' );

		$this->assertSame(
			[
				'role'  => 'user',
				'parts' => [
					[
						'inline_data' => [
							'mime_type' => 'image/gif',
							'data'      => 'QUJD',
						],
					],
					[ 'text' => 'Describe it' ],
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
					'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => 'ok' ] ] ] ] ],
					'usageMetadata' => [ 'promptTokenCount' => 1, 'candidatesTokenCount' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new GeminiProvider( 'AIza-test' );
		$message  = $provider->image_message( 'Describe it', 'image/jpeg', 'QUJD' );
		$provider->complete( new CompletionRequest( messages: [ $message ] ) );

		$this->assertSame( [ $message ], $captured['contents'] );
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

		$provider = new GeminiProvider( '' );
		$message  = $provider->image_message( 'Describe it', 'image/jpeg', 'QUJD' );
		$provider->complete( new CompletionRequest( messages: [ $message ], metadata: [ 'feature' => 'seo' ] ) );

		$this->assertSame( [ $message ], $captured['messages'] );
	}
}
