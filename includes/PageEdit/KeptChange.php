<?php
/**
 * A change worked out from chat, kept until it is applied in the editor.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Held for a while (see keep()) under an ID nobody can guess, for the person who asked and the page it was
 * worked out on. What is kept is the list of changes, never markup: the change is built again
 * on the page as it is when it is applied.
 *
 * @since NEXT_VERSION
 */
final class KeptChange {

	/**
	 * How long a change can still be applied, in seconds.
	 *
	 * @since NEXT_VERSION
	 */
	public const LIFETIME = HOUR_IN_SECONDS;

	/**
	 * Characters in an ID.
	 *
	 * @since NEXT_VERSION
	 */
	private const ID_LENGTH = 32;

	/**
	 * Keep a change.
	 *
	 * @since NEXT_VERSION
	 * @param int   $user_id Who asked.
	 * @param int   $post_id Page.
	 * @param array $change  What to keep.
	 * @param int   $lifetime How long, in seconds.
	 * @return string Its ID.
	 */
	public static function keep( int $user_id, int $post_id, array $change, int $lifetime = self::LIFETIME ): string {
		$id = \wp_generate_password( self::ID_LENGTH, false );
		\set_transient(
			self::name( $id ),
			[
				'user'  => $user_id,
				'page'  => $post_id,
				'until' => time() + $lifetime,
			] + $change,
			$lifetime
		);

		return $id;
	}

	/**
	 * Keep new values with a change, for as long as it had left.
	 *
	 * @since NEXT_VERSION
	 * @param string $id     The ID.
	 * @param array  $change The change as find() gave it, altered.
	 * @return void
	 */
	public static function update( string $id, array $change ): void {
		\set_transient( self::name( $id ), $change, max( 1, (int) $change['until'] - time() ) );
	}

	/**
	 * A kept change, for the person who asked for it.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $id      The ID.
	 * @param int   $user_id Who wants it.
	 * @param int   $post_id The page it must be for.
	 * @return array<string, mixed>|null Null when there is none, it has gone or it is someone else's.
	 */
	public static function find( mixed $id, int $user_id, int $post_id ): ?array {
		if ( ! \is_string( $id ) || ! preg_match( '/^[A-Za-z0-9]{' . self::ID_LENGTH . '}$/D', $id ) ) {
			return null;
		}
		$change = \get_transient( self::name( $id ) );

		return \is_array( $change ) && $user_id === $change['user'] && $post_id === $change['page'] ? $change : null;
	}

	/**
	 * Forget a change, once it has been applied.
	 *
	 * @since NEXT_VERSION
	 * @param string $id The ID.
	 * @return void
	 */
	public static function forget( string $id ): void {
		\delete_transient( self::name( $id ) );
	}

	/**
	 * The transient's name.
	 *
	 * @since NEXT_VERSION
	 * @param string $id The ID.
	 * @return string
	 */
	private static function name( string $id ): string {
		return 'plume_kept_change_' . $id;
	}
}
