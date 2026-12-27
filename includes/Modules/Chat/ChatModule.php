<?php
/**
 * Chat module bootstrap — registers assets and REST routes for the chat feature.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\PageMake\DesignRestController;
use Plume\PageMake\PagesRestController;
use Plume\Rest\StreamingRestController;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolExecutor;

/**
 * Bootstraps the Chat module by registering its REST routes on rest_api_init.
 */
class ChatModule {

	/**
	 * Register the rest_api_init hook that wires up the chat REST controllers.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Also registers the streaming routes (Stop and the streaming verdict).
	 * @since 2.7.0 The conversation and lookup routes have controllers of their own.
	 * @return void
	 */
	public static function register(): void {
		add_action(
			'rest_api_init',
			function () {
				$tool_registry = new ToolRegistry();
				$tool_executor = new ToolExecutor( $tool_registry );
				$post_writer   = new PostWriter( $tool_registry );
				( new ConversationsRestController() )->register_routes();
				( new ChatRestController( $tool_registry, $tool_executor ) )->register_routes();
				( new ChatLookupsRestController() )->register_routes();
				( new PlansRestController( $post_writer ) )->register_routes();
				( new StreamingRestController() )->register_routes();
				( new PagesRestController() )->register_routes();
				( new DesignRestController() )->register_routes();
				( new ContactHint() )->register_routes();
			}
		);
	}
}
