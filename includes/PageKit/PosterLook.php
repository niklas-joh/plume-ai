<?php
/**
 * The Poster look.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws a page in very large type on full blocks of colour, one idea at a time. It needs no pictures.
 *
 * @since NEXT_VERSION
 */
final class PosterLook extends AbstractLook {

	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag -- What a look draws is documented once, on AbstractLook.

	protected const NAME          = 'poster';
	protected const FRAME         = '1500px';
	protected const ROOM          = [ 'clamp(2.5rem, 6vw, 6rem)', self::SIDE, 'clamp(2.5rem, 6vw, 6rem)' ];
	protected const GAP           = 'clamp(1.5rem, 3vw, 3rem)';
	protected const HEAD_SIZE     = 'clamp(2rem, 4.4vw, 3.8rem)';
	protected const TITLE_SIZE    = '1.7rem';
	protected const PRICE_SIZE    = '2.4rem';
	protected const FEATURED_TONE = 'accent';

	private const HUGE_SIZE  = 'clamp(2.9rem, 11vw, 10.5rem)';
	private const NAME_SIZE  = 'clamp(2.5rem, 8vw, 7.5rem)';
	private const ROW_SIZE   = 'clamp(2.1rem, 5.4vw, 5rem)';
	private const SMALL_SIZE = '1.2rem';
	private const LEAD_SIZE  = 'clamp(1.15rem, 1.7vw, 1.5rem)';

	/**
	 * Each kind of section has a colour of its own.
	 */
	protected function ground( array $s ): string {
		return [
			'hero'           => 'accent',
			'media'          => 'strong',
			'steps'          => 'soft',
			'stats'          => 'accent',
			'pricing'        => 'soft',
			'call_to_action' => 'strong',
		][ $s['type'] ] ?? 'plain';
	}

	/**
	 * In a column, which breaks long words, as few of them fit in letters this large.
	 */
	public function wrapping( array $s, string $inner ): string {
		return Blocks::columns( [ $inner ] );
	}

	/**
	 * The title across the page, and all else in one row under it.
	 */
	protected function opener( array $s, int $level ): string {
		return Blocks::join(
			[
				$this->announced( $s, $level, self::HUGE_SIZE ),
				self::across(
					[
						self::strong( $s['detail'], '1rem' ),
						$this->paragraphs( $s['text'], '', self::LEAD_SIZE ),
						$this->actions( $s['buttons'], $this->surfaces()['accent'] ),
					],
					[ 25, 45, 30 ]
				),
				$this->wide( $s['picture'], '16/9' ),
			]
		);
	}

	/**
	 * A row for each card, its name very large.
	 */
	protected function stories( array $s, int $level ): string {
		return $this->rows_of( $s, $level, fn( array $item ): array => [ self::line( $item['text'], '1.1rem' ), $this->wide( $item['picture'], '3/2' ) ] );
	}

	/**
	 * The name across the page, words and picture under it.
	 */
	protected function feature( array $s, int $level ): string {
		$words = Blocks::join(
			[
				$this->paragraphs( $s['text'], '', self::LEAD_SIZE ),
				Blocks::list_of( $s['points'] ),
				$this->actions( $s['buttons'], $this->surfaces()['strong'] ),
			]
		);

		return Blocks::join(
			[
				$this->announced( $s, $level, self::NAME_SIZE ),
				null === $s['picture']
					? self::across( [ $words, ' ' ], [ 60, 40 ] )
					: self::picture_beside( $s, $this->wide( $s['picture'], '4/3' ), $words, 'bottom', '3rem', 60 ),
			]
		);
	}

	/**
	 * Numbers as tall as a hand.
	 */
	protected function numbered( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$cells = [];
		foreach ( $s['items'] as $index => $item ) {
			$cells[] = Blocks::join(
				[
					self::giant( \number_format_i18n( $index + 1 ), 'clamp(6rem, 17vw, 16rem)' ),
					$this->heading( $item['title'], $below, $this->ink( 'soft' ), self::TITLE_SIZE ),
					self::line( $item['text'] ),
				]
			);
		}
		$count = count( $cells );

		return Blocks::join( array_merge( [ $this->label( $s, $level ) ], self::rows( $cells, $count <= 4 ? $count : 3 ) ) );
	}

