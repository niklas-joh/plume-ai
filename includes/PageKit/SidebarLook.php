<?php
/**
 * The Sidebar look.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws a page beside one coloured rail that runs down it and names what is next to it.
 *
 * @since NEXT_VERSION
 */
final class SidebarLook extends AbstractLook {

	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag -- What a look draws is documented once, on AbstractLook.

	protected const NAME          = 'sidebar';
	protected const HEAD_SIZE     = 'clamp(1.5rem, 2.2vw, 2rem)';
	protected const TITLE_SIZE    = 'clamp(1.3rem, 1.7vw, 1.5rem)';
	protected const PRICE_SIZE    = '2rem';
	protected const LAYOUT_GROUND = '';

	private const LINE  = '#88888866';
	private const LEAD  = 'clamp(1.15rem, 1.7vw, 1.5rem)';
	private const WORDS = '1.05rem';

	/**
	 * The rail and what is beside it reach the edges.
	 */
	protected function ground( array $s ): string {
		return '';
	}

	/**
	 * The words in the rail and a tall picture beside it, or very large words without one.
	 */
	protected function opener( array $s, int $level ): string {
		$strong = $this->surfaces()['strong'];
		$detail = self::strong( $s['detail'], '0.95rem' );
		if ( null === $s['picture'] ) {
			return $this->rail( $detail, $this->large( $s, $level ) );
		}

		return $this->rail(
			Blocks::join(
				[
					$detail,
					$this->heading( $s['title'], $level, $strong['text'], 'clamp(2.1rem, 3.3vw, 3.2rem)', '', '1.05' ),
					$this->paragraphs( $s['text'], '', '1.1rem' ),
					$this->actions( $s['buttons'], $strong ),
				]
			),
			$this->picture_with( $s['picture'], '', '', self::tall( 76 ) ),
			true
		);
	}

	/**
	 * A row for each card.
	 */
	protected function stories( array $s, int $level ): string {
		$below = self::item_level( $s, $level );

		return $this->rows_beside(
			$s,
			$level,
			fn( array $item ): string => self::across(
				[
					Blocks::join( [ $this->heading( $item['title'], $below, null, self::TITLE_SIZE ), self::line( $item['text'], self::WORDS ) ] ),
					$this->wide( $item['picture'], '3/2' ),
				],
				[ 57, 43 ],
				'center'
			)
		);
	}

	/**
	 * The words beside the points, under or over a wide picture.
	 */
	protected function feature( array $s, int $level ): string {
		$parts = [
			$this->wide( $s['picture'], '16/9' ),
			self::across(
				[
					$this->paragraphs( $s['text'], '', '1.1rem' ),
					Blocks::join( [ Blocks::list_of( $s['points'] ), $this->actions( $s['buttons'], $this->surfaces()['plain'] ) ] ),
				],
				[ 58, 42 ]
			),
		];

		return $this->rail(
			$this->titled( $s, $level, 'strong', self::HEAD_SIZE, '1.15', false ),
			Blocks::join( 'picture_right' === $s['layout'] ? array_reverse( $parts ) : $parts )
		);
	}

	/**
	 * A row for each step.
	 */
	protected function numbered( array $s, int $level ): string {
		$below = self::item_level( $s, $level );

		return $this->rows_beside(
			$s,
			$level,
			fn( array $item, int $index ): string => self::across(
				[
					self::strong( \number_format_i18n( $index + 1 ), 'clamp(2rem, 3vw, 2.6rem)' ),
					Blocks::join( [ $this->heading( $item['title'], $below, null, self::TITLE_SIZE ), self::line( $item['text'], self::WORDS ) ] ),
				],
				[ 14, 86 ]
			)
		);
	}

	/**
	 * A row for each figure.
	 */
	protected function figures( array $s, int $level ): string {
		return $this->rows_beside(
			$s,
			$level,
			static fn( array $item ): string => self::across(
				[ self::strong( $item['title'], 'clamp(2.2rem, 4.4vw, 4rem)' ), self::line( self::text( $item['text'] ), '1.1rem' ) ],
				[ 50, 50 ],
				'center'
			)
		);
	}

