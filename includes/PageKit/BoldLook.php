<?php
/**
 * The Bold look.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws the same checked sections as rounded panels in the theme's colours, on the page's own
 * background. The colours are this look's, so the tone asked for is not used.
 *
 * @since NEXT_VERSION
 */
final class BoldLook extends SectionKit {

	private const RADIUS    = '28px';
	private const PANEL     = 'clamp(1.75rem, 5vw, 4rem)';
	private const TILE      = '1.9rem';
	private const GAP       = '1.25rem';
	private const PAGE      = '1240px';
	private const HERO_SIZE = 'clamp(2.3rem, 5vw, 4rem)';
	private const HEAD_SIZE = 'clamp(1.9rem, 4.2vw, 3.2rem)';
	private const TILE_SIZE = 'clamp(1.3rem, 1.1rem + 0.8vw, 1.6rem)';
	private const FIGURE    = 'clamp(3rem, 7vw, 5rem)';

	/**
	 * Markup for one checked section.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s      A checked section.
	 * @param int                  $level  Level of the section's own heading.
	 * @param string|null          $before Tone of the section above, which this look does not use.
	 * @param string|null          $after  Tone of the section below, which this look does not use.
	 * @return string
	 */
	protected function build( array $s, int $level, ?string $before, ?string $after ): string {
		$soft = $this->surfaces()['soft'];

		switch ( $s['type'] ) {
			case 'hero':
				$inner = $this->opener( $s, $level );
				break;
			case 'cards':
				$inner = $this->headed( $s, $level, $this->cards_in_tiles( $s, $level ) );
				break;
			case 'steps':
				$inner = $this->headed( $s, $level, $this->numbered( $s, $level ) );
				break;
			case 'media':
				$inner = $this->feature( $s, $level );
				break;
			case 'stats':
				$inner = $this->headed( $s, $level, $this->figures( $s ) );
				break;
			case 'pricing':
				$inner = $this->headed( $s, $level, $this->plans( $s, $level ) );
				break;
			case 'quotes':
				$inner = $this->headed( $s, $level, $this->sayings( $s ) );
				break;
			case 'questions':
				$answers = array_map(
					fn( array $item ): string => $this->tile(
						Blocks::details( self::text( $item['title'] ), $item['text'] ),
						$soft,
						'1.4rem'
					),
					$s['items']
				);
				$inner   = $this->headed( $s, $level, $answers );
				break;
			case 'facts':
				$head  = Blocks::join(
					[
						$this->heading( $s['title'], $level, $soft['text'], self::SECTION_SIZE ),
						$this->paragraphs( $s['text'] ),
					]
				);
				$inner = $this->tile(
					// Inside a panel a phone has less room for two words side by side.
					Blocks::columns( [ $head, Blocks::table( self::fact_rows( $s ), 22 ) ], 'top', '2rem', [ [ 'width' => '38%' ], [ 'width' => '62%' ] ] ),
					$soft,
					$this->space( self::PANEL )
				);
				break;
			case 'text':
				$inner = $this->tile(
					Blocks::join( [ $this->heading( $s['title'], $level, $soft['text'], self::SECTION_SIZE ), $this->paragraphs( $s['text'] ) ] ),
					$soft,
					$this->space( self::PANEL )
				);
				break;
			case 'form':
				// No panel colour: some themes' fields cannot be seen on any tint. The padding
				// keeps the words in line with the panels around it.
				$inner = Blocks::box(
					Blocks::join(
						[
							$this->heading( $s['title'], $level, null, self::SECTION_SIZE ),
							$this->paragraphs( $s['text'] ),
							Blocks::shortcode( ContactForms::shortcode( $s['form']['plugin'], $s['form']['id'] ) ),
						]
					),
					[ 'padding' => $this->space( self::PANEL ) ]
				);
				break;
			default: // The call to action.
				$strong = $this->surfaces()['strong'];
				$inner  = $this->tile(
					Blocks::join(
						[
							$this->heading( $s['title'], $level, $strong['text'], 'clamp(2.2rem, 5.4vw, 4rem)', 'center' ),
							$this->paragraphs( $s['text'], 'center', '1.15rem' ),
							$this->actions( $s['buttons'], $strong, true ),
						]
					),
					$strong,
					$this->space( 'clamp(2.5rem, 7vw, 5.5rem)' )
				);
		}

		return $this->shell( $s, $inner );
	}

