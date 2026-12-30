<?php
/**
 * A lock kept in an option, so that only one request at a time changes what it guards.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Core;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress's upgrader lock, for a feature that keeps its state in an option. Not reentrant.
 *
 * @since NEXT_VERSION
 */
final class OptionLock {

	/**
	 * Seconds after which a lock left by a request that died is taken over.
	 *
	 * @since NEXT_VERSION
	 */
	public const RELEASE = 300;

	/**
	 * Names of the locks this request holds.
	 *
	 * @var array<string, true>
	 */
	private static array $held = [];

	/**
	 * Whether the locks will be let go if this request dies.
	 *
	 * @var bool
	 */
	private static bool $guarded = false;

	/**
	 * Do something while no other request holds a lock of the same name.
	 *
	 * @since NEXT_VERSION
	 * @param string   $name Name of the lock. WordPress adds `.lock` to the option it makes.
	 * @param callable $work What to do. Its result is returned.
	 * @param bool     $wait Whether to wait for the lock, for work that must not be lost.
	 * @param WP_Error $busy What to return when the lock is not free.
	 * @return mixed What `$work` returned, or `$busy`.
	 */
	public static function run( string $name, callable $work, bool $wait, WP_Error $busy ): mixed {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		// Past the release time the lock is taken over, so a waiting request cannot fail before that.
		$give_up = \time() + self::RELEASE + 30;
		while ( true ) {
			self::forget( $name . '.lock' );
			if ( \WP_Upgrader::create_lock( $name, self::RELEASE ) ) {
				break;
			}
			if ( ! $wait || \time() >= $give_up ) {
				return $busy;
			}
			\sleep( 1 );
		}

		self::$held[ $name ] = true;
		// A fatal error skips `finally`, but not shutdown functions. A killed process runs neither,
		// and its lock then runs out.
		if ( ! self::$guarded ) {
			self::$guarded = true;
			\register_shutdown_function( [ self::class, 'let_go' ] );
		}

		try {
			return $work();
		} finally {
			self::let_go( $name );
		}
	}

	/**
	 * Release one lock this request holds, or all of them.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param string $name Lock, or '' for all.
	 * @return void
	 */
	public static function let_go( string $name = '' ): void {
		foreach ( '' === $name ? \array_keys( self::$held ) : [ $name ] as $held ) {
			if ( isset( self::$held[ $held ] ) ) {
				unset( self::$held[ $held ] );
				\WP_Upgrader::release_lock( (string) $held );
			}
		}
	}

	/**
	 * Whether any request holds a lock now.
	 *
	 * @since NEXT_VERSION
	 * @param string $name Lock.
	 * @return bool
	 */
	public static function busy( string $name ): bool {
		self::forget( $name . '.lock' );

		return (int) \get_option( $name . '.lock' ) > \time() - self::RELEASE;
	}

	/**
	 * Drop what this request has cached about an option, so that the next read is the database's.
	 *
	 * @since NEXT_VERSION
	 * @param string $option Option.
	 * @return void
	 */
	public static function forget( string $option ): void {
		\wp_cache_delete( $option, 'options' );

		// Only this one leaves the list of missing options. Dropping the list makes WordPress look
		// each of them up again, for the whole site where the object cache is shared.
		$missing = \wp_cache_get( 'notoptions', 'options', true );
		if ( \is_array( $missing ) && isset( $missing[ $option ] ) ) {
			unset( $missing[ $option ] );
			\wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}
}
