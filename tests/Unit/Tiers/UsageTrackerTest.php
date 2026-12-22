<?php

namespace Plume\Tests\Unit\Tiers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tiers\UsageTracker;

class UsageTrackerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		// Default site-tier lookup returns the supplied default so tests focused on
		// per-user meta resolution do not need to stub the new SITE_OPTION read.
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
	}

	protected function tearDown(): void {
		// Restore a valid $wpdb baseline so log_usage() does not crash in later test classes.
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_get_usage_returns_correct_structure_for_free_user(): void {
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		Functions\expect( 'get_current_user_id' )->once()->andReturn( 1 );
		Functions\expect( 'get_user_meta' )
			->once()->with( 1, $month_key, true )->andReturn( '25000' );
		// get_user_tier() resolves to 'free' (site option default); get_cached_credit_limit()
		// hits its transient cache miss and falls back to FALLBACK_LIMIT.
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$usage = UsageTracker::get_usage();

		$this->assertSame( 'free', $usage['tier'] );
		$this->assertSame( 25000, $usage['used'] );
		$this->assertSame( UsageTracker::FALLBACK_LIMIT, $usage['limit'] );
		$this->assertTrue( $usage['can_use'] );
	}

	public function test_get_usage_can_use_is_always_true(): void {
		// can_use is hardcoded true — the Worker's KV ledger is the sole enforcement
		// point now; the local mirror is for dashboard display only.
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		Functions\expect( 'get_user_meta' )
			->once()->with( 2, $month_key, true )->andReturn( '999999999' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$usage = UsageTracker::get_usage( 2 );
		$this->assertTrue( $usage['can_use'] );
	}

	public function test_get_usage_pro_byok_is_always_unlimited(): void {
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		// pro_byok lives on the site option.
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) =>
				'plume_site_tier' === $key ? 'pro_byok' : $default
		);
		Functions\expect( 'get_user_meta' )
			->once()->with( 3, $month_key, true )->andReturn( '999999' );

		$usage = UsageTracker::get_usage( 3 );
		$this->assertTrue( $usage['can_use'] );
		$this->assertNull( $usage['limit'] );
		$this->assertNull( $usage['remaining'] );
	}

	public function test_log_usage_performs_atomic_sql_increment(): void {
		global $wpdb;
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		$wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wpdb->usermeta      = 'wp_usermeta';
		$wpdb->rows_affected = 1;
		$wpdb->shouldReceive( 'prepare' )
			->once()
			->andReturnUsing( fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

		Functions\expect( 'get_current_user_id' )->once()->andReturn( 1 );

		UsageTracker::log_usage( 500 );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * The direct UPDATE bypasses the meta API, so the user-meta cache must be cleared
	 * or credit_status in the same request would read the pre-increment value.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_log_usage_clears_the_user_meta_cache_after_the_update(): void {
		global $wpdb;

		$wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wpdb->usermeta      = 'wp_usermeta';
		$wpdb->rows_affected = 1;
		$wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing( fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

		Functions\expect( 'wp_cache_delete' )->once()->with( 7, 'user_meta' )->andReturn( true );
		Functions\expect( 'add_user_meta' )->never();

		UsageTracker::log_usage( 3, 7 );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * add_user_meta() invalidates the cache itself, so no extra delete is needed.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_log_usage_insert_path_does_not_clear_the_cache_twice(): void {
		global $wpdb;

		$wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wpdb->usermeta      = 'wp_usermeta';
		$wpdb->rows_affected = 0;
		$wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing( fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'query' )->once()->andReturn( 0 );

		Functions\expect( 'add_user_meta' )->once()->andReturn( true );
		Functions\expect( 'wp_cache_delete' )->never();

		UsageTracker::log_usage( 3, 7 );
		$this->addToAssertionCount( 1 );
	}

	// ── get_reset_at() / get_reset_at_iso() / format_reset_sentence() ─────────

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_reset_at_is_midnight_utc_on_the_first_of_next_month(): void {
		$utc = new \DateTimeZone( 'UTC' );

		$this->assertSame( '2026-12-01T00:00:00Z', UsageTracker::get_reset_at_iso( new \DateTimeImmutable( '2026-11-21 12:00:00', $utc ) ) );
		$this->assertSame( '2026-12-01T00:00:00Z', UsageTracker::get_reset_at_iso( new \DateTimeImmutable( '2026-11-30 23:59:59', $utc ) ), 'Last second of the month.' );
		$this->assertSame( '2027-01-01T00:00:00Z', UsageTracker::get_reset_at_iso( new \DateTimeImmutable( '2026-12-01 00:00:00', $utc ) ), 'First instant of the month.' );
		$this->assertSame( '2027-01-01T00:00:00Z', UsageTracker::get_reset_at_iso( new \DateTimeImmutable( '2026-12-15 08:00:00', $utc ) ), 'December rolls into January.' );
		$this->assertSame( 'UTC', UsageTracker::get_reset_at( new \DateTimeImmutable( '2026-11-21', $utc ) )->getTimezone()->getName() );
	}

	/**
	 * The month is the UTC month, whatever zone the reference time is given in.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_get_reset_at_uses_the_utc_month_for_any_input_zone(): void {
		// 00:30 on 1 December in Stockholm is still 30 November in UTC.
		$now = new \DateTimeImmutable( '2026-12-01 00:30:00', new \DateTimeZone( 'Europe/Stockholm' ) );

		$this->assertSame( '2026-12-01T00:00:00Z', UsageTracker::get_reset_at_iso( $now ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_reset_at_ignores_the_php_default_timezone(): void {
		$original = date_default_timezone_get();
		date_default_timezone_set( 'America/Los_Angeles' );
		try {
			// 20:00 UTC on 30 November is still November in UTC (and in Los Angeles).
			$iso = UsageTracker::get_reset_at_iso( new \DateTimeImmutable( '2026-11-30 20:00:00', new \DateTimeZone( 'UTC' ) ) );
			$now = UsageTracker::get_reset_at();
		} finally {
			date_default_timezone_set( $original );
		}

		$this->assertSame( '2026-12-01T00:00:00Z', $iso );
		$this->assertSame( 'UTC', $now->getTimezone()->getName() );
		$this->assertSame( '00:00:00', $now->format( 'H:i:s' ) );
		$this->assertSame( '01', $now->format( 'd' ) );
	}

	/**
	 * Stub wp_date() and the time format as WordPress would for a site in $timezone.
	 *
	 * @param string $timezone Site timezone.
	 */
	private function simulate_site_timezone( string $timezone ): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'time_format' === $key ? 'g:i a' : $default
		);
		Functions\when( 'wp_date' )->alias(
			fn( string $format, int $ts ) => ( new \DateTimeImmutable( '@' . $ts ) )
				->setTimezone( new \DateTimeZone( $timezone ) )
				->format( $format )
		);
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_format_reset_sentence_names_the_day_for_a_utc_site(): void {
		$this->simulate_site_timezone( 'UTC' );

		$this->assertSame(
			'Credits reset on 1 December.',
			UsageTracker::format_reset_sentence( new \DateTimeImmutable( '2026-11-21 12:00:00', new \DateTimeZone( 'UTC' ) ) )
		);
	}

	/**
	 * Parity fixture: tests/js/credits.test.js expects the same sentence for the same
	 * moment and timezone from formatCreditsReset().
	 *
	 * @since NEXT_VERSION
	 */
	public function test_format_reset_sentence_west_of_utc_adds_the_time(): void {
		$this->simulate_site_timezone( 'America/Los_Angeles' );

		$this->assertSame(
			'Credits reset on 30 November at 4:00 pm.',
			UsageTracker::format_reset_sentence( new \DateTimeImmutable( '2026-11-21 12:00:00', new \DateTimeZone( 'UTC' ) ) )
		);
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_format_reset_sentence_east_of_utc_adds_the_time(): void {
		$this->simulate_site_timezone( 'Europe/Stockholm' );

		$this->assertSame(
			'Credits reset on 1 December at 1:00 am.',
			UsageTracker::format_reset_sentence( new \DateTimeImmutable( '2026-11-21 12:00:00', new \DateTimeZone( 'UTC' ) ) )
		);
	}

	public function test_log_usage_falls_back_to_insert_when_no_row_exists(): void {
		global $wpdb;
		$month_key = 'plume_credits_' . gmdate( 'Y_m' );

		$wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wpdb->usermeta      = 'wp_usermeta';
		$wpdb->rows_affected = 0; // No existing row.
		$wpdb->shouldReceive( 'prepare' )
			->once()
			->andReturnUsing( fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'query' )->once()->andReturn( 0 );

		Functions\expect( 'get_current_user_id' )->once()->andReturn( 1 );
		Functions\expect( 'add_user_meta' )
			->once()
			->with( 1, $month_key, 500, true )
			->andReturn( true );

		UsageTracker::log_usage( 500 );
		$this->addToAssertionCount( 1 );
	}

	public function test_log_usage_skips_db_write_when_credits_are_zero(): void {
		// BYOK users bypass the Worker — credits_charged is always 0 for them.
		// Ensure no DB write occurs to avoid a no-op UPDATE on every chat message.
		global $wpdb;
		$wpdb           = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wpdb->usermeta = 'wp_usermeta';
		$wpdb->shouldReceive( 'query' )->never();

		UsageTracker::log_usage( 0 );
		$this->addToAssertionCount( 1 );
	}

	public function test_get_current_month_key_returns_expected_format(): void {
		$key = UsageTracker::get_current_month_key();

		$this->assertMatchesRegularExpression( '/^plume_credits_\d{4}_\d{2}$/', $key );
		$this->assertSame( 'plume_credits_' . gmdate( 'Y_m' ), $key );
	}

	// ── check_limit() removed entirely — no replacement method, no stub ───────

	public function test_check_limit_method_does_not_exist(): void {
		$this->assertFalse(
			method_exists( UsageTracker::class, 'check_limit' ),
			'check_limit() must be removed — the Worker KV ledger is the sole enforcement point now.'
		);
	}

	// ── get_cached_credit_limit() ──────────────────────────────────────────────

	public function test_get_cached_credit_limit_returns_cached_transient_value_on_hit(): void {
		Functions\expect( 'get_transient' )
			->once()
			->with( 'plume_credit_limit_free' )
			->andReturn( 100 );
		Functions\expect( 'set_transient' )->never();
		// No fetch attempted on a cache hit.
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertSame( 100, UsageTracker::get_cached_credit_limit( 'free' ) );
	}

	public function test_get_cached_credit_limit_returns_null_for_pro_byok(): void {
		Functions\expect( 'get_transient' )->never();
		Functions\expect( 'set_transient' )->never();
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertNull( UsageTracker::get_cached_credit_limit( 'pro_byok' ) );
	}

	public function test_get_cached_credit_limit_falls_back_to_hardcoded_value_when_site_is_unregistered(): void {
		Functions\expect( 'get_transient' )
			->once()->with( 'plume_credit_limit_pro_managed' )->andReturn( false );
		// SiteRegistration::get_site_token() reads this option; empty means unregistered.
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'plume_site_token' === $key ? '' : $default
		);
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'set_transient' )
			->once()
			->with( 'plume_credit_limit_pro_managed', UsageTracker::PRO_MANAGED_CREDITS, \DAY_IN_SECONDS )
			->andReturn( true );

		$this->assertSame( UsageTracker::PRO_MANAGED_CREDITS, UsageTracker::get_cached_credit_limit( 'pro_managed' ) );
	}

	public function test_get_cached_credit_limit_uses_live_worker_value_on_success(): void {
		Functions\expect( 'get_transient' )
			->once()->with( 'plume_credit_limit_pro_managed' )->andReturn( false );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'plume_site_token' === $key ? 'sometoken' : $default
		);
		Functions\expect( 'wp_remote_get' )
			->once()
			->andReturn( [ 'response' => [ 'code' => 200 ] ] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( json_encode( [ 'credit_limit' => 1_000_000, 'tier' => 'pro_managed' ] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		Functions\expect( 'set_transient' )
			->once()
			->with( 'plume_credit_limit_pro_managed', 1_000_000, \DAY_IN_SECONDS )
			->andReturn( true );

		$this->assertSame( 1_000_000, UsageTracker::get_cached_credit_limit( 'pro_managed' ) );
	}

	public function test_get_cached_credit_limit_falls_back_when_worker_call_fails(): void {
		Functions\expect( 'get_transient' )
			->once()->with( 'plume_credit_limit_free' )->andReturn( false );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'plume_site_token' === $key ? 'sometoken' : $default
		);
		Functions\expect( 'wp_remote_get' )->once()->andReturn( new \WP_Error( 'http_request_failed', 'timeout' ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\expect( 'set_transient' )
			->once()
			->with( 'plume_credit_limit_free', UsageTracker::FREE_CREDITS, \DAY_IN_SECONDS )
			->andReturn( true );

		$this->assertSame( UsageTracker::FREE_CREDITS, UsageTracker::get_cached_credit_limit( 'free' ) );
	}

	public function test_get_cached_credit_limit_falls_back_when_worker_response_is_malformed(): void {
		Functions\expect( 'get_transient' )
			->once()->with( 'plume_credit_limit_free' )->andReturn( false );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'plume_site_token' === $key ? 'sometoken' : $default
		);
		Functions\expect( 'wp_remote_get' )->once()->andReturn( [ 'response' => [ 'code' => 200 ] ] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		// Body has no credit_limit field at all.
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( json_encode( [ 'tier' => 'free' ] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		Functions\expect( 'set_transient' )
			->once()
			->with( 'plume_credit_limit_free', UsageTracker::FREE_CREDITS, \DAY_IN_SECONDS )
			->andReturn( true );

		$this->assertSame( UsageTracker::FREE_CREDITS, UsageTracker::get_cached_credit_limit( 'free' ) );
	}

	public function test_get_cached_credit_limit_falls_back_when_worker_tier_disagrees_with_requested_tier(): void {
		// TierManager::get_user_tier() can downgrade an unverified pro site to 'free'
		// locally while the Worker's SiteRecord still says 'pro_managed' (issue #932).
		// The mismatch must be rejected so the wrong-tier value is never cached under
		// the 'free' key.
		Functions\expect( 'get_transient' )
			->once()->with( 'plume_credit_limit_free' )->andReturn( false );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'plume_site_token' === $key ? 'sometoken' : $default
		);
		Functions\expect( 'wp_remote_get' )->once()->andReturn( [ 'response' => [ 'code' => 200 ] ] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( json_encode( [ 'credit_limit' => 500, 'tier' => 'pro_managed' ] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		Functions\expect( 'set_transient' )
			->once()
			->with( 'plume_credit_limit_free', UsageTracker::FREE_CREDITS, \DAY_IN_SECONDS )
			->andReturn( true );

		$this->assertSame( UsageTracker::FREE_CREDITS, UsageTracker::get_cached_credit_limit( 'free' ) );
	}

	public function test_get_cached_credit_limit_falls_back_when_worker_returns_non_200(): void {
		Functions\expect( 'get_transient' )
			->once()->with( 'plume_credit_limit_free' )->andReturn( false );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'plume_site_token' === $key ? 'sometoken' : $default
		);
		// Worker responds 500 with a body — the non-200 branch must fall back to the constant.
		Functions\expect( 'wp_remote_get' )->once()->andReturn( [ 'response' => [ 'code' => 500 ] ] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 500 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( 'Internal Server Error' );
		Functions\expect( 'set_transient' )
			->once()
			->with( 'plume_credit_limit_free', UsageTracker::FREE_CREDITS, \DAY_IN_SECONDS )
			->andReturn( true );

		$this->assertSame( UsageTracker::FREE_CREDITS, UsageTracker::get_cached_credit_limit( 'free' ) );
	}

	// ── Site-wide used figure (#1107) ────────────────────────────────────────

	/**
	 * Stub the options get_usage() reads: the site tier and the site-wide used figure.
	 *
	 * @param mixed  $site_used Stored plume_site_used value, or null when the option is unset.
	 * @param string $tier      Site tier.
	 * @return void
	 */
	private function stub_site_used( mixed $site_used, string $tier = 'free' ): void {
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( $site_used, $tier ) {
				if ( 'plume_site_tier' === $key ) {
					return $tier;
				}
				if ( UsageTracker::SITE_USED_OPTION === $key && null !== $site_used ) {
					return $site_used;
				}
				return $default;
			}
		);
		Functions\when( 'get_transient' )->justReturn( 100 );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_site_used_option_name_is_pinned(): void {
		$this->assertSame( 'plume_site_used', UsageTracker::SITE_USED_OPTION );
	}

	/**
	 * Another author's spend makes the site figure higher than this user's meta.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_uses_the_site_figure_when_it_is_higher(): void {
		$this->stub_site_used(
			[
				'month' => gmdate( 'Y_m' ),
				'used'  => 85,
			]
		);
		Functions\when( 'get_user_meta' )->justReturn( '10' );

		$usage = UsageTracker::get_usage( 1 );

		$this->assertSame( 85, $usage['used'] );
		$this->assertSame( 15, $usage['remaining'] );
	}

	/**
	 * The service's count can go down (a reset, a new site token), and the local
	 * counter must not hold the screen at the old total.
	 *
	 * @dataProvider lower_site_figures
	 * @since NEXT_VERSION
	 * @param int $site_used Figure the Worker reported.
	 */
	public function test_get_usage_uses_the_site_figure_when_user_meta_is_higher( int $site_used ): void {
		$this->stub_site_used(
			[
				'month' => gmdate( 'Y_m' ),
				'used'  => $site_used,
			]
		);
		Functions\when( 'get_user_meta' )->justReturn( '100' );

		$usage = UsageTracker::get_usage( 1 );

		$this->assertSame( $site_used, $usage['used'] );
		$this->assertSame( 100 - $site_used, $usage['remaining'] );
	}

	/**
	 * @return array<string, array{0: int}>
	 */
	public static function lower_site_figures(): array {
		return [
			'lower' => [ 82 ],
			'zero'  => [ 0 ],
		];
	}

	/**
	 * Last month's figure must never show as this month's usage.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_ignores_a_site_figure_from_another_month(): void {
		$this->stub_site_used(
			[
				'month' => '1999_12',
				'used'  => 99,
			]
		);
		Functions\when( 'get_user_meta' )->justReturn( '10' );

		$this->assertSame( 10, UsageTracker::get_usage( 1 )['used'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_falls_back_to_user_meta_when_the_option_is_missing(): void {
		$this->stub_site_used( null );
		Functions\when( 'get_user_meta' )->justReturn( '12' );

		$this->assertSame( 12, UsageTracker::get_usage( 1 )['used'] );
	}

	/**
	 * @dataProvider malformed_site_used
	 * @since NEXT_VERSION
	 * @param mixed $stored Malformed stored option.
	 */
	public function test_get_usage_ignores_a_malformed_site_figure( mixed $stored ): void {
		$this->stub_site_used( $stored );
		Functions\when( 'get_user_meta' )->justReturn( '12' );

		$this->assertSame( 12, UsageTracker::get_usage( 1 )['used'] );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function malformed_site_used(): array {
		return [
			'string'        => [ 'garbage' ],
			'missing used'  => [ [ 'month' => gmdate( 'Y_m' ) ] ],
			'missing month' => [ [ 'used' => 90 ] ],
			'non-int used'  => [
				[
					'month' => gmdate( 'Y_m' ),
					'used'  => 'ninety',
				],
			],
		];
	}

	/**
	 * Every admin screen calls get_usage(): it must never reach the Worker.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_makes_no_http_request(): void {
		$this->stub_site_used(
			[
				'month' => gmdate( 'Y_m' ),
				'used'  => 50,
			]
		);
		Functions\when( 'get_user_meta' )->justReturn( '10' );
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_remote_request' )->never();
		Functions\expect( 'update_option' )->never();

		UsageTracker::get_usage( 1 );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Consumers (and the editor payload built on it) rely on this exact shape.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_get_usage_key_set_is_unchanged_with_a_site_figure(): void {
		$this->stub_site_used(
			[
				'month' => gmdate( 'Y_m' ),
				'used'  => 50,
			]
		);
		Functions\when( 'get_user_meta' )->justReturn( '10' );

		$this->assertSame( [ 'tier', 'used', 'limit', 'remaining', 'can_use' ], array_keys( UsageTracker::get_usage( 1 ) ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_record_site_used_stores_the_first_figure_of_the_month_non_autoloaded(): void {
		$this->stub_site_used( null );
		Functions\expect( 'update_option' )
			->once()
			->with(
				UsageTracker::SITE_USED_OPTION,
				[
					'month' => gmdate( 'Y_m' ),
					'used'  => 42,
				],
				false
			)
			->andReturn( true );

		UsageTracker::record_site_used( 42, gmdate( 'Y-m' ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_record_site_used_replaces_a_figure_from_an_earlier_month_even_when_lower(): void {
		$this->stub_site_used(
			[
				'month' => '1999_12',
				'used'  => 400,
			]
		);
		Functions\expect( 'update_option' )
			->once()
			->with(
				UsageTracker::SITE_USED_OPTION,
				[
					'month' => gmdate( 'Y_m' ),
					'used'  => 3,
				],
				false
			)
			->andReturn( true );

		UsageTracker::record_site_used( 3, gmdate( 'Y-m' ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_record_site_used_raises_the_figure_within_the_month(): void {
		$this->stub_site_used(
			[
				'month' => gmdate( 'Y_m' ),
				'used'  => 40,
			]
		);
		Functions\expect( 'update_option' )
			->once()
			->with(
				UsageTracker::SITE_USED_OPTION,
				[
					'month' => gmdate( 'Y_m' ),
					'used'  => 41,
				],
				false
			)
			->andReturn( true );

		UsageTracker::record_site_used( 41, gmdate( 'Y-m' ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @dataProvider lower_site_figures
	 * @since NEXT_VERSION
	 * @param int $used Reported figure.
	 */
	public function test_record_site_used_lowers_the_figure_within_the_month( int $used ): void {
		$this->stub_site_used(
			[
				'month' => gmdate( 'Y_m' ),
				'used'  => 100,
			]
		);
		Functions\expect( 'update_option' )
			->once()
			->with(
				UsageTracker::SITE_USED_OPTION,
				[
					'month' => gmdate( 'Y_m' ),
					'used'  => $used,
				],
				false
			)
			->andReturn( true );

		UsageTracker::record_site_used( $used, gmdate( 'Y-m' ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_record_site_used_skips_the_write_when_the_figure_is_unchanged(): void {
		$this->stub_site_used(
			[
				'month' => gmdate( 'Y_m' ),
				'used'  => 40,
			]
		);
		Functions\expect( 'update_option' )->never();

		UsageTracker::record_site_used( 40, gmdate( 'Y-m' ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * A figure for a month other than the plugin's current UTC month (the Worker's
	 * month-boundary case) is not stored.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_record_site_used_ignores_a_stale_month(): void {
		$this->stub_site_used( null );
		Functions\expect( 'update_option' )->never();

		$previous = ( new \DateTimeImmutable( 'first day of last month', new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m' );
		UsageTracker::record_site_used( 90, $previous );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Integral floats and numeric strings are what JSON decoding can yield for a whole number.
	 *
	 * @dataProvider integral_reports
	 * @since NEXT_VERSION
	 * @param mixed $used     Reported figure.
	 * @param int   $expected Stored figure.
	 */
	public function test_record_site_used_accepts_integral_values( mixed $used, int $expected ): void {
		$this->stub_site_used( null );
		Functions\expect( 'update_option' )
			->once()
			->with(
				UsageTracker::SITE_USED_OPTION,
				[
					'month' => gmdate( 'Y_m' ),
					'used'  => $expected,
				],
				false
			)
			->andReturn( true );

		UsageTracker::record_site_used( $used, gmdate( 'Y-m' ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @return array<string, array{0: mixed, 1: int}>
	 */
	public static function integral_reports(): array {
		return [
			'zero'           => [ 0, 0 ],
			'integral float' => [ 12.0, 12 ],
			'numeric string' => [ '12', 12 ],
			'at the bound'   => [ UsageTracker::SITE_USED_MAX, UsageTracker::SITE_USED_MAX ],
		];
	}

	/**
	 * The Worker's response is not trusted.
	 *
	 * @dataProvider invalid_reports
	 * @since NEXT_VERSION
	 * @param mixed $used  Reported figure.
	 * @param mixed $month Reported month.
	 */
	public function test_record_site_used_ignores_invalid_input( mixed $used, mixed $month ): void {
		$this->stub_site_used( null );
		Functions\expect( 'update_option' )->never();

		UsageTracker::record_site_used( $used, $month );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public static function invalid_reports(): array {
		$month = gmdate( 'Y-m' );
		return [
			'missing used'      => [ null, $month ],
			'non-numeric used'  => [ 'lots', $month ],
			'negative used'     => [ -5, $month ],
			'missing month'     => [ 10, null ],
			'malformed month'   => [ 10, 'November' ],
			'underscored month' => [ 10, gmdate( 'Y_m' ) ],
			'huge numeric str'  => [ '1e30', $month ],
			'huge float'        => [ 1e20, $month ],
			'fractional float'  => [ 1.5, $month ],
			'fractional string' => [ '1.5', $month ],
			'negative int'      => [ -1, $month ],
			'above the bound'   => [ UsageTracker::SITE_USED_MAX + 1, $month ],
			'bool'              => [ true, $month ],
		];
	}
}