	/**
	 * A row for each plan. One that stands out has a tint.
	 */
	protected function plans( array $s, int $level ): string {
		$below = self::item_level( $s, $level );

		return $this->rows_beside(
			$s,
			$level,
			function ( array $item ) use ( $below ): string {
				$tone = $item['featured'] ? 'soft' : 'plain';
				$plan = self::across(
					[
						Blocks::join( [ $this->heading( $item['title'], $below, $this->ink( $tone ), self::TITLE_SIZE ), self::line( $item['text'] ), Blocks::list_of( $item['points'] ) ] ),
						Blocks::join( [ self::strong( $item['detail'], self::PRICE_SIZE ), $this->actions( $item['buttons'], $this->surfaces()[ $tone ] ) ] ),
					],
					[ 62, 38 ]
				);

				return $item['featured'] ? Blocks::box(
					$plan,
					[
						'surface' => $this->surfaces()['soft'],
						'radius'  => $this->radius( '' ),
						'padding' => '1.5rem',
					]
				) : $plan;
			}
		);
	}

	/**
	 * Large quotes, one under another.
	 */
	protected function sayings( array $s, int $level ): string {
		return $this->rows_beside(
			$s,
			$level,
			fn( array $item ): string => Blocks::quote( $item['text'], self::text( $item['citation'] ), $this->surfaces()['plain'], '', 'clamp(1.4rem, 2.6vw, 2.2rem)' )
		);
	}

	/**
	 * Very large words beside the rail.
	 */
	protected function closing( array $s, int $level ): string {
		return $this->rail( '', $this->large( $s, $level ) );
	}

	/**
	 * The name in the rail, the rest beside it.
	 */
	protected function framed( array $s, int $level, string $body ): string {
		return $this->rail( $this->titled( $s, $level, 'strong', self::HEAD_SIZE, '1.15' ), $body );
	}

	/**
	 * Beside the rail, which holds nothing as the layout has the section's name.
	 */
	protected function around( string $layout ): string {
		return $this->rail( '', $layout );
	}

	/**
	 * A section's title in very large letters, with its words and buttons.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @return string
	 */
	private function large( array $s, int $level ): string {
		return Blocks::join(
			[
				$this->heading( $s['title'], $level, null, 'clamp(2.5rem, 5.8vw, 5.4rem)', '', '1' ),
				$this->paragraphs( $s['text'], '', self::LEAD ),
				$this->actions( $s['buttons'], $this->surfaces()['plain'] ),
			]
		);
	}

	/**
	 * The section's name in the rail, and a row beside it for each item.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @param callable             $draw  Draws an item.
	 * @return string
	 */
	private function rows_beside( array $s, int $level, callable $draw ): string {
		return $this->framed( $s, $level, self::ruled_rows( array_map( $draw, $s['items'], array_keys( $s['items'] ) ), self::LINE ) );
	}

	/**
	 * The rail and what is beside it.
	 *
	 * @param string $rail   Blocks in the rail.
	 * @param string $beside Blocks beside it.
	 * @param bool   $edge   Whether those reach the edges.
	 * @return string
	 */
	private function rail( string $rail, string $beside, bool $edge = false ): string {
		$above = $this->space( 'clamp(1.75rem, 3.4vw, 3rem)' );
		$inner = 'clamp(1.25rem, 4vw, 4rem)';

		return Blocks::columns(
			[ $rail, $beside ],
			false,
			'0',
			[
				[
					'width'   => '32%',
					'surface' => $this->surfaces()['strong'],
					'padding' => [ $above, 'clamp(1.25rem, 2.6vw, 2.5rem)', $above, self::SIDE ],
				],
				[ 'width' => '68%' ] + ( $edge ? [] : [ 'padding' => [ $above, self::SIDE, $this->space( 'clamp(2.5rem, 5vw, 4.5rem)' ), $inner ] ] ),
			]
		);
	}
}
