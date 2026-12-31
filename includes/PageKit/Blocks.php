<?php
/**
 * Writes the markup of the core blocks the section kit uses.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One method per core block, each returning what the block editor would save.
 *
 * The markup has to match the block's own save output, or the editor reports the block as
 * broken. Text passed in is already escaped or converted; see SectionList and SectionKit.
 *
 * A colour is `[ 'hex' => '#rrggbb', 'slug' => 'name' ]`, where the slug is only there when the
 * colour may be written by its theme name. A surface is a set of them: `bg`, `text` and `link`.
 *
 * @since 2.7.0
 */
final class Blocks {

	/**
	 * Border radius applied to images and cards.
	 *
	 * @since 2.7.0
	 */
	public const CARD_RADIUS = '8px';

	/**
	 * Spacer height that keeps a tile picture in view on a phone.
	 *
	 * @since NEXT_VERSION
	 */
	private const TILE_SPACER = '15rem';

	/**
	 * Overlay colour of picture tiles, which TILE_GRADIENT writes out too.
	 *
	 * @since NEXT_VERSION
	 */
	private const TILE_OVERLAY = '#111111';

	/**
	 * Gradient that shades the words area of a picture tile.
	 *
	 * @since NEXT_VERSION
	 */
	private const TILE_GRADIENT = 'linear-gradient(180deg,#11111100 0rem,#111111a6 4rem,#111111e6 100%)';

	/**
	 * Minimum height percentage for a picture tile cover block.
	 *
	 * @since NEXT_VERSION
	 */
	private const TILE_MIN_HEIGHT = 100;

	/**
	 * A block with its comment delimiters.
	 *
	 * @since 2.7.0
	 * @param string               $name  Core block name without the namespace.
	 * @param array<string, mixed> $attrs Block settings.
	 * @param string               $html  Saved markup, inner blocks included.
	 * @return string
	 */
	private static function wrap( string $name, array $attrs, string $html ): string {
		$json = $attrs ? ' ' . \serialize_block_attributes( $attrs ) : '';

		return "<!-- wp:{$name}{$json} -->\n{$html}\n<!-- /wp:{$name} -->";
	}

	/**
	 * Blocks one after another.
	 *
	 * @since 2.7.0
	 * @param string[] $blocks Block markup; empty strings are left out.
	 * @return string
	 */
	public static function join( array $blocks ): string {
		return implode( "\n\n", array_filter( $blocks, static fn( string $block ): bool => '' !== $block ) );
	}

