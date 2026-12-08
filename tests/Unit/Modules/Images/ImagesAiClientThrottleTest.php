<?php
/**
 * Tests for the WordPress AI Client's per-user hourly image ceiling.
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
 * `reserve_ai_client_images()` is the only thing standing between a loop in the
 * browser and the site owner's AI allowance, because images write no usage record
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

	/** @var array<string, array{value: mixed, ttl: int}> Transient store for one test. */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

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
	 * @return int|null Seconds to wait, or null when the request fits.
	 */
	private function reserve( int $count, int $user_id = 7 ): ?int {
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

		$retry_after = $this->reserve( 1 );

		$this->assertNotNull( $retry_after );
		$this->assertGreaterThan( 0, $retry_after );
		$this->assertLessThanOrEqual( HOUR_IN_SECONDS, $retry_after );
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
	 * A ceiling below 1 switches the limit off and stores nothing.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_ceiling_below_one_switches_the_limit_off(): void {
		Filters\expectApplied( 'plume_ai_client_hourly_image_limit' )->zeroOrMoreTimes()->andReturn( 0 );

		$this->assertNull( $this->reserve( 3 ) );
		$this->assertNull( $this->stored() );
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
		$response = $method->invoke( null, 1380 );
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
	}

	/**
	 * The shape note appears only on the AI Client route and only for a shape other than square.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_shape_note_is_for_the_ai_client_route_and_non_square_requests(): void {
		Functions\when( '__' )->returnArg();

		$method = new \ReflectionMethod( ImagesModule::class, 'aspect_ratio_notice' );

		$this->assertNull( $method->invoke( null, 'wp_ai', '1:1' ) );
		$this->assertNull( $method->invoke( null, 'gemini', '16:9' ) );
		$this->assertNull( $method->invoke( null, 'openai', '9:16' ) );
		foreach ( [ '16:9', '4:3', '9:16' ] as $ratio ) {
			$this->assertStringContainsString( $ratio, (string) $method->invoke( null, 'wp_ai', $ratio ) );
		}
	}
}
