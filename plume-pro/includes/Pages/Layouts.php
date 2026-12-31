<?php
/**
 * The extra section layouts.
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
 * Arranges a section's parts. Plume AI draws each part in the design the person picked, so one
 * layout works in every design that has room for it: Clear for all of them, and the others for
 * prices and quotes. A name that starts with v2- is one arrangement in Clear and another in
 * Magazine and Mosaic, or '' there for the design's own.
 *
 * Pages keep the name of the layout they were made with, and changing a page's design draws
 * it again to find the words in it. So what a name draws may never change: a changed layout
 * gets a new name, and no name is removed. A layout answers '' when the section holds
 * something it would not show, and Plume AI then draws its own.
 *
 * @since NEXT_VERSION
 */
final class Layouts {

	/**
	 * Each layout's name and the method that draws it.
	 *
	 * @since NEXT_VERSION
	 */
	public const ALL = [
		'hero-picture-over'     => 'hero_picture_over',
		'hero-centred-over'     => 'hero_centred_over',
		'hero-split'            => 'hero_split',
		'media-picture-over'    => 'media_picture_over',
		'media-point-boxes'     => 'media_point_boxes',
		'media-point-cards'     => 'media_point_cards',
		'cards-rows'            => 'cards_rows',
		'cards-side'            => 'cards_side',
		'cards-plain'           => 'cards_plain',
		'cards-lead'            => 'cards_lead',
		'pricing-side'          => 'pricing_side',
		'pricing-stacked'       => 'pricing_stacked',
		'pricing-featured-top'  => 'pricing_featured_top',
		'quotes-large'          => 'quotes_large',
		'quotes-grid'           => 'quotes_grid',
		'quotes-lead'           => 'quotes_lead',
		'v2-hero-picture-over'  => 'hero_picture_over',
		'v2-hero-centred-over'  => 'hero_centred_over',
		'v2-hero-split'         => 'hero_split',
		'v2-media-picture-over' => 'media_picture_over',
		'v2-media-point-boxes'  => 'media_point_boxes',
		'v2-media-point-cards'  => 'media_point_cards',
		'v2-cards-rows'         => 'cards_rows',
		'v2-cards-side'         => 'cards_side',
		'v2-cards-plain'        => 'cards_plain',
		'v2-cards-lead'         => 'cards_lead',
	];

	/**
	 * What draws the v2- layouts in the designs that have arrangements of their own.
	 */
	private const IN_DESIGN = [
		'magazine' => MagazineLayouts::class,
		'mosaic'   => MosaicLayouts::class,
	];

	/**
	 * Draw a section in one of these layouts.
	 *
	 * @since NEXT_VERSION
	 * @param mixed         $inner   What has been drawn so far.
	 * @param string        $variant Name of the layout.
	 * @param SectionCanvas $canvas  The section's parts.
	 * @param string        $design  The page's design. A Plume AI that does not say only asks in Clear.
	 * @return mixed The section's blocks, or `$inner` for a name that is not ours.
	 */
	public static function draw( mixed $inner, string $variant, SectionCanvas $canvas, string $design = 'clear' ): mixed {
		$method = self::ALL[ $variant ] ?? null;
		if ( null === $method ) {
			return $inner;
		}
		if ( 'clear' === $design || ! str_starts_with( $variant, 'v2-' ) ) {
			return self::$method( $canvas );
		}
		$own = self::IN_DESIGN[ $design ] ?? null;

		return null !== $own && method_exists( $own, $method ) ? $own::$method( $canvas ) : '';
	}