	/**
	 * A group.
	 *
	 * @since 2.7.0
	 * @param string               $inner   Inner blocks.
	 * @param array<string, mixed> $options Optional `full` (bool), `surface`, `border` (hex), `radius`, `padding`
	 *                                      (top, right, bottom, left, null to write none), `flush` (no outer
	 *                                      margin), `gap`, `row` (a row that wraps, with its vertical alignment), `content_size` (empty for the theme's own width),
	 *                                      `metadata` (`name` and `patternName`), `class`, `css` (the block's own
	 *                                      CSS by screen size: `all`, and `tablet` and `mobile`, already checked).
	 * @return string
	 */
	public static function group( string $inner, array $options = [] ): string {
		$attrs   = [];
		$classes = [ 'wp-block-group' ];
		$styles  = [];

		if ( ! empty( $options['full'] ) ) {
			$attrs['align'] = 'full';
			$classes[]      = 'alignfull';
		}
		if ( isset( $options['class'] ) ) {
			$attrs['className'] = $options['class'];
			$classes[]          = $options['class'];
		}
		if ( isset( $options['border'] ) ) {
			$attrs['style']['border']['color'] = $options['border'];
			$attrs['style']['border']['width'] = '1px';
			$classes[]                         = 'has-border-color';
			$styles['border-color']            = $options['border'];
			$styles['border-width']            = '1px';
		}
		if ( ! empty( $options['radius'] ) ) {
			$attrs['style']['border']['radius'] = $options['radius'];
			$styles['border-radius']            = $options['radius'];
		}

		self::colours( $attrs, $classes, $styles, $options['surface'] ?? [] );

		if ( ! empty( $options['flush'] ) ) {
			$attrs['style']['spacing']['margin'] = [
				'top'    => '0',
				'bottom' => '0',
			];
			$styles['margin-top']                = '0';
			$styles['margin-bottom']             = '0';
		}
		if ( isset( $options['padding'] ) ) {
			$sides = array_filter(
				array_combine( [ 'top', 'right', 'bottom', 'left' ], $options['padding'] ),
				static fn( ?string $space ): bool => null !== $space
			);

			$attrs['style']['spacing']['padding'] = $sides;
			foreach ( $sides as $side => $space ) {
				$styles[ 'padding-' . $side ] = $space;
			}
		}
		if ( isset( $options['gap'] ) ) {
			$attrs['style']['spacing']['blockGap'] = $options['gap'];
		}
		if ( isset( $options['metadata'] ) ) {
			$attrs['metadata'] = $options['metadata'];
		}
		if ( ! empty( $options['css']['all'] ) ) {
			$attrs['style']['css'] = $options['css']['all'];
			foreach ( [ 'tablet', 'mobile' ] as $screen ) {
				if ( ! empty( $options['css'][ $screen ] ) ) {
					$attrs['style'][ '@' . $screen ]['css'] = $options['css'][ $screen ];
				}
			}
			// Without this class the editor reports the block as changed.
			$classes[] = 'has-custom-css';
		}
		$attrs['layout'] = [ 'type' => isset( $options['content_size'] ) ? 'constrained' : 'default' ];
		if ( isset( $options['row'] ) ) {
			$attrs['layout'] = [
				'type'              => 'flex',
				'flexWrap'          => 'wrap',
				'verticalAlignment' => $options['row'],
			];
		}
		// An empty width leaves a constrained group to the theme's.
		if ( '' !== ( $options['content_size'] ?? '' ) ) {
			$attrs['layout']['contentSize'] = $options['content_size'];
		}

		return self::wrap( 'group', $attrs, '<div' . self::class_and_style( $classes, $styles ) . ">{$inner}</div>" );
	}

	/**
	 * A heading.
	 *
	 * @since 2.7.0
	 * @param string               $html    Escaped text.
	 * @param int                  $level   Heading level, 1 to 3.
	 * @param array<string, mixed> $options Optional `align` ('center'), `size`, `line` (line height, used with a size),
	 *                                      `colour`, `class`.
	 * @return string
	 */
	public static function heading( string $html, int $level, array $options = [] ): string {
		$attrs   = [];
		$classes = [ 'wp-block-heading' ];
		$styles  = [];

		if ( isset( $options['class'] ) ) {
			$attrs['className'] = $options['class'];
			$classes[]          = $options['class'];
		}

		if ( 2 !== $level ) {
			$attrs['level'] = $level;
		}
		self::align( 'core/heading', 'textAlign', (string) ( $options['align'] ?? '' ), $attrs, $classes );
		self::colours( $attrs, $classes, $styles, [ 'text' => $options['colour'] ?? null ] );
		if ( isset( $options['size'] ) ) {
			$line                                       = $options['line'] ?? '1.15';
			$attrs['style']['typography']['fontSize']   = $options['size'];
			$attrs['style']['typography']['lineHeight'] = $line;
			$styles['font-size']                        = $options['size'];
			$styles['line-height']                      = $line;
		}

		return self::wrap( 'heading', $attrs, "<h{$level}" . self::class_and_style( $classes, $styles ) . ">{$html}</h{$level}>" );
	}

	/**
	 * A paragraph.
	 *
	 * @since 2.7.0
	 * @param string               $html    Escaped or converted text.
	 * @param array<string, mixed> $options Optional `align` ('center'), `size`, `line` (line height, used with a
	 *                                      size), `flush` (no margin below, which some themes make large under
	 *                                      large text), `class`.
	 * @return string
	 */
	public static function paragraph( string $html, array $options = [] ): string {
		$attrs   = [];
		$classes = [];
		$styles  = [];

		if ( isset( $options['class'] ) ) {
			$attrs['className'] = $options['class'];
			$classes[]          = $options['class'];
		}

		self::align( 'core/paragraph', 'align', (string) ( $options['align'] ?? '' ), $attrs, $classes );
		// The editor writes the margin before the size.
		if ( ! empty( $options['flush'] ) ) {
			$attrs['style']['spacing']['margin']['bottom'] = '0';
			$styles['margin-bottom']                       = '0';
		}
		if ( isset( $options['size'] ) ) {
			$attrs['style']['typography']['fontSize'] = $options['size'];
			$styles['font-size']                      = $options['size'];
			if ( isset( $options['line'] ) ) {
				$attrs['style']['typography']['lineHeight'] = $options['line'];
				$styles['line-height']                      = $options['line'];
			}
		}

		return self::wrap( 'paragraph', $attrs, '<p' . self::class_and_style( $classes, $styles ) . ">{$html}</p>" );
	}

