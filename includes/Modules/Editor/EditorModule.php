<?php
/**
 * Editor module bootstrap — enqueues the Block Editor plugin sidebar assets.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Editor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Admin\AdminMenu;
use Plume\Admin\ChatPage;
use Plume\Admin\ScreenAssets;
use Plume\Core\OwnKeyEnding;
use Plume\PageEdit\PageEditing;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierManager;

/**
 * Enqueues block-editor assets for the Plume sidebar panel.
 */
class EditorModule {

	/**
	 * Register WordPress hooks for this module.
	 */
	public static function register(): void {
		add_action( 'enqueue_block_editor_assets', [ self::class, 'enqueue_assets' ] );
	}

	/**
	 * Enqueue the editor script and stylesheet.
	 */
	public static function enqueue_assets(): void {
		ScreenAssets::enqueue_script( 'editor', [ 'wp-plugins', 'wp-editor', 'wp-data', 'wp-block-editor' ] );

		/**
		 * Filters whether Ask Plume appears in the block toolbar.
		 *
		 * @since 2.4.0
		 *
		 * @param bool $enabled Whether the toolbar button is shown. Default true.
		 */
		$inline_rewrite = (bool) apply_filters( 'plume_inline_rewrite', true );

		$post_id = isset( $GLOBALS['post'] ) ? (int) $GLOBALS['post']->ID : ( isset( $_GET['post'] ) ? \absint( $_GET['post'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only post ID for editor sidebar; no form processing.

		wp_localize_script(
			'plume-editor',
			'plumeData',
			[
				'nonce'         => \wp_create_nonce( 'wp_rest' ),
				'restUrl'       => \esc_url_raw( \rest_url( 'plume/v1' ) ),
				'currentPostId' => $post_id,
				// Changes made from chat to a designed page: the link to them, and the stale tab check.
				'pageChanges'   => PageEditing::editor_data( $post_id ),
				'isPaid'        => TierManager::is_paid(),
				// Which statuses the plan review in the sidebar may offer.
				'publishCaps'   => ChatPage::publish_caps(),
				'siteTitle'     => \get_bloginfo( 'name' ),
				// For the out-of-credits notice in the sidebar chat.
				'websiteUrl'    => PLUME_WEBSITE_URL,
				'settingsUrl'   => AdminMenu::settings_url(),
				'creditStatus'  => CreditStatus::for_user(),
				'ownKeyEnding'  => OwnKeyEnding::for_credit_actions(),
				'inlineRewrite' => $inline_rewrite,
			]
		);

		ScreenAssets::enqueue_style( 'editor', [ 'wp-components' ] );
	}
}
