<?php
/**
 * Tests for the WordPress AI Client's hourly image ceilings.
 *
 * @package Plume\Tests\Unit\Modules\Images
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ImagesModule;

/**
 * `reserve_ai_client_images()` is the only thing standing between a runaway loop
 * and the site owner's AI allowance, because images write no usage record
 * and the AI Client route spends credentials Plume neither holds nor meters.
 *
 * Tested directly rather than through `handle_generate()`: the route is unreachable
 * until the adapter lands, so a test through the handler would assert nothing until
 * then, which is exactly the wrong time to find out the counter is wrong.
 *
 * @since NEXT_VERSION
 */
class ImagesAiClientThrottleTest extends TestCase {

	/** Mirrors the private production constant; keeps pre-seeded transient keys in sync. */
	private const RATE_KEY_PREFIX = 'plume_wp_ai_images_';

	/** Mirrors the private production constant. */
	private const SITE_KEY = 'plume_wp_ai_images_site';

	/** @var array<string, array{value: mixed, ttl: int}> Transient store for one test. */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		\WP_Upgrader::$held = [];

		$this->transients = [];
		$store            = &$this->transients;

		// Both stubs take $store by reference. An arrow function would capture it by
		// value instead, which is the bug this replaces: every read returned false
		// while the writes landed, so the accumulation tests passed against a store
		// they could not see.
		Functions\when( 'get_transient' )->alias(
			static function ( string $key ) use ( &$store ) {
				return $store[ $key ]['value'] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value, int $ttl ) use ( &$store ): bool {
				$store[ $key ] = [
					'value' => $value,
					'ttl'   => $ttl,
				];
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Reserve $count images for $user_id.
	 *
	 * @param int $count   Images requested.
	 * @param int $user_id User to charge.
	 * @return array{retry_after: int, scope: string}|null The refusal, or null when the request fits.
	 */
	private function reserve( int $count, int $user_id = 7 ): ?array {
		$method = new \ReflectionMethod( ImagesModule::class, 'reserve_ai_client_images' );

		return $method->invoke( null, $user_id, $count );
	}

	/**
	 * The stored counter for a user, or null when nothing is stored.
	 *
	 * @param int $user_id User to read.
	 * @return array{value: mixed, ttl: int}|null
	 */
	private function stored( int $user_id = 7 ): ?array {
		return $this->transients[ self::RATE_KEY_PREFIX . $user_id ] ?? null;
	}

	/**
	 * A first request fits and opens a window.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_first_request_fits(): void {
		$before = time();
		$this->assertNull( $this->reserve( 3 ) );
		$after = time();

		$stored = $this->stored();
		$this->assertSame( 3, $stored['value']['used'] );
		$this->assertLessThanOrEqual( HOUR_IN_SECONDS, $stored['ttl'] );
		$this->assertGreaterThanOrEqual( HOUR_IN_SECONDS - ( $after - $before ), $stored['ttl'] );
	}

	/**
	 * Counting happens under a lock, which is given back.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_count_is_written_under_a_lock_that_is_released(): void {
		$held   = [];
		$record = static function () use ( &$held ): bool {
			$held[] = ! empty( \WP_Upgrader::$held['plume_wp_ai_images'] );
			return false;
		};
		Functions\when( 'get_transient' )->alias( $record );
		Functions\when( 'set_transient' )->alias( $record );

		$this->assertNull( $this->reserve( 1 ) );

		// Both reads and both writes: a count read outside the lock is the one a batch loses.
		$this->assertSame( [ true, true, true, true ], $held );
		$this->assertSame( [], \WP_Upgrader::$held );
	}

	/**
	 * A lock someone else never gives back does not stop picture making, and is left alone.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_stuck_lock_does_not_stop_the_count(): void {
		// Stubbed in the module's namespace, which PHP searches first, so the retries do not sleep.
		Functions\when( 'Plume\Modules\Images\usleep' )->justReturn();
		\WP_Upgrader::$held['plume_wp_ai_images'] = true;

		$this->assertNull( $this->reserve( 1 ) );

		$this->assertSame( 1, $this->stored()['value']['used'] );
		$this->assertTrue( \WP_Upgrader::$held['plume_wp_ai_images'] );
	}

	/**
	 * Requests accumulate within one window.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_requests_accumulate(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertNull( $this->reserve( 3 ), "request {$i} should fit" );
		}

		$this->assertSame( 30, $this->stored()['value']['used'] );
	}

	/**
	 * The request that would cross the ceiling is refused whole.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_request_that_crosses_the_ceiling_is_refused(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->reserve( 3 );
		}

		$refusal = $this->reserve( 1 );

		$this->assertNotNull( $refusal );
		$this->assertSame( 'user', $refusal['scope'] );
		$this->assertGreaterThan( 0, $refusal['retry_after'] );
		$this->assertLessThanOrEqual( HOUR_IN_SECONDS, $refusal['retry_after'] );
		// The refused request is not counted, so the owner is not charged for it.
		$this->assertSame( 30, $this->stored()['value']['used'] );
	}

	/**
	 * A batch is refused whole rather than part-filled.
	 *
	 * Counting only what fits would hand back fewer images than asked for with no way
	 * to say so, and the handler has no partial answer above the provider call.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_batch_that_does_not_fit_is_refused_whole(): void {
		for ( $i = 0; $i < 9; $i++ ) {
			$this->reserve( 3 );
		}

		// 27 used, 3 left, so 3 fits and 4 would not. MAX_IMAGE_COUNT is 3, so this
		// asserts the boundary rather than a reachable request size.
		$this->assertNotNull( $this->reserve( 4 ) );
		$this->assertSame( 27, $this->stored()['value']['used'] );
		$this->assertNull( $this->reserve( 3 ) );
	}

	/**
	 * Each user has their own counter.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_users_are_counted_separately(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->reserve( 3, 7 );
		}

		$this->assertNotNull( $this->reserve( 1, 7 ) );
		$this->assertNull( $this->reserve( 1, 8 ) );
	}

	/**
	 * An expired window starts a fresh one rather than staying refused.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_expired_window_starts_again(): void {
		$this->transients[ self::RATE_KEY_PREFIX . 7 ] = [
			'value' => [
				'used'  => 30,
				'reset' => time() - 1,
			],
			'ttl'   => 1,
		];

		$this->assertNull( $this->reserve( 3 ) );
		$this->assertSame( 3, $this->stored()['value']['used'] );
	}

	/**
	 * A stored value of the wrong shape is treated as absent, not trusted.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_malformed_counter_is_ignored(): void {
		$this->transients[ self::RATE_KEY_PREFIX . 7 ] = [
			'value' => 'not an array',
			'ttl'   => 60,
		];

		$this->assertNull( $this->reserve( 1 ) );
		$this->assertSame( 1, $this->stored()['value']['used'] );
	}

	/**
	 * The second request in a window does not extend that window's end.
	 *
	 * Without this a steady trickle would keep one window alive indefinitely and the
	 * counter would never reset.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_later_request_does_not_extend_the_window(): void {
		$reset = time() + 120;

		$this->transients[ self::RATE_KEY_PREFIX . 7 ] = [
			'value' => [
				'used'  => 1,
				'reset' => $reset,
			],
			'ttl'   => 120,
		];

		$this->reserve( 1 );

		$this->assertSame( $reset, $this->stored()['value']['reset'] );
		$this->assertLessThanOrEqual( 120, $this->stored()['ttl'] );
	}

	/**
	 * The filter can raise the ceiling.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_filter_can_raise_the_ceiling(): void {
		Filters\expectApplied( 'plume_ai_client_hourly_image_limit' )->zeroOrMoreTimes()->andReturn( 60 );

		for ( $i = 0; $i < 20; $i++ ) {
			$this->assertNull( $this->reserve( 3 ), "request {$i} should fit" );
		}

		$this->assertSame( 60, $this->stored()['value']['used'] );
	}

	/**
	 * A per-person ceiling below 1 switches that limit off, and the site's still applies.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_switching_off_the_per_person_ceiling_leaves_the_site_ceiling(): void {
		Filters\expectApplied( 'plume_ai_client_hourly_image_limit' )->zeroOrMoreTimes()->andReturn( 0 );

		$this->assertNull( $this->reserve( 3 ) );
		$this->assertNull( $this->stored() );
		$this->assertSame( 3, $this->transients[ self::SITE_KEY ]['value']['used'] );

		$this->seed( self::SITE_KEY, 100, 600 );

		$this->assertSame( 'site', $this->reserve( 1 )['scope'] );
	}

	/**
	 * Pre-load a counter with a window that is still running.
	 *
	 * @param string $key     Transient name.
	 * @param int    $used    Images already counted.
	 * @param int    $seconds Seconds until the window ends.
	 */
	private function seed( string $key, int $used, int $seconds ): void {
		$this->transients[ $key ] = [
			'value' => [
				'used'  => $used,
				'reset' => time() + $seconds,
			],
			'ttl'   => $seconds,
		];
	}

	/**
	 * Several people together stop at the site ceiling, though none has reached their own.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_whole_site_stops_at_one_ceiling(): void {
		foreach ( [ 1, 2, 3 ] as $user_id ) {
			$this->assertNull( $this->reserve( 30, $user_id ) );
		}
		$this->assertNull( $this->reserve( 10, 4 ) );

		$refusal = $this->reserve( 1, 4 );

		$this->assertSame( 'site', $refusal['scope'] );
		$this->assertGreaterThan( 0, $refusal['retry_after'] );
		// Refused, so it counts against neither ceiling.
		$this->assertSame( 10, $this->stored( 4 )['value']['used'] );
		$this->assertSame( 100, $this->transients[ self::SITE_KEY ]['value']['used'] );
	}

	/**
	 * A request refused by the person's own ceiling does not use up the site's.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_personal_refusal_does_not_count_against_the_site(): void {
		$this->reserve( 30 );

		$this->assertSame( 'user', $this->reserve( 1 )['scope'] );
		$this->assertSame( 30, $this->transients[ self::SITE_KEY ]['value']['used'] );
	}

	/**
	 * When both ceilings refuse, the one with the longer wait is reported; a tie is the person's.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_both_ceilings_report_the_longer_wait(): void {
		$this->seed( self::RATE_KEY_PREFIX . 7, 30, 120 );
		$this->seed( self::SITE_KEY, 100, 1800 );

		$longer = $this->reserve( 1 );
		$this->assertSame( 'site', $longer['scope'] );
		$this->assertGreaterThan( 120, $longer['retry_after'] );

		$this->seed( self::RATE_KEY_PREFIX . 7, 30, 1800 );
		$this->assertSame( 'user', $this->reserve( 1 )['scope'] );
	}

	/**
	 * A site ceiling below 1 leaves only the per-person ceiling.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_site_ceiling_can_be_switched_off(): void {
		Filters\expectApplied( 'plume_ai_client_site_hourly_image_limit' )->zeroOrMoreTimes()->andReturn( 0 );
		$this->seed( self::SITE_KEY, 500, 600 );

		$this->assertNull( $this->reserve( 3 ) );
		$this->assertSame( 500, $this->transients[ self::SITE_KEY ]['value']['used'] );
		$this->assertSame( 'user', $this->reserve( 28 )['scope'] );
	}

	/**
	 * A site filter that answers with something other than a number keeps the default.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider provide_non_numeric_ceilings
	 * @param mixed $filtered What the filter answers with.
	 */
	public function test_a_non_numeric_site_ceiling_keeps_the_default( $filtered ): void {
		Filters\expectApplied( 'plume_ai_client_site_hourly_image_limit' )->zeroOrMoreTimes()->andReturn( $filtered );
		$this->seed( self::SITE_KEY, 100, 600 );

		$this->assertSame( 'site', $this->reserve( 1 )['scope'] );
	}

	/**
	 * A raised per-person ceiling is not cut back by the site default.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_raised_per_person_ceiling_raises_the_site_default(): void {
		Filters\expectApplied( 'plume_ai_client_hourly_image_limit' )->zeroOrMoreTimes()->andReturn( 150 );

		$this->assertNull( $this->reserve( 150 ) );
	}

	/**
	 * A filter that answers with something other than a number keeps the default.
	 *
	 * The failure this guards against is the quiet one: `null` and `''` both cast to
	 * 0, so without the numeric check a buggy callback would read as "switch the
	 * ceiling off" and remove a spend control with no signal anywhere.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider provide_non_numeric_ceilings
	 * @param mixed $filtered What the filter answers with.
	 */
	public function test_a_non_numeric_ceiling_keeps_the_default( $filtered ): void {
		Filters\expectApplied( 'plume_ai_client_hourly_image_limit' )->zeroOrMoreTimes()->andReturn( $filtered );

		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertNull( $this->reserve( 3 ), "request {$i} should fit" );
		}

		$this->assertSame( 30, $this->stored()['value']['used'] );
		$this->assertNotNull( $this->reserve( 1 ), 'the default ceiling should still bite' );
	}

	/**
	 * Filter answers that are not numbers.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: mixed}>
	 */
	public static function provide_non_numeric_ceilings(): array {
		return [
			'null'             => [ null ],
			'empty string'     => [ '' ],
			'false'            => [ false ],
			'non-numeric text' => [ 'lots' ],
			'array'            => [ [ 0 ] ],
		];
	}

	/**
	 * Unauthenticated requests (user ID 0) share one counter.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_unauthenticated_requests_share_one_counter(): void {
		$this->assertNull( $this->reserve( 1, 0 ) );

		$stored = $this->stored( 0 );
		$this->assertNotNull( $stored );
		$this->assertSame( 1, $stored['value']['used'] );

		$this->assertNull( $this->reserve( 1, 0 ) );
		$this->assertSame( 2, $this->stored( 0 )['value']['used'] );
	}

	/**
	 * The refusal carries the seconds left in its body, because apiFetch cannot read headers.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_refusal_carries_the_time_left_in_body_and_header(): void {
		Functions\when( '__' )->returnArg();

		$method   = new \ReflectionMethod( ImagesModule::class, 'throttled_response' );
		$response = $method->invoke( null, 1380, 'user' );
		$data     = $response->get_data();

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 1380, $data['retry_after'] );
		$this->assertSame( '1380', $response->get_headers()['Retry-After'] );
		// Not the credit code: the Images screen reads that one as "buy credits".
		$this->assertSame( 'ai_client_images_throttled', $data['code'] );
		$this->assertNotSame( 'rate_limit_exceeded', $data['code'] );
		// The envelope has no `status`, so a client reading the body cannot mistake it for credit exhaustion.
		$this->assertArrayNotHasKey( 'status', $data );
		$this->assertSame( $data['message'], $data['error'] );
		$this->assertSame( 'user', $data['scope'] );

		$site = $method->invoke( null, 1380, 'site' )->get_data();
		$this->assertSame( 'site', $site['scope'] );
		$this->assertStringContainsString( 'This site', $site['message'] );
	}
}