	/**
	 * A row of buttons. The first is filled, any other is outlined.
	 *
	 * @since 2.7.0
	 * @param array<int, array{label: string, link: string}>                                         $buttons Escaped label and link.
	 * @param array{fill: array{bg?: array, text?: array}, outline: array{bg?: array, text?: array}} $colours Colours of
	 *        each kind, or nothing to leave them to the theme. The outlined one states its background too, because
	 *        some themes would otherwise fill it with theirs.
	 * @param bool                                                                                   $centred Whether the row is centred.
	 * @param string                                                                                 $radius  Corner radius, or '' for
	 *                                                                                                        the theme's.
	 * @return string Empty when there are no buttons.
	 */
	public static function buttons( array $buttons, array $colours, bool $centred = false, string $radius = '' ): string {
		if ( ! $buttons ) {
			return '';
		}

		$items = [];
		foreach ( $buttons as $index => $button ) {
			$attrs   = [];
			$classes = [ 'wp-block-button__link' ];
			$styles  = [];
			$outer   = 'wp-block-button';

			if ( 0 === $index ) {
				self::colours( $attrs, $classes, $styles, $colours['fill'] );
			} else {
				$attrs['className'] = 'is-style-outline';
				$outer             .= ' is-style-outline';
				self::colours( $attrs, $classes, $styles, $colours['outline'] );
				// Stated, because some themes draw the outline in their accent colour, which may not show here.
				$edge = $colours['outline']['text'] ?? [];
				if ( isset( $edge['hex'] ) ) {
					$attrs['style']['border']['color'] = $edge['hex'];
					$classes[]                         = 'has-border-color';
					$styles                            = [ 'border-color' => $edge['hex'] ] + $styles;
				}
			}
			// The editor writes this with the other inline styles, without a class of its own.
			if ( '' !== $radius ) {
				$attrs['style']['border']['radius'] = $radius;
				$styles['border-radius']            = $radius;
			}
			$classes[] = 'wp-element-button';

			$items[] = self::wrap(
				'button',
				$attrs,
				"<div class=\"{$outer}\"><a" . self::class_and_style( $classes, [] ) . " href=\"{$button['link']}\""
				. ( $styles ? ' style="' . self::css( $styles ) . '"' : '' ) . ">{$button['label']}</a></div>"
			);
		}

		$attrs = [
			'layout' => [
				'type'           => 'flex',
				'justifyContent' => $centred ? 'center' : 'left',
			],
		];

		return self::wrap( 'buttons', $attrs, '<div class="wp-block-buttons">' . self::join( $items ) . '</div>' );
	}

