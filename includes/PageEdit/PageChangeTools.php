<?php
/**
 * Reading a page as numbered parts, and proposing changes to them.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;
use Plume\Tools\ToolRegistry;

/**
 * The two page abilities (see ToolAbilities). Chat's own request for a change answers with a
 * tool of the same name as PROPOSE, checked by the same code.
 *
 * An Elementor page and a WordPress one take different changes. Which it is gets decided
 * here, by what the page is built with, and never by a model. Nothing here saves a page or
 * publishes a change.
 *
 * @since NEXT_VERSION
 */
final class PageChangeTools {

	/**
	 * Name of the tool that reads a page.
	 *
	 * @since NEXT_VERSION
	 */
	public const READ = 'get_page_parts';

	/**
	 * Name of the tool that takes changes, which chat's own request answers with too.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROPOSE = 'propose_page_changes';

	/**
	 * A page or post as numbered parts, with the version they were read at and, for a page,
	 * the shape its changes take.
	 *
	 * @since NEXT_VERSION
	 * @param array{post_id?: int} $args Arguments of the call.
	 * @return array<string, mixed>
	 */
	public static function read( array $args ): array {
		$post_id = (int) ( $args['post_id'] ?? 0 );

		return self::answer(
			$post_id,
			self::uses_elementor( $post_id ) ? ElementorChange::read( $post_id ) : self::page_requests()->read_saved( $post_id )
		);
	}

	/**
	 * Check a list of changes and hold it for the person to look at.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $args `post_id`, the `version` read_saved() gave, and the changes.
	 * @return array<string, mixed>
	 */
	public static function propose( array $args ): array {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		$version = (string) ( $args['version'] ?? '' );

		return self::answer(
			$post_id,
			PageChangeRequest::alone(
				static fn(): array|\WP_Error => self::uses_elementor( $post_id )
					? ElementorChange::propose_list( $post_id, $version, $args )
					: self::page_requests()->propose_list( $post_id, $version, $args )
			)
		);
	}

	/**
	 * Whether the post is a page made with Elementor.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	private static function uses_elementor( int $post_id ): bool {
		$post = \get_post( $post_id );

		return null !== $post && ElementorPage::uses( $post );
	}

	/**
	 * The rules of a change to a WordPress page or post.
	 *
	 * @return PageChangeRequest
	 */
	private static function page_requests(): PageChangeRequest {
		return new PageChangeRequest( new PageEditor( new ToolRegistry() ), new ProviderFactory( new ProviderSettings() ), TierManager::get_user_tier() );
	}

	/**
	 * A result as a tool gives it.
	 *
	 * @param int             $post_id Post.
	 * @param array|\WP_Error $result  What was read or held, or why not.
	 * @return array<string, mixed>
	 */
	private static function answer( int $post_id, array|\WP_Error $result ): array {
		return \is_wp_error( $result ) ? [ 'error' => $result->get_error_message() ] : [ 'post_id' => $post_id ] + $result;
	}
}
