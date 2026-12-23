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
 * The one policy for the assistant's changes: the site's permission list, the write setting,
 * and the capabilities a person needs. Chat tools, abilities, the plan card and scheduling ask
 * these rules; each caller keeps its own order of checks and its own wording.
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
 * @since 2.5.0
 */
final class ToolPermissions {

	public const MODE_NEVER = 'never';

	public const MODE_ASK = 'ask';

	public const MODE_ALLOW = 'allow';

	public const MODES = [ self::MODE_NEVER, self::MODE_ASK, self::MODE_ALLOW ];

	public const CREATE_POST = 'create_post';

	public const UPDATE_POST = 'update_post';

	public const PUBLISH_POST = 'publish_post';

	public const SEO_META = 'seo_meta';

	/**
	 * The four fields that make up an SEO plan. Single source for staging, merging, and applying.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	public const SEO_FIELDS = [ 'meta_title', 'og_description', 'excerpt', 'alt_text' ];

	/**
	 * Option that stores the list as a map of action to mode. Only changes from the default are kept.
	 *
	 * @since 2.5.0
	 * @var string
	 */
	public const OPTION = 'plume_tool_permissions';

	/**
	 * Post statuses that make a post public, now or later. They are governed by PUBLISH_POST.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	public const PUBLIC_STATUSES = [ 'publish', 'future' ];

	/**
	 * Whether the site allows Plume's tools to write at all.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function writes_are_on(): bool {
		return (bool) \get_option( 'plume_enable_write_tools', true );
	}

	/**
	 * Mode of an action that has not been set. Today's behaviour: posts are proposed and approved on
	 * the card, and SEO details are written straight away, so no site changes until an administrator does.
	 *
	 * @since 2.5.0
	 * @param string $action Action id.
	 * @return string
	 */
	public static function default_mode( string $action ): string {
		return self::SEO_META === $action ? self::MODE_ALLOW : self::MODE_ASK;
	}

	/**
	 * Every action on the list, in the order the Settings screen shows them.
	 *
	 * @since 2.5.0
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
			self::SEO_META     => [
				'label'       => \__( 'Write SEO details', 'plume' ),
				'description' => \__( 'Set the meta title, description, excerpt and image alt text of a post. Changing them does not change the post itself.', 'plume' ),
			],
		];
	}

	/**
	 * The mode of one action.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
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
	 * @since 2.5.0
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
	 * Whether the site has switched an action off.
	 *
	 * @since NEXT_VERSION
	 * @param string $action Action id.
	 * @return bool True when the mode is never.
	 */
	public static function is_off( string $action ): bool {
		return self::MODE_NEVER === self::mode( $action );
	}

	/**
	 * Why the site does not allow a tool right now, or null when it does.
	 *
	 * @since NEXT_VERSION
	 * @param bool        $writes Whether the tool needs the site's write tools to be on.
	 * @param string|null $action Action in the permission list, or null when the tool has none.
	 * @param string|null $module Module the tool belongs to, or null when it belongs to none.
	 * @return string|null ToolRegistry::UNAVAILABLE_WRITE_TOOLS_OFF, UNAVAILABLE_PERMISSION_NEVER, UNAVAILABLE_MODULE_OFF, or null.
	 */
	public static function tool_refusal( bool $writes, ?string $action, ?string $module ): ?string {
		if ( $writes && ! self::writes_are_on() ) {
			return ToolRegistry::UNAVAILABLE_WRITE_TOOLS_OFF;
		}
		if ( null !== $action && self::is_off( $action ) ) {
			return ToolRegistry::UNAVAILABLE_PERMISSION_NEVER;
		}
		if ( null !== $module && ! ( new \Plume\Core\ModuleRegistry() )->is_enabled( $module ) ) {
			return ToolRegistry::UNAVAILABLE_MODULE_OFF;
		}
		return null;
	}