	/**
	 * A picture from the media library.
	 *
	 * @since 2.7.0
	 * @param array{id: int, url: string, alt: string} $picture Escaped address and alt text.
	 * @param string                                   $ratio   Aspect ratio such as '4/3', or '' to leave the shape to CSS.
	 * @param string                                   $radius  Corner radius, or '' for square corners.
	 * @param bool                                     $fill    Stretch to the full width, also a picture smaller than that.
	 * @param array<string, string>                    $margin  Room around it, side ('top' or 'bottom') => space.
	 * @return string
	 */
	public static function image( array $picture, string $ratio, string $radius = self::CARD_RADIUS, bool $fill = false, array $margin = [] ): string {
		$attrs   = [ 'id' => $picture['id'] ] + ( '' === $ratio ? [] : [
			'aspectRatio' => $ratio,
			'scale'       => 'cover',
		] ) + [ 'sizeSlug' => 'large' ];
		$classes = 'wp-block-image size-large';
		$styles  = [];
		if ( $fill ) {
			// Naming the height too makes every WordPress version write the same markup.
			$attrs['width']  = '100%';
			$attrs['height'] = 'auto';
			$classes        .= ' is-resized';
		}
		if ( '' !== $radius ) {
			$attrs['style']['border']['radius'] = $radius;
			$classes                           .= ' has-custom-border';
			$styles['border-radius']            = $radius;
		}
		// The editor puts a margin on the figure and everything else here on the picture.
		$outer = [];
		foreach ( $margin as $side => $space ) {
			$attrs['style']['spacing']['margin'][ $side ] = $space;
			$outer[ 'margin-' . $side ]                   = $space;
		}
		if ( '' !== $ratio ) {
			$styles['aspect-ratio'] = $ratio;
			$styles['object-fit']   = 'cover';
		}
		if ( $fill ) {
			$styles['width']  = '100%';
			$styles['height'] = 'auto';
		}
		// Attributes in alphabetical order and no closing slash: WordPress rewrites a picture that way for
		// people who cannot post any HTML, and the page is only saved if it comes through unchanged.
		$html = '<figure class="' . $classes . '"' . ( $outer ? ' style="' . self::css( $outer ) . '"' : '' ) . '><img alt="' . $picture['alt'] . '" class="wp-image-' . $picture['id']
			. '" src="' . $picture['url'] . '"' . ( $styles ? ' style="' . self::css( $styles ) . '"' : '' ) . '></figure>';

		return self::wrap( 'image', $attrs, $html );
	}

	/**
	 * A box inside a section: a single column. Themes without theme.json pad inside every group,
	 * which squeezes the words on a phone when boxes sit in boxes, and they do not pad columns.
	 *
	 * @since NEXT_VERSION
	 * @param string               $inner   Inner blocks.
	 * @param array<string, mixed> $options Settings of the column, see columns(). `padding` is one value, or
	 *                                      top, right, bottom, left.
	 * @return string
	 */
	public static function box( string $inner, array $options = [] ): string {
		return self::columns( [ $inner ], false, '2rem', [ $options ] );
	}

	/**
	 * Columns side by side.
	 *
	 * @since 2.7.0
	 * @param string[]                         $cells  Inner blocks of each column; an empty string makes an empty column.
	 * @param bool|string                      $valign How columns sit against each other vertically: true or 'center',
	 *                                                 'top', 'bottom', or false to leave them the same height.
	 * @param string                           $gap    Space between columns.
	 * @param array<int, array<string, mixed>> $each   Optional settings for each column, in the cells' order: `width`,
	 *                                                 `surface`, `radius`, `padding`, `rule` and `side_rule` (hex of a
	 *                                                 line above, or on the left), `gradient` (behind the column) and
	 *                                                 `gap` (between its blocks). A column with its own background is
	 *                                                 a card that is as tall as its neighbours.
	 * @return string
	 */
	public static function columns( array $cells, bool|string $valign = false, string $gap = '2rem', array $each = [] ): string {
		$valign  = true === $valign ? 'center' : (string) $valign;
		$attrs   = [];
		$classes = [ 'wp-block-columns' ];
		if ( '' !== $valign ) {
			$attrs['verticalAlignment'] = $valign;
			$classes[]                  = 'are-vertically-aligned-' . $valign;
		}
		$attrs['style']['spacing']['blockGap'] = [
			'top'  => $gap,
			'left' => $gap,
		];

		$columns = [];
		foreach ( array_values( $cells ) as $index => $cell ) {
			$columns[] = self::column( $cell, $valign, $each[ $index ] ?? [] );
		}

		return self::wrap( 'columns', $attrs, '<div class="' . implode( ' ', $classes ) . '">' . self::join( $columns ) . '</div>' );
	}

