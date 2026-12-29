<?php
/**
 * Editor module bootstrap: enqueues what Plume adds to the editor.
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
use Plume\Core\Access;
use Plume\Core\Connection;
use Plume\Core\OwnKeyEnding;
use Plume\DB\ConversationStore;
use Plume\PageEdit\PageChangeRequest;
use Plume\PageEdit\PageEditing;
use Plume\PageEdit\PageEditor;
use Plume\PageMake\PageLinks;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageRedesign;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierManager;
use Plume\Tools\ToolRegistry;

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
		if ( ! Access::allows() ) {
			return;
		}

		ScreenAssets::enqueue_script( 'editor', [ 'wp-plugins', 'wp-editor', 'wp-data', 'wp-block-editor' ] );

		/**
		 * Filters whether Ask Plume appears in the block toolbar.
		 *
		 * @since 2.4.0
		 *
		 * @param bool $enabled Whether the toolbar button is shown. Default true.
		 */
		$inline_rewrite = (bool) apply_filters( 'plume_inline_rewrite', true );
		// Set on a page that may be changed by asking.
		$page_edit = PageEditing::editor_data( isset( $GLOBALS['post'] ) ? (int) $GLOBALS['post']->ID : 0 );
		$screen    = \get_current_screen();
		// The chat beside the post, on both editors. A page with the change box keeps that instead.
		$chat_column = null === $page_edit && null !== $screen && \in_array( $screen->base, [ 'post', 'site-editor' ], true );
		$post_id     = isset( $GLOBALS['post'] ) ? (int) $GLOBALS['post']->ID : 0;

		wp_localize_script(
			'plume-editor',
			'plumeData',
			[
				'nonce'         => \wp_create_nonce( 'wp_rest' ),
				'restUrl'       => \esc_url_raw( \rest_url( 'plume/v1' ) ),
				'currentPostId' => isset( $GLOBALS['post'] ) ? (int) $GLOBALS['post']->ID : ( isset( $_GET['post'] ) ? \absint( $_GET['post'] ) : 0 ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only post ID for the editor; no form processing.
				'isPaid'        => TierManager::is_paid(),
				// Which statuses the plan review in the editor may offer.
				'publishCaps'   => ChatPage::publish_caps(),
				'wordCountType' => \wp_get_word_count_type(),
				'siteTitle'     => \get_bloginfo( 'name' ),
				// For the out-of-credits notice in the editor chat.
				'websiteUrl'    => PLUME_WEBSITE_URL,
				'settingsUrl'   => AdminMenu::settings_url(),
				'creditStatus'  => CreditStatus::for_user(),
				'ownKeyEnding'  => OwnKeyEnding::for_credit_actions(),
				'inlineRewrite' => $inline_rewrite,
				'chatColumn'    => $chat_column,
				// Whether a change asked for there is made in the post, so a picked part can limit it.
				'changesPost'   => $chat_column && $post_id > 0 && self::changes_post( $post_id ),
				// Plume's own chat screen, where the column cannot be shown.
				'chatUrl'       => \admin_url( 'admin.php?page=plume' ),
				// Set up already, so a phone may show the message box straight away.
				'chatReady'     => ! Connection::needs_choice(),
				'pageCheck'     => self::page_check( $page_edit['postId'] ?? 0 ),
				'pageEdit'      => $page_edit,
				// Offered without an AI service: changing a page's design calls none.
				'pageDesign'    => PageRedesign::editor_data( isset( $GLOBALS['post'] ) ? (int) $GLOBALS['post']->ID : 0 ),
			]
		);

		ScreenAssets::enqueue_style( 'editor', [ 'wp-components' ] );
	}

	/**
	 * Whether a change asked for beside this post is made in the post itself.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post open in the editor.
	 * @return bool
	 */
	private static function changes_post( int $post_id ): bool {
		$post = \get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		$cache_key = 'plume_chgp_' . $post_id . '_' . (int) strtotime( $post->post_modified_gmt );
		$cached    = \get_transient( $cache_key );
		if ( false !== $cached ) {
			return '1' === $cached;
		}
		$requests = new PageChangeRequest( new PageEditor( new ToolRegistry() ), new ProviderFactory( new ProviderSettings() ), TierManager::get_user_tier() );

		// With a part picked, so that a long post counts.
		$result = $requests->takes( $post_id, true );
		\set_transient( $cache_key, $result ? '1' : '0', HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * What to check on a page before publishing it: the details to fill in and, on a page
	 * chat made that is opened from its card, its links, what was left out and the way back.
	 *
	 * @since NEXT_VERSION
	 * @param int $changeable The page open in the editor when it may be changed by asking, else 0.
	 * @return array{opened: bool, details: array, leftOut?: array, links?: array, chatUrl?: string, binUrl?: string}|null
	 *         Null for every other editor screen.
	 */
	private static function page_check( int $changeable ): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only chooses what to show about a post the person may edit.
		$card = isset( $_GET['plume_page'], $_GET['post'] ) ? \absint( $_GET['post'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$post_id = $card > 0 ? $card : $changeable;
		if ( 0 === $post_id || ! \current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		$check = \get_post_meta( $post_id, PageMaker::META, true );
		$check = \is_array( $check ) ? $check : null;
		$post  = \get_post( $post_id );
		if ( null === $post || ( null === $check && $changeable !== $post_id ) ) {
			return null;
		}
		$details = array_values( (array) ( $check['to_check'] ?? [] ) );
		if ( 0 === $card || null === $check ) {
			return [
				'opened'  => false,
				'details' => $details,
			];
		}

		$chat         = \admin_url( 'admin.php?page=plume' );
		$conversation = (int) ( $check['conversation'] ?? 0 );
		$owner        = $conversation > 0 ? ( new ConversationStore() )->get_conversation( $conversation ) : null;
		if ( $owner && \get_current_user_id() === (int) $owner['user_id'] ) {
			$chat = \add_query_arg( 'chat', $conversation, $chat );
		}

		return [
			'opened'  => true,
			'details' => $details,
			'leftOut' => array_values( (array) ( $check['left_out'] ?? [] ) ),
			'links'   => PageLinks::in( (string) $post->post_content ),
			'chatUrl' => $chat,
			// Core escapes this for HTML; the script sets it as a plain address.
			'binUrl'  => \html_entity_decode( (string) \get_delete_post_link( $post_id ), ENT_QUOTES ),
		];
	}
}
