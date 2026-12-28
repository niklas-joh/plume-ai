<?php
/**
 * Reading and changing a site's words for an add-on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

use Plume\Content\LayoutGuard;
use Plume\Content\SeoPlugins;
use Plume\Core\Access;
use Plume\PageEdit\PageWrites;
use Plume\PageMake\FrontFrame;
use Plume\PageMake\PageAuthor;
use Plume\PageMake\PageBuilder;
use Plume\Tools\MetaAccess;
use Plume\Tools\ToolCall;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The words of posts, pages, synced patterns, menus, templates and template parts, on the same rules
 * as a change made in chat (capability 'content.words').
 *
 * What the caller must check: every method acts as the signed-in person and checks what that person
 * may do. It does not check that they meant to ask. An add-on calls these only from a request that
 * carried its own nonce, or from a task that switched to a person it chose itself, never one a
 * request named. An add-on is trusted code on the site.
 *
 * A refusal is any returned array with a `code`, with a `message` for the person and, where the AI
 * was asked, the `credits` it used. The codes do not change:
 *
 * - `not_allowed`: this person may not do this, or there is no such item for them.
 * - `writes_off`: changes, publishing or this kind of content are switched off in the settings.
 * - `page_builder`: a page builder keeps its own copy of the page. The refusal also has `builder`.
 * - `locked`: somebody else has it open in the editor.
 * - `unsaved`: it has changes waiting that are not saved.
 * - `due`: it is due to publish now, and saving it would publish it.
 * - `would_alter`: WordPress would not save it as given.
 * - `changed`: it is not as it was when it was read.
 * - `altered`: something on the site changed it as it was saved, and it was put back.
 * - `not_restored`: something on the site changed it as it was saved, and it could not be put back.
 * - `save_failed`: WordPress could not save it.
 * - `no_connection`, `no_tools`, `out_of_credits`, `connection_failed`, `service_fault` and
 *   `no_answer`: as Pages::ask().
 *
 * Nothing here changes an address, a status or a date, and nothing publishes.
 *
 * The chat card: a tool an add-on offers in chat (a WordPress ability with `meta.plume`) may answer
 * with `'status' => Content::CARD` and `'card' => [ 'title', 'from', 'to', 'button', 'url', 'note' ]`.
 * Chat then ends the turn and shows the card. All are plain text, `from`, `to` and `note` may be
 * left out, and `url` must be a Plume screen of this site. A tool that answers so must have changed
 * nothing.
 *
 * @since NEXT_VERSION
 */
final class Content {

	/**
	 * Status of a chat tool's answer that carries a card.
	 */
	public const CARD = 'link_card';

	/**
	 * The site title, for refusal().
	 */
	public const SITE_TITLE = 'blogname';

	/**
	 * The tagline, for refusal().
	 */
	public const TAGLINE = 'blogdescription';

	/**
	 * Block widgets, for refusal().
	 */
	public const WIDGETS = 'widget_block';

	/**
	 * Post types a theme or menu is made of. Each goes by `edit_post` on it.
	 */
	private const THEME_TYPES = [ 'wp_block', 'wp_navigation', 'wp_template_part', 'wp_template' ];

	/**
	 * Statuses whose words may be read and changed.
	 */
	private const STATUSES = [ 'publish', 'future', 'draft', 'pending', 'private' ];

	/**
	 * Field names of this API => post fields.
	 */
	private const FIELDS = [
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
	];

	/**
	 * What the person typed in the chat turn now running, for a chat tool to check that words it
	 * is about to use came from the person and not from the site or the AI.
	 *
	 * @since NEXT_VERSION
	 * @return string '' outside a chat turn.
	 */
	public static function request(): string {
		return ToolCall::request();
	}

