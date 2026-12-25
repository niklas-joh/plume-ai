<?php
/**
 * The bodies of the two page tools.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\SectionKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Neither tool saves a page. Both run as the person chatting, after the tool gate.
 *
 * @since NEXT_VERSION
 */
final class PageTools {

	private const PICTURE_RESULTS = 10;

	private const CHECKS = 12;

	private const LABEL_MAX = 60;

	private const DETAIL_MAX = 200;

	/**
	 * Check a page the model wrote, and keep it for the card.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $args    Tool arguments.
	 * @param int                  $user_id The person chatting.
	 * @return array<string, mixed> `status` page_ready with `id`, `title` and `sections`, or `error`.
	 */
	public function plan( array $args, int $user_id ): array {
		$refusal = PageCreation::refusal( $user_id );
		if ( null !== $refusal ) {
			return [ 'error' => PageCreation::message( $refusal ) ];
		}

		$title = is_string( $args['title'] ?? null ) ? trim( $args['title'] ) : '';
		if ( ! PageMaker::title_is_usable( $title ) ) {
			return [
				/* translators: %d: the most characters a page title may have. */
				'error' => \sprintf( \__( 'The title needs to be one line of plain words, at most %d characters.', 'plume' ), PageMaker::TITLE_MAX ),
			];
		}

		// Built once now, so that a list that cannot be built is refused while the model can still fix it.
		$sections = $args['sections'] ?? null;
		$content  = ( new SectionKit() )->page( [ 'sections' => $sections ], ThemePages::for_page()['shows_title'] );
		if ( \is_wp_error( $content ) ) {
			return [ 'error' => $content->get_error_message() ];
		}

		$id = PageList::add( $user_id, $title, (array) $sections, self::checks( $args['to_check'] ?? [], $content ) );

		return [
			'status'   => 'page_ready',
			'id'       => $id,
			'title'    => $title,
			'sections' => count( (array) $sections ),
		];
	}

	/**
	 * Pictures in the media library that may go on a page.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $args Tool arguments: `words`.
	 * @return array<string, mixed>
	 */
	public function pictures( array $args ): array {
		$words = trim( \sanitize_text_field( (string) ( $args['words'] ?? '' ) ) );
		$query = [
			'post_type'      => 'attachment',
			'post_mime_type' => 'image',
			'post_status'    => 'inherit',
			'posts_per_page' => self::PICTURE_RESULTS,
			'no_found_rows'  => true,
		];
		if ( '' !== $words ) {
			$query['s'] = $words;
		}

		// The media screen searches file names too.
		\add_filter( 'wp_allow_query_attachment_by_filename', '__return_true' );
		$found = ( new \WP_Query( $query ) )->posts;
		\remove_filter( 'wp_allow_query_attachment_by_filename', '__return_true' );

		$pictures = [];
		foreach ( $found as $picture ) {
			if ( ! \current_user_can( 'read_post', $picture->ID ) ) {
				continue;
			}
			$pictures[] = [
				'id'          => $picture->ID,
				'title'       => self::plain( $picture->post_title ),
				'description' => self::plain( (string) \get_post_meta( $picture->ID, '_wp_attachment_image_alt', true ) ),
				'file'        => \wp_basename( (string) \get_attached_file( $picture->ID ) ),
			];
		}

		return [ 'pictures' => $pictures ];
	}

	/**
	 * The details the person still has to fill in, keeping only those really on the page.
	 *
	 * Anything still in square brackets is listed too, whether or not the model said so, because a
	 * reader must never meet "[opening hours]" on a published page.
	 *
	 * @since NEXT_VERSION
	 * @param mixed  $sent    What the model sent: a list of label and text.
	 * @param string $content The page's markup.
	 * @return array<int, array{label: string, text: string}>
	 */
	private static function checks( mixed $sent, string $content ): array {
		$words = self::words( $content );
		$kept  = [];
		foreach ( is_array( $sent ) ? $sent : [] as $entry ) {
			$label = \sanitize_text_field( is_string( $entry['label'] ?? null ) ? $entry['label'] : '' );
			$text  = self::words( is_string( $entry['text'] ?? null ) ? $entry['text'] : '' );
			if ( '' === $label || '' === $text || mb_strlen( $text ) > self::DETAIL_MAX || false === mb_stripos( $words, $text ) ) {
				continue;
			}
			$kept[ mb_strtolower( $text ) ] = [
				'label' => mb_substr( $label, 0, self::LABEL_MAX ),
				'text'  => $text,
			];
		}

		// A contact form's shortcode has an equals sign; a gap to fill in does not.
		\preg_match_all( '/\[([^\[\]=]{2,60})\]/u', $words, $gaps, PREG_SET_ORDER );
		foreach ( $gaps as [ $text, $inside ] ) {
			foreach ( \array_keys( $kept ) as $listed ) {
				if ( \str_contains( (string) $listed, mb_strtolower( $text ) ) ) {
					continue 2;
				}
			}
			$label = \sanitize_text_field( $inside );
			$label = mb_strtoupper( mb_substr( $label, 0, 1 ) ) . mb_substr( $label, 1, self::LABEL_MAX - 1 );
			// The model may list the same gap without its brackets: keep its label, once.
			$bare = mb_strtolower( $inside );
			if ( isset( $kept[ $bare ] ) ) {
				$label = $kept[ $bare ]['label'];
				unset( $kept[ $bare ] );
			}
			$kept[ mb_strtolower( $text ) ] = [
				'label' => $label,
				'text'  => $text,
			];
		}

		return \array_slice( \array_values( $kept ), 0, self::CHECKS );
	}

	/**
	 * Markup as a reader sees it, on one line.
	 *
	 * @since NEXT_VERSION
	 * @param string $markup Markup or plain text.
	 * @return string
	 */
	private static function words( string $markup ): string {
		// A space before every tag, so that words in neighbouring elements do not run together.
		$text = html_entity_decode( \wp_strip_all_tags( str_replace( '<', ' <', $markup ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * A library name as plain text.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Stored text.
	 * @return string
	 */
	private static function plain( string $text ): string {
		return html_entity_decode( \wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