	/**
	 * A wide picture, then the title beside the words and buttons.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function hero_picture_over( SectionCanvas $c ): string {
		if ( ! $c->has( 'picture' ) ) {
			return '';
		}

		return $c->stack(
			[
				$c->picture( '2/1', 'below' ),
				$c->columns(
					[
						$c->stack( [ $c->eyebrow(), $c->title() ] ),
						$c->stack( [ $c->words(), $c->buttons() ] ),
					],
					[ 55, 45 ]
				),
			]
		);
	}

	/**
	 * Centred words over a wide picture.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function hero_centred_over( SectionCanvas $c ): string {
		if ( ! $c->has( 'picture' ) ) {
			return '';
		}

		return $c->stack(
			[
				$c->eyebrow( 'center' ),
				$c->title( 'center' ),
				$c->words( 'center' ),
				$c->buttons( 'center' ),
				$c->picture( '16/9', 'above' ),
			]
		);
	}

	/**
	 * The title on the left, the words and buttons on the right. For an opening with no picture.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function hero_split( SectionCanvas $c ): string {
		if ( $c->has( 'picture' ) || ! ( $c->has( 'text' ) || $c->has( 'buttons' ) ) ) {
			return '';
		}

		return $c->columns(
			[
				$c->stack( [ $c->eyebrow(), $c->title() ] ),
				$c->stack( [ $c->words(), $c->buttons() ] ),
			],
			[ 55, 45 ],
			'bottom'
		);
	}

	/**
	 * A wide picture, then the title beside everything else.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function media_picture_over( SectionCanvas $c ): string {
		if ( ! $c->has( 'picture' ) ) {
			return '';
		}

		return $c->stack(
			[
				$c->picture( '2/1', 'below' ),
				$c->columns(
					[
						$c->title(),
						$c->stack( [ $c->words(), $c->points(), $c->buttons() ] ),
					],
					[ 40, 60 ]
				),
			]
		);
	}

	/**
	 * A tall picture beside the words, each point in a box.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function media_point_boxes( SectionCanvas $c ): string {
		if ( ! $c->has( 'picture' ) || $c->point_count() < 2 ) {
			return '';
		}
		$words = $c->stack( [ $c->title(), $c->words(), $c->cards( self::points( $c ), 2 ), $c->buttons() ] );

		return $c->beside( $c->picture( '3/4' ), $words, 42 );
	}

	/**
	 * The title beside the words, then each point in a box. For a section with no picture.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function media_point_cards( SectionCanvas $c ): string {
		$count = $c->point_count();
		if ( $c->has( 'picture' ) || $count < 2 ) {
			return '';
		}

		return $c->stack(
			[
				$c->columns( [ $c->title(), $c->words() ], [ 40, 60 ] ),
				$c->cards( self::points( $c ), 4 === $count ? 2 : min( 3, $count ) ),
				$c->buttons(),
			]
		);
	}

	/**
	 * One row for each card: a small picture and the words beside it.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function cards_rows( SectionCanvas $c ): string {
		if ( ! $c->item_has( 0, 'picture' ) ) {
			return '';
		}
		$c->narrow();
		$rows  = [ $c->title(), $c->words() ];
		$count = $c->item_count();
		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = $c->columns(
				[
					$c->item_picture( $i, '4/3' ),
					$c->stack( [ $c->item_title( $i ), $c->item_words( $i ) ] ),
				],
				[ 30, 70 ],
				'center'
			);
		}

		return $c->stack( $rows );
	}

	/**
	 * The heading on the left, the cards in two columns beside it.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function cards_side( SectionCanvas $c ): string {
		if ( $c->item_has( 0, 'picture' ) ) {
			return '';
		}

		return $c->columns(
			[
				$c->stack( [ $c->title(), $c->words() ] ),
				$c->cards( self::items( $c, range( 0, $c->item_count() - 1 ) ), 2 ),
			],
			[ 34, 66 ]
		);
	}

	/**
	 * Short cards, centred, without boxes.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function cards_plain( SectionCanvas $c ): string {
		if ( $c->item_has( 0, 'picture' ) || $c->item_count() > 4 ) {
			return '';
		}
		$cells = [];
		$count = $c->item_count();
		for ( $i = 0; $i < $count; $i++ ) {
			$cells[] = $c->stack( [ $c->item_title( $i, 'center' ), $c->item_words( $i, 'center' ) ] );
		}

		return $c->stack( [ $c->title( 'center' ), $c->words( 'center' ), $c->columns( $cells ) ] );
	}

	/**
	 * The first card large and standing out, the others in a row under it.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function cards_lead( SectionCanvas $c ): string {
		$count = $c->item_count();
		if ( $c->item_has( 0, 'picture' ) || $count < 3 ) {
			return '';
		}
		$across = [
			3 => 2,
			4 => 3,
			5 => 2,
			7 => 3,
		][ $count ] ?? 3;

		return $c->stack(
			[
				$c->title(),
				$c->words(),
				$c->cards( self::items( $c, [ 0 ] ), 1, [ 0 ] ),
				$c->cards( self::items( $c, range( 1, $count - 1 ) ), $across ),
			]
		);
	}

	/**
	 * A single plan as a card beside the heading.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function pricing_side( SectionCanvas $c ): string {
		if ( 1 !== $c->item_count() ) {
			return '';
		}

		return $c->columns(
			[
				$c->stack( [ $c->title(), $c->words() ] ),
				$c->cards( self::plans( $c, [ 0 ] ), 1, 0 === $c->featured() ? [ 0 ] : [] ),
			],
			[ 45, 55 ],
			'center'
		);
	}

	/**
	 * The plans one under another beside the heading.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function pricing_stacked( SectionCanvas $c ): string {
		$featured = $c->featured();
		$cards    = [];
		$count    = $c->item_count();
		for ( $i = 0; $i < $count; $i++ ) {
			$cards[] = $c->card( self::plan( $c, $i ), $i === $featured );
		}

		return $c->columns( [ $c->stack( [ $c->title(), $c->words() ] ), $c->stack( $cards ) ], [ 38, 62 ] );
	}

	/**
	 * The featured plan across the top, the others in a row under it.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function pricing_featured_top( SectionCanvas $c ): string {
		$featured = $c->featured();
		if ( null === $featured || $c->item_count() < 3 ) {
			return '';
		}
		$others = array_values( array_diff( range( 0, $c->item_count() - 1 ), [ $featured ] ) );
		$top    = $c->card(
			static fn(): string => $c->columns(
				[
					$c->stack( [ $c->item_title( $featured ), $c->item_price( $featured ) ] ),
					$c->stack( [ $c->item_words( $featured ), $c->item_points( $featured ), $c->item_buttons( $featured ) ] ),
				],
				[ 40, 60 ],
				'center'
			),
			true
		);

		return $c->stack(
			[
				$c->title( 'center' ),
				$c->words( 'center' ),
				$top,
				$c->cards( self::plans( $c, $others ), count( $others ) ),
			]
		);
	}

	/**
	 * One quotation, large and centred.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function quotes_large( SectionCanvas $c ): string {
		if ( 1 !== $c->item_count() ) {
			return '';
		}
		$c->narrow();

		return $c->stack( [ $c->title( 'center' ), $c->quote( 0, 'center', true ) ] );
	}

	/**
	 * The heading on the left, the quotations in two columns beside it.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function quotes_grid( SectionCanvas $c ): string {
		$rows  = [];
		$count = $c->item_count();
		for ( $i = 0; $i < $count; $i += 2 ) {
			$rows[] = $c->columns( [ $c->quote( $i ), $c->quote( $i + 1 ) ] );
		}

		return $c->columns( [ $c->title(), $c->stack( $rows ) ], [ 30, 70 ] );
	}

	/**
	 * The first quotation large, the others in a row under it.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return string
	 */
	private static function quotes_lead( SectionCanvas $c ): string {
		$count = $c->item_count();
		if ( $count < 3 ) {
			return '';
		}
		$across = 4 === $count ? 3 : 2;
		$rows   = [];
		foreach ( array_chunk( range( 1, $count - 1 ), $across ) as $row ) {
			$rows[] = $c->columns( array_pad( array_map( static fn( int $i ): string => $c->quote( $i ), $row ), $across, '' ) );
		}

		return $c->stack( array_merge( [ $c->title( 'center' ), $c->quote( 0, 'center', true ) ], $rows ) );
	}