	/**
	 * One column of a row.
	 *
	 * @since NEXT_VERSION
	 * @param string               $inner   Inner blocks.
	 * @param string               $valign  'center', 'top', 'bottom' or ''.
	 * @param array<string, mixed> $options See columns(). When `padding` is set, it must be a scalar (applied to
	 *                                      all sides) or an indexed 4-element array (top, right, bottom, left);
	 *                                      other shapes come out wrong.
	 * @return string
	 */
	private static function column( string $inner, string $valign, array $options ): string {
		$attrs   = [];
		$classes = [ 'wp-block-column' ];
		$styles  = [];
		if ( '' !== $valign ) {
			$attrs['verticalAlignment'] = $valign;
			$classes[]                  = 'is-vertically-aligned-' . $valign;
		}
		if ( isset( $options['width'] ) ) {
			$attrs['width'] = $options['width'];
		}
		if ( ! empty( $options['radius'] ) ) {
			$attrs['style']['border']['radius'] = $options['radius'];
			$styles['border-radius']            = $options['radius'];
		}
		foreach ( [
			'top'  => 'rule',
			'left' => 'side_rule',
		] as $side => $rule ) {
			if ( isset( $options[ $rule ] ) ) {
				$attrs['style']['border'][ $side ] = [
					'color' => $options[ $rule ],
					'width' => '1px',
				];
				$styles[ "border-{$side}-color" ]  = $options[ $rule ];
				$styles[ "border-{$side}-width" ]  = '1px';
			}
		}
		self::colours( $attrs, $classes, $styles, $options['surface'] ?? [] );
		if ( isset( $options['gradient'] ) ) {
			$attrs['style']['color']['gradient'] = $options['gradient'];
			$classes[]                           = 'has-background';
			$styles['background']                = $options['gradient'];
		}
		if ( isset( $options['gap'] ) ) {
			$attrs['style']['spacing']['blockGap'] = $options['gap'];
		}
		if ( isset( $options['padding'] ) ) {
			// One value for every side, or exactly four: top, right, bottom and left.
			$sides = array_combine( [ 'top', 'right', 'bottom', 'left' ], (array) $options['padding'] + array_fill( 0, 4, $options['padding'] ) );
			foreach ( $sides as $side => $space ) {
				$attrs['style']['spacing']['padding'][ $side ] = $space;
				$styles[ 'padding-' . $side ]                  = $space;
			}
		}
		if ( isset( $options['width'] ) ) {
			$styles['flex-basis'] = $options['width'];
		}

		return self::wrap( 'column', $attrs, '<div' . self::class_and_style( $classes, $styles ) . ">{$inner}</div>" );
	}

	/**
	 * A bulleted list.
	 *
	 * @since 2.7.0
	 * @param string[] $points Converted text of each point.
	 * @return string Empty when there are no points.
	 */
	public static function list_of( array $points ): string {
		if ( ! $points ) {
			return '';
		}
		$items = array_map( static fn( string $point ): string => self::wrap( 'list-item', [], "<li>{$point}</li>" ), $points );

		return self::wrap( 'list', [], '<ul class="wp-block-list">' . self::join( $items ) . '</ul>' );
	}

	/**
	 * A quotation with who said it, on a background of its own.
	 *
	 * Some themes and styles colour quotes and names themselves, so the block states both its
	 * colours and the name is given the text colour too.
	 *
	 * @since 2.7.0
	 * @param string               $quote    Converted text.
	 * @param string               $citation Escaped name, with their role if any.
	 * @param array<string, mixed> $surface  `text`, `bg` and `link` colours.
	 * @param string               $radius   Corner radius, or '' for square corners.
	 * @param string               $size     Font size of the quotation.
	 * @param string               $align    'center', or '' for none.
	 * @param bool                 $bare     Whether size, colours and padding are left to the block's CSS.
	 * @return string
	 */
	public static function quote( string $quote, string $citation, array $surface, string $radius = '', string $size = '1.15rem', string $align = '', bool $bare = false ): string {
		$attrs   = [];
		$classes = [ 'wp-block-quote' ];
		$styles  = [];
		if ( '' !== $radius ) {
			$attrs['style']['border']['radius'] = $radius;
			$styles['border-radius']            = $radius;
		}

		self::align( 'core/quote', 'textAlign', $align, $attrs, $classes );
		self::colours( $attrs, $classes, $styles, $surface );
		foreach ( $bare ? [] : [ 'top', 'right', 'bottom', 'left' ] as $side ) {
			$attrs['style']['spacing']['padding'][ $side ] = '1.5rem';
			$styles[ 'padding-' . $side ]                  = '1.5rem';
		}

		$inner = self::paragraph( $quote, [ 'align' => $align ] + ( $bare ? [] : [ 'size' => $size ] ) );
		$cite  = '' === $citation ? '' : '<cite>' . ( $bare ? $citation : self::inked( $citation, $surface['text'] ) ) . '</cite>';

		return self::wrap( 'quote', $attrs, '<blockquote' . self::class_and_style( $classes, $styles ) . ">{$inner}{$cite}</blockquote>" );
	}

