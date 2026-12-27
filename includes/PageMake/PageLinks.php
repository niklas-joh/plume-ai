<?php
/**
 * The links on a page Plume built.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\PageEdit\InlineText;
use Plume\PageKit\SectionList;

/**
 * Lists a page's links, and says which of the ones on this site lead nowhere. Only WordPress's own
 * lookups are used: nothing is requested over the network.
 *
 * @since NEXT_VERSION
 */
final class PageLinks {

	/**
	 * Every link with its words and full address.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Block markup.
	 * @return array<int, array{words: string, url: string, found: bool|null}> `found` is null for an address that is
	 *         not on this site.
	 */
	public static function in( string $content ): array {
		$links = [];
		foreach ( self::anchors( $content ) as $anchor ) {
			$url     = self::absolute( $anchor['href'] );
			$links[] = [
				'words' => $anchor['words'],
				'url'   => $url,
				'found' => null === self::own_path( $url ) ? null : self::resolves( $url ),
			];
		}

		return $links;
	}

	/**
	 * The paths on this site that a page links to, relative to the home address.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Block markup.
	 * @return string[] Without leading or trailing slashes.
	 */
	public static function own_paths( string $content ): array {
		$paths = [];
		foreach ( self::anchors( $content ) as $anchor ) {
			$path = self::own_path( self::absolute( $anchor['href'] ) );
			if ( null !== $path ) {
				$paths[] = $path;
			}
		}

		return $paths;
	}

	/**
	 * The address to keep a link under when its page is written again, or null when the link cannot be kept:
	 * a place on the same page, a relative address, another scheme, or one the section kit cannot draw.
	 *
	 * @since NEXT_VERSION
	 * @param string $href Address as written, entities decoded.
	 * @return string|null An address of this site from its root, so that it survives a change to https.
	 */
	public static function kept_address( string $href ): ?string {
		if ( 1 !== preg_match( '~^(?:https?:|mailto:|tel:|/)~i', $href ) ) {
			return null;
		}
		$url = self::absolute( $href );
		if ( ! InlineText::is_allowed_link( $url ) ) {
			return null;
		}
		if ( null === self::own_path( $url ) ) {
			return $url;
		}
		$parts = (array) \wp_parse_url( $url );
		$root  = ( $parts['path'] ?? '/' )
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' )
			. ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );

