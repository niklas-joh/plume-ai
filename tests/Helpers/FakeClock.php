<?php
/**
 * A clock the unit tests move themselves, so no test waits in real time.
 *
 * @package Plume\Tests\Helpers
 */

declare( strict_types=1 );

namespace Plume\Tests\Helpers;

/**
 * Time only ever moves forward: the offset is never reset, only the list of waits.
 */
final class FakeClock {

	/** @var int Nanoseconds added to the real monotonic clock. */
	private static int $offset_ns = 0;

	/** @var int[] Microseconds of each wait asked for. */
	private static array $waits = [];

	/** Records a wait and moves the clock on by it, without sleeping. */
	public static function sleep( int $microseconds ): void {
		self::$waits[]    = $microseconds;
		self::$offset_ns += $microseconds * 1000;
	}

	/** Nanoseconds added to the real clock so far. */
	public static function offset_ns(): int {
		return self::$offset_ns;
	}

	/** @return int[] Waits since the last reset_waits(). */
	public static function waits(): array {
		return self::$waits;
	}

	/** Forgets the recorded waits. */
	public static function reset_waits(): void {
		self::$waits = [];
	}
}
