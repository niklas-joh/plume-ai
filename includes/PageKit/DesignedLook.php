<?php
/**
 * Draws a page in a design the AI made for it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

use Plume\PageMake\DesignCss;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The same sections as core blocks, each with the design in its own settings where the editor has
 * a control for it, and in CSS kept on the section's block where it has none. Both are WordPress's
 * own, so the page keeps its design without Plume.
 *
 * @since NEXT_VERSION
 */
final class DesignedLook extends SectionKit {

	/**
	 * Layouts from an add-on set their own sizes and colours, which would beat the design.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	protected const LAYOUTS = [];

	/**
	 * The tones of a section and what their colours are called in the styling.
	 *
	 * @since NEXT_VERSION
	 * @var array<string, string>
	 */
	public const PALETTE = [
		'plain'  => 'page',
		'soft'   => 'soft',
		'strong' => 'deep',
		'accent' => 'brand',
	];

	/**
	 * What a section is known by in a design, so that its styling stays with it when a section above
	 * it can no longer be drawn. Pictures are left out, since one may have gone since.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s A checked section.
	 * @return string
	 */
	public static function section_key( array $s ): string {
		$s['items'] = array_map( static fn( array $item ): array => array_diff_key( $item, [ 'picture' => true ] ), $s['items'] );

		return md5( (string) \wp_json_encode( array_diff_key( $s, array_flip( [ 'picture', 'layout', 'variant' ] ) ) ) );
	}

	/**
	 * Set up the kit.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>  $made   The AI's design, as PageDesigner keeps it: `every` and each of
	 *                                      `sections` (by section_key()) hold checked
	 *                                      CSS by screen size, and `palette` the
	 *                                      colours by tone, or nothing to keep the theme's.
	 * @param array<string, string> $design A design's adjustments, as DesignSettings::clean() leaves them.
	 */
	public function __construct( private array $made, array $design = [] ) {
		parent::__construct( false, $design );

		if ( ! empty( $made['palette'] ) ) {
			$this->surfaces = array_map(
				static fn( array $pair ): array => [
					'bg'   => [ 'hex' => $pair['bg'] ],
					'text' => [ 'hex' => $pair['text'] ],
				],
				$made['palette']
			);
		}
	}

	/**
	 * Markup for one checked section.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $s      A checked section.
	 * @param int                  $level  Level of the section's own heading.
	 * @param string|null          $before Tone of the section above.
	 * @param string|null          $after  Tone of the section below.
	 * @return string
	 */
	protected function build( array $s, int $level, ?string $before, ?string $after ): string {
		$heading = '' === $s['title'] ? '' : Blocks::heading( self::text( $s['title'] ), $level, [ 'class' => 'pl-title' ] );
		$words   = Blocks::join(
			[
				self::line( self::text( $s['detail'] ), 'pl-detail' ),
				$heading,
				self::lines( $s['text'], 'pl-text' ),
			]
		);
		$actions = $this->plain_buttons( $s['buttons'] );

		// A picture sits beside the words where there is room for both.
		$beside = in_array( $s['type'], [ 'hero', 'media' ], true ) && null !== $s['picture'] ? 'center' : null;

		switch ( $s['type'] ) {
			case 'hero':
			case 'media':
				$inner = Blocks::join(
					[
						self::wrapped( Blocks::join( [ $words, Blocks::list_of( $s['points'] ), $actions ] ), 'pl-words' ),
						$this->framed( $s['picture'] ),
					]
				);
				break;
			case 'questions':
				$inner = Blocks::join( [ $words, self::wrapped( self::answers( $s ), 'pl-list' ) ] );
				break;
			case 'facts':
				// Rows of words rather than a table, whose borders WordPress sets too firmly for the
				// design to change.
				$rows  = array_map(
					static fn( array $row ): string => self::wrapped(
						Blocks::join( [ self::line( $row['label'], 'pl-label' ), self::line( $row['value'], 'pl-value' ) ] ),
						'pl-row'
					),
					self::fact_rows( $s )
				);
				$inner = Blocks::join( [ $words, self::wrapped( Blocks::join( $rows ), 'pl-rows' ) ] );
				break;
			case 'form':
				$inner = Blocks::join( [ $words, Blocks::shortcode( ContactForms::shortcode( $s['form']['plugin'], $s['form']['id'] ) ) ] );
				break;
			default:
				$inner = Blocks::join( [ $words, $this->items( $s, $level ), $actions ] );
		}

		$css_beside = '';
		if ( null !== $beside ) {
			// A basis of nothing, so that a design which stacks them adds no height.
			$css_beside = '& .pl-inner{flex-direction:row;}& .pl-words{flex:1 1 0;min-width:min(22rem,100%);}& .pl-picture{flex:1 1 0;min-width:min(22rem,100%);}'
				. ( 'picture_left' === $s['layout'] ? '& .pl-picture{order:-1;}' : '' );
		}

		$shared  = (array) ( $this->made['every'] ?? [] );
		$screens = (array) ( $this->made['sections'][ self::section_key( $s ) ] ?? [] );
		$all     = DesignCss::join( $this->base( $s['tone'], $s['columns'] ), $css_beside, $shared['all'] ?? '', $screens['all'] ?? '' );
		$css     = [
			'all'    => DesignCss::join( BlockSettings::over( $all, false ), self::guard() ),
			'tablet' => BlockSettings::over( DesignCss::join( $shared['tablet'] ?? '', $screens['tablet'] ?? '' ), true ),
			'mobile' => BlockSettings::over( DesignCss::join( $shared['mobile'] ?? '', $screens['mobile'] ?? '' ), true ),
		];

		$section = Blocks::group(
			self::wrapped( $inner, 'pl-inner', $beside ),
			[
				'full'     => true,
				'class'    => 'pl-section pl-' . str_replace( '_', '-', $s['type'] ) . ' pl-tone-' . $s['tone'],
				'metadata' => self::name_of( $s['type'] ),
				'css'      => $css,
			]
		);

		// Into the blocks' own settings too, where the editor shows them and a theme cannot beat them.
		return BlockSettings::apply( $section, $all );
	}

