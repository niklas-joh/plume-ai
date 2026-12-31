<?php
/**
 * Builds pages and sections from a checked list, as core blocks.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

use Plume\Extension\Hooks;
use Plume\Extension\SectionCanvas;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns SectionList's sections and the theme's colours into block markup.
 *
 * Only core blocks, so a page keeps working and looking the same without Plume. Nothing is
 * saved and nothing is sent anywhere. The caller must pass the markup through `wp_slash()`
 * before `wp_insert_post()` or `wp_update_post()`, or block settings are damaged.
 *
 * @since 2.7.0
 */
class SectionKit {

	/**
	 * The looks a page can be drawn in. The first is this class's own.
	 *
	 * @since NEXT_VERSION
	 */
	public const LOOKS = [ 'clear', 'magazine', 'mosaic', 'showcase', 'sidebar', 'poster' ];

	/**
	 * Section types whose layouts from an add-on this look draws, or null for every type. In any
	 * other the section keeps the name of its layout, and has it again in a look that draws it.
	 *
	 * @since NEXT_VERSION
	 * @var string[]|null
	 */
	protected const LAYOUTS = null;

	/**
	 * What this design is called, for an add-on that draws a layout by design.
	 *
	 * @since NEXT_VERSION
	 */
	protected const NAME = 'clear';

	/**
	 * Whether the look also draws any section in a layout made for it, one whose name starts with v2-.
	 * The looks that came after those names leave them out for good, as pages may hold them.
	 *
	 * @since NEXT_VERSION
	 */
	protected const TAKES_V2 = false;

	/**
	 * In place of a look, for a section added to a page made by hand: drawn as the first
	 * look, but with the theme's writing width and text sizes, to sit with what is there.
	 *
	 * @since NEXT_VERSION
	 */
	public const AS_PAGE = 'page';

	/**
	 * Space above and below a section, and half of it for one that touches the same tone.
	 *
	 * @since 2.7.0
	 */
	protected const SPACE        = [ 'clamp(3rem, 7vw, 6rem)', 'clamp(1.5rem, 3.5vw, 3rem)' ];
	protected const SPACE_STATS  = [ 'clamp(2.5rem, 5vw, 4rem)', 'clamp(1.25rem, 2.5vw, 2rem)' ];
	protected const SPACE_CENTRE = [ 'clamp(4rem, 10vw, 8rem)', 'clamp(2rem, 5vw, 4rem)' ];
	protected const SIDE         = 'clamp(1.25rem, 4vw, 3rem)';

	/**
	 * Content widths.
	 *
	 * @since 2.7.0
	 */
	protected const WIDE   = '1140px';
	protected const HERO   = '820px';
	protected const NARROW = '760px';
	protected const INTRO  = '640px';

	/**
	 * Heading sizes.
	 *
	 * @since 2.7.0
	 */
	protected const MAIN_SIZE    = 'clamp(2.2rem, 5vw, 3.8rem)';
	protected const SECTION_SIZE = 'clamp(1.6rem, 3vw, 2.4rem)';
	protected const CLOSING_SIZE = 'clamp(1.8rem, 4vw, 2.8rem)';
	protected const ITEM_SIZE    = 'clamp(1.2rem, 1.1rem + 0.4vw, 1.35rem)';

	/**
	 * Space between cards, the same as between their rows so that they sit evenly on a phone.
	 *
	 * @since NEXT_VERSION
	 */
	protected const CARD_GAP = '1.5rem';

	/**
	 * The theme's colours, read once.
	 *
	 * @var array<string, array<string, array>>|null
	 */
	protected ?array $surfaces = null;

	/**
	 * The adjustments of the design being drawn, as DesignSettings::clean() leaves them.
	 *
	 * @var array{style: string, colour: string, corners: string, spacing: string, headings: string}
	 */
	private array $design;

	/**
	 * Set up a kit.
	 *
	 * @since NEXT_VERSION
	 * @param bool                  $as_page Whether to take the page's width and text sizes, as AS_PAGE does.
	 * @param array<string, string> $design  A design's adjustments. None draws the look as it is.
	 */
	public function __construct( private bool $as_page = false, array $design = [] ) {
		$this->design = DesignSettings::clean( $design );
	}

	/**
	 * The kit that draws a look.
	 *
	 * @since NEXT_VERSION
	 * @param string                $look   One of LOOKS, or AS_PAGE. Anything else gives the first look.
	 * @param array<string, string> $design Adjustments to the look, as DesignSettings::clean() leaves them.
	 * @return SectionKit
	 */
	public static function for_look( string $look, array $design = [] ): SectionKit {
		// Which values count as the look's own depends on the look.
		$design = [ 'style' => $look ] + $design;

		return match ( $look ) {
			'magazine'    => new MagazineLook( false, $design ),
			'mosaic'      => new MosaicLook( false, $design ),
			'showcase'    => new ShowcaseLook( false, $design ),
			'sidebar'     => new SidebarLook( false, $design ),
			'poster'      => new PosterLook( false, $design ),
			self::AS_PAGE => new self( true ),
			default       => new self( false, $design ),
		};
	}

