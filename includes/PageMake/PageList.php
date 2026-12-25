<?php
/**
 * The pages chat has written but nobody has opened yet.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each list is one option under an unguessable ID, so that it can expire without rewriting chat
 * rows. It holds the section list exactly as the model sent it, which is checked again every time
 * it is built. A person's newest lists are indexed so that the oldest can be dropped.
 *
 * @since NEXT_VERSION
 */
final class PageList {

	public const EXPIRY_HOOK = 'plume_page_list_expired';

	/**
	 * Days a list is kept.
	 *
	 * @since NEXT_VERSION
	 */
	public const DAYS = 7;

	/**
	 * Lists kept for one person.
	 *
	 * @since NEXT_VERSION
	 */
	private const KEPT = 30;

	private const PREFIX = 'plume_page_';

	private const INDEX_PREFIX = 'plume_pages_of_';

	/**
	 * Hook the expiry event.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( self::EXPIRY_HOOK, [ self::class, 'drop' ] );
	}

	/**
	 * Keep a new list.
	 *
	 * @since NEXT_VERSION
	 * @param int                              $user_id  Owner.
	 * @param string                           $title    Page title.
	 * @param array<int, mixed>                $sections Sections as the model sent them.
	 * @param array<int, array<string,string>> $to_check Details the person has to fill in.
	 * @return string The list's ID.
	 */
	public static function add( int $user_id, string $title, array $sections, array $to_check ): string {
		$id = \strtolower( \wp_generate_password( 24, false ) );
		\add_option(
			self::PREFIX . $id,
			[
				'user'         => $user_id,
				'title'        => $title,
				'sections'     => $sections,
				'to_check'     => $to_check,
				'created'      => \time(),
				'conversation' => 0,
				'message'      => 0,
				'post_id'      => 0,
				'made'         => false,
			],
			'',
			false
		);
		\wp_schedule_single_event( \time() + self::DAYS * DAY_IN_SECONDS, self::EXPIRY_HOOK, [ $id ] );

		$index        = self::index( $user_id );
		$index[ $id ] = \time();
		foreach ( \array_slice( \array_keys( $index ), 0, -self::KEPT ) as $oldest ) {
			unset( $index[ $oldest ] );
			self::forget( (string) $oldest );
		}
		\update_option( self::INDEX_PREFIX . $user_id, $index, false );

		return $id;
	}

	/**
	 * A list, unless it has expired.
	 *
	 * @since NEXT_VERSION
	 * @param string $id List ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		if ( 1 !== preg_match( '/^[a-z0-9]{24}$/', $id ) ) {
			return null;
		}
		$list = \get_option( self::PREFIX . $id, null );
		if ( ! \is_array( $list ) ) {
			return null;
		}
		if ( (int) ( $list['created'] ?? 0 ) < \time() - self::DAYS * DAY_IN_SECONDS ) {
			self::drop( $id );
			return null;
		}

		return $list;
	}

	/**
	 * Change fields of a list that is still kept.
	 *
	 * @since NEXT_VERSION
	 * @param string               $id      List ID.
	 * @param array<string, mixed> $changes Field => value.
	 * @return void
	 */
	public static function update( string $id, array $changes ): void {
		$list = self::get( $id );
		if ( null !== $list ) {
			\update_option( self::PREFIX . $id, array_merge( $list, $changes ), false );
		}
	}

	/**
	 * Drop one list.
	 *
	 * @since NEXT_VERSION
	 * @param string $id List ID.
	 * @return void
	 */
	public static function drop( string $id ): void {
		$list = \get_option( self::PREFIX . $id, null );
		if ( \is_array( $list ) ) {
			$user_id = (int) ( $list['user'] ?? 0 );
			$index   = self::index( $user_id );
			unset( $index[ $id ] );
			\update_option( self::INDEX_PREFIX . $user_id, $index, false );
		}
		self::forget( $id );
	}

	/**
	 * Drop the lists made in a chat that is being deleted.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id         Owner of the chat.
	 * @param int $conversation_id Chat.
	 * @return void
	 */
	public static function drop_conversation( int $user_id, int $conversation_id ): void {
		foreach ( \array_keys( self::index( $user_id ) ) as $id ) {
			$list = self::get( (string) $id );
			if ( null !== $list && (int) $list['conversation'] === $conversation_id ) {
				self::drop( (string) $id );
			}
		}
	}

	/**
	 * Delete the option and its event, leaving the index to the caller.
	 *
	 * @since NEXT_VERSION
	 * @param string $id List ID.
	 * @return void
	 */
	private static function forget( string $id ): void {
		\delete_option( self::PREFIX . $id );
		\wp_clear_scheduled_hook( self::EXPIRY_HOOK, [ $id ] );
	}

	/**
	 * A person's list IDs, oldest first.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id Person.
	 * @return array<string, int> ID => time kept.
	 */
	private static function index( int $user_id ): array {
		$index = \get_option( self::INDEX_PREFIX . $user_id, [] );

		return \is_array( $index ) ? $index : [];
	}
}
