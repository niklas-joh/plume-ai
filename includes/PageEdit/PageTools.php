<?php
/**
 * What the three page tools do when chat calls them.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The model's side of page editing: read the parts, find a picture, propose a change.
 *
 * Every call works on the page the person picked, which the chat turn carries. No tool
 * takes a page ID, so text the model has read cannot point it at another page. Nothing
 * here saves to the page.
 *
 * @since NEXT_VERSION
 */
final class PageTools {

	/**
	 * Most pictures one search answers with.
	 *
	 * @since NEXT_VERSION
	 */
	private const PICTURE_RESULTS = 10;

	/**
	 * Most characters one page may hand the model. It is sent again with every later
	 * call of the turn, so a very large page would cost the person dearly.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_READ_CHARS = 30000;

	/**
	 * JSON encoding flags: keep non-ASCII text and slashes readable.
	 *
	 * @since NEXT_VERSION
	 */
	private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	/**
	 * Inject the engine.
	 *
	 * @since NEXT_VERSION
	 * @param PageEditor $editor Reads and proposes.
	 */
	public function __construct( private PageEditor $editor ) {}

	/**
	 * The picked page as numbered parts.
	 *
	 * @since NEXT_VERSION
	 * @param int $page_id Page the person picked, or 0.
	 * @return array<string, mixed> The parts, or `error`.
	 */
	public function read( int $page_id ): array {
		$refusal = $this->refusal( $page_id );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$read = $this->editor->read( $page_id );
		if ( \is_wp_error( $read ) ) {
			return [ 'error' => $read->get_error_message() ];
		}
		// The model picks a picture by its ID and cannot use an address.
		foreach ( $read['parts'] as &$part ) {
			unset( $part['picture']['url'] );
		}
		unset( $part );
		if ( mb_strlen( (string) \wp_json_encode( $read, self::JSON_FLAGS ) ) > self::MAX_READ_CHARS ) {
			return [ 'error' => \__( 'This page is too long to change from chat. Please edit it in the WordPress editor.', 'plume' ) ];
		}

		return $read;
	}

	/**
	 * Work out a change to the picked page and keep it for the person.
	 *
	 * @since NEXT_VERSION
	 * @param array $args    Tool arguments: version and changes.
	 * @param int   $page_id Page the person picked, or 0.
	 * @return array<string, mixed> The waiting change, or `error`.
	 */
	public function propose( array $args, int $page_id ): array {
		$refusal = $this->refusal( $page_id );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$changes  = array_values( (array) ( $args['changes'] ?? [] ) );
		$proposal = $this->editor->propose( $page_id, $changes, (string) ( $args['version'] ?? '' ) );
		if ( \is_wp_error( $proposal ) ) {
			return [ 'error' => $proposal->get_error_message() ];
		}

		return $this->editor->card( $proposal['id'], $proposal['post_id'], \count( $proposal['changes'] ) );
	}

	/**
	 * Pictures in the media library that match some words, newest first when there are none.
	 *
	 * @since NEXT_VERSION
	 * @param array $args    Tool arguments: words.
	 * @param int   $page_id Page the person picked, or 0.
	 * @return array<string, mixed> `pictures`, or `error`.
	 */
	public function pictures( array $args, int $page_id ): array {
		$refusal = $this->refusal( $page_id );
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( ! \current_user_can( 'upload_files' ) ) {
			return [ 'error' => \__( 'You are not allowed to use the media library.', 'plume' ) ];
		}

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
	 * Why the page tools do not work for this call.
	 *
	 * @since NEXT_VERSION
	 * @param int $page_id Page the person picked, or 0.
	 * @return array{error: string}|null Null when they do.
	 */
	private function refusal( int $page_id ): ?array {
		if ( 0 === $page_id ) {
			return [ 'error' => 'No page is picked. Ask the person to attach the page to their message with the + button, or to ask in the sidebar while the page is open.' ];
		}
		if ( $this->editor->covers( $page_id ) ) {
			return null;
		}
		$barrier = $this->editor->barrier( $page_id );

		return [
			'error' => null === $barrier
				? 'This page has no designed layout, so change it with plan_update.'
				: $barrier->get_error_message(),
		];
	}

	/**
	 * Stored text as the plain words it shows.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Stored text.
	 * @return string
	 */
	private static function plain( string $text ): string {
		return \html_entity_decode( \wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
