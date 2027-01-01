<?php
/**
 * The bodies of the two page tools.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\DesignSettings;
use Plume\PageKit\SectionKit;
use Plume\PageKit\SectionList;
use Plume\PageKit\ThemeColours;
use Plume\Tools\ToolCall;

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

	/**
	 * How many details to fill in a page lists.
	 *
	 * @since NEXT_VERSION
	 */
	public const CHECKS = 12;

	private const LABEL_MAX = 60;

	private const DETAIL_MAX = 200;

	/**
	 * What the model does with a page that rests on another website, which nothing here can read.
	 *
	 * @since NEXT_VERSION
	 */
	public const WORDS_FIRST = 'Plume cannot read other websites. When the page should take its words or facts from one and those words are not in the chat, do not write it: ask the person to paste them here. A link to put on the page, an address only mentioned in passing, or an address on this site changes nothing.';

	/**
	 * WORDS_FIRST, or where Plume can read a website, what to do with its address.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function words_first(): string {
		return SitePage::is_on()
			? 'When the page should take its words or facts from another website and those words are not in the chat, never write them yourself. If the user\'s latest message holds that page\'s address, call plan_page once with it in from_address and no sections: Plume reads that one page and writes the sections. Otherwise ask for the address or for the words to be pasted here. A link to put on the page, an address only mentioned in passing, or an address on this site changes nothing.'
			: self::WORDS_FIRST;
	}

	/**
	 * JSON Schema for one `to_check` item — `{label, text}` — shared across the page-change and
	 * new-version tools and `plan_page` so the shape cannot drift between them.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>
	 */
	public static function check_item_schema(): array {
		return [
			'type'                 => 'object',
			'properties'           => [
				'label' => [
					'type'        => 'string',
					'description' => 'What is missing, in a few words.',
				],
				'text'  => [
					'type'        => 'string',
					'description' => 'The placeholder words exactly as written on the page.',
				],
			],
			'required'             => [ 'label', 'text' ],
			'additionalProperties' => false,
		];
	}

	/**
	 * How to write the page, given to the model once it is making one.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person chatting.
	 * @return string
	 */
	private static function rules( int $user_id ): string {
		$rules = [
			'Nothing is written yet. Call plan_page again with title, analysis, sections and to_check, following these rules.',
			SectionList::guide(),
			// After the guide, so that its placeholder words are not taken to cover a site nobody pasted.
			self::words_first(),
			SectionList::field_shapes(),
			'If the user wants a contact form and no "Contact forms" line lists one, say in analysis that Contact Form 7 or WPForms can add one.',
			ThemePages::title_rule(),
			PageDesigner::offered( $user_id ) ? DesignFeels::suggestion_rule() : '',
		];
		// Without this the tones read as light or dark the other way round from what the person sees.
		if ( ThemeColours::dark() ) {
			$rules[] = 'This theme is dark: its pages, and the plain and soft tones, have a dark background. If the user wants a light page or no dark background, send background "light"; without it, never say the page is light. The header and footer keep the theme\'s colours either way.';
		}

		return implode( "\n\n", array_filter( $rules ) );
	}

	/**
	 * Check a page the model wrote, and keep it for the card.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $args    Tool arguments.
	 * @param int                  $user_id The person chatting.
	 * @return array<string, mixed> `status` page_ready with `id`, `title` and `sections`; `status`
	 *                              page_rules with `rules` for a call without sections; or `error`.
	 */
	public function plan( array $args, int $user_id ): array {
		$refusal = PageCreation::refusal( $user_id );
		if ( null !== $refusal ) {
			return [ 'error' => PageCreation::message( $refusal ) ];
		}

		$title   = is_string( $args['title'] ?? null ) ? trim( $args['title'] ) : '';
		$from    = (int) ( $args['from_page'] ?? 0 );
		$address = is_string( $args['from_address'] ?? null ) ? trim( $args['from_address'] ) : '';
		$version = null;
		$site    = null;
		if ( $from <= 0 && '' === $address && empty( $args['sections'] ) ) {
			return [
				'status' => 'page_rules',
				'rules'  => self::rules( $user_id ),
			];
		}
		// A new version is named after its page when the model gives no usable name.
		if ( $from <= 0 && '' === $address && ! PageMaker::title_is_usable( $title ) ) {
			return [
				/* translators: %d: the most characters a page title may have. */
				'error' => \sprintf( \__( 'The title needs to be one line of plain words, at most %d characters.', 'plume' ), PageMaker::TITLE_MAX ),
			];
		}

		$sections = $args['sections'] ?? null;
		$to_check = $args['to_check'] ?? [];
		if ( ( $from > 0 ? 1 : 0 ) + ( '' === $address ? 0 : 1 ) + ( empty( $sections ) ? 0 : 1 ) > 1 ) {
			return [ 'error' => \__( 'Send only one of from_page, from_address or sections.', 'plume' ) ];
		}
		// Only in the person's own chat: a page written from elsewhere is asked for in their words.
		$own_chat = null !== ToolCall::current_context() && \get_current_user_id() === $user_id;
		if ( '' !== $address ) {
			if ( ! $own_chat ) {
				return [ 'error' => \__( 'A page from a website can only be written from the chat.', 'plume' ) ];
			}
			$site = SitePage::write( $address, ToolCall::request() );
			if ( isset( $site['error'] ) ) {
				return [
					'error'        => $site['error'],
					'credits_used' => $site['credits'],
				];
			}
			$sections = $site['sections'];
			$to_check = $site['to_check'];
			// The chat's title was chosen before anything was read, so it holds nothing of the website's.
			$title = PageMaker::title_is_usable( $title ) ? $title : \__( 'New page', 'plume' );
		}
		if ( $from > 0 ) {
			if ( ! $own_chat ) {
				return [ 'error' => \__( 'A new version of a page can only be written from the chat.', 'plume' ) ];
			}
			$version = NewVersion::write( $from, ToolCall::request() );
			if ( isset( $version['error'] ) ) {
				return [
					'error'        => $version['error'],
					'credits_used' => $version['credits'],
				];
			}
			$sections = $version['sections'];
			$to_check = $version['to_check'];
			if ( ! PageMaker::title_is_usable( $title ) ) {
				$title = mb_substr( $version['from'], 0, PageMaker::TITLE_MAX );
				$title = PageMaker::title_is_usable( $title ) ? $title : \__( 'New page', 'plume' );
			}
		}

		$sections = SectionList::without_layouts( $sections );
		// Built once now, so that a list that cannot be built is refused while the model can still fix it.
		$content = ( new SectionKit() )->page( [ 'sections' => $sections ], ThemePages::for_page()['shows_title'] );
		if ( \is_wp_error( $content ) ) {
			// The reason can quote the page, and a website's words never reach the chat's model.
			return null === $site
				? [ 'error' => $content->get_error_message() ]
				: [
					'error'        => \__( 'The page could not be written. Nothing was made.', 'plume' ),
					'credits_used' => $site['credits'],
				];
		}

		// Where another request wrote the page, only that one read what the business is.
		$written   = $site ?? $version;
		$suggested = DesignFeels::suggested( null === $written ? $args['suggested_feel'] ?? '' : $written['suggested_feel'] );

		// A new version of a light page stays light.
		$light = DesignSettings::light( $args ) || ( $from > 0 && PageSource::light( $from ) );
		$id    = PageList::add( $user_id, $title, (array) $sections, self::checks( $to_check, $content ), $light, $site['host'] ?? $version['from_site'] ?? '', $suggested );

		$result = [
			'status'   => 'page_ready',
			'id'       => $id,
			'title'    => $title,
			'sections' => count( (array) $sections ),
		];
		if ( null !== $site ) {
			$result['from_site']    = $site['host'];
			$result['credits_used'] = $site['credits'];
			if ( $site['cut'] ) {
				$result['note'] = 'first_part_read';
			}
		}
		if ( null !== $version ) {
			$result['from']         = $version['from'];
			$result['credits_used'] = $version['credits'];
			if ( $version['synced'] ) {
				$result['note'] = 'synced_left_out';
			}
			if ( $version['shortcodes'] ) {
				$result['shortcodes_left_out'] = true;
			}
		}

		return $result;
	}

	/**
	 * Pictures in the media library that may go on a page.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $args Tool arguments: `words`.
	 * @return array<string, mixed>
	 */
	public function pictures( array $args ): array {
		$pictures = [];
		foreach ( self::library( trim( \sanitize_text_field( (string) ( $args['words'] ?? '' ) ) ), self::PICTURE_RESULTS ) as $picture ) {
			$pictures[] = self::picture_data( $picture ) + [ 'file' => \wp_basename( (string) \get_attached_file( $picture->ID ) ) ];
		}

		return [ 'pictures' => $pictures ];
	}

	/**
	 * Library pictures the current person may read, newest first.
	 *
	 * @since NEXT_VERSION
	 * @param string $words Words to search for, or '' for any picture.
	 * @param int    $limit Most pictures looked at.
	 * @return \WP_Post[]
	 */
	public static function library( string $words, int $limit ): array {
		$query = [
			'post_type'      => 'attachment',
			'post_mime_type' => 'image',
			'post_status'    => 'inherit',
			'posts_per_page' => $limit,
			'no_found_rows'  => true,
		];
		if ( '' !== $words ) {
			$query['s'] = $words;
		}

		// The media screen searches file names too.
		\add_filter( 'wp_allow_query_attachment_by_filename', '__return_true' );
		$found = ( new \WP_Query( $query ) )->posts;
		\remove_filter( 'wp_allow_query_attachment_by_filename', '__return_true' );

		return array_values( array_filter( $found, static fn( \WP_Post $picture ): bool => \current_user_can( 'read_post', $picture->ID ) ) );
	}

	/**
	 * A picture as a model is told of it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $picture Attachment.
	 * @return array{id: int, title: string, description: string}
	 */
	public static function picture_data( \WP_Post $picture ): array {
		return [
			'id'          => $picture->ID,
			'title'       => self::plain( $picture->post_title ),
			'description' => self::plain( (string) \get_post_meta( $picture->ID, '_wp_attachment_image_alt', true ) ),
		];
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
	 * @param string $as_is   The markup of the page being written again. Words in brackets that stand on it
	 *                        are its own and no detail to fill in, unless they are Plume's placeholders.
	 * @return array<int, array{label: string, text: string}>
	 */
	public static function checks( mixed $sent, string $content, string $as_is = '' ): array {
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

		if ( '' !== $as_is ) {
			$stands = mb_strtolower( self::words( $as_is ) );
			$ours   = array_map( 'mb_strtolower', WrittenWords::placeholders() );
			$kept   = array_filter(
				$kept,
				static fn( string $key ): bool => \in_array( $key, $ours, true ) || 1 !== preg_match( '/^\[.*\]$/su', $key ) || ! \str_contains( $stands, $key ),
				ARRAY_FILTER_USE_KEY
			);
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
