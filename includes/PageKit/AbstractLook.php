<?php
/**
 * What the looks with their own frame for every section share.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gives each type of section to the look, and puts the look's section block around it.
 *
 * Such a look sets its own colours, so the tone asked for is not used. How it arranges a section
 * may depend on what is there and how many there are, but never on how long the words are: a page
 * is recognised by drawing it again with other words in it.
 *
 * @since NEXT_VERSION
 */
abstract class AbstractLook extends SectionKit {

	protected const LAYOUTS = [ 'pricing', 'quotes' ];

	/**
	 * The section block: a class for the look's own rules in ThemePages::readable_css(), its
	 * content width, the space above, beside and below its content, and between its blocks.
	 */
	protected const NAME  = '';
	protected const FRAME = '1240px';
	protected const ROOM  = [ '1.5rem', self::SIDE, '3rem' ];
	protected const GAP   = '2rem';

	/**
	 * Corner radius, and the sizes of a section's heading, an item's and a price.
	 */
	protected const RADIUS     = '';
	protected const HEAD_SIZE  = self::SECTION_SIZE;
	protected const TITLE_SIZE = '1.5rem';
	protected const PRICE_SIZE = '1.6rem';

	/**
	 * The tone that a layout of an add-on sits on, and that of a card in it which stands out.
	 */
	protected const LAYOUT_TONE   = 'plain';
	protected const FEATURED_TONE = 'soft';

	/**
	 * The opening of a page.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	abstract protected function opener( array $s, int $level ): string;

	/**
	 * Cards, with a picture each or none.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	abstract protected function stories( array $s, int $level ): string;

	/**
	 * A picture beside words and points.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	abstract protected function feature( array $s, int $level ): string;

	/**
	 * Steps in order.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	abstract protected function numbered( array $s, int $level ): string;

	/**
	 * Figures and what they count.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	abstract protected function figures( array $s, int $level ): string;

	/**
	 * Plans with their prices.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	abstract protected function plans( array $s, int $level ): string;

	/**
	 * What people said.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	abstract protected function sayings( array $s, int $level ): string;

	/**
	 * The next step.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @return string
	 */
	abstract protected function closing( array $s, int $level ): string;

	/**
	 * A section's heading and words with one block of anything beside or below them.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section's heading.
	 * @param string               $body  Blocks.
	 * @return string
	 */
	abstract protected function framed( array $s, int $level, string $body ): string;

	/**
	 * The blocks of an add-on's layout, set the way the look sets its own.
	 *
	 * @param string $layout Blocks.
	 * @return string
	 */
	abstract protected function around( string $layout ): string;

	/**
	 * Markup for one checked section.
	 *
	 * @param array<string, mixed> $s      Checked section.
	 * @param int                  $level  Level of the section's heading.
	 * @param string|null          $before Tone of the section above, not used.
	 * @param string|null          $after  Tone of the section below, not used.
	 * @return string
	 */
	protected function build( array $s, int $level, ?string $before, ?string $after ): string {
		return $this->shell(
			$s,
			match ( $s['type'] ) {
				'hero'      => $this->opener( $s, $level ),
				'cards'     => $this->stories( $s, $level ),
				'media'     => $this->feature( $s, $level ),
				'steps'     => $this->numbered( $s, $level ),
				'stats'     => $this->figures( $s, $level ),
				'pricing'   => $this->plans( $s, $level ),
				'quotes'    => $this->sayings( $s, $level ),
				'questions' => $this->framed( $s, $level, self::answers( $s ) ),
				// Beside a heading there is less room for two words side by side.
				'facts'     => $this->framed( $s, $level, Blocks::table( self::fact_rows( $s ), 22 ) ),
				'text'      => $this->framed( [ 'text' => [] ] + $s, $level, $this->paragraphs( $s['text'] ) ),
				'form'      => $this->framed( $s, $level, Blocks::shortcode( ContactForms::shortcode( $s['form']['plugin'], $s['form']['id'] ) ) ),
				default     => $this->closing( $s, $level ),
			}
		);
	}

