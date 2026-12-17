<?php
/**
 * Saves a drafted post from values the caller has already decided.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\ContentNormaliser;

/**
 * One mapping onto wp_insert_post() for every surface that writes a drafted post.
 *
 * Chat (PostWriter) and the Generator (GeneratorModule) both turn model text into a
 * stored post. This class holds the part they share, so the two cannot drift apart.
 *
 * It deliberately holds no gate: it never reads the write-tools setting, checks a
 * capability, or looks at the allowed post types. Each caller decides who may write
 * what, and passes resolved values in.
 *
 * @since NEXT_VERSION
 */
final class PostSaver {

	/**
	 * Build the saver.
	 *
	 * @since NEXT_VERSION
	 * @param ContentNormaliser $normaliser Converts the model's Markdown to block markup.
	 */
	public function __construct(
		private ContentNormaliser $normaliser = new ContentNormaliser(),
	) {}

	/**
	 * Turn model text into the sanitised content that is stored.
	 *
	 * The text is normalised to blocks first and wp_kses_post() runs last, so it stays the
	 * security boundary, as ContentNormaliser's contract says.
	 *
	 * @since NEXT_VERSION
	 * @param string $markdown Markdown, HTML or block markup written by the model.
	 * @return string Sanitised content, ready for post_content.
	 */
	public function content( string $markdown ): string {
		return \wp_kses_post( $this->normaliser->normalise( $markdown ) );
	}

	/**
	 * Save one post from values the caller has already decided.
	 *
	 * Does not sanitise the title and does not check the write-tools setting, capabilities
	 * or allowed post types: the caller owns all of that. When the status is `future` the
	 * caller must pass both dates, because core publishes a scheduled post with no date at once.
	 *
	 * @since NEXT_VERSION
	 * @param string                                            $title      Post title, already sanitised.
	 * @param string                                            $content    Content from content().
	 * @param string                                            $status     Post status, already allowed.
	 * @param string                                            $post_type  Post type, already allowed.
	 * @param int                                               $author     User who becomes the author.
	 * @param array<string, string>                             $post_dates `post_date` and `post_date_gmt`; used only when $status is `future`.
	 * @return int|\WP_Error The new post ID, or exactly what wp_insert_post() returned on failure.
	 */
	public function insert( string $title, string $content, string $status, string $post_type, int $author, array $post_dates = [] ): int|\WP_Error {
		$post_data = [
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => $status,
			'post_type'    => $post_type,
			'post_author'  => $author,
		];

		if ( 'future' === $status ) {
			$post_data['post_date']     = $post_dates['post_date'] ?? '';
			$post_data['post_date_gmt'] = $post_dates['post_date_gmt'] ?? '';
		}

		return \wp_insert_post( $post_data, true );
	}
}
