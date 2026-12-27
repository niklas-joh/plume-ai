<?php
/**
 * The parts of a page section that an add-on arranges.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One checked section of a page, handed to the Hooks::PAGE_LAYOUT filter.
 *
 * Each part is returned as block markup, drawn in the design the person picked, with the words
 * escaped. A part the section does not have is ''. An add-on arranges the parts and returns the
 * result; it cannot add words of its own, and Plume puts the section block around it.
 *
 * A layout must show everything the section holds, with pictures in the order section, then
 * items, and may not depend on how long the words are.
 *
 * Capability: 'pages.layouts'.
 *
 * @since NEXT_VERSION
 */
interface SectionCanvas {

	/**
	 * How many items the section has.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public function item_count(): int;

	/**
	 * How many points the section has.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public function point_count(): int;

	/**
	 * Whether the section has a field.
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'title', 'detail', 'text', 'points', 'buttons' or 'picture'.
	 * @return bool
	 */
	public function has( string $field ): bool;

	/**
	 * Whether an item has a field.
	 *
	 * @since NEXT_VERSION
	 * @param int    $index Item, from 0.
	 * @param string $field As for has().
	 * @return bool
	 */
	public function item_has( int $index, string $field ): bool;

	/**
	 * The first item that is marked to stand out.
	 *
	 * @since NEXT_VERSION
	 * @return int|null
	 */
	public function featured(): ?int;

	/**
	 * The short line above an opening's title.
	 *
	 * @since NEXT_VERSION
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	public function eyebrow( string $align = '' ): string;

	/**
	 * The section's title.
	 *
	 * @since NEXT_VERSION
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	public function title( string $align = '' ): string;

	/**
	 * The section's words.
	 *
	 * @since NEXT_VERSION
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	public function words( string $align = '' ): string;

	/**
	 * The points as a list.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function points(): string;

	/**
	 * One point as a paragraph.
	 *
	 * @since NEXT_VERSION
	 * @param int $index Point, from 0.
	 * @return string
	 */
	public function point( int $index ): string;

	/**
	 * The section's buttons.
	 *
	 * @since NEXT_VERSION
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	public function buttons( string $align = '' ): string;

	/**
	 * The section's picture, as wide as its place.
	 *
	 * @since NEXT_VERSION
	 * @param string $ratio Shape, such as '16/9' or '1'.
	 * @param string $room  'above' or 'below' to keep room between the picture and what is stacked
	 *                      there, which some themes would otherwise leave touching. '' for none.
	 * @return string
	 */
	public function picture( string $ratio, string $room = '' ): string;

	/**
	 * An item's picture, as wide as its place.
	 *
	 * @since NEXT_VERSION
	 * @param int    $index Item, from 0.
	 * @param string $ratio Shape.
	 * @return string
	 */
	public function item_picture( int $index, string $ratio ): string;

	/**
	 * An item's title.
	 *
	 * @since NEXT_VERSION
	 * @param int    $index Item, from 0.
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	public function item_title( int $index, string $align = '' ): string;

	/**
	 * An item's words.
	 *
	 * @since NEXT_VERSION
	 * @param int    $index Item, from 0.
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	public function item_words( int $index, string $align = '' ): string;

	/**
	 * A plan's price.
	 *
	 * @since NEXT_VERSION
	 * @param int    $index Item, from 0.
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	public function item_price( int $index, string $align = '' ): string;

	/**
	 * An item's points as a list.
	 *
	 * @since NEXT_VERSION
	 * @param int $index Item, from 0.
	 * @return string
	 */
	public function item_points( int $index ): string;

	/**
	 * An item's buttons.
	 *
	 * @since NEXT_VERSION
	 * @param int    $index Item, from 0.
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	public function item_buttons( int $index, string $align = '' ): string;

	/**
	 * A quotation with who said it.
	 *
	 * @since NEXT_VERSION
	 * @param int    $index Item, from 0.
	 * @param string $align 'center', or '' for none.
	 * @param bool   $large Whether it is set large on the section itself, not on a card.
	 * @return string
	 */
	public function quote( int $index, string $align = '', bool $large = false ): string;

	/**
	 * Blocks one after another.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $blocks Block markup.
	 * @return string
	 */
	public function stack( array $blocks ): string;

	/**
	 * Columns side by side, one under another on a phone.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $cells  Blocks of each column.
	 * @param int[]    $widths Width of each in percent, or none for equal ones.
	 * @param string   $valign 'top', 'center' or 'bottom'.
	 * @return string
	 */
	public function columns( array $cells, array $widths = [], string $valign = 'top' ): string;

	/**
	 * Words with a picture beside them, on the side the section asks for.
	 *
	 * @since NEXT_VERSION
	 * @param string $picture The picture.
	 * @param string $words   The words.
	 * @param int    $share   Width of the picture, in percent.
	 * @return string
	 */
	public function beside( string $picture, string $words, int $share ): string;

	/**
	 * One card. Parts drawn inside `$draw` take the card's colours.
	 *
	 * @since NEXT_VERSION
	 * @param callable $draw     Given no arguments, returns the card's blocks.
	 * @param bool     $featured Whether it stands out.
	 * @return string
	 */
	public function card( callable $draw, bool $featured = false ): string;

	/**
	 * Cards in rows, those in a row of one height.
	 *
	 * @since NEXT_VERSION
	 * @param callable[] $draws    One for each card, as for card().
	 * @param int        $across   Cards in a row.
	 * @param int[]      $featured Which of `$draws` stand out, from 0.
	 * @return string
	 */
	public function cards( array $draws, int $across, array $featured = [] ): string;

	/**
	 * Draw the section in a narrow column.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function narrow(): void;
}
