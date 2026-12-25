<?php
/**
 * The screen where a page change is seen, approved and undone.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Admin\ScreenAssets;

/**
 * A screen reached from a link in chat or in the editor, not from the menu.
 *
 * @since NEXT_VERSION
 */
final class PageViewScreen {

	/**
	 * Admin page slug.
	 *
	 * @since NEXT_VERSION
	 */
	public const SLUG = 'plume-page-view';

	/**
	 * Address of the screen for a page, and for one waiting change of it.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id     Page.
	 * @param string $proposal_id Waiting change, or empty for the earlier versions only.
	 * @return string
	 */
	public static function url( int $post_id, string $proposal_id = '' ): string {
		$args = [
			'page' => self::SLUG,
			'post' => $post_id,
		];
		if ( '' !== $proposal_id ) {
			$args['change'] = $proposal_id;
		}

		return \add_query_arg( $args, \admin_url( 'admin.php' ) );
	}

	/**
	 * Load the screen's own code, on this screen only.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function load(): void {
		\add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
	}

	/**
	 * The script and styles. The block libraries are what judge whether a page opens cleanly.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function enqueue(): void {
		ScreenAssets::enqueue_script( 'pages', [ 'wp-blocks', 'wp-block-library', 'wp-components' ] );
		ScreenAssets::enqueue_style( 'pages', [ 'wp-components' ] );
	}

	/**
	 * Output the mount point.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render(): void {
		echo '<div id="plume-page-view"></div>';
	}
}
