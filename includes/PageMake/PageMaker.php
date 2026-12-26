<?php
/**
 * Makes the draft page from a kept list.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Content\SaveCheck;
use Plume\DB\ConversationStore;
use Plume\PageEdit\InlineText;
use Plume\PageKit\ContactForms;
use Plume\PageKit\SectionKit;
use Plume\PageKit\SectionList;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Only a person's click reaches this class. It saves a draft, never anything public, and either the
 * whole page is saved as built or nothing is left behind.
 *
 * @since NEXT_VERSION
 */
final class PageMaker {

	/**
	 * Post meta holding what the person still has to check.
	 *
	 * @since NEXT_VERSION
	 */
	public const META = '_plume_page_check';

	/**
	 * Longest page title, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	public const TITLE_MAX = 60;

	/**
	 * Whether a title can be used for a page.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $title What the model sent.
	 * @return bool One line of plain words, not too long.
	 */
	public static function title_is_usable( mixed $title ): bool {
		return is_string( $title )
			&& '' !== trim( $title )
			&& mb_strlen( $title ) <= self::TITLE_MAX
			&& 1 === preg_match( '/^[^\p{Cc}<]+$/u', $title )
			&& ! InlineText::opens_shortcode( $title );
	}

	/**
	 * Make the page, or say where it already is.
	 *
	 * @since NEXT_VERSION
	 * @param string      $id      List ID.
	 * @param int         $user_id The person who clicked.
	 * @param string|null $look    The look they picked, if any.
	 * @return array{state: string, edit_url?: string}|\WP_Error
	 */
	public function make( string $id, int $user_id, ?string $look = null ): array|\WP_Error {
		$list = PageList::get( $id );
		if ( null === $list || (int) $list['user'] !== $user_id ) {
			return self::gone();
		}
		// Opening a page already made needs only the right to edit it, not to create pages.
		if ( $list['made'] ) {
			return self::state_of( (int) $list['post_id'] );
		}
		$refusal = PageCreation::refusal( $user_id );
		if ( null !== $refusal ) {
			return new \WP_Error( 'plume_page_refused', PageCreation::message( $refusal ), [ 'status' => 403 ] );
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$lock = 'plume_make_' . $id;
		if ( ! \WP_Upgrader::create_lock( $lock, MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'plume_page_busy', \__( 'This page is being made. Give it a moment, then try again.', 'plume' ), [ 'status' => 409 ] );
		}
		try {
			return $this->make_locked( $id, $user_id, $look );
		} finally {
			\WP_Upgrader::release_lock( $lock );
		}
	}

	/**
	 * Where a made page is now.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return array{state: string, edit_url?: string}|\WP_Error
	 */
	public static function state_of( int $post_id ): array|\WP_Error {
		$post = \get_post( $post_id );
		if ( null === $post ) {
			return [ 'state' => 'deleted' ];
		}
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error( 'plume_page_refused', \__( 'Your account is not allowed to edit this page.', 'plume' ), [ 'status' => 403 ] );
		}
		if ( 'trash' === $post->post_status ) {
			return [ 'state' => 'binned' ];
		}

		return [
			'state'    => 'made',
			'edit_url' => \add_query_arg(
				[
					'post'       => $post_id,
					'action'     => 'edit',
					'plume_page' => 1,
				],
				\admin_url( 'post.php' )
			),
		];
	}

	/**
	 * The page card of a stored chat message, as the chat shows it.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $meta The message's stored meta.
	 * @return array<string, mixed>|null `id`, `title`, `sections`, and `state` once the page was made.
	 */
	public static function card_from_meta( mixed $meta ): ?array {
		$meta = is_string( $meta ) ? json_decode( $meta, true ) : $meta;
		$card = is_array( $meta ) ? ( $meta['page_card'] ?? null ) : null;
		if ( ! is_array( $card ) || ! is_string( $card['id'] ?? null ) ) {
			return null;
		}

		$shown = [
			'id'       => $card['id'],
			'title'    => (string) ( $card['title'] ?? '' ),
			'sections' => (int) ( $card['sections'] ?? 0 ),
		];
		// The page a new version was written from.
		if ( ! empty( $card['from'] ) ) {
			$shown['from'] = (string) $card['from'];
		}
		// The page's number stays on the message, so the card opens it after the kept list has gone.
		if ( ! empty( $card['post_id'] ) ) {
			$state  = self::state_of( (int) $card['post_id'] );
			$shown += \is_wp_error( $state )
				? [
					'state'   => 'unavailable',
					'message' => $state->get_error_message(),
				]
				: $state;
		}

		return $shown;
	}

