<?php
/**
 * Unit tests for CreditStatus, the credit state shown on every Plume screen.
 *
 * @package Plume\Tests\Unit\Tiers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Tiers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\UsageTracker;
use Plume\Tiers\WorkerConfig;

/**
 * @since NEXT_VERSION
 */
class CreditStatusTest extends TestCase {

	/** @var string|false Original CLAUDE_API_KEY environment value. */
	private string|false $original_env;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		WorkerConfig::reset_memo();
		$this->original_env = getenv( 'CLAUDE_API_KEY' );
		putenv( 'CLAUDE_API_KEY' );
	}

	protected function tearDown(): void {
		if ( false === $this->original_env ) {
			putenv( 'CLAUDE_API_KEY' );
		} else {
			putenv( 'CLAUDE_API_KEY=' . $this->original_env );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub a site on $tier with $used credits this month and a remembered credit limit.
	 *
	 * @param int         $used     Credits used.
	 * @param string      $tier     Site tier.
	 * @param int         $limit    Remembered credit limit.
	 * @param string|null $provider Stored default provider (null = option unset).
	 */
	private function stub_site( int $used, string $tier = 'free', int $limit = 100, ?string $provider = null ): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( (string) $used );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		$stored = WorkerAnswers::remembered( 'free', [], [ 'credit_limit' => $limit ] );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( $tier, $provider, $stored ) {
				if ( 'plume_worker_config' === $key ) {
					return $stored;
				}
				if ( 'plume_site_tier' === $key ) {
					return $tier;
				}
				if ( 'plume_default_provider' === $key && null !== $provider ) {
					return $provider;
				}
				return $default;
			}
		);
	}

	public function test_null_for_pro_byok(): void {
		$this->stub_site( 999, 'pro_byok' );
		$this->assertNull( CreditStatus::for_user() );
	}

	public function test_null_for_a_zero_limit(): void {
		$this->stub_site( 0, 'free', 0 );
		$this->assertNull( CreditStatus::for_user() );
	}

	public function test_half_used_is_not_low(): void {
		$this->stub_site( 50 );

		$status = CreditStatus::for_user();

		$this->assertSame( 50, $status['percent_used'] );
		$this->assertFalse( $status['is_low'] );
		$this->assertSame( UsageTracker::get_reset_at_iso(), $status['reset_at'] );
	}

	public function test_exactly_the_threshold_is_low(): void {
		$this->stub_site( 80 );
		$this->assertTrue( CreditStatus::for_user()['is_low'] );
	}

	public function test_just_below_the_threshold_is_not_low(): void {
		$this->stub_site( 79 );
		$this->assertFalse( CreditStatus::for_user()['is_low'] );
	}

	public function test_above_the_threshold_is_low(): void {
		$this->stub_site( 85 );
		$this->assertTrue( CreditStatus::for_user()['is_low'] );
	}

	public function test_percent_is_capped_at_100(): void {
		$this->stub_site( 999 );
		$this->assertSame( 100, CreditStatus::for_user()['percent_used'] );
	}

	public function test_percent_is_floored(): void {
		// 999/1000 = 99.9%: never shown as 100% before the limit is really reached.
		$this->stub_site( 999, 'free', 1000 );
		$this->assertSame( 99, CreditStatus::for_user()['percent_used'] );
	}

	public function test_own_key_default_is_not_low_but_keeps_the_reset_date(): void {
		putenv( 'CLAUDE_API_KEY=sk-test' );
		$this->stub_site( 85 );

		$status = CreditStatus::for_user();

		$this->assertNotNull( $status );
		$this->assertFalse( $status['is_low'] );
		$this->assertSame( UsageTracker::get_reset_at_iso(), $status['reset_at'] );
	}

	public function test_ollama_default_is_not_low(): void {
		$this->stub_site( 85, 'free', 100, 'ollama' );
		$this->assertFalse( CreditStatus::for_user()['is_low'] );
	}

	public function test_empty_default_provider_is_treated_as_claude(): void {
		$this->stub_site( 85, 'free', 100, '' );
		$this->assertTrue( CreditStatus::for_user()['is_low'] );
	}

	public function test_pro_managed_is_low_above_the_threshold(): void {
		$this->stub_site( 425, 'pro_managed', 500 );
		$this->assertTrue( CreditStatus::for_user()['is_low'] );
	}

	/**
	 * Screens localise this on every load, so a warm cache must mean no outbound call:
	 * neither the managed catalogue (resolve_text_slug()) nor /v1/config.
	 */
	public function test_makes_no_worker_request_on_a_warm_cache(): void {
		$this->stub_site( 85, 'free', 100, 'openai' );
		Functions\expect( 'wp_remote_get' )->never();

		CreditStatus::for_user();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Editors receive this: it must never carry used, limit, remaining or the tier.
	 */
	public function test_carries_only_percent_low_flag_and_reset_date(): void {
		$this->stub_site( 85, 'pro_managed', 500 );

		$this->assertSame( [ 'percent_used', 'is_low', 'reset_at' ], array_keys( CreditStatus::for_user() ) );
	}

	/**
	 * Another author's spend (the site-wide figure, #1107) drives the warning, while
	 * the editor payload still carries only the three keys.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_site_wide_figure_drives_the_percent_without_changing_the_keys(): void {
		$this->stub_site( 10, 'free', 100 );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'plume_site_tier' === $key ) {
					return 'free';
				}
				if ( UsageTracker::SITE_USED_OPTION === $key ) {
					return [
						'month' => gmdate( 'Y_m' ),
						'used'  => 90,
					];
				}
				return $default;
			}
		);

		$status = CreditStatus::for_user();

		$this->assertSame( [ 'percent_used', 'is_low', 'reset_at' ], array_keys( $status ) );
		$this->assertSame( 90, $status['percent_used'] );
		$this->assertTrue( $status['is_low'] );
	}

	public function test_from_usage_reads_the_given_summary(): void {
		$this->stub_site( 0 );
		Functions\expect( 'get_user_meta' )->never();

		$status = CreditStatus::from_usage(
			[
				'used'  => 90,
				'limit' => 100,
			]
		);

		$this->assertSame( 90, $status['percent_used'] );
		$this->assertTrue( $status['is_low'] );
		$this->assertNull( CreditStatus::from_usage( [ 'used' => 5, 'limit' => null ] ) );
	}
}