	/**
	 * The full width block of a section.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param string               $inner Its blocks.
	 * @param string               $width Content width.
	 * @return string
	 */
	private function shell( array $s, string $inner, string $width = '' ): string {
		[ $top, $side, $bottom ] = static::ROOM;

		return Blocks::group(
			$this->wrapping( $s, $inner ),
			[
				'full'         => true,
				'class'        => 'plume-' . static::NAME,
				'padding'      => [ $this->space( $top ), $side, $this->space( $bottom ), $side ],
				'flush'        => true,
				'gap'          => static::GAP,
				'content_size' => '' === $width ? static::FRAME : $width,
				'metadata'     => self::name_of( $s['type'] ),
			]
		);
	}

	/**
	 * The sizes and colours a layout of an add-on uses.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param string $tone Tone asked for, not used.
	 * @return array<string, mixed>
	 */
	public function layout_style( string $tone ): array {
		$surface = $this->surfaces()[ static::LAYOUT_TONE ];

		return [
			'sizes'          => [
				'main'    => static::HEAD_SIZE,
				'section' => static::HEAD_SIZE,
				'item'    => static::TITLE_SIZE,
				'price'   => static::PRICE_SIZE,
				'lead'    => '1.2rem',
			],
			'surface'        => $surface,
			'ink'            => 'plain' === static::LAYOUT_TONE ? null : $surface['text'],
			'picture_radius' => $this->radius( static::RADIUS ),
			'quote_radius'   => $this->radius( static::RADIUS ),
			'gap'            => static::GAP,
			'intro'          => self::INTRO,
			'centres'        => true,
		];
	}

	/**
	 * How a layout of an add-on draws a card.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param string $tone     Tone asked for, not used.
	 * @param bool   $featured Whether it stands out.
	 * @return array<string, mixed>
	 */
	public function layout_card( string $tone, bool $featured ): array {
		$surface = $this->on_section( static::LAYOUT_TONE, $this->surfaces()[ $featured ? static::FEATURED_TONE : 'plain' ] );

		return [
			'options' => [
				'surface' => $surface,
				'radius'  => $this->radius( static::RADIUS ),
				'padding' => '1.75rem',
			],
			'surface' => $surface,
			'ink'     => $surface['text'],
		];
	}

	/**
	 * The section block around a layout of an add-on.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s      Checked section.
	 * @param string               $inner  Blocks.
	 * @param string|null          $before Tone of the section above, not used.
	 * @param string|null          $after  Tone of the section below, not used.
	 * @param bool                 $narrow Whether it holds words to read.
	 * @return string
	 */
	public function layout_shell( array $s, string $inner, ?string $before, ?string $after, bool $narrow ): string {
		return $this->shell( $s, $this->around( $inner ), $narrow ? self::NARROW : '' );
	}

	/**
	 * One line or paragraph, or nothing when it is empty.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param string $html  Escaped or converted text.
	 * @param string $size  Font size, or '' for the theme's.
	 * @param string $align 'center', or '' for none.
	 * @param bool   $flush Without the theme's margins, which grow with the letters.
	 * @return string
	 */
	protected static function line( string $html, string $size = '', string $align = '', bool $flush = false ): string {
		return '' === $html ? '' : Blocks::paragraph(
			$html,
			array_filter(
				[
					'size'  => $size,
					'align' => $align,
					'flush' => $flush,
				]
			)
		);
	}

	/**
	 * A figure, price or label in strong letters, or nothing when it is empty.
	 *
	 * Sizes that grow with the screen are for large letters, where the theme's margins would be large too.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param string $text  Plain text.
	 * @param string $size  Font size.
	 * @param string $align 'center', or '' for none.
	 * @return string
	 */
	protected static function strong( string $text, string $size, string $align = '' ): string {
		return '' === $text ? '' : self::line( '<strong>' . self::text( $text ) . '</strong>', $size, $align, str_contains( $size, 'clamp' ) );
	}
}