	/**
	 * The same kit drawing with colours read earlier, such as those a page was made with.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array<string, array>> $surfaces As ThemeColours::surfaces() gave them.
	 * @return static
	 */
	public function with_surfaces( array $surfaces ): static {
		$kit           = clone $this;
		$kit->surfaces = $surfaces;

		return $kit;
	}

	/**
	 * The theme's colours, with the design's colour as the brand colour.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array<string, array>>
	 */
	public function surfaces(): array {
		return $this->surfaces ??= ThemeColours::surfaces( $this->design['colour'], DesignSettings::light( $this->design ) );
	}

	/**
	 * Space around a section, tighter or wider where the design asks for that.
	 *
	 * @since NEXT_VERSION
	 * @param string $size The look's own space.
	 * @return string
	 */
	public function space( string $size ): string {
		return self::scaled(
			$size,
			[
				'compact' => 0.6,
				'roomy'   => 1.6,
			][ $this->design['spacing'] ] ?? 1.0
		);
	}

	/**
	 * The corner radius of a picture, card or panel.
	 *
	 * @since NEXT_VERSION
	 * @param string $own The look's own radius, or '' for none.
	 * @return string '' for square corners.
	 */
	public function radius( string $own ): string {
		return match ( $this->design['corners'] ) {
			'square' => '',
			'soft'   => '8px',
			'round'  => '24px',
			default  => $own,
		};
	}

	/**
	 * Sizes with every rem and vw figure multiplied.
	 *
	 * @param string $size   A CSS length or clamp().
	 * @param float  $factor 1 leaves it exactly as written.
	 * @return string
	 */
	private static function scaled( string $size, float $factor ): string {
		return 1.0 === $factor ? $size : (string) preg_replace_callback(
			'/(\d*\.?\d+)(rem|vw)/',
			static fn( array $found ): string => round( (float) $found[1] * $factor, 3 ) . $found[2],
			$size
		);
	}

	/**
	 * A whole page.
	 *
	 * @since 2.7.0
	 * @param mixed $input             What the model sent: `[ 'sections' => [ ... ] ]`. See SectionList::schema().
	 * @param bool  $theme_shows_title Whether the theme prints the page title as the main heading. If it does
	 *                                 not, the first section's title becomes the main heading.
	 * @return string|\WP_Error Block markup, or why the list cannot be built.
	 */
	public function page( mixed $input, bool $theme_shows_title ): string|\WP_Error {
		$sections = SectionList::check( $input );
		if ( \is_wp_error( $sections ) ) {
			return $sections;
		}
		if ( ! $theme_shows_title && '' === $sections[0]['title'] ) {
			return $this->no_main_heading();
		}

		$blocks = [];
		foreach ( $sections as $index => $section ) {
			$blocks[] = $this->draw(
				$section,
				0 === $index && ! $theme_shows_title ? 1 : 2,
				isset( $sections[ $index - 1 ] ) ? self::tone_of( $sections[ $index - 1 ] ) : null,
				isset( $sections[ $index + 1 ] ) ? self::tone_of( $sections[ $index + 1 ] ) : null
			);
		}

		return Blocks::join( $blocks );
	}

	/**
	 * One section, for adding to a page or replacing one.
	 *
	 * @since 2.7.0
	 * @param mixed                $input   What the model sent for one section.
	 * @param array<string, mixed> $context Optional `level` (1 when this section's title is the page's main
	 *                                      heading, otherwise 2), and `before` and `after`, the tones of the
	 *                                      neighbouring sections.
	 * @return string|\WP_Error
	 */
	public function section( mixed $input, array $context = [] ): string|\WP_Error {
		$section = SectionList::check_section( $input );
		if ( \is_wp_error( $section ) ) {
			return $section;
		}
		$level = 1 === ( $context['level'] ?? 2 ) ? 1 : 2;
		if ( 1 === $level && '' === $section['title'] ) {
			return $this->no_main_heading();
		}

		return $this->draw( $section, $level, $context['before'] ?? null, $context['after'] ?? null );
	}

	/**
	 * Refusal for a main heading section with no title.
	 *
	 * @since 2.7.0
	 * @return \WP_Error
	 */
	private function no_main_heading(): \WP_Error {
		return new \WP_Error(
			'plume_page_kit_invalid',
			\__( 'Section 1, title: the theme does not show a page title, so the first section needs one as the main heading.', 'plume' ),
			[
				'section' => 1,
				'field'   => 'title',
			]
		);
	}

	/**
	 * The tone a neighbour sees. A picture behind words has none.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $section A checked section.
	 * @return string|null
	 */
	private static function tone_of( array $section ): ?string {
		return 'picture_behind' === $section['layout'] ? null : $section['tone'];
	}

