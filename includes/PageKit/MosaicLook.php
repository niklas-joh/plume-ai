<?php
/**
 * The Mosaic look.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws a page as one wall of tiles, the headings included, with words on the pictures.
 *
 * @since NEXT_VERSION
 */
final class MosaicLook extends AbstractLook {

	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag -- What a look draws is documented once, on AbstractLook.

	protected const NAME          = 'mosaic';
	protected const FRAME         = '1400px';
	protected const ROOM          = [ '0.5rem', 'clamp(1rem, 2vw, 2rem)', '0.5rem' ];
	protected const GAP           = '1rem';
	protected const RADIUS        = '20px';
	protected const HEAD_SIZE     = 'clamp(1.9rem, 3.4vw, 3rem)';
	protected const TITLE_SIZE    = 'clamp(1.4rem, 2.2vw, 2rem)';
	protected const PRICE_SIZE    = 'clamp(2rem, 3.4vw, 3rem)';
	protected const LAYOUT_TONE   = 'soft';
	protected const FEATURED_TONE = 'accent';
	protected const TAKES_V2      = true;

	private const PAD       = 'clamp(1.5rem, 2.6vw, 2.5rem)';
	private const LARGE_PAD = 'clamp(1.75rem, 3.4vw, 3.25rem)';
	private const HUGE_SIZE = 'clamp(2.5rem, 5.4vw, 5rem)';
	private const WORDS     = '1.15rem';

	/**
	 * The opening of a page.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function opener( array $s, int $level ): string {
		$title = $this->tile(
			Blocks::join( [ self::strong( $s['detail'], '0.95rem' ), $this->large( $s, $level ) ] ),
			'accent',
			self::LARGE_PAD
		);
		$left  = Blocks::join( [ $title, $this->words_and_buttons( $s ) ] );

		return null === $s['picture'] ? $left : $this->pictured( $s, $left, 38 );
	}

	/**
	 * Cards, with a picture each or none.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function stories( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$tiles = [];
		foreach ( $s['items'] as $index => $item ) {
			$tone    = 1 === $index % 3 ? 'accent' : 'soft';
			$ink     = null === $item['picture'] ? $this->surfaces()[ $tone ]['text'] : [ 'hex' => '#ffffff' ];
			$words   = Blocks::join( [ $this->heading( $item['title'], $below, $ink, self::TITLE_SIZE ), self::line( $item['text'] ) ] );
			$tiles[] = null === $item['picture'] ? [ $words, $tone ] : [ $this->picture_with( $item['picture'], $words, $this->radius( self::RADIUS ) ), '' ];
		}

		return $this->wall( $this->name( $s, $level, 'strong' ), $tiles );
	}

	/**
	 * A picture beside words and points.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function feature( array $s, int $level ): string {
		// A few points have a tile each. More of them stay a list.
		$few   = count( $s['points'] ) <= 4;
		$soft  = $this->surfaces()['soft'];
		$words = $this->tile(
			Blocks::join(
				[
					$this->heading( $s['title'], $level, $soft['text'], self::HEAD_SIZE ),
					$this->paragraphs( $s['text'] ),
					$few ? '' : Blocks::list_of( $s['points'] ),
					$this->actions( $s['buttons'], $soft ),
				]
			),
			'soft'
		);
		$rows  = array_map(
			fn( array $pair ): string => $this->row( array_map( static fn( string $point ): array => [ self::line( $point, self::WORDS ), 'accent' ], $pair ) ),
			$few ? array_chunk( $s['points'], 2 ) : []
		);
		$left  = Blocks::join( array_merge( [ $words ], $rows ) );

		return null === $s['picture'] ? $left : $this->pictured( $s, $left, 50 );
	}

	/**
	 * Steps in order.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function numbered( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$tiles = [];
		foreach ( $s['items'] as $index => $item ) {
			$tiles[] = [
				Blocks::join(
					[
						self::strong( \number_format_i18n( $index + 1 ), 'clamp(2.6rem, 5vw, 4.5rem)' ),
						$this->heading( $item['title'], $below, $this->surfaces()['soft']['text'], self::TITLE_SIZE ),
						self::line( $item['text'] ),
					]
				),
				'soft',
			];
		}

		return $this->wall( $this->name( $s, $level, 'accent' ), $tiles );
	}

	/**
	 * Figures and what they count.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function figures( array $s, int $level ): string {
		$tiles = [];
		foreach ( $s['items'] as $index => $item ) {
			$tiles[] = [
				Blocks::join( [ self::strong( $item['title'], 'clamp(2.8rem, 6vw, 5.5rem)' ), self::line( self::text( $item['text'] ), self::WORDS ) ] ),
				[ 'accent', 'soft', 'soft' ][ $index % 3 ],
			];
		}

		return $this->wall( $this->name( $s, $level, 'strong' ), $tiles );
	}

	/**
	 * Plans with their prices.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function plans( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$tiles = [];
		foreach ( $s['items'] as $item ) {
			$tone    = $item['featured'] ? 'accent' : 'soft';
			$surface = $this->surfaces()[ $tone ];
			$tiles[] = [
				Blocks::join(
					[
						$this->heading( $item['title'], $below, $surface['text'], self::TITLE_SIZE ),
						self::strong( $item['detail'], self::PRICE_SIZE ),
						self::line( $item['text'] ),
						Blocks::list_of( $item['points'] ),
						$this->actions( $item['buttons'], $surface ),
					]
				),
				$tone,
			];
		}
		$name = $this->name( $s, $level, 'strong' );

		// Plans are compared, so they stand in one row of equal widths.
		return 1 === count( $tiles ) ? $this->wall( $name, $tiles ) : Blocks::join( [ $name ? $this->tile( ...$name ) : '', $this->row( $tiles ) ] );
	}

	/**
	 * What people said.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function sayings( array $s, int $level ): string {
		$tiles = [];
		foreach ( $s['items'] as $index => $item ) {
			$tone    = $index % 2 ? 'soft' : 'accent';
			$tiles[] = [
				// A quote has space of its own around it.
				Blocks::quote( $item['text'], self::text( $item['citation'] ), $this->surfaces()[ $tone ], '', 'clamp(1.2rem, 1.8vw, 1.6rem)' ),
				$tone,
				'1.25rem',
			];
		}

		return $this->wall( $this->name( $s, $level, 'strong' ), $tiles );
	}

	/**
	 * The next step.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function closing( array $s, int $level ): string {
		return $this->row(
			[
				[ $this->large( $s, $level ), 'accent', self::LARGE_PAD ],
				[ Blocks::join( [ $this->paragraphs( $s['text'], '', self::WORDS ), $this->actions( $s['buttons'], $this->surfaces()['strong'] ) ] ), 'strong' ],
			],
			[ 66, 34 ]
		);
	}

	/**
	 * A section's heading and words with one block of anything beside or below them.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @param string               $body  Blocks.
	 * @return string
	 */
	protected function framed( array $s, int $level, string $body ): string {
		// Some themes' form fields cannot be seen on any tint.
		$body = [ $body, 'form' === $s['type'] ? '' : 'soft', self::PAD ];
		$name = $this->name( $s, $level, 'strong' );

		return $name ? $this->row( [ $name, $body ], [ 34, 66 ] ) : $this->row( [ $body ] );
	}

