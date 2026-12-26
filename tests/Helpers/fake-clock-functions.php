<?php
/**
 * Stands in for the clock functions the providers call, in unit tests only.
 *
 * PHP looks for a function in the caller's namespace before the global one, so these
 * take over the unqualified usleep() and hrtime() calls without any change to the plugin.
 *
 * @package Plume\Tests\Helpers
 */

declare( strict_types=1 );

namespace Plume\Providers {

	function usleep( int $microseconds ): void {
		\Plume\Tests\Helpers\FakeClock::sleep( $microseconds );
	}
}

namespace Plume\Providers\Streaming {

	function hrtime( bool $as_number = false ): array|int|float|false {
		$now = \hrtime( true ) + \Plume\Tests\Helpers\FakeClock::offset_ns();

		return $as_number ? $now : [ intdiv( $now, 1_000_000_000 ), $now % 1_000_000_000 ];
	}
}
