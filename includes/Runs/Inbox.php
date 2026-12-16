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
			&& ( $proposal['run_user_id'] === $user_id || \user_can( $user_id, 'manage_options' ) );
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
