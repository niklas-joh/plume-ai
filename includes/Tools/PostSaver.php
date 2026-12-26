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
 * PostWriter uses it to turn model text into a stored post, so that mapping is kept apart
 * from the rules about who may write.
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
	 * @param ContentNormaliser $normaliser Converts the model's Markdown to block markup.
	 */
	public function __construct(
		private ContentNormaliser $normaliser = new ContentNormaliser(),
	) {}

	/**
	 * The text of a draft that is waiting to be saved, exactly as it was written.
	 *
	 * A draft is Markdown, so it must not be filtered as HTML here: that reads "<" and ">"
	 * as tags and loses words before the text is converted. Nothing is stored from it
	 * without passing through content(), which runs wp_kses_post() on the converted HTML.
	 * Also the REST sanitiser for the draft text a review card sends back.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $value Draft text from the model or from a request.
	 * @return string|\WP_Error The text unchanged, or an error for anything that is not UTF-8 text.
	 */
	public static function validate_draft_text( mixed $value ): string|\WP_Error {
		if ( ! is_string( $value ) || ! preg_match( '//u', $value ) ) {
			return new \WP_Error( 'plume_invalid_content', \__( 'The content is not readable text.', 'plume' ), [ 'status' => 400 ] );
		}

		return $value;
	}

	/**
	 * Turn model text into the sanitised content that is stored.
	 *
	 * The text is normalised to blocks first and wp_kses_post() runs last, so it stays the
	 * security boundary, as ContentNormaliser's contract says.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Drops a custom HTML block that the sanitiser left empty.
	 * @param string $model_output Markdown, HTML or block markup written by the model.
	 * @return string Sanitised content, ready for post_content.
	 */
	public function content( string $model_output ): string {
		$content = \wp_kses_post( $this->normaliser->normalise( $model_output ) );

		// A form, say, is removed whole, which would leave an empty block in the post.
		return (string) preg_replace( '/<!-- wp:html -->\s*<!-- \/wp:html -->\n*/', '', $content );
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

		// wp_insert_post() unslashes its input, which would eat backslashes in the title and body.
		return \wp_insert_post( \wp_slash( $post_data ), true );
	}
}
