<?php
/**
 * Draws a new post draft, not saved yet, through the site's own front end.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\Access;
use Plume\PageMake\FrontFrame;
use Plume\Tools\PlanApplier;
use Plume\Tools\PostWriter;
use Plume\Tools\ScheduleDate;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Lets the person see a waiting draft as their visitors would, with the theme's header, fonts and
 * date line. The post exists for that one request only and Plume writes nothing.
 *
 * Only the person whose plan it is can see it, and only while it is plain writing.
 *
 * Internal to Plume.
 *
 * @since NEXT_VERSION
 */
final class DraftPage {

	/**
	 * Query argument that names the plan. The nonce's action is this and the plan.
	 *
	 * @since NEXT_VERSION
	 */
	public const QUERY = 'plume_draft';

	/**
	 * Name of the meta tag that tells the framed draft from anything else its frame might load.
	 */
	private const MARKER = 'plume-draft';

	/**
	 * No scripts, forms or plugins, and only a Plume screen on this site may frame it.
	 */
	private const POLICY = "sandbox allow-same-origin; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";

	/**
	 * Register the front end handler.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'parse_request', [ self::class, 'serve' ] );
	}

	/**
	 * Whether drafts are shown in the theme on this site.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Filters whether a new post draft is shown in the site's own theme.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Default true.
		 */
		return (bool) \apply_filters( 'plume_draft_view_enabled', true );
	}

	/**
	 * What a review of a new post shows beside its text.
	 *
	 * @since NEXT_VERSION
	 * @param string $plan_id  The waiting plan.
	 * @param array  $plan     The stored plan of a new post.
	 * @param string $proposed Its body as it would be saved.
	 * @return array{draft_url: string, parts: string[], links: array<int, array{text: string, url: string}>, pictures: array<int, array{url: string, alt: string}>}
	 *               `draft_url` is '' when the draft cannot be shown in the theme. `parts` are the top
	 *               level blocks in order, so part n is the element marked `data-plume-part="n"`.
	 */
	public static function view( string $plan_id, array $plan, string $proposed ): array {
		return [
			'draft_url' => self::url( $plan_id, $plan, $proposed ),
			'parts'     => array_map( 'serialize_block', self::blocks( $proposed ) ),
		] + self::named( $proposed );
	}

	/**
	 * Turn this request into the draft, for the person whose draft it is. Any other request is
	 * left alone, so it gets the site's ordinary page.
	 *
	 * @since NEXT_VERSION
	 * @param \WP $wp The request.
	 * @return void
	 */
	public static function serve( \WP $wp ): void {
		if ( \is_admin() || ! isset( $_GET[ self::QUERY ] ) || ! \is_user_logged_in() ) {
			return;
		}
		$plan_id = \sanitize_key( \wp_unslash( $_GET[ self::QUERY ] ) );
		$nonce   = isset( $_GET['_wpnonce'] ) ? \sanitize_key( \wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! \wp_verify_nonce( $nonce, self::action( $plan_id ) ) ) {
			return;
		}

		// Looked up under this person's own ID, so another person's plan is simply not there.
		$plan  = \get_transient( ToolExecutor::plan_transient_key( \get_current_user_id(), $plan_id ) );
		$draft = is_array( $plan ) ? self::drawable( $plan ) : null;
		if ( null === $draft ) {
			return;
		}

		\remove_filter( 'the_content', [ $GLOBALS['wp_embed'], 'autoembed' ], 8 );
		// Run last, so that another plugin has sent its own headers and cannot replace these.
		\add_filter( 'template_include', [ self::class, 'send_headers' ], PHP_INT_MAX );

		FrontFrame::serve( $wp, self::stand_in( $draft['title'], $draft['content'], (string) ( $plan['suggested_date'] ?? '' ) ), self::MARKER );
	}

	/**
	 * Add the draft's own headers, beside any the site sends. Without them no template is used.
	 *
	 * @since NEXT_VERSION
	 * @param string $template Template about to be used.
	 * @return string The template, or '' for an empty answer when it is too late for headers.
	 */
	public static function send_headers( string $template ): string {
		if ( headers_sent() ) {
			return '';
		}
		header( 'Content-Security-Policy: ' . self::POLICY, false );
		header( 'Referrer-Policy: no-referrer', false );

		return $template;
	}

	/**
	 * The address of the draft in the theme.
	 *
	 * @param string $plan_id  The waiting plan.
	 * @param array  $plan     The stored plan.
	 * @param string $proposed Its body as it would be saved.
	 * @return string '' when it cannot be shown that way.
	 */
	private static function url( string $plan_id, array $plan, string $proposed ): string {
		if ( ! FrontFrame::same_origin() || null === self::drawable( $plan, $proposed ) ) {
			return '';
		}

		return \add_query_arg(
			[
				self::QUERY => $plan_id,
				'_wpnonce'  => \wp_create_nonce( self::action( $plan_id ) ),
			],
			\home_url( '/' )
		);
	}

	/**
	 * The nonce action for one plan's address.
	 *
	 * @param string $plan_id Plan.
	 * @return string
	 */
	private static function action( string $plan_id ): string {
		return self::QUERY . '_' . $plan_id;
	}

	/**
	 * The title and body to draw, if the current user's plan may be drawn at all.
	 *
	 * @param array       $plan     The stored plan.
	 * @param string|null $proposed Its body as it would be saved, when the caller already has it.
	 * @return array{title: string, content: string}|null
	 */
	private static function drawable( array $plan, ?string $proposed = null ): ?array {
		if ( ! self::enabled()
			|| 'create' !== ( $plan['plan_type'] ?? '' )
			|| 'post' !== ( $plan['post_type'] ?? 'post' )
			// This is not a REST route, so the site's "Who can use Plume" setting is asked here.
			|| ! Access::allows()
			|| null !== PlansRestController::create_refusal( $plan, (string) ( $plan['post_status'] ?? 'draft' ) )
		) {
			return null;
		}

		// The same body the review shows and saving would store.
		$content = $proposed ?? (string) ( ( new PlanApplier( new PostWriter( new ToolRegistry() ) ) )->preview( $plan, \get_current_user_id() )['proposed'] ?? '' );
		// Cleaned as saving cleans it, because themes print a title as it is.
		$title = \sanitize_text_field( (string) ( $plan['title'] ?? '' ) );

		// A theme's browser reads "&#8238;" in a title as the character it names.
		$read = \WP_HTML_Decoder::decode_text_node( $title );
		if ( '' === $title || '' === $content || ! PlainWriting::is_visible_text( $read ) || ! PlainWriting::accepts( $content ) ) {
			return null;
		}

		return [
			'title'   => $title,
			'content' => $content,
		];
	}

	/**
	 * The draft as a post that lasts for this request.
	 *
	 * @param string $title     Cleaned title.
	 * @param string $content   Plain writing.
	 * @param string $suggested Day it was asked for, or ''.
	 * @return \WP_Post
	 */
	private static function stand_in( string $title, string $content, string $suggested ): \WP_Post {
		$id = FrontFrame::new_id();
		// Dated as it would be if saved now, or on the day asked for while that is still ahead.
		$date = '' === $suggested ? [] : ScheduleDate::parse( $suggested );
		$now  = $date['post_date'] ?? \current_time( 'mysql' );
		$gmt  = $date['post_date_gmt'] ?? \current_time( 'mysql', true );

		FrontFrame::hold_meta( $id, [] );
		// As saving would, a new post is shown in the default category.
		FrontFrame::hold_terms( $id, 'post', [ 'category' => [ (int) \get_option( 'default_category' ) ] ] );

		return FrontFrame::post(
			$id,
			[
				'post_type'         => 'post',
				'post_status'       => 'publish',
				'post_title'        => $title,
				'post_name'         => self::MARKER,
				'post_content'      => self::marked( $content ),
				// As the saved post would get, since a theme's styles can follow it.
				'comment_status'    => \get_default_comment_status( 'post' ),
				'post_date'         => $now,
				'post_date_gmt'     => $gmt,
				'post_modified'     => $now,
				'post_modified_gmt' => $gmt,
			]
		);
	}

	/**
	 * The top level blocks of a body, without the white space between them.
	 *
	 * @param string $content Block content.
	 * @return array<int, array<string, mixed>>
	 */
	private static function blocks( string $content ): array {
		return array_values( array_filter( \parse_blocks( $content ), static fn( array $block ): bool => null !== $block['blockName'] ) );
	}

	/**
	 * The body with each part numbered on its first tag, and no shortcodes.
	 *
	 * @param string $content Plain writing.
	 * @return string
	 */
	private static function marked( string $content ): string {
		$parts = [];
		foreach ( self::blocks( $content ) as $number => $block ) {
			$tags = new \WP_HTML_Tag_Processor( \serialize_block( $block ) );
			if ( $tags->next_tag() ) {
				$tags->set_attribute( 'data-plume-part', (string) $number );
			}
			$parts[] = $tags->get_updated_html();
		}

		// A saved draft would run them too, but nothing should run for a look at it.
		return str_replace( '[', '&#91;', implode( "\n\n", $parts ) );
	}

	/**
	 * The addresses and pictures a body holds, which the look of a page does not spell out.
	 *
	 * @param string $content Block content, as it would be saved.
	 * @return array{links: array<int, array{text: string, url: string}>, pictures: array<int, array{url: string, alt: string}>}
	 */
	private static function named( string $content ): array {
		$links    = [];
		$pictures = [];
		$open     = null;
		$tags     = new \WP_HTML_Tag_Processor( $content );

		while ( $tags->next_token() ) {
			if ( '#text' === $tags->get_token_type() ) {
				if ( null !== $open ) {
					$links[ $open ]['text'] .= $tags->get_modifiable_text();
				}
				continue;
			}
			if ( '#tag' !== $tags->get_token_type() ) {
				continue;
			}

			$tag = $tags->get_tag();
			if ( $tags->is_tag_closer() ) {
				$open = 'A' === $tag ? null : $open;
				continue;
			}
			if ( 'IMG' === $tag ) {
				$pictures[] = [
					'url' => (string) $tags->get_attribute( 'src' ),
					'alt' => (string) $tags->get_attribute( 'alt' ),
				];
				continue;
			}
			// Anything that points somewhere, whatever the tag.
			foreach ( [ 'href', 'xlink:href', 'src', 'poster' ] as $name ) {
				$url = $tags->get_attribute( $name );
				if ( is_string( $url ) && '' !== $url ) {
					$links[] = [
						'text' => '',
						'url'  => $url,
					];
					$open    = 'A' === $tag ? array_key_last( $links ) : $open;
				}
			}
		}

		return [
			'links'    => $links,
			'pictures' => $pictures,
		];
	}
}
