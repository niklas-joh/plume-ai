<?php
/**
 * What adding or swapping a section needs worked out.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

use Plume\PageKit\ThemeColours;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read from the page by Plume, so that nothing about a new section's place rests on the model.
 *
 * @since NEXT_VERSION
 */
final class SectionChange {

	/**
	 * Blocks a section may hold and still be swapped, because a new section can carry what they
	 * hold. Anything else, such as a video, an embed, a file or a form, would be lost unnoticed.
	 *
	 * @since NEXT_VERSION
	 */
	private const SWAPPABLE = [
		'group',
		'columns',
		'column',
		'heading',
		'paragraph',
		'list',
		'list-item',
		'buttons',
		'button',
		'image',
		'gallery',
		'cover',
		'media-text',
		'quote',
		'pullquote',
		'details',
		'table',
		'separator',
		'spacer',
	];

	/**
	 * Most lost figures and addresses listed.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_GONE = 10;

	/**
	 * Contrast with the page below which a background cannot be told from it, and below which
	 * it is a light tint, the same limit ThemeColours uses to pick its soft colour.
	 *
	 * @since NEXT_VERSION
	 */
	private const SAME_AS_PAGE = 1.03;
	private const TINT         = 1.25;

	/**
	 * Whether everything in a section can be read, and carried into another layout.
	 *
	 * @since NEXT_VERSION
	 * @param array $section The section's part, from PageParts.
	 * @param array $parts   All parts, keyed by number in document order.
	 * @return bool
	 */
	public static function may_swap( array $section, array $parts ): bool {
		$number = (int) $section['part'];
		do {
			$part = $parts[ $number ];
			if ( ! \in_array( $part['type'], self::SWAPPABLE, true ) ) {
				return false;
			}
			foreach ( [ 'locked', 'text_locked', 'picture_locked', 'table_locked' ] as $lock ) {
				if ( isset( $part[ $lock ] ) ) {
					return false;
				}
			}
			++$number;
			// The parts inside a section follow it, and have no section number of their own.
		} while ( isset( $parts[ $number ] ) && null === $parts[ $number ]['section'] );

		return true;
	}

	/**
	 * The tone of a section, as a new neighbour sees it.
	 *
	 * A background that is none of the tones, such as a theme's see-through grey on a page
	 * made by hand, counts as the tone it looks like.
	 *
	 * @since NEXT_VERSION
	 * @param array $node     Top-level block from BlockTree.
	 * @param array $surfaces ThemeColours::surfaces().
	 * @return string|null Null for a picture behind words, a gradient or a colour that looks like neither page nor tint.
	 */
	public static function tone( array $node, array $surfaces ): ?string {
		$attrs = $node['attrs'];
		// The editor names block settings.
		$slug = $attrs['backgroundColor'] ?? null;
		$hex  = $attrs['style']['color']['background'] ?? null;
		if ( 'core/cover' === $node['name'] || isset( $attrs['gradient'] ) || isset( $attrs['style']['color']['gradient'] ) ) {
			return null;
		}
		if ( null === $slug && null === $hex ) {
			return 'plain';
		}
		foreach ( $surfaces as $tone => $surface ) {
			$bg = $surface['bg'];
			if ( ( null !== $slug && ( $bg['slug'] ?? null ) === $slug )
				|| ( \is_string( $hex ) && 0 === strcasecmp( $hex, (string) $bg['hex'] ) )
			) {
				return $tone;
			}
		}

		$page = (string) $surfaces['plain']['bg']['hex'];
		$seen = ThemeColours::seen( \is_string( $slug ) ? $slug : null, $hex, $page );
		if ( null === $seen ) {
			return null;
		}
		$apart = ThemeColours::contrast( $seen, $page );
		if ( $apart < self::SAME_AS_PAGE ) {
			return 'plain';
		}

		return $apart < self::TINT ? 'soft' : null;
	}

	/**
	 * Keep an added section from running into a neighbour of the same background.
	 *
	 * A plain or soft section takes the other of the two when that one matches neither
	 * neighbour. The model is asked to do this, and does not always.
	 *
	 * @since NEXT_VERSION
	 * @param array       $section The section the model described.
	 * @param string|null $before  Tone above it, from tone().
	 * @param string|null $after   Tone below it, from tone().
	 * @return array The section, with its tone changed where needed.
	 */
	public static function set_apart( array $section, ?string $before, ?string $after ): array {
		// Not yet checked, so it may be anything the model sent.
		$tone  = $section['tone'] ?? null;
		$other = [
			'plain' => 'soft',
			'soft'  => 'plain',
		][ \is_string( $tone ) ? $tone : '' ] ?? null;

		if ( null !== $other && ( $tone === $before || $tone === $after ) && $other !== $before && $other !== $after ) {
			$section['tone'] = $other;
		}

		return $section;
	}

	/**
	 * Whether a block, or one inside it, is the page's main heading.
	 *
	 * @since NEXT_VERSION
	 * @param array $node Block from BlockTree.
	 * @return bool
	 */
	public static function holds_main_heading( array $node ): bool {
		if ( 'core/heading' === $node['name'] && 1 === ( $node['attrs']['level'] ?? 2 ) ) {
			return true;
		}
		foreach ( $node['children'] as $child ) {
			if ( self::holds_main_heading( $child ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The figures and email addresses a swapped section held that the new one does not.
	 *
	 * Numbers next to each other are read as one, so that a telephone number stays whole.
	 *
	 * @since NEXT_VERSION
	 * @param string   $before    Words of the old section.
	 * @param string   $after     Words of the new one.
	 * @param string[] $addresses Link and picture addresses of the new one, for a number or email behind a link.
	 * @return string[]
	 */
	public static function gone( string $before, string $after, array $addresses ): array {
		$kept  = $after . ' ' . implode( ' ', $addresses );
		$holds = static function ( string $fact ) use ( $kept ): bool {
			$letters = preg_split( '//u', (string) preg_replace( '/[\s().\-]+/u', '', $fact ), -1, PREG_SPLIT_NO_EMPTY );
			$pattern = implode( '[\s().\-]*', array_map( static fn( string $letter ): string => preg_quote( $letter, '/' ), (array) $letters ) );

			// Spacing and punctuation may differ, but a figure inside a longer one, as 5 in 50, is another figure.
			return 1 === preg_match( '/(?<!\p{N})(?<!\p{N}[.,])' . $pattern . '(?![.,]?\p{N})/iu', $kept );
		};

		$facts = [];
		$run   = [];
		foreach ( [ ...preg_split( '/\s+/u', $before, -1, PREG_SPLIT_NO_EMPTY ), '' ] as $word ) {
			$word = trim( $word, '.,;:!?"\'“”‘’' );
			if ( preg_match( '/\p{N}/u', $word ) && ! str_contains( $word, '@' ) ) {
				$run[] = $word;
				continue;
			}
			if ( [] !== $run ) {
				$facts[] = implode( ' ', $run );
				$run     = [];
			}
			if ( preg_match( '/^[^@]+@[^@]+\.[^@]+$/u', $word ) ) {
				$facts[] = $word;
			}
		}

		$gone = array_filter(
			array_unique( $facts ),
			static fn( string $fact ): bool => ! $holds( $fact )
		);

		return \array_slice( array_values( $gone ), 0, self::MAX_GONE );
	}
}