	/**
	 * Text in a set colour, the way the editor's text colour tool saves it.
	 *
	 * @since 2.7.0
	 * @param string                $html   Escaped text.
	 * @param array<string, string> $colour The colour.
	 * @return string
	 */
	private static function inked( string $html, array $colour ): string {
		$classes = 'has-inline-color';
		$style   = 'background-color:transparent';
		if ( isset( $colour['slug'] ) ) {
			$classes .= ' has-' . \_wp_to_kebab_case( $colour['slug'] ) . '-color';
		} else {
			$style .= ';color:' . $colour['hex'];
		}

		return "<mark class=\"{$classes}\" style=\"{$style}\">{$html}</mark>";
	}

	/**
	 * A question that opens to show its answer.
	 *
	 * @since 2.7.0
	 * @param string $question Escaped question.
	 * @param string $answer   Converted answer.
	 * @return string
	 */
	public static function details( string $question, string $answer ): string {
		return self::wrap(
			'details',
			[],
			"<details class=\"wp-block-details\"><summary>{$question}</summary>" . self::paragraph( $answer ) . '</details>'
		);
	}

	/**
	 * A two column table of labels and values.
	 *
	 * @since 2.7.0
	 * @param array<int, array{label: string, value: string}> $rows Escaped label and converted value.
	 * @param int                                             $fit  Longest label word and longest value word, together,
	 *                                                              that still sit side by side on a phone.
	 * @return string
	 */
	public static function table( array $rows, int $fit = 28 ): string {
		$side = \is_rtl() ? 'right' : 'left';
		$html = '';
		foreach ( $rows as $row ) {
			$html .= "<tr><th class=\"has-text-align-{$side}\" data-align=\"{$side}\">{$row['label']}</th><td>{$row['value']}</td></tr>";
		}

		// A fixed layout cuts words in half on a phone, so it is only for words too long to sit side by side.
		$fixed = self::longest_word( array_column( $rows, 'label' ) ) + self::longest_word( array_column( $rows, 'value' ) ) > $fit;

		return self::wrap(
			'table',
			$fixed ? [] : [ 'hasFixedLayout' => false ],
			'<figure class="wp-block-table"><table' . ( $fixed ? ' class="has-fixed-layout"' : '' ) . "><tbody>{$html}</tbody></table></figure>"
		);
	}

