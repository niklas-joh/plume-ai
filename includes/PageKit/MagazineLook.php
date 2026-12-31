<?php
/**
 * The Magazine look.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws a page like the front of a paper: every section under a line with its name in the
 * middle, one lead story with smaller ones beside it, and lines between the columns.
 *
 * @since NEXT_VERSION
 */
final class MagazineLook extends AbstractLook {

	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag -- What a look draws is documented once, on AbstractLook.

	protected const NAME      = 'magazine';
	protected const HEAD_SIZE = 'clamp(1.9rem, 3.6vw, 3rem)';

	protected const TAKES_V2 = true;

	private const HAIRLINE   = '#88888880';
	private const HERO_SIZE  = 'clamp(2.7rem, 7vw, 6.4rem)';
	private const LEAD_WORDS = 'clamp(1.2rem, 1.8vw, 1.5rem)';

	/**
	 * The opening of a page.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function opener( array $s, int $level ): string {
		$words   = $this->paragraphs( $s['text'], '', self::LEAD_WORDS );
		$buttons = $this->actions( $s['buttons'], $this->surfaces()['plain'] );

		return Blocks::join(
			[
				self::strong( $s['detail'], '1rem', 'center' ),
				$this->ruled( $this->heading( $s['title'], $level, null, self::HERO_SIZE, 'center', '1' ) ),
				$this->wide( $s['picture'], '21/9' ),
				'' === $words || '' === $buttons
					? Blocks::join( [ $this->standfirst( $s, self::LEAD_WORDS ), $this->actions( $s['buttons'], $this->surfaces()['plain'], true ) ] )
					: $this->lined( [ $words, $buttons ], [ '66%', '34%' ] ),
			]
		);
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
		$story = fn( array $item, bool $lead ): string => Blocks::join(
			[
				$this->wide( $item['picture'], $lead ? '4/3' : '16/9' ),
				$this->heading( $item['title'], $below, null, $lead ? 'clamp(1.8rem, 3.6vw, 3rem)' : self::TITLE_SIZE ),
				self::line( $item['text'], $lead ? '1.2rem' : '' ),
			]
		);

		return $this->named( $s, $level, $this->led( $s['items'], $story ) );
	}

	/**
	 * A picture beside words and points.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function feature( array $s, int $level ): string {
		$words = $this->paragraphs( $s['text'], '', '1.1rem' );
		$more  = Blocks::join(
			array_merge(
				array_map( fn( string $point ): string => $this->ruled( self::line( $point ), self::HAIRLINE, '0.8rem' ), $s['points'] ),
				[ $this->actions( $s['buttons'], $this->surfaces()['plain'] ) ]
			)
		);
		if ( null === $s['picture'] ) {
			return $this->framed( [ 'text' => [] ] + $s, $level, Blocks::join( [ $words, $more ] ) );
		}

		return $this->named(
			$s,
			$level,
			'' === $more
				? self::picture_beside( $s, $this->wide( $s['picture'], '4/3' ), $words, 'top', '2.5rem', 60 )
				: Blocks::columns( [ $words, $this->wide( $s['picture'], '3/4' ), $more ], 'top', '2.5rem', [ [ 'width' => '27%' ], [ 'width' => '46%' ], [ 'width' => '27%' ] ] ),
			false
		);
	}

	/**
	 * Steps as a page of contents: number, name and words in a row of their own.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function numbered( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$rows  = [];
		foreach ( $s['items'] as $index => $item ) {
			$rows[] = $this->ruled(
				Blocks::columns(
					[
						self::strong( \number_format_i18n( $index + 1 ), self::HEAD_SIZE ),
						$this->heading( $item['title'], $below, null, self::TITLE_SIZE ),
						self::line( $item['text'] ),
					],
					'top',
					'1rem',
					[ [ 'width' => '12%' ], [ 'width' => '38%' ], [ 'width' => '50%' ] ]
				),
				self::HAIRLINE
			);
		}

		return $this->named( $s, $level, Blocks::join( $rows ) );
	}

	/**
	 * Figures and what they count.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function figures( array $s, int $level ): string {
		$figure = static fn( array $item, bool $lead ): string => Blocks::join(
			[
				self::strong( $item['title'], $lead ? 'clamp(4rem, 13vw, 11rem)' : 'clamp(2rem, 3.4vw, 3rem)' ),
				self::line( self::text( $item['text'] ), $lead ? self::LEAD_WORDS : '' ),
			]
		);

		return $this->named( $s, $level, $this->led( $s['items'], $figure ) );
	}

	/**
	 * Plans as rows. One that stands out has a tint.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function plans( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$rows  = [];
		foreach ( $s['items'] as $item ) {
			$surface = $this->surfaces()[ $item['featured'] ? 'soft' : 'plain' ];
			$plan    = Blocks::columns(
				[
					Blocks::join( [ $this->heading( $item['title'], $below, $item['featured'] ? $surface['text'] : null, self::PRICE_SIZE ), self::line( $item['text'] ) ] ),
					Blocks::list_of( $item['points'] ),
					Blocks::join( [ self::strong( $item['detail'], self::PRICE_SIZE ), $this->actions( $item['buttons'], $surface ) ] ),
				],
				'top',
				'2rem',
				[ [ 'width' => '42%' ], [ 'width' => '33%' ], [ 'width' => '25%' ] ]
			);
			$rows[]  = $item['featured']
				? Blocks::box(
					$plan,
					[
						'surface' => $surface,
						'radius'  => $this->radius( '' ),
						'padding' => '1.5rem',
					]
				)
				: $this->ruled( $plan, self::HAIRLINE );
		}

		return $this->named( $s, $level, Blocks::join( $rows ) );
	}

	/**
	 * What people said.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function sayings( array $s, int $level ): string {
		$alone = 1 === count( $s['items'] );
		$quote = fn( array $item, bool $lead ): string => Blocks::quote(
			$item['text'],
			self::text( $item['citation'] ),
			$this->surfaces()['plain'],
			'',
			$lead ? 'clamp(1.6rem, 3.6vw, 3rem)' : '1.15rem',
			$alone ? 'center' : ''
		);

		return $this->named( $s, $level, $alone ? $quote( $s['items'][0], true ) : $this->led( $s['items'], $quote ) );
	}

	/**
	 * The next step.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	protected function closing( array $s, int $level ): string {
		return $this->ruled(
			Blocks::join(
				[
					$this->heading( $s['title'], $level, null, 'clamp(2.4rem, 6vw, 5rem)', 'center', '1.05' ),
					$this->standfirst( $s, '1.2rem' ),
					$this->actions( $s['buttons'], $this->surfaces()['plain'], true ),
				]
			),
			null,
			'3rem'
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
		return $this->named( $s, $level, Blocks::group( $body, [ 'content_size' => '680px' ] ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function layout_style( array $s ): array {
		$style = parent::layout_style( $s );
		if ( self::is_v2( $s ) ) {
			$style['sizes']['main'] = self::HERO_SIZE;
		}

		return $style;
	}

	/**
	 * {@inheritDoc}
	 */
	public function layout_columns( array $s, array $cells, array $widths, string $valign ): string {
		return self::is_v2( $s ) ? $this->lined( $cells, $widths ) : parent::layout_columns( $s, $cells, $widths, $valign );
	}

