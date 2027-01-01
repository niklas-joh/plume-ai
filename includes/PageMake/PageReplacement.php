<?php
/**
 * Writing a new version over a published page, and putting the page back.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Content\LayoutGuard;
use Plume\Extension\Pages;
use Plume\PageEdit\BeforeCopies;
use Plume\PageEdit\PageWrites;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The part of Plume\Extension\Pages that changes live pages, which says what each call takes, returns
 * and refuses. Every method checks the person's rights itself.
 *
 * Before it writes anything over a page, replace() notes there a hash of what the page
 * was, of the new content and of each setting as it will be left. A request that dies half way can
 * then be finished or undone, and nothing but what replace() found can be written back.
 *
 * @since NEXT_VERSION
 */
final class PageReplacement {

	/**
	 * Why this person may not give this page a new version.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return \WP_Post|array{code: string, message: string} The page when they may.
	 */
	public static function page( int $post_id ): \WP_Post|array {
		$refusal = Pages::refusal() ?? Pages::publish_refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$post = self::editable( $post_id );
		if ( null === $post || ! \current_user_can( 'publish_pages' ) ) {
			return self::not_allowed();
		}
		$off = PageWrites::may_change( $post );
		if ( null !== $off ) {
			return PageAuthor::no( 'writes_off', $off->get_error_message() );
		}
		$refusal = self::unreadable( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( 'page' === \get_option( 'show_on_front' ) && (int) \get_option( 'page_for_posts' ) === $post->ID ) {
			return PageAuthor::no( 'in_use', \__( 'This page lists your posts, so it was left as it is.', 'plume' ) );
		}
		$template = (string) \get_metadata_raw( 'post', $post->ID, '_wp_page_template', true );
		$ours     = ThemePages::meta_of( ThemePages::for_page() )['_wp_page_template'] ?? '';
		if ( ! \in_array( $template, [ '', 'default', $ours, ThemePages::BARE_TEMPLATE ], true ) ) {
			return PageAuthor::no( 'template', \__( 'This page has a template of its own, so it was left as it is.', 'plume' ) );
		}

		return self::unsaveable( $post, $post->post_content ) ?? $post;
	}

	/**
	 * Why the words of a page may not be taken, whether or not it may be written over: the person
	 * may not edit it, or it is not a public page of the WordPress editor.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return \WP_Post|array{code: string, message: string} The page when they may.
	 */
	public static function readable( int $post_id ): \WP_Post|array {
		$post = self::editable( $post_id );
		if ( null === $post ) {
			return self::not_allowed();
		}

		return self::unreadable( $post ) ?? $post;
	}

	/**
	 * The refusal for somebody else's lock or unsaved work.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return array{code: string, message: string}|null
	 */
	public static function busy( \WP_Post $post ): ?array {
		$locked = PageWrites::locked_by_someone( $post );
		if ( null !== $locked ) {
			return PageAuthor::no( 'locked', $locked->get_error_message() );
		}

		return PageBuilder::has_unsaved_work( $post )
			? PageAuthor::no( 'unsaved', \__( 'This page has changes that are not saved yet, so it was left as it is.', 'plume' ) )
			: null;
	}

	/**
	 * The refusal for a page that is not as it was when it was read.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string}
	 */
	public static function changed(): array {
		return PageAuthor::no( 'changed', \__( 'This page has changed since Plume read it.', 'plume' ) );
	}

	/**
	 * Pages::may_replace().
	 *
	 * @since NEXT_VERSION
	 * @param int                       $post_id Page.
	 * @param array<string, mixed>      $page    As for Pages::may_replace().
	 * @param array<string, mixed>|null $drawn   The page drawn from it, or null when it cannot be.
	 * @return array{hash: string, before: array{content: string, settings: array<string, mixed>}}|array{code: string, message: string}
	 */
	public static function may_replace( int $post_id, array $page, ?array $drawn ): array {
		$post = self::ready( $post_id, $page, $drawn, null );

		return \is_array( $post ) ? $post : [
			'hash'   => md5( $drawn['content'] ),
			'before' => self::as_it_is( $post ),
		];
	}

	/**
	 * Pages::replace().
	 *
	 * @since NEXT_VERSION
	 * @param int                       $post_id Page.
	 * @param array<string, mixed>      $page    As for Pages::may_replace().
	 * @param array<string, mixed>|null $drawn   The page drawn from it, or null when it cannot be.
	 * @param array<string, mixed>      $before  From may_replace().
	 * @return array{url: string, hash: string}|array{code: string, message: string}
	 */
	public static function replace( int $post_id, array $page, ?array $drawn, array $before ): array {
		// An add-on checks every page and then changes them in one request, so what is cached may be old.
		\clean_post_cache( $post_id );
		$note = self::note( $post_id );
		// A request that died may have left the page half changed, which only the note can tell.
		$resumes = null !== $note && self::hash( $before ) === $note['before'];
		$post    = self::ready( $post_id, $page, $drawn, $resumes ? $before : null );
		if ( \is_array( $post ) ) {
			return $post;
		}
		if ( $resumes ? ! self::settings_as_left( $post_id, $note, $before['settings'] ) : self::as_it_is( $post ) !== $before ) {
			return self::changed();
		}

		$old     = (string) $before['content'];
		$new     = $drawn['content'];
		$writing = $post->post_content !== $new;
		if ( $writing && ! self::keep_copy( $post_id, $old ) ) {
			return PageAuthor::no( 'would_alter', \__( 'A copy of the page could not be kept, so it was left as it is.', 'plume' ) );
		}

		$settings                         = ThemePages::over( ThemePages::meta_of( $drawn['theme'] ), $before['settings'] );
		$settings[ PageMaker::META ]      = [
			'to_check'     => [],
			'left_out'     => $drawn['left_out'],
			'conversation' => 0,
			'look'         => $drawn['look'],
			'design'       => $drawn['settings'],
			'built'        => md5( $new ),
			'sections'     => PageLooks::fingerprint( $drawn['sections'] ),
			'shows_title'  => $drawn['theme']['shows_title'],
		];
		$settings[ PageSource::META_KEY ] = PageSource::value( $post_id, $drawn['sections'], $drawn['settings'] );
		$left                             = [];
		foreach ( self::keys() as $key ) {
			$left[ $key ] = self::hash( \array_key_exists( $key, $settings ) ? $settings[ $key ] : $before['settings'][ $key ] ?? null );
		}
		$note = [
			'post_id'  => $post_id,
			'before'   => self::hash( $before ),
			'content'  => md5( $new ),
			'settings' => $left,
		];
		\update_post_meta( $post_id, BeforeCopies::REPLACED_KEY, \wp_slash( $note ) );
		if ( self::note( $post_id ) !== $note ) {
			return PageAuthor::no( 'would_alter', \__( 'The page could not be saved, so it was left as it is.', 'plume' ) );
		}

		if ( $writing ) {
			$saved = PageWrites::save( $post, $new );
			if ( \is_wp_error( $saved ) ) {
				return self::failed( $post_id, $before, $saved->get_error_message() );
			}
		}
		foreach ( $settings as $key => $value ) {
			if ( ! self::set( $post_id, $key, $value ) ) {
				return self::failed( $post_id, $before, \__( 'The page could not be saved, so it was left as it was.', 'plume' ) );
			}
		}
		// A page cache may have taken the page between the two.
		\clean_post_cache( $post_id );

		return self::done( $post_id );
	}

	/**
	 * Pages::put_back().
	 *
	 * @since NEXT_VERSION
	 * @param int                  $post_id Page.
	 * @param array<string, mixed> $before  From may_replace().
	 * @return array{url: string, hash: string}|array{code: string, message: string, kept?: bool}
	 */
	public static function put_back( int $post_id, array $before ): array {
		\clean_post_cache( $post_id );
		$post = self::editable( $post_id );
		if ( null === $post || ! \current_user_can( 'publish_pages' ) ) {
			return self::not_allowed();
		}
		$refusal = self::built( $post ) ?? self::busy( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$note = self::note( $post_id );
		if ( null === $note ) {
			// Nothing was noted, so nothing may be written. It is done if nothing differs.
			return self::is_as( $post, $before ) ? self::done( $post_id ) : self::edited();
		}
		if ( self::hash( $before ) !== $note['before'] ) {
			return self::changed();
		}

		$old = (string) $before['content'];
		if ( ! \in_array( md5( $post->post_content ), [ $note['content'], md5( $old ) ], true )
			|| ! self::settings_as_left( $post_id, $note, $before['settings'] ) ) {
			// So that the earlier version can still be found among the copies.
			return self::edited() + [ 'kept' => self::keep_copy( $post_id, $old ) ];
		}

		return self::unsaveable( $post, $old )
			?? ( self::restore( $post_id, $before )
				? self::done( $post_id )
				: PageAuthor::no( 'would_alter', \__( 'Something on this site changed the page as it was saved, and it could not be put back. Please check the page and its revisions.', 'plume' ) ) );
	}

	/**
	 * A page that may be given this new version now, or why not.
	 *
	 * @param int                       $post_id Page.
	 * @param array<string, mixed>      $page    As for Pages::may_replace().
	 * @param array<string, mixed>|null $drawn   The page drawn from it.
	 * @param array<string, mixed>|null $resumes What the page was, when an earlier replace() is being finished. The
	 *                                           content may then be that or the new one.
	 * @return \WP_Post|array{code: string, message: string}
	 */
	private static function ready( int $post_id, array $page, ?array $drawn, ?array $resumes ): \WP_Post|array {
		$post = self::page( $post_id );
		if ( \is_array( $post ) ) {
			return $post;
		}
		$busy = self::busy( $post );
		if ( null !== $busy ) {
			return $busy;
		}
		$unchanged = null === $resumes
			? md5( $post->post_content ) === ( $page['seen'] ?? '' )
			: \in_array( $post->post_content, [ (string) $resumes['content'], $drawn['content'] ?? null ], true );
		if ( ! $unchanged ) {
			return self::changed();
		}
		if ( null === $drawn ) {
			return PageAuthor::no( 'would_alter', \__( 'The new version could not be drawn.', 'plume' ) );
		}
		// Brackets the page holds today are its words, not a gap.
		if ( PageTools::checks( $page['to_check'] ?? [], $drawn['content'], (string) ( $resumes['content'] ?? $post->post_content ) ) ) {
			return PageAuthor::no( 'gaps', \__( 'Some details are still to be filled in.', 'plume' ) );
		}

		return self::unsaveable( $post, $drawn['content'] ) ?? $post;
	}

	/**
	 * Whether every setting is still as it was before or as replace() left it. Plume's record of the
	 * page's sections and design is not asked about: trying a design notes it, though nothing is saved.
	 *
	 * @param int                  $post_id Page.
	 * @param array<string, mixed> $note    From note().
	 * @param array<string, mixed> $before  The settings as they were.
	 * @return bool
	 */
	private static function settings_as_left( int $post_id, array $note, array $before ): bool {
		foreach ( array_diff_key( $before, array_flip( [ PageMaker::META, PageSource::META_KEY ] ) ) as $key => $value ) {
			if ( ! \in_array( self::hash( self::setting( $post_id, $key ) ), [ $note['settings'][ $key ] ?? null, self::hash( $value ) ], true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A page the person may edit.
	 *
	 * @param int $post_id Page.
	 * @return \WP_Post|null
	 */
	private static function editable( int $post_id ): ?\WP_Post {
		$post = $post_id > 0 ? \get_post( $post_id ) : null;

		return null !== $post && 'page' === $post->post_type && \current_user_can( 'edit_post', $post_id ) ? $post : null;
	}

	/**
	 * Why a page is not a public page of the WordPress editor.
	 *
	 * @param \WP_Post $post Page.
	 * @return array{code: string, message: string}|null
	 */
	private static function unreadable( \WP_Post $post ): ?array {
		if ( 'publish' !== $post->post_status ) {
			return PageAuthor::no( 'not_published', \__( 'This page is not published, so it was left as it is.', 'plume' ) );
		}
		if ( '' !== $post->post_password ) {
			return PageAuthor::no( 'not_public', \__( 'This page has a password, so it was left as it is.', 'plume' ) );
		}

		return self::built( $post );
	}

	/**
	 * The refusal for a page a page builder keeps.
	 *
	 * @param \WP_Post $post Page.
	 * @return array{code: string, message: string, builder: string}|null
	 */
	private static function built( \WP_Post $post ): ?array {
		$builder = LayoutGuard::page_builder( $post );

		return null === $builder ? null : PageAuthor::no(
			'page_builder',
			/* translators: %s: name of a page builder, such as Elementor. */
			\sprintf( \__( 'This page is made with %s, so it was left as it is.', 'plume' ), $builder )
		) + [ 'builder' => $builder ];
	}

	/**
	 * Why WordPress would not save this content on this page unchanged.
	 *
	 * @param \WP_Post $post    Page.
	 * @param string   $content Content.
	 * @return array{code: string, message: string}|null
	 */
	private static function unsaveable( \WP_Post $post, string $content ): ?array {
		$altered = PageWrites::would_alter( $post, $content );

		return null === $altered ? null : PageAuthor::no( 'would_alter', $altered->get_error_message() );
	}

	/**
	 * Every setting that replace() and put_back() know.
	 *
	 * @return string[] Meta keys.
	 */
	private static function keys(): array {
		return array_merge( ThemePages::meta_keys(), [ PageMaker::META, PageSource::META_KEY ] );
	}

	/**
	 * A setting as it is stored. get_post_meta() would answer a theme's default for one never stored.
	 *
	 * One stored in more than one row is read as its first value, and writing it gives every row
	 * that value, so the other values do not come back when a page is put back.
	 *
	 * @param int    $post_id Page.
	 * @param string $key     Meta key.
	 * @return mixed Null when it is not stored.
	 */
	private static function setting( int $post_id, string $key ): mixed {
		return \get_metadata_raw( 'post', $post_id, $key, true );
	}

	/**
	 * Store a setting, or take it away, and say whether that is what the page now holds.
	 *
	 * @param int    $post_id Page.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value, or null for none.
	 * @return bool
	 */
	private static function set( int $post_id, string $key, mixed $value ): bool {
		if ( self::hash( self::setting( $post_id, $key ) ) === self::hash( $value ) ) {
			return true;
		}
		if ( null === $value ) {
			\delete_post_meta( $post_id, $key );
		} else {
			\update_post_meta( $post_id, $key, \wp_slash( $value ) );
		}

		return self::hash( self::setting( $post_id, $key ) ) === self::hash( $value );
	}

	/**
	 * What put_back() needs to make the page as it is now again.
	 *
	 * @param \WP_Post $post Page.
	 * @return array{content: string, settings: array<string, mixed>}
	 */
	private static function as_it_is( \WP_Post $post ): array {
		$settings = [];
		foreach ( self::keys() as $key ) {
			$settings[ $key ] = self::setting( $post->ID, $key );
		}

		return [
			'content'  => $post->post_content,
			'settings' => $settings,
		];
	}

	/**
	 * Whether a page is what it was, as far as replace() could have changed it.
	 *
	 * @param \WP_Post             $post   Page.
	 * @param array<string, mixed> $before From may_replace().
	 * @return bool
	 */
	private static function is_as( \WP_Post $post, array $before ): bool {
		$now = self::as_it_is( $post );

		return ( $before['content'] ?? null ) === $now['content']
			&& self::hash( array_intersect_key( $now['settings'], (array) ( $before['settings'] ?? [] ) ) ) === self::hash( $before['settings'] ?? [] );
	}

	/**
	 * Keep content as the newest copy of the page, whole.
	 *
	 * @param int    $post_id Page.
	 * @param string $content Content.
	 * @return bool False when it could not be stored.
	 */
	private static function keep_copy( int $post_id, string $content ): bool {
		$copies = BeforeCopies::all( $post_id );
		if ( ( end( $copies )['before'] ?? null ) !== $content && null === BeforeCopies::add( $post_id, $content, true ) ) {
			return false;
		}
		BeforeCopies::prune( $post_id );

		return true;
	}

	/**
	 * Make the page what it was: the content, then the settings, and the note last.
	 *
	 * @param int                  $post_id Page.
	 * @param array<string, mixed> $before  As noted.
	 * @return bool False when something would not go back. The note then stays.
	 */
	private static function restore( int $post_id, array $before ): bool {
		$post = \get_post( $post_id );
		$old  = (string) $before['content'];
		if ( $post->post_content !== $old && \is_wp_error( PageWrites::save( $post, $old ) ) ) {
			return false;
		}
		$done = true;
		foreach ( self::keys() as $key ) {
			// One that a newer version of Plume knows was not looked at then, so it is left.
			if ( \array_key_exists( $key, $before['settings'] ) ) {
				$done = self::set( $post_id, $key, $before['settings'][ $key ] ) && $done;
			}
		}
		if ( $done ) {
			\clean_post_cache( $post_id );
			\delete_post_meta( $post_id, BeforeCopies::REPLACED_KEY );
		}

		return $done;
	}

	/**
	 * Undo a change that did not go through, and say so.
	 *
	 * @param int                  $post_id Page.
	 * @param array<string, mixed> $before  What it was.
	 * @param string               $message What to say when it is back.
	 * @return array{code: string, message: string}
	 */
	private static function failed( int $post_id, array $before, string $message ): array {
		return PageAuthor::no(
			'would_alter',
			self::restore( $post_id, $before )
				? $message
				: \__( 'Something on this site changed the page as it was saved, and it could not be put back. Please check the page and its revisions.', 'plume' )
		);
	}

	/**
	 * The note replace() left on a page.
	 *
	 * @param int $post_id Page.
	 * @return array{post_id: int, before: string, content: string, settings: array<string, string>}|null
	 */
	private static function note( int $post_id ): ?array {
		$note = \get_post_meta( $post_id, BeforeCopies::REPLACED_KEY, true );

		// A plugin that duplicates a page copies its meta, so a note counts only for the page it names.
		return \is_array( $note ) && ( $note['post_id'] ?? 0 ) === $post_id ? $note : null;
	}

	/**
	 * A value in a form that can be compared later.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function hash( mixed $value ): string {
		return md5( maybe_serialize( [ $value ] ) );
	}

	/**
	 * The page's address and a hash of its content.
	 *
	 * @param int $post_id Page.
	 * @return array{url: string, hash: string}
	 */
	private static function done( int $post_id ): array {
		$post = \get_post( $post_id );

		return [
			'url'  => (string) \get_permalink( $post ),
			'hash' => md5( $post->post_content ),
		];
	}

	/**
	 * The refusal for a page that is not there for this person.
	 *
	 * @return array{code: string, message: string}
	 */
	private static function not_allowed(): array {
		return PageAuthor::no( 'not_allowed', \__( 'Your account is not allowed to change this page.', 'plume' ) );
	}

	/**
	 * The refusal for a page somebody has worked on since it was replaced.
	 *
	 * @return array{code: string, message: string}
	 */
	private static function edited(): array {
		return PageAuthor::no( 'edited', \__( 'This page has been changed since, so it was left as it is.', 'plume' ) );
	}
}
