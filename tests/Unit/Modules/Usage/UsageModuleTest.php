<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Usage;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Usage\UsageModule;
use Plume\Tiers\UsageBreakdown;
use PHPUnit\Framework\TestCase;

class UsageModuleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_register_hooks_admin_enqueue_scripts(): void {
		UsageModule::register();
		self::assertSame(
			10,
			has_action( 'admin_enqueue_scripts', [ UsageModule::class, 'enqueue_assets' ] )
		);
	}

	public function test_register_hooks_rest_api_init(): void {
		UsageModule::register();
		self::assertSame(
			10,
			has_action( 'rest_api_init', [ UsageModule::class, 'register_routes' ] )
		);
	}

	public function test_get_usage_returns_expected_shape(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '1200' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$request  = new \WP_REST_Request();
		$response = UsageModule::get_usage( $request );
		$data     = $response->data;

		self::assertArrayHasKey( 'tier',      $data );
		self::assertArrayHasKey( 'used',      $data );
		self::assertArrayHasKey( 'limit',     $data );
		self::assertArrayHasKey( 'remaining', $data );
		self::assertArrayHasKey( 'can_use',   $data );
		self::assertSame( 1200, $data['used'] );
		// Unregistered (empty token via the get_option default stub): no breakdown.
		self::assertArrayHasKey( 'breakdown', $data );
		self::assertNull( $data['breakdown'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_returns_the_cached_breakdown_without_a_request(): void {
		$breakdown = [
			'months' => [
				[
					'month'    => '2026-11',
					'recorded' => true,
					'features' => [
						'chat'      => [
							'credits' => 5,
							'actions' => 2,
						],
						'generator' => [
							'credits' => 0,
							'actions' => 0,
						],
						'seo'       => [
							'credits' => 0,
							'actions' => 0,
						],
						'images'    => [
							'credits' => 0,
							'actions' => 0,
						],
					],
					'total'    => [
						'credits' => 5,
						'actions' => 2,
					],
				],
			],
		];
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'plume_site_token' === $key ? 'sometoken' : $default
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '0' );
		// Key-aware: a blanket stub would also feed UsageTracker's credit-limit transient.
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => UsageBreakdown::TRANSIENT === $key ? $breakdown : false
		);
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		// UsageTracker may still fetch /v1/config for its limit; the breakdown must not fetch.
		Functions\when( 'wp_remote_get' )->alias(
			static function ( string $url ) {
				self::assertStringNotContainsString( '/v1/usage-breakdown', $url );
				return new \WP_Error( 'http_request_failed', 'offline' );
			}
		);

		$data = UsageModule::get_usage( new \WP_REST_Request() )->data;

		self::assertSame( $breakdown, $data['breakdown'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_adds_a_human_plan_label(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '0' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$data = UsageModule::get_usage( new \WP_REST_Request() )->data;

		self::assertArrayHasKey( 'tier_label', $data );
		self::assertNotSame( $data['tier'], $data['tier_label'] );
		self::assertStringNotContainsString( '_', $data['tier_label'] );
	}
}