	/**
	 * Bold's own sizes and rounded shapes, on the page's colours.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param string $tone The section's tone, which this look does not use.
	 * @return array<string, mixed>
	 */
	public function layout_style( string $tone ): array {
		return [
			'sizes'          => [
				'main'    => self::HERO_SIZE,
				'section' => self::HEAD_SIZE,
				'item'    => self::TILE_SIZE,
				'price'   => 'clamp(2.2rem, 4vw, 3.2rem)',
				'lead'    => '1.2rem',
			],
			'surface'        => $this->surfaces()['plain'],
			'ink'            => null,
			'picture_radius' => $this->radius( self::RADIUS ),
			'quote_radius'   => $this->radius( self::RADIUS ),
			'gap'            => self::GAP,
			'intro'          => self::INTRO,
			'centres'        => true,
		];
	}

	/**
	 * A rounded panel.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param string $tone     The section's tone, which this look does not use.
	 * @param bool   $featured Whether it stands out.
	 * @return array{options: array<string, mixed>, surface: array<string, mixed>, ink: array<string, string>|null}
	 */
	public function layout_card( string $tone, bool $featured ): array {
		$surface = $this->surfaces()[ $featured ? 'strong' : 'soft' ];

		return [
			'options' => [
				'surface' => $surface,
				'radius'  => $this->radius( self::RADIUS ),
				'padding' => self::TILE,
			],
			'surface' => $surface,
			'ink'     => $surface['text'],
		];
	}

	/**
	 * A layout on the page's own background, as wide as the other sections.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s      A checked section.
	 * @param string               $inner  The layout's blocks.
	 * @param string|null          $before Tone of the section above, which this look does not use.
	 * @param string|null          $after  Tone of the section below, which this look does not use.
	 * @param bool                 $narrow Whether the layout asks for a narrow column.
	 * @return string
	 */
	public function layout_shell( array $s, string $inner, ?string $before, ?string $after, bool $narrow ): string {
		return $this->shell( $s, $inner, $narrow ? self::NARROW : null );
	}

	/**
	 * The full width block of a section, on the page's own background.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param string               $inner Its blocks.
	 * @param string|null          $width Content width, or null for the section type's own.
	 * @return string
	 */
	private function shell( array $s, string $inner, ?string $width = null ): string {
		$space   = 'clamp(0.75rem, 2.5vw, 2rem)';
		$width ??= in_array( $s['type'], [ 'questions', 'text', 'form' ], true ) ? self::NARROW : self::PAGE;

		return Blocks::group(
			$this->wrapping( $s, $inner ),
			[
				'full'         => true,
				'padding'      => [ $this->space( $space ), self::SIDE, $this->space( $space ), self::SIDE ],
				'flush'        => true,
				'gap'          => self::GAP,
				'content_size' => $width,
				'metadata'     => self::name_of( $s['type'] ),
			]
		);
	}

	/**
	 * A rounded panel.
	 *
	 * @since NEXT_VERSION
	 * @param string               $inner   Inner blocks.
	 * @param array<string, mixed> $surface Colours.
	 * @param string               $padding Space inside.
	 * @return string
	 */
	private function tile( string $inner, array $surface, string $padding = self::TILE ): string {
		return Blocks::box(
			$inner,
			[
				'surface' => $surface,
				'radius'  => $this->radius( self::RADIUS ),
				'padding' => $padding,
			]
		);
	}

	/**
	 * A row of panels of one height: each column is its own panel.
	 *
	 * @since NEXT_VERSION
	 * @param string[]                         $cells    Inner blocks of each panel.
	 * @param array<int, array<string, mixed>> $surfaces Colours of each panel.
	 * @param string[]                         $widths   Width of each column, or none for equal ones.
	 * @return string
	 */
	private function panels( array $cells, array $surfaces, array $widths = [] ): string {
		$each = [];
		foreach ( $cells as $index => $cell ) {
			// A cell that only fills up a row has no panel.
			$options = '' === $cell
				? []
				: [
					'surface' => $surfaces[ $index ],
					'radius'  => $this->radius( self::RADIUS ),
					'padding' => self::TILE,
				];
			if ( isset( $widths[ $index ] ) ) {
				$options['width'] = $widths[ $index ];
			}
			$each[] = $options;
		}

		return Blocks::columns( $cells, false, self::GAP, $each );
	}

