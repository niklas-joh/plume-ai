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
use Plume\DB\ConversationStore;
use Plume\PageEdit\PageEditing;
use Plume\PageMake\PageLinks;
use Plume\PageMake\PageMaker;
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
				'ownKeyEnding'  => OwnKeyEnding::for_credit_actions(),
				'inlineRewrite' => $inline_rewrite,
				'pageCheck'     => self::page_check(),
				// Set on a page that may be changed by asking.
				'pageEdit'      => PageEditing::editor_data( isset( $GLOBALS['post'] ) ? (int) $GLOBALS['post']->ID : 0 ),
			]
		);

		ScreenAssets::enqueue_style( 'editor', [ 'wp-components' ] );
	}

	/**
	 * What to check on a page chat made, when it is opened from its card.
	 *
	 * @since NEXT_VERSION
	 * @return array{details: array, leftOut: array, links: array, chatUrl: string, binUrl: string}|null
	 *         Null for every other editor screen.
	 */
	private static function page_check(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only chooses what to show about a post the person may edit.
		$post_id = isset( $_GET['plume_page'], $_GET['post'] ) ? \absint( $_GET['post'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 0 === $post_id || ! \current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		$check = \get_post_meta( $post_id, PageMaker::META, true );
		$post  = \get_post( $post_id );
		if ( ! is_array( $check ) || null === $post ) {
			return null;
		}

		$chat         = \admin_url( 'admin.php?page=plume' );
		$conversation = (int) ( $check['conversation'] ?? 0 );
		$owner        = $conversation > 0 ? ( new ConversationStore() )->get_conversation( $conversation ) : null;
		if ( $owner && \get_current_user_id() === (int) $owner['user_id'] ) {
			$chat = \add_query_arg( 'chat', $conversation, $chat );
		}

		return [
			'details' => array_values( (array) ( $check['to_check'] ?? [] ) ),
			'leftOut' => array_values( (array) ( $check['left_out'] ?? [] ) ),
			'links'   => PageLinks::in( (string) $post->post_content ),
			'chatUrl' => $chat,
			// Core escapes this for HTML; the script sets it as a plain address.
			'binUrl'  => \html_entity_decode( (string) \get_delete_post_link( $post_id ), ENT_QUOTES ),
		];
	}
}
