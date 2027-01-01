<?php
/**
 * Executes AI tool calls on behalf of authenticated WordPress users.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\LayoutGuard;
use Plume\Content\PostBlocks;
use Plume\Modules\Chat\DraftPage;
use Plume\PageEdit\PageChangeTools;
use Plume\PageEdit\ElementorPage;
use Plume\PageEdit\PageEditing;
use Plume\PageMake\PageDesigner;
use Plume\PageMake\PageCreation;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageTools;

/**
 * Executes tool calls on behalf of an authenticated user.
 *
 * Every public method returns a plain array. WP_Error instances are
 * converted internally to ['error' => $message] so callers never need to
 * handle two different return types.
 */
class ToolExecutor {

	/**
	 * Characters of a post's version the model is given to hand back with an edit.
	 *
	 * Short, so it costs little and is hard to copy wrongly.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	public const READ_VERSION_LENGTH = 8;

	/**
	 * What another AI app is told about a page that is not rewritten as a whole.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const OUTSIDE_PAGE_NOTE = 'This page is not changed with plume-plan-update. Read it with plume-get-page-parts and propose changes to its parts with plume-propose-page-changes.';

	/**
	 * Gate every call passes through before it runs.
	 *
	 * @since 2.4.0
	 * @var ToolGate
	 */
	private ToolGate $gate;

	/**
	 * Whether writing by someone other than the person chatting has reached the model in this chat.
	 *
	 * While this holds, a change waits on its card for the person to look at.
	 *
	 * @since NEXT_VERSION
	 * @var bool
	 */
	private bool $read_others = false;

	/**
	 * The open post whose changes are made in the editor this turn, or 0.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	private int $changes_post = 0;

	/**
	 * Whether the calls come from another AI app, not from Plume's chat.
	 *
	 * Its changes always wait for a person, and are never offered "Always allow".
	 *
	 * @since NEXT_VERSION
	 * @var bool
	 */
	private bool $outside = false;

	/**
	 * Inject the tool registry needed to validate allowed post types.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Accepts the gate every call passes through; one is built from the registry when omitted.
	 * @since 2.5.0 Also accepts the plan applier, used when the site's permission list lets the assistant apply a change itself; built from the registry when omitted.
	 * @param ToolRegistry     $registry The tool registry instance.
	 * @param ToolGate|null    $gate     Gate that decides whether a call may run.
	 * @param PlanApplier|null $applier  Applies a plan when the permission list allows it.
	 */
	public function __construct( private ToolRegistry $registry, ?ToolGate $gate = null, private ?PlanApplier $applier = null ) {
		$this->gate = $gate ?? new ToolGate( $registry );
	}

	/**
	 * Begin a chat turn.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post|null $open_post Post open in the editor, whose title the model is told, or null.
	 * @param int           $user_id   WordPress user ID of the person chatting.
	 * @param bool          $earlier   Whether an earlier message of the same chat read someone else's writing.
	 * @param int           $changes_post The open post when a change to it is made in the editor, or 0.
	 * @return void
	 */
	public function start_turn( ?\WP_Post $open_post, int $user_id, bool $earlier = false, int $changes_post = 0 ): void {
		$this->read_others  = $earlier || ( null !== $open_post && self::others_writing( $open_post, $user_id ) );
		$this->changes_post = $changes_post;
		$this->outside      = false;
	}

	/**
	 * Begin the calls of another AI app.
	 *
	 * What it sends is someone else's writing, so every change waits for a person.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function start_outside(): void {
		$this->read_others  = true;
		$this->changes_post = 0;
		$this->outside      = true;
	}

	/**
	 * Whether this turn, or an earlier one of its chat, read someone else's writing.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function has_read_others(): bool {
		return $this->read_others;
	}

	// -------------------------------------------------------------------------
	// Dispatch
	// -------------------------------------------------------------------------

	/**
	 * Dispatch a tool call by name.
	 *
	 * Every call passes through ToolGate first, whatever the model asked for: the
	 * tool must exist and be available, the user must hold its capability, and the
	 * arguments must fit its schema. The tool's ability then runs with the cleaned
	 * arguments; core checks its permission and input once more and its output after.
	 *
	 * @since 2.3.0 Accepts `$surface`.
	 * @since 2.4.0 Calls are checked by ToolGate before they run.
	 * @since 2.5.0 The tool runs through its ability.
	 * @param string $tool_name  Registered tool name.
	 * @param array  $args       Arguments from the AI provider.
	 * @param int    $user_id    WordPress user ID performing the call.
	 * @param string $surface    Plugin screen the chat turn came from (Surface::VALUES or ''),
	 *                           for usage statistics only.
	 * @param string $request    What the person typed in the chat turn; since NEXT_VERSION.
	 * @return array
	 */
	public function execute( string $tool_name, array $args, int $user_id, string $surface = '', string $request = '' ): array {
		$checked = $this->gate->check( $tool_name, $args, $user_id );
		if ( isset( $checked['error'] ) ) {
			return [ 'error' => $checked['error'] ];
		}

		// The gate has refused an unknown tool already; this keeps a gate that lets one through from reaching null.
		$ability = $this->registry->ability( $tool_name );
		if ( null === $ability ) {
			return [
				'error' => \sprintf(
					/* translators: %s: AI tool name, for example "delete_everything". */
					\__( 'Unknown tool: %s', 'plume' ),
					$tool_name
				),
			];
		}

		$result = ToolCall::as_user( $user_id, static fn() => $ability->execute( $checked['args'] ), $surface, $this, $request );
		if ( \is_wp_error( $result ) ) {
			return [ 'error' => $result->get_error_message() ];
		}

		if ( ! \is_array( $result ) ) {
			return [ 'error' => \__( 'The tool returned no result.', 'plume' ) ];
		}

		if ( ! empty( $ability->get_meta()['plume']['untrusted_input'] ) && $this->holds_others_writing( $result, $user_id ) ) {
			$this->read_others = true;
		}

		return $result;
	}

