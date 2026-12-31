<?php
/**
 * The extra section layouts in Magazine.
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
 * Arranges openings, picture sections and cards like a printed page: names in the middle, columns with
 * lines between them, rows under lines.
 *
 * Each method draws the v2- layout of the same name in Layouts::ALL, and answers '' for a section it
 * would not suit. The same rule holds as there: what one draws may never change, and a layout with no
 * method here stays without one.
 *
 * @since NEXT_VERSION
 */
final class MagazineLayouts {

	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag -- Each is given the section's parts.

	/**
	 * A wide picture first, then the title and words in the middle.
	 */
	public static function hero_picture_over( SectionCanvas $c ): string {
		return $c->has( 'picture' ) ? $c->stack(
			[ $c->picture( '16/9', 'below' ), $c->eyebrow( 'center' ), $c->title( 'center' ), $c->words( 'center' ), $c->buttons( 'center' ) ]
		) : '';
	}

	/**
	 * The title over three columns: words, a tall picture, buttons.
	 */
	public static function hero_centred_over( SectionCanvas $c ): string {
		return $c->has( 'picture' ) && $c->has( 'text' ) && $c->has( 'buttons' ) ? $c->stack(
			[ $c->eyebrow( 'center' ), $c->title( 'center' ), $c->columns( [ $c->words(), $c->picture( '4/5' ), $c->buttons() ], [ 27, 46, 27 ] ) ]
		) : '';
	}

	/**
	 * A wide picture and the name, then the words beside everything else.
	 */
	public static function media_picture_over( SectionCanvas $c ): string {
		if ( ! $c->has( 'picture' ) ) {
			return '';
		}
		$more = $c->stack( [ $c->points(), $c->buttons() ] );

		return $c->stack(
			[
				$c->picture( '16/9', 'below' ),
				$c->title( 'center' ),
				'' === $more || ! $c->has( 'text' ) ? $c->stack( [ $c->words( 'center' ), $more ] ) : $c->columns( [ $c->words(), $more ], [ 60, 40 ] ),
			]
		);
	}

	/**
	 * A column for each point.
	 */
	public static function media_point_cards( SectionCanvas $c ): string {
		$count = $c->point_count();
		if ( $c->has( 'picture' ) || $count < 2 || $count > 4 ) {
			return '';
		}

		return $c->stack( [ $c->title( 'center' ), $c->words( 'center' ), $c->columns( array_map( [ $c, 'point' ], range( 0, $count - 1 ) ) ), $c->buttons( 'center' ) ] );
	}

	/**
	 * A row for each card: a small picture, the name and the words.
	 */
	public static function cards_rows( SectionCanvas $c ): string {
		return $c->item_has( 0, 'picture' ) ? self::rows(
			$c,
			static fn( int $i ): string => $c->columns( [ $c->item_picture( $i, '3/2' ), $c->item_title( $i ), $c->item_words( $i ) ], [ 24, 34, 42 ] )
		) : '';
	}

	/**
	 * A row for each card: the name and the words.
	 */
	public static function cards_side( SectionCanvas $c ): string {
		return $c->item_has( 0, 'picture' ) ? '' : self::rows(
			$c,
			static fn( int $i ): string => $c->columns( [ $c->item_title( $i ), $c->item_words( $i ) ], [ 40, 60 ] )
		);
	}

	/**
	 * A column for each card.
	 */
	public static function cards_plain( SectionCanvas $c ): string {
		$count = $c->item_count();
		if ( $c->item_has( 0, 'picture' ) || $count > 4 ) {
			return '';
		}
		$cells = array_map( static fn( int $i ): string => $c->stack( [ $c->item_title( $i ), $c->item_words( $i ) ] ), range( 0, $count - 1 ) );

		return $c->stack( [ $c->title( 'center' ), $c->words( 'center' ), $c->columns( $cells ) ] );
	}

	/**
	 * The section's name, and under it a row for each card.
	 *
	 * @param SectionCanvas $c   Parts.
	 * @param callable      $row Draws the card with a number.
	 * @return string
	 */
	private static function rows( SectionCanvas $c, callable $row ): string {
		$rows  = [ $c->title( 'center' ), $c->words( 'center' ) ];
		$count = $c->item_count();
		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = $c->card( static fn(): string => $row( $i ) );
		}

		return $c->stack( $rows );
	}
}
