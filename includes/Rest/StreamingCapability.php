<?php
/**
 * Whether this site streams responses, as the browser has observed it.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the site's streaming verdict and tells the client whether to ask for a stream.
 *
 * Buffering is mostly a property of the host (a proxy or PHP handler that holds the
 * body back), so the verdict is per site. A buffered response still arrives whole and
 * works, so a wrong verdict only costs the live display, never the reply.
 *
 * @since NEXT_VERSION
 */
final class StreamingCapability {

	/**
	 * Option holding `{ mode, streak, checked_at }`.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION = 'plume_streaming_capability';

	/**
	 * Buffered verdicts in a row that switch the site to buffered mode.
	 *
	 * @since NEXT_VERSION
	 */
	public const BUFFERED_STREAK = 2;

	/**
	 * Seconds after which a buffered site is probed again (7 days).
	 *
	 * @since NEXT_VERSION
	 */
	public const PROBE_AFTER = 604800;

	/**
	 * Verdicts the client may report.
	 *
	 * @since NEXT_VERSION
	 */
	public const VERDICTS = [ 'streaming', 'buffered' ];

	/**
	 * Whether streaming is allowed at all on this site.
	 *
	 * False when the PLUME_DISABLE_STREAMING constant is truthy or the
	 * `plume_streaming_enabled` filter returns false. The server ignores a stream
	 * request then, so both are real kill switches.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function enabled(): bool {
		if ( defined( 'PLUME_DISABLE_STREAMING' ) && constant( 'PLUME_DISABLE_STREAMING' ) ) {
			return false;
		}
		/**
		 * Filters whether Chat replies may be streamed.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Default true.
		 */
		return (bool) \apply_filters( 'plume_streaming_enabled', true );
	}

	/**
	 * The stored state, with defaults.
	 *
	 * @since NEXT_VERSION
	 * @return array{mode: string, streak: int, checked_at: int}
	 */
	public static function read(): array {
		$stored = \get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		return [
			'mode'       => 'buffered' === ( $stored['mode'] ?? '' ) ? 'buffered' : 'auto',
			'streak'     => max( 0, (int) ( $stored['streak'] ?? 0 ) ),
			'checked_at' => max( 0, (int) ( $stored['checked_at'] ?? 0 ) ),
		];
	}

	/**
	 * Record one conclusive verdict from the browser.
	 *
	 * Two buffered verdicts in a row switch the site to buffered; any streaming
	 * verdict switches it back and resets the count.
	 *
	 * @since NEXT_VERSION
	 * @param string $verdict 'streaming' or 'buffered'; anything else is ignored.
	 * @return array{mode: string, streak: int, checked_at: int} The new state.
	 */
	public static function record( string $verdict ): array {
		$state = self::read();
		if ( ! in_array( $verdict, self::VERDICTS, true ) ) {
			return $state;
		}
		if ( 'buffered' === $verdict ) {
			$state['streak'] = $state['streak'] + 1;
			if ( $state['streak'] >= self::BUFFERED_STREAK ) {
				$state['mode'] = 'buffered';
			}
		} else {
			$state['streak'] = 0;
			$state['mode']   = 'auto';
		}
		$state['checked_at'] = time();
		\update_option( self::OPTION, $state, false );
		return $state;
	}

	/**
	 * Note that a buffered site was just probed, whatever the probe's outcome.
	 *
	 * A probe whose reply is too short to judge posts no verdict, so without this
	 * a buffered site would probe on every page load. Recording `checked_at` here
	 * means the next probe comes only after PROBE_AFTER (spec §7).
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function note_probe(): void {
		$state = self::read();
		if ( 'buffered' !== $state['mode'] ) {
			return;
		}
		$state['checked_at'] = time();
		\update_option( self::OPTION, $state, false );
	}

	/**
	 * What the browser needs to decide whether to ask for a stream.
	 *
	 * While the site is buffered the client sends no stream request, except one probe
	 * once the last verdict is older than PROBE_AFTER.
	 *
	 * @since NEXT_VERSION
	 * @return array{enabled: bool, mode: string, probe: bool}
	 */
	public static function for_client(): array {
		$state = self::read();
		return [
			'enabled' => self::enabled(),
			'mode'    => $state['mode'],
			'probe'   => 'buffered' === $state['mode'] && time() - $state['checked_at'] > self::PROBE_AFTER,
		];
	}
}
