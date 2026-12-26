<?php
/**
 * The Editorial look.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws the same checked sections like a magazine: left aligned, thin lines instead of boxes, very
 * large headings, square cornered pictures, and colour kept for the next step.
 *
 * @since NEXT_VERSION
 */
final class EditorialLook extends SectionKit {

	private const HERO_SIZE  = 'clamp(2.6rem, 7.4vw, 5.6rem)';
	private const SIDE_SIZE  = 'clamp(1.5rem, 2.6vw, 2.1rem)';
	private const LARGE_SIZE = 'clamp(2.2rem, 5.6vw, 4.2rem)';

	/**
	 * The line between the items of a section: a grey that shows on light and dark themes.
	 *
	 * @since NEXT_VERSION
	 */
	private const ITEM_RULE = '#8888884d';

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
		switch ( $s['type'] ) {
			case 'hero':
				return $this->shell( $s, $this->opener( $s, $level ), 'clamp(2rem, 5vw, 4rem)' );
			case 'cards':
				$inner = null === $s['items'][0]['picture'] ? $this->aside( $s, $level, $this->entries( $s, $level, false ) ) : $this->gallery( $s, $level );
				break;
			case 'steps':
				$inner = $this->aside( $s, $level, $this->entries( $s, $level, true ) );
				break;
			case 'media':
				$inner = $this->feature( $s, $level );
				break;
			case 'stats':
				$inner = $this->aside( $s, $level, $this->figures( $s ) );
				break;
			case 'pricing':
				$inner = $this->plans( $s, $level );
				break;
			case 'quotes':
				$inner = $this->aside( $s, $level, $this->sayings( $s ) );
				break;
			case 'questions':
				$inner = $this->aside( $s, $level, self::answers( $s ) );
				break;
			case 'facts':
				$inner = $this->aside( $s, $level, Blocks::table( self::fact_rows( $s ) ) );
				break;
			case 'text':
				$inner = $this->aside( $s, $level, $this->paragraphs( $s['text'] ), false );
				break;
			case 'form':
				$inner = $this->aside( $s, $level, Blocks::shortcode( ContactForms::shortcode( $s['form']['plugin'], $s['form']['id'] ) ) );
				break;
			default: // The call to action, the one section in colour.
				$surface = $this->surfaces()['strong'];
				$heading = $this->heading( $s['title'], $level, $surface['text'], self::LARGE_SIZE );
				$rest    = Blocks::join(
					[
						$this->paragraphs( $s['text'], '', '1.1rem' ),
						$this->actions( $s['buttons'], $surface ),
					]
				);
				$inner   = Blocks::columns( [ $heading, $rest ], 'bottom', '2rem', [ [ 'width' => '60%' ], [ 'width' => '40%' ] ] );

				return $this->shell( $s, $inner, 'clamp(3rem, 7vw, 5.5rem)', $surface );
		}