	/**
	 * The list's sections as they can be built today. A picture or form that has gone since the chat is
	 * left out, so that a page somebody spent credits on still opens.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, mixed> $sections Sections as the model sent them.
	 * @return array{0: array<int, mixed>, 1: string[]} The sections, and what to tell the person was left out.
	 */
	public static function still_usable( array $sections ): array {
		$kept  = [];
		$notes = [];
		foreach ( $sections as $section ) {
			if ( 'form' === ( $section['type'] ?? '' ) && null === ContactForms::plugin_of( (int) ( $section['form'] ?? 0 ) ) ) {
				$notes[] = \__( 'The contact form is no longer there, so its section was left out.', 'plume' );
				continue;
			}

			$changed = false;
			if ( self::picture_gone( $section ) ) {
				unset( $section['picture'], $section['layout'] );
				$changed = true;
			}
			$items = \is_array( $section['items'] ?? null ) ? $section['items'] : [];
			if ( array_filter( $items, [ self::class, 'picture_gone' ] ) ) {
				// Every item has a picture or none does.
				$section['items'] = array_map( static fn( array $item ): array => array_diff_key( $item, [ 'picture' => true ] ), $items );
				$changed          = true;
			}
			if ( $changed ) {
				// A layout was chosen for the pictures the section had.
				unset( $section['variant'] );
			}
			if ( $changed && \is_wp_error( SectionList::check_section( $section ) ) ) {
				$notes[] = \__( 'A picture is no longer available, and the section that needed it was left out.', 'plume' );
				continue;
			}
			if ( $changed ) {
				$notes[] = \__( 'A picture is no longer available, so it was left out.', 'plume' );
			}
			$kept[] = $section;
		}

		return [ $kept, array_values( array_unique( $notes ) ) ];
	}

	/**
	 * Whether a section or item names a picture that cannot be used.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $holder Section or item.
	 * @return bool
	 */
	private static function picture_gone( mixed $holder ): bool {
		$id = $holder['picture']['id'] ?? 0;

		return ! empty( $id ) && null === SectionList::picture_address( (int) $id );
	}

	/**
	 * The answer for a list that is not this person's to use.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_Error
	 */
	public static function gone(): \WP_Error {
		return new \WP_Error( 'plume_page_gone', \__( 'This page is no longer kept.', 'plume' ), [ 'status' => 404 ] );
	}

	/**
	 * Make the page while holding the lock.
	 *
	 * @since NEXT_VERSION
	 * @param string      $id      List ID.
	 * @param int         $user_id The person who clicked.
	 * @param string|null $look    The look they picked, if any.
	 * @return array{state: string, edit_url?: string}|\WP_Error
	 */
	private function make_locked( string $id, int $user_id, ?string $look ): array|\WP_Error {
		// Read again: another request may have finished while this one waited.
		\wp_cache_delete( 'plume_page_' . $id, 'options' );
		$list = PageList::get( $id );
		if ( null === $list ) {
			return self::gone();
		}
		if ( $list['made'] ) {
			return self::state_of( (int) $list['post_id'] );
		}

		// A draft recorded here was left by a request that died half way.
		$left = $list['post_id'] ? \get_post( (int) $list['post_id'] ) : null;
		if ( null !== $left ) {
			if ( 'draft' === $left->post_status && $left->post_modified === $left->post_date ) {
				// To the bin, not gone: WordPress moves a draft's date on every save, so an edited one can look untouched.
				\wp_trash_post( $left->ID );
			} else {
				// Somebody has worked on it since, so it is theirs.
				$this->record( $id, $list, $left->ID, [] );
				return self::state_of( $left->ID );
			}
		}

		[ $sections, $left_out ] = self::still_usable( (array) $list['sections'] );
		$theme                   = ThemePages::for_page();
		// A design deleted since the card was drawn must not quietly become another.
		if ( null !== $look && PageLooks::enabled() && ! \in_array( $look, PageLooks::ids(), true ) ) {
			return PageDesigns::gone();
		}
		// A card sends the design it shows, which is only news when it is not the one kept with the list.
		$picked  = null !== $look && ( $list['look'] ?? null ) !== $look;
		$look    = PageLooks::choose( $look ?? $list['look'] ?? null, $user_id );
		$design  = PageLooks::settings( $look );
		$content = SectionKit::for_look( $design['style'], $design )->page( [ 'sections' => $sections ], $theme['shows_title'] );
		if ( \is_wp_error( $content ) ) {
			return new \WP_Error( $content->get_error_code(), \__( 'This page can no longer be built. Ask for it again in chat.', 'plume' ), [ 'status' => 422 ] );
		}

		$title        = (string) $list['title'];
		$stored_title = SaveCheck::filtered( 'post_title', $title, 0 );
		// WordPress may store "&" as an entity, which reads the same.
		if ( html_entity_decode( $stored_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $title || SaveCheck::would_alter( [ 'post_content' => $content ], 0 ) ) {
			return new \WP_Error( 'plume_page_would_alter', \__( 'WordPress would change parts of this page when saving it as you, so it was not made. Ask an administrator to make it.', 'plume' ), [ 'status' => 403 ] );
		}

		$post_id = \wp_insert_post(
			\wp_slash(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => $title,
					'post_name'    => self::slug( $title, $content ),
					'post_content' => $content,
					'post_author'  => $user_id,
				]
			),
			true
		);
		if ( \is_wp_error( $post_id ) ) {
			return self::not_saved();
		}
		// Recorded at once, so that a request that dies here leaves a draft the next one can remove.
		PageList::update( $id, [ 'post_id' => $post_id ] );

		if ( ! $this->finish( $post_id, $content, $stored_title, $theme ) ) {
			\wp_delete_post( $post_id, true );
			PageList::update( $id, [ 'post_id' => 0 ] );
			return self::not_saved();
		}

		// What redrawing the page in another design later checks and needs.
		$this->record(
			$id,
			$list,
			$post_id,
			$left_out,
			[
				'look'        => $look,
				// Kept whole, so that changing or deleting a saved design leaves this page as it is.
				'design'      => $design,
				'built'       => md5( $content ),
				'sections'    => PageLooks::fingerprint( $sections ),
				'shows_title' => $theme['shows_title'],
			]
		);
		PageSource::keep( $post_id, $sections, $design );
		if ( $picked ) {
			PageLooks::remember( $look, $user_id );
		}

		return self::state_of( $post_id );
	}

