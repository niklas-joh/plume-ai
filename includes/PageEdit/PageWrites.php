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
	 * Whether what visitors see can be changed by this person, not only a draft.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	public static function may_publish( \WP_Post $post ): bool {
		return ! \in_array( $post->post_status, [ 'publish', 'private', 'future' ], true ) || \current_user_can( 'publish_post', $post->ID );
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
	 * @param \WP_Post             $post    Page.
	 * @param string               $content Content about to be saved.
	 * @param array<string,string> $changes Optional. Other post fields about to be saved with it.
	 * @return \WP_Error|null
	 */
	public static function would_alter( \WP_Post $post, string $content, array $changes = [] ): ?\WP_Error {
		$fields = [ 'post_content' => $content ] + $changes;
		foreach ( self::RESAVED_FIELDS as $field ) {
			$fields[ $field ] ??= (string) $post->$field;
		}

		return SaveCheck::would_alter( $fields, $post->ID )
			? self::refuse( 'plume_page_would_alter', \__( 'Saving this page as you would also change parts you did not ask about, because it holds code your account may not save. Ask an administrator to make this change.', 'plume' ) )
			: null;
	}

	/**
	 * Save new fields, and put the old back if something on the site altered them on the way in.
	 * The status, the date and the address are not changed.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post                                                                        $post    Page as it is now.
	 * @param string|array{post_title?: string, post_content?: string, post_excerpt?: string} $changes New content, or
	 *        new values by post field.
	 * @return bool|\WP_Error True on success. `plume_page_not_restored` when the page is left altered.
	 */
	public static function save( \WP_Post $post, string|array $changes ): bool|\WP_Error {
		$changes = \is_string( $changes ) ? [ 'post_content' => $changes ] : $changes;
		$before  = [];
		foreach ( \array_keys( $changes ) as $field ) {
			$before[ $field ] = (string) $post->$field;
		}
		\wp_save_post_revision( $post->ID );

		$result = self::write( $post, $changes );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		if ( self::holds( $post, $changes ) ) {
			return true;
		}

		// The status is put back too, where saving moved it.
		self::write( $post, $before + [ 'post_status' => $post->post_status ] );
		if ( self::holds( $post, $before ) ) {
			return self::refuse( 'plume_page_altered', \__( 'Something on this site changes the page as it is saved, so it was left as it was.', 'plume' ) );
		}

		return self::refuse( 'plume_page_not_restored', \__( 'Something on this site changed the page as it was saved, and it could not be put back. Please check the page and its revisions.', 'plume' ) );
	}

	/**
	 * Whether the page now has these values, and the status and date it had before.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post             $post   Page as it was.
	 * @param array<string,string> $fields Values by post field.
	 * @return bool
	 */
	private static function holds( \WP_Post $post, array $fields ): bool {
		$saved    = \get_post( $post->ID );
		$expected = $fields + [
			'post_status' => $post->post_status,
			'post_date'   => $post->post_date,
		];
		foreach ( $expected as $field => $value ) {
			if ( (string) $saved->$field !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Save a page's fields through WordPress.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post                                                                                       $post   Page.
	 * @param array{post_title?: string, post_content?: string, post_excerpt?: string, post_status?: string} $fields Values by post field.
	 * @return int|\WP_Error
	 */
	private static function write( \WP_Post $post, array $fields ): int|\WP_Error {
		return \wp_update_post(
			\wp_slash(
				$fields + [
					'ID'            => $post->ID,
					// Without this, WordPress moves the date of a draft that never had one to now.
					'edit_date'     => true,
					'post_date'     => $post->post_date,
					'post_date_gmt' => $post->post_date_gmt,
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
