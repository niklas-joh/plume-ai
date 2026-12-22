<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Usage;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Usage\UsageModule;
use Plume\Tiers\UsageBreakdown;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 4 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}

class UsageModuleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// Credit limits come from the hardcoded fallbacks, not a memoised Worker response.
		\Plume\Tiers\WorkerConfig::reset_memo();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		unset( $_GET['page'] );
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
	 * A fresh breakdown records the site-wide figure (#1107); the headline `used` on the
	 * same load must already reflect it, so the breakdown is fetched first.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_headline_reflects_a_freshly_fetched_site_figure(): void {
		$options = [ 'plume_site_token' => 'sometoken' ];
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( &$options ) {
				return $options[ $key ] ?? $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$options ) {
				$options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '3' );
		// Warm credit limit, cold breakdown cache.
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => UsageBreakdown::TRANSIENT === $key ? false : 100
		);
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\expect( 'wp_remote_get' )->once()->andReturn( [ 'response' => [ 'code' => 200 ] ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn(
			(string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
				[
					'months' => [
						[
							'month'    => gmdate( 'Y-m' ),
							'recorded' => true,
							'used'     => 77,
							'features' => [],
						],
					],
				]
			)
		);

		$data = UsageModule::get_usage( new \WP_REST_Request() )->data;

		self::assertSame( 77, $data['used'] );
		self::assertSame( 23, $data['remaining'] );
		self::assertSame(
			[ 'tier', 'tier_label', 'used', 'limit', 'remaining', 'can_use', 'reset_at', 'is_low', 'breakdown' ],
			array_keys( $data )
		);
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

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_adds_reset_at_and_is_low_from_one_meta_read(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\expect( 'get_user_meta' )->once()->andReturn( '85' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$data = UsageModule::get_usage( new \WP_REST_Request() )->data;

		self::assertMatchesRegularExpression( '/^\d{4}-\d{2}-01T00:00:00Z$/', $data['reset_at'] );
		self::assertSame( \Plume\Tiers\UsageTracker::get_reset_at_iso(), $data['reset_at'] );
		self::assertTrue( $data['is_low'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_is_not_low_below_the_threshold(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '79' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$data = UsageModule::get_usage( new \WP_REST_Request() )->data;

		self::assertFalse( $data['is_low'] );
	}

	/**
	 * pro_byok has no limit: is_low is false and reset_at still has the wire format.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_for_pro_byok_is_never_low(): void {
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'plume_site_tier' === $key ? 'pro_byok' : $default
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '99999' );

		$data = UsageModule::get_usage( new \WP_REST_Request() )->data;

		self::assertNull( $data['limit'] );
		self::assertFalse( $data['is_low'] );
		self::assertSame( \Plume\Tiers\UsageTracker::get_reset_at_iso(), $data['reset_at'] );
	}

	/**
	 * The Usage screen reads the status from GET /usage, so only the links are localised.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_enqueue_localises_links_but_no_credit_status(): void {
		$_GET['page'] = 'plume-usage';
		$captured     = null;
		Functions\stubs(
			[
				'wp_enqueue_script'          => null,
				'wp_enqueue_style'           => null,
				'wp_set_script_translations' => true,
				'wp_create_nonce'            => 'nonce',
				'rest_url'                   => 'http://example.test/wp-json/plume/v1',
				'esc_url_raw'                => null,
				'get_bloginfo'               => 'Test site',
				'current_user_can'           => true,
				'get_transient'              => false,
				'wp_get_environment_type'    => 'production',
			]
		);
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'http://example.test/wp-admin/' . $path );
		Functions\when( 'wp_localize_script' )->alias(
			function ( $handle, $name, $data ) use ( &$captured ) {
				$captured = $data;
			}
		);

		UsageModule::enqueue_assets( 'plume_page_plume-usage' );

		self::assertIsArray( $captured );
		self::assertSame( PLUME_WEBSITE_URL, $captured['websiteUrl'] );
		self::assertSame( 'http://example.test/wp-admin/admin.php?page=plume-settings', $captured['settingsUrl'] );
		self::assertArrayNotHasKey( 'creditStatus', $captured );
	}
}