	/**
	 * A card for each point.
	 *
	 * @param SectionCanvas $c Parts.
	 * @return callable[]
	 */
	private static function points( SectionCanvas $c ): array {
		return array_map(
			static fn( int $i ): \Closure => static fn(): string => $c->point( $i ),
			range( 0, $c->point_count() - 1 )
		);
	}

	/**
	 * A card for each of some items: title and words.
	 *
	 * @param SectionCanvas $c     Parts.
	 * @param int[]         $items Which items.
	 * @return callable[]
	 */
	private static function items( SectionCanvas $c, array $items ): array {
		return array_map(
			static fn( int $i ): \Closure => static fn(): string => $c->stack( [ $c->item_title( $i ), $c->item_words( $i ) ] ),
			$items
		);
	}

	/**
	 * A card for each of some plans.
	 *
	 * @param SectionCanvas $c     Parts.
	 * @param int[]         $items Which items.
	 * @return callable[]
	 */
	private static function plans( SectionCanvas $c, array $items ): array {
		return array_map( static fn( int $i ): \Closure => self::plan( $c, $i ), $items );
	}

	/**
	 * What is on a plan's card.
	 *
	 * @param SectionCanvas $c Parts.
	 * @param int           $i Item.
	 * @return \Closure
	 */
	private static function plan( SectionCanvas $c, int $i ): \Closure {
		return static fn(): string => $c->stack(
			[
				$c->item_title( $i ),
				$c->item_price( $i ),
				$c->item_words( $i ),
				$c->item_points( $i ),
				$c->item_buttons( $i ),
			]
		);
	}
}