	/**
	 * Panels in rows, the last row padded so widths match.
	 *
	 * @since NEXT_VERSION
	 * @param string[]                         $cells    Inner blocks of each panel.
	 * @param array<int, array<string, mixed>> $surfaces Colours of each panel.
	 * @param int                              $across   Panels in a row.
	 * @return string[]
	 */
	private function panel_rows( array $cells, array $surfaces, int $across ): array {
		$rows = [];
		foreach ( array_chunk( $cells, max( 1, $across ) ) as $number => $row ) {
			$rows[] = $this->panels( array_pad( $row, $across, '' ), array_slice( $surfaces, $number * $across, $across ) );
		}

		return $rows;
	}

	/**
	 * A section's heading and words above its panels.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @param string[]             $body  The panels.
	 * @return string
	 */
	private function headed( array $s, int $level, array $body ): string {
		return Blocks::join(
			array_merge(
				[
					$this->heading( $s['title'], $level, null, self::HEAD_SIZE ),
					$this->paragraphs( $s['text'], '', '1.1rem' ),
				],
				$body
			)
		);
	}

	/**
	 * The opening in a panel of the brand colour, with the picture beside it.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @return string
	 */
	private function opener( array $s, int $level ): string {
		$accent = $this->surfaces()['accent'];
		$words  = $this->tile(
			Blocks::join(
				[
					'' === $s['detail'] ? '' : Blocks::paragraph( '<strong>' . self::text( $s['detail'] ) . '</strong>', [ 'size' => '0.95rem' ] ),
					$this->heading( $s['title'], $level, $accent['text'], self::HERO_SIZE ),
					$this->paragraphs( $s['text'], '', '1.2rem' ),
					$this->actions( $s['buttons'], $accent ),
				]
			),
			$accent,
			$this->space( self::PANEL )
		);
		if ( null === $s['picture'] ) {
			return $words;
		}
		$picture = Blocks::image( $this->picture( $s['picture'] ), '4/5', $this->radius( self::RADIUS ), true );

		return self::picture_beside( $s, $picture, $words, 'center', self::GAP, 40 );
	}

	/**
	 * Cards as panels, some in the strong tone. Four without pictures sit unevenly, two by two.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @return string[]
	 */
	private function cards_in_tiles( array $s, int $level ): array {
		$below    = self::item_level( $s, $level );
		$count    = count( $s['items'] );
		$pictured = null !== $s['items'][0]['picture'];
		$mosaic   = ! $pictured && 4 === $count;
		$cells    = [];
		$surfaces = [];
		foreach ( $s['items'] as $index => $item ) {
			$surface    = $this->surfaces()[ ! $pictured && ( 0 === $index || ( $mosaic && 3 === $index ) ) ? 'strong' : 'soft' ];
			$surfaces[] = $surface;
			$cells[]    = Blocks::join(
				[
					$pictured ? Blocks::image( $this->picture( $item['picture'] ), '4/3', $this->radius( '16px' ), true ) : '',
					$this->heading( $item['title'], $below, $surface['text'], self::TILE_SIZE ),
					'' === $item['text'] ? '' : Blocks::paragraph( $item['text'] ),
				]
			);
		}

		if ( $mosaic ) {
			return [
				$this->panels( array_slice( $cells, 0, 2 ), array_slice( $surfaces, 0, 2 ), [ '60%', '40%' ] ),
				$this->panels( array_slice( $cells, 2 ), array_slice( $surfaces, 2 ), [ '40%', '60%' ] ),
			];
		}

		// Four sit two by two, so that none is left on a row of its own.
		return $this->panel_rows( $cells, $surfaces, 4 === $count ? 2 : min( $s['columns'], 3 ) );
	}

