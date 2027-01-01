<?php
/**
 * The steps of a Chat turn: one per tool call, shown live and kept on the reply.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Extension\Content;
use Plume\PageMake\SitePage;

/**
 * Builds, stores and labels the tool calls of a turn.
 *
 * A step is stored as `{tool, ok, subject}` in the reply's meta column, beside the
 * post actions. The label is never stored: it is built when the reply is sent or read,
 * so a reload shows it in the reader's language. The subject is the short text that
 * makes a label specific (a post title, the search words) as it was at the time.
 *
 * @since 2.6.0
 */
final class ChatSteps {

	/**
	 * Key of the steps inside the meta JSON object.
	 *
	 * @since 2.6.0
	 */
	public const META_KEY = 'steps';

	/**
	 * Most steps kept on one reply.
	 *
	 * A turn makes at most a handful of provider calls, so this only guards the column.
	 *
	 * @since 2.6.0
	 */
	public const MAX_STEPS = 20;

	/**
	 * Longest subject kept, in characters.
	 *
	 * @since 2.6.0
	 */
	public const SUBJECT_MAX = 80;

	/**
	 * Describe one tool call that has run.
	 *
	 * The subject comes only from words the model wrote (a search, a new title) or from
	 * a title the tool itself returned, after its own permission check. A call that
	 * failed never names a post, and nothing is looked up here.
	 *
	 * @since 2.6.0
	 * @param string               $tool   Tool name.
	 * @param array<string, mixed> $input  Arguments the model sent.
	 * @param array<string, mixed> $result What the tool returned.
	 * @return array{tool: string, ok: bool, subject: string}
	 */
	public static function entry( string $tool, array $input, array $result ): array {
		// A change sent on to the page editor is not a failure, and nothing was revised.
		if ( 'open_page' === ( $result['status'] ?? '' ) ) {
			return [
				'tool'    => 'open_page',
				'ok'      => true,
				'subject' => self::clean_subject( (string) ( $result['title'] ?? '' ) ),
			];
		}
		// The first call for a page only fetches the rules for writing it.
		if ( 'page_rules' === ( $result['status'] ?? '' ) ) {
			return [
				'tool'    => 'page_rules',
				'ok'      => true,
				'subject' => '',
			];
		}
		if ( Content::CARD === ( $result['status'] ?? '' ) ) {
			return [
				'tool'    => ChatCard::META_KEY,
				'ok'      => true,
				'subject' => '',
			];
		}
		$ok      = ! isset( $result['error'] );
		$subject = '';
		// A page written from a website is named after the website, not its title.
		if ( 'plan_page' === $tool && is_string( $input['from_address'] ?? null ) && '' !== trim( $input['from_address'] ) ) {
			return [
				'tool'    => 'read_site',
				'ok'      => $ok,
				'subject' => self::clean_subject( SitePage::host_of( $input['from_address'] ) ),
			];
		}

		switch ( $tool ) {
			case 'page_change':
				$subject = is_string( $result['title'] ?? null ) ? $result['title'] : '';
				break;
			case 'get_post_content':
				$subject = $ok && is_string( $result['title'] ?? null ) ? $result['title'] : '';
				break;
			case 'search_posts':
				$subject = is_string( $input['query'] ?? null ) ? $input['query'] : '';
				break;
			case 'plan_post':
			case 'plan_page':
				$subject = is_string( $input['title'] ?? null ) ? $input['title'] : '';
				break;
			case 'plan_update':
			case 'submit_post_content':
				// Both take the same arguments; a revision names the post only when it retitles it.
				$subject = is_string( $input['new_title'] ?? null ) ? $input['new_title'] : '';
				break;
			case 'generate_seo_meta':
				// The SEO proposal carries the title of the post it is for.
				$subject = $ok && is_string( $result['post_title'] ?? null ) ? $result['post_title'] : '';
				break;
		}

		return [
			'tool'    => $tool,
			'ok'      => $ok,
			'subject' => self::clean_subject( $subject ),
		];
	}