	/**
	 * The length of the longest word a reader sees in some table cells.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $cells Cell markup.
	 * @return int
	 */
	private static function longest_word( array $cells ): int {
		$text = html_entity_decode( \wp_strip_all_tags( str_replace( '<', ' <', implode( ' ', $cells ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return (int) max( array_map( 'mb_strlen', (array) preg_split( '/[\s-]+/u', $text ) ) );
	}

	/**
	 * A shortcode, for a form that another plugin draws.
	 *
	 * @since NEXT_VERSION
	 * @param string $shortcode The whole shortcode, built from checked parts only.
	 * @return string
	 */
	public static function shortcode( string $shortcode ): string {
		return self::wrap( 'shortcode', [], $shortcode );
	}

	/**
	 * A full width picture with content over it, dimmed so white text stays readable.
	 *
	 * @since 2.7.0
	 * @param array{id: int, url: string, alt: string} $picture Escaped address and alt text.
	 * @param string                                   $raw_alt Alt text before escaping, for the block's settings.
	 * @param string                                   $raw_url Address before escaping, for the block's settings.
	 * @param string                                   $inner   Inner blocks.
	 * @param array<string, string>                    $metadata `name` and `patternName`, or none.
	 * @return string
	 */
	public static function cover( array $picture, string $raw_alt, string $raw_url, string $inner, array $metadata = [] ): string {
		$attrs = [
			'url' => $raw_url,
			'id'  => $picture['id'],
		];
		if ( $metadata ) {
			$attrs['metadata'] = $metadata;
		}
		if ( '' !== $raw_alt ) {
			$attrs['alt'] = $raw_alt;
		}
		$attrs += [
			'dimRatio'           => 60,
			'customOverlayColor' => '#111111',
			'isUserOverlayColor' => true,
			'minHeight'          => 70,
			'minHeightUnit'      => 'vh',
			'align'              => 'full',
			'style'              => [
				'color'   => [ 'text' => '#ffffff' ],
				'spacing' => [
					'margin' => [
						'top'    => '0',
						'bottom' => '0',
					],
				],
			],
			'layout'             => [
				'type'        => 'constrained',
				'contentSize' => '820px',
			],
		];

		$html = '<div class="wp-block-cover alignfull has-text-color" style="color:#ffffff;margin-top:0;margin-bottom:0;min-height:70vh">'
			// Written as in image(), for the same reason.
			. '<img alt="' . $picture['alt'] . '" class="wp-block-cover__image-background wp-image-' . $picture['id'] . '" data-object-fit="cover" src="' . $picture['url'] . '">'
			. '<span aria-hidden="true" class="wp-block-cover__background has-background-dim-60 has-background-dim" style="background-color:#111111"></span>'
			. "<div class=\"wp-block-cover__inner-container\">{$inner}</div></div>";

		return self::wrap( 'cover', $attrs, $html );
	}

	/**
	 * A picture that fills its column, as tall as what stands beside it, with words at its foot.
	 *
	 * The words bring their own shade, which grows with them, so that they stay readable on any
	 * picture and the rest of it stays clear.
	 *
	 * @since NEXT_VERSION
	 * @param array{id: int, url: string, alt: string} $picture Escaped address and alt text.
	 * @param string                                   $raw_alt Alt text before escaping, for the block's settings.
	 * @param string                                   $raw_url Address before escaping, for the block's settings.
	 * @param string                                   $words   Inner blocks in white, or '' for a picture alone.
	 * @param string                                   $radius  Corner radius, or '' for square corners.
	 * @param string                                   $room    Height of the picture above the words.
	 * @param string                                   $side    Space beside and below the words.
	 * @return string
	 */
	public static function picture_tile( array $picture, string $raw_alt, string $raw_url, string $words = '', string $radius = '', string $room = self::TILE_SPACER, string $side = '1.5rem' ): string {
		$none   = array_fill_keys( [ 'top', 'right', 'bottom', 'left' ], '0' );
		$attrs  = [
			'url'                => $raw_url,
			'id'                 => $picture['id'],
			'alt'                => $raw_alt,
			'dimRatio'           => 0,
			'customOverlayColor' => self::TILE_OVERLAY,
			'isUserOverlayColor' => true,
			'minHeight'          => self::TILE_MIN_HEIGHT,
			'minHeightUnit'      => '%',
			'contentPosition'    => 'bottom center',
			'style'              => [ 'spacing' => [ 'padding' => $none ] ],
			'layout'             => [ 'type' => 'default' ],
		];
		$styles = [];
		if ( '' !== $radius ) {
			$attrs['style']['border']['radius'] = $radius;
			$styles['border-radius']            = $radius;
		}
		foreach ( $none as $edge => $space ) {
			$styles[ 'padding-' . $edge ] = $space;
		}
		$styles['min-height'] = self::TILE_MIN_HEIGHT . '%';

		// Keeps the picture in view where its column stands alone, as on a phone.
		$room  = self::spacer( $room );
		$white = [ 'hex' => '#ffffff' ];
		$shade = '' === $words ? '' : self::box(
			$words,
			[
				'surface'  => [
					'text' => $white,
					'link' => $white,
				],
				'gradient' => self::TILE_GRADIENT,
				'padding'  => [ '4.5rem', $side, $side, $side ],
			]
		);

		$html = '<div' . self::class_and_style( [ 'wp-block-cover', 'has-custom-content-position', 'is-position-bottom-center' ], $styles ) . '>'
			// Written as in image(), for the same reason.
			. '<img alt="' . $picture['alt'] . '" class="wp-block-cover__image-background wp-image-' . $picture['id'] . '" data-object-fit="cover" src="' . $picture['url'] . '">'
			. '<span aria-hidden="true" class="wp-block-cover__background has-background-dim-0 has-background-dim" style="background-color:' . self::TILE_OVERLAY . '"></span>'
			. '<div class="wp-block-cover__inner-container">' . self::join( [ $room, $shade ] ) . '</div></div>';

		return self::wrap( 'cover', $attrs, $html );
	}

	/**
	 * Empty space.
	 *
	 * @since NEXT_VERSION
	 * @param string $height Height.
	 * @return string
	 */
	public static function spacer( string $height ): string {
		return self::wrap( 'spacer', [ 'height' => $height ], '<div aria-hidden="true" class="wp-block-spacer" style="height:' . $height . '"></div>' );
	}

	/**
	 * A picture's description for picture_tile(). That block keeps it in its settings, where a save
	 * filter rewrites these characters.
	 *
	 * @since NEXT_VERSION
	 * @param string $alt Plain text.
	 * @return string
	 */
	public static function tile_alt( string $alt ): string {
		return str_replace( [ '&', '<', '>' ], [ '+', '', '' ], $alt );
	}

	/**
	 * Add text, background and link colours to a block.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed>                      $attrs   Block settings.
	 * @param string[]                                  $classes Class names.
	 * @param array<string, string>                     $styles  Inline styles.
	 * @param array<string, array<string, string>|null> $surface Optional `text`, `bg` and `link` colours.
	 * @return void
	 */
	private static function colours( array &$attrs, array &$classes, array &$styles, array $surface ): void {
		$text = $surface['text'] ?? null;
		$bg   = $surface['bg'] ?? null;
		$link = $surface['link'] ?? null;

		foreach ( [
			[ $text, 'textColor', 'text', '-color', 'color' ],
			[ $bg, 'backgroundColor', 'background', '-background-color', 'background-color' ],
		] as [ $colour, $setting, $key, $suffix, $property ] ) {
			if ( null === $colour ) {
				continue;
			}
			if ( isset( $colour['slug'] ) ) {
				$attrs[ $setting ] = $colour['slug'];
				$classes[]         = 'has-' . \_wp_to_kebab_case( $colour['slug'] ) . $suffix;
			} else {
				$attrs['style']['color'][ $key ] = $colour['hex'];
				$styles[ $property ]             = $colour['hex'];
			}
		}
		if ( null !== $text ) {
			$classes[] = 'has-text-color';
		}
		if ( null !== $bg ) {
			$classes[] = 'has-background';
		}
		if ( null !== $link ) {
			$attrs['style']['elements']['link']['color']['text'] = isset( $link['slug'] ) ? 'var:preset|color|' . $link['slug'] : $link['hex'];
			$classes[] = 'has-link-color';
		}
	}

	/**
	 * Add text alignment in the form the running WordPress version saves.
	 *
	 * From 7.0 it is a typography setting; before that each block had a setting of its own.
	 *
	 * @since 2.7.0
	 * @param string               $block     Full block name.
	 * @param string               $old_name  The block's own setting before 7.0.
	 * @param string               $align     'center', or '' for none.
	 * @param array<string, mixed> $attrs     Block settings.
	 * @param string[]             $classes   Class names.
	 * @return void
	 */
	private static function align( string $block, string $old_name, string $align, array &$attrs, array &$classes ): void {
		if ( '' === $align ) {
			return;
		}
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $block );
		if ( ! empty( $type->supports['typography']['textAlign'] ) ) {
			$attrs['style']['typography']['textAlign'] = $align;
		} else {
			$attrs[ $old_name ] = $align;
		}
		$classes[] = 'has-text-align-' . $align;
	}

	/**
	 * The class and style attributes of an element.
	 *
	 * @since 2.7.0
	 * @param string[]              $classes Class names.
	 * @param array<string, string> $styles  Inline styles.
	 * @return string Starts with a space, or is empty.
	 */
	private static function class_and_style( array $classes, array $styles ): string {
		return ( $classes ? ' class="' . implode( ' ', $classes ) . '"' : '' )
			. ( $styles ? ' style="' . self::css( $styles ) . '"' : '' );
	}

	/**
	 * Inline styles as one string.
	 *
	 * @since 2.7.0
	 * @param array<string, string> $styles Property to value.
	 * @return string
	 */
	private static function css( array $styles ): string {
		$pairs = [];
		foreach ( $styles as $property => $value ) {
			$pairs[] = "{$property}:{$value}";
		}

		return implode( ';', $pairs );
	}
}
