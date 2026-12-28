<?php
/**
 * The pages of the new site as the screen frames them.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use Plume\Extension\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows one page of the set-up through the site's own front end, to the person whose set-up it is.
 *
 * The address is `?plume_pro_site_setup=<page name>&_wpnonce=...`. Without `plume_look` it shows the
 * page's draft, or its written sections where it has no draft yet. With `plume_look` it always draws
 * the written sections in that look, with the adjustments in `plume_colour`, `plume_corners`,
 * `plume_spacing` and `plume_headings`, so that designs can be compared once drafts exist.
 *
 * A page that is written again is shown as the real page with the new version's content, which is
 * saved nowhere. With `plume_today=1` it is shown as it is today.
 *
 * A link to a page that has no draft yet reads `/plume-page-<name>/`. The screen follows links
 * between pages of the set itself, so no address of a draft is ever loaded.
 *
 * @since NEXT_VERSION
 */
final class FrameView {

	/**
	 * Query argument naming the page.
	 *
	 * @since NEXT_VERSION
	 */
	public const QUERY = 'plume_pro_site_setup';

	/**
	 * The adjustments a design takes besides its look.
	 *
	 * @since NEXT_VERSION
	 */
	public const ADJUSTMENTS = [ 'colour', 'corners', 'spacing', 'headings' ];

	/**
	 * Address of a page in the frame.
	 *
	 * @since NEXT_VERSION
	 * @param string $setup_id Set-up.
	 * @param string $name     Page name.
	 * @param string $look     A look to draw the written sections in, or '' for the draft.
	 * @return string It has a query string, so more arguments can be added with `&`.
	 */
	public static function url( string $setup_id, string $name, string $look = '' ): string {
		$args = [ self::QUERY => $name ];
		if ( '' !== $look ) {
			$args['plume_look'] = $look;
		}
		$args['_wpnonce'] = \wp_create_nonce( self::action( $setup_id ) );

		return \add_query_arg( $args, \home_url( '/' ) );
	}

	/**
	 * Address of a page that is written again, as it is today, in the frame.
	 *
	 * @since NEXT_VERSION
	 * @param string $setup_id Set-up.
	 * @param string $name     Page name.
	 * @return string
	 */
	public static function today_url( string $setup_id, string $name ): string {
		return self::url( $setup_id, $name ) . '&plume_today=1';
	}

