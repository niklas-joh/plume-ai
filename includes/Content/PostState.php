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
	private ?bool $can_update_posts = null;

	/**
	 * Whether an AI that makes pictures is set up, once asked.
	 *
	 * @var bool|null
	 */
	private ?bool $has_image_provider = null;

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
	 * `links` (no link at all, another published post to link to, and chat can add one).
	 *
	 * `rewritable` is false for a body that holds more than text. Chat reads a post as
	 * plain text, so a rewrite could lose its links, pictures, embeds or shortcodes.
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
			if ( ! $this->has_meta( $post->ID, SeoPlugins::read_keys( 'meta_title' ) ) || ! $this->has_meta( $post->ID, SeoPlugins::read_keys( 'og_description' ) ) ) {
				$needs[] = 'seo';
			}
			if ( $this->lacks_image( $post ) ) {
				$needs[] = 'image';
			}
			$rewritable = $this->chat_updates()
				&& ! $this->holds_more_than_text( (string) $post->post_content )
				&& null === LayoutGuard::refusal( $post );
			// Pages are placed by menus, so only posts are asked to link to each other.
			if ( $rewritable && 'post' === $post->post_type && $this->has_other_post( $post ) ) {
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
		$this->has_image_provider ??= ( new ProviderFactory( new ProviderSettings() ) )->image_set_up();
		return $this->has_image_provider;
	}

	/**
	 * Whether the site lets chat propose changes to a post.
	 *
	 * @return bool
	 */
	private function chat_updates(): bool {
		$this->can_update_posts ??= ( new ToolRegistry() )->is_available( 'plan_update' );
		return $this->can_update_posts;
	}

	/**
	 * Whether the body holds anything that reading it as plain text would drop.
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	private function holds_more_than_text( string $content ): bool {
		if ( preg_match( '/<(?:a|img|iframe|video|audio|table|figure)\b|<!-- wp:(?:embed|gallery|file|image)\b/i', $content ) ) {
			return true;
		}
		// A web address on a line of its own is shown as an embed.
		if ( preg_match( '~(?:^|<p\b[^>]*>)\s*https?://[^\s<"]+\s*(?:</p>|<br\s*/?>|$)~mi', $content ) ) {
			return true;
		}
		return str_contains( $content, '[' ) && 1 === preg_match( '/' . \get_shortcode_regex() . '/', $content );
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
