<?php
/**
 * The links in stored content.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Pro\SiteWords\Text;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds every link in block content or HTML, with where it stands, so the same reading serves the check,
 * the screen and the fix. Links inside code and links a visitor added are left alone.
 *
 * @since NEXT_VERSION
 */
final class LinkReader {

	/**
	 * Blocks whose links may be taken off with the words kept. Anything else keeps its link and is only
	 * given a new address, since a button or a linked picture without one is broken.
	 */
	private const TEXT_BLOCKS = [ '', 'core/freeform', 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/quote', 'core/pullquote', 'core/table', 'core/html', 'core/verse', 'core/details' ];

	/**
	 * Blocks that keep their address in the block's settings only.
	 */
	private const SETTING_BLOCKS = [ 'core/navigation-link', 'core/navigation-submenu', 'core/social-link' ];

	/**
	 * Where a block keeps a link's address in its settings. Other blocks use `url` for a picture, which a
	 * new link address must not replace.
	 */
	private const SETTING_NAMES = [
		'core/navigation-link'    => 'url',
		'core/navigation-submenu' => 'url',
		'core/social-link'        => 'url',
		'core/file'               => 'href',
	];

	private const AROUND = 90;

	/**
	 * Every link in some content.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $content Block content or HTML.
	 * @param string $base    The address of the page it is shown on.
	 * @return array<int,array<string,mixed>> Each with `url`, `before`, `words`, `after`, `fix` (`full` or
	 *                                        `address`) and `edit`, which Fixes reads.
	 */
	public static function links( string $content, string $base ): array {
		$read = str_contains( $content, 'href' ) || str_contains( $content, '"url"' ) ? Text::read( $content ) : null;
		if ( null === $read ) {
			return [];
		}

		$links = [];
		foreach ( $read['attributes'] as $attribute ) {
			if ( 'href' !== $attribute['name'] || 'a' !== $attribute['tag'] || $attribute['code'] ) {
				continue;
			}
			$found = self::anchor( $content, $attribute );
			if ( null === $found ) {
				continue;
			}
			$url = Address::resolve( html_entity_decode( $attribute['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $base );
			if ( '' === $url || Address::skipped( $url ) ) {
				continue;
			}
			$inner = $found['inner'];
			$words = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( \wp_strip_all_tags( $inner ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			$full  = in_array( $attribute['block'], self::TEXT_BLOCKS, true )
				&& '' !== $words
				&& ! preg_match( '/<(img|picture|figure|video|svg)\b/i', $inner )
				&& ! preg_match( '/wp-(element-button|block-button__link)/', $found['tag'] );

			$links[] = [ 'url' => $url ] + self::sentence( $read['segments'][ $attribute['segment'] ]['plain'] ?? '', $words ) + [
				'fix'  => $full ? 'full' : 'address',
				'edit' => [
					'at'    => $attribute['at'],
					'old'   => $attribute['value'],
					'open'  => [ $found['start'], $found['tag'] ],
					'close' => [ $found['close'], $found['closer'] ],
				],
			];
		}

		foreach ( $read['comments'] as $comment ) {
			if ( ! in_array( $comment['block'], self::SETTING_BLOCKS, true ) ) {
				continue;
			}
			$settings = json_decode( $comment['json'], true );
			$url      = is_string( $settings['url'] ?? null ) ? Address::resolve( $settings['url'], $base ) : '';
			if ( '' === $url || Address::skipped( $url ) ) {
				continue;
			}
			$label   = is_string( $settings['label'] ?? null ) ? $settings['label'] : (string) ( $settings['service'] ?? '' );
			$links[] = [
				'url'    => $url,
				'before' => '',
				'words'  => trim( html_entity_decode( \wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
				'after'  => '',
				'fix'    => 'address',
				'edit'   => null,
			];
		}

		return $links;
	}

	/**
	 * Every place in the block settings that holds a link's address, as `[ at, old, address ]`. A file
	 * block keeps it both in its HTML and in its settings, and the two must agree.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $content Block content.
	 * @param string $base    The address of the page it is shown on.
	 * @return array<int,array{int, string, string}>
	 */
	public static function settings_holding( string $content, string $base ): array {
		$read = Text::read( $content );
		$out  = [];
		foreach ( $read['comments'] ?? [] as $comment ) {
			$name = self::SETTING_NAMES[ $comment['block'] ] ?? '';
			if ( '' === $name || ! preg_match( '/(?<="' . $name . '":)\s*("(?:[^"\\\\]|\\\\.)*")/', $comment['json'], $found, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			[ $literal, $at ] = $found[1];
			$value            = json_decode( $literal );
			$url              = is_string( $value ) ? Address::resolve( $value, $base ) : '';
			if ( '' !== $url ) {
				$out[] = [ $comment['at'] + $at, $literal, $url ];
			}
		}

		return $out;
	}

	/**
	 * The addresses a visitor's copy of a page links to, with the words of each.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $html The page.
	 * @param string $base Its address.
	 * @return array<int,array<string,mixed>> As links(), with nothing to edit.
	 */
	public static function page_links( string $html, string $base ): array {
		// Comments by visitors decide nothing.
		$html  = (string) preg_replace( '~<(ol|ul|div|section)[^>]*class="[^"]*\b(comment-list|commentlist|wp-block-comments|comments-area)\b.*?</\1>~is', '', $html );
		$links = [];
		foreach ( self::links( $html, $base ) as $link ) {
			// The Latest comments and Avatar blocks link a commenter's own website without saying a visitor gave it.
			if ( preg_match( '/\brel=("|\')[^"\']*\bugc\b|\bwp-block-(latest-comments__comment-author|avatar__link)\b/i', (string) ( $link['edit']['open'][1] ?? '' ) ) ) {
				continue;
			}
			$link['edit'] = null;
			$link['fix']  = 'open';
			$links[]      = $link;
		}

		return $links;
	}

	/**
	 * The whole `<a>` around an href: where it starts, its opening tag, its inside and its closing tag.
	 *
	 * @param string              $content   The content.
	 * @param array<string,mixed> $attribute The href, as Text::read() gives it.
	 * @return array{start: int, tag: string, inner: string, close: int, closer: string}|null
	 */
	private static function anchor( string $content, array $attribute ): ?array {
		$start = strripos( substr( $content, 0, (int) $attribute['at'] ), '<a' );
		if ( false === $start || ! preg_match( '~\G<a\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*+>~i', $content, $tag, 0, $start ) ) {
			return null;
		}
		$from = $start + strlen( $tag[0] );
		if ( ! preg_match( '~</a\s*>~i', $content, $closer, PREG_OFFSET_CAPTURE, $from ) ) {
			return null;
		}

		return [
			'start'  => $start,
			'tag'    => $tag[0],
			'inner'  => substr( $content, $from, $closer[0][1] - $from ),
			'close'  => (int) $closer[0][1],
			'closer' => $closer[0][0],
		];
	}

	/**
	 * A little of the sentence on each side of the link's words.
	 *
	 * @param string $plain The text the link stands in.
	 * @param string $words The link's words.
	 * @return array{before: string, words: string, after: string}
	 */
	private static function sentence( string $plain, string $words ): array {
		$plain = trim( (string) preg_replace( '/\s+/u', ' ', $plain ) );
		$at    = '' === $words ? false : mb_strpos( $plain, $words );
		if ( false === $at ) {
			return [
				'before' => '',
				'words'  => '' === $words ? '' : mb_substr( $words, 0, 2 * self::AROUND ),
				'after'  => '',
			];
		}
		$before = mb_substr( $plain, 0, $at );
		$after  = mb_substr( $plain, $at + mb_strlen( $words ) );

		return [
			'before' => mb_strlen( $before ) > self::AROUND ? '…' . mb_substr( $before, -self::AROUND ) : $before,
			'words'  => mb_substr( $words, 0, 2 * self::AROUND ),
			'after'  => mb_strlen( $after ) > self::AROUND ? mb_substr( $after, 0, self::AROUND ) . '…' : $after,
		];
	}
}
