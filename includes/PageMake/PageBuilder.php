<?php
/**
 * Draws a page and saves it as a draft.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Content\LayoutGuard;
use Plume\Content\SaveCheck;
use Plume\PageKit\DesignedLook;
use Plume\PageKit\SectionKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The steps every page Plume makes goes through. Nothing here checks who is asking, takes a lock or
 * records what was made: that is the caller's work.
 *
 * @since NEXT_VERSION
 */
final class PageBuilder {

	/**
	 * A list of sections as block content in a design.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, mixed>         $sections    Sections in SectionList's shape.
	 * @param array<string, string>     $design      Design settings, from PageLooks::settings().
	 * @param bool                      $shows_title Whether the theme shows the page title itself.
	 * @param array<string, mixed>|null $made    The page's own design, from PageDesigner::of(), in place of a ready-made one.
	 * @return string|\WP_Error
	 */
	public static function draw( array $sections, array $design, bool $shows_title, ?array $made = null ): string|\WP_Error {
		$kit = null === $made ? SectionKit::for_look( $design['style'], $design ) : new DesignedLook( $made, $design );

		return $kit->page( [ 'sections' => $sections ], $shows_title );
	}

	/**
	 * The title as WordPress will store it, for a new page that it would save unchanged for this person.
	 *
	 * @since NEXT_VERSION
	 * @param string $title   Page title.
	 * @param string $content Page content.
	 * @return string|null Null when WordPress would change the title or the content.
	 */
	public static function as_stored( string $title, string $content ): ?string {
		$stored = SaveCheck::filtered( 'post_title', $title, 0 );
		// WordPress may store "&" as an entity, which reads the same.
		if ( html_entity_decode( $stored, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $title || SaveCheck::would_alter( [ 'post_content' => $content ], 0 ) ) {
			return null;
		}

		return $stored;
	}

	/**
	 * Insert a draft page. Call finish() next, so that a caller can note the page in between.
	 *
	 * @since NEXT_VERSION
	 * @param string                $title   Page title.
	 * @param string                $content Page content.
	 * @param int                   $user_id Author.
	 * @param int                   $order   Place in the order of pages.
	 * @param array<string, string> $meta Post meta the page must never be without.
	 * @return int|\WP_Error Page ID.
	 */
	public static function insert( string $title, string $content, int $user_id, int $order = 0, array $meta = [] ): int|\WP_Error {
		return \wp_insert_post(
			\wp_slash(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => $title,
					'post_name'    => self::slug( $title, $content ),
					'post_content' => $content,
					'post_author'  => $user_id,
					'menu_order'   => $order,
					'meta_input'   => $meta,
				]
			),
			true
		);
	}

	/**
	 * Set what the theme needs on a draft, and check that the page was stored as built.
	 *
	 * @since NEXT_VERSION
	 * @param int                                                                                           $post_id The draft.
	 * @param string                                                                                        $content Content as built.
	 * @param string                                                                                        $title   Title as it should be stored.
	 * @param array{shows_title: bool, template: string, meta: array<string, string|array<string, string>>} $theme   From ThemePages.
	 * @return bool False when the caller should not keep what it saved.
	 */
	public static function finish( int $post_id, string $content, string $title, array $theme ): bool {
		$meta = ThemePages::meta_of( $theme );
		foreach ( $meta as $key => $value ) {
			\update_post_meta( $post_id, $key, \wp_slash( $value ) );
		}

		\clean_post_cache( $post_id );
		$post = \get_post( $post_id );
		if ( null === $post || 'draft' !== $post->post_status || $post->post_content !== $content || $post->post_title !== $title ) {
			return false;
		}
		foreach ( $meta as $key => $value ) {
			if ( \get_post_meta( $post_id, $key, true ) !== $value ) {
				return false;
			}
		}

		return \use_block_editor_for_post( $post );
	}

	/**
	 * The address of a new page, unique among the live ones.
	 *
	 * @since NEXT_VERSION
	 * @param string $title   Page title.
	 * @param string $content Page content.
	 * @return string
	 */
	public static function slug( string $title, string $content ): string {
		$base = \sanitize_title( $title );
		$base = '' === $base ? 'page' : $base;
		$slug = \wp_unique_post_slug( $base, 0, 'publish', 'page', 0 );

		// A button on the page that points at the page itself would otherwise look like a found link.
		return \in_array( $slug, PageLinks::own_paths( $content ), true )
			? \wp_unique_post_slug( $base . '-page', 0, 'publish', 'page', 0 )
			: $slug;
	}

	/**
	 * Whether a page is a draft still exactly as Plume last built it, so that drawing it again
	 * writes over nobody's work.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	public static function is_as_built( \WP_Post $post ): bool {
		$meta = \get_post_meta( $post->ID, PageMaker::META, true );

		// A page builder keeps its own copy of a page elsewhere.
		return 'draft' === $post->post_status
			&& null === LayoutGuard::page_builder( $post )
			&& \is_array( $meta )
			&& isset( $meta['built'] )
			&& md5( $post->post_content ) === $meta['built']
			&& ! self::has_unsaved_work( $post );
	}

	/**
	 * Whether someone has an autosave of this page that differs from what is saved.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	public static function has_unsaved_work( \WP_Post $post ): bool {
		$autosave = \wp_get_post_autosave( $post->ID );

		return false !== $autosave
			&& $autosave->post_modified_gmt > $post->post_modified_gmt
			&& $autosave->post_content !== $post->post_content;
	}
}
