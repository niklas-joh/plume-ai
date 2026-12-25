<?php
/**
 * The switch for changing a page by asking, and what it hooks into.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns changing a page by asking on, and off again.
 *
 * Off brings back the chat in the sidebar. Earlier versions of pages already changed stay.
 *
 * @since NEXT_VERSION
 */
final class PageEditing {

	/**
	 * Whether a page may be changed by asking.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_on(): bool {
		/**
		 * Filters whether a page may be changed by asking.
		 *
		 * On by default. Return false to leave the block editor and chat as they were before.
		 *
		 * @since NEXT_VERSION
		 * @param bool $on Whether page editing is on. Default true.
		 */
		return (bool) \apply_filters( 'plume_page_editing_enabled', true );
	}

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'plume_register_rest_routes', [ PageChangeRestController::class, 'register_routes' ] );
	}
}
