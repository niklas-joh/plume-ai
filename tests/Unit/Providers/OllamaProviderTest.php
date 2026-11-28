<?php
namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\OllamaProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use PHPUnit\Framework\TestCase;

class OllamaProviderTest extends TestCase {

	protected function setUp(): void    { parent::setUp(); Monkey\setUp(); }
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
		Functions\when( 'sanitize_key' )->alias( fn($v) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn($v) => $v );
	}

	public function test_get_slug_returns_ollama(): void {
		$this->assertSame( 'ollama', ( new OllamaProvider() )->get_slug() );
	}

	public function test_returns_content_for_local_completion(): void {
		$this->mock_wpdb();
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'message'           => [ 'content' => 'Local response' ],
				'model'             => 'llama3.2',
				'prompt_eval_count' => 6,
				'eval_count'        => 3,
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( fn($v) => json_encode($v) );

		$provider = new OllamaProvider();
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] );
		$response = $provider->complete( $request );

		$this->assertSame( 'Local response', $response->content );
	}

	public function test_generate_image_throws(): void {
		$provider = new OllamaProvider();
		$this->expectException( ProviderException::class );
		$provider->generate_image( 'a cat' );
	}

	public function test_generate_image_throws_image_unsupported(): void {
		try {
			( new OllamaProvider() )->generate_image( 'a cat' );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'image_unsupported', $e->get_error_code() );
		}
	}

	public function test_telemetry_route_is_ollama(): void {
		$provider = new OllamaProvider();
		$this->assertSame( 'ollama', ( new \ReflectionMethod( $provider, 'telemetry_route' ) )->invoke( $provider ) );
	}

	public function test_network_failure_carries_the_wp_error_code(): void {
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'Connection refused' ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		try {
			( new OllamaProvider() )->complete( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ) );
			$this->fail( 'Expected ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'http_request_failed', $e->get_error_code() );
		}
	}

	public function test_image_message_is_null_because_ollama_models_are_not_known_to_see_images(): void {
		$provider = new OllamaProvider( 'http://localhost:11434', 'llama3.2' );

		$this->assertNull( $provider->image_message( 'Describe it', 'image/jpeg', 'QUJD' ) );
	}
}
