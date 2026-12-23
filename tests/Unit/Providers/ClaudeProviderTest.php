<?php
namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use PHPUnit\Framework\TestCase;

class ClaudeProviderTest extends TestCase {

	protected function setUp(): void    {
		parent::setUp();
		Monkey\setUp();
		// A successful managed call asks whether a region refusal is on record (RegionRefusal::clear_if_flagged()).
		Functions\when( 'get_transient' )->justReturn( false );
		// Safe default — individual tests can override. Returns the $default arg so
		// callers that pass a real default (e.g. 'free' for SITE_OPTION) get sensible values.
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
		// Routing is key-based (a configured key goes direct); this generic
		// get_option stub only satisfies incidental option reads.
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( 'sanitize_key' )->alias( fn($v) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn($v) => $v );
	}

	public function test_get_slug_returns_claude(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$this->assertSame( 'claude', $provider->get_slug() );
	}

	public function test_is_available_false_without_key(): void {
		// No API key and site not registered with the proxy → unavailable.
		Functions\when( 'get_option' )->justReturn( '' );
		$provider = new ClaudeProvider( '' );
		$this->assertFalse( $provider->is_available() );
	}

	public function test_is_available_true_with_key(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$this->assertTrue( $provider->is_available() );
	}

	public function test_is_available_true_without_key_when_site_registered(): void {
		// No API key but the site is registered → proxy routing is available,
		// regardless of tier (availability is never tier-dependent).
		Functions\when( 'get_option' )->justReturn( 'some-token' );
		$provider = new ClaudeProvider( '' );
		$this->assertTrue( $provider->is_available() );
	}

	public function test_is_available_false_without_key_when_site_not_registered(): void {
		Functions\when( 'get_option' )->justReturn( '' );
		$provider = new ClaudeProvider( '' );
		$this->assertFalse( $provider->is_available() );
	}

