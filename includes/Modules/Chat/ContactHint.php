<?php
/**
 * The line in chat about finding an old phone number, email address or postcode elsewhere.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Chat;

use Plume\Admin\ProLine;
use Plume\Content\LayoutGuard;
use Plume\Core\RestApi;
use Plume\Extension\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shown after a change to one post or page that swapped a contact detail. It searches nothing and
 * names no place: Plume Pro does that.
 *
 * @since NEXT_VERSION
 */
final class ContactHint {

	/**
	 * User meta saying that this person has closed the line.
	 */
	private const CLOSED = 'plume_chat_contact_hint';

	/**
	 * Most pages looked at for a page builder, and how many are read at a time.
	 */
	private const PAGES = 500;
	private const BATCH = 50;

	/**
	 * The answer for one state of the site's posts, so that a chat is not read page by page for
	 * each of its replies.
	 *
	 * @var array<string, bool>
	 */
	private static array $built = [];

	/**
	 * Register the route that closes the line.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function register_routes(): void {
		RestApi::register(
			'/chat/contact-hint',
			RestApi::require_cap( 'manage_options' ),
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => static fn(): \WP_REST_Response => ProLine::close( self::CLOSED ),
			]
		);
	}

	/**
	 * Where the line leads. Not shown while changes are switched off, or while a published page is
	 * made with a page builder, as Plume Pro can only list such a page for the person to change.
	 *
	 * @since NEXT_VERSION
	 * @return string '' when the line is not shown.
	 */
	public static function url(): string {
		$url = ProLine::url( self::CLOSED );

		return '' === $url || null !== Content::refusal() || self::has_builder_page() ? '' : $url;
	}

	/**
	 * Whether a published page carries a page builder's mark.
	 *
	 * @return bool
	 */
	private static function has_builder_page(): bool {
		$state = \get_current_blog_id() . ':' . \wp_cache_get_last_changed( 'posts' );

		if ( ! isset( self::$built[ $state ] ) ) {
			// A cross-request cache keyed on the same posts-last-changed state, so it
			// self-invalidates whenever any post changes without an explicit flush.
			$key    = 'plume_has_builder_page_' . md5( $state );
			$cached = \get_transient( $key );
			if ( false !== $cached ) {
				self::$built[ $state ] = (bool) $cached;
			} else {
				$found                 = self::find_builder_page();
				self::$built[ $state ] = $found;
				\set_transient( $key, (int) $found, \DAY_IN_SECONDS );
			}
		}

		return self::$built[ $state ];
	}

	/**
	 * Read the pages a few at a time, stopping at the first made with a page builder.
	 *
	 * @return bool
	 */
	private static function find_builder_page(): bool {
		for ( $read = 0; $read < self::PAGES; $read += self::BATCH ) {
			$pages = \get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'publish',
					'orderby'     => 'modified',
					'numberposts' => self::BATCH,
					'offset'      => $read,
				]
			);
			foreach ( $pages as $page ) {
				if ( null !== LayoutGuard::page_builder( $page ) ) {
					return true;
				}
			}
			if ( \count( $pages ) < self::BATCH ) {
				break;
			}
		}

		return false;
	}
}
