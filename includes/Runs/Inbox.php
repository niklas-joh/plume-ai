<?php
/**
 * Switches and visibility rules of the review inbox.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who may see a proposal, and whether the inbox is on or worth listing.
 *
 * @since NEXT_VERSION
 */
final class Inbox {

	/**
	 * Whether the review inbox is on. It is on by default; returning false is the kill switch.
	 *
	 * With it off there is no menu entry and no route answers. Retention and the privacy tools stay
	 * on, because they protect data, and so do the proposals already stored.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Switch the review inbox off. It is on by default and nothing needs to turn it on.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Whether the inbox is on. Default true.
		 */
		return false !== \apply_filters( 'plume_review_inbox_enabled', true );
	}

	/**
	 * Whether the Activity menu entry is worth listing: a skill can run in the background, or a run has been stored.
	 *
	 * Nothing starts a run yet, so an entry that would always be empty is not shown. A stored run keeps
	 * it listed after a skill's plugin is deactivated, so waiting proposals stay reachable.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function listed(): bool {
		return self::enabled() && ( ( new RunStore() )->in_use() || RunEngine::has_handlers() );
	}

	/**
	 * Whether a person may see, approve or reject a proposal: it is one of their runs, or they manage the site.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @param int                 $user_id  The person.
	 * @return bool
	 */
	public static function can_see( array $proposal, int $user_id ): bool {
		return \user_can( $user_id, 'edit_posts' )
			&& ( (int) $proposal['run_user_id'] === $user_id || \user_can( $user_id, 'manage_options' ) );
	}

	/**
	 * Whether a person may see, and so stop, a run: it is one of theirs, or they manage the site.
	 *
	 * Checked on the current user's capabilities at request time, so an owner who has since lost
	 * `edit_posts` is refused. It does not ask for the skill's own capability: stopping only reduces
	 * activity, and an administrator must be able to stop a run of a skill they could not start.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $run     A run with at least its `user_id`.
	 * @param int                 $user_id The person.
	 * @return bool
	 */
	public static function can_see_run( array $run, int $user_id ): bool {
		return \user_can( $user_id, 'edit_posts' )
			&& ( (int) $run['user_id'] === $user_id || \user_can( $user_id, 'manage_options' ) );
	}

	/**
	 * How many changes wait for a person to decide, for the badge on the menu.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return int
	 */
	public static function waiting_count( int $user_id ): int {
		$cache_key = 'waiting_' . $user_id;
		$cached    = \wp_cache_get( $cache_key, 'plume_inbox' );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		$count = ( new RunStore() )->count_waiting( self::owner_filter( $user_id ) );
		\wp_cache_set( $cache_key, $count, 'plume_inbox', 60 );
		return $count;
	}

	/**
	 * Remove the cached waiting count for a person. Call after a proposal status changes.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return void
	 */
	public static function clear_waiting_count( int $user_id ): void {
		\wp_cache_delete( 'waiting_' . $user_id, 'plume_inbox' );
	}

	/**
	 * Which runs a person's list covers: their own, or null (all) for someone who manages the site.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return int|null
	 */
	public static function owner_filter( int $user_id ): ?int {
		return \user_can( $user_id, 'manage_options' ) ? null : $user_id;
	}
}
