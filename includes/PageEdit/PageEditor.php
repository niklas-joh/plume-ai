<?php
/**
 * Reads a designed page and says who may have it changed, with every check in one place.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\LayoutGuard;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * A block editor page, as far as Plume may change it by asking.
 *
 * Everything runs as the current user. Nothing here saves: the block editor applies a
 * change and the person presses Save. A caller must set the page from what the person
 * has open, never from an ID a model supplied. Saving from the server, with a proposal
 * approved first, is in the history up to commit 839197b, for changing many pages.
 *
 * @since 2.7.0
 */
final class PageEditor {

	/**
	 * Maximum template nesting depth to search for a content block.
	 *
	 * @since 2.7.0
	 */
	private const MAX_TEMPLATE_DEPTH = 5;

	/**
	 * Inject the registry that says which post types are allowed.
	 *
	 * @since 2.7.0
	 * @param ToolRegistry $registry Tool registry.
	 */
	public function __construct( private ToolRegistry $registry ) {}

	/**
	 * A page as numbered parts.
	 *
	 * @since 2.7.0
	 * @param int $post_id Page.
	 * @return array{post_id: int, title: string, version: string, parts: array<int, array<string, mixed>>}|\WP_Error
	 */
	public function read( int $post_id ): array|\WP_Error {
		$post = $this->editable( $post_id );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}

		$tree = BlockTree::parse( $post->post_content );
		if ( null === $tree ) {
			return $this->refuse( 'plume_page_broken', \__( 'This page\'s blocks are not complete, so it cannot be changed safely. Open it in the block editor first.', 'plume' ) );
		}

