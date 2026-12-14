<?php
/**
 * What the assistant may do on this site without asking, per action.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site's permission list for the assistant's changes.
 *
 * Each action that changes the site has one of three modes:
 *
 *  - never: the assistant is not offered the tool, and a call to it is refused.
 *  - ask:   the assistant proposes the change and a person approves it on the card.
 *  - allow: the assistant proposes the change and the site applies it straight away,
 *           with the same capability checks the approval button would make.
 *
 * Only administrators change the list (Settings), and it applies to every user of the
 * site. A user can still only do what their own capabilities allow, in every mode.
 *
 * @since NEXT_VERSION
 */
final class ToolPermissions {

	public const MODE_NEVER = 'never';

	public const MODE_ASK = 'ask';

	public const MODE_ALLOW = 'allow';

	public const MODES = [ self::MODE_NEVER, self::MODE_ASK, self::MODE_ALLOW ];

	public const CREATE_POST = 'create_post';

	public const UPDATE_POST = 'update_post';

	public const PUBLISH_POST = 'publish_post';

	/**
	 * Option that stores the list as a map of action to mode. Only changes from the default are kept.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const OPTION = 'plume_tool_permissions';

	/**
	 * Post statuses that make a post public, now or later. They are governed by PUBLISH_POST.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const PUBLIC_STATUSES = [ 'publish', 'future' ];

	/**
	 * Mode of an action that has not been set. Today's behaviour: everything is proposed and approved on the card.
	 *
	 * @since NEXT_VERSION
	 * @param string $action Action id.
	 * @return string
	 */
	public static function default_mode( string $action ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- forward-looking hook; callers pass $action so per-action defaults can be added later.
		return self::MODE_ASK;
	}

	/**
	 * Every action on the list, in the order the Settings screen shows them.
	 *
	 * @since NEXT_VERSION
	 * @return array<string,array{label:string,description:string}>
	 */
	public static function actions(): array {
		return [
			self::CREATE_POST  => [
				'label'       => \__( 'Create posts and pages', 'plume' ),
				'description' => \__( 'Add a new post or page as a draft or pending review.', 'plume' ),
			],
			self::UPDATE_POST  => [
				'label'       => \__( 'Change existing posts and pages', 'plume' ),
				'description' => \__( 'Rewrite the content or title of a post that already exists.', 'plume' ),
			],
			self::PUBLISH_POST => [
				'label'       => \__( 'Publish or schedule', 'plume' ),
				'description' => \__( 'Make a post public now or at a later date. Applies on top of the two above.', 'plume' ),
			],
		];
	}

	/**
	 * The mode of one action.
	 *
	 * @since NEXT_VERSION
	 * @param string $action Action id.
	 * @return string One of MODES. An unknown action or a stored value that is not a mode gives the default.
	 */
	public static function mode( string $action ): string {
		$stored = \get_option( self::OPTION, [] );
		$mode   = \is_array( $stored ) ? ( $stored[ $action ] ?? null ) : null;

		return \is_string( $mode ) && \in_array( $mode, self::MODES, true ) ? $mode : self::default_mode( $action );
	}

	/**
	 * The mode of every action.
	 *
	 * @since NEXT_VERSION
	 * @return array<string,string>
	 */
	public static function all(): array {
		$modes = [];
		foreach ( \array_keys( self::actions() ) as $action ) {
			$modes[ $action ] = self::mode( $action );
		}
		return $modes;
	}

	/**
	 * Change the mode of one action.
	 *
	 * @since NEXT_VERSION
	 * @param string $action Action id.
	 * @param string $mode   One of MODES.
	 * @return bool False for an unknown action or mode, which are ignored.
	 */
	public static function set( string $action, string $mode ): bool {
		if ( ! isset( self::actions()[ $action ] ) || ! \in_array( $mode, self::MODES, true ) ) {
			return false;
		}

		$stored = \get_option( self::OPTION, [] );
		$stored = \is_array( $stored ) ? $stored : [];
		if ( self::default_mode( $action ) === $mode ) {
			unset( $stored[ $action ] );
		} else {
			$stored[ $action ] = $mode;
		}
		\update_option( self::OPTION, $stored );

		return true;
	}

	/**
	 * How a change to a post is to be handled, taking every action it involves into account.
	 *
	 * The strictest mode wins (never over ask over allow), so allowing "create posts" never
	 * lets a post go public while "publish or schedule" still asks. Changing a post that is
	 * already live counts as publishing too, because the change is seen by visitors at once
	 * and a rewrite can also take the post offline.
	 *
	 * @since NEXT_VERSION
	 * @param string $action         Action the change belongs to, CREATE_POST or UPDATE_POST.
	 * @param string $status         Status the change would leave the post in, or '' when it is not changed.
	 * @param bool   $post_is_public Whether the post being changed is already live.
	 * @return string One of MODES.
	 */
	public static function mode_for_change( string $action, string $status, bool $post_is_public = false ): string {
		$modes = [ self::mode( $action ) ];
		if ( $post_is_public || \in_array( $status, self::PUBLIC_STATUSES, true ) ) {
			$modes[] = self::mode( self::PUBLISH_POST );
		}

		foreach ( [ self::MODE_NEVER, self::MODE_ASK ] as $strict ) {
			if ( \in_array( $strict, $modes, true ) ) {
				return $strict;
			}
		}
		return self::MODE_ALLOW;
	}

	/**
	 * Whether the site has switched off making a post public from chat.
	 *
	 * @since NEXT_VERSION
	 * @param string $status Status the change would leave the post in.
	 * @return bool True when the status is public and "publish or schedule" is never.
	 */
	public static function publishing_is_off( string $status ): bool {
		return \in_array( $status, self::PUBLIC_STATUSES, true ) && self::MODE_NEVER === self::mode( self::PUBLISH_POST );
	}

	/**
	 * The actions an "Always allow" on a plan's card would switch to approve all.
	 *
	 * The kind of change the plan makes, and publishing too when the change makes the post
	 * public or is made to a post that is already live.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan           Stored plan.
	 * @param bool  $post_is_public Whether the post an update plan changes is already live.
	 * @return string[] Action ids.
	 */
	public static function actions_for_plan( array $plan, bool $post_is_public = false ): array {
		$actions = [ 'update' === ( $plan['plan_type'] ?? 'create' ) ? self::UPDATE_POST : self::CREATE_POST ];
		if ( $post_is_public || \in_array( (string) ( $plan['post_status'] ?? '' ), self::PUBLIC_STATUSES, true ) ) {
			$actions[] = self::PUBLISH_POST;
		}
		return $actions;
	}
}