	/**
	 * Why this person cannot change something now. Changes nothing.
	 *
	 * @since NEXT_VERSION
	 * @param int|string|null $item A post ID, SITE_TITLE, TAGLINE or WIDGETS. Null asks only whether this
	 *                              person may change words on this site at all.
	 * @return array{code: string, message: string, builder?: string}|null Null when they can.
	 */
	public static function refusal( int|string|null $item = null ): ?array {
		$user_id = \get_current_user_id();
		if ( ! $user_id || ! Access::allows( $user_id ) || ! \current_user_can( 'edit_posts' ) ) {
			return self::not_allowed();
		}
		if ( ! ToolPermissions::writes_are_on() || ToolPermissions::is_off( ToolPermissions::UPDATE_POST ) ) {
			return PageAuthor::no( 'writes_off', \__( 'Changing posts and pages is switched off in the Plume settings.', 'plume' ) );
		}
		if ( null === $item ) {
			return null;
		}
		if ( \is_string( $item ) ) {
			return self::setting_refusal( $item );
		}

		$post = self::post( $item );
		if ( null === $post ) {
			return self::not_allowed();
		}
		$refusal = self::type_refusal( $post ) ?? self::builder_refusal( $post ) ?? self::busy_refusal( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( PageBuilder::has_unsaved_work( $post ) ) {
			return PageAuthor::no( 'unsaved', \__( 'This has changes that are not saved yet. Save or discard them in the editor first.', 'plume' ) );
		}
		$altered = PageWrites::would_alter( $post, $post->post_content );

		return null === $altered ? null : PageAuthor::no( 'would_alter', $altered->get_error_message() );
	}

	/**
	 * A post's words as they are stored. Reads and changes nothing, and answers for page builder pages
	 * and while changes are switched off.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post, page, synced pattern, menu, template or template part.
	 * @return array{id: int, type: string, status: string, title: string, content: string, excerpt: string, hash: string}|array{code: string, message: string}
	 */
	public static function state( int $post_id ): array {
		$post = self::post( $post_id );
		if ( null === $post ) {
			return self::not_allowed();
		}

		return [
			'id'      => $post->ID,
			'type'    => $post->post_type,
			'status'  => $post->post_status,
			'title'   => $post->post_title,
			'content' => $post->post_content,
			'excerpt' => $post->post_excerpt,
			'hash'    => self::hash( $post->post_title, $post->post_content, $post->post_excerpt ),
		];
	}

	/**
	 * The `hash` of state() for some words.
	 *
	 * @since NEXT_VERSION
	 * @param string $title   Title.
	 * @param string $content Content.
	 * @param string $excerpt Excerpt.
	 * @return string
	 */
	public static function hash( string $title, string $content, string $excerpt ): string {
		return md5( (string) \wp_json_encode( [ $title, $content, $excerpt ] ) );
	}

	/**
	 * Save new words over a post, keeping its address, status and date. A revision is kept where the
	 * post type has them. Saving the earlier words puts it back.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $post_id Post.
	 * @param array<string, string> $fields  `title`, `content` and `excerpt`, as stored. Any may be left out.
	 * @param string                $seen    The `hash` from state(): the words the new ones were made from.
	 * @return array{hash: string}|array{code: string, message: string, builder?: string} `hash` is of the post
	 *         as it now is.
	 */
	public static function save( int $post_id, array $fields, string $seen ): array {
		$refusal = self::refusal( $post_id );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$post = self::post( $post_id );
		if ( null === $post ) {
			return self::not_allowed();
		}
		if ( self::hash( $post->post_title, $post->post_content, $post->post_excerpt ) !== $seen ) {
			return self::changed_since();
		}

		$changes = self::post_fields( $fields );
		if ( [] !== $changes ) {
			$saved = PageWrites::would_alter( $post, $changes['post_content'] ?? $post->post_content, $changes )
				?? PageWrites::save( $post, $changes );
			if ( \is_wp_error( $saved ) ) {
				$codes = [
					'plume_page_would_alter'  => 'would_alter',
					'plume_page_altered'      => 'altered',
					'plume_page_not_restored' => 'not_restored',
				];

				return PageAuthor::no( $codes[ $saved->get_error_code() ] ?? 'save_failed', $saved->get_error_message() );
			}
		}
		$now = \get_post( $post_id );
		if ( null === $now ) {
			return PageAuthor::no( 'save_failed', \__( 'The post could not be read after saving.', 'plume' ) );
		}

		return [ 'hash' => self::hash( $now->post_title, $now->post_content, $now->post_excerpt ) ];
	}

	/**
	 * A post's SEO title and description, from whichever SEO plugin prints them.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post.
	 * @return array{meta_title: string, og_description: string}|array{code: string, message: string} Each
	 *         is '' where nothing was saved for it.
	 */
	public static function seo( int $post_id ): array {
		if ( null === self::post( $post_id ) ) {
			return self::not_allowed();
		}

		return [
			'meta_title'     => SeoPlugins::current( $post_id, 'meta_title' ),
			'og_description' => SeoPlugins::current( $post_id, 'og_description' ),
		];
	}

	/**
	 * Change a post's SEO title or description wherever the old text is kept. Saving the earlier text
	 * puts it back. Allowed on a page builder page, as these are not part of its layout.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $post_id Post.
	 * @param array<string, string> $values  `meta_title` and/or `og_description`, plain text, not empty.
	 * @param array<string, string> $seen    The same fields as seo() gave them.
	 * @return array{meta_title: string, og_description: string}|array{code: string, message: string} As seo().
	 */
	public static function save_seo( int $post_id, array $values, array $seen ): array {
		$refusal = self::refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$post = self::post( $post_id );
		if ( null === $post ) {
			return self::not_allowed();
		}
		$refusal = self::type_refusal( $post ) ?? self::busy_refusal( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( ToolPermissions::is_off( ToolPermissions::SEO_META ) ) {
			return PageAuthor::no( 'writes_off', \__( 'Writing SEO details is switched off in the Plume settings.', 'plume' ) );
		}
		if ( ! SeoPlugins::aioseo_allows() ) {
			return self::not_allowed();
		}

		// Everything is checked before anything is written.
		$changes = [];
		foreach ( array_keys( SeoPlugins::OWN_KEYS ) as $field ) {
			$to = $values[ $field ] ?? null;
			if ( null === $to ) {
				continue;
			}
			$from = SeoPlugins::current( $post_id, $field );
			if ( '' === $from || ( $seen[ $field ] ?? null ) !== $from ) {
				return self::changed_since();
			}
			if ( '' === $to || \wp_strip_all_tags( $to ) !== $to ) {
				return PageAuthor::no( 'would_alter', \__( 'An SEO title or description is plain text and cannot be left empty.', 'plume' ) );
			}
			foreach ( array_merge( SeoPlugins::guarded_keys( $field ), SeoPlugins::keys_holding( $post_id, $field, $from ) ) as $key ) {
				if ( ! MetaAccess::may_edit( \get_current_user_id(), $post_id, $key ) ) {
					return self::not_allowed();
				}
			}
			$changes[ $field ] = [ $from, $to ];
		}

		$done = [];
		$kept = [];
		foreach ( $changes as $field => [ $from, $to ] ) {
			// Keys that already say the new text are not this change's to put back.
			$kept[ $field ] = SeoPlugins::keys_holding( $post_id, $field, $to );
			SeoPlugins::replace( $post_id, $field, $from, $to );
			$done[ $field ] = [ $from, $to ];
			if ( SeoPlugins::current( $post_id, $field ) === $to ) {
				continue;
			}

			$restored = true;
			foreach ( $done as $name => [ $old, $new ] ) {
				SeoPlugins::replace( $post_id, $name, $new, $old, $kept[ $name ] );
				$restored = SeoPlugins::current( $post_id, $name ) === $old && $restored;
			}

			return $restored
				? PageAuthor::no( 'altered', \__( 'Something on this site changes these details as they are saved, so they were left as they were.', 'plume' ) )
				: PageAuthor::no( 'not_restored', \__( 'Something on this site changed these details as they were saved, and they could not be put back. Please check them.', 'plume' ) );
		}

		return self::seo( $post_id );
	}

	/**
	 * Ask the AI one question about the site's words and get one structured answer. Billed as chat.
	 *
	 * @since NEXT_VERSION
	 * @param array $question As for Pages::ask().
	 * @return array{answer: mixed, credits: int}|array{code: string, message: string, credits?: int} Codes
	 *         as refusal() and Pages::ask().
	 */
	public static function ask( array $question ): array {
		$refusal = self::refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$check = $question['check'] ?? null;
		if ( ! \is_callable( $check ) ) {
			\_doing_it_wrong( __METHOD__, 'A question needs a callable `check`.', \esc_html( PLUME_VERSION ) );
			return PageAuthor::no( 'no_answer', PageAuthor::no_answer() );
		}
		$answer = PageAuthor::writing_refusal() ?? PageAuthor::ask( $question, $check );
		if ( 'no_tools' === ( $answer['code'] ?? '' ) ) {
			// The wording for pages speaks of writing a page.
			$answer['message'] = \__( 'The AI service in use cannot do this. Choose another one in the Plume settings.', 'plume' );
		}

		return $answer;
	}

	/**
	 * Turn this front end request into a page or post as it would look with some words changed. Nothing
	 * is saved: WordPress is kept from adding to its object cache, and the title, tagline and widgets
	 * cannot be written during the request. A theme or plugin that keeps its own copy of what it draws,
	 * in a transient for example, could still keep the new words. Check your own nonce first, in a
	 * `parse_request` handler.
	 *
	 * @since NEXT_VERSION
	 * @param \WP   $request The request.
	 * @param array $changes {
	 *     What to show.
	 *
	 *     @type int    $post_id    The page or post to show. It keeps its own template.
	 *     @type array  $items      Optional. Post ID => `title`, `content` and/or `excerpt` as they would be
	 *                              stored, for the shown page and for anything drawn around it.
	 *     @type string $site_title Optional.
	 *     @type string $tagline    Optional.
	 *     @type array  $widgets    Optional. Block widget number => its content.
	 * }
	 * @return bool False when nothing was changed, because the person may not see or save all of it.
	 */
	public static function show( \WP $request, array $changes ): bool {
		if ( \is_admin() || ! Access::allows() ) {
			return false;
		}
		$post = self::post( (int) ( $changes['post_id'] ?? 0 ) );
		if ( null === $post || \in_array( $post->post_type, self::THEME_TYPES, true ) ) {
			return false;
		}
		$items    = self::shown_items( (array) ( $changes['items'] ?? [] ) );
		$settings = self::shown_settings( $changes );
		$widgets  = (array) ( $changes['widgets'] ?? [] );
		if ( null === $items || null === $settings || ! self::may_show_widgets( $widgets ) ) {
			return false;
		}

		// Nothing read for this request may reach a visitor through a cache.
		\wp_suspend_cache_addition( true );
		self::draw_items( $items );
		foreach ( $settings as $option => $value ) {
			\add_filter( "pre_option_{$option}", static fn(): string => $value );
		}
		// Code that writes back what it has read must not store words that are only being shown.
		foreach ( [ self::SITE_TITLE, self::TAGLINE, self::WIDGETS ] as $option ) {
			\add_filter( "pre_update_option_{$option}", static fn( mixed $value, mixed $old ): mixed => $old, PHP_INT_MAX, 2 );
		}
		if ( [] !== $widgets ) {
			\add_filter(
				'option_' . self::WIDGETS,
				static function ( mixed $stored ) use ( $widgets ): mixed {
					foreach ( $widgets as $number => $content ) {
						if ( isset( $stored[ $number ] ) ) {
							$stored[ $number ]['content'] = $content;
						}
					}

					return $stored;
				}
			);
		}

		FrontFrame::serve( $request, self::with( $post, $items[ $post->ID ] ?? [] ) );
		if ( 'page' !== $post->post_type ) {
			$request->query_vars = [
				'p'         => $post->ID,
				'post_type' => $post->post_type,
			];
		}

		return true;
	}

	/**
	 * A post this person may edit, in a status that can be changed.
	 *
	 * @param int $post_id Post.
	 * @return \WP_Post|null
	 */
	private static function post( int $post_id ): ?\WP_Post {
		$post = $post_id > 0 ? \get_post( $post_id ) : null;

		return null !== $post && \in_array( $post->post_status, self::STATUSES, true ) && \current_user_can( 'edit_post', $post->ID ) && Access::allows()
			? $post
			: null;
	}

	/**
	 * Refuse a kind of content the site does not let Plume touch.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{code: string, message: string}|null
	 */
	private static function type_refusal( \WP_Post $post ): ?array {
		return \in_array( $post->post_type, self::THEME_TYPES, true ) || \in_array( $post->post_type, ToolRegistry::site_post_types(), true )
			? null
			: PageAuthor::no( 'writes_off', \__( 'Plume is not set to change this kind of content.', 'plume' ) );
	}

	/**
	 * Refuse a page builder page.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{code: string, message: string, builder: string}|null
	 */
	private static function builder_refusal( \WP_Post $post ): ?array {
		$builder = LayoutGuard::page_builder( $post );

		return null === $builder ? null : PageAuthor::no(
			'page_builder',
			/* translators: %s: a page builder's name. */
			\sprintf( \__( 'This is built with %s, which keeps its own copy. Change it there.', 'plume' ), $builder )
		) + [ 'builder' => $builder ];
	}

	/**
	 * Refuse what is open with someone else, is about to publish, or is live while publishing is off.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{code: string, message: string}|null
	 */
	private static function busy_refusal( \WP_Post $post ): ?array {
		$locked = PageWrites::locked_by_someone( $post );
		if ( null !== $locked ) {
			return PageAuthor::no( 'locked', $locked->get_error_message() );
		}
		// WordPress publishes a scheduled post saved this close to its date.
		if ( 'future' === $post->post_status && (int) \mysql2date( 'G', $post->post_date_gmt, false ) <= time() + MINUTE_IN_SECONDS ) {
			return PageAuthor::no( 'due', \__( 'This is due to publish now. Change it once it is live.', 'plume' ) );
		}
		if ( \in_array( $post->post_status, ToolPermissions::PUBLIC_STATUSES, true ) ) {
			$off = PageWrites::may_change( $post );
			if ( null !== $off ) {
				return PageAuthor::no( 'writes_off', \__( 'Publishing is switched off in the Plume settings, so what visitors see is not changed.', 'plume' ) );
			}
		}

		return null;
	}

	/**
	 * Refuse the title, tagline or widgets. All three are live.
	 *
	 * @param string $item SITE_TITLE, TAGLINE or WIDGETS.
	 * @return array{code: string, message: string}|null
	 */
	private static function setting_refusal( string $item ): ?array {
		$capability = match ( $item ) {
			self::SITE_TITLE, self::TAGLINE => 'manage_options',
			self::WIDGETS                   => 'edit_theme_options',
			default                         => null,
		};
		if ( null === $capability || ! \current_user_can( $capability ) ) {
			return self::not_allowed();
		}

		return ToolPermissions::publishing_is_off( 'publish' )
			? PageAuthor::no( 'writes_off', \__( 'Publishing is switched off in the Plume settings, so what visitors see is not changed.', 'plume' ) )
			: null;
	}

	/**
	 * Fields of this API as post fields, leaving out anything else.
	 *
	 * @param array<mixed> $fields `title`, `content` and `excerpt`.
	 * @return array<string, string>
	 */
	private static function post_fields( array $fields ): array {
		$changes = [];
		foreach ( self::FIELDS as $name => $column ) {
			if ( \is_string( $fields[ $name ] ?? null ) ) {
				$changes[ $column ] = $fields[ $name ];
			}
		}

		return $changes;
	}

	/**
	 * The posts show() was given, as post fields, when this person could save every one of them.
	 *
	 * @param array<mixed> $items Post ID => fields.
	 * @return array<int, array<string, string>>|null
	 */
	private static function shown_items( array $items ): ?array {
		$shown = [];
		foreach ( $items as $post_id => $fields ) {
			$post    = self::post( (int) $post_id );
			$changes = self::post_fields( (array) $fields );
			// Words the person may not save are not drawn either: a script among them would run for them.
			if ( null === $post || null !== PageWrites::would_alter( $post, $changes['post_content'] ?? $post->post_content, $changes ) ) {
				return null;
			}
			$shown[ $post->ID ] = $changes;
		}

		return $shown;
	}

	/**
	 * The title and tagline show() was given, as they would be stored, when this person could save them.
	 *
	 * @param array<mixed> $changes As for show().
	 * @return array<string, string>|null Option => value.
	 */
	private static function shown_settings( array $changes ): ?array {
		$shown = [];
		foreach ( [
			'site_title' => self::SITE_TITLE,
			'tagline'    => self::TAGLINE,
		] as $name => $option ) {
			if ( ! \is_string( $changes[ $name ] ?? null ) ) {
				continue;
			}
			if ( ! \current_user_can( 'manage_options' ) ) {
				return null;
			}
			$shown[ $option ] = (string) \sanitize_option( $option, $changes[ $name ] );
		}

		return $shown;
	}

	/**
	 * Whether this person could save these widgets as given.
	 *
	 * @param array<mixed> $widgets Number => content.
	 * @return bool
	 */
	private static function may_show_widgets( array $widgets ): bool {
		if ( [] === $widgets ) {
			return true;
		}
		if ( ! \current_user_can( 'edit_theme_options' ) ) {
			return false;
		}
		foreach ( $widgets as $content ) {
			if ( ! \is_string( $content ) || ( ! \current_user_can( 'unfiltered_html' ) && \wp_kses_post( $content ) !== $content ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A copy of a post with other words.
	 *
	 * @param \WP_Post              $post   Post.
	 * @param array<string, string> $fields Post field => value.
	 * @return \WP_Post
	 */
	private static function with( \WP_Post $post, array $fields ): \WP_Post {
		$copy = clone $post;
		foreach ( $fields as $column => $value ) {
			$copy->$column = $value;
		}

		return $copy;
	}

	/**
	 * Draw these posts with their new words wherever this request shows them.
	 *
	 * @param array<int, array<string, string>> $items Post ID => post fields.
	 * @return void
	 */
	private static function draw_items( array $items ): void {
		// Loops, templates and template parts, which WordPress reads with a query.
		\add_filter(
			'the_posts',
			static fn( array $posts ): array => array_map(
				static fn( mixed $post ): mixed => $post instanceof \WP_Post && isset( $items[ $post->ID ] ) ? self::with( $post, $items[ $post->ID ] ) : $post,
				$posts
			)
		);
		// Titles and excerpts asked for by ID.
		\add_filter(
			'the_title',
			static fn( mixed $title, mixed $post_id = 0 ): mixed => $items[ (int) $post_id ]['post_title'] ?? $title,
			1,
			2
		);
		\add_filter(
			'get_the_excerpt',
			static fn( mixed $excerpt, mixed $post = null ): mixed => $post instanceof \WP_Post ? ( $items[ $post->ID ]['post_excerpt'] ?? $excerpt ) : $excerpt,
			1,
			2
		);
		// Menus and synced patterns, which WordPress reads by ID where no filter reaches.
		\add_filter(
			'pre_render_block',
			static fn( mixed $html, array $block ): mixed => $html ?? self::draw_reference( $block, $items ),
			10,
			2
		);
	}

	/**
	 * A menu or synced pattern block drawn from new words.
	 *
	 * @param array<string, mixed>              $block Parsed block.
	 * @param array<int, array<string, string>> $items Post ID => post fields.
	 * @return string|null Null where WordPress draws it as usual.
	 */
	private static function draw_reference( array $block, array $items ): ?string {
		$name = $block['blockName'] ?? '';
		if ( 'core/navigation' !== $name && 'core/block' !== $name ) {
			return null;
		}
		$ref     = (int) ( $block['attrs']['ref'] ?? $block['attrs']['navigationMenuId'] ?? 0 );
		$content = $items[ $ref ]['post_content'] ?? null;
		$post    = null === $content ? null : \get_post( $ref );
		// WordPress draws neither unless it is published.
		if ( null === $post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}

		if ( 'core/navigation' === $name ) {
			// Given its links as inner blocks and no menu to read, the block draws what it holds.
			unset( $block['attrs']['ref'], $block['attrs']['navigationMenuId'] );
			$block['innerBlocks']  = array_values( array_filter( \parse_blocks( $content ), static fn( array $inner ): bool => null !== $inner['blockName'] ) );
			$block['innerContent'] = array_fill( 0, \count( $block['innerBlocks'] ), null );
			$block['innerHTML']    = '';

			return \render_block( $block );
		}

		static $drawing = [];
		if ( isset( $drawing[ $ref ] ) ) {
			return '';
		}
		$drawing[ $ref ] = true;
		// What this use of the pattern fills in for itself.
		$overrides = $block['attrs']['content'] ?? [];
		$context   = static fn( array $given ): array => [ 'pattern/overrides' => $overrides ] + $given;
		\add_filter( 'render_block_context', $context, 1 );
		$html      = \do_blocks( $content );
		\remove_filter( 'render_block_context', $context, 1 );
		unset( $drawing[ $ref ] );

		return $html;
	}

	/**
	 * The refusal for something this person may not do or see.
	 *
	 * @return array{code: string, message: string}
	 */
	private static function not_allowed(): array {
		return PageAuthor::no( 'not_allowed', \__( 'Your account is not allowed to change this.', 'plume' ) );
	}

	/**
	 * The refusal for something that moved on since it was read.
	 *
	 * @return array{code: string, message: string}
	 */
	private static function changed_since(): array {
		return PageAuthor::no( 'changed', \__( 'This has changed since it was read, so it was left as it is. Look again and retry.', 'plume' ) );
	}
}
