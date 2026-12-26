<?php
/**
 * What a post still lacks, for the next steps Chat offers.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tools\ToolRegistry;

/**
 * Reads one post's state from the site alone: no model call, no credits, no request
 * to another service, and the same answer whichever AI writes.
 *
 * One instance serves a whole request, so the site-wide questions are asked once
 * and a post named by several replies is read once.
 *
 * @since NEXT_VERSION
 */
class PostState {

	/**
	 * States already worked out, keyed by post ID.
	 *
	 * @var array<int, array{post_status:string,needs:string[],rewritable:bool}>
	 */
	private array $known = [];

	/**
	 * Whether chat may change posts here, once asked.
	 *
	 * @var bool|null
	 */
	private ?bool $chat_updates = null;

	/**
	 * Whether an AI that makes pictures is set up, once asked.
	 *
	 * @var bool|null
	 */
	private ?bool $pictures = null;

	/**
	 * Read posts as one user.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person the next steps are for.
	 */
	public function __construct( private int $user_id ) {}

	/**
	 * A post's status, what it lacks and whether chat can rewrite it.
	 *
	 * The caller has already checked that the user may edit the post.
	 *
	 * `needs` holds, in the order they are offered: `seo` (no SEO title or meta
	 * description), `image` (no featured image, and one can be made here) and
	 * `links` (no link to another page of this site, and chat can add one).
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post The post.
	 * @return array{post_status:string,needs:string[],rewritable:bool}
	 */
	public function of( \WP_Post $post ): array {
		return $this->known[ $post->ID ] ??= $this->read( $post );
	}

	/**
	 * Work out one post's state.
	 *
	 * @param \WP_Post $post The post.
	 * @return array{post_status:string,needs:string[],rewritable:bool}
	 */
	private function read( \WP_Post $post ): array {
		$needs      = [];
		$rewritable = false;

		// The SEO and Images screens list posts and pages only.
		if ( in_array( $post->post_type, ContentGaps::POST_TYPES, true ) ) {
			if ( ! $this->has_meta( $post->ID, ContentGaps::TITLE_KEYS ) || ! $this->has_meta( $post->ID, ContentGaps::DESC_KEYS ) ) {
				$needs[] = 'seo';
			}
			if ( $this->lacks_image( $post ) ) {
				$needs[] = 'image';
			}
			$rewritable = $this->chat_updates() && null === LayoutGuard::refusal( $post );
			// Pages are placed by menus, so only posts are asked to link to each other.
			if ( $rewritable && 'post' === $post->post_type && ! $this->links_to_site( (string) $post->post_content ) && $this->has_other_post( $post ) ) {
				$needs[] = 'links';
			}
		}

		return [
			'post_status' => (string) $post->post_status,
			'needs'       => $needs,
			'rewritable'  => $rewritable,
		];
	}

	/**
	 * Whether any of the meta keys holds a value.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $keys    Meta keys, one per SEO plugin.
	 * @return bool
	 */
	private function has_meta( int $post_id, array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( ! in_array( (string) \get_post_meta( $post_id, $key, true ), [ '', '0' ], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the post has no featured image although one could be made here.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	private function lacks_image( \WP_Post $post ): bool {
		if ( ! \current_theme_supports( 'post-thumbnails', $post->post_type ) || ! \post_type_supports( $post->post_type, 'thumbnail' ) ) {
			return false;
		}
		if ( \has_post_thumbnail( $post ) || ! \user_can( $this->user_id, 'upload_files' ) ) {
			return false;
		}
		// Reads settings only, so no AI service is asked.
		$this->pictures ??= ( new ProviderFactory( new ProviderSettings() ) )->image_set_up();
		return $this->pictures;
	}

	/**
	 * Whether the site lets chat propose changes to a post.
	 *
	 * @return bool
	 */
	private function chat_updates(): bool {
		$this->chat_updates ??= ( new ToolRegistry() )->is_available( 'plan_update' );
		return $this->chat_updates;
	}

	/**
	 * Whether the body links to another page of this site. Files in uploads and
	 * anchors within the page do not count.
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	private function links_to_site( string $content ): bool {
		if ( ! preg_match_all( '/<a\s[^>]*href=(["\'])(.*?)\1/i', $content, $found ) ) {
			return false;
		}
		$site = (string) \wp_parse_url( \home_url(), PHP_URL_HOST );
		foreach ( $found[2] as $href ) {
			$href  = trim( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
			$parts = \wp_parse_url( $href );
			if ( ! is_array( $parts ) || str_contains( $parts['path'] ?? '', '/uploads/' ) ) {
				continue;
			}
			if ( isset( $parts['scheme'] ) && ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
				continue;
			}
			$ours = isset( $parts['host'] )
				? 0 === strcasecmp( $parts['host'], $site )
				// "/about" and "?p=2", but not "#section".
				: str_starts_with( $href, '/' ) || str_starts_with( $href, '?' );
			if ( $ours ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether there is another published post to link to.
	 *
	 * @param \WP_Post $post The post being looked at.
	 * @return bool
	 */
	private function has_other_post( \WP_Post $post ): bool {
		$published = (int) ( \wp_count_posts( 'post' )->publish ?? 0 );
		return $published > ( 'publish' === $post->post_status ? 1 : 0 );
	}
}
