<?php
/**
 * Unit tests for the Extension API facade.
 *
 * @package Plume\Tests\Unit\Extension
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Extension;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Extension\Api;
use Plume\Proxy\SiteRegistration;

/**
 * Covers Plume\Extension\Api.
 *
 * @since NEXT_VERSION
 */
class ApiTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_version_major_is_one(): void {
		$this->assertSame( 1, Api::VERSION_MAJOR );
	}

	public function test_supports_only_listed_capabilities(): void {
		$this->assertTrue( Api::supports( 'licence.link' ) );
		$this->assertTrue( Api::supports( 'registration.ensure' ) );
		$this->assertTrue( Api::supports( 'tier.sync' ) );
		$this->assertTrue( Api::supports( 'background.skills' ) );
		$this->assertTrue( Api::supports( 'background.drafting' ) );
		$this->assertTrue( Api::supports( 'connection.chosen' ) );
		$this->assertFalse( Api::supports( 'seo.snapshot' ) );
		$this->assertFalse( Api::supports( '' ) );
	}

	public function test_site_token_returns_the_stored_token(): void {
		Functions\when( 'get_option' )->alias(
			static fn( string $key, $default = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'tok_123' : $default
		);

		$this->assertSame( 'tok_123', Api::site_token() );
	}

	public function test_ensure_registered_returns_null_when_already_registered(): void {
		Functions\when( 'get_option' )->alias(
			static fn( string $key, $default = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'tok_123' : $default
		);
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_post' )->never();

		$this->assertNull( Api::ensure_registered() );
	}

	public function test_sync_tier_reports_an_unregistered_site(): void {
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( '__' )->returnArg();
		Functions\expect( 'wp_remote_get' )->never();

		$result = Api::sync_tier();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'not_registered', $result->get_error_code() );
	}

	public function test_link_licence_reports_an_unregistered_site_without_a_request(): void {
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( '__' )->returnArg();
		Functions\expect( 'wp_remote_post' )->never();

		$result = Api::link_licence( '777', '888' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'not_registered', $result->get_error_code() );
	}

	public function test_start_background_run_reports_an_unknown_skill(): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => $value );
		Functions\expect( 'as_enqueue_async_action' )->never();
		Functions\expect( 'as_schedule_single_action' )->never();

		$result = Api::start_background_run( 'no_such_skill', 1, 0 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'unknown_skill', $result->get_error_code() );
	}
}