	/**
	 * Steps as panels with very large numbers.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @return string[]
	 */
	private function numbered( array $s, int $level ): array {
		$below = self::item_level( $s, $level );
		$soft  = $this->surfaces()['soft'];
		$cells = [];
		foreach ( $s['items'] as $index => $item ) {
			$cells[] = Blocks::join(
				[
					Blocks::paragraph(
						'<strong>' . \number_format_i18n( $index + 1 ) . '</strong>',
						[
							'size'  => self::FIGURE,
							'flush' => true,
						]
					),
					$this->heading( $item['title'], $below, $soft['text'], self::TILE_SIZE ),
					Blocks::paragraph( $item['text'] ),
				]
			);
		}

		return [ $this->panels( $cells, array_fill( 0, count( $cells ), $soft ) ) ];
	}

	/**
	 * Words in a panel with the picture beside it.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @return string
	 */
	private function feature( array $s, int $level ): string {
		$soft  = $this->surfaces()['soft'];
		$words = $this->tile(
			Blocks::join(
				[
					$this->heading( $s['title'], $level, $soft['text'], self::SECTION_SIZE ),
					$this->paragraphs( $s['text'] ),
					Blocks::list_of( $s['points'] ),
					$this->actions( $s['buttons'], $soft ),
				]
			),
			$soft,
			$this->space( self::PANEL )
		);
		if ( null === $s['picture'] ) {
			return $words;
		}
		$picture = Blocks::image( $this->picture( $s['picture'] ), '1', $this->radius( self::RADIUS ), true );

		return self::picture_beside( $s, $picture, $words, 'center', self::GAP, 45 );
	}

	/**
	 * Very large figures, each panel in its own tone.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s Checked section.
	 * @return string[]
	 */
	private function figures( array $s ): array {
		$tones    = [ 'strong', 'accent', 'soft' ];
		$cells    = [];
		$surfaces = [];
		foreach ( $s['items'] as $index => $item ) {
			$surfaces[] = $this->surfaces()[ $tones[ $index % 3 ] ];
			$cells[]    = Blocks::join(
				[
					Blocks::paragraph(
						'<strong>' . self::text( $item['title'] ) . '</strong>',
						[
							'size'  => self::FIGURE,
							'flush' => true,
						]
					),
					Blocks::paragraph( self::text( $item['text'] ), [ 'size' => '1.1rem' ] ),
				]
			);
		}

		$per_row = 4 === count( $cells ) ? 2 : count( $cells );

		return $this->panel_rows( $cells, $surfaces, $per_row );
	}

	/**
	 * Plans as panels. A featured one is in the strong tone.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @return string[]
	 */
	private function plans( array $s, int $level ): array {
		$below    = self::item_level( $s, $level );
		$cells    = [];
		$surfaces = [];
		foreach ( $s['items'] as $item ) {
			$surface    = $this->surfaces()[ $item['featured'] ? 'strong' : 'soft' ];
			$surfaces[] = $surface;
			$cells[]    = Blocks::join(
				[
					$this->heading( $item['title'], $below, $surface['text'], self::TILE_SIZE ),
					Blocks::paragraph(
						'<strong>' . self::text( $item['detail'] ) . '</strong>',
						[
							'size'  => 'clamp(2.2rem, 4vw, 3.2rem)',
							'flush' => true,
						]
					),
					'' === $item['text'] ? '' : Blocks::paragraph( $item['text'] ),
					Blocks::list_of( $item['points'] ),
					$this->actions( $item['buttons'], $surface ),
				]
			);
		}

		return [ $this->panels( $cells, $surfaces ) ];
	}

	/**
	 * Quotations as panels, up to three in a row.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s Checked section.
	 * @return string[]
	 */
	private function sayings( array $s ): array {
		$soft  = $this->surfaces()['soft'];
		$cells = array_map(
			static fn( array $item ): string => Blocks::quote( $item['text'], self::text( $item['citation'] ), $soft ),
			$s['items']
		);
		$count = count( $cells );

		return $this->panel_rows( $cells, array_fill( 0, $count, $soft ), $count <= 3 ? $count : ( 4 === $count ? 2 : 3 ) );
	}
}