	/**
	 * A row for each figure.
	 */
	protected function figures( array $s, int $level ): string {
		$rows = array_map(
			static fn( array $item ): string => self::across(
				[ self::giant( $item['title'], 'clamp(3.6rem, 12vw, 11rem)' ), self::line( self::text( $item['text'] ), '1.3rem' ) ],
				[ 70, 30 ],
				'bottom'
			),
			$s['items']
		);

		return Blocks::join( [ $this->label( $s, $level ), $this->lined( $s, $rows ) ] );
	}

	/**
	 * A row for each plan, its name very large.
	 */
	protected function plans( array $s, int $level ): string {
		return $this->rows_of(
			$s,
			$level,
			fn( array $item ): array => [
				Blocks::join( [ self::line( $item['text'], '1.1rem' ), Blocks::list_of( $item['points'] ) ] ),
				Blocks::join( [ self::strong( $item['detail'], self::PRICE_SIZE ), $this->actions( $item['buttons'], $this->surfaces()['soft'] ) ] ),
			]
		);
	}

	/**
	 * Very large quotes, one under another.
	 */
	protected function sayings( array $s, int $level ): string {
		$quotes = array_map(
			fn( array $item ): string => Blocks::quote( $item['text'], self::text( $item['citation'] ), $this->surfaces()['plain'], '', 'clamp(1.7rem, 4.6vw, 4.2rem)' ),
			$s['items']
		);

		return Blocks::join( array_merge( [ $this->label( $s, $level ) ], $quotes ) );
	}

	/**
	 * The title across the page, words and buttons in one row under it.
	 */
	protected function closing( array $s, int $level ): string {
		return Blocks::join(
			[
				$this->announced( $s, $level, self::HUGE_SIZE ),
				self::across( [ $this->paragraphs( $s['text'], '', self::LEAD_SIZE ), $this->actions( $s['buttons'], $this->surfaces()['strong'] ) ], [ 60, 40 ] ),
			]
		);
	}

	/**
	 * The name across the page, the rest in columns under it.
	 */
	protected function framed( array $s, int $level, string $body ): string {
		return Blocks::join( [ $this->announced( $s, $level, self::NAME_SIZE ), self::across( [ '' === $s['text'] ? ' ' : $this->paragraphs( $s['text'] ), $body ], [ 33, 67 ] ) ] );
	}

	/**
	 * On the page as it is.
	 */
	protected function around( string $layout ): string {
		return $layout;
	}

	/**
	 * A section's title in letters as large as fit.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @param string               $size  Font size.
	 * @return string
	 */
	private function announced( array $s, int $level, string $size ): string {
		return $this->titled( $s, $level, $this->ground( $s ), $size, '0.95', false );
	}

	/**
	 * A section's name in small letters, where its items are the large ones.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @return string
	 */
	private function label( array $s, int $level ): string {
		return $this->titled( $s, $level, $this->ground( $s ), self::SMALL_SIZE );
	}

	/**
	 * A figure in letters as large as fit.
	 *
	 * @param string $text Plain text.
	 * @param string $size Font size.
	 * @return string
	 */
	private static function giant( string $text, string $size ): string {
		return Blocks::paragraph(
			'<strong>' . self::text( $text ) . '</strong>',
			[
				'size'  => $size,
				'line'  => '0.95',
				'flush' => true,
			]
		);
	}

	/**
	 * A row for each item: its name very large, and what else it holds in two columns.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @param callable             $rest  Gives the blocks of those two.
	 * @return string
	 */
	private function rows_of( array $s, int $level, callable $rest ): string {
		$below = self::item_level( $s, $level );
		$rows  = array_map(
			fn( array $item ): string => self::across(
				[ $this->heading( $item['title'], $below, $this->ink( $this->ground( $s ) ), self::ROW_SIZE, '', '1' ), ...$rest( $item ) ],
				[ 48, 28, 24 ],
				'center'
			),
			$s['items']
		);

		return Blocks::join( [ $this->label( $s, $level ), $this->lined( $s, $rows ) ] );
	}

	/**
	 * Rows under a line each, in the colour of the text.
	 *
	 * @param array<string, mixed> $s    Checked section.
	 * @param string[]             $rows Blocks of each.
	 * @return string
	 */
	private function lined( array $s, array $rows ): string {
		return self::ruled_rows( $rows, $this->surfaces()[ $this->ground( $s ) ]['text']['hex'], true );
	}
}