		return $this->shell( $s, $inner, 'clamp(1.5rem, 3.5vw, 2.75rem)' );
	}

	/**
	 * Editorial's own sizes, on the page's colours, and everything left aligned.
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
				'section' => self::SIDE_SIZE,
				'item'    => self::ITEM_SIZE,
				'price'   => 'clamp(2rem, 4vw, 3rem)',
				'lead'    => '1.25rem',
			],
			'surface'        => $this->surfaces()['plain'],
			'ink'            => null,
			'picture_radius' => $this->radius( '' ),
			'quote_radius'   => $this->radius( '' ),
			'gap'            => '2rem',
			'intro'          => self::INTRO,
			'centres'        => false,
		];
	}

	/**
	 * A line above instead of a card, and colour for the one that stands out.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param string $tone     The section's tone, which this look does not use.
	 * @param bool   $featured Whether it stands out.
	 * @return array{options: array<string, mixed>, surface: array<string, mixed>, ink: array<string, string>|null}
	 */
	public function layout_card( string $tone, bool $featured ): array {
		$surface = $this->surfaces()[ $featured ? 'strong' : 'plain' ];

		return [
			'options' => $featured
				? [
					'surface' => $surface,
					'radius'  => $this->radius( '' ),
					'padding' => '2rem',
				]
				: [
					'rule'    => self::ITEM_RULE,
					'padding' => [ '1.1rem', '0', '0', '0' ],
				],
			'surface' => $surface,
			'ink'     => $featured ? $surface['text'] : null,
		];
	}

	/**
	 * A layout under a line across the page. An opening has no line.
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
		$width = $narrow ? self::NARROW : self::WIDE;

		return 'hero' === $s['type']
			? $this->shell( $s, $inner, 'clamp(2rem, 5vw, 4rem)', [], $width )
			: $this->shell( $s, $this->ruled( $inner ), 'clamp(1.5rem, 3.5vw, 2.75rem)', [], $width );
	}

	/**
	 * The full width block of a section.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s       Checked section.
	 * @param string               $inner   Its blocks.
	 * @param string               $space   Space above and below.
	 * @param array<string, mixed> $surface Colours, or none for the theme's own.
	 * @param string               $width   Content width.
	 * @return string
	 */
	private function shell( array $s, string $inner, string $space, array $surface = [], string $width = self::WIDE ): string {
		return Blocks::group(
			$this->wrapping( $s, $inner ),
			[
				'full'         => true,
				'surface'      => $surface,
				'padding'      => [ $this->space( $space ), self::SIDE, $this->space( $space ), self::SIDE ],
				'flush'        => true,
				'gap'          => '1.5rem',
				'content_size' => $width,
				'metadata'     => self::name_of( $s['type'] ),
			]
		);
	}

	/**
	 * A line across the page, with the section under it.
	 *
	 * @since NEXT_VERSION
	 * @param string $inner Blocks under the line.
	 * @return string
	 */
	private function ruled( string $inner ): string {
		return Blocks::box(
			$inner,
			[
				'rule'    => $this->surfaces()['plain']['text']['hex'],
				'padding' => [ $this->space( '2rem' ), '0', '0', '0' ],
			]
		);
	}

	/**
	 * The heading in a narrow column on the left and the content on the right.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @param string               $body  The content.
	 * @param bool                 $intro Whether the section's words belong under the heading.
	 * @return string
	 */
	private function aside( array $s, int $level, string $body, bool $intro = true ): string {
		$head = Blocks::join(
			[
				$this->heading( $s['title'], $level, null, self::SIDE_SIZE ),
				$intro ? $this->paragraphs( $s['text'] ) : '',
			]
		);
		if ( '' === $head ) {
			return $this->ruled( $body );
		}

		return $this->ruled( Blocks::columns( [ $head, $body ], 'top', '2.5rem', [ [ 'width' => '33.33%' ], [ 'width' => '66.66%' ] ] ) );
	}

	/**
	 * The opening: a very large heading, the words with the buttons beside them, then the picture.
	 *
	 * The words come before the buttons, so that a phone shows them in that order.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @return string
	 */
	private function opener( array $s, int $level ): string {
		$words   = $this->paragraphs( $s['text'], '', '1.25rem' );
		$buttons = $this->actions( $s['buttons'], $this->surfaces()['plain'] );
		$under   = '' !== $words && '' !== $buttons
			? Blocks::columns( [ $words, $buttons ], 'bottom', '2rem', [ [ 'width' => '60%' ], [ 'width' => '40%' ] ] )
			: $words . $buttons;

		return Blocks::join(
			[
				'' === $s['detail'] ? '' : Blocks::paragraph( '<strong>' . self::text( $s['detail'] ) . '</strong>', [ 'size' => '0.95rem' ] ),
				$this->heading( $s['title'], $level, null, self::HERO_SIZE ),
				$under,
				null === $s['picture'] ? '' : Blocks::image( $this->picture( $s['picture'] ), '16/9', $this->radius( '' ), true ),
			]
		);
	}

	/**
	 * Cards or steps as lines: the title on the left, the words on the right.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s        Checked section.
	 * @param int                  $level    Level of the section heading.
	 * @param bool                 $numbered Whether the items are numbered.
	 * @return string
	 */
	private function entries( array $s, int $level, bool $numbered ): string {
		$below = self::item_level( $s, $level );
		$rows  = [];
		foreach ( $s['items'] as $index => $item ) {
			$head   = Blocks::join(
				[
					$numbered ? Blocks::paragraph( '<strong>' . \number_format_i18n( $index + 1 ) . '</strong>', [ 'flush' => true ] ) : '',
					$this->heading( $item['title'], $below, null, self::ITEM_SIZE ),
				]
			);
			$rows[] = Blocks::box(
				Blocks::columns(
					[ $head, '' === $item['text'] ? '' : Blocks::paragraph( $item['text'] ) ],
					'top',
					'1rem',
					[ [ 'width' => '45%' ], [ 'width' => '55%' ] ]
				),
				[
					'rule'    => self::ITEM_RULE,
					'padding' => [ '1.1rem', '0', '0', '0' ],
				]
			);
		}

		return Blocks::join( $rows );
	}

	/**
	 * Cards with pictures: square pictures in a grid, without boxes.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @return string
	 */
	private function gallery( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$cells = [];
		foreach ( $s['items'] as $item ) {
			$cells[] = Blocks::join(
				[
					Blocks::image( $this->picture( $item['picture'] ), '1', $this->radius( '' ), true ),
					$this->heading( $item['title'], $below, null, self::ITEM_SIZE ),
					'' === $item['text'] ? '' : Blocks::paragraph( $item['text'] ),
				]
			);
		}
		$head = Blocks::join( [ $this->heading( $s['title'], $level, null, self::SIDE_SIZE ), $this->paragraphs( $s['text'] ) ] );

		return $this->ruled( Blocks::join( array_merge( [ $head ], self::rows( $cells, $s['columns'] ) ) ) );
	}

	/**
	 * Words with a tall picture beside them.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @return string
	 */
	private function feature( array $s, int $level ): string {
		$words = [
			$this->paragraphs( $s['text'], '', '1.1rem' ),
			Blocks::list_of( $s['points'] ),
			$this->actions( $s['buttons'], $this->surfaces()['plain'] ),
		];
		if ( null === $s['picture'] ) {
			return $this->aside( $s, $level, Blocks::join( $words ), false );
		}

		$words   = Blocks::join( array_merge( [ $this->heading( $s['title'], $level, null, 'clamp(1.8rem, 3.6vw, 3rem)' ) ], $words ) );
		$picture = Blocks::image( $this->picture( $s['picture'] ), '3/4', $this->radius( '' ), true );

		return self::picture_beside( $s, $picture, $words, 'bottom', '3.5rem', 41 );
	}

	/**
	 * Very large figures.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s Checked section.
	 * @return string
	 */
	private function figures( array $s ): string {
		$cells = array_map(
			static fn( array $item ): string => Blocks::join(
				[
					Blocks::paragraph(
						'<strong>' . self::text( $item['title'] ) . '</strong>',
						[
							'size'  => 'clamp(3rem, 7vw, 5.5rem)',
							'flush' => true,
						]
					),
					Blocks::paragraph( self::text( $item['text'] ) ),
				]
			),
			$s['items']
		);

		return Blocks::join( self::rows( $cells, 2 ) );
	}

	/**
	 * Plans one under another: name and price on the left, what is in it on the right.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @return string
	 */
	private function plans( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$head  = Blocks::join( [ $this->heading( $s['title'], $level, null, self::SIDE_SIZE ), $this->paragraphs( $s['text'] ) ] );
		$rows  = [];
		foreach ( $s['items'] as $item ) {
			$surface = $this->surfaces()[ $item['featured'] ? 'strong' : 'plain' ];
			$ink     = $item['featured'] ? $surface['text'] : null;
			$rows[]  = Blocks::box(
				Blocks::columns(
					[
						Blocks::join(
							[
								$this->heading( $item['title'], $below, $ink, self::ITEM_SIZE ),
								Blocks::paragraph(
									'<strong>' . self::text( $item['detail'] ) . '</strong>',
									[
										'size'  => 'clamp(2rem, 4vw, 3rem)',
										'flush' => true,
									]
								),
							]
						),
						Blocks::join(
							[
								'' === $item['text'] ? '' : Blocks::paragraph( $item['text'] ),
								Blocks::list_of( $item['points'] ),
								$this->actions( $item['buttons'], $surface ),
							]
						),
					],
					'top',
					'1.5rem',
					[ [ 'width' => '45%' ], [ 'width' => '55%' ] ]
				),
				$item['featured']
					? [
						'surface' => $surface,
						'radius'  => $this->radius( '' ),
						'padding' => '2rem',
					]
					: [
						'rule'    => self::ITEM_RULE,
						'padding' => [ '1.5rem', '0', '0', '0' ],
					]
			);
		}

		return $this->ruled( Blocks::join( array_merge( [ $head ], $rows ) ) );
	}

	/**
	 * Quotations set large, one under another.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s Checked section.
	 * @return string
	 */
	private function sayings( array $s ): string {
		$surface = $this->surfaces()['plain'];
		$quotes  = array_map(
			fn( array $item ): string => Blocks::box(
				Blocks::quote( $item['text'], self::text( $item['citation'] ), $surface, $this->radius( '' ) ),
				[
					'rule'    => self::ITEM_RULE,
					'padding' => [ '0.5rem', '0', '0', '0' ],
				]
			),
			$s['items']
		);

		return Blocks::join( $quotes );
	}
}
