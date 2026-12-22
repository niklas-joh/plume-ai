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
use Plume\Content\PostBlocks;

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
 * @since 2.5.0
 */
final class PostSaver {

	/**
	 * Build the saver.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Also takes the splitter that finds the parts of a post.
	 * @param ContentNormaliser $normaliser Converts the model's Markdown to block markup.
	 * @param PostBlocks        $blocks     Splits post content into its top-level parts.
	 */
	public function __construct(
		private ContentNormaliser $normaliser = new ContentNormaliser(),
		private PostBlocks $blocks = new PostBlocks(),
	) {}

	/**
	 * Turn model text into the sanitised content that is stored.
	 *
	 * The text is normalised to blocks first and wp_kses_post() runs last, so it stays the
	 * security boundary, as ContentNormaliser's contract says.
	 *
	 * @since 2.5.0
	 * @param string $model_output Markdown, HTML or block markup written by the model.
	 * @return string Sanitised content, ready for post_content.
	 */
	public function content( string $model_output ): string {
		return \wp_kses_post( $this->normaliser->normalise( $model_output ) );
	}

	/**
	 * The content to store for a new body of an existing post.
	 *
	 * A part that is already in the post is written from the post's own bytes, never from
	 * the new text, and is not normalised or filtered: filtering would strip iframes and
	 * styles from blocks the edit never touched. Every other part is treated as content().
	 *
	 * @since NEXT_VERSION
	 * @param string $new_content The new body: Markdown, HTML or block markup.
	 * @param string $current     The content stored for this post now.
	 * @return string Content ready for post_content, not yet slashed.
	 */
	public function content_for_update( string $new_content, string $current ): string {
		if ( $new_content === $current ) {
			return $current;
		}

		$stored_blocks = [];
		$stored_loose  = [];
		foreach ( $this->blocks->segments( $current ) as $segment ) {
			if ( null !== $segment['name'] ) {
				$stored_blocks[ $this->block_key( $segment['html'] ) ] = $segment['html'];
			} elseif ( '' !== trim( $segment['html'] ) ) {
				$stored_loose[ trim( $segment['html'] ) ] = $segment['html'];
			}
		}

		$parts   = [];
		$classic = [];
		foreach ( $this->blocks->segments( $new_content ) as $segment ) {
			$html = $segment['html'];
			if ( '' === trim( $html ) ) {
				continue;
			}

			if ( null !== $segment['name'] ) {
				$parts[] = $stored_blocks[ $this->block_key( $html ) ] ?? \wp_kses_post( $html );
				continue;
			}

			$kept = $this->stored_run( trim( $html ), $stored_loose );
			if ( null === $kept ) {
				$parts[] = $this->content( $html );
				continue;
			}
			foreach ( $kept as $bytes ) {
				$classic[] = count( $parts );
				$parts[]   = $bytes;
			}
		}

		// Core stops running wpautop() once content holds a block, so a classic post that
		// gains its first one would lose its paragraphs on the site.
		if ( $classic && ! \has_blocks( $current ) && \has_blocks( implode( '', $parts ) ) ) {
			foreach ( $classic as $index ) {
				$parts[ $index ] = \wpautop( $parts[ $index ] );
			}
		}

		return 1 === count( $parts ) ? $parts[0] : implode( "\n\n", array_map( 'trim', $parts ) );
	}

	/**
	 * What makes two blocks the same: the way core would write them.
	 *
	 * @since NEXT_VERSION
	 * @param string $html One block.
	 * @return string
	 */
	private function block_key( string $html ): string {
		return \serialize_blocks( \parse_blocks( $html ) );
	}

	/**
	 * The stored loose parts a run of loose text is made of, whitespace aside.
	 *
	 * Two parts meet when the block between them is removed or moved.
	 *
	 * @since NEXT_VERSION
	 * @param string                $text   Trimmed loose text from the new body.
	 * @param array<string, string> $stored Stored loose parts, keyed by their trimmed text.
	 * @return string[]|null The stored bytes in the order they appear, or null when any of the text is new.
	 */
	private function stored_run( string $text, array $stored ): ?array {
		$run = [];
		while ( '' !== $text ) {
			$match = '';
			foreach ( array_keys( $stored ) as $candidate ) {
				$candidate = (string) $candidate;
				$length    = strlen( $candidate );
				if ( $length > strlen( $match ) && str_starts_with( $text, $candidate )
					&& ( strlen( $text ) === $length || ctype_space( $text[ $length ] ) ) ) {
					$match = $candidate;
				}
			}
			if ( '' === $match ) {
				return null;
			}
			$run[] = $stored[ $match ];
			$text  = ltrim( substr( $text, strlen( $match ) ) );
		}
		return $run;
	}

	/**
	 * Save one post from values the caller has already decided.
	 *
	 * Does not sanitise the title and does not check the write-tools setting, capabilities
	 * or allowed post types: the caller owns all of that. When the status is `future` the
	 * caller must pass both dates, because core publishes a scheduled post with no date at once.
	 *
	 * @since 2.5.0
	 * @param string                $title      Post title, already sanitised.
	 * @param string                $content    Content from content().
	 * @param string                $status     Post status, already allowed.
	 * @param string                $post_type  Post type, already allowed.
	 * @param int                   $author     User who becomes the author.
	 * @param array<string, string> $post_dates `post_date` and `post_date_gmt`; used only when $status is `future`.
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