	/**
	 * Whether a result of a tool that reads writing holds any by someone else.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $result  The tool's result.
	 * @param int                 $user_id WordPress user ID of the person chatting.
	 * @return bool True also when it cannot be told whose the writing is.
	 */
	private function holds_others_writing( array $result, int $user_id ): bool {
		if ( isset( $result['error'] ) ) {
			return false;
		}

		$lists = \array_intersect_key( $result, \array_flip( [ 'posts', 'pages', 'unpublished', 'pictures' ] ) );
		if ( $lists ) {
			$flat_entries = \array_map( static fn( $entries ): array => \array_values( (array) $entries ), $lists );
			$items        = \array_merge( ...\array_values( $flat_entries ) );
			$ids          = \array_column( $items, 'id' );
			if ( \count( $ids ) < \count( $items ) ) {
				return true;
			}
		} else {
			// `post_id` first: an `id` beside it names a plan, not a post.
			$id = $result['post_id'] ?? $result['id'] ?? null;
			if ( ! \is_numeric( $id ) ) {
				return true;
			}
			$ids = [ $id ];

			// A post of their own can still show other people's writing inside it.
			if ( isset( $result['content'] ) && $this->shows_other_writing( (int) $id ) ) {
				return true;
			}
		}

		foreach ( $ids as $id ) {
			$post = \get_post( (int) $id );
			if ( null !== $post && self::others_writing( $post, $user_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a post holds writing that is not the person's: another author's, or words Plume
	 * wrote from another website.
	 *
	 * @since NEXT_VERSION
	 * @param object $post    The post.
	 * @param int    $user_id WordPress user ID of the person chatting.
	 * @return bool
	 */
	private static function others_writing( object $post, int $user_id ): bool {
		return (int) $post->post_author !== $user_id || ! empty( \get_post_meta( $post->ID, PageMaker::FROM_SITE, true ) );
	}

	/**
	 * Whether a post has a block that fills itself with writing kept elsewhere.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id The post.
	 * @return bool
	 */
	private function shows_other_writing( int $post_id ): bool {
		$post = \get_post( $post_id );
		if ( null === $post ) {
			return false;
		}

		foreach ( [ 'core/block', 'core/query', 'core/latest-posts', 'core/latest-comments', 'core/comments', 'core/page-list', 'core/rss' ] as $block ) {
			if ( \has_block( $block, $post ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Run a tool's body, with no checks.
	 *
	 * Reached only as the execute callback of the tool's ability. Core has checked the
	 * permission and the input by then, and execute() has run the gate for chat calls.
	 * Do not call it from anywhere else: it would skip every check.
	 *
	 * @since 2.5.0
	 * @param string              $tool_name Tool name.
	 * @param array<string,mixed> $args      Cleaned arguments.
	 * @param int                 $user_id   WordPress user the call runs as.
	 * @param string              $surface   Plugin screen of the chat turn, or ''.
	 * @return array<string,mixed>
	 */
	public function run( string $tool_name, array $args, int $user_id, string $surface = '' ): array {
		if ( null === ToolCall::current_context() ) {
			return [ 'error' => \__( 'This can only be used from Plume\'s chat.', 'plume' ) ];
		}

		$bodies = [
			'get_recent_posts'    => [ $this, 'get_recent_posts' ],
			'get_post_content'    => [ $this, 'get_post_content' ],
			'search_posts'        => [ $this, 'search_posts' ],
			'get_pages'           => [ $this, 'get_pages' ],
			'get_site_info'       => [ $this, 'get_site_info' ],
			// Only SEO makes a nested AI request, so only it needs the chat's surface.
			'generate_seo_meta'   => fn( array $args, int $user_id ): array => $this->generate_seo_meta( $args, $user_id, $surface ),
			'plan_post'           => [ $this, 'plan_post' ],
			'plan_update'         => [ $this, 'plan_update' ],
			'submit_post_content' => [ $this, 'submit_post_content' ],
			'plan_page'           => [ new PageTools(), 'plan' ],
			'find_pictures'       => [ new PageTools(), 'pictures' ],
		];
		// Abilities only: chat is not offered these, see ToolAbilities::page_registrations().
		$bodies += [
			PageChangeTools::READ    => [ PageChangeTools::class, 'read' ],
			PageChangeTools::PROPOSE => [ PageChangeTools::class, 'propose' ],
			OutsideSuggestion::CHECK => [ OutsideSuggestion::class, 'check' ],
			PageDesigner::ABILITY    => [ PageDesigner::class, 'call' ],
		];

		if ( ! isset( $bodies[ $tool_name ] ) ) {
			return [ 'error' => \__( 'Unknown tool.', 'plume' ) ];
		}

		return ( $bodies[ $tool_name ] )( $args, $user_id );
	}

	// -------------------------------------------------------------------------
	// Tool implementations
	// -------------------------------------------------------------------------

	/**
	 * Retrieve a list of recent posts.
	 *
	 * @since 1.0.0
	 * @since 1.14.0 Results are filtered per post with read_post.
	 * @param array $args    Tool arguments from the AI provider.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array
	 */
	private function get_recent_posts( array $args, int $user_id ): array {
		$post_type = \sanitize_key( $args['post_type'] ?? 'post' );
		if ( ! \in_array( $post_type, $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => PostWriter::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		$count  = min( max( 1, (int) ( $args['count'] ?? 5 ) ), 20 );
		$status = \sanitize_key( $args['status'] ?? 'publish' );

		$query = new \WP_Query(
			[
				'post_type'      => $post_type,
				'posts_per_page' => $count,
				'post_status'    => $status,
				'fields'         => 'all',
				'no_found_rows'  => true,
			]
		);

		$posts = [];
		foreach ( $query->posts as $post ) {
			if ( ! $this->user_can_read( $user_id, $post ) ) {
				continue;
			}
			$posts[] = [
				'id'        => $post->ID,
				'title'     => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'status'    => $post->post_status,
				'date'      => $post->post_date,
				'excerpt'   => \wp_trim_words( \wp_strip_all_tags( ! empty( $post->post_excerpt ) ? $post->post_excerpt : $post->post_content ), 100 ),
				'permalink' => \get_permalink( $post->ID ),
			];
		}
		\wp_reset_postdata();

		return [ 'posts' => $posts ];
	}

	/**
	 * Retrieve the full content of a single post or page.
	 *
	 * @since 1.0.0
	 * @since 1.14.0 Access is decided by read_post (and edit_post for password-protected posts).
	 * @since NEXT_VERSION With `for_edit`, returns the stored content as numbered blocks and a
	 *                     `base_version`; this needs edit_post.
	 * @param array $args    Tool arguments from the AI provider.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array
	 */
	private function get_post_content( array $args, int $user_id ): array {
		$post_id = \absint( $args['post_id'] ?? 0 );
		if ( 0 === $post_id ) {
			return [ 'error' => 'A valid post_id is required.' ];
		}

		$post = \get_post( $post_id );
		if ( null === $post ) {
			return [ 'error' => 'Post not found.' ];
		}

		if ( ! $this->user_can_read( $user_id, $post ) ) {
			return [ 'error' => 'Not authorised to read this post.' ];
		}

		// After the permission check, so a post's type is not told to someone who cannot read it.
		if ( ! \in_array( $post->post_type, $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => PostWriter::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		$can_edit       = \user_can( $user_id, 'edit_post', $post->ID );
		$refusal        = $can_edit ? LayoutGuard::refusal( $post ) : null;
		$left_to_editor = $this->leaves_to_editor( $refusal ) && $this->opens_in_editor( $post, $user_id );

		// A page chat will not rewrite is read as text either way, so its markup is not paid for.
		$for_edit = null === $refusal && ! $left_to_editor
			&& ! ( 'page' === $post->post_type && $this->is_open_document( $post->ID ) )
			&& true === filter_var( $args['for_edit'] ?? false, FILTER_VALIDATE_BOOLEAN );
		if ( $for_edit ) {
			// The stored markup holds block settings, shortcodes and comments, which the right to read does not cover.
			if ( ! $can_edit ) {
				return [ 'error' => \__( 'Insufficient permissions to edit this post.', 'plume' ) ];
			}
			$numbered = ( new PostBlocks() )->numbered( $post->post_content );
			if ( isset( $numbered['error'] ) ) {
				return $numbered;
			}
			$content = $numbered['content'];
		} else {
			$content = \wp_strip_all_tags( \apply_filters( 'the_content', $post->post_content ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		}

		$result = [
			'id'        => $post->ID,
			'title'     => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'content'   => $content,
			'status'    => $post->post_status,
			'date'      => $post->post_date,
			'permalink' => \get_permalink( $post->ID ),
		];
		if ( $for_edit ) {
			$result['base_version'] = self::read_version( $post );
		}

		// Said on reading, so the model does not spend credits writing a body that would be refused or not used.
		if ( $left_to_editor ) {
			$result['editing_note'] = $this->page_note( $post, $user_id );
		} elseif ( null !== $refusal ) {
			// The surrounding instructions are model-facing and must stay in English; only the refusal reason is translated.
			$result['editing_note'] = 'Chat cannot change this one. ' . $refusal . ' Do not call plan_update for it. If the user asks for a change, tell them this in plain words and do not write out a new version.';
		}

		if ( $this->is_open_document( $post->ID ) ) {
			$result['editing_note'] = 'page' === $post->post_type
				? 'This page is open in the editor beside this chat. If the user asks for a change to its words or blocks, call plan_update for it with a short description in changes and content and base_version set to empty strings: the change is then made on the page. Do not write out a new version.' . PageEditing::chat_rules( $post, $user_id )
				: 'This post is open in the editor beside this chat. If the user asks for a change to its words or blocks, call plan_update for it with a short description in changes and content and base_version set to empty strings: the change is then made in the post. Do not write out a new version.';
		}

		return $result;
	}

	/**
	 * Whether plan_update would only hand the change to an editor, and store no plan.
	 *
	 * @since NEXT_VERSION
	 * @param array $args    Arguments of the call.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return bool
	 */
	public function opens_page( array $args, int $user_id ): bool {
		$post_id = \absint( $args['post_id'] ?? 0 );
		$post    = $post_id > 0 ? \get_post( $post_id ) : null;

		return null !== $post && ( $this->is_change_in_post( $args, $user_id ) || ( ElementorPage::uses( $post ) && $this->opens_in_editor( $post, $user_id ) ) );
	}

	/**
	 * Whether this is the post or page open beside the chat, where changes are made in the editor.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post or page.
	 * @return bool
	 */
	public function is_open_document( int $post_id ): bool {
		return $this->changes_post > 0 && $post_id === $this->changes_post;
	}

	/**
	 * The title a call asks for, '' when it keeps the one the post has.
	 *
	 * The model is made to send `new_title`, so it may send the current title back.
	 *
	 * @since NEXT_VERSION
	 * @param array $args Arguments of the call.
	 * @return string
	 */
	private static function new_title( array $args ): string {
		$title = \sanitize_text_field( (string) ( $args['new_title'] ?? '' ) );
		$post  = '' === $title ? null : \get_post( \absint( $args['post_id'] ?? 0 ) );

		// Both sides cleaned the same way, or a title with a double space would count as a rename.
		return $post && \sanitize_text_field( \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) === $title ? '' : $title;
	}

	/**
	 * Whether a call asks for a new title, status or other field.
	 *
	 * @since NEXT_VERSION
	 * @param array $args Arguments of the call.
	 * @return bool
	 */
	private static function changes_fields( array $args ): bool {
		return '' !== self::new_title( $args )
			|| '' !== (string) ( $args['status'] ?? '' )
			|| ! empty( $args['meta_fields'] );
	}

	/**
	 * Whether a call asks only for a change to the words or blocks of the open post or page.
	 *
	 * For a post, a new title, status or other field is left to the plan and its card, as before.
	 *
	 * @since NEXT_VERSION
	 * @param array $args    Arguments of the call.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return bool
	 */
	private function is_change_in_post( array $args, int $user_id ): bool {
		return $this->is_open_document( \absint( $args['post_id'] ?? 0 ) )
			&& \get_current_user_id() === $user_id
			&& ! self::changes_fields( $args );
	}

	/**
	 * Whether a change to this page can be offered in the page editor instead.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post    Page.
	 * @param int      $user_id WordPress user ID performing the call.
	 * @return bool
	 */
	private function opens_in_editor( \WP_Post $post, int $user_id ): bool {
		return \get_current_user_id() === $user_id && ( PageEditing::offers( $post->ID ) || ElementorPage::offers( $post->ID ) );
	}

	/**
	 * Whether this call may not write a new body for a page that has its own editor: the body
	 * would replace a design, or a person asked in chat or another AI app asks. Used on reading
	 * and on planning, so the two agree.
	 *
	 * @since NEXT_VERSION
	 * @param string|null $refusal Result of LayoutGuard::refusal(), or null when the user cannot edit.
	 * @return bool
	 */
	private function leaves_to_editor( ?string $refusal ): bool {
		return null !== $refusal || $this->outside || self::from_chat();
	}

	/**
	 * Whether the call carries what a person typed in the chat. Background runs and other software do not.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	private static function from_chat(): bool {
		return '' !== ToolCall::request();
	}

	/**
	 * What the model is told on reading a page that is changed as a page. In English, as all it is told.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post    Page.
	 * @param int      $user_id WordPress user ID performing the call.
	 * @return string
	 */
	private function page_note( \WP_Post $post, int $user_id ): string {
		if ( $this->outside ) {
			return self::OUTSIDE_PAGE_NOTE;
		}

		// Empty content, so no page is written only to be thrown away.
		$note = 'This page is not changed with this tool. If the user asks for a change to it, call plan_update for it with a short description in changes and content and base_version set to empty strings: they are then offered the change to check, or a way to make it in the page\'s own editor. Do not write out a new version.';
		if ( ! self::from_chat() || ! PageEditing::offers( $post->ID ) ) {
			return $note;
		}
		$note .= ' When only words change, also send word_changes in that call: each old piece of text, copied exactly from the page, and its new text.';

		return $note . PageEditing::chat_rules( $post, $user_id );
	}

	/**
	 * Search for posts matching a keyword query.
	 *
	 * @since 1.0.0
	 * @since 1.14.0 Results are filtered per post with read_post.
	 * @param array $args    Tool arguments from the AI provider.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array
	 */
	private function search_posts( array $args, int $user_id ): array {
		$post_type = \sanitize_key( $args['post_type'] ?? 'post' );
		if ( ! \in_array( $post_type, $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => PostWriter::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		$search_query = \sanitize_text_field( $args['query'] ?? '' );
		if ( '' === $search_query ) {
			return [ 'error' => 'A search query is required.' ];
		}

		$count = min( max( 1, (int) ( $args['count'] ?? 5 ) ), 20 );

		$query = new \WP_Query(
			[
				's'              => $search_query,
				'post_type'      => $post_type,
				'posts_per_page' => $count,
				'no_found_rows'  => true,
			]
		);

		$posts = [];
		foreach ( $query->posts as $post ) {
			if ( ! $this->user_can_read( $user_id, $post ) ) {
				continue;
			}
			$posts[] = [
				'id'        => $post->ID,
				'title'     => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'excerpt'   => \wp_trim_words( \wp_strip_all_tags( ! empty( $post->post_excerpt ) ? $post->post_excerpt : $post->post_content ), 50 ),
				'status'    => $post->post_status,
				'permalink' => \get_permalink( $post->ID ),
			];
		}
		\wp_reset_postdata();

		return [ 'posts' => $posts ];
	}

	/**
	 * Retrieve the published pages, and apart from them the unpublished ones the person may read.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Unpublished pages are listed too, without a link.
	 * @param array $args    Tool arguments from the AI provider.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array
	 */
	private function get_pages( array $args, int $user_id ): array {
		if ( ! \in_array( 'page', $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => PostWriter::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		$count = min( max( 1, (int) ( $args['count'] ?? 10 ) ), 20 );

		$query = new \WP_Query(
			[
				'post_type'      => 'page',
				'posts_per_page' => $count,
				'post_status'    => 'publish',
				'no_found_rows'  => true,
			]
		);

		$pages = [];
		foreach ( $query->posts as $post ) {
			$pages[] = [
				'id'        => $post->ID,
				'title'     => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'slug'      => $post->post_name,
				'status'    => $post->post_status,
				'permalink' => \get_permalink( $post->ID ),
			];
		}
		// A draft has no address to give out, so it is listed on its own for finding it by name:
		// the 20 changed last, whatever number of published pages was asked for.
		$query = new \WP_Query(
			[
				'post_type'      => 'page',
				'posts_per_page' => 20,
				'post_status'    => [ 'draft', 'pending', 'future', 'private' ],
				'orderby'        => 'modified',
				'no_found_rows'  => true,
			] + ( \user_can( $user_id, 'edit_others_pages' ) ? [] : [ 'author' => $user_id ] )
		);

		$unpublished = [];
		foreach ( $query->posts as $post ) {
			if ( ! $this->user_can_read( $user_id, $post ) ) {
				continue;
			}
			$unpublished[] = [
				'id'     => $post->ID,
				'title'  => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'status' => $post->post_status,
			];
		}
		\wp_reset_postdata();

		return [
			'pages'       => $pages,
			'unpublished' => $unpublished,
		];
	}

	/**
	 * Retrieve general site information.
	 *
	 * @since 1.0.0
	 * @param array $args    Tool arguments from the AI provider.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array
	 */
	private function get_site_info( array $args, int $user_id ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Every tool shares one call signature; the gate has already checked the user.
		return [
			'name'         => \get_bloginfo( 'name' ),
			'description'  => \get_bloginfo( 'description' ),
			'url'          => \get_bloginfo( 'url' ),
			'wp_version'   => $GLOBALS['wp_version'],
			'active_theme' => \wp_get_theme()->get( 'Name' ),
		];
	}

	/**
	 * Store a pending post-creation plan for user approval.
	 *
	 * The plan is saved as a WordPress transient keyed by user ID + plan ID so that
	 * only the owning user can execute it. Transient expires after one hour.
	 *
	 * @since 1.0.0
	 * @param array $args    Tool arguments from the AI provider.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array
	 */
	private function plan_post( array $args, int $user_id ): array {
		$plan_data = $this->build_create_plan( $args, $user_id );
		if ( isset( $plan_data['error'] ) ) {
			return $plan_data;
		}

		$requested = $this->clamp_plan_status(
			\in_array( $args['status'] ?? 'draft', [ 'draft', 'publish', 'pending' ], true ) ? $args['status'] ?? 'draft' : 'draft',
			$plan_data['post_type'],
			$user_id
		);
		$refusal   = $this->refuse_publish_if_never( $requested );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$plan_data['post_status'] = $requested;

		$meta_fields = ToolArguments::meta_fields( $args['meta_fields'] ?? null );
		if ( ! empty( $meta_fields ) ) {
			$plan_data['meta_fields'] = $meta_fields;
		}

		return $this->store_plan( $plan_data, $user_id );
	}

	/**
	 * Validate the arguments of a new post and build its plan data.
	 *
	 * One sequence shared by plan_post() and stage_prose_post(), so the two cannot drift.
	 * The status is a placeholder: each caller sets the one it is entitled to.
	 *
	 * @since 2.5.0
	 * @param array $args    Tool arguments: title, post_type, content and outline.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array ['error' => string], or the plan data (plan_type, title, outline, content, post_type, post_status).
	 */
	private function build_create_plan( array $args, int $user_id ): array {
		$title = \sanitize_text_field( $args['title'] ?? '' );
		if ( '' === $title ) {
			return [ 'error' => 'A post title is required.' ];
		}

		$post_type = \sanitize_key( $args['post_type'] ?? 'post' );
		if ( ! \in_array( $post_type, $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => PostWriter::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		if ( null === \get_post_type_object( $post_type ) ) {
			return [ 'error' => PostWriter::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		// Pages are designed, not written as one body of text, so chat makes them with plan_page.
		if ( 'page' === $post_type ) {
			$refusal = PageCreation::refusal( $user_id );
			return [
				'error'         => null === $refusal
					? 'This tool does not make pages. Call plan_page instead.'
					: PageCreation::message( $refusal ),
				'use_page_tool' => true,
			];
		}

		if ( ! ToolPermissions::may_create( $post_type, $user_id ) ) {
			return [ 'error' => 'Insufficient permissions.' ];
		}

		$content = PostSaver::validate_draft_text( $args['content'] ?? '' );
		if ( \is_wp_error( $content ) || '' === trim( $content ) ) {
			return [ 'error' => 'The full post content (content) is required.' ];
		}

		return [
			'plan_type'   => 'create',
			'title'       => $title,
			'outline'     => \sanitize_textarea_field( $args['outline'] ?? '' ),
			'content'     => $content,
			'post_type'   => $post_type,
			'post_status' => 'draft',
		];
	}

	/**
	 * Stage a post the model wrote as plain chat text, as a draft plan that waits on the card.
	 *
	 * Used by the chat's terminal state guard when a post arrived as prose instead of a plan_post
	 * call. It persists the plan and never reaches the permission list auto apply, because the plan
	 * comes from a guess about the reply, not from a deliberate tool call. The status is always draft.
	 *
	 * @since 2.5.0
	 * @param string $title     Post title.
	 * @param string $markdown  Post body as Markdown.
	 * @param string $post_type Post type the user asked for.
	 * @param int    $user_id   WordPress user ID who owns the plan.
	 * @return array|null The pending plan, or null when plan_post is unavailable or the user may not create it.
	 */
	public function stage_prose_post( string $title, string $markdown, string $post_type, int $user_id ): ?array {
		if ( ! $this->registry->is_available( 'plan_post' ) ) {
			return null;
		}

		$plan_data = $this->build_create_plan(
			[
				'title'     => $title,
				'post_type' => $post_type,
				'content'   => $markdown,
			],
			$user_id
		);
		if ( isset( $plan_data['error'] ) ) {
			return null;
		}

		$plan_data['post_status'] = 'draft';

		return $this->persist_plan( $plan_data, $user_id );
	}

	/**
	 * Propose an update to an existing post, with its full new body, in one call.
	 *
	 * The analysis, the summary for the card and the whole body arrive together, as they do for
	 * plan_post. An earlier shape split the body into a second call so it would not share an
	 * output budget with the short fields, but that saved only about 150 words, and the limit that
	 * matters is the cap on the whole reply, which is the same either way (#1403).
	 *
	 * @since NEXT_VERSION Needs the `base_version` of the read it builds on, and takes keep lines.
	 * @since 2.5.0 Carries the new body itself; the staged draft and the second call are gone.
	 * @since 1.12.0 Removed new_content; staged a draft instead of the final plan.
	 * @since 1.0.0
	 * @param array $args    Tool arguments from the AI provider.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array
	 */
	private function plan_update( array $args, int $user_id ): array {
		$plan_data = $this->build_update_plan( $args, $user_id, true );
		if ( isset( $plan_data['error'] ) ) {
			return $plan_data;
		}

		return $this->store_plan( $plan_data, $user_id );
	}

	/**
	 * Propose a complete new body for an existing post, for callers that have no summary to give.
	 *
	 * Reached by background runs and other software through the ability. Chat edits use
	 * plan_update, which carries the body itself. The summary shown on the card is optional here.
	 *
	 * @since 2.5.0 Stands alone; it no longer completes a staged plan_update.
	 * @since 1.12.0
	 * @param array $args    Tool arguments from the AI provider.
	 * @param int   $user_id WordPress user ID performing the call.
	 * @return array
	 */
	private function submit_post_content( array $args, int $user_id ): array {
		$plan_data = $this->build_update_plan( $args, $user_id, false );
		if ( isset( $plan_data['error'] ) ) {
			return $plan_data;
		}

		return $this->store_plan( $plan_data, $user_id );
	}

	/**
	 * Validate the arguments of a post update and build its plan data.
	 *
	 * One sequence shared by plan_update() and submit_post_content(), so the two cannot drift.
	 *
	 * A model editing from the chat must have read the post it rewrites, so plan_update also
	 * needs a description of the changes, the version of that read, and may keep blocks by
	 * number. Callers of submit_post_content() already know the post.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Checks `base_version` and rebuilds the body for plan_update.
	 * @param array $args      Tool arguments: post_id, changes, content, base_version (plan_update), and optionally new_title, status and meta_fields.
	 * @param int   $user_id   WordPress user ID performing the call.
	 * @param bool  $from_read Whether this is plan_update, built on a read for an edit.
	 * @return array ['error' => string], or the plan data (plan_type, post_id, post_type, base_hash, changes, new_content, post_status and any title or meta).
	 */
	private function build_update_plan( array $args, int $user_id, bool $from_read ): array {
		$post_id = \absint( $args['post_id'] ?? 0 );
		if ( 0 === $post_id ) {
			return [ 'error' => 'A valid post_id is required.' ];
		}

		if ( ! \user_can( $user_id, 'edit_post', $post_id ) ) {
			return [ 'error' => 'Insufficient permissions to edit this post.' ];
		}

		$post = \get_post( $post_id );
		if ( null === $post || 'revision' === $post->post_type ) {
			return [ 'error' => 'Post not found.' ];
		}

		// Refused here too, so the model is told and no approval card appears.
		if ( ! \in_array( $post->post_type, $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => PostWriter::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		// The open page has no plan card, so its fields are left to the editor and nothing is paid for.
		if ( 'page' === $post->post_type && $this->is_open_document( $post->ID ) && self::changes_fields( $args ) ) {
			return [ 'error' => 'The title, status and custom fields of this page are changed in the editor\'s own fields, not from chat. Nothing was changed. Tell the user that. If they also asked for other changes to the page, call plan_update again for those only.' ];
		}

		// The open document: the editor makes the change from what is on screen, so no new body is written.
		// Only plan_update asks for a description, and only it is sent there.
		if ( $from_read && $this->is_change_in_post( $args, $user_id ) ) {
			return [
				'error'   => 'This is changed in the editor, not rewritten.',
				'status'  => 'open_page',
				'post_id' => $post->ID,
				'title'   => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			];
		}

		// The new body would replace a designed one. No card appears, so nothing can be approved.
		$layout_refusal = LayoutGuard::refusal( $post );
		// A page with its own place to be changed is never rewritten from chat, whatever the model sends.
		$opens = $this->leaves_to_editor( $layout_refusal ) && $this->opens_in_editor( $post, $user_id );
		if ( null !== $layout_refusal || $opens ) {
			// Still a refusal for any other caller. Chat reads the status and offers the page's own box.
			return [ 'error' => $layout_refusal ?? 'This page is changed as a page, not with this tool.' ] + ( $opens
				? [
					'status'  => 'open_page',
					'post_id' => $post->ID,
					'title'   => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				]
				: [] );
		}

		$changes = \sanitize_textarea_field( $args['changes'] ?? '' );
		if ( '' === $changes && $from_read ) {
			return [ 'error' => 'A description of changes is required.' ];
		}

		if ( $from_read && self::read_version( $post ) !== (string) ( $args['base_version'] ?? '' ) ) {
			return [ 'error' => \__( 'This post has changed since it was read, or was not read for editing. Call get_post_content again with for_edit true and build the change on that.', 'plume' ) ];
		}

		$new_content = PostSaver::validate_draft_text( $args['content'] ?? '' );
		if ( $from_read && ! \is_wp_error( $new_content ) && '' !== trim( $new_content ) ) {
			// Puts the blocks the model keeps back in. Nothing is filtered here: saving does that.
			$rebuilt = ( new PostBlocks() )->rebuild( $new_content, $post->post_content );
			if ( isset( $rebuilt['error'] ) ) {
				return $rebuilt;
			}
			$new_content = $rebuilt['content'];
		}
		if ( \is_wp_error( $new_content ) || '' === trim( $new_content ) ) {
			return [ 'error' => 'The full updated post content (content) is required.' ];
		}

		if ( '' === $changes ) {
			$changes = \__( 'Updated the post content.', 'plume' );
		}

		$requested = $this->clamp_plan_status(
			\in_array( $args['status'] ?? '', [ 'draft', 'publish', 'pending' ], true ) ? $args['status'] : '',
			$post->post_type,
			$user_id
		);
		$refusal   = $this->refuse_publish_if_never( $requested );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$plan_data = [
			'plan_type'   => 'update',
			'post_id'     => $post_id,
			'post_type'   => $post->post_type,
			// The version of the post the rewrite is built on. Approval refuses the plan if the post has changed since.
			'base_hash'   => self::post_version( $post ),
			'changes'     => $changes,
			'new_content' => $new_content,
			'post_status' => $requested,
		];

		$new_title = self::new_title( $args );
		if ( '' !== $new_title ) {
			$plan_data['new_title'] = $new_title;
		}

		$meta_fields = ToolArguments::meta_fields( $args['meta_fields'] ?? null );
		if ( ! empty( $meta_fields ) ) {
			$plan_data['meta_fields'] = $meta_fields;
		}

		return $plan_data;
	}

	/**
	 * Reduce a proposed publish status to 'pending' for users who cannot publish.
	 *
	 * Keeps the AI from proposing a plan the user would only be refused on when they
	 * confirm it: a Contributor holds edit_posts but not publish_posts, so the plan is
	 * staged as 'pending' (pending review) instead. PostWriter and the plan-execution
	 * permission callback still refuse an unauthorised publish outright — this only
	 * shapes what gets proposed.
	 *
	 * @since 1.13.2
	 * @param string $status    Requested status: draft, publish, pending, or '' (unchanged).
	 * @param string $post_type Post type the plan targets.
	 * @param int    $user_id   WordPress user ID the plan is staged for.
	 * @return string Status the user is actually allowed to request.
	 */
	private function clamp_plan_status( string $status, string $post_type, int $user_id ): string {
		if ( 'publish' !== $status ) {
			return $status;
		}

		return ToolPermissions::may_publish( $post_type, $user_id ) ? 'publish' : 'pending';
	}

	/**
	 * Whether a user may read a post's content through the chat tools.
	 *
	 * Delegates to core's read_post meta capability, which resolves the post
	 * type's own capabilities for drafts, pending and private posts. An explicit
	 * post_status in WP_Query skips those checks, so list tools must call this
	 * per result. Password-protected content stays hidden from anyone who
	 * could not edit the post, matching the REST API.
	 *
	 * @since 1.14.0
	 * @param int      $user_id WordPress user ID performing the call.
	 * @param \WP_Post $post    Post to check.
	 * @return bool
	 */
	private function user_can_read( int $user_id, \WP_Post $post ): bool {
		if ( ! \user_can( $user_id, 'read_post', $post->ID ) ) {
			return false;
		}

		if ( ! empty( $post->post_password ) && ! \user_can( $user_id, 'edit_post', $post->ID ) ) {
			return false;
		}

		return true;
	}

	/**
	 * A fingerprint of what an update plan would overwrite: the post's title and body.
	 *
	 * @since 2.4.0
	 * @param \WP_Post|object $post The post (a WP_Post, or any object with post_title and post_content).
	 * @return string
	 */
	public static function post_version( object $post ): string {
		return \md5( $post->post_title . "\0" . $post->post_content );
	}

	/**
	 * The short form of a post's version that a read for an edit gives out.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post|object $post The post.
	 * @return string
	 */
	public static function read_version( object $post ): string {
		return substr( self::post_version( $post ), 0, self::READ_VERSION_LENGTH );
	}

	/**
	 * Returns the WordPress transient key for a user-scoped plan.
	 *
	 * Centralised here so ToolExecutor and PlansRestController always use the same format.
	 *
	 * @since 1.9.0
	 * @param int    $user_id WordPress user ID who owns the plan.
	 * @param string $plan_id Plan identifier (8-character UUID fragment).
	 * @return string
	 */
	public static function plan_transient_key( int $user_id, string $plan_id ): string {
		return "plume_plan_{$user_id}_{$plan_id}";
	}

	/**
	 * Persist a plan as a user-scoped transient and return the populated data array.
	 *
	 * When the site's permission list says the assistant may make this kind of change
	 * without asking, the plan is applied at once and the result has status 'applied'.
	 *
	 * @since 1.0.0
	 * @since 2.5.0 Applies the plan itself when the permission list allows it.
	 * @since 2.6.0 An applied change carries `not_saved`, a sentence naming the
	 *                     fields that were left out.
	 * @since NEXT_VERSION The change waits on the card once the model has read someone else's writing.
	 * @since NEXT_VERSION An applied update carries `revisions`, as PostWriter::update() returns them.
	 * @param array $data    Plan fields (must not include 'id' or 'status').
	 * @param int   $user_id WordPress user ID who owns the plan.
	 * @return array Plan data including generated 'id' and 'status' => 'pending_approval', or the applied change with 'status' => 'applied'.
	 */
	private function store_plan( array $data, int $user_id ): array {
		$data = $this->persist_plan( $data, $user_id );
		$id   = $data['id'];

		if ( ToolPermissions::MODE_ALLOW !== ToolPermissions::decide( $data ) ) {
			return $data;
		}

		if ( $this->read_others ) {
			// The list already allows this change, so "Always allow" would change nothing.
			$data['can_always_allow'] = false;
			\set_transient( self::plan_transient_key( $user_id, $id ), $data, self::plan_lifetime( $data ) );
			return $data;
		}

		// The site owner has let the assistant apply this kind of change itself. It goes through
		// the same code as the approval button, so the same checks apply. If they refuse, the plan
		// simply stays on the card for a person to decide.
		$applied = $this->plan_applier()->apply( $data, $user_id );
		if ( isset( $applied['error'] ) ) {
			return $data;
		}

		\delete_transient( self::plan_transient_key( $user_id, $id ) );

		$result = [
			'id'        => $id,
			'status'    => 'applied',
			'plan_type' => $data['plan_type'] ?? 'create',
			'post_id'   => (int) $applied['post_id'],
			'title'     => $data['new_title'] ?? $data['title'] ?? '',
		];
		if ( isset( $applied['revisions'] ) ) {
			$result['revisions'] = $applied['revisions'];
		}
		if ( ! empty( $applied['contact_changed'] ) ) {
			$result['contact_changed'] = true;
		}

		// Nobody reviewed this change and the turn ends here, so the chat adds this to the reply.
		$not_saved = PlanChanges::not_saved_message( $applied['skipped_fields'] ?? [] );
		if ( '' !== $not_saved ) {
			$result['not_saved'] = $not_saved;
		}

		return $result;
	}

	/**
	 * Write a plan to its user-scoped transient, waiting for approval, and return the populated data.
	 *
	 * Holds no reference to the permission list or the applier, so a caller that uses it
	 * cannot reach auto apply.
	 *
	 * @since 2.5.0
	 * @param array $data    Plan fields (must not include 'id' or 'status').
	 * @param int   $user_id WordPress user ID who owns the plan.
	 * @return array Plan data including generated 'id' and 'status' => 'pending_approval'.
	 */
	private function persist_plan( array $data, int $user_id ): array {
		$id             = \substr( \wp_generate_uuid4(), 0, 8 );
		$data['id']     = $id;
		$data['status'] = 'pending_approval';
		// Lets the card offer "Always allow" only to someone who may change the site's permission list.
		$data['can_always_allow'] = ! $this->outside && ToolPermissions::may_change_list( $user_id );
		if ( $this->outside ) {
			// Kept with the plan, so approving it can never switch "Always allow" on.
			$data['outside'] = true;
		}
		\set_transient( self::plan_transient_key( $user_id, $id ), $data, self::plan_lifetime( $data ) );

		return $data;
	}

	/**
	 * Whether a plan is a new post waiting to be saved.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan Stored plan.
	 * @return bool
	 */
	public static function is_post_draft( array $plan ): bool {
		return 'create' === ( $plan['plan_type'] ?? '' ) && 'post' === ( $plan['post_type'] ?? 'post' );
	}

	/**
	 * How long a plan waits for review.
	 *
	 * A new post shown beside the chat looks as if it will stay, so it is kept for a week.
	 * Every other plan, and every plan where that view is switched off, is kept for an hour.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan Stored plan.
	 * @return int Seconds.
	 */
	public static function plan_lifetime( array $plan ): int {
		return self::is_post_draft( $plan ) && DraftPage::enabled() ? 7 * DAY_IN_SECONDS : HOUR_IN_SECONDS;
	}

	/**
	 * Refuse a plan that would publish or schedule while the site's permission list says never.
	 *
	 * The tool stays available for drafts, so this is checked per call, on the status the model asked for.
	 *
	 * @since 2.5.0
	 * @param string $status Status the plan would leave the post in, or '' when unchanged.
	 * @return array|null ['error' => string] to hand back to the model, or null when the status is fine.
	 */
	private function refuse_publish_if_never( string $status ): ?array {
		if ( ToolPermissions::publishing_is_off( $status ) ) {
			return [ 'error' => \__( 'The site owner has switched off publishing and scheduling from chat. Propose it as a draft instead and tell the user it can be published from the editor.', 'plume' ) ];
		}
		return null;
	}

	/**
	 * The applier that turns a plan into a change, built on first use.
	 *
	 * @since 2.5.0
	 * @return PlanApplier
	 */
	private function plan_applier(): PlanApplier {
		$this->applier ??= new PlanApplier( new PostWriter( $this->registry ) );
		return $this->applier;
	}

	/**
	 * Stage generated SEO details as a plan a person approves on the chat card.
	 *
	 * Never goes through store_plan(): that decides whether a post change may be applied at
	 * once from the create and update modes, and the caller has already decided that these
	 * SEO details wait for a person.
	 *
	 * @since 2.5.0
	 * @param object              $post     Post the details are for (a WP_Post).
	 * @param array<string,mixed> $seo_data Result of SeoModule::generate_for_post().
	 * @param int                 $user_id  WordPress user ID who owns the plan.
	 * @param bool                $can_always_allow Whether the card offers "Always allow"; since NEXT_VERSION.
	 * @return array<string,mixed> The plan, with status 'pending_approval'.
	 */
	private function stage_seo_plan( object $post, array $seo_data, int $user_id, bool $can_always_allow ): array {
		$id         = \substr( \wp_generate_uuid4(), 0, 8 );
		$seo_fields = [];
		foreach ( ToolPermissions::SEO_FIELDS as $f ) {
			$seo_fields[ $f ] = (string) ( $seo_data[ $f ] ?? '' );
		}
		$plan = [
			'id'               => $id,
			'status'           => 'pending_approval',
			'plan_type'        => 'seo',
			'post_id'          => $post->ID,
			'post_type'        => $post->post_type,
			'post_title'       => $post->post_title,
			...$seo_fields,
			// Lets the card offer "Always allow" only where it would change something.
			'can_always_allow' => $can_always_allow,
		];
		// The fingerprint stays on the stored plan: what is returned here goes to the model.
		\set_transient( self::plan_transient_key( $user_id, $id ), $plan + [ 'seen_state' => PlanApplier::seo_state( $post ) ], HOUR_IN_SECONDS );

		return $plan;
	}

	/**
	 * Generate and apply SEO metadata for a post.
	 *
	 * Available to every tier — calls the AI provider and applies metadata
	 * automatically regardless of tier. Credit enforcement happens entirely on
	 * the Worker side (it rejects exhausted requests), not via a local gate here.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Accepts `$surface`; returns an error while the SEO module is disabled.
	 * @since 2.5.0 Stages the metadata for approval instead of applying it when the site's permission list says to ask.
	 * @since 2.4.0 Accepts the `describe_image` argument; the result adds `skipped`
	 *                     (fields not saved, with a reason code) and `alt_text_source`. No longer
	 *                     adds the token count to the local credit counter.
	 * @param array<string,mixed> $args    Tool arguments from the AI provider.
	 * @param int                 $user_id WordPress user ID performing the call.
	 * @param string              $surface Plugin screen of the chat turn, passed to the SEO request.
	 * @return array<string,mixed>
	 */
	private function generate_seo_meta( array $args, int $user_id, string $surface = '' ): array {
		// ToolRegistry stops offering the tool while SEO is off, but a model can still
		// name it (e.g. from earlier turns), so this is the gate that holds.
		if ( ! ( new \Plume\Core\ModuleRegistry() )->is_enabled( 'seo' ) ) {
			return [ 'error' => __( 'The SEO module is turned off.', 'plume' ) ];
		}

		$post_id = \absint( $args['post_id'] ?? 0 );
		if ( 0 === $post_id ) {
			return [ 'error' => __( 'A valid post_id is required.', 'plume' ) ];
		}

		$post = \get_post( $post_id );
		if ( null === $post ) {
			return [ 'error' => __( 'Post not found.', 'plume' ) ];
		}

		if ( ! \user_can( $user_id, 'edit_post', $post_id ) ) {
			return [ 'error' => __( 'Insufficient permissions.', 'plume' ) ];
		}

		// Before the paid AI call below.
		if ( ! \in_array( $post->post_type, $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => PostWriter::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		// The image is sent only when the user asked for its alt text, so Chat stays text-only otherwise.
		$describe_image = true === filter_var( $args['describe_image'] ?? false, FILTER_VALIDATE_BOOLEAN );

		$seo_data = \Plume\Modules\Seo\SeoModule::generate_for_post( $post_id, $user_id, $surface, $describe_image );
		if ( \is_wp_error( $seo_data ) ) {
			return [ 'error' => $seo_data->get_error_message() ];
		}

		// The site asks before SEO details are written, or they come from someone else's writing:
		// stage them for approval instead. The generation above has been paid for either way,
		// because the proposal needs its text.
		$asks = ToolPermissions::MODE_ASK === ToolPermissions::mode( ToolPermissions::SEO_META );
		if ( $asks || $this->read_others || self::others_writing( $post, $user_id ) ) {
			return $this->stage_seo_plan( $post, $seo_data, $user_id, $asks && ToolPermissions::may_change_list( $user_id ) );
		}

		$applied = \Plume\Modules\Seo\SeoModule::apply_for_post( $post_id, $seo_data, $user_id );

		return [
			'post_id'         => $post_id,
			'meta_title'      => $seo_data['meta_title'],
			'og_description'  => $seo_data['og_description'],
			'excerpt'         => $seo_data['excerpt'],
			'alt_text'        => $seo_data['alt_text'],
			'alt_text_source' => $seo_data['alt_text_source'],
			'applied'         => $applied['updated'],
			// Lets the assistant say a field was not saved, and why, instead of implying it was.
			'skipped'         => $applied['skipped'],
			'tokens_used'     => $seo_data['tokens_used'],
		];
	}
}
