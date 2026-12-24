<?php
/**
 * The switch for changing designed pages from chat, and what it hooks into.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Tools\ToolRegistry;

/**
 * Turns page editing on, and off again.
 *
 * Off brings back what chat did before: it declines a designed page. Earlier versions of
 * pages already changed stay, and can still be put back.
 *
 * @since NEXT_VERSION
 */
final class PageEditing {

	/**
	 * Whether chat may change designed pages part by part.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_on(): bool {
		/**
		 * Filters whether chat may change the parts of a designed page.
		 *
		 * On by default. Return false to have chat decline designed pages again.
		 *
		 * @since NEXT_VERSION
		 * @param bool $on Whether page editing is on. Default true.
		 */
		return (bool) \apply_filters( 'plume_page_editing_enabled', true );
	}

	/**
	 * What the block editor needs about the open page: whether to link to its review screen,
	 * whether chat can change it now, and the newest earlier version, so a tab left open can tell that chat has changed the page.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Open page, or 0.
	 * @return array{ask: bool, latest: string, show: bool, url: string}
	 */
	public static function editor_data( int $post_id ): array {
		$editor = new PageEditor( new ToolRegistry() );
		$copies = $post_id > 0 ? $editor->copies( $post_id ) : [];
		$copies = \is_wp_error( $copies ) ? [] : $copies;
		$ask    = $post_id > 0 && $editor->covers( $post_id );

		return [
			'ask'    => $ask,
			'latest' => $copies[0]['id'] ?? 'none',
			'show'   => $ask || [] !== $copies,
			'url'    => $post_id > 0 ? PageViewScreen::url( $post_id ) : '',
		];
	}

	/**
	 * Register the routes, the preview and the translation rule.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'plume_register_rest_routes', [ PageEditRestController::class, 'register_routes' ] );
		PagePreview::register_hooks();
		// The earlier versions belong to one page. A translation must not start with them.
		\add_filter( 'pll_copy_post_metas', [ self::class, 'keep_copies_off_translations' ] );
	}

	/**
	 * Leave the earlier versions out of what Polylang copies or keeps in step between languages.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $keys Meta keys Polylang means to copy.
	 * @return mixed The keys without Plume's.
	 */
	public static function keep_copies_off_translations( mixed $keys ): mixed {
		return \is_array( $keys ) ? array_values( array_diff( $keys, [ BeforeCopies::META_KEY ] ) ) : $keys;
	}
}