	/**
	 * Draw a section in this kit's look.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s      A checked section.
	 * @param int                  $level  Level of the section's own heading.
	 * @param string|null          $before Tone of the section above.
	 * @param string|null          $after  Tone of the section below.
	 * @return string
	 */
	private function draw( array $s, int $level, ?string $before, ?string $after ): string {
		$behind = 'hero' === $s['type'] && 'picture_behind' === $s['layout'];
		$takes  = \in_array( $s['type'], static::LAYOUTS ?? [ $s['type'] ], true ) || ( static::TAKES_V2 && self::is_v2( $s ) );
		if ( '' !== $s['variant'] && ! $behind && $takes ) {
			$canvas = new LayoutCanvas( $this, $s, $level );
			$inner  = self::arranged( $s['variant'], $canvas, static::NAME );
			if ( '' !== $inner ) {
				return $this->layout_shell( $s, $inner, $before, $after, $canvas->is_narrow() );
			}
		}

		return $this->build( $s, $level, $before, $after );
	}

	/**
	 * A section's blocks as an add-on arranges them, or '' when nothing draws that layout.
	 *
	 * @param string       $variant Name of the layout.
	 * @param LayoutCanvas $canvas  The section's parts.
	 * @param string       $design  Design it is drawn in.
	 * @return string
	 */
	private static function arranged( string $variant, LayoutCanvas $canvas, string $design = self::NAME ): string {
		/**
		 * The blocks of a section in a layout of an add-on's own.
		 *
		 * @since NEXT_VERSION
		 * @param mixed         $inner   '' for Plume's own layout.
		 * @param string        $variant Name of the layout.
		 * @param SectionCanvas $canvas  The section's parts, drawn in the page's design.
		 * @param string        $design  Name of that design.
		 */
		$inner = \apply_filters( Hooks::PAGE_LAYOUT, '', $variant, $canvas, $design ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hooks::PAGE_LAYOUT is 'plume_page_section'.

		return is_string( $inner ) ? $inner : '';
	}

	/**
	 * Whether every section that names a layout can still be drawn in it. Not so once the
	 * add-on that drew it has gone.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, mixed> $sections Sections as they are kept.
	 * @return bool
	 */
	public static function can_draw( array $sections ): bool {
		foreach ( $sections as $section ) {
			$checked = SectionList::check_section( $section );
			if ( ! \is_wp_error( $checked ) && '' !== $checked['variant'] && '' === self::arranged( $checked['variant'], new LayoutCanvas( new self(), $checked, 2 ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * What a layout draws with in this look: heading and text sizes, the colours of the
	 * section, and its shapes.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s Checked section.
	 * @return array<string, mixed>
	 */
	public function layout_style( array $s ): array {
		$tone    = $s['tone'];
		$surface = $this->surfaces()[ $tone ];

		return [
			'sizes'          => [
				'main'    => self::MAIN_SIZE,
				'section' => self::SECTION_SIZE,
				'item'    => self::ITEM_SIZE,
				'price'   => '2.2rem',
				'lead'    => '1.2rem',
			],
			'surface'        => $surface,
			'ink'            => 'plain' === $tone ? null : $surface['text'],
			'picture_radius' => $this->radius( Blocks::CARD_RADIUS ),
			'quote_radius'   => $this->radius( '' ),
			'gap'            => self::CARD_GAP,
			'intro'          => $this->width( self::INTRO ),
			'centres'        => true,
			'room'           => '1.5rem',
		];
	}

	/**
	 * Columns in a layout of an add-on.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s      Checked section.
	 * @param string[]             $cells  Blocks of each column.
	 * @param string[]             $widths Width of each, or none for equal ones.
	 * @param string               $valign How they sit against each other.
	 * @return string
	 */
	public function layout_columns( array $s, array $cells, array $widths, string $valign ): string {
		return Blocks::columns( $cells, $valign, '2.5rem', array_map( static fn( string $width ): array => [ 'width' => $width ], $widths ) );
	}

	/**
	 * Whether a section has a layout made for each design.
	 *
	 * @param array<string, mixed> $s Checked section.
	 * @return bool
	 */
	protected static function is_v2( array $s ): bool {
		return \str_starts_with( $s['variant'], 'v2-' );
	}

	/**
	 * A card of this look inside a layout.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s        Checked section.
	 * @param bool                 $featured Whether it stands out.
	 * @return array{options: array<string, mixed>, surface: array<string, mixed>, ink: array<string, string>|null}
	 */
	public function layout_card( array $s, bool $featured ): array {
		$tone = $s['tone'];
		// The strong colour would not stand out on a section of the same colour.
		$surface = $featured ? $this->on_section( $tone, $this->surfaces()[ 'strong' === $tone ? 'accent' : 'strong' ] ) : $this->card_surface( $tone );

		return [
			'options' => [
				'surface' => $surface,
				'radius'  => $this->radius( Blocks::CARD_RADIUS ),
				'padding' => '1.75rem',
			],
			'surface' => $surface,
			'ink'     => $surface['text'],
		];
	}

	/**
	 * The section block around a layout.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s      A checked section.
	 * @param string               $inner  The layout's blocks.
	 * @param string|null          $before Tone of the section above.
	 * @param string|null          $after  Tone of the section below.
	 * @param bool                 $narrow Whether the layout asks for a narrow column.
	 * @return string
	 */
	public function layout_shell( array $s, string $inner, ?string $before, ?string $after, bool $narrow ): string {
		return $this->section_group( $s, $this->wrapping( $s, $inner ), self::SPACE, $narrow ? self::NARROW : self::WIDE, $before, $after );
	}

	/**
	 * Markup for one checked section.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $s      A checked section.
	 * @param int                  $level  Level of the section's own heading.
	 * @param string|null          $before Tone of the section above.
	 * @param string|null          $after  Tone of the section below.
	 * @return string
	 */
	protected function build( array $s, int $level, ?string $before, ?string $after ): string {
		$tone    = $s['tone'];
		$surface = $this->surfaces()[ $tone ];
		// A plain section keeps the theme's own colours.
		$ink = 'plain' === $tone ? null : $surface['text'];

		if ( 'hero' === $s['type'] && 'picture_behind' === $s['layout'] ) {
			return $this->cover( $s, $level );
		}

		$space = self::SPACE;
		$width = self::WIDE;
		switch ( $s['type'] ) {
			case 'hero':
				if ( 'no_picture' === $s['layout'] ) {
					$inner = $this->opening( $s, $level, $ink, $surface, 'center' );
					$space = self::SPACE_CENTRE;
					$width = self::HERO;
				} else {
					$inner = $this->beside( $s, $this->opening( $s, $level, $ink, $surface, '' ), '4/3' );
				}
				break;
			case 'media':
				$words = Blocks::join(
					[
						$this->heading( $s['title'], $level, $ink, self::SECTION_SIZE ),
						$this->paragraphs( $s['text'] ),
						Blocks::list_of( $s['points'] ),
						$this->actions( $s['buttons'], $surface ),
					]
				);
				if ( null === $s['picture'] ) {
					$inner = $words;
					$width = self::NARROW;
				} else {
					$inner = $this->beside( $s, $words, '1' );
				}
				break;
			case 'cards':
				$inner = Blocks::join( array_merge( [ $this->intro( $s, $level, $ink ) ], $this->cards( $s, $level, $ink ) ) );
				break;
			case 'steps':
				$inner = Blocks::join( [ $this->intro( $s, $level, $ink ), $this->steps( $s, $level, $ink ) ] );
				break;
			case 'stats':
				$inner = Blocks::join( [ $this->intro( $s, $level, $ink ), $this->stats( $s ) ] );
				$space = self::SPACE_STATS;
				break;
			case 'pricing':
				$inner = Blocks::join( array_merge( [ $this->intro( $s, $level, $ink ) ], $this->pricing( $s, $level ) ) );
				$width = 1 === count( $s['items'] ) ? self::NARROW : self::WIDE;
				break;
			case 'quotes':
				$inner = Blocks::join( array_merge( [ $this->intro( $s, $level, $ink ) ], $this->quotes( $s ) ) );
				$width = 1 === count( $s['items'] ) ? self::NARROW : self::WIDE;
				break;
			case 'questions':
				$inner = Blocks::join( [ $this->intro( $s, $level, $ink ), self::answers( $s ) ] );
				$width = self::NARROW;
				break;
			case 'facts':
				$inner = Blocks::join( [ $this->intro( $s, $level, $ink ), Blocks::table( self::fact_rows( $s ) ) ] );
				$width = self::NARROW;
				break;
			case 'text':
				$inner = Blocks::join( [ $this->heading( $s['title'], $level, $ink, self::SECTION_SIZE ), $this->paragraphs( $s['text'] ) ] );
				$width = self::NARROW;
				break;
			case 'form':
				$inner = Blocks::join(
					[
						$this->heading( $s['title'], $level, $ink, self::SECTION_SIZE ),
						$this->paragraphs( $s['text'] ),
						Blocks::shortcode( ContactForms::shortcode( $s['form']['plugin'], $s['form']['id'] ) ),
					]
				);
				$width = self::NARROW;
				break;
			default: // The call to action.
				$inner = Blocks::join(
					[
						$this->heading( $s['title'], $level, $ink, self::CLOSING_SIZE, 'center' ),
						$this->paragraphs( $s['text'], 'center', '1.1rem' ),
						$this->actions( $s['buttons'], $surface, true ),
					]
				);
				$width = self::NARROW;
		}

		// A picture section is columns already.
		if ( null === $s['picture'] ) {
			$inner = $this->wrapping( $s, $inner );
		}

		return $this->section_group( $s, $inner, $space, $width, $before, $after );
	}

	/**
	 * The full width block of a section.
	 *
	 * @param array<string, mixed> $s      A checked section.
	 * @param string               $inner  Its blocks.
	 * @param string[]             $space  Space above and below, and half of it.
	 * @param string               $width  Content width.
	 * @param string|null          $before Tone of the section above.
	 * @param string|null          $after  Tone of the section below.
	 * @return string
	 */
	private function section_group( array $s, string $inner, array $space, string $width, ?string $before, ?string $after ): string {
		$tone            = $s['tone'];
		[ $full, $half ] = array_map( [ $this, 'space' ], $space );

		return Blocks::group(
			$inner,
			[
				'full'         => true,
				'surface'      => 'plain' === $tone ? [] : $this->surfaces()[ $tone ],
				'padding'      => [ $before === $tone ? $half : $full, $this->side(), $after === $tone ? $half : $full, $this->side() ],
				'flush'        => true,
				'gap'          => '1.5rem',
				'content_size' => $this->width( $width ),
				'metadata'     => self::name_of( $s['type'] ),
			]
		);
	}

	/**
	 * The width to write for a part of a section. On a page made by hand, the narrow widths
	 * give way to the theme's own (written as an empty width), so that the words line up
	 * with what is already there. A theme that states no width keeps the kit's, as the words
	 * would otherwise run across the whole screen.
	 *
	 * @since NEXT_VERSION
	 * @param string $width One of the kit's widths.
	 * @return string
	 */
	private function width( string $width ): string {
		if ( ! $this->as_page || self::WIDE === $width ) {
			return $width;
		}
		$layout = \wp_get_global_settings( [ 'layout' ] );

		return empty( $layout['contentSize'] ) ? $width : '';
	}

	/**
	 * The space to write at each side of a section. A theme with its own space at the sides
	 * of the page is left to add it to a page made by hand, so that the words start where
	 * the rest of the page's do.
	 *
	 * @since NEXT_VERSION
	 * @return string|null Null to write none.
	 */
	private function side(): ?string {
		// Compared with true: for a setting a theme does not have, WordPress returns them all.
		return $this->as_page && true === \wp_get_global_settings( [ 'useRootPaddingAwareAlignments' ] ) ? null : self::SIDE;
	}

	/**
	 * The name the editor shows for a section, and the pattern name that keeps its layout.
	 *
	 * From WordPress 7.0 a block with a pattern name has its layout locked, while words, buttons
	 * and tables stay editable. The name of the pattern does not have to be registered.
	 *
	 * @since NEXT_VERSION
	 * @param string $type Section type.
	 * @return array{name: string, patternName: string}
	 */
	protected static function name_of( string $type ): array {
		$names = [
			'hero'           => \__( 'Opening', 'plume' ),
			'cards'          => \__( 'Cards', 'plume' ),
			'media'          => \__( 'Picture and words', 'plume' ),
			'steps'          => \__( 'Steps', 'plume' ),
			'stats'          => \__( 'Figures', 'plume' ),
			'pricing'        => \__( 'Prices', 'plume' ),
			'quotes'         => \__( 'Quotes', 'plume' ),
			'questions'      => \__( 'Questions', 'plume' ),
			'facts'          => \__( 'Details', 'plume' ),
			'text'           => \__( 'Text', 'plume' ),
			'call_to_action' => \__( 'Next step', 'plume' ),
			'form'           => \__( 'Contact form', 'plume' ),
		];

		return [
			// Without these characters no save filter changes the block's settings.
			'name'        => str_replace( [ '<', '>', '&' ], '', $names[ $type ] ?? '' ),
			'patternName' => 'plume/' . str_replace( '_', '-', $type ),
		];
	}

	/**
	 * Let a very long word break instead of pushing the page sideways on a phone.
	 *
	 * Core lets words break inside a column, so a section that has such a word is put in one.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $s     Checked section.
	 * @param string               $inner The section's blocks.
	 * @return string
	 */
	public function wrapping( array $s, string $inner ): string {
		$words = array_merge( [ $s['title'], $s['detail'] ], $s['text'], $s['points'], array_column( $s['buttons'], 'label' ) );
		// Items sit in columns or a table, which break words themselves. Questions do not.
		if ( 'questions' === $s['type'] ) {
			$words = array_merge( $words, array_column( $s['items'], 'title' ), array_column( $s['items'], 'text' ) );
		}
		$words = html_entity_decode( \wp_strip_all_tags( str_replace( '<', ' <', implode( ' ', $words ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// Large headings run out of room with shorter words.
		$long = 'large' === $this->design['headings'] ? 13 : 16;

		return 1 === preg_match( '/[^\s-]{' . $long . ',}/u', $words ) ? Blocks::columns( [ $inner ] ) : $inner;
	}

	/**
	 * The words and buttons that open a page.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed>       $s       Checked section.
	 * @param int                        $level   Heading level.
	 * @param array<string, string>|null $ink     Heading colour.
	 * @param array<string, mixed>       $surface Colours behind the buttons.
	 * @param string                     $align   'center', or '' for none.
	 * @return string
	 */
	private function opening( array $s, int $level, ?array $ink, array $surface, string $align ): string {
		$eyebrow = '' === $s['detail'] ? '' : Blocks::paragraph(
			'<strong>' . self::text( $s['detail'] ) . '</strong>',
			[
				'align' => $align,
				'size'  => '0.95rem',
			]
		);

		return Blocks::join(
			[
				$eyebrow,
				$this->heading( $s['title'], $level, $ink, self::MAIN_SIZE, $align ),
				$this->paragraphs( $s['text'], $align, '1.2rem' ),
				$this->actions( $s['buttons'], $surface, 'center' === $align ),
			]
		);
	}

	/**
	 * A picture behind the opening words, white on a dimmed picture.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Heading level.
	 * @return string
	 */
	private function cover( array $s, int $level ): string {
		$behind = self::on_picture();
		$inner  = Blocks::group(
			$this->wrapping( $s, $this->opening( $s, $level, $behind['text'], $behind, 'center' ) ),
			[
				'surface' => array_diff_key( $behind, [ 'bg' => true ] ),
				'gap'     => '1.5rem',
			]
		);

		return Blocks::cover( $this->picture( $s['picture'] ), $s['picture']['alt'], \esc_url_raw( $s['picture']['url'] ), $inner, self::name_of( $s['type'] ) );
	}

	/**
	 * The colours of words and buttons on a dimmed picture.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>
	 */
	protected static function on_picture(): array {
		$white = [ 'hex' => '#ffffff' ];
		$dark  = [ 'hex' => '#111111' ];

		return [
			'bg'     => $dark,
			'text'   => $white,
			'link'   => $white,
			'button' => [
				'bg'   => $white,
				'text' => $dark,
			],
		];
	}

	/**
	 * Words with a picture beside them.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $s     Checked section with a picture.
	 * @param string               $words Inner blocks of the text column.
	 * @param string               $ratio Picture shape.
	 * @return string
	 */
	private function beside( array $s, string $words, string $ratio ): string {
		$picture = Blocks::image( $this->picture( $s['picture'] ), $ratio, $this->radius( Blocks::CARD_RADIUS ) );

		return Blocks::columns( 'picture_left' === $s['layout'] ? [ $picture, $words ] : [ $words, $picture ], true, '3rem' );
	}

	/**
	 * A picture and words in columns of set widths, the picture on the side the section asks for.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s       Checked section.
	 * @param string               $picture The picture block.
	 * @param string               $words   Inner blocks of the text column.
	 * @param string               $valign  Vertical alignment.
	 * @param string               $gap     Gap between the columns.
	 * @param int                  $share   Width of the picture column, in percent.
	 * @param array<string, mixed> $options Other settings of the words' column, see Blocks::columns().
	 * @return string
	 */
	public static function picture_beside( array $s, string $picture, string $words, string $valign, string $gap, int $share, array $options = [] ): string {
		$cells = [ $picture, $words ];
		$each  = [ [ 'width' => $share . '%' ], [ 'width' => ( 100 - $share ) . '%' ] + $options ];
		if ( 'picture_left' !== $s['layout'] ) {
			$cells = array_reverse( $cells );
			$each  = array_reverse( $each );
		}

		return Blocks::columns( $cells, $valign, $gap, $each );
	}

	/**
	 * The centred heading and line that introduce a set of items.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed>       $s     Checked section.
	 * @param int                        $level Heading level.
	 * @param array<string, string>|null $ink   Heading colour.
	 * @return string
	 */
	private function intro( array $s, int $level, ?array $ink ): string {
		$heading = $this->heading( $s['title'], $level, $ink, self::SECTION_SIZE, 'center' );
		$words   = $this->paragraphs( $s['text'], 'center' );

		return Blocks::join( [ $heading, '' === $words ? '' : Blocks::group( $words, [ 'content_size' => $this->width( self::INTRO ) ] ) ] );
	}

	/**
	 * Cards in rows.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed>       $s     Checked section.
	 * @param int                        $level Level of the section heading.
	 * @param array<string, string>|null $ink   The section's text colour.
	 * @return string[] One block for each row.
	 */
	private function cards( array $s, int $level, ?array $ink ): array {
		$card  = $this->card_surface( $s['tone'] );
		$below = self::item_level( $s, $level );

		$cells = [];
		foreach ( $s['items'] as $item ) {
			$pictured = null !== $item['picture'];
			$words    = Blocks::join(
				[
					$this->heading( $item['title'], $below, $pictured ? $ink : $card['text'], self::ITEM_SIZE ),
					'' === $item['text'] ? '' : Blocks::paragraph( $item['text'] ),
				]
			);
			$cells[]  = $pictured
				? Blocks::join( [ Blocks::image( $this->picture( $item['picture'] ), '4/3', $this->radius( Blocks::CARD_RADIUS ) ), $words ] )
				: Blocks::group(
					$words,
					[
						'surface' => $card,
						'radius'  => $this->radius( Blocks::CARD_RADIUS ),
						'padding' => [ '1.75rem', '1.75rem', '1.75rem', '1.75rem' ],
						'gap'     => '0.75rem',
					]
				);
		}

		return self::rows( $cells, $s['columns'], self::CARD_GAP );
	}

	/**
	 * The colours of a card: a soft one on a plain section, the page's own on a toned one.
	 *
	 * @since 2.7.0
	 * @param string $tone The section's tone.
	 * @return array<string, array>
	 */
	private function card_surface( string $tone ): array {
		return $this->on_section( $tone, $this->surfaces()[ 'plain' === $tone ? 'soft' : 'plain' ] );
	}

	/**
	 * A card's colours, fitted to the section it sits on.
	 *
	 * On a section written in plain values the card is too. A theme without the card's colour
	 * names would otherwise drop them and leave its own dark headings on the section's colour.
	 *
	 * @since 2.7.0
	 * @param string               $tone The section's tone.
	 * @param array<string, mixed> $card The card's surface.
	 * @return array<string, mixed>
	 */
	protected function on_section( string $tone, array $card ): array {
		if ( 'plain' === $tone || isset( $this->surfaces()[ $tone ]['bg']['slug'] ) ) {
			return $card;
		}
		$plain = static fn( array $colour ): array => [ 'hex' => $colour['hex'] ];

		return [
			'bg'     => $plain( $card['bg'] ),
			'text'   => $plain( $card['text'] ),
			'link'   => $plain( $card['link'] ),
			'button' => array_map( $plain, $card['button'] ),
		];
	}

	/**
	 * Numbered steps side by side.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed>       $s     Checked section.
	 * @param int                        $level Level of the section heading.
	 * @param array<string, string>|null $ink   The section's text colour.
	 * @return string
	 */
	private function steps( array $s, int $level, ?array $ink ): string {
		$below = self::item_level( $s, $level );
		$cells = [];
		foreach ( $s['items'] as $index => $item ) {
			$cells[] = Blocks::join(
				[
					Blocks::paragraph( '<strong>' . \number_format_i18n( $index + 1 ) . '</strong>', [ 'size' => '2rem' ] ),
					$this->heading( $item['title'], $below, $ink, self::ITEM_SIZE ),
					Blocks::paragraph( $item['text'] ),
				]
			);
		}

		return Blocks::columns( $cells );
	}

	/**
	 * Large figures side by side.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $s Checked section.
	 * @return string
	 */
	private function stats( array $s ): string {
		$cells = array_map(
			static fn( array $item ): string => Blocks::join(
				[
					Blocks::paragraph(
						'<strong>' . self::text( $item['title'] ) . '</strong>',
						[
							'align' => 'center',
							'size'  => 'clamp(2rem, 4vw, 3rem)',
						]
					),
					Blocks::paragraph( self::text( $item['text'] ), [ 'align' => 'center' ] ),
				]
			),
			$s['items']
		);

		return Blocks::columns( $cells );
	}

	/**
	 * Plans side by side. A featured one is set in the strong tone.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @return string[] One block for each row.
	 */
	private function pricing( array $s, int $level ): array {
		$below = self::item_level( $s, $level );
		$cells = [];
		foreach ( $s['items'] as $item ) {
			$card    = $this->on_section( $s['tone'], $this->surfaces()[ $item['featured'] ? 'strong' : 'plain' ] );
			$cells[] = Blocks::group(
				Blocks::join(
					[
						$this->heading( $item['title'], $below, $card['text'], self::ITEM_SIZE ),
						Blocks::paragraph( '<strong>' . self::text( $item['detail'] ) . '</strong>', [ 'size' => '2.2rem' ] ),
						'' === $item['text'] ? '' : Blocks::paragraph( $item['text'] ),
						Blocks::list_of( $item['points'] ),
						$this->actions( $item['buttons'], $card ),
					]
				),
				[
					'surface' => $card,
					'border'  => '#8888884d',
					'radius'  => $this->radius( Blocks::CARD_RADIUS ),
					'padding' => [ '2rem', '2rem', '2rem', '2rem' ],
					'gap'     => '1rem',
				]
			);
		}

		return self::rows( $cells, count( $cells ) );
	}

	/**
	 * Quotations, up to three in a row.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $s Checked section.
	 * @return string[]
	 */
	private function quotes( array $s ): array {
		$card  = $this->card_surface( $s['tone'] );
		$cells = array_map(
			fn( array $item ): string => Blocks::quote( $item['text'], self::text( $item['citation'] ), $card, $this->radius( '' ) ),
			$s['items']
		);
		if ( 1 === count( $cells ) ) {
			return $cells;
		}
		$count = count( $cells );

		return self::rows( $cells, $count <= 3 ? $count : ( 4 === $count ? 2 : 3 ), self::CARD_GAP );
	}

	/**
	 * Cells in rows of equal columns, the last row padded so widths match.
	 *
	 * @since 2.7.0
	 * @param string[] $cells  Inner blocks of each column.
	 * @param int      $across Columns in a row.
	 * @param string   $gap    Space between columns.
	 * @return string[]
	 */
	public static function rows( array $cells, int $across, string $gap = '2rem' ): array {
		return array_map(
			static fn( array $row ): string => Blocks::columns( array_pad( $row, $across, '' ), false, $gap ),
			array_chunk( $cells, max( 1, $across ) )
		);
	}

	/**
	 * Heading level of the items: one below the section's, or 2 when it has none.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @return int
	 */
	public static function item_level( array $s, int $level ): int {
		return '' === $s['title'] ? 2 : $level + 1;
	}

	/**
	 * A heading, or nothing when there is no title.
	 *
	 * @since 2.7.0
	 * @param string                     $title  Plain text.
	 * @param int                        $level  Level.
	 * @param array<string, string>|null $colour Colour, or null for the theme's.
	 * @param string                     $size   Font size.
	 * @param string                     $align  'center', or '' for none.
	 * @param string                     $line   Line height.
	 * @return string
	 */
	public function heading( string $title, int $level, ?array $colour, string $size, string $align = '', string $line = '1.15' ): string {
		// On a page made by hand, only the main heading of an opening keeps a size of its own.
		$theme_size = $this->as_page && self::MAIN_SIZE !== $size;

		return '' === $title ? '' : Blocks::heading(
			self::text( $title ),
			$level,
			[
				'align'  => $align,
				'colour' => $colour,
				'line'   => $line,
				'size'   => $theme_size ? null : self::scaled( $size, 'large' === $this->design['headings'] ? 1.2 : 1.0 ),
			]
		);
	}

	/**
	 * Converted body text as paragraphs.
	 *
	 * @since 2.7.0
	 * @param string[] $paragraphs Converted text.
	 * @param string   $align      'center', or '' for none.
	 * @param string   $size       Font size, or '' for the theme's.
	 * @return string
	 */
	public function paragraphs( array $paragraphs, string $align = '', string $size = '' ): string {
		$options = [ 'align' => $align ];
		// On a page made by hand the words are the size of the rest of the page.
		if ( '' !== $size && ! $this->as_page ) {
			$options['size'] = $size;
		}

		return Blocks::join( array_map( static fn( string $html ): string => Blocks::paragraph( $html, $options ), $paragraphs ) );
	}

	/**
	 * Buttons with label and link escaped.
	 *
	 * @since 2.7.0
	 * @param array<int, array{label: string, link: string}> $buttons Checked buttons.
	 * @return array<int, array{label: string, link: string}>
	 */
	protected function escaped( array $buttons ): array {
		return array_map(
			static fn( array $button ): array => [
				'label' => self::text( $button['label'] ),
				'link'  => self::attribute( $button['link'] ),
			],
			$buttons
		);
	}

	/**
	 * A picture with address and alt text escaped.
	 *
	 * @since 2.7.0
	 * @param array{id: int, url: string, alt: string} $picture Checked picture.
	 * @return array{id: int, url: string, alt: string}
	 */
	public function picture( array $picture ): array {
		return [
			'id'  => $picture['id'],
			'url' => self::attribute( \esc_url_raw( $picture['url'] ) ),
			'alt' => self::attribute( $picture['alt'] ),
		];
	}

	/**
	 * The questions of a section, each opening to its answer.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s Checked section.
	 * @return string
	 */
	protected static function answers( array $s ): string {
		return Blocks::join(
			array_map(
				static fn( array $item ): string => Blocks::details( self::text( $item['title'] ), $item['text'] ),
				$s['items']
			)
		);
	}

	/**
	 * The rows of a facts table.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s Checked section.
	 * @return array<int, array{label: string, value: string}>
	 */
	protected static function fact_rows( array $s ): array {
		return array_map(
			static fn( array $item ): array => [
				'label' => self::text( $item['title'] ),
				'value' => $item['text'],
			],
			$s['items']
		);
	}

	/**
	 * A row of buttons in the colours of what they sit on.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array{label: string, link: string}> $buttons Checked buttons.
	 * @param array<string, mixed>                           $surface Colours behind them.
	 * @param bool                                           $centred Whether the row is centred.
	 * @return string
	 */
	public function actions( array $buttons, array $surface, bool $centred = false ): string {
		return Blocks::buttons(
			$this->escaped( $buttons ),
			[
				'fill'    => $surface['button'],
				'outline' => [
					'bg'   => $surface['bg'],
					'text' => $surface['text'],
				],
			],
			$centred,
			[
				'square' => '0px',
				'soft'   => '8px',
				'round'  => '999px',
			][ $this->design['corners'] ] ?? ''
		);
	}

	/**
	 * Escape text between tags the way the block editor writes it, so the block stays unchanged.
	 *
	 * @since 2.7.0
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function text( string $text ): string {
		return htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Escape an attribute value in double quotes, the way the block editor writes it.
	 *
	 * @since 2.7.0
	 * @param string $value Plain text.
	 * @return string
	 */
	private static function attribute( string $value ): string {
		return htmlspecialchars( $value, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
