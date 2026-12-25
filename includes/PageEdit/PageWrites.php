<?php
/**
 * The one safe way to save new content over an existing page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\SaveCheck;
use Plume\Tools\ToolPermissions;

/**
 * Every part of Plume that rewrites a page asks the same questions first and saves the same way.
 *
 * Whether the person may edit the page at all is the caller's job.
 *
 * @since NEXT_VERSION
 */
final class PageWrites {

	/**
	 * Fields of a post, besides its body, that are filtered again on every save.
	 *
	 * @since NEXT_VERSION
	 */
	private const RESAVED_FIELDS = [ 'post_title', 'post_excerpt', 'post_content_filtered' ];

	/**
	 * Why the site does not let Plume change this page now.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return \WP_Error|null
	 */
	public static function may_change( \WP_Post $post ): ?\WP_Error {
		// The same actions as a rewrite from chat: a change to a live page is also publishing.
		$actions = ToolPermissions::actions_for_plan(
			[
				'plan_type' => 'update',
				'post_id'   => $post->ID,
			]
		);
		if ( ! ToolPermissions::writes_are_on() || [] !== array_filter( $actions, [ ToolPermissions::class, 'is_off' ] ) ) {
			return self::refuse( 'plume_page_switched_off', \__( 'Changing this page is switched off in the Plume settings.', 'plume' ) );
		}

		return null;
	}

	/**
	 * Refuse while another person has the page open in the editor.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return \WP_Error|null
	 */
	public static function locked_by_someone( \WP_Post $post ): ?\WP_Error {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$holder = \wp_check_post_lock( $post->ID );
		if ( ! $holder ) {
			return null;
		}
		$user = \get_userdata( $holder );

		return self::refuse(
			'plume_page_locked',
			/* translators: %s: a person's name. */
			\sprintf( \__( '%s is editing this page at the moment. Try again when they have finished.', 'plume' ), $user ? $user->display_name : \__( 'Someone else', 'plume' ) )
		);
	}

	/**
	 * Refuse when saving would change something nobody asked about.
	 *
	 * WordPress filters the whole body for people who may not post any HTML, and the title
	 * and excerpt are saved again too. Its filters are run here without saving, and are
	 * never removed.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post    Page.
	 * @param string   $content Content about to be saved.
	 * @return \WP_Error|null
	 */
	public static function would_alter( \WP_Post $post, string $content ): ?\WP_Error {
		$fields = [ 'post_content' => $content ];
		foreach ( self::RESAVED_FIELDS as $field ) {
			$fields[ $field ] = (string) $post->$field;
		}

		return SaveCheck::would_alter( $fields, $post->ID )
			? self::refuse( 'plume_page_would_alter', \__( 'Saving this page as you would also change parts you did not ask about, because it holds code your account may not save. Ask an administrator to make this change.', 'plume' ) )
			: null;
	}

	/**
	 * Save new content, and put the old back if something on the site altered it on the way in.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post    Page as it is now.
	 * @param string   $content New content.
	 * @return bool|\WP_Error True on success. `plume_page_not_restored` when the page is left altered.
	 */
	public static function save( \WP_Post $post, string $content ): bool|\WP_Error {
		\wp_save_post_revision( $post->ID );

		$result = self::write( $post->ID, $content );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		if ( \get_post( $post->ID )->post_content === $content ) {
			return true;
		}

		self::write( $post->ID, $post->post_content );
		if ( \get_post( $post->ID )->post_content === $post->post_content ) {
			return self::refuse( 'plume_page_altered', \__( 'Something on this site changes the page as it is saved, so it was left as it was.', 'plume' ) );
		}

		return self::refuse( 'plume_page_not_restored', \__( 'Something on this site changed the page as it was saved, and it could not be put back. Please check the page and its revisions.', 'plume' ) );
	}

	/**
	 * Save a page's content through WordPress.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param string $content Content.
	 * @return int|\WP_Error
	 */
	private static function write( int $post_id, string $content ): int|\WP_Error {
		return \wp_update_post(
			\wp_slash(
				[
					'ID'            => $post_id,
					'post_content'  => $content,
					// Empty leaves the template as it is. Naming one the theme no longer has fails after the save.
					'page_template' => '',
				]
			),
			true
		);
	}

	/**
	 * Build a refusal.
	 *
	 * @since NEXT_VERSION
	 * @param string $code    Stable code.
	 * @param string $message Message for the person.
	 * @return \WP_Error
	 */
	private static function refuse( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message, [ 'status' => 409 ] );
	}
}