	/**
	 * A card is a row under a line in the layouts made for this look.
	 *
	 * {@inheritDoc}
	 */
	public function layout_card( array $s, bool $featured ): array {
		return self::is_v2( $s ) ? [
			'options' => [
				'rule'    => self::HAIRLINE,
				'padding' => [ '1.5rem', '0', '0', '0' ],
			],
			'surface' => $this->surfaces()['plain'],
			'ink'     => null,
		] : parent::layout_card( $s, $featured );
	}

	/**
	 * The blocks of an add-on's layout, set the way the look sets its own.
	 *
	 * @param string $layout Blocks.
	 * @return string
	 */
	protected function around( string $layout ): string {
		return $this->ruled( $layout );
	}

	/**
	 * A section's name and words in the middle under a line, and what it holds.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @param string               $body  Its blocks.
	 * @param bool                 $words Whether the section's words go under the name.
	 * @return string
	 */
	private function named( array $s, int $level, string $body, bool $words = true ): string {
		return $this->ruled(
			Blocks::join(
				[
					$this->heading( $s['title'], $level, null, self::HEAD_SIZE, 'center' ),
					$words ? $this->standfirst( $s ) : '',
					$body,
				]
			)
		);
	}

	/**
	 * A section's words in the middle, no wider than is easy to read.
	 *
	 * @param array<string, mixed> $s    Checked section.
	 * @param string               $size Font size, or '' for the theme's.
	 * @return string
	 */
	private function standfirst( array $s, string $size = '' ): string {
		return $s['text'] ? Blocks::group( $this->paragraphs( $s['text'], 'center', $size ), [ 'content_size' => self::INTRO ] ) : '';
	}

	/**
	 * Blocks under a line.
	 *
	 * @param string      $inner Blocks.
	 * @param string|null $line  Hex of the line, or null for the colour of the text.
	 * @param string      $room  Space under the line.
	 * @return string
	 */
	private function ruled( string $inner, ?string $line = null, string $room = '1.5rem' ): string {
		return Blocks::box(
			$inner,
			[
				'rule'    => $line ?? $this->surfaces()['plain']['text']['hex'],
				'padding' => [ $room, '0', '0', '0' ],
				'gap'     => '1.5rem',
			]
		);
	}

	/**
	 * Columns with a line between them.
	 *
	 * @param string[] $cells  Blocks of each column; one that only fills up a row is ''.
	 * @param string[] $widths Width of each column, or none for equal ones.
	 * @return string
	 */
	private function lined( array $cells, array $widths = [] ): string {
		$each = [];
		foreach ( $cells as $index => $cell ) {
			$options = isset( $widths[ $index ] ) ? [ 'width' => $widths[ $index ] ] : [];
			if ( $index && '' !== $cell ) {
				$options += [
					'side_rule' => self::HAIRLINE,
					'padding'   => [ '0', '0', '0', '2rem' ],
				];
			}
			$each[] = $options + [ 'gap' => '1.25rem' ];
		}

		return Blocks::columns( $cells, false, '2rem', $each );
	}

	/**
	 * The first item large, up to three beside it, and any others in rows of three below.
	 *
	 * @param array<int, array<string, mixed>> $items Two items or more.
	 * @param callable                         $draw  Draws an item, large or not.
	 * @return string
	 */
	private function led( array $items, callable $draw ): string {
		$cells  = array_map( static fn( array $item ): string => $draw( $item, false ), array_slice( $items, 1 ) );
		$beside = array_splice( $cells, 0, 3 );
		foreach ( $beside as $index => $cell ) {
			$beside[ $index ] = $index ? $this->ruled( $cell, self::HAIRLINE ) : $cell;
		}
		$rows = [ $this->lined( [ $draw( $items[0], true ), Blocks::join( $beside ) ], [ '66%', '34%' ] ) ];
		foreach ( array_chunk( $cells, 3 ) as $row ) {
			$rows[] = $this->ruled( $this->lined( array_pad( $row, 3, '' ) ), self::HAIRLINE );
		}

		return Blocks::join( $rows );
	}
}
