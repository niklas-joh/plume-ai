<?php
/**
 * A section's parts, in the look of the page being drawn.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

use Plume\Extension\SectionCanvas;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws the parts an add-on arranges, with the same helpers, sizes and colours as the looks.
 *
 * @since NEXT_VERSION
 */
final class LayoutCanvas implements SectionCanvas {

	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag -- Each part is documented once, on SectionCanvas.

	/**
	 * The look's sizes, colours and shapes.
	 *
	 * @var array<string, mixed>
	 */
	private array $style;

	/**
	 * Colours behind what is being drawn: the section's, or a card's.
	 *
	 * @var array<string, mixed>
	 */
	private array $surface;

	/**
	 * Heading colour there, or null for the theme's.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $ink;

	/**
	 * Whether the layout asked for a narrow column.
	 *
	 * @var bool
	 */
	private bool $narrow = false;

	/**
	 * Set up the canvas.
	 *
	 * @since NEXT_VERSION
	 * @param SectionKit           $kit     The look.
	 * @param array<string, mixed> $section A checked section.
	 * @param int                  $level   Level of the section's own heading.
	 */
	public function __construct( private SectionKit $kit, private array $section, private int $level ) {
		$this->style   = $kit->layout_style( $section );
		$this->surface = $this->style['surface'];
		$this->ink     = $this->style['ink'];
	}

	/**
	 * Whether the layout asked for a narrow column.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function is_narrow(): bool {
		return $this->narrow;
	}

	/** {@inheritDoc} */
	public function item_count(): int {
		return \count( $this->section['items'] );
	}

	/** {@inheritDoc} */
	public function point_count(): int {
		return \count( $this->section['points'] );
	}

	/** {@inheritDoc} */
	public function has( string $field ): bool {
		return ! empty( $this->section[ $field ] );
	}

	/** {@inheritDoc} */
	public function item_has( int $index, string $field ): bool {
		return ! empty( $this->section['items'][ $index ][ $field ] );
	}

	/** {@inheritDoc} */
	public function featured(): ?int {
		foreach ( $this->section['items'] as $index => $item ) {
			if ( $item['featured'] ) {
				return $index;
			}
		}

		return null;
	}

	/** {@inheritDoc} */
	public function eyebrow( string $align = '' ): string {
		return '' === $this->section['detail'] ? '' : Blocks::paragraph(
			'<strong>' . SectionKit::text( $this->section['detail'] ) . '</strong>',
			[
				'align' => $this->align( $align ),
				'size'  => '0.95rem',
			]
		);
	}

	/** {@inheritDoc} */
	public function title( string $align = '' ): string {
		$size = $this->style['sizes'][ 'hero' === $this->section['type'] ? 'main' : 'section' ];

		return $this->kit->heading( $this->section['title'], $this->level, $this->ink, $size, $this->align( $align ) );
	}

	/** {@inheritDoc} */
	public function words( string $align = '' ): string {
		$align = $this->align( $align );
		$size  = [
			'hero'  => $this->style['sizes']['lead'],
			'media' => '1.1rem',
		][ $this->section['type'] ] ?? '';
		$words = $this->kit->paragraphs( $this->section['text'], $align, $size );

		// Centred lines are hard to read at the full width.
		return '' === $words || '' === $align
			? $words
			: Blocks::group( $words, [ 'content_size' => $this->style['intro'] ] );
	}

	/** {@inheritDoc} */
	public function points(): string {
		return Blocks::list_of( $this->section['points'] );
	}

	/** {@inheritDoc} */
	public function point( int $index ): string {
		$point = $this->section['points'][ $index ] ?? '';

		return '' === $point ? '' : Blocks::paragraph( $point );
	}

	/** {@inheritDoc} */
	public function buttons( string $align = '' ): string {
		return $this->kit->actions( $this->section['buttons'], $this->surface, 'center' === $this->align( $align ) );
	}

	/** {@inheritDoc} */
	public function picture( string $ratio, string $room = '' ): string {
		$side = [
			'above' => 'top',
			'below' => 'bottom',
		][ $room ] ?? null;

		// A margin, not a spacer block: block themes fold it into their own spacing.
		return $this->image(
			$this->section['picture'],
			$ratio,
			null === $side ? [] : [ $side => $this->kit->space( $this->style['room'] ) ]
		);
	}

	/** {@inheritDoc} */
	public function item_picture( int $index, string $ratio ): string {
		return $this->image( $this->section['items'][ $index ]['picture'] ?? null, $ratio, $this->style['under_item'] ?? [] );
	}

	/** {@inheritDoc} */
	public function item_title( int $index, string $align = '' ): string {
		return $this->kit->heading(
			$this->section['items'][ $index ]['title'] ?? '',
			SectionKit::item_level( $this->section, $this->level ),
			$this->ink,
			$this->style['sizes']['item'],
			$this->align( $align )
		);
	}

	/** {@inheritDoc} */
	public function item_words( int $index, string $align = '' ): string {
		$text = $this->item_text( $index );

		return '' === $text ? '' : Blocks::paragraph( $text, [ 'align' => $this->align( $align ) ] );
	}

