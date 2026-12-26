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
	 * The pages that get a draft and can be published: ticked and written.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return string[] Names in the order of the site.
	 */
	public static function names( array $setup ): array {
		return array_keys(
			array_filter( SitePlan::ordered( $setup['pages'] ), static fn( array $page ): bool => $page['wanted'] && PageWriter::written( $page ) )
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
		$from = [ self::design( $setup ), self::design_settings( self::design( $setup ) ) ];
		foreach ( self::names( $setup ) as $name ) {
			$from[] = [ $name, $setup['pages'][ $name ]['title'], $setup['pages'][ $name ]['sections'] ];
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
	 * @param string $id Design.
	 * @return array<string, string>
	 */
	private static function design_settings( string $id ): array {
		foreach ( Pages::designs()['designs'] ?? [] as $design ) {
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
			if ( null !== self::post( $page ) ) {
				continue;
			}
			$got = Pages::reserve( $page['title'], $order + 1 );
			if ( isset( $got['code'] ) ) {
				return self::named( $got, $page );
			}
			$setup['pages'][ $name ] = array_replace(
				$page,
				[
					'post_id' => $got['post_id'],
					'path'    => $got['path'],
					'hash'    => '',
				]
			);
			SetupStore::save( $setup );
		}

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
		$links = [];
		$moved = [];
		foreach ( $names as $name ) {
			// Somebody may have changed an address since it was held.
			$path = Pages::path( $setup['pages'][ $name ]['post_id'] );
			if ( '' !== $path && $path !== $setup['pages'][ $name ]['path'] ) {
				$moved[ $setup['pages'][ $name ]['path'] ] = $path;
				$setup['pages'][ $name ]['path']           = $path;
			}
			$links[ $name ] = $setup['pages'][ $name ]['path'];
		}

		$refusal = null;
		foreach ( $names as $name ) {
			$page = $setup['pages'][ $name ];
			if ( PageWriter::hand_edited( $page ) ) {
				// Only its links to a page that has moved are put right. It stays the person's.
				if ( $moved ) {
					Pages::relink( $page['post_id'], $moved );
				}
				continue;
			}
			$got = Pages::fill( $page['post_id'], $page['sections'], self::design( $setup ), $links, $page['to_check'] );
			if ( isset( $got['code'] ) ) {
				if ( 'edited' !== $got['code'] ) {
					$refusal ??= self::named( $got, $page );
				}
				continue;
			}
			$setup['pages'][ $name ]['hash']     = $got['hash'];
			$setup['pages'][ $name ]['to_check'] = $got['to_check'];
			SetupStore::save( $setup );
		}

		return $refusal;
	}

	/**
	 * A refusal that says which page it is about.
	 *
	 * @param array<string, mixed> $refusal From Pages.
	 * @param array<string, mixed> $page    Page of the set-up.
	 * @return array<string, mixed>
	 */
	private static function named( array $refusal, array $page ): array {
		/* translators: 1: page title, 2: what went wrong. */
		$refusal['message'] = \sprintf( \__( '%1$s: %2$s', 'plume-pro' ), $page['title'], $refusal['message'] );

		return $refusal;
	}
}
