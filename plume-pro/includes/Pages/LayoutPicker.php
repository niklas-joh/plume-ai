<?php
/**
 * Chooses a layout for each section of a new page.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Picks by the number of items, the length of the words and the pictures a section has. No AI
 * is asked. The same page title and sections always give the same choice.
 *
 * The sections are as the model sent them, checked by Plume AI but not tidied, so every field
 * may be missing.
 *
 * @since NEXT_VERSION
 */
final class LayoutPicker {

	/**
	 * Choose the layouts.
	 *
	 * @since NEXT_VERSION
	 * @param mixed  $sections The page's sections.
	 * @param string $title    Page title.
	 * @return mixed The sections, some with `variant` set.
	 */
	public static function choose( mixed $sections, string $title ): mixed {
		if ( ! is_array( $sections ) ) {
			return $sections;
		}

		$last = [];
		foreach ( $sections as $index => $section ) {
			if ( ! is_array( $section ) || ! is_string( $section['type'] ?? null ) ) {
				continue;
			}
			$type    = $section['type'];
			$fitting = self::fitting( $section );
			if ( ! $fitting ) {
				$last[ $type ] = '';
				continue;
			}
			// Plume AI's own layout is one of the choices.
			$choices = array_merge( [ '' ], $fitting );
			$at      = abs( crc32( "{$title}|{$index}|{$type}" ) ) % count( $choices );
			if ( ( $last[ $type ] ?? null ) === $choices[ $at ] ) {
				++$at;
				$at %= count( $choices );
			}

			$last[ $type ] = $choices[ $at ];
			if ( '' !== $choices[ $at ] ) {
				$sections[ $index ]['variant'] = $choices[ $at ];
			}
		}

		return $sections;
	}

	/**
	 * The layouts a section suits.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $section A section.
	 * @return string[] Names from Layouts::ALL.
	 */
	public static function fitting( array $section ): array {
		$layout = $section['layout'] ?? '';
		// Words on a picture stay as they are.
		if ( 'picture_behind' === $layout ) {
			return [];
		}
		$items    = array_values( array_filter( (array) ( $section['items'] ?? [] ), 'is_array' ) );
		$count    = count( $items );
		$pictured = count( array_filter( $items, [ self::class, 'has_picture' ] ) );
		$picture  = 'no_picture' !== $layout && self::has_picture( $section );
		$title    = self::length( $section['title'] ?? '' );
		$text     = self::length( $section['text'] ?? '' );
		$points   = array_values( array_filter( (array) ( $section['points'] ?? [] ), static fn( mixed $point ): bool => is_string( $point ) && '' !== $point ) );
		$longest  = $points ? max( array_map( [ self::class, 'length' ], $points ) ) : 0;

		$fits = match ( $section['type'] ?? '' ) {
			'hero'    => [
				'hero-picture-over' => $picture && $title <= 90,
				'hero-centred-over' => $picture && $title <= 70 && $text <= 240,
				'hero-split'        => ! $picture && $title <= 60 && ( $text > 0 || ! empty( $section['buttons'] ) ),
			],
			'media'   => [
				'media-picture-over' => $picture && $title <= 90,
				'media-point-boxes'  => $picture && count( $points ) >= 2 && count( $points ) <= 6 && $longest <= 90,
				'media-point-cards'  => ! $picture && count( $points ) >= 2 && count( $points ) <= 4 && $longest <= 120,
			],
			'cards'   => [
				'cards-rows'  => $count >= 2 && $count <= 6 && $pictured === $count,
				'cards-side'  => 0 === $pictured && $title > 0 && in_array( $count, [ 2, 4, 6 ], true ),
				'cards-plain' => 0 === $pictured && 3 === $count && self::longest( $items, 'text' ) <= 140,
				'cards-lead'  => 0 === $pictured && in_array( $count, [ 3, 4, 5, 7 ], true ),
			],
			'pricing' => [
				'pricing-side'         => 1 === $count && $title > 0,
				'pricing-stacked'      => ( 2 === $count || 3 === $count ) && $title > 0,
				'pricing-featured-top' => ( 3 === $count || 4 === $count ) && 1 === count( array_filter( array_column( $items, 'featured' ) ) ),
			],
			'quotes'  => [
				'quotes-large' => 1 === $count && self::longest( $items, 'text' ) <= 260,
				'quotes-grid'  => ( 2 === $count || 4 === $count ) && $title > 0,
				'quotes-lead'  => $count >= 3 && $count <= 5,
			],
			default   => [],
		};

		return array_keys( array_filter( $fits ) );
	}

	/**
	 * Whether a section or item names a picture.
	 *
	 * @param mixed $holder Section or item.
	 * @return bool
	 */
	private static function has_picture( mixed $holder ): bool {
		return ! empty( $holder['picture']['id'] );
	}

	/**
	 * The characters in some words.
	 *
	 * @param mixed $words Anything.
	 * @return int
	 */
	private static function length( mixed $words ): int {
		return is_string( $words ) ? mb_strlen( trim( $words ) ) : 0;
	}

	/**
	 * The longest of one field across the items.
	 *
	 * @param array<int, array<string, mixed>> $items Items.
	 * @param string                           $field Field.
	 * @return int
	 */
	private static function longest( array $items, string $field ): int {
		return $items ? max( array_map( static fn( array $item ): int => self::length( $item[ $field ] ?? '' ), $items ) ) : 0;
	}
}
