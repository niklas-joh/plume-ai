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

use Plume\Modules\Chat\AnsweringProvider;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;
use Plume\Tools\ToolRegistry;

/**
 * Turns changing a page by asking on, and off again.
 *
 * Off brings back the chat beside the page. Earlier versions of pages already changed stay.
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
	 * Whether the current user is offered the change box on this page.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return bool
	 */
	public static function offers( int $post_id ): bool {
		if ( $post_id <= 0 || ! self::is_on() || ! ( new PageEditor( new ToolRegistry() ) )->can_change( $post_id ) || ! \has_blocks( $post_id ) ) {
			return false;
		}

		return self::can_ask();
	}

	/**
	 * Whether the AI service in use can be asked for a change.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function can_ask(): bool {
		$factory = new ProviderFactory( new ProviderSettings() );
		// Claude through WordPress takes tools, and asking whether it is ready can wait on the
		// provider, which opening a page must not do. The request itself asks.
		if ( $factory->uses_connected_provider() ) {
			return true;
		}
		$choice = AnsweringProvider::choose( $factory, TierManager::get_user_tier(), '', '' );

		// A service that is not set up yet gets the box all the same, and the request says what is missing.
		return \is_wp_error( $choice ) || $choice[0]->supports_tools();
	}

	/**
	 * What the block editor needs to offer the change box, or null where it should not.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page open in the editor, or 0.
	 * @return array{postId: int, chatUrl: string}|null
	 */
	public static function editor_data( int $post_id ): ?array {
		if ( ! self::offers( $post_id ) ) {
			return null;
		}

		return [
			'postId'  => $post_id,
			'chatUrl' => \admin_url( 'admin.php?page=plume' ),
		];
	}

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'plume_register_rest_routes', [ PageChangeRestController::class, 'register_routes' ] );
		\add_action( 'plume_register_rest_routes', [ ElementorRestController::class, 'register_routes' ] );
		ElementorCopy::register_hooks();
	}
}
