<?php
/**
 * Unit tests for SiteRegistration::ensure_registered().
 *
 * @package Plume\Tests\Unit\Proxy
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Proxy\SiteRegistration;

/**
 * Covers the add-on facing registration helper.
 *
 * @since NEXT_VERSION
 */
class SiteRegistrationEnsureTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_registered_site_makes_no_request(): void {
		Functions\when( 'get_option' )->justReturn( 'tok_1' );
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertNull( SiteRegistration::ensure_registered() );
	}

	public function test_backoff_returns_the_unavailable_error_without_a_request(): void {
		Functions\when( 'get_option' )->alias(
			static fn( string $key, $default = false ) => 'plume_connection' === $key ? 'managed' : ( SiteRegistration::OPTION_TOKEN === $key ? '' : $default )
		);
		Functions\when( 'get_transient' )->justReturn( 1 );
		Functions\expect( 'wp_remote_get' )->never();

		$result = SiteRegistration::ensure_registered();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'not_registered', $result->get_error_code() );
	}

	public function test_failed_registration_is_recorded_and_returned(): void {
		Functions\when( 'get_option' )->alias(
			static fn( string $key, $default = false ) => 'plume_connection' === $key ? 'managed' : ( SiteRegistration::OPTION_TOKEN === $key ? '' : $default )
		);
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'offline' ) );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\expect( 'set_transient' )->once()->with( 'plume_reg_backoff', 1, \Mockery::type( 'int' ) );
		$log = ini_set( 'error_log', '/dev/null' );

		$result = SiteRegistration::ensure_registered();
		ini_set( 'error_log', (string) $log );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'http_request_failed', $result->get_error_code() );
	}

	public function test_successful_registration_returns_null(): void {
		$token = '';
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = false ) use ( &$token ) {
				if ( 'plume_connection' === $key ) {
					return 'managed';
				}
				return SiteRegistration::OPTION_TOKEN === $key ? $token : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $key, $value ) use ( &$token ) {
				if ( SiteRegistration::OPTION_TOKEN === $key ) {
					$token = $value;
				}
				return true;
			}
		);
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_remote_get' )->justReturn( [ 'challenge' ] );
		Functions\when( 'wp_remote_post' )->justReturn( [ 'register' ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static fn( array $r ) => [ 'challenge' ] === $r ? '{"challenge":"c1"}' : '{"token":"tok_new"}'
		);

		$this->assertNull( SiteRegistration::ensure_registered() );
		$this->assertSame( 'tok_new', $token );
	}
}
