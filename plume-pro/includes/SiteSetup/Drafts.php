<?php
/**
 * The drafts of the new site's pages.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use Plume\Extension\Pages;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Makes a draft for every written page that is ticked, and draws them again after a change.
 *
 * Every address is held first, so that the pages can link to one another, and each draft is noted
 * before the next is made. A press that stopped halfway can be made again. A draft the person has
 * changed is left as it is.
 *
 * @since NEXT_VERSION
 */
final class Drafts {

	/**
	 * Make or redraw the drafts.
	 *
	 * @since NEXT_VERSION
	 * @param int $version Version of the set-up the person saw.
	 * @return array{refusal: array{code: string, message: string, url: string}|null}|WP_Error `refusal` says
	 *         why a page could not be made or drawn. A WP_Error means nothing was tried.
	 */
	public static function make( int $version ): array|WP_Error {
		return SetupStore::locked(
			static function () use ( $version ): array|WP_Error {
				$setup = SetupStore::read_for_change( $version );
				if ( \is_wp_error( $setup ) ) {
					return $setup;
				}
				if ( ! SiteSetup::enabled() ) {
					return [ 'refusal' => SiteSetup::blocked() ];
				}
				if ( SetupStore::publishing( $setup ) ) {
					return SetupStore::published();
				}
				if ( PageWriter::writing( $setup ) ) {
					return new WP_Error( 'plume_setup_writing', \__( 'A page is still being written.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$names = self::names( $setup );
				if ( ! $names ) {
					return new WP_Error( 'plume_setup_unwritten', \__( 'No page has been written yet.', 'plume-pro' ), [ 'status' => 409 ] );
				}

				++$setup['version'];
				$refusal = self::reserve( $setup, $names ) ?? self::fill( $setup, $names );
				if ( null === $refusal ) {
					$setup['step']  = 'check';
					$setup['drawn'] = self::fingerprint( $setup );
				}
				SetupStore::save( $setup );

				return [ 'refusal' => null === $refusal ? null : SiteSetup::with_url( $refusal ) ];
			}
		);
	}

	/**
	 * Whether a page's draft was binned or deleted by hand. Such a page counts as unticked, so that
	 * what somebody threw away never goes live. Not the homepage, which gets a new draft instead,
	 * and not once publishing has begun, when no draft can be made again. A page to be written
	 * again counts as thrown away once it is no longer published without a password.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @param array<string, mixed> $page  Page of the set-up.
	 * @return bool
	 */
	public static function thrown_away( array $setup, array $page ): bool {
		if ( self::replaces( $page ) ) {
			// No page can be written again that a visitor no longer gets, and none is made in its place.
			$post = self::real( $page );

			return ( null === $post || 'publish' !== $post->post_status || '' !== $post->post_password ) && ! SetupStore::publishing( $setup );
		}

		return 'home' !== $page['kind'] && 0 < $page['post_id'] && null === self::post( $page ) && ! SetupStore::publishing( $setup );
	}

	/**
	 * Whether a page is to be part of the site: ticked, and its draft not thrown away.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @param array<string, mixed> $page  Page of the set-up.
	 * @return bool
	 */
	public static function wanted( array $setup, array $page ): bool {
		return $page['wanted'] && ! self::thrown_away( $setup, $page );
	}

	/**
	 * Whether a page of the set-up is a new version of a page that exists.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $page Page of the set-up, or of the put back record.
	 * @return bool
	 */
	public static function replaces( array $page ): bool {
		return 'replace' === ( $page['mode'] ?? 'new' );
	}

	/**
	 * The page WordPress has for a page of the set-up: its draft, or the page it writes again.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $page Page of the set-up.
	 * @return \WP_Post|null Null when there is none, or it was deleted or binned.
	 */
	public static function real( array $page ): ?\WP_Post {
		return self::post( self::replaces( $page ) ? [ 'post_id' => $page['from'] ] : $page );
	}

	/**
	 * A page's title: the one WordPress has, once it has a draft, as somebody may have renamed it.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $page Page of the set-up.
	 * @return string Plain text.
	 */
	public static function title( array $page ): string {
		$post  = self::real( $page );
		$title = null === $post ? '' : trim( html_entity_decode( \wp_strip_all_tags( $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return '' === $title ? $page['title'] : $title;
	}

	/**
	 * The pages that get a draft and can be published: ticked and written.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return string[] Names in the order of the site.
	 */
	public static function names( array $setup ): array {
		return array_keys(
			array_filter( SitePlan::ordered( $setup['pages'] ), static fn( array $page ): bool => self::wanted( $setup, $page ) && PageWriter::written( $page ) )
		);
	}

	/**
	 * What the drafts are drawn from, to tell whether they are behind the person's choices.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return string
	 */
	public static function fingerprint( array $setup ): string {
		// The theme too: a page drawn for one can be unreadable in another.
		$all    = Pages::designs();
		$design = $setup['design'] ? $setup['design'] : (string) ( $all['current'] ?? '' );
		$from   = [ \get_stylesheet(), $design, self::design_settings( $design, $all ) ];
		foreach ( self::names( $setup ) as $name ) {
			$page   = $setup['pages'][ $name ];
			$from[] = [ $name, $page['title'], $page['sections'], (bool) self::post( $page ) ];
		}

		return md5( (string) \wp_json_encode( $from ) );
	}

	/**
	 * The design the drafts are drawn in.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return string An ID from Pages::designs().
	 */
	public static function design( array $setup ): string {
		return $setup['design'] ? $setup['design'] : (string) ( Pages::designs()['current'] ?? '' );
	}

	/**
	 * Whether a page's draft is there and can still be used.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $page Page of the set-up.
	 * @return \WP_Post|null Null when it has none, or it was deleted or binned.
	 */
	public static function post( array $page ): ?\WP_Post {
		$post = $page['post_id'] ? \get_post( $page['post_id'] ) : null;

		return null === $post || 'trash' === $post->post_status ? null : $post;
	}

	/**
	 * Settings of a design, which change when it is adjusted.
	 *
	 * @param string                    $id  Design.
	 * @param array<string, mixed>|null $all Pre-fetched Pages::designs() result, or null to fetch now.
	 * @return array<string, string>
	 */
	private static function design_settings( string $id, ?array $all = null ): array {
		$data = null === $all ? Pages::designs() : $all;
		foreach ( $data['designs'] ?? [] as $design ) {
			if ( $design['id'] === $id ) {
				return $design['settings'];
			}
		}

		return [];
	}

	/**
	 * Hold an address for every page.
	 *
	 * @param array<string, mixed> $setup Set-up, saved after each page made.
	 * @param string[]             $names Pages.
	 * @return array<string, mixed>|null A refusal.
	 */
	private static function reserve( array &$setup, array $names ): ?array {
		foreach ( $names as $order => $name ) {
			$page = $setup['pages'][ $name ];
			// A new version has a page already, and is drawn over it only on publishing.
			if ( self::replaces( $page ) || null !== self::post( $page ) ) {
				continue;
			}
			$got = Pages::reserve( $page['title'], $order + 1 );
			if ( isset( $got['code'] ) ) {
				return self::named( $got, self::title( $page ) );
			}
			$setup['pages'][ $name ] = array_replace(
				$page,
				[
					'post_id' => $got['post_id'],
					'path'    => $got['path'],
					'linked'  => [],
					'hash'    => '',
				]
			);
			SetupStore::save( $setup );
		}

		return null;
	}

	/**
	 * Move the drafts that are still as Plume built them to the bin. Nothing is deleted for good,
	 * so where the bin is switched off they stay.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $pages Pages, each with `post_id`, `hash` and `title`.
	 * @return array{trashed: array<int, string>, kept: array<int, string>} Page ID => title.
	 */
	public static function trash( array $pages ): array {
		$done = [
			'trashed' => [],
			'kept'    => [],
		];
		foreach ( $pages as $page ) {
			$post = self::post( $page );
			if ( null === $post ) {
				continue;
			}
			// With the bin switched off WordPress would delete the page at once.
			$title = self::title( $page );
			$may   = EMPTY_TRASH_DAYS && ! PageWriter::hand_edited( $page )
				&& \current_user_can( 'delete_post', $post->ID ) && \wp_trash_post( $post->ID );

			$done[ $may ? 'trashed' : 'kept' ][ $post->ID ] = $title;
		}

		return $done;
	}

	/**
	 * A page of the set-up with no draft any more.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $page Page of the set-up.
	 * @return array<string, mixed>
	 */
	public static function without( array $page ): array {
		return array_replace(
			$page,
			[
				'post_id' => 0,
				'path'    => '',
				'linked'  => [],
				'hash'    => '',
			]
		);
	}

	/**
	 * Note where every page is now. Somebody may have changed an address since it was held.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @param string[]             $names Pages, each with a draft or a page to write again.
	 * @return array<string, string> Name => path.
	 */
	public static function paths( array &$setup, array $names ): array {
		$paths = [];
		foreach ( $names as $name ) {
			$page = $setup['pages'][ $name ];
			$path = Pages::path( self::replaces( $page ) ? $page['from'] : $page['post_id'] );
			if ( '' !== $path ) {
				$setup['pages'][ $name ]['path'] = $path;
			}
			$paths[ $name ] = $setup['pages'][ $name ]['path'];
		}

		return $paths;
	}

	/**
	 * Point one page's links at pages whose address has changed since they were written. Until that
	 * has worked, the page keeps the addresses it was written with, so the next press tries again.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>  $setup Set-up, saved when the page is done.
	 * @param string                $name  Page.
	 * @param array<string, string> $paths Name => path, from paths().
	 * @return array<string, mixed>|null A refusal, when the page still holds an old address.
	 */
	public static function relink( array &$setup, string $name, array $paths ): ?array {
		$page  = $setup['pages'][ $name ];
		$moved = [];
		foreach ( $paths as $to => $path ) {
			$old = $page['linked'][ $to ] ?? $path;
			if ( $old !== $path ) {
				$moved[ $old ] = $path;
			}
		}
		if ( ! $moved ) {
			return null;
		}

		// A page changed by hand stays the person's: its hash is left behind.
		$ours = ! PageWriter::hand_edited( $page );
		$got  = Pages::relink( $page['post_id'], $moved );
		if ( isset( $got['code'] ) ) {
			// A page that cannot be changed is no matter once its old links are gone.
			$content = (string) \get_post_field( 'post_content', $page['post_id'], 'raw' );
			foreach ( \array_keys( $moved ) as $old ) {
				if ( \str_contains( $content, 'href="' . \esc_url( $old ) . '"' ) ) {
					if ( 'edited' === $got['code'] ) {
						$got['message'] = \__( 'It has unsaved changes, so its links to pages with new addresses cannot be put right. Save or discard them, then try again.', 'plume-pro' );
					}

					return self::named( $got, self::title( $page ) );
				}
			}
		} elseif ( $ours ) {
			$setup['pages'][ $name ]['hash'] = $got['hash'];
		}
		$setup['pages'][ $name ]['linked'] = $paths;
		SetupStore::save( $setup );

		return null;
	}

	/**
	 * Draw every draft the person has not changed.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @param string[]             $names Pages, each with a draft.
	 * @return array<string, mixed>|null The first refusal. The other pages are still drawn.
	 */
	private static function fill( array &$setup, array $names ): ?array {
		$links   = self::paths( $setup, $names );
		$refusal = null;
		foreach ( $names as $name ) {
			$page = $setup['pages'][ $name ];
			// A new version is not saved anywhere: it is only checked, for the hash of what would go live.
			if ( self::replaces( $page ) ) {
				$may  = PagePublisher::check( $setup, $name );
				$code = $may['code'] ?? '';
				// A changed page and a missing detail are said from the page itself. Anything else is
				// said on the page's row and stops nothing else from being drawn.
				$said = 'changed' === $code || ( 'gaps' === $code && $page['to_check'] ) ? '' : (string) ( $may['message'] ?? '' );

				$setup['pages'][ $name ]['hash']    = (string) ( $may['hash'] ?? '' );
				$setup['pages'][ $name ]['problem'] = $said;
				continue;
			}
			$theirs = PageWriter::hand_edited( $page );
			// Asked for every page: one filled just before a request died only looks changed by hand,
			// and fill() itself never writes over a page somebody edited.
			$got = Pages::fill( $page['post_id'], $page['sections'], self::design( $setup ), $links, $page['to_check'] );
			if ( isset( $got['code'] ) ) {
				if ( $theirs || 'edited' === $got['code'] ) {
					// Only its links to a page that has moved are put right.
					$unlinked  = self::relink( $setup, $name, $links );
					$refusal ??= $unlinked;
				} else {
					$refusal ??= self::named( $got, self::title( $page ) );
				}
				continue;
			}
			$setup['pages'][ $name ]['hash']     = $got['hash'];
			$setup['pages'][ $name ]['to_check'] = $got['to_check'];
			$setup['pages'][ $name ]['linked']   = $links;
			SetupStore::save( $setup );
		}

		return $refusal;
	}

	/**
	 * A refusal that says which page it is about.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $refusal From Pages.
	 * @param string               $title   Page title.
	 * @return array<string, mixed>
	 */
	public static function named( array $refusal, string $title ): array {
		/* translators: 1: page title, 2: what went wrong. */
		$refusal['message'] = \sprintf( \__( '%1$s: %2$s', 'plume-pro' ), $title, $refusal['message'] );

		return $refusal;
	}
}