		// The full address is drawn where the short one would be cut, or read as another site: "//about/".
		return SectionList::cut_on_save( $root ) || ! InlineText::is_allowed_link( $root ) ? $url : $root;
	}

	/**
	 * Sections with links to old addresses pointing at new ones.
	 *
	 * @since NEXT_VERSION
	 * @param array<int|string, mixed> $sections Sections, or anything inside them.
	 * @param array<string, string>    $paths    Old address => new one.
	 * @return array<int|string, mixed>
	 */
	public static function repointed( array $sections, array $paths ): array {
		$marks = [];
		foreach ( $paths as $old => $new ) {
			// An unmatched bracket in an address would end the link early.
			$marks[ "]({$old})" ] = '](' . addcslashes( $new, '\\()' ) . ')';
		}

		return array_map(
			static function ( mixed $value ) use ( $paths, $marks ): mixed {
				if ( \is_array( $value ) ) {
					return self::repointed( $value, $paths );
				}
				if ( ! \is_string( $value ) ) {
					return $value;
				}

				// A button holds the address alone, a text holds it in a link.
				return $paths[ $value ] ?? ( $marks ? strtr( $value, $marks ) : $value );
			},
			$sections
		);
	}

	/**
	 * The anchors in some markup.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Markup.
	 * @return array<int, array{href: string, words: string}>
	 */
	private static function anchors( string $content ): array {
		$tags    = new \WP_HTML_Tag_Processor( $content );
		$anchors = [];
		$href    = null;
		$words   = '';
		while ( $tags->next_token() ) {
			if ( '#tag' === $tags->get_token_type() && 'A' === $tags->get_tag() ) {
				if ( ! $tags->is_tag_closer() ) {
					$href  = $tags->get_attribute( 'href' );
					$words = '';
				} elseif ( is_string( $href ) && '' !== $href ) {
					$anchors[] = [
						'href'  => $href,
						'words' => trim( $words ),
					];
					$href      = null;
				}
				continue;
			}
			if ( null !== $href && '#text' === $tags->get_token_type() ) {
				$words .= $tags->get_modifiable_text();
			}
		}

		return $anchors;
	}

	/**
	 * A link as a browser would follow it from a page of this site.
	 *
	 * @since NEXT_VERSION
	 * @param string $href Address as written.
	 * @return string
	 */
	private static function absolute( string $href ): string {
		if ( ! str_starts_with( $href, '/' ) ) {
			return $href;
		}
		$home = (array) \wp_parse_url( \home_url( '/' ) );
		if ( str_starts_with( $href, '//' ) ) {
			return ( $home['scheme'] ?? 'https' ) . ':' . $href;
		}
		$port = isset( $home['port'] ) ? ':' . $home['port'] : '';

		return ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . $port . $href;
	}

	/**
	 * The path of an address below the home address, or null when it is somewhere else.
	 *
	 * @since NEXT_VERSION
	 * @param string $url Full address.
	 * @return string|null
	 */
	private static function own_path( string $url ): ?string {
		$parts = \wp_parse_url( $url );
		$home  = (array) \wp_parse_url( \home_url( '/' ) );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] )
			|| strtolower( $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) )
			|| ( $parts['port'] ?? null ) !== ( $home['port'] ?? null )
		) {
			return null;
		}
		$root = \trailingslashit( $home['path'] ?? '/' );
		$path = \trailingslashit( $parts['path'] ?? '/' );

		return str_starts_with( $path, $root ) ? trim( substr( $path, strlen( $root ) ), '/' ) : null;
	}

	/**
	 * Whether an address on this site leads to something a visitor can see.
	 *
	 * @since NEXT_VERSION
	 * @param string $url Full address on this site.
	 * @return bool
	 */
	private static function resolves( string $url ): bool {
		$query = [];
		parse_str( (string) \wp_parse_url( $url, PHP_URL_QUERY ), $query );
		foreach ( [ 'page_id', 'p' ] as $key ) {
			if ( isset( $query[ $key ] ) ) {
				return self::viewable( \absint( $query[ $key ] ) );
			}
		}

		$path = (string) self::own_path( $url );
		if ( '' === $path && ! $query ) {
			return true;
		}
		$id = \url_to_postid( $url );
		if ( $id ) {
			return self::viewable( $id );
		}
		$uploads = \wp_get_upload_dir();
		if ( str_starts_with( $url, \trailingslashit( $uploads['baseurl'] ) ) ) {
			return \attachment_url_to_postid( $url ) > 0;
		}

		foreach ( \get_post_types( [ 'public' => true ] ) as $type ) {
			$archive = \get_post_type_archive_link( $type );
			if ( $archive && self::same( $archive, $url ) ) {
				return true;
			}
		}
		$slug = \sanitize_title( basename( $path ) );
		foreach ( '' === $slug ? [] : \get_taxonomies( [ 'public' => true ] ) as $taxonomy ) {
			$term = \get_term_by( 'slug', $slug, $taxonomy );
			$link = $term ? \get_term_link( $term ) : null;
			if ( is_string( $link ) && self::same( $link, $url ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a post exists and visitors can see it.
	 *
	 * @since NEXT_VERSION
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function viewable( int $id ): bool {
		$post = \get_post( $id );

		return null !== $post && \is_post_publicly_viewable( $post );
	}

	/**
	 * Whether two addresses on this site name the same place.
	 *
	 * @since NEXT_VERSION
	 * @param string $a Full address.
	 * @param string $b Full address.
	 * @return bool
	 */
	private static function same( string $a, string $b ): bool {
		return self::own_path( $a ) === self::own_path( $b )
			&& (string) \wp_parse_url( $a, PHP_URL_QUERY ) === (string) \wp_parse_url( $b, PHP_URL_QUERY );
	}
}
