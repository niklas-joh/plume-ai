<?php
/**
 * What one person has pinned, used and hidden on the Plume home screen.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the home screen preferences as one user meta value.
 *
 * The value is registered for core's users route, as CalendarPage does for its
 * Pro box dismissal, so the screen saves it with no REST route of its own. It holds:
 * - `pinned`: action ids the person starred, in the order they did it;
 * - `uses`: action id => how many times the person opened it from Home;
 * - `dismissed`: next move id => Unix time it was hidden;
 * - `setupHidden` and `proDismissed`: two cards the person closed.
 *
 * Every write replaces the whole value, so two tabs open at once can overwrite each
 * other's last change. That is accepted: the data is a convenience, and a lost pin or
 * count costs one click to redo.
 *
 * @since NEXT_VERSION
 */
final class HomePrefs {

	/**
	 * User meta key. Starts with `plume_`, so uninstall.php already removes it.
	 *
	 * @since NEXT_VERSION
	 */
	public const META = 'plume_home_prefs';

	/**
	 * Most entries kept in each list.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_ITEMS = 40;

	/**
	 * How long a hidden next move stays hidden, in days. Mirrored in homeMoves.js.
	 *
	 * @since NEXT_VERSION
	 */
	public const SNOOZE_DAYS = 14;

	/**
	 * How long a hide is remembered, in days. Longer than the snooze, then it is dropped.
	 *
	 * @since NEXT_VERSION
	 */
	private const KEEP_DAYS = 30;

	/**
	 * Largest use count kept.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_USES = 1000000;

	/**
	 * Register WordPress hooks.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'init', [ self::class, 'register_meta' ] );
	}

	/**
	 * Register the meta so core's users route accepts it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_meta(): void {
		$map = static fn( string $type ): array => [
			'type'                 => 'object',
			'additionalProperties' => [ 'type' => $type ],
		];

		\register_meta(
			'user',
			self::META,
			[
				'type'              => 'object',
				'single'            => true,
				'default'           => self::defaults(),
				'show_in_rest'      => [
					'schema' => [
						'type'                 => 'object',
						'properties'           => [
							'pinned'       => [
								'type'  => 'array',
								'items' => [ 'type' => 'string' ],
							],
							'uses'         => $map( 'integer' ),
							'dismissed'    => $map( 'integer' ),
							'setupHidden'  => [ 'type' => 'boolean' ],
							'proDismissed' => [ 'type' => 'boolean' ],
						],
						'additionalProperties' => false,
					],
				],
				'sanitize_callback' => [ self::class, 'sanitize' ],
				'auth_callback'     => [ self::class, 'can_write' ],
			]
		);
	}

	/**
	 * Whether the current user may write the value for a user.
	 *
	 * Core's users route has already checked `edit_user` for the request. This repeats
	 * the check so the meta cannot be written by any other path for another user.
	 *
	 * @since NEXT_VERSION
	 * @param bool   $allowed   Whether the meta is already allowed (unused).
	 * @param string $meta_key  Meta key (unused).
	 * @param int    $object_id User the meta belongs to.
	 * @return bool
	 */
	public static function can_write( $allowed, $meta_key, $object_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Fixed signature of the auth_callback filter.
		return \current_user_can( 'edit_user', (int) $object_id );
	}

	/**
	 * The value for a person who has done nothing yet.
	 *
	 * @since NEXT_VERSION
	 * @return array{pinned: string[], uses: array<string, int>, dismissed: array<string, int>, setupHidden: bool, proDismissed: bool}
	 */
	public static function defaults(): array {
		return [
			'pinned'       => [],
			'uses'         => [],
			'dismissed'    => [],
			'setupHidden'  => false,
			'proDismissed' => false,
		];
	}

	/**
	 * The stored value for a user, always in the full shape.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id User id.
	 * @return array{pinned: string[], uses: array<string, int>, dismissed: array<string, int>, setupHidden: bool, proDismissed: bool}
	 */
	public static function get( int $user_id ): array {
		return self::sanitize( \get_user_meta( $user_id, self::META, true ) );
	}

	/**
	 * Reduce any value to the stored shape.
	 *
	 * Ids must look like Plume action ids, lists are capped, counts are bounded and a hide
	 * older than the keep window is dropped, so nothing a client sends can grow the row.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $value Value from the REST request or the database.
	 * @return array{pinned: string[], uses: array<string, int>, dismissed: array<string, int>, setupHidden: bool, proDismissed: bool}
	 */
	public static function sanitize( $value ): array {
		$clean = self::defaults();
		if ( ! is_array( $value ) ) {
			return $clean;
		}

		if ( isset( $value['pinned'] ) && is_array( $value['pinned'] ) ) {
			foreach ( $value['pinned'] as $id ) {
				if ( is_string( $id ) && self::is_id( $id ) && ! in_array( $id, $clean['pinned'], true ) ) {
					$clean['pinned'][] = $id;
				}
				if ( count( $clean['pinned'] ) >= self::MAX_ITEMS ) {
					break;
				}
			}
		}

		if ( isset( $value['uses'] ) && is_array( $value['uses'] ) ) {
			foreach ( $value['uses'] as $id => $count ) {
				if ( count( $clean['uses'] ) >= self::MAX_ITEMS ) {
					break;
				}
				if ( is_string( $id ) && self::is_id( $id ) && is_numeric( $count ) && (int) $count > 0 ) {
					$clean['uses'][ $id ] = min( self::MAX_USES, (int) $count );
				}
			}
		}

		if ( isset( $value['dismissed'] ) && is_array( $value['dismissed'] ) ) {
			$oldest = time() - self::KEEP_DAYS * DAY_IN_SECONDS;
			foreach ( $value['dismissed'] as $id => $when ) {
				if ( count( $clean['dismissed'] ) >= self::MAX_ITEMS ) {
					break;
				}
				if ( is_string( $id ) && self::is_id( $id ) && is_numeric( $when ) && (int) $when >= $oldest ) {
					$clean['dismissed'][ $id ] = (int) $when;
				}
			}
		}

		$clean['setupHidden']  = ! empty( $value['setupHidden'] );
		$clean['proDismissed'] = ! empty( $value['proDismissed'] );

		return $clean;
	}

	/**
	 * Whether a string looks like an action or move id: lower case words joined by dashes.
	 *
	 * @since NEXT_VERSION
	 * @param string $id Candidate id.
	 * @return bool
	 */
	private static function is_id( string $id ): bool {
		return strlen( $id ) <= 40 && 1 === preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $id );
	}
}
