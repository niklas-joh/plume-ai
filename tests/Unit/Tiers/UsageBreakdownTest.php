<?php
/**
 * Unit tests for UsageBreakdown.
 *
 * @package Plume\Tests\Unit\Tiers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Tiers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageBreakdown;
use Plume\Tiers\UsageTracker;
use Plume\Tiers\WorkerConfig;

/**
 * Covers the GET /v1/usage-breakdown client.
 *
 * @since NEXT_VERSION
 */
class UsageBreakdownTest extends TestCase {

	private const ZERO = [
		'credits' => 0,
		'actions' => 0,
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub the options read by get(): the site token and the site tier.
	 *
	 * @param string $token Site token; an empty string models an unregistered site.
	 * @param string $tier  Site tier.
	 */
	private function stub_site( string $token, string $tier = 'free' ): void {
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = false ) use ( $token, $tier ) {
				if ( 'plume_site_token' === $key ) {
					return $token;
				}
				if ( TierManager::SITE_OPTION === $key ) {
					return $tier;
				}
				return $default;
			}
		);
	}

	/**
	 * Stub a cold cache and a Worker response.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Raw response body.
	 */
	private function stub_response( int $code, string $body ): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'wp_remote_get' )->once()->andReturn( [ 'response' => [ 'code' => $code ] ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $body );
	}

	/**
	 * Build a Worker month entry.
	 *
	 * @param string               $month    Month key.
	 * @param array<string, mixed> $features Raw features.
	 * @param bool                 $recorded Recorded flag.
	 * @return array<string, mixed>
	 */
	private function month( string $month, array $features = [], bool $recorded = true ): array {
		return [
			'month'    => $month,
			'recorded' => $recorded,
			'features' => $features,
		];
	}

	/**
	 * Expect the failure sentinel to be cached for one minute, and nothing else.
	 *
	 * Strict: any other set_transient() call, such as one to LAST_GOOD_TRANSIENT,
	 * matches no expectation and fails the test.
	 */
	private function expect_failure_cached(): void {
		Functions\expect( 'set_transient' )
			->once()
			->with( UsageBreakdown::TRANSIENT, 'unavailable', MINUTE_IN_SECONDS );
	}

	/**
	 * Record every set_transient() call.
	 *
	 * @return \ArrayObject<int, array<int, mixed>> Recorded argument lists, filled as calls happen.
	 */
	private function record_set_transient(): \ArrayObject {
		$calls = new \ArrayObject();
		Functions\when( 'set_transient' )->alias(
			static function ( ...$args ) use ( $calls ): bool {
				$calls[] = $args;
				return true;
			}
		);
		return $calls;
	}

	/**
	 * Stub the site and the last-good transient for get_cached(), which must never fetch.
	 *
	 * @param mixed  $cached Value of LAST_GOOD_TRANSIENT.
	 * @param string $token  Site token.
	 * @param string $tier   Site tier.
	 */
	private function stub_cached( mixed $cached, string $token = 'sometoken', string $tier = 'free' ): void {
		$this->stub_site( $token, $tier );
		Functions\when( 'get_transient' )->alias(
			static fn( string $key ) => UsageBreakdown::LAST_GOOD_TRANSIENT === $key ? $cached : false
		);
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'update_option' )->never();
	}

	/**
	 * Run get() against a 200 body and return the result.
	 *
	 * @param array<string, mixed> $body Response body.
	 * @return array<string, mixed>|null
	 */
	private function get_with_body( array $body ): ?array {
		$this->stub_site( 'sometoken' );
		$this->stub_response( 200, (string) wp_json_encode_for_test( $body ) );
		Functions\when( 'set_transient' )->justReturn( true );

		return UsageBreakdown::get();
	}

	/**
	 * The current month's `used` is stored as the site-wide figure (#1107).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_records_the_current_months_used_figure(): void {
		Functions\expect( 'update_option' )
			->once()
			->with(
				UsageTracker::SITE_USED_OPTION,
				[
					'month' => gmdate( 'Y-m' ),
					'used'  => 64,
				],
				false
			)
			->andReturn( true );

		$result = $this->get_with_body(
			[
				'months' => [
					array_merge( $this->month( gmdate( 'Y-m' ) ), [ 'used' => 64 ] ),
				],
			]
		);

		$this->assertNotNull( $result );
		// The normalised shape is unchanged: `used` is recorded, not passed through.
		$this->assertArrayNotHasKey( 'used', $result['months'][0] );
	}

	/**
	 * A `used` on any other month is never stored as this month's figure.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_ignores_a_used_figure_on_another_month(): void {
		Functions\expect( 'update_option' )->never();

		$this->get_with_body(
			[
				'months' => [
					array_merge( $this->month( '2020-01' ), [ 'used' => 64 ] ),
				],
			]
		);
		$this->addToAssertionCount( 1 );
	}

	/**
	 * An older Worker sends no `used`: nothing is written.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_records_nothing_without_a_used_figure(): void {
		Functions\expect( 'update_option' )->never();

		$this->get_with_body( [ 'months' => [ $this->month( gmdate( 'Y-m' ) ) ] ] );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_features_constant_is_pinned_to_the_worker_list(): void {
		$this->assertSame( [ 'chat', 'generator', 'seo', 'images', 'picture' ], UsageBreakdown::FEATURES );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_unregistered_site_returns_null_without_a_request(): void {
		$this->stub_site( '' );
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'get_transient' )->never();

		$this->assertNull( UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_byok_site_returns_null_without_a_request(): void {
		$this->stub_site( 'sometoken', 'pro_byok' );
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertNull( UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_cached_array_is_returned_without_a_request(): void {
		$cached = [ 'months' => [] ];
		$this->stub_site( 'sometoken' );
		Functions\when( 'get_transient' )->alias(
			static fn( string $key ) => UsageBreakdown::TRANSIENT === $key ? $cached : false
		);
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertSame( $cached, UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_cached_failure_returns_null_without_a_request(): void {
		$this->stub_site( 'sometoken' );
		Functions\when( 'get_transient' )->justReturn( 'unavailable' );
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertNull( UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_sends_bearer_token_and_shared_timeout(): void {
		$this->stub_site( 'sometoken' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\expect( 'wp_remote_get' )
			->once()
			->with(
				\Mockery::pattern( '#/v1/usage-breakdown$#' ),
				[
					'headers' => [ 'Authorization' => 'Bearer sometoken' ],
					'timeout' => WorkerConfig::TIMEOUT,
				]
			)
			->andReturn( [ 'response' => [ 'code' => 404 ] ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 404 );

		$this->assertNull( UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_valid_body_is_normalised_dense_with_a_php_total_and_cached_for_five_minutes(): void {
		$this->stub_site( 'sometoken' );
		$this->stub_response(
			200,
			(string) wp_json_encode_for_test(
				[
					'months' => [
						array_merge(
							$this->month(
								'2026-11',
								[
									'chat'      => [
										'credits' => 42,
										'actions' => 17,
									],
									'generator' => [
										'credits' => 30,
										'actions' => 3,
									],
								]
							),
							// A stray total is ignored; the plugin computes its own.
							[
								'total' => [
									'credits' => 999,
									'actions' => 999,
								],
							]
						),
						$this->month( '2026-10', [], false ),
					],
				]
			)
		);

		$expected = [
			'months' => [
				[
					'month'    => '2026-11',
					'recorded' => true,
					'features' => [
						'chat'      => [
							'credits' => 42,
							'actions' => 17,
						],
						'generator' => [
							'credits' => 30,
							'actions' => 3,
						],
						'seo'       => self::ZERO,
						'images'    => self::ZERO,
						'picture'   => self::ZERO,
					],
					'total'    => [
						'credits' => 72,
						'actions' => 20,
					],
				],
				[
					'month'    => '2026-10',
					'recorded' => false,
					'features' => [
						'chat'      => self::ZERO,
						'generator' => self::ZERO,
						'seo'       => self::ZERO,
						'images'    => self::ZERO,
						'picture'   => self::ZERO,
					],
					'total'    => self::ZERO,
				],
			],
		];

		$calls = $this->record_set_transient();

		$this->assertSame( $expected, UsageBreakdown::get() );
		$this->assertSame(
			[
				[ UsageBreakdown::TRANSIENT, $expected, 5 * MINUTE_IN_SECONDS ],
				[ UsageBreakdown::LAST_GOOD_TRANSIENT, $expected, DAY_IN_SECONDS ],
			],
			$calls->getArrayCopy()
		);
	}

	/**
	 * An older Worker's 404 must not erase the last good copy the PHP screens read.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_failure_never_writes_the_last_good_copy(): void {
		$this->stub_site( 'sometoken' );
		$this->stub_response( 404, '{"error":"Not found"}' );
		$calls = $this->record_set_transient();

		$this->assertNull( UsageBreakdown::get() );
		$this->assertSame( [ [ UsageBreakdown::TRANSIENT, 'unavailable', MINUTE_IN_SECONDS ] ], $calls->getArrayCopy() );
	}

	/**
	 * A breakdown whose newest month is $month.
	 *
	 * @param string $month Month key.
	 * @return array<string, mixed>
	 */
	private function cached_breakdown( string $month ): array {
		return [
			'months' => [
				[
					'month'    => $month,
					'recorded' => true,
					'features' => [
						'chat'      => self::ZERO,
						'generator' => [
							'credits' => 6,
							'actions' => 2,
						],
						'seo'       => self::ZERO,
						'images'    => self::ZERO,
						'picture'   => self::ZERO,
					],
					'total'    => [
						'credits' => 6,
						'actions' => 2,
					],
				],
			],
		];
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_cached_returns_the_current_months_copy_without_a_request(): void {
		$cached = $this->cached_breakdown( gmdate( 'Y-m' ) );
		$this->stub_cached( $cached );

		$this->assertSame( $cached, UsageBreakdown::get_cached() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_cached_is_null_for_byok_and_unregistered_sites(): void {
		$cached = $this->cached_breakdown( gmdate( 'Y-m' ) );

		$this->stub_cached( $cached, 'sometoken', 'pro_byok' );
		$this->assertNull( UsageBreakdown::get_cached() );

		$this->stub_cached( $cached, '' );
		$this->assertNull( UsageBreakdown::get_cached() );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function unusable_cache_provider(): array {
		$last_month = gmdate( 'Y-m', (int) strtotime( 'first day of last month', time() ) );
		return [
			'missing'        => [ false ],
			'failure'        => [ 'unavailable' ],
			'not an array'   => [ 42 ],
			'no months'      => [ [ 'total' => [] ] ],
			'empty months'   => [ [ 'months' => [] ] ],
			'last month'     => [ [ 'months' => [ [ 'month' => $last_month ] ] ] ],
			'month not text' => [ [ 'months' => [ [ 'month' => 202611 ] ] ] ],
		];
	}

	/**
	 * The copy can be a day old, so last month's figures must not read as this month's.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $cached Value of LAST_GOOD_TRANSIENT.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'unusable_cache_provider' )]
	public function test_get_cached_is_null_without_a_current_month_copy( mixed $cached ): void {
		$this->stub_cached( $cached );

		$this->assertNull( UsageBreakdown::get_cached() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_wp_error_returns_null_and_caches_the_failure(): void {
		$this->stub_site( 'sometoken' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'wp_remote_get' )->once()->andReturn( new \WP_Error( 'http_request_failed', 'timeout' ) );
		$this->expect_failure_cached();

		$this->assertNull( UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_404_from_an_older_worker_returns_null_and_caches_the_failure(): void {
		$this->stub_site( 'sometoken' );
		$this->stub_response( 404, '{"error":"Not found"}' );
		$this->expect_failure_cached();

		$this->assertNull( UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_non_json_body_returns_null_and_caches_the_failure(): void {
		$this->stub_site( 'sometoken' );
		$this->stub_response( 200, 'not json' );
		$this->expect_failure_cached();

		$this->assertNull( UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_months_that_is_not_a_list_returns_null_and_caches_the_failure(): void {
		$this->stub_site( 'sometoken' );
		$this->stub_response( 200, '{"months":{"a":{"month":"2026-11"}}}' );
		$this->expect_failure_cached();

		$this->assertNull( UsageBreakdown::get() );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_remote_numbers_are_coerced_to_non_negative_integers(): void {
		$result = $this->get_with_body(
			[
				'months' => [
					$this->month(
						'2026-11',
						[
							'chat'      => [
								'credits' => -5,
								'actions' => 'abc',
							],
							'generator' => [
								'credits' => '7',
								'actions' => 3.9,
							],
							'unicorn'   => [
								'credits' => 50,
								'actions' => 50,
							],
						]
					),
				],
			]
		);

		$features = $result['months'][0]['features'];
		$this->assertSame( self::ZERO, $features['chat'] );
		$this->assertSame(
			[
				'credits' => 7,
				'actions' => 3,
			],
			$features['generator']
		);
		$this->assertSame( UsageBreakdown::FEATURES, array_keys( $features ) );
		$this->assertSame(
			[
				'credits' => 7,
				'actions' => 3,
			],
			$result['months'][0]['total']
		);
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_bad_months_are_skipped_and_at_most_three_are_kept(): void {
		$result = $this->get_with_body(
			[
				'months' => [
					$this->month( '2026-13' ),
					$this->month( 'November' ),
					'not an entry',
					$this->month( '2026-11' ),
					$this->month( '2026-10' ),
					$this->month( '2026-09' ),
					$this->month( '2026-08' ),
				],
			]
		);

		$this->assertSame(
			[ '2026-11', '2026-10', '2026-09' ],
			array_column( $result['months'], 'month' )
		);
	}
}

// Lightweight helper: wp_json_encode() is not loaded in unit tests.
if ( ! function_exists( __NAMESPACE__ . '\\wp_json_encode_for_test' ) ) {
	/**
	 * Encode a fixture as JSON.
	 *
	 * @param mixed $data Fixture.
	 * @return string|false
	 */
	function wp_json_encode_for_test( mixed $data ) {
		return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test fixture only.
	}
}
