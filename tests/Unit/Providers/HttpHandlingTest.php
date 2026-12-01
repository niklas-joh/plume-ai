<?php
/**
 * Characterisation of the HTTP request and response handling shared by the four providers.
 *
 * @package Plume\Tests
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\AbstractProvider;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\GeminiProvider;
use Plume\Providers\OllamaProvider;
use Plume\Providers\OpenAIProvider;
use Plume\Providers\HttpTimeout;
use Plume\Providers\ProviderException;
use Plume\Tests\Helpers\StreamingHttpFake;
use PHPUnit\Framework\TestCase;

/**
 * Pins the request args, the response mapping and the error messages of every provider,
 * so that moving the shared code into AbstractProvider cannot change behaviour.
 */
class HttpHandlingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn( $r ) => is_array( $r ) ? ( $r['response']['code'] ?? '' ) : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => is_array( $r ) ? ( $r['body'] ?? '' ) : '' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: class-string, 1: string, 2: bool, 3: array<string, string>}>
	 *         Class, slug, whether the error body nests the message under error.message, and the exact auth headers.
	 */
	public static function providers(): array {
		return [
			'claude' => [ ClaudeProvider::class, 'claude', true, [ 'x-api-key' => 'test-key', 'anthropic-version' => '2023-06-01' ] ],
			'openai' => [ OpenAIProvider::class, 'openai', true, [ 'Authorization' => 'Bearer test-key' ] ],
			'gemini' => [ GeminiProvider::class, 'gemini', true, [] ],
			'ollama' => [ OllamaProvider::class, 'ollama', false, [] ],
		];
	}

	private function make( string $class ): AbstractProvider {
		return OllamaProvider::class === $class ? new $class() : new $class( 'test-key' );
	}

	/**
	 * Call the provider's private post() the way do_complete() does.
	 *
	 * @param AbstractProvider $provider Provider.
	 * @param int              $timeout  Timeout in seconds.
	 * @return array
	 */
	private function post( AbstractProvider $provider, int $timeout = 33 ): array {
		$method = new \ReflectionMethod( $provider, 'post' );
		$method->setAccessible( true );
		return $method->invoke( $provider, '/path', [ 'a' => 1 ], $timeout );
	}

	/**
	 * @param array|\WP_Error $result What wp_remote_post() returns.
	 */
	private function stub_post( array|\WP_Error $result ): void {
		Functions\when( 'wp_remote_post' )->justReturn( $result );
	}

	/**
	 * @param array<string, string> $headers Headers as sent.
	 * @return array<string, string> Keys lower-cased.
	 */
	private static function lower( array $headers ): array {
		return array_change_key_case( $headers, CASE_LOWER );
	}

	/**
	 * @dataProvider providers
	 */
	public function test_request_args_carry_timeout_json_body_and_auth_headers( string $class, string $slug, bool $nested, array $auth ): void {
		$sent = null;
		Functions\when( 'wp_remote_post' )->alias(
			static function ( string $url, array $args ) use ( &$sent ) {
				$sent = $args;
				return [ 'response' => [ 'code' => 200 ], 'body' => '{}' ];
			}
		);

		$this->post( $this->make( $class ), 33 );

		self::assertSame( 33, $sent['timeout'] );
		self::assertSame( '{"a":1}', $sent['body'] );
		$expected                 = self::lower( $auth );
		$expected['content-type'] = 'application/json';
		$actual                   = self::lower( $sent['headers'] );
		ksort( $expected );
		ksort( $actual );
		self::assertSame( $expected, $actual );
		foreach ( $auth as $name => $value ) {
			self::assertSame( $value, $sent['headers'][ $name ], "Header {$name} keeps its exact name and value." );
		}
	}

	/**
	 * @dataProvider providers
	 */
	public function test_a_2xx_response_returns_the_decoded_body( string $class, string $slug, bool $nested ): void {
		$this->stub_post( [ 'response' => [ 'code' => 200 ], 'body' => '{"ok":true,"n":[1,2]}' ] );
		self::assertSame( [ 'ok' => true, 'n' => [ 1, 2 ] ], $this->post( $this->make( $class ) ) );
	}

	/**
	 * @dataProvider providers
	 */
	public function test_an_empty_or_invalid_2xx_body_returns_an_empty_array( string $class ): void {
		$this->stub_post( [ 'response' => [ 'code' => 200 ], 'body' => '' ] );
		self::assertSame( [], $this->post( $this->make( $class ) ) );

		$this->stub_post( [ 'response' => [ 'code' => 204 ], 'body' => 'not json' ] );
		self::assertSame( [], $this->post( $this->make( $class ) ) );
	}

	/**
	 * @dataProvider providers
	 */
	public function test_a_non_timeout_wp_error_keeps_message_code_and_slug( string $class, string $slug ): void {
		$this->stub_post( new \WP_Error( 'http_request_failed', 'Connection refused' ) );
		try {
			$this->post( $this->make( $class ) );
			self::fail( 'Expected a ProviderException.' );
		} catch ( ProviderException $e ) {
			self::assertSame( 'Connection refused', $e->getMessage() );
			self::assertSame( $slug, $e->get_provider() );
			self::assertSame( 0, $e->get_http_status() );
			self::assertSame( 'http_request_failed', $e->get_error_code() );
			self::assertSame( [], $e->get_raw_response() );
		}
	}

	/**
	 * @dataProvider providers
	 */
	public function test_a_timeout_wp_error_throws_a_provider_exception_with_the_provider_slug( string $class, string $slug ): void {
		$this->stub_post( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		try {
			$this->post( $this->make( $class ) );
			self::fail( 'Expected a ProviderException.' );
		} catch ( ProviderException $e ) {
			self::assertSame( $slug, $e->get_provider() );
			self::assertSame( HttpTimeout::ERROR_CODE, $e->get_error_code() );
		}
	}

	/**
	 * @dataProvider providers
	 */
	public function test_a_non_2xx_response_uses_the_providers_error_message_shape( string $class, string $slug, bool $nested ): void {
		$body = $nested ? [ 'error' => [ 'message' => 'Bad key' ] ] : [ 'error' => 'Bad key' ];
		$this->stub_post( [ 'response' => [ 'code' => 401 ], 'body' => json_encode( $body ) ] );
		try {
			$this->post( $this->make( $class ) );
			self::fail( 'Expected a ProviderException.' );
		} catch ( ProviderException $e ) {
			self::assertSame( 'Bad key', $e->getMessage() );
			self::assertSame( $slug, $e->get_provider() );
			self::assertSame( 401, $e->get_http_status() );
			self::assertSame( $body, $e->get_raw_response() );
		}
	}

	/**
	 * @dataProvider providers
	 */
	public function test_a_non_2xx_response_without_a_usable_body_reports_the_status( string $class, string $slug ): void {
		foreach ( [ '', 'Bad gateway', '{"detail":"x"}' ] as $raw ) {
			$this->stub_post( [ 'response' => [ 'code' => 502 ], 'body' => $raw ] );
			try {
				$this->post( $this->make( $class ) );
				self::fail( 'Expected a ProviderException.' );
			} catch ( ProviderException $e ) {
				self::assertSame( 'HTTP 502', $e->getMessage() );
				self::assertSame( $slug, $e->get_provider() );
				self::assertSame( 502, $e->get_http_status() );
			}
		}
	}

	/**
	 * @dataProvider providers
	 */
	public function test_a_streamed_non_2xx_response_throws_the_same_exception_as_post( string $class, string $slug, bool $nested ): void {
		$body = $nested ? [ 'error' => [ 'message' => 'Bad key' ] ] : [ 'error' => 'Bad key' ];
		StreamingHttpFake::install( (string) json_encode( $body ), [], 400 );

		try {
			$this->make( $class )->stream( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ), fn() => null );
			self::fail( 'Expected a ProviderException.' );
		} catch ( ProviderException $e ) {
			self::assertSame( 'Bad key', $e->getMessage() );
			self::assertSame( $slug, $e->get_provider() );
			self::assertSame( 400, $e->get_http_status() );
			self::assertSame( $body, $e->get_raw_response() );
		}
	}

	/**
	 * @dataProvider providers
	 */
	public function test_streamed_requests_send_the_same_auth_headers( string $class, string $slug, bool $nested, array $auth ): void {
		$fake = StreamingHttpFake::install( '{}', [], 400 );
		try {
			$this->make( $class )->stream( new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ] ), fn() => null );
		} catch ( ProviderException ) {
			// The 400 is expected; only the request that was sent matters here.
		}
		$headers = $fake->requests[0]['args']['headers'];
		foreach ( $auth as $name => $value ) {
			self::assertSame( $value, $headers[ $name ] );
		}
		self::assertSame( 'application/json', self::lower( $headers )['content-type'] );
	}
}
