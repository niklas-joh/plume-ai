<?php
/**
 * Says which posts chat must not rewrite.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps designed pages safe from a rewrite of their body.
 *
 * Chat reads a post as plain text and writes the whole body back from Markdown. That
 * loses anything text cannot rebuild, and a page builder shows its own copy of the page,
 * so the rewrite would not even appear. Both are declined.
 *
 * @since NEXT_VERSION
 */
final class LayoutGuard {

	/**
	 * Blocks that are text or one piece of media. Every other block declines.
	 *
	 * @since NEXT_VERSION
	 */
	private const SIMPLE_BLOCKS = [
		'core/audio',
		'core/code',
		'core/embed',
		'core/file',
		'core/footnotes',
		'core/freeform',
		'core/gallery',
		'core/heading',
		'core/image',
		'core/list',
		'core/list-item',
		'core/more',
		'core/nextpage',
		'core/paragraph',
		'core/preformatted',
		'core/pullquote',
		'core/quote',
		'core/separator',
		'core/spacer',
		'core/table',
		'core/verse',
		'core/video',
	];

	/**
	 * Why a rewrite of a post's body is declined.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post|object $post The post (a WP_Post, or any object with ID and post_content).
	 * @return string|null A sentence or two for the person, or null when the body may be rewritten.
	 */
	public static function refusal( object $post ): ?string {
		$builder = self::page_builder( $post );
		$reason  = null;

		if ( null !== $builder ) {
			$reason = \sprintf(
				/* translators: %1$s: name of a page builder, such as Elementor. */
				\__( 'Chat cannot edit pages built with %1$s yet. For now it only works with the WordPress editor, so please edit this one in %1$s.', 'plume' ),
				$builder
			);
		} elseif ( self::has_designed_blocks( \parse_blocks( (string) $post->post_content ) ) ) {
			$reason = \__( 'It has layout or special blocks (such as columns, buttons or forms) that chat cannot rebuild, so rewriting it would lose them. Please edit it in the block editor.', 'plume' );
		}

		if ( null === $reason ) {
			return null;
		}

		/**
		 * Filters whether chat leaves a designed page's body alone.
		 *
		 * Return false to let chat rewrite this post as it would any other.
		 *
		 * @since NEXT_VERSION
		 * @param bool            $protect Whether to decline the rewrite. Default true.
		 * @param \WP_Post|object $post    The post that would be rewritten.
		 */
		return \apply_filters( 'plume_protect_page_layout', true, $post ) ? $reason : null;
	}

	/**
	 * The page builder that owns a post, going by what the builder stores.
	 *
	 * A builder handed back to the WordPress editor changes or clears its marker, and the
	 * post then counts as an ordinary one.
	 *
	 * @since NEXT_VERSION
	 * @param object $post The post.
	 * @return string|null The builder's name, or null when none owns the post.
	 */
	private static function page_builder( object $post ): ?string {
		$id      = (int) $post->ID;
		$meta    = static fn( string $key ): mixed => \get_post_meta( $id, $key, true );
		$content = (string) $post->post_content;
		// A builder's shortcode counts in a classic body only: a block post may just quote one.
		$classic = static fn( string $shortcode ): bool => str_contains( $content, $shortcode ) && ! \has_blocks( $content );

		return match ( true ) {
			'builder' === $meta( '_elementor_edit_mode' ) => 'Elementor',
			(bool) $meta( '_fl_builder_enabled' ) => 'Beaver Builder',
			'on' === $meta( '_et_pb_use_builder' ), $classic( '[et_pb_section' ) => 'Divi',
			'true' === $meta( '_wpb_vc_js_status' ), $classic( '[vc_row' ) => 'WPBakery',
			$classic( '[fusion_builder_container' ) => 'Avada Builder',
			// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The value Bricks stores.
			(bool) $meta( '_bricks_page_content_2' ) && 'wordpress' !== $meta( '_bricks_editor_mode' ) => 'Bricks',
			(bool) $meta( 'panels_data' ) => 'SiteOrigin Page Builder',
			(bool) $meta( 'brizy_enabled' ) => 'Brizy',
			(bool) $meta( '_breakdance_data' ) => 'Breakdance',
			(bool) $meta( 'ct_builder_shortcodes' ), (bool) $meta( '_ct_builder_shortcodes' ), (bool) $meta( '_ct_builder_json' ), (bool) $meta( '_oxygen_data' ) => 'Oxygen',
			default => null,
		};
	}

	/**
	 * Whether any block, at any depth, is more than text or one piece of media.
	 *
	 * @since NEXT_VERSION
	 * @param array $blocks From parse_blocks().
	 * @return bool
	 */
	private static function has_designed_blocks( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			// Null for classic content and the space between blocks.
			$name = $block['blockName'] ?? null;

			// Embeds saved before WordPress 5.6 are named core-embed/*.
			if ( null !== $name && ! str_starts_with( $name, 'core-embed/' ) && ! \in_array( $name, self::SIMPLE_BLOCKS, true ) ) {
				return true;
			}

			if ( self::has_designed_blocks( $block['innerBlocks'] ?? [] ) ) {
				return true;
			}
		}

		return false;
	}
}
