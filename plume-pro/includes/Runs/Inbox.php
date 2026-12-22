<?php
/**
 * Switches and visibility rules of the review inbox.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who may see a proposal, and whether the inbox is on or worth listing.
 *
 * @since 2.5.0
 */
final class Inbox {

	/**
	 * Whether the review inbox is on. It is on by default; returning false is the kill switch.
	 *
	 * With it off there is no menu entry and no route answers. Retention and the privacy tools stay
	 * on, because they protect data, and so do the proposals already stored.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Switch the review inbox off. It is on by default and nothing needs to turn it on.
		 *
		 * @since 2.5.0
		 * @param bool $enabled Whether the inbox is on. Default true.
		 */
		return false !== \apply_filters( 'plume_review_inbox_enabled', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A filter Plume has had since 2.5.0.
	}

	/**
	 * Whether the Activity menu entry is worth listing: a run has been stored, or the person can switch a skill on.
	 *
	 * A stored run keeps the entry listed after a skill's plugin is deactivated, so waiting proposals stay
	 * reachable. A skill that can run but has not run yet is listed for an administrator only, who is the one
	 * who can switch it on, so an editor does not get an empty screen on a site that never opts in.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public static function listed(): bool {
		if ( ! self::enabled() ) {
			return false;
		}

		return ( new RunStore() )->in_use() || ( \current_user_can( 'manage_options' ) && RunEngine::has_handlers() );
	}

	/**
	 * Whether a person may see, approve or reject a proposal: it is one of their runs, or they manage the site.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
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
	 * Cached by RunStore, so it can be a few minutes old if a change lands while it is being counted.
	 *
	 * @since 2.5.0
	 * @param int $user_id The person.
	 * @return int
	 */
	public static function waiting_count( int $user_id ): int {
		return ( new RunStore() )->count_waiting( self::owner_filter( $user_id ) );
	}

	/**
	 * Which runs a person's list covers: their own, or null (all) for someone who manages the site.
	 *
	 * @since 2.5.0
	 * @param int $user_id The person.
	 * @return int|null
	 */
	public static function owner_filter( int $user_id ): ?int {
		return \user_can( $user_id, 'manage_options' ) ? null : $user_id;
	}
}
