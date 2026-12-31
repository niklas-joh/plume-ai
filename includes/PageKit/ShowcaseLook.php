<?php
/**
 * The Showcase look.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws a page of pictures and blocks of colour from edge to edge, with the words on them.
 *
 * @since NEXT_VERSION
 */
final class ShowcaseLook extends AbstractLook {

	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag -- What a look draws is documented once, on AbstractLook.

	protected const NAME          = 'showcase';
	protected const FRAME         = '100%';
	protected const ROOM          = [ 'clamp(3rem, 7vw, 6rem)', self::SIDE, 'clamp(3rem, 7vw, 6rem)' ];
	protected const HEAD_SIZE     = 'clamp(2rem, 4.4vw, 3.8rem)';
	protected const TITLE_SIZE    = 'clamp(1.6rem, 2.6vw, 2.4rem)';
	protected const PRICE_SIZE    = 'clamp(2.2rem, 4vw, 3.6rem)';
	protected const FEATURED_TONE = 'accent';

	private const HUGE_SIZE = 'clamp(2.7rem, 7vw, 6.4rem)';
	private const LEAD_SIZE = 'clamp(1.1rem, 1.5vw, 1.3rem)';
	private const PAD       = 'clamp(1.75rem, 4vw, 4rem)';

	/**
	 * Openings, cards and all that is told in blocks reach the edges.
	 */
	protected function ground( array $s ): string {
		return match ( $s['type'] ) {
			'hero'           => $s['picture'] ? '' : 'strong',
			'media'          => $s['picture'] ? '' : 'soft',
			'steps'          => 'strong',
			'call_to_action' => 'accent',
			'facts', 'text'  => 'soft',
			// Some themes' form fields cannot be seen on any tint.
			'questions', 'form' => 'plain',
			default          => '',
		};
	}

	/**
	 * A picture nearly as high as the screen, with the words at its foot.
	 */
	protected function opener( array $s, int $level ): string {
		return $s['picture']
			? $this->picture_with( $s['picture'], $this->announced( $s, $level, self::on_picture() ), '', self::tall( 42 ), self::SIDE )
			: Blocks::join( [ Blocks::spacer( self::tall( 14 ) ), $this->announced( $s, $level, $this->surfaces()['strong'] ) ] );
	}

	/**
	 * Pictures with words on them, or blocks of colour.
	 */
	protected function stories( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$draw  = fn( array $item, string $tone ): string => Blocks::join(
			[
				$this->heading( $item['title'], $below, '' === $tone ? self::on_picture()['text'] : $this->ink( $tone ), self::TITLE_SIZE ),
				self::line( $item['text'], '1.05rem' ),
			]
		);

		return $this->blocks( $s, $level, $draw, [ 'soft', 'strong', 'accent' ] );
	}

	/**
	 * Half picture, half words.
	 */
	protected function feature( array $s, int $level ): string {
		$soft  = $this->surfaces()['soft'];
		$words = Blocks::join(
			[
				$this->titled( $s, $level, 'soft', self::HEAD_SIZE ),
				Blocks::list_of( $s['points'] ),
				$this->actions( $s['buttons'], $soft ),
			]
		);

		return null === $s['picture'] ? self::across( [ $words, ' ' ], [ 64, 36 ] ) : self::picture_beside(
			$s,
			$this->picture_with( $s['picture'], '', '', self::tall( 60 ) ),
			$words,
			'',
			'0',
			50,
			[
				'surface' => $soft,
				'padding' => $this->space( 'clamp(2rem, 6vw, 6rem)' ),
			]
		);
	}

	/**
	 * The heading on one side, the steps one under another on the other.
	 */
	protected function numbered( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$steps = [];
		foreach ( $s['items'] as $index => $item ) {
			$steps[] = self::across(
				[
					self::strong( \number_format_i18n( $index + 1 ), self::TITLE_SIZE ),
					Blocks::join( [ $this->heading( $item['title'], $below, $this->ink( 'strong' ), self::TITLE_SIZE ), self::line( $item['text'], '1.05rem' ) ] ),
				],
				[ 12, 88 ]
			);
		}

		return self::across( [ $this->titled( $s, $level, 'strong', self::HEAD_SIZE ), Blocks::join( $steps ) ], [ 42, 58 ], 'top', '3rem' );
	}

	/**
	 * A block for each figure, two across.
	 */
	protected function figures( array $s, int $level ): string {
		$draw = static fn( array $item ): string => Blocks::join(
			[
				self::strong( $item['title'], 'clamp(2.8rem, 8vw, 7.5rem)' ),
				self::line( self::text( $item['text'] ), '1.05rem' ),
			]
		);

		return $this->blocks( $s, $level, $draw, [ 'accent', 'strong', 'soft' ], 2 );
	}

