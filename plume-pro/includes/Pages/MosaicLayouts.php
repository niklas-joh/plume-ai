<?php
/**
 * The extra section layouts in Mosaic.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Pages;

use Plume\Extension\SectionCanvas;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Arranges openings, picture sections and cards as tiles on a wall.
 *
 * Each method draws the v2- layout of the same name in Layouts::ALL, and answers '' for a section it
 * would not suit. The same rule holds as there: what one draws may never change, and a layout with no
 * method here stays without one.
 *
 * @since NEXT_VERSION
 */
final class MosaicLayouts {

	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag -- Each is given the section's parts.

	/**
	 * A wide picture over two tiles: the title, and the words with the buttons.
	 */
	public static function hero_picture_over( SectionCanvas $c ): string {
		return $c->has( 'picture' ) ? $c->stack( [ $c->picture( '21/9', 'below' ), self::title_and_words( $c ) ] ) : '';
	}

	/**
	 * Two tiles side by side. For an opening with no picture.
	 */
	public static function hero_split( SectionCanvas $c ): string {
		return ! $c->has( 'picture' ) && ( $c->has( 'text' ) || $c->has( 'buttons' ) ) ? self::title_and_words( $c ) : '';
	}

	/**
	 * A wide picture over the words and the points.
	 */
	public static function media_picture_over( SectionCanvas $c ): string {
		if ( ! $c->has( 'picture' ) ) {
			return '';
		}

		return $c->stack(
			[
				$c->picture( '21/9', 'below' ),
				$c->has( 'points' ) ? $c->cards(
					[
						static fn(): string => $c->stack( [ $c->title(), $c->words(), $c->buttons() ] ),
						static fn(): string => $c->stack( array_map( [ $c, 'point' ], range( 0, $c->point_count() - 1 ) ) ),
					],
					2,
					[ 1 ]
				) : self::title_and_words( $c ),
			]
		);
	}

	/**
	 * The words over a row of tiles, one for each point.
	 */
	public static function media_point_cards( SectionCanvas $c ): string {
		$count = $c->point_count();
		if ( $c->has( 'picture' ) || $count < 3 || $count > 4 ) {
			return '';
		}

		return $c->stack(
			[
				$c->card( static fn(): string => $c->stack( [ $c->title(), $c->words(), $c->buttons() ] ), true ),
				$c->cards( array_map( static fn( int $i ): \Closure => static fn(): string => $c->point( $i ), range( 0, $count - 1 ) ), $count ),
			]
		);
	}

	/**
	 * Pictures inside the tiles.
	 */
	public static function cards_rows( SectionCanvas $c ): string {
		return $c->item_has( 0, 'picture' ) ? $c->stack( [ self::name( $c ), self::tiles( $c, 0 ) ] ) : '';
	}

	/**
	 * The name over a row of tiles.
	 */
	public static function cards_plain( SectionCanvas $c ): string {
		return $c->item_has( 0, 'picture' ) || $c->item_count() > 4 ? '' : $c->stack( [ self::name( $c ), self::tiles( $c, 0 ) ] );
	}

	/**
	 * The name beside the first card, the others in rows under them.
	 */
	public static function cards_lead( SectionCanvas $c ): string {
		if ( $c->item_has( 0, 'picture' ) || $c->item_count() < 3 || ! $c->has( 'title' ) ) {
			return '';
		}

		return $c->stack(
			[
				$c->cards(
					[
						static fn(): string => $c->stack( [ $c->title(), $c->words() ] ),
						static fn(): string => $c->stack( [ $c->item_title( 0 ), $c->item_words( 0 ) ] ),
					],
					2,
					[ 1 ]
				),
				self::tiles( $c, 1 ),
			]
		);
	}

	/**
	 * The title in a tile, beside one with the words and buttons when there are any.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function title_and_words( SectionCanvas $c ): string {
		$tiles = [ static fn(): string => $c->stack( [ $c->eyebrow(), $c->title() ] ) ];
		if ( $c->has( 'text' ) || $c->has( 'buttons' ) ) {
			$tiles[] = static fn(): string => $c->stack( [ $c->words(), $c->buttons() ] );
		}

		return $c->cards( $tiles, count( $tiles ), [ 0 ] );
	}

	/**
	 * The section's name and words in a tile, or nothing when it has neither.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function name( SectionCanvas $c ): string {
		return $c->has( 'title' ) || $c->has( 'text' ) ? $c->card( static fn(): string => $c->stack( [ $c->title(), $c->words() ] ), true ) : '';
	}

	/**
	 * A tile for each card, three across, or two when that leaves none alone.
	 *
	 * @param SectionCanvas $c    Parts.
	 * @param int           $from First card.
	 * @return string
	 */
	private static function tiles( SectionCanvas $c, int $from ): string {
		$items = range( $from, $c->item_count() - 1 );

		return $c->cards(
			array_map(
				static fn( int $i ): \Closure => static fn(): string => $c->stack( [ $c->item_picture( $i, '3/2' ), $c->item_title( $i ), $c->item_words( $i ) ] ),
				$items
			),
			in_array( count( $items ), [ 1, 2, 4 ], true ) ? min( 2, count( $items ) ) : 3
		);
	}
}
