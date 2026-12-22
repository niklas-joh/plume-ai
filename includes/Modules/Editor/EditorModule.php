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
		$asset_file = PLUME_DIR . 'assets/editor/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		wp_enqueue_script(
			'plume-editor',
			PLUME_URL . 'assets/editor/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-plugins', 'wp-editor', 'wp-i18n', 'wp-api-fetch', 'wp-data', 'wp-block-editor' ] ),
			$asset['version'],
			true
		);

		wp_set_script_translations( 'plume-editor', 'plume', PLUME_DIR . 'languages' );

		/**
		 * Filters whether Ask Plume appears in the block toolbar.
		 *
		 * @since 2.4.0
		 *
		 * @param bool $enabled Whether the toolbar button is shown. Default true.
		 */
		$inline_rewrite = (bool) apply_filters( 'plume_inline_rewrite', true );

		wp_localize_script(
			'plume-editor',
			'plumeData',
			[
				'nonce'         => \wp_create_nonce( 'wp_rest' ),
				'restUrl'       => \esc_url_raw( \rest_url( 'plume/v1' ) ),
				'currentPostId' => isset( $GLOBALS['post'] ) ? (int) $GLOBALS['post']->ID : ( isset( $_GET['post'] ) ? \absint( $_GET['post'] ) : 0 ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only post ID for editor sidebar; no form processing.
				'isPaid'        => TierManager::is_paid(),
				// Which statuses the plan review in the sidebar may offer.
				'publishCaps'   => ChatPage::publish_caps(),
				'siteTitle'     => \get_bloginfo( 'name' ),
				// For the out-of-credits notice in the sidebar chat.
				'websiteUrl'    => PLUME_WEBSITE_URL,
				'settingsUrl'   => AdminMenu::settings_url(),
				'creditStatus'  => CreditStatus::for_user(),
				'inlineRewrite' => $inline_rewrite,
			]
		);

		wp_enqueue_style(
			'plume-editor',
			PLUME_URL . 'assets/editor/index.css',
			[ 'wp-components' ],
			$asset['version']
		);
	}
}