	/**
	 * {@inheritDoc}
	 */
	public function layout_style( array $s ): array {
		$style = parent::layout_style( $s );
		if ( self::is_v2( $s ) ) {
			$style['sizes']['main'] = self::HUGE_SIZE;
			$style['room']          = self::GAP;
			// Only in a tile are a card's words right under its picture.
			$style['under_item'] = [ 'bottom' => self::GAP ];
		}

		return $style;
	}

	/**
	 * A card is a tile of the wall in the layouts made for this look.
	 *
	 * {@inheritDoc}
	 */
	public function layout_card( array $s, bool $featured ): array {
		$tone = $featured ? 'accent' : 'soft';

		return self::is_v2( $s ) ? [
			'options' => $this->tile_options( $tone, self::PAD ),
			'surface' => $this->surfaces()[ $tone ],
			'ink'     => $this->surfaces()[ $tone ]['text'],
		] : parent::layout_card( $s, $featured );
	}

	/**
	 * Those layouts are tiles, so they have none around them.
	 *
	 * {@inheritDoc}
	 */
	public function layout_shell( array $s, string $inner, ?string $before, ?string $after, bool $narrow ): string {
		return self::is_v2( $s ) ? $this->shell( $s, $inner, 'plain' ) : parent::layout_shell( $s, $inner, $before, $after, $narrow );
	}

	/**
	 * The blocks of an add-on's layout, set the way the look sets its own.
	 *
	 * @param string $layout Blocks.
	 * @return string
	 */
	protected function around( string $layout ): string {
		return $this->tile( $layout, 'soft' );
	}