	/**
	 * The items of a section side by side, or nothing where it has none.
	 *
	 * @param array<string, mixed> $s     Checked section.
	 * @param int                  $level Level of the section heading.
	 * @return string
	 */
	private function items( array $s, int $level ): string {
		$below = self::item_level( $s, $level );
		$title = static fn( string $words ): string => '' === $words ? '' : Blocks::heading( self::text( $words ), $below, [ 'class' => 'pl-item-title' ] );
		$cells = [];

		foreach ( $s['items'] as $index => $item ) {
			$class   = 'pl-item';
			$content = match ( $s['type'] ) {
				'steps'   => [
					self::line( \number_format_i18n( $index + 1 ), 'pl-number' ),
					$title( $item['title'] ),
					self::line( $item['text'], 'pl-item-text' ),
				],
				'stats'   => [
					self::line( self::text( $item['title'] ), 'pl-number' ),
					self::line( self::text( $item['text'] ), 'pl-item-text' ),
				],
				'quotes'  => [ Blocks::quote( $item['text'], self::text( $item['citation'] ), [], '', '', '', true ) ],
				'pricing' => [
					$title( $item['title'] ),
					self::line( self::text( $item['detail'] ), 'pl-price' ),
					self::line( $item['text'], 'pl-item-text' ),
					Blocks::list_of( $item['points'] ),
					$this->plain_buttons( $item['buttons'] ),
				],
				default   => [
					$this->framed( $item['picture'] ),
					$title( $item['title'] ),
					self::line( $item['text'], 'pl-item-text' ),
				],
			};
			if ( 'pricing' === $s['type'] && $item['featured'] ) {
				$class .= ' pl-featured';
			}
			$cells[] = self::wrapped( Blocks::join( $content ), $class );
		}

		// A row of WordPress's own, so that the editor's block spacing sets the gap between items. In
		// any other group it would push all but the first of a row down.
		return $cells ? self::wrapped( Blocks::join( $cells ), 'pl-items', 'stretch' ) : '';
	}

	/**
	 * Blocks in a group that the styling can name.
	 *
	 * @param string      $inner Blocks.
	 * @param string      $names Class names.
	 * @param string|null $row   Vertical alignment, to make the group a row that wraps.
	 * @return string
	 */
	private static function wrapped( string $inner, string $names, ?string $row = null ): string {
		return Blocks::group(
			$inner,
			[
				'class' => $names,
				'row'   => $row,
			]
		);
	}

	/**
	 * A paragraph the styling can name, or nothing without words.
	 *
	 * @param string $html Escaped or converted text.
	 * @param string $name Class name.
	 * @return string
	 */
	private static function line( string $html, string $name ): string {
		return '' === $html ? '' : Blocks::paragraph( $html, [ 'class' => $name ] );
	}

	/**
	 * Paragraphs of body text.
	 *
	 * @param string[] $paragraphs Converted text.
	 * @param string   $name       Class name.
	 * @return string
	 */
	private static function lines( array $paragraphs, string $name ): string {
		return Blocks::join( array_map( static fn( string $html ): string => self::line( $html, $name ), $paragraphs ) );
	}

