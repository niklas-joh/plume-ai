<?php
/**
 * Reads, changes and restores a designed page, with every check in one place.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\LayoutGuard;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Edits a block editor page in place.
 *
 * Everything runs as the current user, because WordPress filters what is saved according
 * to who is saving. A change goes in two steps: propose() works it out and keeps it,
 * apply() saves exactly that, or refuses. Chat may only call read() and propose(), for the
 * page the person picked, never one a model named. apply() and undo() come from a person's
 * click, over REST with a nonce.
 *
 * @since NEXT_VERSION
 */
final class PageEditor {

	/**
	 * How long a proposal waits.
	 *
	 * @since NEXT_VERSION
	 */
	private const PROPOSAL_TTL = HOUR_IN_SECONDS;

	/**
	 * Length of a proposal ID, taken from a UUID.
	 *
	 * @since NEXT_VERSION
	 */
	private const PROPOSAL_ID_LENGTH = 8;

	/**
	 * Maximum template nesting depth to search for a content block.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_TEMPLATE_DEPTH = 5;

	/**
	 * Fields of a post, besides its body, that are filtered again on every save.
	 *
	 * @since NEXT_VERSION
	 */
	private const RESAVED_FIELDS = [ 'post_title', 'post_excerpt', 'post_content_filtered' ];

	/**
	 * Inject the registry that says which post types are allowed.
	 *
	 * @since NEXT_VERSION
	 * @param ToolRegistry $registry Tool registry.
	 */
	public function __construct( private ToolRegistry $registry ) {}

	/**
	 * A new editor wired to the default tool registry.
	 *
	 * @since NEXT_VERSION
	 * @return self
	 */
	public static function make(): self {
		return new self( new ToolRegistry() );
	}

	/**
	 * A page as numbered parts.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return array{post_id: int, title: string, version: string, parts: array<int, array<string, mixed>>}|\WP_Error
	 */
	public function read( int $post_id ): array|\WP_Error {
		$post = $this->editable( $post_id );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}

		$tree = BlockTree::parse( $post->post_content );
		if ( null === $tree ) {
			return $this->refuse( 'plume_page_broken', \__( 'This page\'s blocks are not complete, so it cannot be changed safely. Open it in the block editor first.', 'plume' ) );
		}