	/**
	 * Whether the admin screens may read a frame holding a front end page.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function same_origin(): bool {
		$origin = static function ( string $url ): string {
			$parts = (array) \wp_parse_url( $url );

			return \strtolower( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ':' . ( $parts['port'] ?? '' ) );
		};

		return $origin( \home_url() ) === $origin( \admin_url() );
	}

	/**
	 * Turn a request for a page of the set-up into that page. Any other request, and a request
	 * from anyone else, is left alone.
	 *
	 * @since NEXT_VERSION
	 * @param \WP $wp The request.
	 * @return void
	 */
	public static function serve( \WP $wp ): void {
		if ( \is_admin() || ! isset( $_GET[ self::QUERY ] ) ) {
			return;
		}
		$setup = SetupStore::read();
		$nonce = isset( $_GET['_wpnonce'] ) ? \sanitize_key( \wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( null === $setup || ! SiteSetup::may_use() || \get_current_user_id() !== (int) $setup['user']
			|| ! \wp_verify_nonce( $nonce, self::action( $setup['id'] ) )
		) {
			return;
		}

		$design = [];
		if ( isset( $_GET['plume_look'] ) ) {
			// The nonce does not cover these: Plume keeps only values it knows.
			$design = self::design(
				\sanitize_key( \wp_unslash( $_GET['plume_look'] ) ),
				static fn( string $setting ): string => isset( $_GET[ 'plume_' . $setting ] ) ? \sanitize_text_field( \wp_unslash( $_GET[ 'plume_' . $setting ] ) ) : ''
			);
		}
		$name  = \sanitize_key( \wp_unslash( $_GET[ self::QUERY ] ) );
		$today = isset( $_GET['plume_today'] );
		if ( $today ) {
			// Only the real page as stored: no menu of the site to be.
			$real = isset( $setup['pages'][ $name ] ) && Drafts::replaces( $setup['pages'][ $name ] ) ? Drafts::real( $setup['pages'][ $name ] ) : null;
			if ( $real ) {
				Pages::show( $wp, [ 'post_id' => $real->ID ] );
			}

			return;
		}
		$page = self::page( $setup, $name, $design );
		if ( null !== $page && Pages::show( $wp, $page ) ) {
			// The menu holds the same pages as the links do: see page().
			FrameMenu::preview( $setup, $name, (int) $wp->query_vars['page_id'], $design ? self::links( $setup ) : self::written_links( $setup ) );
		}
	}

	/**
	 * A design as Pages takes it: a look with its adjustments.
	 *
	 * @since NEXT_VERSION
	 * @param string   $look    Look.
	 * @param callable $setting Takes the name of an adjustment, returns its value as cleaned text or ''.
	 * @return array<string, string>
	 */
	public static function design( string $look, callable $setting ): array {
		$design = [ 'style' => \sanitize_text_field( $look ) ];
		foreach ( self::ADJUSTMENTS as $name ) {
			$design[ $name ] = \sanitize_text_field( $setting( $name ) );
		}

		return $design;
	}

	/**
	 * What Pages::show() and Pages::preview() are given for one page. For a page that is written
	 * again it is also what Pages::may_replace() and replace() are given, with PagePublisher's
	 * additions, so that what is framed is what goes live.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>  $setup  Set-up.
	 * @param string                $name   Page name.
	 * @param array<string, string> $design Look and adjustments, or [] for the draft.
	 * @return array<string, mixed>|null Null when there is nothing to show.
	 */
	public static function page( array $setup, string $name, array $design = [] ): ?array {
		$page = $setup['pages'][ $name ] ?? null;
		if ( null === $page ) {
			return null;
		}
		if ( Drafts::replaces( $page ) ) {
			if ( null === Drafts::real( $page ) ) {
				return null;
			}

			// Not written yet, or published: the page itself. Its own links are named in `paths`.
			return $page['sections'] ? [
				'post_id'  => $page['from'],
				'sections' => $page['sections'],
				// A design preview keeps the buttons to pages not written yet. What is published does not.
				'links'    => ( $design ? self::links( $setup ) : self::written_links( $setup ) ) + $page['paths'],
				'design'   => $design ? $design : Drafts::design( $setup ),
			] : [ 'post_id' => $page['from'] ];
		}
		if ( ! $design && null !== Drafts::post( $page ) && '' !== $page['hash'] ) {
			return [ 'post_id' => $page['post_id'] ];
		}
		if ( ! $page['sections'] ) {
			// Its sections left the set-up when the site was published.
			return null !== Drafts::post( $page ) ? [ 'post_id' => $page['post_id'] ] : null;
		}

		return [
			'title'    => Drafts::title( $page ),
			'sections' => $page['sections'],
			'links'    => self::links( $setup ),
			'design'   => $design ? $design : Drafts::design( $setup ),
		];
	}

	/**
	 * Where a link to each wanted page leads.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return array<string, string> Page name => address.
	 */
	public static function links( array $setup ): array {
		$links = [];
		foreach ( $setup['pages'] as $name => $page ) {
			if ( Drafts::wanted( $setup, $page ) ) {
				$links[ $name ] = $page['path'] ? $page['path'] : "/plume-page-{$name}/";
			}
		}

		return $links;
	}

	/**
	 * Where links lead, without the new pages that were never written.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return array<string, string> Page name => address.
	 */
	public static function written_links( array $setup ): array {
		return array_filter(
			self::links( $setup ),
			static fn( string $name ): bool => Drafts::replaces( $setup['pages'][ $name ] ) || PageWriter::written( $setup['pages'][ $name ] ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * The nonce's action, which holds the set-up's ID.
	 *
	 * @param string $setup_id Set-up.
	 * @return string
	 */
	private static function action( string $setup_id ): string {
		return self::QUERY . '_' . $setup_id;
	}
}