	/**
	 * How a stored plan is to be handled, taking every action it involves into account.
	 *
	 * The strictest mode wins (never over ask over allow), so allowing "create posts" never
	 * lets a post go public while "publish or schedule" still asks. Changing a post that is
	 * already live counts as publishing too, because the change is seen by visitors at once
	 * and a rewrite can also take the post offline.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan Stored plan.
	 * @return string One of MODES.
	 */
	public static function decide( array $plan ): string {
		$modes = \array_map( [ self::class, 'mode' ], self::actions_for_plan( $plan ) );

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
	 * @since 2.5.0
	 * @param string $status Status the change would leave the post in.
	 * @return bool True when the status is public and "publish or schedule" is never.
	 */
	public static function publishing_is_off( string $status ): bool {
		return \in_array( $status, self::PUBLIC_STATUSES, true ) && self::is_off( self::PUBLISH_POST );
	}

	/**
	 * The kind of change a stored plan makes.
	 *
	 * @since 2.5.0
	 * @param array $plan Stored plan.
	 * @return string One of the post action ids: create_post, update_post or seo_meta.
	 */
	public static function action_for_plan( array $plan ): string {
		return match ( $plan['plan_type'] ?? 'create' ) {
			'update' => self::UPDATE_POST,
			'seo'    => self::SEO_META,
			default  => self::CREATE_POST,
		};
	}

	/**
	 * The actions a plan involves, which "Always allow" on its card would switch to approve all.
	 *
	 * The kind of change the plan makes, and publishing too when the change makes the post
	 * public or is made to a post that is already live. SEO details never involve publishing.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Looks up whether the post an update plan changes is live.
	 * @param array $plan Stored plan.
	 * @return string[] Action ids.
	 */
	public static function actions_for_plan( array $plan ): array {
		if ( 'seo' === ( $plan['plan_type'] ?? '' ) ) {
			return [ self::SEO_META ];
		}

		$target = 'update' === ( $plan['plan_type'] ?? 'create' ) ? \get_post( \absint( $plan['post_id'] ?? 0 ) ) : null;
		$live   = null !== $target && \in_array( $target->post_status, self::PUBLIC_STATUSES, true );

		$actions = [ self::action_for_plan( $plan ) ];
		if ( $live || \in_array( (string) ( $plan['post_status'] ?? '' ), self::PUBLIC_STATUSES, true ) ) {
			$actions[] = self::PUBLISH_POST;
		}
		return $actions;
	}

	/**
	 * Whether a person may create a post of a type.
	 *
	 * @since NEXT_VERSION
	 * @param string   $post_type Post type slug.
	 * @param int|null $user_id   The person, or null for the person making the request.
	 * @return bool False for an unregistered post type.
	 */
	public static function may_create( string $post_type, ?int $user_id = null ): bool {
		$type = \get_post_type_object( $post_type );
		// A post type can set a capability to false to switch it off; the cast keeps that a refusal.
		return null !== $type && self::has_cap( (string) $type->cap->create_posts, $user_id );
	}

	/**
	 * Whether a person may make a post of a type public, now or later.
	 *
	 * @since NEXT_VERSION
	 * @param string   $post_type Post type slug.
	 * @param int|null $user_id   The person, or null for the person making the request.
	 * @return bool False for an unregistered post type.
	 */
	public static function may_publish( string $post_type, ?int $user_id = null ): bool {
		$type = \get_post_type_object( $post_type );
		return null !== $type && self::has_cap( (string) $type->cap->publish_posts, $user_id );
	}

	/**
	 * Whether a person may change the permission list, and so use "Always allow" on a card.
	 *
	 * @since NEXT_VERSION
	 * @param int|null $user_id The person, or null for the person making the request.
	 * @return bool
	 */
	public static function may_change_list( ?int $user_id = null ): bool {
		return self::has_cap( 'manage_options', $user_id );
	}

	/**
	 * A capability check for a named person or for the person making the request.
	 *
	 * @since NEXT_VERSION
	 * @param string   $cap     Capability.
	 * @param int|null $user_id The person, or null for the person making the request.
	 * @return bool
	 */
	private static function has_cap( string $cap, ?int $user_id ): bool {
		return null === $user_id ? \current_user_can( $cap ) : \user_can( $user_id, $cap );
	}
}
