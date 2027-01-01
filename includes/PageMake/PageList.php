<?php
/**
 * The pages chat has written but nobody has opened yet.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Extension\Hooks;
use Plume\PageKit\SectionList;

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
	 * @param bool                             $light    Whether the page was asked to have no dark background.
	 * @param string                           $from_site The website its words came from, or ''.
	 * @param string                           $suggested_feel The look that suits the business, from DesignFeels::suggested().
	 * @return string The list's ID.
	 */
	public static function add( int $user_id, string $title, array $sections, array $to_check, bool $light = false, string $from_site = '', string $suggested_feel = '' ): string {
		$sections = self::with_layouts( $sections, $title );
		$id       = \strtolower( \wp_generate_password( 24, false ) );
		$extras   = ( $light ? [ 'background' => 'light' ] : [] )
			+ ( '' === $from_site ? [] : [ 'from_site' => $from_site ] )
			+ ( '' === $suggested_feel ? [] : [ 'suggested_feel' => $suggested_feel ] );
		\add_option(
			self::PREFIX . $id,
			[
				'user'         => $user_id,
				'title'        => $title,
				'sections'     => $sections,
				'to_check'     => $to_check,
				// The design the card shows until another is picked on it.
				'look'         => PageLooks::choose( null, $user_id ),
				'created'      => \time(),
				'conversation' => 0,
				'message'      => 0,
				'post_id'      => 0,
				'made'         => false,
			] + $extras,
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
	 * The sections with the layouts an add-on chooses for them. The choice is kept with the
	 * sections, so that the page is drawn the same way every time.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, mixed> $sections Sections as written.
	 * @param string            $title    Page title.
	 * @return array<int, mixed>
	 */
	public static function with_layouts( array $sections, string $title ): array {
		$sections = SectionList::without_layouts( $sections );

		/**
		 * Choose a layout for each section of a page, once, when the page has been written.
		 *
		 * @since NEXT_VERSION
		 * @param array<int, mixed> $sections Sections as written, checked by Plume.
		 * @param string            $title    Page title.
		 */
		$chosen = \apply_filters( Hooks::PAGE_LAYOUT_CHOICE, $sections, $title ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hooks::PAGE_LAYOUT_CHOICE is 'plume_page_section_layouts'.

		foreach ( $sections as $index => $section ) {
			$theirs = $chosen[ $index ] ?? null;
			if ( \is_array( $section )
				&& \is_array( $theirs )
				&& ( $theirs['type'] ?? null ) === ( $section['type'] ?? null )
				&& SectionList::is_variant( $theirs['variant'] ?? null )
			) {
				$sections[ $index ]['variant'] = $theirs['variant'];
			}
		}

		return $sections;
	}

	/**
	 * A list, unless it has expired.
	 *
	 * @since NEXT_VERSION
	 * @param string $id List ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		if ( 1 !== preg_match( '/^[a-z0-9]{24}$/D', $id ) ) {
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
	 * Keep the design picked on a card, so that the card still shows it after a reload.
	 *
	 * Takes the lock that making the page takes, and reads again under it, so that this write can
	 * never undo what making the page has just recorded. Where the page is being made, or already
	 * is, there is nothing to keep.
	 *
	 * @since NEXT_VERSION
	 * @param string $id      List ID.
	 * @param int    $user_id The person who picked.
	 * @param string $look    One of PageLooks::ids().
	 * @return void
	 */
	public static function keep_look( string $id, int $user_id, string $look ): void {
		// Asked before locking, so that nothing is written for someone else's list or a made up ID.
		$list = self::get( $id );
		if ( null === $list || (int) $list['user'] !== $user_id ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$lock = 'plume_make_' . $id;
		if ( ! \WP_Upgrader::create_lock( $lock, MINUTE_IN_SECONDS ) ) {
			return;
		}
		try {
			\wp_cache_delete( self::PREFIX . $id, 'options' );
			$list = self::get( $id );
			if ( null !== $list && ! $list['made'] ) {
				self::update( $id, [ 'look' => $look ] );
			}
		} finally {
			\WP_Upgrader::release_lock( $lock );
		}
	}

	/**
	 * Keep a page's own design with its list.
	 *
	 * Asking for a design takes minutes, in which the page may have been made. So this takes the
	 * lock that making takes and reads again under it, as keep_look() does.
	 *
	 * @since NEXT_VERSION
	 * @param string               $id     List ID.
	 * @param array<string, mixed> $design The design.
	 * @return bool|null Whether the page has been made by now, or null where the design was not kept.
	 */
	public static function keep_design( string $id, array $design ): ?bool {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$lock   = 'plume_make_' . $id;
		$locked = \WP_Upgrader::create_lock( $lock, MINUTE_IN_SECONDS );
		// The design is paid for, so wait out whoever is making the page.
		for ( $tries = 0; ! $locked && $tries < 20; $tries++ ) {
			sleep( 1 );
			$locked = \WP_Upgrader::create_lock( $lock, MINUTE_IN_SECONDS );
		}
		if ( ! $locked ) {
			return null;
		}
		try {
			\wp_cache_delete( self::PREFIX . $id, 'options' );
			$list = self::get( $id );
			if ( null === $list ) {
				return null;
			}
			// A made page takes the design when it is drawn again.
			self::update( $id, [ 'design' => $design ] + ( $list['made'] ? [] : [ 'look' => PageDesigner::LOOK ] ) );

			return (bool) $list['made'];
		} finally {
			\WP_Upgrader::release_lock( $lock );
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