	/**
	 * A section's heading and words as a tile.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @param string               $tone  Tone of the tile.
	 * @return array{0: string, 1: string}|null Null when there are none.
	 */
	private function name( array $s, int $level, string $tone ): ?array {
		$words = Blocks::join( [ $this->heading( $s['title'], $level, $this->surfaces()[ $tone ]['text'], self::HEAD_SIZE ), $this->paragraphs( $s['text'] ) ] );

		return '' === $words ? null : [ $words, $tone ];
	}

	/**
	 * A title in the largest letters, on the brand colour.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @return string
	 */
	private function large( array $s, int $level ): string {
		return $this->heading( $s['title'], $level, $this->surfaces()['accent']['text'], self::HUGE_SIZE, '', '1.05' );
	}

	/**
	 * The words of an opening and its buttons in a tile each.
	 *
	 * @param array<string, mixed> $s Checked section.
	 * @return string
	 */
	private function words_and_buttons( array $s ): string {
		$tiles = array_values(
			array_filter(
				[
					[ $this->paragraphs( $s['text'], '', self::WORDS ), 'soft' ],
					[ $this->actions( $s['buttons'], $this->surfaces()['strong'] ), 'strong' ],
				],
				static fn( array $tile ): bool => '' !== $tile[0]
			)
		);

		return $tiles ? $this->row( $tiles, isset( $tiles[1] ) ? [ 60, 40 ] : [] ) : '';
	}

	/**
	 * Tiles beside a picture as tall as they are.
	 *
	 * @param array<string, mixed> $s     Checked section with a picture.
	 * @param string               $tiles Tiles.
	 * @param int                  $share Width of the picture, in percent.
	 * @return string
	 */
	private function pictured( array $s, string $tiles, int $share ): string {
		return self::picture_beside( $s, $this->picture_with( $s['picture'], '', $this->radius( self::RADIUS ) ), $tiles, '', self::GAP, $share );
	}

	/**
	 * Tiles in rows of two uneven widths, the wide one on alternate sides. With an odd number the
	 * first has a row to itself.
	 *
	 * @param array{0: string, 1: string}|null                    $name  The tile with the section's name.
	 * @param array<int, array{0: string, 1: string, 2?: string}> $tiles The others.
	 * @return string
	 */
	private function wall( ?array $name, array $tiles ): string {
		$tiles = $name ? array_merge( [ $name ], $tiles ) : $tiles;
		$rows  = count( $tiles ) % 2 ? [ $this->row( [ array_shift( $tiles ) ] ) ] : [];
		foreach ( array_chunk( $tiles, 2 ) as $index => $pair ) {
			$rows[] = $this->row( $pair, $index % 2 ? [ 62, 38 ] : [ 38, 62 ] );
		}

		return Blocks::join( $rows );
	}

	/**
	 * A row of tiles of one height.
	 *
	 * @param array<int, array{0: string, 1: string, 2?: string}> $tiles  Blocks, tone and space inside of each. A
	 *                                                                     picture has no tone.
	 * @param int[]                                               $widths Widths in percent, or none for equal ones.
	 * @return string
	 */
	private function row( array $tiles, array $widths = [] ): string {
		$each = [];
		foreach ( $tiles as $index => $tile ) {
			$each[] = $this->tile_options( $tile[1], $tile[2] ?? ( '' === $tile[1] ? '' : self::PAD ) )
				+ ( isset( $widths[ $index ] ) ? [ 'width' => $widths[ $index ] . '%' ] : [] );
		}

		return Blocks::columns( array_column( $tiles, 0 ), false, self::GAP, $each );
	}

	/**
	 * One tile across the wall.
	 *
	 * @param string $inner Blocks.
	 * @param string $tone  Tone.
	 * @param string $pad   Space inside.
	 * @return string
	 */
	private function tile( string $inner, string $tone, string $pad = self::PAD ): string {
		return Blocks::box( $inner, $this->tile_options( $tone, $pad ) );
	}

	/**
	 * The settings of the column that is a tile.
	 *
	 * @param string $tone Tone, or '' for none.
	 * @param string $pad  Space inside, or '' for none.
	 * @return array<string, mixed>
	 */
	private function tile_options( string $tone, string $pad ): array {
		return ( '' === $tone ? [] : [
			'surface' => $this->surfaces()[ $tone ],
			'radius'  => $this->radius( self::RADIUS ),
		] ) + ( '' === $pad ? [] : [ 'padding' => $this->space( $pad ) ] );
	}
}