	/**
	 * A block for each plan.
	 */
	protected function plans( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$draw  = fn( array $item, string $tone ): string => Blocks::join(
			[
				$this->heading( $item['title'], $below, $this->ink( $tone ), self::TITLE_SIZE ),
				self::line( $item['text'] ),
				self::strong( $item['detail'], self::PRICE_SIZE ),
				Blocks::list_of( $item['points'] ),
				$this->actions( $item['buttons'], $this->surfaces()[ $tone ] ),
			]
		);

		return $this->blocks( $s, $level, $draw, [ 'soft', 'plain' ] );
	}

	/**
	 * A block for each quote, two across.
	 */
	protected function sayings( array $s, int $level ): string {
		$draw = fn( array $item, string $tone ): string => Blocks::quote(
			$item['text'],
			self::text( $item['citation'] ),
			$this->surfaces()[ $tone ],
			'',
			'clamp(1.4rem, 2.4vw, 2.2rem)'
		);

		return $this->blocks( $s, $level, $draw, [ 'soft', 'strong', 'accent' ], 2 );
	}

	/**
	 * Very large words at the foot of a block of colour.
	 */
	protected function closing( array $s, int $level ): string {
		return Blocks::join( [ Blocks::spacer( self::tall( 14 ) ), $this->announced( $s, $level, $this->surfaces()['accent'] ) ] );
	}

	/**
	 * The heading on one side, the rest on the other.
	 */
	protected function framed( array $s, int $level, string $body ): string {
		return self::across( [ $this->titled( $s, $level, $this->ground( $s ), self::HEAD_SIZE ), $body ], [ 42, 58 ], 'top', '3rem' );
	}

	/**
	 * On the page as it is.
	 */
	protected function around( string $layout ): string {
		return $layout;
	}

	/**
	 * Very large words, with buttons, on the left.
	 *
	 * @param array<string, mixed> $s       Checked section.
	 * @param int                  $level   Heading level.
	 * @param array<string, mixed> $surface What they stand on.
	 * @return string
	 */
	private function announced( array $s, int $level, array $surface ): string {
		$words = Blocks::join(
			[
				self::strong( $s['detail'], '1rem' ),
				$this->heading( $s['title'], $level, $surface['text'], self::HUGE_SIZE, '', '1' ),
				$this->paragraphs( $s['text'], '', self::LEAD_SIZE ),
				$this->actions( $s['buttons'], $surface ),
			]
		);

		return self::across( [ $words, ' ' ], [ 68, 32 ] );
	}

	/**
	 * The section's name, and under it its items from edge to edge.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @param callable             $draw  Draws an item on a tone, or on its picture ('').
	 * @param string[]             $tones Tones of the blocks, taken in turn. One that stands out has the brand colour.
	 * @param int                  $most  Most in a row. Four stand two by two.
	 * @return string
	 */
	private function blocks( array $s, int $level, callable $draw, array $tones, int $most = 3 ): string {
		$name   = $this->titled( $s, $level, 'plain', self::HEAD_SIZE );
		$rows   = [ '' === $name ? '' : Blocks::box( $name, [ 'padding' => [ $this->space( self::ROOM[0] ), self::SIDE, $this->space( self::PAD ), self::SIDE ] ] ) ];
		$count  = count( $s['items'] );
		$across = 4 === $count ? 2 : min( $most, $count );
		foreach ( array_chunk( $s['items'], $across ) as $number => $row ) {
			$cells = [];
			$each  = [];
			foreach ( $row as $at => $item ) {
				if ( ! empty( $item['picture'] ) ) {
					$cells[] = $this->picture_with( $item['picture'], $draw( $item, '' ), '', self::tall( 38 ), 'clamp(1.25rem, 2.6vw, 2.5rem)' );
					$each[]  = [];
					continue;
				}
				// Each row starts on another tone, so that no block is above or, on a phone, after its own colour.
				$tone    = empty( $item['featured'] ) ? $tones[ ( $at + $number * ( 4 - $across ) ) % count( $tones ) ] : 'accent';
				$cells[] = $draw( $item, $tone );
				$each[]  = [
					'surface' => 'plain' === $tone ? [] : $this->surfaces()[ $tone ],
					'padding' => $this->space( self::PAD ),
				];
			}
			$rows[] = Blocks::columns( $cells, false, '0', $each );
		}

		return Blocks::join( $rows );
	}
}