	/**
	 * The translatable line shown for a step.
	 *
	 * No trailing ellipsis: a spinner beside a running step already says it is working.
	 *
	 * @since 2.6.0
	 * @param string $tool    Tool name.
	 * @param string $subject What the step is about; empty for the general wording.
	 * @return string
	 */
	public static function label( string $tool, string $subject = '' ): string {
		$has = '' !== $subject;
		switch ( $tool ) {
			case 'get_recent_posts':
				return __( 'Looking through your recent posts', 'plume' );
			case 'get_post_content':
				/* translators: %s: title of the post being read. */
				return $has ? sprintf( __( 'Reading “%s”', 'plume' ), $subject ) : __( 'Reading your post', 'plume' );
			case 'search_posts':
				/* translators: %s: the words searched for. */
				return $has ? sprintf( __( 'Searching your posts for “%s”', 'plume' ), $subject ) : __( 'Searching your posts', 'plume' );
			case 'get_pages':
				return __( 'Looking through your pages', 'plume' );
			case 'get_site_info':
				return __( 'Checking your site settings', 'plume' );
			case 'read_site':
				/* translators: %s: a website's host, such as example.com. */
				return $has ? sprintf( __( 'Reading %s', 'plume' ), $subject ) : __( 'Reading a website', 'plume' );
			case 'plan_post':
				/* translators: %s: title of the new post. */
				return $has ? sprintf( __( 'Drafting “%s”', 'plume' ), $subject ) : __( 'Drafting a new post', 'plume' );
			case 'plan_update':
			case 'submit_post_content':
				/* translators: %s: title of the post being revised. */
				return $has ? sprintf( __( 'Revising “%s”', 'plume' ), $subject ) : __( 'Revising your post', 'plume' );
			case 'generate_seo_meta':
				/* translators: %s: title of the post the SEO details are for. */
				return $has ? sprintf( __( 'Writing SEO details for “%s”', 'plume' ), $subject ) : __( 'Writing SEO details', 'plume' );
			case 'open_page':
				/* translators: %s: name of a page. */
				return $has ? sprintf( __( 'Finding the “%s” page', 'plume' ), $subject ) : __( 'Finding your page', 'plume' );
			case 'page_change':
				/* translators: %s: name of a page. */
				return $has ? sprintf( __( 'Working out the change to “%s”', 'plume' ), $subject ) : __( 'Working out the change', 'plume' );
			case ChatCard::META_KEY:
				return __( 'Looking through your site', 'plume' );
			case 'find_pictures':
				return __( 'Looking through your pictures', 'plume' );
			case 'page_rules':
				return __( 'Getting ready to write the page', 'plume' );
			case 'plan_page':
				/* translators: %s: name of the new page. */
				return $has ? sprintf( __( 'Writing the “%s” page', 'plume' ), $subject ) : __( 'Writing a new page', 'plume' );
			default:
				return __( 'Working on your request', 'plume' );
		}
	}

	/**
	 * Meta to store for the steps; merge it with the post actions' meta.
	 *
	 * The one place MAX_STEPS applies, so the reply's live list and its reloaded list match.
	 *
	 * @since 2.6.0
	 * @param array<int, array{tool: string, ok: bool, subject: string}> $steps Steps in call order.
	 * @return array<string, array<int, array{tool: string, ok: bool, subject: string}>> Empty when there are none.
	 */
	public static function to_meta( array $steps ): array {
		$steps = array_slice( self::valid( $steps ), 0, self::MAX_STEPS );
		return [] === $steps ? [] : [ self::META_KEY => $steps ];
	}

	/**
	 * Steps stored in a message row's meta column.
	 *
	 * @since 2.6.0
	 * @param mixed $meta Raw column value (JSON string or null).
	 * @return array<int, array{tool: string, ok: bool, subject: string}>
	 */
	public static function from_meta( mixed $meta ): array {
		if ( ! is_string( $meta ) || '' === $meta ) {
			return [];
		}
		$decoded = json_decode( $meta, true );
		if ( ! is_array( $decoded ) || ! is_array( $decoded[ self::META_KEY ] ?? null ) ) {
			return [];
		}
		return array_slice( self::valid( $decoded[ self::META_KEY ] ), 0, self::MAX_STEPS );
	}

	/**
	 * Add the label to each step, for the response.
	 *
	 * @since 2.6.0
	 * @param array<int, array{tool: string, ok: bool, subject: string}> $steps Stored steps.
	 * @return array<int, array{tool: string, label: string, ok: bool}>
	 */
	public static function hydrate( array $steps ): array {
		return array_map(
			static fn( array $step ): array => [
				'tool'  => $step['tool'],
				'label' => self::label( $step['tool'], $step['subject'] ),
				'ok'    => $step['ok'],
			],
			self::valid( $steps )
		);
	}

	/**
	 * Keep only well formed steps, normalised.
	 *
	 * @param array<mixed> $steps Candidate steps (stored JSON is not trusted).
	 * @return array<int, array{tool: string, ok: bool, subject: string}>
	 */
	private static function valid( array $steps ): array {
		$out = [];
		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) || ! is_string( $step['tool'] ?? null ) || '' === $step['tool'] ) {
				continue;
			}
			$out[] = [
				// Tool names are lower case words and underscores (see ToolAbilities).
				'tool'    => (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $step['tool'] ) ),
				'ok'      => (bool) ( $step['ok'] ?? false ),
				'subject' => self::clean_subject( is_string( $step['subject'] ?? null ) ? $step['subject'] : '' ),
			];
		}
		return $out;
	}

	/**
	 * One line of plain text, cut to SUBJECT_MAX characters.
	 *
	 * @param string $subject Raw subject.
	 * @return string
	 */
	private static function clean_subject( string $subject ): string {
		$subject = \sanitize_text_field( html_entity_decode( $subject, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( mb_strlen( $subject ) > self::SUBJECT_MAX ) {
			$subject = rtrim( mb_substr( $subject, 0, self::SUBJECT_MAX - 1 ) ) . '…';
		}
		return $subject;
	}
}
