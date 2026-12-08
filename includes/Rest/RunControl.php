<?php
/**
 * The run record and Stop flag of a streamed run.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns the two transients of a streamed run; no other code reads or writes them.
 *
 * `plume_run_{id}` records who owns the run, and `plume_run_stop_{id}` is set by the
 * explicit Stop request. Only that flag ends a run early: a browser that simply goes
 * away (closed tab, lost network) never sets it, so the run carries on to completion
 * and is charged in full, as on the JSON path.
 *
 * @since NEXT_VERSION
 */
final class RunControl {

	/**
	 * How long the run record and the Stop flag live, in seconds.
	 *
	 * @since NEXT_VERSION
	 */
	public const TTL = 600;

	/**
	 * Result of request_stop(): the flag is set.
	 *
	 * @since NEXT_VERSION
	 */
	public const STOPPED = 'stopped';

	/**
	 * Result of request_stop(): no such run, or it has expired or finished.
	 *
	 * @since NEXT_VERSION
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * Result of request_stop(): the run belongs to another user.
	 *
	 * @since NEXT_VERSION
	 */
	public const FORBIDDEN = 'forbidden';

	/**
	 * Record a new run and its owner.
	 *
	 * @since NEXT_VERSION
	 * @param string $run_id  Run ID (UUID v4).
	 * @param int    $user_id Owner.
	 * @param string $feature Feature, for example 'chat'.
	 * @return void
	 */
	public static function open( string $run_id, int $user_id, string $feature ): void {
		\set_transient(
			self::run_key( $run_id ),
			[
				'user_id' => $user_id,
				'feature' => $feature,
			],
			self::TTL
		);
	}

	/**
	 * Set the Stop flag of a run owned by $user_id.
	 *
	 * @since NEXT_VERSION
	 * @param string $run_id  Run ID.
	 * @param int    $user_id User asking to stop.
	 * @return string One of STOPPED, NOT_FOUND, FORBIDDEN.
	 */
	public static function request_stop( string $run_id, int $user_id ): string {
		$key = self::run_key( $run_id );
		self::bypass_options_cache( $key );
		$run = \get_transient( $key );
		if ( ! is_array( $run ) ) {
			return self::NOT_FOUND;
		}
		if ( (int) ( $run['user_id'] ?? 0 ) !== $user_id || $user_id <= 0 ) {
			return self::FORBIDDEN;
		}
		\set_transient( self::stop_key( $run_id ), 1, self::TTL );
		return self::STOPPED;
	}

	/**
	 * Whether the Stop flag of a run is set.
	 *
	 * The run that polls this is the long request that started before the flag was set.
	 * Without an external object cache, get_transient() reads through get_option(), which
	 * answers from the in-request `options` cache and, after a first miss, from the
	 * `notoptions` cache, so that request would never see the flag. Both entries are
	 * dropped before each read. With an external object cache the read is already fresh.
	 *
	 * @since NEXT_VERSION
	 * @param string $run_id Run ID.
	 * @return bool
	 */
	public static function stop_requested( string $run_id ): bool {
		$key = self::stop_key( $run_id );
		self::bypass_options_cache( $key );
		return false !== \get_transient( $key );
	}

	/**
	 * Remove the run record and the Stop flag once the run has ended.
	 *
	 * @since NEXT_VERSION
	 * @param string $run_id Run ID.
	 * @return void
	 */
	public static function close( string $run_id ): void {
		\delete_transient( self::run_key( $run_id ) );
		\delete_transient( self::stop_key( $run_id ) );
	}

	/**
	 * Drop a transient's cached option rows so the next get_transient() reads the database.
	 *
	 * @param string $transient Transient name.
	 * @return void
	 */
	private static function bypass_options_cache( string $transient ): void {
		if ( \wp_using_ext_object_cache() ) {
			return;
		}
		$option  = '_transient_' . $transient;
		$timeout = '_transient_timeout_' . $transient;
		\wp_cache_delete( $option, 'options' );
		\wp_cache_delete( $timeout, 'options' );

		$notoptions = \wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && ( isset( $notoptions[ $option ] ) || isset( $notoptions[ $timeout ] ) ) ) {
			unset( $notoptions[ $option ], $notoptions[ $timeout ] );
			\wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	/**
	 * Transient name of the run record.
	 *
	 * @param string $run_id Run ID.
	 * @return string
	 */
	private static function run_key( string $run_id ): string {
		return 'plume_run_' . $run_id;
	}

	/**
	 * Transient name of the Stop flag.
	 *
	 * @param string $run_id Run ID.
	 * @return string
	 */
	private static function stop_key( string $run_id ): string {
		return 'plume_run_stop_' . $run_id;
	}
}