	public function test_complete_parses_response(): void {
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => [ [ 'type' => 'text', 'text' => 'Hello world' ] ],
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [ 'input_tokens' => 10, 'output_tokens' => 5 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );
		$this->mock_wpdb();

		$provider = new ClaudeProvider( 'sk-ant-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 'Hello world', $response->content );
		$this->assertSame( 10, $response->prompt_tokens );
	}

	public function test_complete_throws_on_api_error(): void {
		// Provider has its own key, so routing goes direct.
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 401 ],
			'body'     => json_encode( [ 'error' => [ 'message' => 'Unauthorised' ] ] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 401 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new ClaudeProvider( 'sk-ant-bad-key' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$this->expectException( ProviderException::class );
		$provider->complete( $request );
	}

	public function test_tool_use_response_returns_tool_call(): void {
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => [
					[
						'type'  => 'tool_use',
						'id'    => 'toolu_01',
						'name'  => 'get_recent_posts',
						'input' => [ 'count' => 5 ],
					],
				],
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [ 'input_tokens' => 20, 'output_tokens' => 8 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );
		$this->mock_wpdb();

		$provider = new ClaudeProvider( 'sk-ant-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'list posts' ] ] );
		$response = $provider->complete( $request );

		$this->assertTrue( $response->is_tool_call() );
		$this->assertSame( 'get_recent_posts', $response->tool_call['name'] );
		$this->assertSame( 'toolu_01', $response->tool_call['id'] );
		$this->assertSame( [ 'count' => 5 ], $response->tool_call['arguments'] );
		$this->assertSame( '', $response->content );
	}

	public function test_normal_response_not_tool_call(): void {
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => [ [ 'type' => 'text', 'text' => 'Hello world' ] ],
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [ 'input_tokens' => 10, 'output_tokens' => 5 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );
		$this->mock_wpdb();

		$provider = new ClaudeProvider( 'sk-ant-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertFalse( $response->is_tool_call() );
		$this->assertNull( $response->tool_call );
	}

	public function test_complete_routes_keyless_site_to_proxy_returns_error_when_not_registered(): void {
		// Called by ProxyClient::chat().
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		// Mock get_option to return empty token (site not registered — called by SiteRegistration::get_site_token()).
		Functions\when( 'get_option' )->alias( fn( $key ) => 'plume_connection' === $key ? 'managed' : '' );

		// is_wp_error must return true when passed the WP_Error returned by ProxyClient::chat().
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );

		// Stub translation functions used inside ProxyClient::chat().
		Functions\stubs( [ '__' => fn( $str ) => $str ] );

		$provider = new ClaudeProvider( '' );
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'Hi' ] ],
			max_tokens: 100,
		);

		// A keyless site routes through ProxyClient.
		// ProxyClient::chat() returns WP_Error('not_registered') when site token is missing.
		// ClaudeProvider converts this WP_Error to a ProviderException, preserving the
		// WP_Error code so ChatRestController can pass it through to the REST client.
		try {
			$provider->complete( $request );
			$this->fail( 'Expected a ProviderException to be thrown.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'not_registered', $e->get_error_code() );
		}
	}

	public function test_complete_routes_own_key_direct_not_via_proxy(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 2 );

		// A configured key routes to parent::do_complete() which calls wp_remote_post directly.
		// Stub wp_remote_post to return a valid response.
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => [ [ 'type' => 'text', 'text' => 'Direct API response' ] ],
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [ 'input_tokens' => 10, 'output_tokens' => 5 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		$this->mock_wpdb();

		$provider = new ClaudeProvider( 'sk-ant-byok-key' );
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'Hi' ] ],
			max_tokens: 100,
		);

		$response = $provider->complete( $request );

		// Verify it returned a direct API result (not a proxy result).
		$this->assertSame( 'Direct API response', $response->content );
	}

	public function test_complete_via_proxy_forwards_tools(): void {
		// Sets up $wpdb, get_current_user_id, sanitize_key, sanitize_text_field.
		$this->mock_wpdb();
		// SiteRegistration::get_site_token() reads this option; the provider is
		// constructed keyless below, which is what routes via the proxy.
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );

		$captured_body = null;
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$captured_body ) {
			$captured_body = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'content' => 'Here is a summary.',
					'usage'   => [ 'input_tokens' => 50, 'output_tokens' => 20 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		// The request carries the canonical list, which the proxy receives unchanged.
		$tools    = [ [ 'name' => 'get_post_content', 'description' => 'Get post content.', 'parameters' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ] ];
		$provider = new ClaudeProvider( '' ); // No API key — routes via proxy.
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'Summarise post 140' ] ],
			system:   'You MUST call get_post_content with post_id=140.',
			tools:    $tools,
		);

		$provider->complete( $request );

		$this->assertNotNull( $captured_body );
		$this->assertArrayHasKey( 'tools', $captured_body );
		$this->assertSame( 'get_post_content', $captured_body['tools'][0]['name'] );
		// Proxy body carries the canonical shape (parameters), not Claude's wire shape (input_schema).
		$this->assertArrayHasKey( 'parameters', $captured_body['tools'][0] );
		$this->assertArrayNotHasKey( 'input_schema', $captured_body['tools'][0] );
		$this->assertSame( $tools[0]['parameters'], $captured_body['tools'][0]['parameters'] );
	}

	public function test_complete_via_proxy_defaults_content_to_empty_string_when_absent(): void {
		$this->mock_wpdb();
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );

		// Proxy response omits the 'content' key entirely.
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'usage' => [ 'input_tokens' => 10, 'output_tokens' => 5 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new ClaudeProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( '', $response->content );
	}

	public function test_complete_via_proxy_maps_cache_tokens(): void {
		$this->mock_wpdb();
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );

		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => 'ok',
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [
					'input_tokens'                => 100,
					'output_tokens'               => 20,
					'cache_read_input_tokens'     => 800,
					'cache_creation_input_tokens' => 200,
				],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new ClaudeProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 100, $response->prompt_tokens );
		$this->assertSame( 800, $response->cache_read_tokens );
		$this->assertSame( 200, $response->cache_write_tokens );
	}

	public function test_complete_via_proxy_relays_tool_call(): void {
		$this->mock_wpdb();
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );

		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content'   => "I'll fetch that post for you.",
				'usage'     => [ 'input_tokens' => 20, 'output_tokens' => 10 ],
				'tool_call' => [ 'id' => 'toolu_01', 'name' => 'get_post_content', 'arguments' => [ 'post_id' => 42 ] ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new ClaudeProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'Summarise post 42' ] ] );
		$response = $provider->complete( $request );

		$this->assertTrue( $response->is_tool_call() );
		$this->assertSame( 'get_post_content', $response->tool_call['name'] );
		$this->assertSame( 'toolu_01', $response->tool_call['id'] );
		$this->assertSame( [ 'post_id' => 42 ], $response->tool_call['arguments'] );
		$this->assertSame( "I'll fetch that post for you.", $response->content );
	}

	public function test_complete_via_proxy_forwards_feature_from_request_metadata(): void {
		$this->mock_wpdb();
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );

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
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new ClaudeProvider( '' );
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'Write a post' ] ],
			metadata: [ 'feature' => 'generator' ],
		);
		$provider->complete( $request );

		$this->assertNotNull( $captured_body );
		$this->assertSame( 'generator', $captured_body['feature'] );
	}

	public function test_complete_via_proxy_forwards_surface_from_request_metadata(): void {
		$this->mock_wpdb();
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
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

		$provider = new ClaudeProvider( '' );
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
		$this->mock_wpdb();
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );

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
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new ClaudeProvider( '' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$provider->complete( $request );

		$this->assertNotNull( $captured_body );
		$this->assertSame( 'chat', $captured_body['feature'] );
	}

	public function test_build_system_field_returns_plain_string_for_short_system(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$method   = new \ReflectionMethod( $provider, 'build_system_field' );
		$result   = $method->invoke( $provider, 'Short prompt.' );
		$this->assertIsString( $result );
		$this->assertSame( 'Short prompt.', $result );
	}

	public function test_build_system_field_returns_cache_block_for_long_system(): void {
		$provider    = new ClaudeProvider( 'sk-ant-test' );
		$method      = new \ReflectionMethod( $provider, 'build_system_field' );
		$long_system = str_repeat( 'a', 8193 );
		$result      = $method->invoke( $provider, $long_system );
		$this->assertIsArray( $result );
		$this->assertCount( 1, $result );
		$this->assertSame( 'text', $result[0]['type'] );
		$this->assertSame( $long_system, $result[0]['text'] );
		$this->assertSame( [ 'type' => 'ephemeral' ], $result[0]['cache_control'] );
	}

	public function test_build_system_field_boundary_at_8192_chars_stays_plain_string(): void {
		$provider    = new ClaudeProvider( 'sk-ant-test' );
		$method      = new \ReflectionMethod( $provider, 'build_system_field' );
		$edge_system = str_repeat( 'b', 8192 );
		$result      = $method->invoke( $provider, $edge_system );
		$this->assertIsString( $result );
	}

	public function test_apply_tools_cache_control_marks_last_tool(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$method   = new \ReflectionMethod( $provider, 'apply_tools_cache_control' );
		$tools    = [
			[ 'name' => 'get_recent_posts', 'description' => '...', 'parameters' => [] ],
			[ 'name' => 'plan_post', 'description' => '...', 'parameters' => [] ],
		];

		$result = $method->invoke( $provider, $tools );

		$this->assertArrayNotHasKey( 'cache_control', $result[0] );
		$this->assertSame( [ 'type' => 'ephemeral' ], $result[1]['cache_control'] );
	}

	public function test_apply_tools_cache_control_returns_empty_array_unchanged(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$method   = new \ReflectionMethod( $provider, 'apply_tools_cache_control' );

		$result = $method->invoke( $provider, [] );

		$this->assertSame( [], $result );
	}

	public function test_build_body_adds_cache_control_to_last_tool(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$method   = new \ReflectionMethod( $provider, 'build_body' );
		$request  = new CompletionRequest(
			[ [ 'role' => 'user', 'content' => 'hi' ] ],
			tools: [
				[ 'name' => 'get_recent_posts', 'description' => '...', 'parameters' => [] ],
				[ 'name' => 'plan_post', 'description' => '...', 'parameters' => [] ],
			],
		);

		$body = $method->invoke( $provider, $request );

		$this->assertArrayNotHasKey( 'cache_control', $body['tools'][0] );
		$this->assertSame( [ 'type' => 'ephemeral' ], $body['tools'][1]['cache_control'] );
		$this->assertArrayNotHasKey( 'tool_choice', $body );
	}

	public function test_build_body_omits_tools_key_when_no_tools(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$method   = new \ReflectionMethod( $provider, 'build_body' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );

		$body = $method->invoke( $provider, $request );

		$this->assertArrayNotHasKey( 'tools', $body );
	}

	/**
	 * The request body an own-key call sends for a model, feature and transport.
	 *
	 * @param string      $model     Model id.
	 * @param string|null $feature   Feature in the request metadata; null leaves it out.
	 * @param bool        $streaming Whether the body is for a streaming call.
	 * @return array<string, mixed>
	 */
	private function body_for( string $model, ?string $feature = 'chat', bool $streaming = false ): array {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$method   = new \ReflectionMethod( $provider, 'build_body' );
		$request  = new CompletionRequest(
			[ [ 'role' => 'user', 'content' => 'hi' ] ],
			model: $model,
			metadata: null === $feature ? [] : [ 'feature' => $feature ],
		);
		return $method->invoke( $provider, $request, $streaming );
	}

	public function test_own_key_model_list_offers_the_current_models_and_keeps_older_ones(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );

		$this->assertSame( 'Claude Sonnet 5.6', $provider->get_models()['claude-sonnet-5-6'] );
		$this->assertSame( 'Claude Opus 5.6', $provider->get_models()['claude-opus-5-6'] );
		$this->assertSame( 'Claude Haiku 5.5', $provider->get_models()['claude-haiku-5-5'] );
		$this->assertArrayHasKey( 'claude-sonnet-4-6', $provider->get_models(), 'Models already offered stay offered' );
		$this->assertArrayHasKey( 'claude-haiku-4-5-20251001', $provider->get_models() );
		$this->assertArrayHasKey( 'claude-opus-4-6', $provider->get_models() );
		$this->assertSame( 'claude-sonnet-5-6', $provider->get_default_model() );
	}

	public function test_claude_5_6_body_asks_for_low_effort_with_room_to_think_for_every_feature(): void {
		foreach ( [ 'claude-sonnet-5-6', 'claude-opus-5-6' ] as $model ) {
			foreach ( [ 'chat', 'seo', 'generator', null ] as $feature ) {
				$plain = $this->body_for( 'claude-sonnet-4-6', $feature );
				$body  = $this->body_for( $model, $feature );

				$this->assertSame( [ 'effort' => 'low' ], $body['output_config'] );
				$this->assertSame( $plain['max_tokens'] + 1024, $body['max_tokens'] );
				$this->assertArrayNotHasKey( 'thinking', $body );
			}
		}
	}

	public function test_a_thinking_block_given_back_lets_the_api_drop_one_it_cannot_verify(): void {
		$sent = [];
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$history  = [
			[ 'role' => 'user', 'content' => 'hi' ],
			[ 'role' => 'assistant', 'content' => [ [ 'type' => 'thinking', 'thinking' => '', 'signature' => 'sig' ] ] ],
		];
		$build    = new \ReflectionMethod( $provider, 'build_body' );
		$args     = new \ReflectionMethod( $provider, 'http_args' );

		foreach ( [ 'claude-sonnet-5-6', 'claude-sonnet-4-6' ] as $model ) {
			$body           = $build->invoke( $provider, new CompletionRequest( $history, model: $model ) );
			$sent[ $model ] = [ $body, $args->invoke( $provider, $body, 30 )['headers'] ];
		}

		[ $body, $headers ] = $sent['claude-sonnet-5-6'];
		$this->assertSame( 'drop_block', $body['thinking']['block_binding']['prefix_mismatch_behavior'] );
		$this->assertSame( 'thinking-binding-controls-2026-08-01', $headers['anthropic-beta'] );
		[ $body, $headers ] = $sent['claude-sonnet-4-6'];
		$this->assertArrayNotHasKey( 'thinking', $body );
		$this->assertArrayNotHasKey( 'anthropic-beta', $headers );
	}

	public function test_a_reply_whose_tool_call_broke_its_schema_runs_no_tool(): void {
		Functions\when( '__' )->returnArg( 1 );
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$parse    = new \ReflectionMethod( $provider, 'parse_response' );

		try {
			$parse->invoke(
				$provider,
				[
					'stop_reason' => 'schema_enforcement_failed',
					'content'     => [ [ 'type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'plan_post', 'input' => [] ] ],
				],
				new CompletionRequest( [] )
			);
			$this->fail( 'A reply that broke its schema was accepted.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'schema_enforcement_failed', $e->get_error_code() );
			$may_resend = new \ReflectionMethod( $provider, 'may_resend' );
			$this->assertFalse( $may_resend->invoke( $provider, $e ), 'Not paid for twice.' );
		}
	}

	public function test_sonnet_5_5_chat_body_thinks_between_tools_at_a_constant_effort(): void {
		$body = $this->body_for( 'claude-sonnet-5-5', 'chat' );

		$this->assertSame( [ 'type' => 'between_tools' ], $body['thinking'] );
		$this->assertSame( [ 'effort' => 'medium' ], $body['output_config'] );
		$this->assertArrayNotHasKey( 'tool_choice', $body );
	}

	public function test_sonnet_5_5_body_without_a_feature_is_chat(): void {
		$body = $this->body_for( 'claude-sonnet-5-5', null );

		$this->assertSame( [ 'effort' => 'medium' ], $body['output_config'] );
	}

	public function test_sonnet_5_5_one_shot_body_thinks_between_tools_without_an_effort(): void {
		foreach ( [ 'seo', 'generator', 'images' ] as $feature ) {
			$body = $this->body_for( 'claude-sonnet-5-5', $feature );

			$this->assertSame( [ 'type' => 'between_tools' ], $body['thinking'], $feature );
			$this->assertArrayNotHasKey( 'output_config', $body, $feature );
		}
	}

	public function test_haiku_5_5_body_turns_thinking_off_for_every_feature(): void {
		foreach ( [ 'chat', 'seo', 'generator' ] as $feature ) {
			$body = $this->body_for( 'claude-haiku-5-5', $feature );

			$this->assertSame( [ 'type' => 'disabled' ], $body['thinking'], $feature );
			$this->assertArrayNotHasKey( 'output_config', $body, $feature );
		}
	}

	public function test_streaming_body_carries_the_same_thinking_settings(): void {
		$sonnet = $this->body_for( 'claude-sonnet-5-5', 'chat', true );
		$haiku  = $this->body_for( 'claude-haiku-5-5', 'chat', true );

		$this->assertSame( [ 'type' => 'between_tools' ], $sonnet['thinking'] );
		$this->assertSame( [ 'effort' => 'medium' ], $sonnet['output_config'] );
		$this->assertSame( [ 'type' => 'disabled' ], $haiku['thinking'] );
	}

	/**
	 * @dataProvider older_models
	 */
	public function test_older_models_keep_the_request_body_they_always_had( string $model ): void {
		$body = $this->body_for( $model, 'chat' );

		$this->assertArrayNotHasKey( 'thinking', $body );
		$this->assertArrayNotHasKey( 'output_config', $body );
		$this->assertSame( [ 'model', 'max_tokens', 'messages' ], array_keys( $body ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function older_models(): array {
		return [
			'opus 4.6'   => [ 'claude-opus-4-6' ],
			'sonnet 4.6' => [ 'claude-sonnet-4-6' ],
			'haiku 4.5'  => [ 'claude-haiku-4-5-20251001' ],
		];
	}

	public function test_complete_parses_cache_tokens_in_response(): void {
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => [ [ 'type' => 'text', 'text' => 'Cached reply' ] ],
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [
					'input_tokens'                  => 100,
					'output_tokens'                 => 20,
					'cache_read_input_tokens'       => 800,
					'cache_creation_input_tokens'   => 200,
				],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		$this->mock_wpdb();

		$provider = new ClaudeProvider( 'sk-ant-test' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 800, $response->cache_read_tokens );
		$this->assertSame( 200, $response->cache_write_tokens );
		$this->assertSame( 'Cached reply', $response->content );
	}

	public function test_tools_injected_in_request_body(): void {
		$captured_body = null;
		Functions\when( 'wp_remote_post' )->alias( function( $url, $args ) use ( &$captured_body ) {
			$captured_body = json_decode( $args['body'], true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [
					'content' => [ [ 'type' => 'text', 'text' => 'done' ] ],
					'model'   => 'claude-sonnet-4-6',
					'usage'   => [ 'input_tokens' => 5, 'output_tokens' => 2 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );
		$this->mock_wpdb();

		$tools    = [ [ 'name' => 'get_recent_posts', 'description' => 'Fetches recent posts.' ] ];
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$request  = new CompletionRequest(
			messages: [ [ 'role' => 'user', 'content' => 'list posts' ] ],
			tools: $tools,
		);
		$provider->complete( $request );

		$this->assertArrayHasKey( 'tools', $captured_body );
		$this->assertSame( 'get_recent_posts', $captured_body['tools'][0]['name'] );
		$this->assertSame( 'Fetches recent posts.', $captured_body['tools'][0]['description'] );
		$this->assertSame( [ 'type' => 'ephemeral' ], $captured_body['tools'][0]['cache_control'] );
	}

	// ── Opt-in usage events (NEXT_VERSION) ────────────────────────────────────

	private function telemetry_route_of( ClaudeProvider $provider ): string {
		return ( new \ReflectionMethod( $provider, 'telemetry_route' ) )->invoke( $provider );
	}

	public function test_telemetry_route_is_proxy_without_a_key_and_byok_with_one(): void {
		$this->assertSame( 'proxy', $this->telemetry_route_of( new ClaudeProvider( '' ) ) );
		$this->assertSame( 'byok', $this->telemetry_route_of( new ClaudeProvider( 'sk-ant-test' ) ) );
	}

	public function test_network_failure_carries_the_wp_error_code(): void {
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new ClaudeProvider( 'sk-ant-test' );
		try {
			$provider->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ) );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'http_request_failed', $e->get_error_code() );
			$this->assertSame( 'claude', $e->get_provider() );
		}
	}

	public function test_generate_image_throws_image_unsupported(): void {
		try {
			( new ClaudeProvider( 'sk-ant-test' ) )->generate_image( 'a cat' );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'image_unsupported', $e->get_error_code() );
		}
	}

	// ── Image input for alt text (#1155) ─────────────────────────────────────

	public function test_image_message_builds_an_anthropic_image_block_before_the_text(): void {
		$message = ( new ClaudeProvider( 'sk-ant-test' ) )->image_message( 'Describe it', 'image/png', 'QUJD' );

		$this->assertSame(
			[
				'role'    => 'user',
				'content' => [
					[
						'type'   => 'image',
						'source' => [
							'type'       => 'base64',
							'media_type' => 'image/png',
							'data'       => 'QUJD',
						],
					],
					[
						'type' => 'text',
						'text' => 'Describe it',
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
					'content' => [ [ 'type' => 'text', 'text' => 'ok' ] ],
					'usage'   => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
				] ),
			];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new ClaudeProvider( 'sk-ant-test' );
		$message  = $provider->image_message( 'Describe it', 'image/jpeg', 'QUJD' );
		$provider->complete( new CompletionRequest( messages: [ $message ] ) );

		$this->assertSame( [ $message ], $captured['messages'] );
	}

	public function test_image_message_reaches_the_proxy_unchanged(): void {
		$this->mock_wpdb();
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'get_option' )->justReturn( 'mock-site-token' );
		Functions\stubs( [ '__' => fn( $str ) => $str ] );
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
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

		$provider = new ClaudeProvider( '' );
		$message  = $provider->image_message( 'Describe it', 'image/jpeg', 'QUJD' );
		$provider->complete( new CompletionRequest( messages: [ $message ], metadata: [ 'feature' => 'seo' ] ) );

		$this->assertSame( [ $message ], $captured['messages'] );
	}
}