		return [
			'post_id' => $post->ID,
			'title'   => self::decode_title( $post->post_title ),
			'version' => ToolExecutor::post_version( $post ),
			'parts'   => array_values( array_map( [ PageParts::class, 'describe' ], PageParts::of( $post->post_content, $tree, $this->is_template_locked( $post ) ) ) ),
		];
	}

	/**
	 * Work out a change and keep it for the person to approve. Nothing is saved to the page.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param array  $changes Changes, as PageChanges takes them.
	 * @param string $version Version the changes were worked out from, as read() gave it.
	 * @return array{id: string, post_id: int, changes: array, content: string}|\WP_Error `content` is the page as it would be.
	 */
	public function propose( int $post_id, array $changes, string $version ): array|\WP_Error {
		$post = $this->editable( $post_id );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}
		$refusal = $this->may_change();
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( ToolExecutor::post_version( $post ) !== $version ) {
			return $this->changed_meanwhile();
		}

		$result = PageChanges::apply( $post->post_content, $changes, $this->is_template_locked( $post ) );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		// Said now, so nobody reviews a change that could not be saved, or one they could not undo.
		$refusal = $this->would_alter( $post, $post->post_content ) ?? $this->would_alter( $post, $result['content'] );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$id = \substr( \wp_generate_uuid4(), 0, self::PROPOSAL_ID_LENGTH );
		\set_transient(
			$this->proposal_key( $id ),
			[
				'post_id'     => $post->ID,
				'version'     => $version,
				'changes'     => $changes,
				'result_hash' => md5( $result['content'] ),
			],
			self::PROPOSAL_TTL
		);

		return [
			'id'      => $id,
			'post_id' => $post->ID,
			'changes' => $result['changes'],
			'content' => $result['content'],
		];
	}

	/**
	 * Save a proposed change, after checking that nothing it was based on has moved.
	 *
	 * @since NEXT_VERSION
	 * @param string $proposal_id ID from propose(), made by the current user.
	 * @return array{post_id: int, copy_id: string}|\WP_Error `copy_id` is what undo() takes.
	 */
	public function apply( string $proposal_id ): array|\WP_Error {
		$view = $this->view( $proposal_id );
		if ( \is_wp_error( $view ) ) {
			return $view;
		}
		$post    = $view['post'];
		$refusal = $this->locked_by_someone( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$copy = BeforeCopies::add( $post->ID, $post->post_content, $view['content'] );
		if ( null === $copy ) {
			return $this->refuse( 'plume_page_no_copy', \__( 'A copy of the page could not be kept, so nothing was changed.', 'plume' ) );
		}

		$saved = $this->save( $post, $view['content'] );
		if ( \is_wp_error( $saved ) ) {
			if ( 'plume_page_not_restored' === $saved->get_error_code() ) {
				// The copy is now the only way back, so it must still match the page.
				BeforeCopies::set_after( $post->ID, $copy, \get_post( $post->ID )->post_content );
			} else {
				BeforeCopies::delete( $post->ID, $copy );
			}
			return $saved;
		}
		BeforeCopies::prune( $post->ID );
		\delete_transient( $this->proposal_key( $proposal_id ) );

		return [
			'post_id' => $post->ID,
			'copy_id' => $copy['id'],
		];
	}

	/**
	 * A waiting proposal, worked out again from the page as it is now. Nothing is saved.
	 *
	 * @since NEXT_VERSION
	 * @param string $proposal_id ID from propose(), made by the current user.
	 * @return array{post: \WP_Post, content: string, changes: array}|\WP_Error `content` is the page as it would be.
	 */
	public function view( string $proposal_id ): array|\WP_Error {
		$proposal = \get_transient( $this->proposal_key( $proposal_id ) );
		if ( ! \is_array( $proposal ) ) {
			return $this->refuse( 'plume_page_no_proposal', \__( 'That proposal has expired or has already been used. Please ask again.', 'plume' ), 404 );
		}

		$post = $this->editable( (int) $proposal['post_id'] );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}
		$refusal = $this->may_change();
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( ToolExecutor::post_version( $post ) !== $proposal['version'] ) {
			return $this->changed_meanwhile();
		}

		$result = PageChanges::apply( $post->post_content, $proposal['changes'], $this->is_template_locked( $post ) );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		// A picture's file, say, may have changed since the person looked.
		if ( md5( $result['content'] ) !== $proposal['result_hash'] ) {
			return $this->changed_meanwhile();
		}
		$refusal = $this->would_alter( $post, $post->post_content ) ?? $this->would_alter( $post, $result['content'] );
		if ( null !== $refusal ) {
			return $refusal;
		}

		return [
			'post'    => $post,
			'content' => $result['content'],
			'changes' => $result['changes'],
		];
	}

	/**
	 * The card of a change that still waits, or null when it is gone.
	 *
	 * @since NEXT_VERSION
	 * @param string $proposal_id ID from propose(), made by the current user.
	 * @return array<string, mixed>|null
	 */
	public function pending( string $proposal_id ): ?array {
		$proposal = \get_transient( $this->proposal_key( $proposal_id ) );
		if ( ! \is_array( $proposal ) || ! \current_user_can( 'edit_post', (int) $proposal['post_id'] ) ) {
			return null;
		}

		return $this->card( $proposal_id, (int) $proposal['post_id'], \count( $proposal['changes'] ) );
	}

	/**
	 * What the chat shows for a waiting change.
	 *
	 * @since NEXT_VERSION
	 * @param string $proposal_id Proposal.
	 * @param int    $post_id     Page.
	 * @param int    $changes     How many changes it holds.
	 * @return array<string, mixed>
	 */
	public function card( string $proposal_id, int $post_id, int $changes ): array {
		return [
			'id'           => $proposal_id,
			'status'       => 'pending_approval',
			'plan_type'    => 'page',
			'post_id'      => $post_id,
			'title'        => self::decode_title( (string) \get_post( $post_id )?->post_title ),
			'change_count' => $changes,
		];
	}

	/**
	 * Drop a proposal the person does not want.
	 *
	 * @since NEXT_VERSION
	 * @param string $proposal_id ID from propose(), made by the current user.
	 * @return void
	 */
	public function discard( string $proposal_id ): void {
		\delete_transient( $this->proposal_key( $proposal_id ) );
	}

	/**
	 * Whether a designed page is one that is changed part by part, by this person, now.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return bool
	 */
	public function covers( int $post_id ): bool {
		$post = $this->editable( $post_id );

		return ! \is_wp_error( $post ) && null === $this->may_change() && null !== LayoutGuard::refusal( $post );
	}

	/**
	 * What stops a change to a page now, so it can be said before any work is done.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return \WP_Error|null Null when nothing does.
	 */
	public function barrier( int $post_id ): ?\WP_Error {
		$post = $this->editable( $post_id );

		return \is_wp_error( $post ) ? $post : $this->may_change();
	}

	/**
	 * The earlier versions that are kept for a page, newest first.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return array<int, array{id: string, user_id: int, created: int, can_undo: bool}>|\WP_Error
	 */
	public function copies( int $post_id ): array|\WP_Error {
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return $this->forbidden();
		}
		$post = \get_post( $post_id );
		$hash = null === $post ? '' : md5( $post->post_content );

		return array_map(
			static fn( array $copy ): array => [
				'id'       => $copy['id'],
				'user_id'  => $copy['user_id'],
				'created'  => $copy['created'],
				'can_undo' => $copy['after_hash'] === $hash,
			],
			array_reverse( BeforeCopies::all( $post_id ) )
		);
	}

	/**
	 * Put a page back as it was before a change.
	 *
	 * Refused when the page changed after that edit, so later work is never thrown away.
	 * The settings that switch changes off do not stop it: it puts the person's own page back.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param string $copy_id ID from apply() or copies().
	 * @return array{post_id: int}|\WP_Error
	 */
	public function undo( int $post_id, string $copy_id ): array|\WP_Error {
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return $this->forbidden();
		}
		$post = \get_post( $post_id );
		if ( null === $post || 'trash' === $post->post_status ) {
			return $this->refuse( 'plume_page_not_found', \__( 'That page no longer exists.', 'plume' ) );
		}

		$matches = array_filter( BeforeCopies::all( $post_id ), static fn( array $copy ): bool => $copy['id'] === $copy_id );
		$copy    = reset( $matches );
		if ( false === $copy ) {
			return $this->refuse( 'plume_page_no_copy', \__( 'There is no earlier copy to go back to.', 'plume' ) );
		}
		if ( md5( $post->post_content ) !== $copy['after_hash'] ) {
			return $this->refuse( 'plume_page_changed', \__( 'The page was changed after this edit, so undoing it would lose that later work. You can find earlier versions in the page\'s revisions.', 'plume' ) );
		}

		$refusal = $this->locked_by_someone( $post ) ?? $this->would_alter( $post, $copy['before'] );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$saved = $this->save( $post, $copy['before'] );
		if ( \is_wp_error( $saved ) ) {
			if ( 'plume_page_not_restored' === $saved->get_error_code() ) {
				BeforeCopies::set_after( $post_id, $copy, \get_post( $post_id )->post_content );
			}
			return $saved;
		}
		BeforeCopies::delete( $post_id, $copy );

		return [ 'post_id' => $post_id ];
	}

	/**
	 * The page, when the current user may have it edited in place.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return \WP_Post|\WP_Error
	 */
	private function editable( int $post_id ): \WP_Post|\WP_Error {
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return $this->forbidden();
		}
		if ( ! PageEditing::is_on() ) {
			return $this->refuse( 'plume_page_switched_off', \__( 'Changing pages from chat is switched off on this site.', 'plume' ) );
		}

		$post = \get_post( $post_id );
		if ( null === $post || 'revision' === $post->post_type || 'trash' === $post->post_status ) {
			return $this->refuse( 'plume_page_not_found', \__( 'That page no longer exists.', 'plume' ) );
		}
		if ( ! \in_array( $post->post_type, $this->registry->allowed_post_types(), true ) ) {
			return $this->refuse( 'plume_page_type', \__( 'Plume is not allowed to change this kind of content. You can allow it in the Plume settings.', 'plume' ) );
		}
		$builder = LayoutGuard::page_builder( $post );
		if ( null !== $builder ) {
			return $this->refuse(
				'plume_page_builder',
				/* translators: %s: name of a page builder, such as Elementor. */
				\sprintf( \__( 'Only pages made in the WordPress editor (Gutenberg) for now. This one is built with %s, so please edit it there.', 'plume' ), $builder )
			);
		}
		if ( ! \has_blocks( $post->post_content ) ) {
			return $this->refuse( 'plume_page_no_blocks', \__( 'This page has no blocks to change one by one.', 'plume' ) );
		}
		if ( $this->is_listing_page( $post->ID ) || ! $this->template_shows_content( $post ) ) {
			return $this->refuse( 'plume_page_template', \__( 'What visitors see here comes from the theme\'s template, not from this page, so changing the page would not show. Edit it in the Site Editor.', 'plume' ) );
		}

		return $post;
	}

	/**
	 * Why the site does not let Plume change this page now.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_Error|null
	 */
	private function may_change(): ?\WP_Error {
		// The same rule as a rewrite from chat: editing a live page is an edit, not publishing.
		// Every page change waits for the person, so "Approve all" has nothing to skip here.
		if ( ! ToolPermissions::writes_are_on() || ToolPermissions::is_off( ToolPermissions::UPDATE_POST ) ) {
			return $this->refuse( 'plume_page_change_off', \__( 'Changing this page is switched off in the Plume settings.', 'plume' ) );
		}

		return null;
	}

	/**
	 * Refuse while another person has the page open in the editor.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return \WP_Error|null
	 */
	private function locked_by_someone( \WP_Post $post ): ?\WP_Error {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$holder = \wp_check_post_lock( $post->ID );
		if ( ! $holder ) {
			return null;
		}
		$user = \get_userdata( $holder );

		return $this->refuse(
			'plume_page_locked',
			/* translators: %s: a person's name. */
			\sprintf( \__( '%s is editing this page at the moment. Try again when they have finished.', 'plume' ), $user ? $user->display_name : \__( 'Someone else', 'plume' ) )
		);
	}

	/**
	 * Refuse when saving would change something nobody asked about.
	 *
	 * WordPress filters the whole body for people who may not post any HTML, and the title
	 * and excerpt are saved again too. Its filters are run here without saving, and are
	 * never removed.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post    Page.
	 * @param string   $content Content about to be saved.
	 * @return \WP_Error|null
	 */
	private function would_alter( \WP_Post $post, string $content ): ?\WP_Error {
		$fields = [ 'post_content' => $content ];
		foreach ( self::RESAVED_FIELDS as $field ) {
			$fields[ $field ] = (string) $post->$field;
		}

		foreach ( $fields as $field => $value ) {
			if ( \wp_unslash( \sanitize_post_field( $field, \wp_slash( $value ), $post->ID, 'db' ) ) !== $value ) {
				return $this->refuse( 'plume_page_would_alter', \__( 'Saving this page as you would also change parts you did not ask about, because it holds code your account may not save. Ask an administrator to make this change.', 'plume' ) );
			}
		}

		return null;
	}

	/**
	 * Save new content, and put the old back if something on the site altered it on the way in.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post    Page as it is now.
	 * @param string   $content New content.
	 * @return bool|\WP_Error True on success. `plume_page_not_restored` when the page is left altered.
	 */
	private function save( \WP_Post $post, string $content ): bool|\WP_Error {
		\wp_save_post_revision( $post->ID );

		$result = $this->write( $post->ID, $content );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		if ( \get_post( $post->ID )->post_content === $content ) {
			return true;
		}

		$this->write( $post->ID, $post->post_content );
		if ( \get_post( $post->ID )->post_content === $post->post_content ) {
			return $this->refuse( 'plume_page_altered', \__( 'Something on this site changes the page as it is saved, so it was left as it was.', 'plume' ) );
		}

		return $this->refuse( 'plume_page_not_restored', \__( 'Something on this site changed the page as it was saved, and it could not be put back. Please check the page and its revisions.', 'plume' ) );
	}

	/**
	 * Save a page's content through WordPress.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param string $content Content.
	 * @return int|\WP_Error
	 */
	private function write( int $post_id, string $content ): int|\WP_Error {
		return \wp_update_post(
			\wp_slash(
				[
					'ID'            => $post_id,
					'post_content'  => $content,
					// Empty leaves the template as it is. Naming one the theme no longer has fails after the save.
					'page_template' => '',
				]
			),
			true
		);
	}

	/**
	 * Whether the page only holds the place for a list, such as the posts or shop page.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return bool
	 */
	private function is_listing_page( int $post_id ): bool {
		if ( 'page' === \get_option( 'show_on_front' ) && (int) \get_option( 'page_for_posts' ) === $post_id ) {
			return true;
		}

		return function_exists( 'wc_get_page_id' ) && (int) \wc_get_page_id( 'shop' ) === $post_id;
	}

	/**
	 * Whether the block template for a page shows what is stored in the page.
	 *
	 * A block theme's home page, say, can be built entirely in the template. A classic
	 * theme's PHP templates cannot be looked into.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	private function template_shows_content( \WP_Post $post ): bool {
		if ( ! \current_theme_supports( 'block-templates' ) ) {
			return true;
		}

		$is_page = 'page' === $post->post_type;
		$kind    = $is_page ? 'page' : 'single-' . $post->post_type;
		$slugs   = [];
		if ( 'page' === \get_option( 'show_on_front' ) && (int) \get_option( 'page_on_front' ) === $post->ID ) {
			$slugs[] = 'front-page';
		}
		$chosen = (string) \get_page_template_slug( $post );
		if ( '' !== $chosen ) {
			$slugs[] = $chosen;
		}
		$slugs[] = "{$kind}-{$post->post_name}";
		if ( $is_page ) {
			array_push( $slugs, "page-{$post->ID}", 'page' );
		} else {
			array_push( $slugs, $kind, 'single' );
		}
		array_push( $slugs, 'singular', 'index' );

		$template = \resolve_block_template( $is_page ? 'page' : 'single', $slugs, '' );

		return null === $template || $this->has_content_block( \parse_blocks( (string) $template->content ), 0 );
	}

	/**
	 * Whether blocks, or the template parts and patterns they use, include the page's content.
	 *
	 * @since NEXT_VERSION
	 * @param array $blocks Parsed blocks.
	 * @param int   $depth  How many parts and patterns deep this is.
	 * @return bool
	 */
	private function has_content_block( array $blocks, int $depth ): bool {
		foreach ( $blocks as $block ) {
			if ( 'core/post-content' === $block['blockName'] ) {
				return true;
			}

			$inside = '';
			if ( 'core/template-part' === $block['blockName'] ) {
				$part   = \get_block_template( \get_stylesheet() . '//' . ( $block['attrs']['slug'] ?? '' ), 'wp_template_part' );
				$inside = (string) ( $part->content ?? '' );
			} elseif ( 'core/pattern' === $block['blockName'] ) {
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( (string) ( $block['attrs']['slug'] ?? '' ) );
				$inside  = (string) ( $pattern['content'] ?? '' );
			}

			$nested = '' === $inside ? $block['innerBlocks'] : \parse_blocks( $inside );
			if ( $depth < self::MAX_TEMPLATE_DEPTH && $this->has_content_block( $nested, $depth + ( '' === $inside ? 0 : 1 ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the post type locks the layout of everything of its kind.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	private function is_template_locked( \WP_Post $post ): bool {
		return ! empty( \get_post_type_object( $post->post_type )->template_lock );
	}

	/**
	 * Transient key of a proposal. It holds the user, so nobody else can apply it.
	 *
	 * @since NEXT_VERSION
	 * @param string $id Proposal ID.
	 * @return string
	 */
	private function proposal_key( string $id ): string {
		return 'plume_page_edit_' . \get_current_user_id() . '_' . \sanitize_key( $id );
	}

	/**
	 * The refusal for a page that moved on.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_Error
	 */
	private function changed_meanwhile(): \WP_Error {
		return $this->refuse( 'plume_page_changed', \__( 'The page changed since it was read. Please ask again, so the change is made to the latest version.', 'plume' ) );
	}

	/**
	 * The refusal for a person who may not edit the page.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_Error
	 */
	private function forbidden(): \WP_Error {
		return $this->refuse( 'plume_page_forbidden', \__( 'You are not allowed to edit this page.', 'plume' ), 403 );
	}

	/**
	 * A post title as plain text, with HTML entities decoded.
	 *
	 * @since NEXT_VERSION
	 * @param string $title Raw post title.
	 * @return string
	 */
	private static function decode_title( string $title ): string {
		return \html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Build a refusal.
	 *
	 * @since NEXT_VERSION
	 * @param string $code    Stable code.
	 * @param string $message Message for the person.
	 * @param int    $status  HTTP status for a caller that answers over REST.
	 * @return \WP_Error
	 */
	private function refuse( string $code, string $message, int $status = 409 ): \WP_Error {
		return new \WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