		return [
			'post_id' => $post->ID,
			'title'   => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'version' => ToolExecutor::post_version( $post ),
			'parts'   => array_values( array_map( [ PageParts::class, 'describe' ], PageParts::of( $post->post_content, $tree, $this->is_template_locked( $post ) ) ) ),
		];
	}

	/**
	 * Whether the current user may have this page changed by asking, and the page when so.
	 *
	 * What the page holds is not looked at: the content to change is what the person has
	 * open, which the caller checks.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return \WP_Post|\WP_Error
	 */
	public function access( int $post_id ): \WP_Post|\WP_Error {
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return $this->forbidden();
		}

		$post = \get_post( $post_id );
		if ( null === $post || 'trash' === $post->post_status ) {
			return $this->refuse( 'plume_page_not_found', \__( 'That page no longer exists.', 'plume' ) );
		}
		// Posts keep the chat in the sidebar.
		if ( 'page' !== $post->post_type ) {
			return $this->refuse( 'plume_page_type', \__( 'Only pages can be changed this way.', 'plume' ) );
		}
		if ( ! \in_array( $post->post_type, $this->registry->allowed_post_types(), true ) ) {
			return $this->refuse( 'plume_page_type', \__( 'Plume is not allowed to change this kind of content. You can allow it in the Plume settings.', 'plume' ) );
		}
		$refusal = $this->may_change( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( ! function_exists( 'use_block_editor_for_post' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		if ( ! \use_block_editor_for_post( $post ) ) {
			return $this->refuse( 'plume_page_classic', \__( 'Only pages made in the WordPress editor can be changed here.', 'plume' ) );
		}
		$builder = LayoutGuard::page_builder( $post );
		if ( null !== $builder ) {
			return $this->refuse(
				'plume_page_builder',
				/* translators: %s: name of a page builder, such as Elementor. */
				\sprintf( \__( 'Only pages made in the WordPress editor can be changed here for now. This one is built with %s.', 'plume' ), $builder )
			);
		}
		if ( $this->is_listing_page( $post->ID ) || ! $this->template_shows_content( $post ) ) {
			return $this->refuse( 'plume_page_template', \__( 'What visitors see here comes from the theme\'s template, not from this page, so changing the page would not show. Edit it in the Site Editor.', 'plume' ) );
		}

		return $this->locked_by_someone( $post ) ?? $post;
	}

	/**
	 * Whether access() would let the current user ask for a change to this page.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return bool
	 */
	public function can_change( int $post_id ): bool {
		return ! \is_wp_error( $this->access( $post_id ) );
	}

	/**
	 * The page, when the current user may have it edited in place.
	 *
	 * @since 2.7.0
	 * @param int $post_id Page.
	 * @return \WP_Post|\WP_Error
	 */
	private function editable( int $post_id ): \WP_Post|\WP_Error {
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return $this->forbidden();
		}

		$post = \get_post( $post_id );
		if ( null === $post || 'revision' === $post->post_type || 'trash' === $post->post_status ) {
			return $this->refuse( 'plume_page_not_found', \__( 'That page no longer exists.', 'plume' ) );
		}
		if ( ! \in_array( $post->post_type, $this->registry->allowed_post_types(), true ) ) {
			return $this->refuse( 'plume_page_type', \__( 'Plume is not allowed to change this kind of content. You can allow it in the Plume settings.', 'plume' ) );
		}
		$builder = LayoutGuard::page_builder( $post );
		if ( null !== $builder ) {
			return $this->refuse(
				'plume_page_builder',
				/* translators: %s: name of a page builder, such as Elementor. */
				\sprintf( \__( 'Only pages made in the WordPress editor can be changed here for now. This one is built with %s.', 'plume' ), $builder )
			);
		}
		if ( ! \has_blocks( $post->post_content ) ) {
			return $this->refuse( 'plume_page_no_blocks', \__( 'This page has no blocks to change one by one.', 'plume' ) );
		}
		if ( $this->is_listing_page( $post->ID ) || ! $this->template_shows_content( $post ) ) {
			return $this->refuse( 'plume_page_template', \__( 'What visitors see here comes from the theme\'s template, not from this page, so changing the page would not show. Edit it in the Site Editor.', 'plume' ) );
		}

		return $post;
	}

	/**
	 * Why the site does not let Plume change this page now.
	 *
	 * @since 2.7.0
	 * @param \WP_Post $post Page.
	 * @return \WP_Error|null
	 */
	private function may_change( \WP_Post $post ): ?\WP_Error {
		// The same actions as a rewrite from chat: a change to a live page is also publishing.
		$actions = ToolPermissions::actions_for_plan(
			[
				'plan_type' => 'update',
				'post_id'   => $post->ID,
			]
		);
		if ( ! ToolPermissions::writes_are_on() || [] !== array_filter( $actions, [ ToolPermissions::class, 'is_off' ] ) ) {
			return $this->refuse( 'plume_page_switched_off', \__( 'Changing this page is switched off in the Plume settings.', 'plume' ) );
		}

		return null;
	}

	/**
	 * Refuse while another person has the page open in the editor.
	 *
	 * @since 2.7.0
	 * @param \WP_Post $post Page.
	 * @return \WP_Error|null
	 */
	private function locked_by_someone( \WP_Post $post ): ?\WP_Error {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$holder = \wp_check_post_lock( $post->ID );
		if ( ! $holder ) {
			return null;
		}
		$user = \get_userdata( $holder );

		return $this->refuse(
			'plume_page_locked',
			/* translators: %s: a person's name. */
			\sprintf( \__( '%s is editing this page at the moment. Try again when they have finished.', 'plume' ), $user ? $user->display_name : \__( 'Someone else', 'plume' ) )
		);
	}

	/**
	 * Whether the page only holds the place for a list, such as the posts or shop page.
	 *
	 * @since 2.7.0
	 * @param int $post_id Page.
	 * @return bool
	 */
	private function is_listing_page( int $post_id ): bool {
		if ( 'page' === \get_option( 'show_on_front' ) && (int) \get_option( 'page_for_posts' ) === $post_id ) {
			return true;
		}

		return function_exists( 'wc_get_page_id' ) && (int) \wc_get_page_id( 'shop' ) === $post_id;
	}

	/**
	 * Whether the block template for a page shows what is stored in the page.
	 *
	 * A block theme's home page, say, can be built entirely in the template. A classic
	 * theme's PHP templates cannot be looked into.
	 *
	 * @since 2.7.0
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	private function template_shows_content( \WP_Post $post ): bool {
		if ( ! \current_theme_supports( 'block-templates' ) ) {
			return true;
		}

		$is_page = 'page' === $post->post_type;
		$kind    = $is_page ? 'page' : 'single-' . $post->post_type;
		$slugs   = [];
		if ( 'page' === \get_option( 'show_on_front' ) && (int) \get_option( 'page_on_front' ) === $post->ID ) {
			$slugs[] = 'front-page';
		}
		$chosen = (string) \get_page_template_slug( $post );
		if ( '' !== $chosen ) {
			$slugs[] = $chosen;
		}
		$slugs[] = "{$kind}-{$post->post_name}";
		if ( $is_page ) {
			array_push( $slugs, "page-{$post->ID}", 'page' );
		} else {
			array_push( $slugs, $kind, 'single' );
		}
		array_push( $slugs, 'singular', 'index' );

		$template = \resolve_block_template( $is_page ? 'page' : 'single', $slugs, '' );

		return null === $template || $this->has_content_block( \parse_blocks( (string) $template->content ), 0 );
	}

	/**
	 * Whether blocks, or the template parts and patterns they use, include the page's content.
	 *
	 * @since 2.7.0
	 * @param array $blocks Parsed blocks.
	 * @param int   $depth  How many parts and patterns deep this is.
	 * @return bool
	 */
	private function has_content_block( array $blocks, int $depth ): bool {
		foreach ( $blocks as $block ) {
			if ( 'core/post-content' === $block['blockName'] ) {
				return true;
			}

			$inside = '';
			if ( 'core/template-part' === $block['blockName'] ) {
				$part   = \get_block_template( \get_stylesheet() . '//' . ( $block['attrs']['slug'] ?? '' ), 'wp_template_part' );
				$inside = (string) ( $part->content ?? '' );
			} elseif ( 'core/pattern' === $block['blockName'] ) {
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( (string) ( $block['attrs']['slug'] ?? '' ) );
				$inside  = (string) ( $pattern['content'] ?? '' );
			}

			$nested = '' === $inside ? $block['innerBlocks'] : \parse_blocks( $inside );
			if ( $depth < self::MAX_TEMPLATE_DEPTH && $this->has_content_block( $nested, $depth + ( '' === $inside ? 0 : 1 ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the post type locks the layout of everything of its kind.
	 *
	 * @since 2.7.0
	 * @since NEXT_VERSION Public, for the request that changes a page.
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	public function is_template_locked( \WP_Post $post ): bool {
		return ! empty( \get_post_type_object( $post->post_type )->template_lock );
	}

	/**
	 * The refusal for a person who may not edit the page.
	 *
	 * @since 2.7.0
	 * @return \WP_Error
	 */
	private function forbidden(): \WP_Error {
		return $this->refuse( 'plume_page_forbidden', \__( 'You are not allowed to edit this page.', 'plume' ), 403 );
	}

	/**
	 * Build a refusal.
	 *
	 * @since 2.7.0
	 * @param string $code    Stable code.
	 * @param string $message Message for the person.
	 * @param int    $status  HTTP status for a caller that answers over REST.
	 * @return \WP_Error
	 */
	private function refuse( string $code, string $message, int $status = 409 ): \WP_Error {
		return new \WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