	/**
	 * A picture in a frame whose shape the styling decides.
	 *
	 * @param array{id: int, url: string, alt: string}|null $picture Checked picture.
	 * @return string
	 */
	private function framed( ?array $picture ): string {
		return null === $picture ? '' : self::wrapped( Blocks::image( $this->picture( $picture ), '', '' ), 'pl-picture' );
	}

	/**
	 * Buttons in no colours of their own: the design's are written into them with the rest of it.
	 *
	 * @param array<int, array{label: string, link: string}> $buttons Checked buttons.
	 * @return string
	 */
	private function plain_buttons( array $buttons ): string {
		return Blocks::buttons(
			$this->escaped( $buttons ),
			[
				'fill'    => [],
				'outline' => [],
			]
		);
	}

	/**
	 * What every section starts from: the page's colours by name, this tone's on the section, and
	 * a plain layout the design then changes.
	 *
	 * @param string $tone    The section's tone.
	 * @param int    $columns Items side by side on a wide screen.
	 * @return string
	 */
	private function base( string $tone, int $columns ): string {
		$surfaces = $this->surfaces();
		$named    = static fn( array $colour ): string => isset( $colour['slug'] )
			? 'var(--wp--preset--color--' . \_wp_to_kebab_case( $colour['slug'] ) . ')'
			: $colour['hex'];

		$colours = '';
		foreach ( self::PALETTE as $of => $name ) {
			$colours .= "--pl-{$name}:" . $named( $surfaces[ $of ]['bg'] ) . ';';
			$colours .= "--pl-{$name}-ink:" . $named( $surfaces[ $of ]['text'] ) . ';';
		}
		$name   = self::PALETTE[ $tone ];
		$button = 'accent' === $tone ? [ 'ink', 'bg' ] : [ 'brand', 'brand-ink' ];
		// New fonts are the section's own, never the whole site's.
		$font    = fn( string $role ): string => isset( $this->made['fonts'][ $role ] ) ? "font-family:var(--wp--preset--font-family--{$this->made['fonts'][ $role ]});" : '';
		$heading = $font( 'heading' );

		// Themes without theme.json put a wrapper inside every group, which would undo the layouts.
		return $colours . "--pl-bg:var(--pl-{$name});--pl-ink:var(--pl-{$name}-ink);"
			. 'margin-block:0;padding:' . $this->space( self::SPACE[0] ) . ' ' . self::SIDE . ';background-color:var(--pl-bg);color:var(--pl-ink);' . $font( 'body' )
			. '& *{box-sizing:border-box;}& .wp-block-group__inner-container{display:contents;}'
			. "& h1{margin:0;color:inherit;overflow-wrap:anywhere;{$heading}}& h2{margin:0;color:inherit;overflow-wrap:anywhere;{$heading}}& h3{margin:0;color:inherit;overflow-wrap:anywhere;{$heading}}"
			. '& p{margin:0;}& ul{margin:0;}& figure{margin:0;}& blockquote{margin:0;}& a{color:inherit;}'
			. '& .wp-block-group>*{margin-block:0;}'
			. '& .pl-inner{max-width:1140px;margin-inline:auto;display:flex;flex-direction:column;flex-wrap:wrap;gap:2rem;}'
			. '& .pl-words{display:flex;flex-direction:column;gap:1.25rem;min-width:0;}'
			. '& .pl-items{gap:1.5rem;}'
			. '& .pl-item{display:flex;flex-direction:column;gap:.75rem;flex:1 1 0;min-width:min(100%,max(16rem,calc(100% / ' . $columns . ' - 4rem)));}'
			. '& .pl-row{display:flex;flex-wrap:wrap;justify-content:space-between;gap:.5rem 2rem;padding:.75rem 0;border-bottom:1px solid currentColor;}'
			. '& img{display:block;max-width:100%;height:auto;}& .pl-picture img{width:100%;object-fit:cover;}'
			. "& .wp-block-button__link{background-color:var(--pl-button,var(--pl-{$button[0]}));color:var(--pl-button-ink,var(--pl-{$button[1]}));}"
			. '& .is-style-outline .wp-block-button__link{background-color:transparent;color:inherit;border:2px solid currentColor;}';
	}

	/**
	 * Rules that come last: nothing in a section reaches outside it, whatever the design says.
	 *
	 * @return string
	 */
	private static function guard(): string {
		// Marked important, which nothing the design says of the section itself can be. Colours, sizes
		// and spacing are left alone, so that what the person changes in the editor shows.
		return '&.wp-block-group{position:relative!important;overflow:clip!important;isolation:isolate!important;z-index:0!important;transform:none!important;inset:auto!important;clip-path:inset(0)!important;contain:layout!important;}';
	}
}