	/**
	 * Set what the theme needs, and check that the page was stored as built.
	 *
	 * @since NEXT_VERSION
	 * @param int                                                                                           $post_id The new draft.
	 * @param string                                                                                        $content Content as built.
	 * @param string                                                                                        $title   Title as it should be stored.
	 * @param array{shows_title: bool, template: string, meta: array<string, string|array<string, string>>} $theme   From ThemePages.
	 * @return bool
	 */
	private function finish( int $post_id, string $content, string $title, array $theme ): bool {
		$meta = $theme['meta'];
		if ( '' !== $theme['template'] ) {
			$meta['_wp_page_template'] = $theme['template'];
		}
		foreach ( $meta as $key => $value ) {
			\update_post_meta( $post_id, $key, \wp_slash( $value ) );
		}

		\clean_post_cache( $post_id );
		$post = \get_post( $post_id );
		if ( null === $post || 'draft' !== $post->post_status || $post->post_content !== $content || $post->post_title !== $title ) {
			return false;
		}
		foreach ( $meta as $key => $value ) {
			if ( \get_post_meta( $post_id, $key, true ) !== $value ) {
				return false;
			}
		}

		return \use_block_editor_for_post( $post );
	}

	/**
	 * Note a finished page on the post, the list and the chat message.
	 *
	 * @since NEXT_VERSION
	 * @param string               $id       List ID.
	 * @param array<string, mixed> $lookup   The list.
	 * @param int                  $post_id  The page.
	 * @param string[]             $left_out What was left out.
	 * @param array<string, mixed> $built    How it was drawn, when this request drew it.
	 * @return void
	 */
	private function record( string $id, array $lookup, int $post_id, array $left_out, array $built = [] ): void {
		\update_post_meta(
			$post_id,
			self::META,
			\wp_slash(
				[
					'to_check'     => $lookup['to_check'],
					'left_out'     => $left_out,
					'conversation' => (int) $lookup['conversation'],
				] + $built
			)
		);
		PageList::update(
			$id,
			[
				'post_id' => $post_id,
				'made'    => true,
			]
		);

		// The chat keeps the page's number, so its card still opens it after the list has gone.
		$store   = new ConversationStore();
		$message = $lookup['message'] > 0 ? $store->get_message( (int) $lookup['conversation'], (int) $lookup['message'] ) : null;
		if ( null !== $message ) {
			$meta = json_decode( (string) ( $message['meta'] ?? '' ), true );
			if ( isset( $meta['page_card'] ) ) {
				$meta['page_card']['post_id'] = $post_id;
				$store->update_message_meta( (int) $lookup['conversation'], (int) $lookup['message'], $meta );
			}
		}
	}

	/**
	 * The address of the new page.
	 *
	 * @since NEXT_VERSION
	 * @param string $title   Page title.
	 * @param string $content Page content.
	 * @return string
	 */
	private static function slug( string $title, string $content ): string {
		$base = \sanitize_title( $title );
		$base = '' === $base ? 'page' : $base;
		$slug = \wp_unique_post_slug( $base, 0, 'publish', 'page', 0 );

		// A button on the page that points at the page itself would otherwise look like a found link.
		return \in_array( $slug, PageLinks::own_paths( $content ), true )
			? \wp_unique_post_slug( $base . '-page', 0, 'publish', 'page', 0 )
			: $slug;
	}

	/**
	 * The answer when WordPress did not store the page as built.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_Error
	 */
	private static function not_saved(): \WP_Error {
		return new \WP_Error( 'plume_page_not_saved', \__( 'The page could not be saved as designed, so nothing was made. Please try again.', 'plume' ), [ 'status' => 500 ] );
	}
}
