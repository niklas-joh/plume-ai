<?php
/**
 * Whether a person may edit a meta key of a post.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks WordPress the per-field permission question for a key Plume is about to write.
 *
 * The caller has already decided that Plume may write the key (the site's allow list, or
 * one of Plume's own SEO keys). What is left is whether this person may.
 *
 * A protected key that was registered without a rule of its own, or not registered at
 * all, is refused to everyone by WordPress, administrators included. That default says
 * nothing about the person, so it is lifted for the one check. Everything else still
 * applies: the person must be able to edit the post, a rule registered for the key
 * decides, and other plugins' capability filters run as usual.
 *
 * A revision is never a target: WordPress writes its meta to the parent post, while
 * the rules it would be judged by are those of the revision type.
 *
 * @since NEXT_VERSION
 */
final class MetaAccess {

	/**
	 * Whether a person may edit one meta key of a post.
	 *
	 * A rule that reads the current user assumes that person is the current user.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id WordPress user ID making the change.
	 * @param int    $post_id Post the key belongs to.
	 * @param string $key     Meta key.
	 * @return bool
	 */
	public static function may_edit( int $user_id, int $post_id, string $key ): bool {
		$post_type = (string) \get_post_type( $post_id );
		if ( 'revision' === $post_type ) {
			return false;
		}

		$hook = self::applied_hook( $key, $post_type );
		$lift = \is_protected_meta( $key, 'post' )
			&& ! self::has_rule( [ $hook, "auth_post_meta_{$key}" ], "auth_post_{$post_type}_meta_{$key}" );

		if ( $lift ) {
			\add_filter( $hook, '__return_true', PHP_INT_MAX );
		}
		try {
			return \user_can( $user_id, 'edit_post_meta', $post_id, $key );
		} finally {
			if ( $lift ) {
				\remove_filter( $hook, '__return_true', PHP_INT_MAX );
			}
		}
	}

	/**
	 * The filter map_meta_cap() applies for a key: the one for the post type when
	 * anything is on it, otherwise the one for every post type.
	 *
	 * @since NEXT_VERSION
	 * @param string $key       Meta key.
	 * @param string $post_type Post type of the post.
	 * @return string
	 */
	private static function applied_hook( string $key, string $post_type ): string {
		$for_type = "auth_post_meta_{$key}_for_{$post_type}";

		return [] !== self::callbacks( $for_type ) ? $for_type : "auth_post_meta_{$key}";
	}

	/**
	 * Whether anything other than the WordPress default decides who may edit a key.
	 *
	 * The default for a protected key is `__return_false` added with priority 10 and six
	 * arguments. A refusal added any other way is a rule of its own and is honoured.
	 * `register_meta()` stores an explicit `__return_false` exactly as it stores the
	 * default, so the two cannot be told apart. A site that means to refuse everyone
	 * registers a callback of its own.
	 * The general filter counts even when the post type's one is applied, so a rule for
	 * every post type is not set aside by a type registered without one.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $hooks      The filter map_meta_cap() applies and the general one.
	 * @param string   $deprecated Filter deprecated in WordPress 4.9.8 that it still applies.
	 * @return bool
	 */
	private static function has_rule( array $hooks, string $deprecated ): bool {
		// register_meta() never writes to the deprecated filter, so anything there is a rule.
		if ( [] !== self::callbacks( $deprecated ) ) {
			return true;
		}

		foreach ( array_unique( $hooks ) as $hook ) {
			foreach ( self::callbacks( $hook ) as $callback ) {
				if ( '__return_false' !== $callback['function'] || 10 !== $callback['priority'] || 6 !== $callback['accepted_args'] ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Everything registered on a filter, with its priority and argument count.
	 *
	 * @since NEXT_VERSION
	 * @param string $hook Filter name.
	 * @return array<int, array{function: mixed, priority: int, accepted_args: int}>
	 */
	private static function callbacks( string $hook ): array {
		$registered = $GLOBALS['wp_filter'][ $hook ] ?? null;
		if ( ! is_object( $registered ) ) {
			return [];
		}

		$callbacks = [];
		foreach ( (array) $registered->callbacks as $priority => $at_priority ) {
			foreach ( $at_priority as $callback ) {
				$callbacks[] = [
					'function'      => $callback['function'],
					'priority'      => (int) $priority,
					'accepted_args' => (int) $callback['accepted_args'],
				];
			}
		}

		return $callbacks;
	}
}