	/** {@inheritDoc} */
	public function item_price( int $index, string $align = '' ): string {
		$price = $this->section['items'][ $index ]['detail'] ?? '';

		return '' === $price ? '' : Blocks::paragraph(
			'<strong>' . SectionKit::text( $price ) . '</strong>',
			[
				'align' => $this->align( $align ),
				'size'  => $this->style['sizes']['price'],
			]
		);
	}

	/** {@inheritDoc} */
	public function item_points( int $index ): string {
		return Blocks::list_of( $this->section['items'][ $index ]['points'] ?? [] );
	}

	/** {@inheritDoc} */
	public function item_buttons( int $index, string $align = '' ): string {
		return $this->kit->actions( $this->section['items'][ $index ]['buttons'] ?? [], $this->surface, 'center' === $this->align( $align ) );
	}

	/** {@inheritDoc} */
	public function quote( int $index, string $align = '', bool $large = false ): string {
		$item = $this->section['items'][ $index ] ?? null;
		if ( null === $item ) {
			return '';
		}

		return Blocks::quote(
			$this->item_text( $index ),
			SectionKit::text( $item['citation'] ),
			$large ? $this->surface : $this->kit->layout_card( $this->section, false )['surface'],
			$this->style['quote_radius'],
			$large ? 'clamp(1.4rem, 2.6vw, 2rem)' : '1.15rem',
			$this->align( $align )
		);
	}

	/** {@inheritDoc} */
	public function stack( array $blocks ): string {
		return Blocks::join( $blocks );
	}

	/** {@inheritDoc} */
	public function columns( array $cells, array $widths = [], string $valign = 'top' ): string {
		return $this->kit->layout_columns(
			$this->section,
			array_values( $cells ),
			array_map( static fn( int $width ): string => $width . '%', array_values( $widths ) ),
			\in_array( $valign, [ 'top', 'center', 'bottom' ], true ) ? $valign : 'top'
		);
	}

	/** {@inheritDoc} */
	public function beside( string $picture, string $words, int $share ): string {
		return SectionKit::picture_beside( $this->section, $picture, $words, 'center', '2.5rem', $share );
	}

	/** {@inheritDoc} */
	public function card( callable $draw, bool $featured = false ): string {
		[ $inner, $options ] = $this->on_card( $draw, $featured );

		return Blocks::box( $inner, $options );
	}

	/** {@inheritDoc} */
	public function cards( array $draws, int $across, array $featured = [] ): string {
		$across = max( 1, $across );
		$rows   = [];
		foreach ( array_chunk( array_values( $draws ), $across ) as $number => $row ) {
			$cells = [];
			$each  = [];
			foreach ( $row as $at => $draw ) {
				[ $cells[], $each[] ] = $this->on_card( $draw, \in_array( $number * $across + $at, $featured, true ) );
			}
			// A short last row is filled with empty columns, so that widths match.
			$rows[] = Blocks::columns( array_pad( $cells, $across, '' ), false, $this->style['gap'], $each );
		}

		return Blocks::join( $rows );
	}

	/** {@inheritDoc} */
	public function narrow(): void {
		$this->narrow = true;
	}

	// phpcs:enable Squiz.Commenting.FunctionComment.MissingParamTag

	/**
	 * An item's words, ready for a page.
	 *
	 * @param int $index Item.
	 * @return string
	 */
	private function item_text( int $index ): string {
		$text = $this->section['items'][ $index ]['text'] ?? '';

		return SectionList::has_plain_items( $this->section['type'] ) ? SectionKit::text( $text ) : $text;
	}

	/**
	 * Draw something in a card's colours.
	 *
	 * @param callable $draw     Returns the card's blocks.
	 * @param bool     $featured Whether it stands out.
	 * @return array{0: string, 1: array<string, mixed>} The blocks, and the settings of the column around them.
	 */
	private function on_card( callable $draw, bool $featured ): array {
		$card                          = $this->kit->layout_card( $this->section, $featured );
		$before                        = [ $this->surface, $this->ink ];
		$this->surface                 = $card['surface'];
		$this->ink                     = $card['ink'];
		$inner                         = (string) $draw();
		[ $this->surface, $this->ink ] = $before;

		return [ $inner, $card['options'] ];
	}

	/**
	 * A picture in the look's shape.
	 *
	 * @param array<string, mixed>|null $picture Checked picture.
	 * @param string                    $ratio   Shape.
	 * @param array<string, string>     $margin  Room around it, side => space.
	 * @return string
	 */
	private function image( ?array $picture, string $ratio, array $margin = [] ): string {
		if ( null === $picture ) {
			return '';
		}

		return Blocks::image(
			$this->kit->picture( $picture ),
			1 === preg_match( '#^\d+(/\d+)?$#D', $ratio ) ? $ratio : '4/3',
			$this->style['picture_radius'],
			true,
			$margin
		);
	}

	/**
	 * The alignment this look allows.
	 *
	 * @param string $align What the layout asked for.
	 * @return string
	 */
	private function align( string $align ): string {
		return 'center' === $align && $this->style['centres'] ? 'center' : '';
	}
}
