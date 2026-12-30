<?php
/**
 * Draws a new post draft, or a waiting change to a post or page, through the site's own front end.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\Access;
use Plume\PageEdit\BlockTree;
use Plume\PageEdit\KeptChange;
use Plume\PageEdit\PageChangeRequest;
use Plume\PageMake\FrontFrame;
use Plume\Tools\PlanApplier;
use Plume\Tools\PostWriter;
use Plume\Tools\ScheduleDate;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Lets the person see a waiting draft or change as their visitors would, with the theme's header,
 * fonts and date line. What is drawn exists for that one request only and Plume writes nothing.
 *
 * Only the person whose plan it is can see it, and only while what the plan adds is plain writing.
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
	 * Query arguments that name a kept change to a page, and the page. The nonce's action is both.
	 */
	private const PAGE_CHANGE = 'plume_page_change';
	private const PAGE_ID     = 'plume_page';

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
	 * What a review of a change to a post shows beside its list of changes.
	 *
	 * @since NEXT_VERSION
	 * @param string $plan_id  The waiting plan.
	 * @param array  $plan     The stored plan of an update.
	 * @param string $proposed The body as it would be saved.
	 * @return array{draft_url: string, parts: int, formatting: int, moved: int, removed: int, addresses: bool, edit_url: string}
	 *               `draft_url` is '' when the change cannot be shown in the theme. The changed parts are
	 *               the elements marked `data-plume-part`, numbered from 0 to `parts` - 1.
	 */
	public static function change_view( string $plan_id, array $plan, string $proposed ): array {
		$post    = \get_post( \absint( $plan['post_id'] ?? 0 ) );
		$drawing = null === $post ? null : self::change( $plan, $post, $proposed );
		$view    = [
			'draft_url'  => '',
			'parts'      => 0,
			'formatting' => 0,
			'moved'      => 0,
			'removed'    => 0,
			'addresses'  => false,
			'edit_url'   => null === $post ? '' : (string) \get_edit_post_link( $post->ID, 'raw' ),
		];
		if ( null === $drawing ) {
			return $view;
		}
		$is_drawn = null !== $drawing['content'] && FrontFrame::same_origin();
		unset( $drawing['content'], $drawing['title'] );
		if ( $is_drawn ) {
			$view['draft_url'] = self::address( $plan_id );
		} else {
			$drawing['parts'] = 0;
		}

		// What was counted is named beside the list, drawn or not.
		return array_merge( $view, $drawing );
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
		if ( \is_admin() || ! \is_user_logged_in() ) {
			return;
		}
		if ( isset( $_GET[ self::PAGE_CHANGE ] ) ) {
			self::serve_page( $wp );
			return;
		}
		if ( ! isset( $_GET[ self::QUERY ] ) ) {
			return;
		}
		$plan_id = \sanitize_key( \wp_unslash( $_GET[ self::QUERY ] ) );
		$nonce   = isset( $_GET['_wpnonce'] ) ? \sanitize_key( \wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! \wp_verify_nonce( $nonce, self::action( $plan_id ) ) ) {
			return;
		}

		// Looked up under this person's own ID, so another person's plan is simply not there.
		$plan = \get_transient( ToolExecutor::plan_transient_key( \get_current_user_id(), $plan_id ) );
		if ( ! is_array( $plan ) ) {
			return;
		}

		if ( 'update' === ( $plan['plan_type'] ?? '' ) ) {
			$post   = \get_post( \absint( $plan['post_id'] ?? 0 ) );
			$change = null === $post ? null : self::change( $plan, $post );
			if ( null !== $change && null !== $change['content'] ) {
				self::guard_frame();
				self::serve_change( $wp, $post, $change );
			}
			return;
		}

		$draft = self::drawable( $plan );
		if ( null === $draft ) {
			return;
		}

		self::guard_frame();
		FrontFrame::serve( $wp, self::stand_in( $draft['title'], $draft['content'], (string) ( $plan['suggested_date'] ?? '' ) ), self::MARKER );
	}

	/**
	 * The address of a kept change to a page, drawn in the theme.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param string $change  The kept change.
	 * @return string '' when it cannot be shown that way.
	 */
	public static function page_url( int $post_id, string $change ): string {
		if ( ! self::enabled() || ! FrontFrame::same_origin() ) {
			return '';
		}

		return \add_query_arg(
			[
				self::PAGE_CHANGE => $change,
				self::PAGE_ID     => $post_id,
				'_wpnonce'        => \wp_create_nonce( self::page_action( $post_id, $change ) ),
			],
			\home_url( '/' )
		);
	}

	/**
	 * Show a page with a kept change in place, for the person who asked for it. Its own
	 * shortcodes run, so that a contact form is seen where it is.
	 *
	 * @param \WP $wp The request.
	 * @return void
	 */
	private static function serve_page( \WP $wp ): void {
		$post_id = isset( $_GET[ self::PAGE_ID ] ) ? \absint( $_GET[ self::PAGE_ID ] ) : 0;
		// Not sanitize_key(), which would lower the ID's case.
		$change = isset( $_GET[ self::PAGE_CHANGE ] ) ? \sanitize_text_field( \wp_unslash( $_GET[ self::PAGE_CHANGE ] ) ) : '';
		$nonce  = isset( $_GET['_wpnonce'] ) ? \sanitize_key( \wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! \wp_verify_nonce( $nonce, self::page_action( $post_id, $change ) )
			|| ! self::enabled()
			|| ! FrontFrame::same_origin()
			|| ! Access::allows()
		) {
			return;
		}

		$kept = KeptChange::find( $change, \get_current_user_id(), $post_id );
		// Also refuses a page this person may not change, and one that has moved on.
		$result  = null === $kept ? null : PageChangeRequest::for_current_user()->preview_kept( $post_id, $kept );
		$post    = \get_post( $post_id );
		$content = null === $post || null === $result || \is_wp_error( $result ) ? null : self::marked_sections( $result['content'], $result['sections'] );
		if ( null === $content ) {
			return;
		}

		self::guard_frame();
		self::serve_change(
			$wp,
			$post,
			[
				'title'   => $post->post_title,
				'content' => $content,
			]
		);
	}

	/**
	 * A page's content with each changed section numbered on its first tag.
	 *
	 * @param string                                         $content  Content with the change in place.
	 * @param array<int, array{from: ?int, markup: ?string}> $sections One for each top level section, as
	 *        PageChanges gives them. A changed one has markup.
	 * @return string|null Null when the sections cannot be told apart.
	 */
	private static function marked_sections( string $content, array $sections ): ?string {
		$tree = BlockTree::parse( $content );
		if ( null === $tree || count( $tree ) !== count( $sections ) ) {
			return null;
		}
		$number = count( array_filter( array_column( $sections, 'markup' ) ) );
		// From the end, so that the earlier positions still hold.
		foreach ( array_reverse( array_keys( $tree ) ) as $index ) {
			if ( null === $sections[ $index ]['markup'] ) {
				continue;
			}
			$node   = $tree[ $index ];
			$length = $node['end'] - $node['start'];
			$tags   = new \WP_HTML_Tag_Processor( substr( $content, $node['start'], $length ) );
			--$number;
			if ( $tags->next_tag() ) {
				$tags->set_attribute( 'data-plume-part', (string) $number );
				$content = substr_replace( $content, $tags->get_updated_html(), $node['start'], $length );
			}
		}

		return $content;
	}

	/**
	 * The nonce action for one kept change's address.
	 *
	 * @param int    $post_id Page.
	 * @param string $change  The kept change.
	 * @return string
	 */
	private static function page_action( int $post_id, string $change ): string {
		return self::PAGE_CHANGE . '_' . $post_id . '_' . $change;
	}

	/**
	 * Keep what is drawn from fetching or running anything.
	 *
	 * @return void
	 */
	private static function guard_frame(): void {
		\remove_filter( 'the_content', [ $GLOBALS['wp_embed'], 'autoembed' ], 8 );
		// Run last, so that another plugin has sent its own headers and cannot replace these.
		\add_filter( 'template_include', [ self::class, 'send_headers' ], PHP_INT_MAX );
	}

	/**
	 * Show the post with the change in place, for this request only.
	 *
	 * @param \WP                                   $wp     The request.
	 * @param \WP_Post                              $post   The saved post.
	 * @param array{title: string, content: string} $change From change().
	 * @return void
	 */
	private static function serve_change( \WP $wp, \WP_Post $post, array $change ): void {
		// Neither the copy nor anything read for it may reach a visitor through a cache.
		\wp_suspend_cache_addition( true );

		$copy               = clone $post;
		$copy->post_title   = $change['title'];
		$copy->post_content = $change['content'];
		// Shown as visitors will see it, without "Private" before the title or a password form.
		$copy->post_status   = 'publish';
		$copy->post_password = '';

		FrontFrame::serve( $wp, $copy, self::MARKER );
	}

	/**
	 * What a change the current user may apply does, with the title and marked body to draw.
	 *
	 * @param array       $plan     The stored plan of an update.
	 * @param \WP_Post    $post     The post it changes.
	 * @param string|null $proposed The body as it would be saved, when the caller already has it.
	 * @return array{title: string, content: ?string, parts: int, formatting: int, moved: int, removed: int, addresses: bool}|null
	 *         Null when the change may not be applied. `content` is null when it cannot be drawn.
	 */
	private static function change( array $plan, \WP_Post $post, ?string $proposed = null ): ?array {
		if ( ! self::enabled()
			|| 'post' !== $post->post_type
			|| 'trash' === $post->post_status
			|| ! Access::allows()
			|| ! \current_user_can( 'edit_post', $post->ID )
			|| ! in_array( $post->post_type, ( new ToolRegistry() )->allowed_post_types(), true )
			|| null !== PlansRestController::change_refusal( $post->post_type, $plan, (string) ( $plan['post_status'] ?? 'draft' ) )
		) {
			return null;
		}

		if ( null === $proposed ) {
			// Also refuses a plan made for an older version of the post.
			$preview = ( new PlanApplier( new PostWriter( new ToolRegistry() ) ) )->preview( $plan, \get_current_user_id() );
			if ( isset( $preview['error'] ) ) {
				return null;
			}
			$proposed = (string) $preview['proposed'];
		}

		$title   = '' === (string) ( $plan['new_title'] ?? '' ) ? $post->post_title : \sanitize_text_field( (string) $plan['new_title'] );
		$changes = ChangedParts::mark( $post->post_content, $proposed );
		if ( $title !== $post->post_title && ! PlainWriting::is_visible_text( \WP_HTML_Decoder::decode_text_node( $title ) ) ) {
			$changes['content'] = null;
		}
		if ( null !== $changes['content'] ) {
			// Nothing is fetched for a look, whichever part of the post asks.
			$changes['content'] = str_ireplace( '[embed', '&#91;embed', $changes['content'] );
		}

		return [ 'title' => $title ] + $changes;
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

		return self::address( $plan_id );
	}

	/**
	 * The signed address of one plan's drawing.
	 *
	 * @param string $plan_id The waiting plan.
	 * @return string
	 */
	private static function address( string $plan_id ): string {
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
