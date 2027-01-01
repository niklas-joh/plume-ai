<?php
/**
 * Puts what a design's CSS says into each block's own settings.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads which block each rule reaches and writes the values into that block, so that the editor's
 * own controls show them and a theme's styling does not beat them. The CSS stays as it is, for what
 * no control holds. A setting beats it, so a change made in the editor shows.
 *
 * @since NEXT_VERSION
 */
final class BlockSettings {

	/**
	 * CSS property => where the value goes in a block's `style` setting. Padding, margin and borders
	 * are worked out by side.
	 */
	private const PLACES = [
		'color'            => [ 'color', 'text' ],
		'background-color' => [ 'color', 'background' ],
		'background-image' => [ 'color', 'gradient' ],
		'font-size'        => [ 'typography', 'fontSize' ],
		'font-family'      => [ 'typography', 'fontFamily' ],
		'font-style'       => [ 'typography', 'fontStyle' ],
		'font-weight'      => [ 'typography', 'fontWeight' ],
		'letter-spacing'   => [ 'typography', 'letterSpacing' ],
		'line-height'      => [ 'typography', 'lineHeight' ],
		'text-decoration'  => [ 'typography', 'textDecoration' ],
		'text-transform'   => [ 'typography', 'textTransform' ],
		'min-height'       => [ 'dimensions', 'minHeight' ],
		'box-shadow'       => [ 'shadow' ],
	];

	/**
	 * Settings that name one of the theme's presets: property => the attribute that holds the name,
	 * the preset's kind and where the theme lists them.
	 */
	private const PRESETS = [
		'color'            => [ 'textColor', 'color', [ 'color', 'palette' ] ],
		'background-color' => [ 'backgroundColor', 'color', [ 'color', 'palette' ] ],
		'border-color'     => [ 'borderColor', 'color', [ 'color', 'palette' ] ],
		'font-size'        => [ 'fontSize', 'font-size', [ 'typography', 'fontSizes' ] ],
		'font-family'      => [ 'fontFamily', 'font-family', [ 'typography', 'fontFamilies' ] ],
	];

	/**
	 * What the `background` that a gradient setting is written as would reset.
	 */
	private const UNDER_GRADIENT = [ 'background-color', 'background-size', 'background-position', 'background-repeat', 'background-clip' ];

	private const SIDES = [ 'top', 'right', 'bottom', 'left' ];

	private const CORNERS = [ 'topLeft', 'topRight', 'bottomRight', 'bottomLeft' ];

	/**
	 * The markup of blocks, with the values their styling gives them in their settings.
	 *
	 * @since NEXT_VERSION
	 * @param string $markup Blocks as Blocks writes them, under one outer block.
	 * @param string $css    That block's own CSS for every screen size, as DesignCss leaves it.
	 * @return string
	 */
	public static function apply( string $markup, string $css ): string {
		$blocks = \parse_blocks( $markup );
		$nodes  = [];
		$open   = [];
		self::read( $blocks, $nodes, $open );

		$values = self::values( $nodes, self::rules( $css ) );
		$next   = 0;

		return \serialize_blocks( self::write( $blocks, $values, $next ) );
	}

	/**
	 * CSS that has to beat the block settings: what is for one screen size only, or while a part is
	 * pointed at or open. WordPress marks its own such settings the same way.
	 *
	 * @since NEXT_VERSION
	 * @param string $css    CSS as DesignCss leaves it.
	 * @param bool   $screen Whether all of it is for one screen size.
	 * @return string
	 */
	public static function over( string $css, bool $screen ): string {
		$mark = static fn( string $text ): string => (string) preg_replace(
			'/(?<![a-z-])((?:color|background|font|letter-spacing|line-height|text-align|text-decoration|text-transform|padding|margin|border|box-shadow|min-height|aspect-ratio|object-fit|gap|width)[a-z-]*:[^;{}]+);/',
			'$1!important;',
			$text
		);

		return $screen ? $mark( $css ) : (string) preg_replace_callback(
			'/&[^{};]*(?::hover|:focus|\[open\])[^{};]*\{[^{}]*\}/',
			static fn( array $rule ): string => $mark( $rule[0] ),
			$css
		);
	}

	/**
	 * Every element of the markup in the order it is written, with what a selector can ask of it.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<int, array<string, mixed>> $nodes  Elements found so far.
	 * @param int[]                            $open   Elements not yet closed, the nearest last.
	 * @return void
	 */
	private static function read( array $blocks, array &$nodes, array &$open ): void {
		foreach ( $blocks as $block ) {
			$inner = 0;
			foreach ( $block['innerContent'] as $chunk ) {
				if ( null === $chunk ) {
					self::read( [ $block['innerBlocks'][ $inner++ ] ], $nodes, $open );
					continue;
				}
				preg_match_all( self::tag_pattern(), $chunk, $tags, PREG_SET_ORDER );
				foreach ( $tags as [ , $closing, $tag, $rest ] ) {
					if ( '/' === $closing ) {
						array_pop( $open );
						continue;
					}
					preg_match( '/\sclass="([^"]*)"/', $rest, $class );
					$parent  = $open ? end( $open ) : null;
					$index   = count( $nodes );
					$nodes[] = [
						'tag'      => strtolower( $tag ),
						'classes'  => explode( ' ', $class[1] ?? '' ),
						'parent'   => $parent,
						'children' => [],
					];
					if ( null !== $parent ) {
						$nodes[ $parent ]['children'][] = $index;
					}
					if ( ! in_array( strtolower( $tag ), [ 'br', 'hr', 'img', 'input', 'wbr' ], true ) ) {
						$open[] = $index;
					}
				}
			}
		}
	}

	/**
	 * A pattern that finds opening and closing tags.
	 *
	 * @return string
	 */
	private static function tag_pattern(): string {
		return '~<(/?)([a-zA-Z][a-zA-Z0-9]*)((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>~';
	}

	/**
	 * CSS as a list of selectors and what they declare. Every rule WordPress writes from it weighs
	 * the same, so a later one wins.
	 *
	 * @param string $css CSS as DesignCss leaves it.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function rules( string $css ): array {
		$at    = strpos( $css, '&' );
		$rules = [ [ '', false === $at ? $css : substr( $css, 0, $at ) ] ];
		preg_match_all( '/&([^{};]*)\{([^{}]*)\}/', $css, $found, PREG_SET_ORDER );
		foreach ( $found as [ , $selector, $body ] ) {
			// What a part looks like only while pointed at, or a mark drawn beside it, is no setting.
			if ( ! preg_match( '/::|:hover|:focus|\[open\]/', $selector ) ) {
				$rules[] = [ $selector, $body ];
			}
		}

		return $rules;
	}

	/**
	 * What each element is given, longhand by longhand. '' stands for a value that no setting holds.
	 *
	 * @param array<int, array<string, mixed>>        $nodes Elements.
	 * @param array<int, array{0: string, 1: string}> $rules Selectors and declarations.
	 * @return array<int, array<string, string>>
	 */
	private static function values( array $nodes, array $rules ): array {
		$steps  = [];
		$values = [];
		$named  = [];
		foreach ( $rules as $at => [ $selector ] ) {
			// The first step is what is joined to `&` itself, then each combinator with what follows it.
			preg_match_all( '/\s*([>+~])\s*|(\s+)|((?:[^\s>+~(]|\([^)]*\))+)/', $selector, $parts, PREG_SET_ORDER );
			$list = [ [ '', '' ] ];
			$join = '';
			foreach ( $parts as $part ) {
				if ( isset( $part[3] ) ) {
					if ( '' === $join ) {
						$list[ count( $list ) - 1 ][1] .= $part[3];
					} else {
						$list[] = [ $join, $part[3] ];
						$join   = '';
					}
				} else {
					$join = '' === $part[1] ? ( '' === $join ? ' ' : $join ) : $part[1];
				}
			}
			$steps[ $at ] = $list;
		}

		$tried = [];
		foreach ( $nodes as $index => $node ) {
			$mine = null === $node['parent'] ? [] : $named[ $node['parent'] ];
			$own  = [];
			foreach ( $rules as $at => [ , $body ] ) {
				$tried[ $at ] ??= [];
				if ( ! self::reaches( $nodes, $index, $steps[ $at ], count( $steps[ $at ] ) - 1, $tried[ $at ] ) ) {
					continue;
				}
				foreach ( explode( ';', $body ) as $declaration ) {
					[ $property, $value ] = explode( ':', $declaration, 2 ) + [ '', null ];
					if ( null === $value ) {
						continue;
					}
					if ( str_starts_with( $property, '--' ) ) {
						$mine[ $property ] = (string) self::resolve( $value, $mine );
						continue;
					}
					$own = array_merge( $own, self::longhands( strtolower( $property ), $value ) );
				}
			}
			$named[ $index ] = $mine;
			// A theme colours buttons itself, so one that takes the section's words' colour is told which.
			if ( 'a' === $node['tag'] ) {
				$own = self::stated( $own );
			}
			foreach ( $own as $property => $value ) {
				$own[ $property ] = (string) self::resolve( $value, $mine );
			}
			$values[ $index ] = $own;
		}

		return $values;
	}

	/**
	 * A link's values with the colours it takes from elsewhere named: its own words' colour for
	 * `currentColor`, and the section's where the words take that.
	 *
	 * @param array<string, string> $own What the link is given.
	 * @return array<string, string>
	 */
	private static function stated( array $own ): array {
		$taken = '/^(?:inherit|currentcolor)$/i';
		if ( preg_match( $taken, $own['color'] ?? '' ) ) {
			$own['color'] = 'var(--pl-ink)';
		}
		foreach ( $own as $property => $value ) {
			// A background that takes its parent's would be painted in the words' colour, so it stays in the CSS.
			if ( str_contains( $property, 'color' ) && preg_match( $taken, $value ) && ( 'background-color' !== $property || 0 === strcasecmp( 'currentcolor', $value ) ) ) {
				$own[ $property ] = $own['color'] ?? 'var(--pl-ink)';
			}
		}

		return $own;
	}

	/**
	 * Whether a selector reaches an element, read from its last step back.
	 *
	 * @param array<int, array<string, mixed>>        $nodes Elements.
	 * @param int                                     $index The element.
	 * @param array<int, array{0: string, 1: string}> $steps Combinator and compound of each step.
	 * @param int                                     $step  The step to match.
	 * @param array<string, bool>                     $tried Answers already found for this selector.
	 * @return bool
	 */
	private static function reaches( array $nodes, int $index, array $steps, int $step, array &$tried ): bool {
		return $tried[ "{$index}.{$step}" ] ??= self::matches( $nodes, $index, $steps, $step, $tried );
	}

	/**
	 * What reaches() answers the first time it is asked.
	 *
	 * @param array<int, array<string, mixed>>        $nodes Elements.
	 * @param int                                     $index The element.
	 * @param array<int, array{0: string, 1: string}> $steps Combinator and compound of each step.
	 * @param int                                     $step  The step to match.
	 * @param array<string, bool>                     $tried Answers already found for this selector.
	 * @return bool
	 */
	private static function matches( array $nodes, int $index, array $steps, int $step, array &$tried ): bool {
		[ $combinator, $compound ] = $steps[ $step ];
		if ( ! self::fits( $nodes, $index, $compound ) ) {
			return false;
		}
		if ( 0 === $step ) {
			return 0 === $index;
		}

		$parent = $nodes[ $index ]['parent'];
		if ( null === $parent ) {
			return false;
		}
		$siblings = $nodes[ $parent ]['children'];
		$before   = array_slice( $siblings, 0, (int) array_search( $index, $siblings, true ) );
		$others   = [];
		if ( '>' === $combinator ) {
			$others = [ $parent ];
		} elseif ( '+' === $combinator ) {
			$others = array_slice( $before, -1 );
		} elseif ( '~' === $combinator ) {
			$others = $before;
		} else {
			for ( $up = $parent; null !== $up; $up = $nodes[ $up ]['parent'] ) {
				$others[] = $up;
			}
		}
		foreach ( $others as $other ) {
			if ( self::reaches( $nodes, $other, $steps, $step - 1, $tried ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an element is what one step of a selector asks for.
	 *
	 * @param array<int, array<string, mixed>> $nodes    Elements.
	 * @param int                              $index    The element.
	 * @param string                           $compound Tag, classes and pseudo classes.
	 * @return bool
	 */
	private static function fits( array $nodes, int $index, string $compound ): bool {
		$node = $nodes[ $index ];
		preg_match_all( '/(\.|:)?([a-z0-9_-]+|\*)(?:\(([^)]*)\))?/i', $compound, $parts, PREG_SET_ORDER );
		foreach ( $parts as $part ) {
			[ , $kind, $name ] = $part;
			if ( '' === $kind ) {
				if ( '*' !== $name && strtolower( $name ) !== $node['tag'] ) {
					return false;
				}
				continue;
			}
			if ( '.' === $kind ) {
				if ( ! in_array( $name, $node['classes'], true ) ) {
					return false;
				}
				continue;
			}

			$siblings = null === $node['parent'] ? [ $index ] : $nodes[ $node['parent'] ]['children'];
			if ( str_contains( $name, 'of-type' ) ) {
				$siblings = array_values( array_filter( $siblings, static fn( int $other ): bool => $nodes[ $other ]['tag'] === $node['tag'] ) );
			}
			$place = (int) array_search( $index, $siblings, true ) + 1;
			$fits  = match ( $name ) {
				'first-child', 'first-of-type' => 1 === $place,
				'last-child', 'last-of-type'   => count( $siblings ) === $place,
				'nth-child', 'nth-of-type'     => self::counts( $part[3] ?? '', $place ),
				default                        => false,
			};
			if ( ! $fits ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a place is one that an nth-child argument counts.
	 *
	 * @param string $count Such as `odd`, `3` or `2n+1`.
	 * @param int    $place Place among the siblings, from 1.
	 * @return bool
	 */
	private static function counts( string $count, int $place ): bool {
		$count = str_replace( [ ' ', 'odd', 'even' ], [ '', '2n+1', '2n' ], strtolower( $count ) );
		if ( ! str_contains( $count, 'n' ) ) {
			return (int) $count === $place;
		}
		[ $every, $from ] = explode( 'n', $count, 2 );
		$every            = in_array( $every, [ '', '+', '-' ], true ) ? (int) ( $every . '1' ) : (int) $every;
		$past             = $place - (int) $from;

		return 0 === $every ? 0 === $past : 0 === $past % $every && $past / $every >= 0;
	}

	/**
	 * A value with the page's named colours written out, or null where one is not known.
	 *
	 * @param string                $value Value.
	 * @param array<string, string> $named Custom properties that reach the element.
	 * @return string|null
	 */
	private static function resolve( string $value, array $named ): ?string {
		while ( preg_match( '/var\(\s*(--pl-[a-z-]+)\s*(?:,\s*((?:[^()]++|(\((?:[^()]++|(?3))*\)))*))?\)/', $value, $found ) ) {
			$with = $named[ $found[1] ] ?? $found[2] ?? null;
			if ( null === $with ) {
				return null;
			}
			$value = str_replace( $found[0], $with, $value );
		}

		return trim( $value );
	}

	/**
	 * A declaration as the single values that settings hold.
	 *
	 * @param string $property Property.
	 * @param string $value    Value.
	 * @return array<string, string> '' for a value no setting holds, which still ends an earlier one.
	 */
	private static function longhands( string $property, string $value ): array {
		preg_match_all( '/(?:[^\s()]+|(\((?:[^()]++|(?1))*\)))+/', $value, $found );
		$parts = $found[0];
		$value = trim( $value );
		$out   = [];

		if ( preg_match( '/^(padding|margin)(-block|-inline)?$/', $property, $box ) ) {
			$sides = isset( $box[2] ) ? ( '-block' === $box[2] ? [ 'top', 'bottom' ] : [ 'left', 'right' ] ) : self::SIDES;
			foreach ( self::spread( $parts, count( $sides ) ) as $at => $part ) {
				$out[ "{$box[1]}-{$sides[ $at ]}" ] = $part;
			}

			return $out;
		}
		if ( preg_match( '/^border(-top|-right|-bottom|-left)?$/', $property, $side ) ) {
			$line = [
				'width' => '',
				'style' => '',
				'color' => '',
			];
			foreach ( 'none' === $value || '0' === $value ? [ '0px', 'none' ] : $parts as $part ) {
				if ( preg_match( '/^(?:none|solid|dashed|dotted|double)$/', $part ) ) {
					$line['style'] = $part;
				} elseif ( preg_match( '/^(?:[\d.]+[a-z]*|thin|medium|thick|(?:calc|clamp|min|max)\(.*\))$/', $part ) ) {
					$line['width'] = $part;
				} else {
					$line['color'] = $part;
				}
			}
			foreach ( isset( $side[1] ) ? [ substr( $side[1], 1 ) ] : self::SIDES as $edge ) {
				foreach ( $line as $of => $part ) {
					$out[ "border-{$edge}-{$of}" ] = $part;
				}
			}

			return $out;
		}
		if ( preg_match( '/^border-(width|style|color)$/', $property, $of ) ) {
			foreach ( self::spread( $parts, 4 ) as $at => $part ) {
				$out[ 'border-' . self::SIDES[ $at ] . "-{$of[1]}" ] = $part;
			}

			return $out;
		}
		if ( 'border-radius' === $property ) {
			foreach ( self::spread( str_contains( $value, '/' ) ? [ '' ] : $parts, 4 ) as $at => $part ) {
				$out[ 'radius-' . self::CORNERS[ $at ] ] = $part;
			}

			return $out;
		}
		if ( preg_match( '/^border-(top|bottom)-(left|right)-radius$/', $property, $corner ) ) {
			return [ "radius-{$corner[1]}" . ucfirst( $corner[2] ) => 1 === count( $parts ) ? $value : '' ];
		}
		if ( 'background' === $property || 'background-image' === $property ) {
			// One layer: no comma left once what is in brackets has gone.
			$bare = $value;
			do {
				$bare = (string) preg_replace( '/\([^()]*\)/', '', $bare, -1, $gone );
			} while ( $gone );
			$one      = 1 === count( $parts ) && ! str_contains( $bare, ',' );
			$gradient = $one && preg_match( '/^(?:repeating-)?(?:linear|radial|conic)-gradient\(/', $value );
			$colour   = $one && ! $gradient && ! preg_match( '/gradient\(|^(?:none|inherit|initial|unset)$/', $value );
			$out      = [ 'background-image' => $gradient ? $value : '' ];

			return 'background' === $property ? $out + [ 'background-color' => $colour ? $value : '' ] : $out;
		}

		return [ $property => $value ];
	}

	/**
	 * One to four values, spread over sides or corners as CSS does it.
	 *
	 * @param string[] $parts Values.
	 * @param int      $count How many places there are.
	 * @return string[]
	 */
	private static function spread( array $parts, int $count ): array {
		$parts = $parts ? $parts : [ '' ];
		$out   = [];
		for ( $at = 0; $at < $count; $at++ ) {
			$out[] = $parts[ $at ] ?? $parts[ $at - 2 ] ?? $parts[0];
		}

		return $out;
	}

	/**
	 * The blocks again, each with its element's values as its settings.
	 *
	 * @param array<int, array<string, mixed>>  $blocks Parsed blocks.
	 * @param array<int, array<string, string>> $values What each element is given.
	 * @param int                               $next   Number of the element that comes next.
	 * @return array<int, array<string, mixed>>
	 */
	private static function write( array $blocks, array $values, int &$next ): array {
		foreach ( $blocks as &$block ) {
			$name = (string) $block['blockName'];
			$own  = [];
			// The elements this block writes itself, before its inner blocks are numbered.
			$inner = 0;
			foreach ( $block['innerContent'] as $at => $chunk ) {
				if ( null === $chunk ) {
					$done                           = self::write( [ $block['innerBlocks'][ $inner ] ], $values, $next );
					$block['innerBlocks'][ $inner ] = $done[0];
					++$inner;
					continue;
				}
				preg_match_all( self::tag_pattern(), $chunk, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
				foreach ( $tags as $tag ) {
					if ( '' === $tag[1][0] ) {
						$own[] = [
							'chunk'  => $at,
							'tag'    => strtolower( $tag[2][0] ),
							'start'  => $tag[0][1],
							'length' => strlen( $tag[0][0] ),
							'values' => $values[ $next++ ] ?? [],
						];
					}
				}
			}
			if ( $own ) {
				$block = self::settle( $name, $block, $own );
			}
		}

		return $blocks;
	}

	/**
	 * One block with the settings it can hold.
	 *
	 * @param string                           $name  Block name.
	 * @param array<string, mixed>             $block Parsed block.
	 * @param array<int, array<string, mixed>> $own   Its own elements, with their values.
	 * @return array<string, mixed>
	 */
	private static function settle( string $name, array $block, array $own ): array {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		$tags = array_column( $own, null, 'tag' );
		// A button and a picture take their styling on an element inside the block's own.
		$target = match ( $name ) {
			'core/button' => $tags['a'] ?? null,
			'core/image'  => $tags['img'] ?? null,
			default       => $own[0],
		};
		if ( null === $type || null === $target ) {
			return $block;
		}

		$values  = $target['values'];
		$attrs   = $block['attrs'];
		$classes = [];
		if ( 'core/image' === $name ) {
			// The editor puts a picture's margin on the figure around it.
			$values = array_filter( $values, static fn( string $property ): bool => ! str_starts_with( $property, 'margin' ), ARRAY_FILTER_USE_KEY )
				+ array_filter( $own[0]['values'], static fn( string $property ): bool => str_starts_with( $property, 'margin' ), ARRAY_FILTER_USE_KEY );
		}

		$style = self::style( $type->supports ?? [], $values, $attrs, $classes );
		if ( in_array( $name, [ 'core/heading', 'core/paragraph', 'core/quote' ], true ) && in_array( $values['text-align'] ?? '', [ 'left', 'center', 'right' ], true ) ) {
			Blocks::align( $name, 'core/paragraph' === $name ? 'align' : 'textAlign', $values['text-align'], $attrs, $classes );
		}
		$gap = self::gap( (string) ( $values['gap'] ?? '' ) );
		if ( null !== $gap && ( 'core/buttons' === $name || 'flex' === ( $attrs['layout']['type'] ?? '' ) ) ) {
			$attrs['style']['spacing']['blockGap'] = $gap;
		}
		// WordPress prints a row's justification after the block's CSS, so the setting has to say it.
		$justify = [
			'center'        => 'center',
			'flex-start'    => 'left',
			'flex-end'      => 'right',
			'space-between' => 'space-between',
		][ $values['justify-content'] ?? '' ] ?? null;
		if ( null !== $justify && 'core/buttons' === $name ) {
			$attrs['layout']['justifyContent'] = $justify;
		}

		$engine = \wp_style_engine_get_styles( $style );
		$css    = self::inline( (string) ( empty( $engine['css'] ) ? '' : $engine['css'] ) );
		if ( $style ) {
			$attrs['style'] = array_replace_recursive( $attrs['style'] ?? [], $style );
		}
		$classes = array_merge( $classes, array_filter( explode( ' ', (string) ( empty( $engine['classnames'] ) ? '' : $engine['classnames'] ) ) ) );

		// Added from the end of the block's markup, so that earlier places stay where they are.
		$edits = [];
		if ( 'core/image' === $name ) {
			$pictured = self::picture( $values, $attrs );
			$css      = implode( ';', array_filter( [ self::margins( $css, false ), $pictured['img'] ] ) );
			$figure   = $pictured['figure'];
			if ( isset( $attrs['style']['border'] ) || isset( $attrs['borderColor'] ) ) {
				$figure[] = 'has-custom-border';
			}
			$edits[] = [ $target, $classes, $css ];
			$edits[] = [ $own[0], $figure, self::margins( self::inline( (string) ( empty( $engine['css'] ) ? '' : $engine['css'] ) ), true ) ];
		} else {
			// The editor marks a button that has a size of its own.
			if ( 'core/button' === $name && ( isset( $attrs['fontSize'] ) || isset( $attrs['style']['typography']['fontSize'] ) ) ) {
				$classes[] = 'has-custom-font-size';
			}
			$edits[] = [ $target, $classes, $css ];
		}

		foreach ( $edits as [ $element, $names, $inline ] ) {
			$at = $element['chunk'];

			$block['innerContent'][ $at ] = substr_replace(
				$block['innerContent'][ $at ],
				self::dressed( substr( $block['innerContent'][ $at ], $element['start'], $element['length'] ), $names, $inline ),
				$element['start'],
				$element['length']
			);
		}
		$block['attrs']     = $attrs;
		$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );

		return $block;
	}

	/**
	 * The `style` setting of a block, holding only what the block has a control for.
	 *
	 * @param array<string, mixed>  $supports What the block type offers.
	 * @param array<string, string> $values   What its element is given.
	 * @param array<mixed>          $attrs    Block settings, which gain the presets' names.
	 * @param string[]              $classes  Class names, which gain the presets'.
	 * @return array<string, mixed>
	 */
	private static function style( array $supports, array $values, array &$attrs, array &$classes ): array {
		$style = [];
		foreach ( self::PLACES as $property => $place ) {
			$value = $values[ $property ] ?? '';
			if ( ! self::usable( $property, $value ) || ! self::offered( $supports, $place ) ) {
				continue;
			}
			// WordPress writes a gradient as `background`, which would wipe a colour under it or how it is
			// tiled, so the gradient then stays in the block's CSS.
			if ( 'background-image' === $property && array_filter( array_intersect_key( $values, array_flip( self::UNDER_GRADIENT ) ) ) ) {
				continue;
			}
			// A person without edit_css who saves the page drops its CSS and the guard with it, but keeps
			// the settings. So a shadow that could paint far outside stays in the CSS.
			if ( 'box-shadow' === $property && ! self::near( $value ) ) {
				continue;
			}
			// A theme with fluid type shrinks a plain size set on a block, body text to 14px on a phone.
			if ( 'font-size' === $property && preg_match( '/^[\d.]+(?:px|rem|em)$/', $value ) && \wp_get_global_settings( [ 'typography', 'fluid' ] ) ) {
				continue;
			}
			$preset = self::preset( $property, $value );
			if ( null !== $preset ) {
				[ $attr, $kind ] = self::PRESETS[ $property ];
				$attrs[ $attr ]  = $preset;
				$suffix          = 'color' === $property ? 'color' : ( 'background-color' === $property ? 'background-color' : $kind );
				$classes[]       = 'has-' . \_wp_to_kebab_case( $preset ) . '-' . $suffix;
				if ( 'color' === $kind ) {
					$classes[] = 'color' === $property ? 'has-text-color' : 'has-background';
				}
				continue;
			}
			if ( 1 === count( $place ) ) {
				$style[ $place[0] ] = $value;
			} else {
				$style[ $place[0] ][ $place[1] ] = $value;
			}
		}

		foreach ( [ 'padding', 'margin' ] as $box ) {
			foreach ( self::SIDES as $side ) {
				$value = $values[ "{$box}-{$side}" ] ?? '';
				// A margin that pulls stays in the CSS for the same reason.
				if ( 'margin' === $box && str_contains( (string) preg_replace( '/var\(--[a-z0-9-]+\)/', '', $value ), '-' ) ) {
					continue;
				}
				if ( self::usable( "{$box}-{$side}", $value ) && self::offered( $supports, [ 'spacing', $box, $side ] ) ) {
					$style['spacing'][ $box ][ $side ] = preg_replace( '/^var\(--wp--preset--spacing--([a-z0-9-]+)\)$/', 'var:preset|spacing|$1', $value );
				}
			}
		}

		return self::borders( $supports, $values, $style, $attrs, $classes );
	}

	/**
	 * The borders and corners of a `style` setting.
	 *
	 * @param array<string, mixed>  $supports What the block type offers.
	 * @param array<string, string> $values   What its element is given.
	 * @param array<string, mixed>  $style    The setting so far.
	 * @param array<mixed>          $attrs    Block settings, which gain the border's preset colour.
	 * @param string[]              $classes  Class names.
	 * @return array<string, mixed>
	 */
	private static function borders( array $supports, array $values, array $style, array &$attrs, array &$classes ): array {
		$sides = [];
		foreach ( self::SIDES as $side ) {
			foreach ( [ 'width', 'style', 'color' ] as $of ) {
				// The style engine drops a bare 0, which the editor keeps.
				$value = $values[ "border-{$side}-{$of}" ] ?? '';
				$value = '0' === $value ? '0px' : $value;
				if ( self::usable( "border-{$side}-{$of}", $value ) && self::offered( $supports, [ 'border', $of ] ) ) {
					$sides[ $side ][ $of ] = $value;
				}
			}
		}
		// The same on every side is one border, as the editor keeps it.
		if ( 4 === count( $sides ) && 1 === count( array_unique( array_map( 'serialize', $sides ) ) ) ) {
			$border = $sides['top'];
			$preset = self::preset( 'border-color', $border['color'] ?? '' );
			if ( null !== $preset ) {
				unset( $border['color'] );
				$attrs['borderColor'] = $preset;
				$classes[]            = 'has-border-color';
				$classes[]            = 'has-' . \_wp_to_kebab_case( $preset ) . '-border-color';
			}
			if ( $border ) {
				$style['border'] = $border;
			}
		} else {
			foreach ( $sides as $side => $line ) {
				if ( isset( $line['color'] ) ) {
					$line['color'] = preg_replace( '/^var\(--wp--preset--color--([a-z0-9-]+)\)$/', 'var:preset|color|$1', $line['color'] );
				}
				$style['border'][ $side ] = $line;
			}
		}

		$corners = [];
		foreach ( self::CORNERS as $corner ) {
			$value = $values[ "radius-{$corner}" ] ?? '';
			if ( self::usable( 'border-radius', $value ) && self::offered( $supports, [ 'border', 'radius' ] ) ) {
				$corners[ $corner ] = $value;
			}
		}
		if ( $corners ) {
			$style['border']['radius'] = 4 === count( $corners ) && 1 === count( array_unique( $corners ) ) ? $corners['topLeft'] : $corners;
		}

		return $style;
	}

	/**
	 * Whether a value can be kept in a setting: it says something of its own, and WordPress lets it
	 * through from a person who cannot post any HTML, or the page could not be saved for them.
	 *
	 * @param string $property Property.
	 * @param string $value    Value.
	 * @return bool
	 */
	private static function usable( string $property, string $value ): bool {
		if ( '' === $value || preg_match( '/^(?:inherit|initial|unset)$/i', $value ) ) {
			return false;
		}
		$property = 'background-image' === $property ? 'background' : $property;

		return '' !== \safecss_filter_attr( "{$property}:{$value}" );
	}

	/**
	 * Whether a shadow stays close to its box: lengths in px, em or rem only, none of three digits,
	 * none of two in em or rem, and none worked out.
	 *
	 * @param string $shadow A `box-shadow` value.
	 * @return bool
	 */
	private static function near( string $shadow ): bool {
		$lengths = (string) preg_replace( '/(?:var|color-mix)(\((?:[^()]++|(?1))*\))|#[0-9a-f]+/i', '', $shadow );

		return 1 !== preg_match( '/\d{3}|\d{2}(?:\.\d+)?r?em|\d(?!\d|\.\d|px|r?em|[\s,]|$)|\(/i', $lengths );
	}

	/**
	 * Whether a block type has a control for a setting.
	 *
	 * @param array<string, mixed> $supports What the block type offers.
	 * @param string[]             $place    Group, setting and, for a box, side.
	 * @return bool
	 */
	private static function offered( array $supports, array $place ): bool {
		[ $group, $setting, $side ] = $place + [
			1 => '',
			2 => '',
		];

		if ( 'border' === $group ) {
			$group = isset( $supports['border'] ) ? 'border' : '__experimentalBorder';
		}
		$found = $supports[ $group ] ?? false;
		if ( '' === $setting || true === $found || ! is_array( $found ) ) {
			return (bool) $found;
		}
		if ( 'color' === $group ) {
			// Text and background are offered unless a block says otherwise, gradients only if it says so.
			return (bool) ( $found[ 'gradient' === $setting ? 'gradients' : $setting ] ?? 'gradient' !== $setting );
		}
		$offered = $found[ $setting ] ?? $found[ '__experimental' . ucfirst( $setting ) ] ?? false;

		if ( '' === $side || ! is_array( $offered ) ) {
			return (bool) $offered;
		}

		// A block names the sides it offers one by one, or in pairs.
		return (bool) array_intersect( [ $side, in_array( $side, [ 'top', 'bottom' ], true ) ? 'vertical' : 'horizontal' ], $offered );
	}

	/**
	 * The name of the theme's preset that a value points at, or null.
	 *
	 * @param string $property Property.
	 * @param string $value    Value.
	 * @return string|null
	 */
	private static function preset( string $property, string $value ): ?string {
		if ( ! isset( self::PRESETS[ $property ] ) ) {
			return null;
		}
		[ , $kind, $path ] = self::PRESETS[ $property ];
		if ( ! preg_match( "/^var\(--wp--preset--{$kind}--([a-z0-9-]+)\)$/", $value, $found ) ) {
			return null;
		}
		foreach ( (array) \wp_get_global_settings( $path ) as $presets ) {
			foreach ( (array) $presets as $preset ) {
				if ( isset( $preset['slug'] ) && \_wp_to_kebab_case( (string) $preset['slug'] ) === $found[1] ) {
					return (string) $preset['slug'];
				}
			}
		}

		return null;
	}

	/**
	 * A gap as the block spacing setting holds it, or null.
	 *
	 * @param string $value The `gap` value.
	 * @return string|array{top: string, left: string}|null
	 */
	private static function gap( string $value ): string|array|null {
		preg_match_all( '/(?:[^\s()]+|(\((?:[^()]++|(?1))*\)))+/', $value, $found );
		$parts = $found[0];
		if ( ! $parts || ! self::usable( 'gap', $value ) ) {
			return null;
		}

		return isset( $parts[1] ) ? [
			'top'  => $parts[0],
			'left' => $parts[1],
		] : $parts[0];
	}

	/**
	 * The shape and width of a picture, which the block keeps beside its `style`.
	 *
	 * @param array<string, string> $values What the picture is given.
	 * @param array<string, mixed>  $attrs  Block settings.
	 * @return array{img: string, figure: string[]} Inline styles of the picture and classes of its figure.
	 */
	private static function picture( array $values, array &$attrs ): array {
		$img    = [];
		$figure = [];
		$ratio  = $values['aspect-ratio'] ?? '';
		if ( self::usable( 'aspect-ratio', $ratio ) && 'auto' !== $ratio ) {
			$attrs['aspectRatio'] = $ratio;
			$img[]                = "aspect-ratio:{$ratio}";
			if ( in_array( $values['object-fit'] ?? '', [ 'cover', 'contain' ], true ) ) {
				$attrs['scale'] = $values['object-fit'];
				$img[]          = "object-fit:{$attrs['scale']}";
			}
		}
		if ( '100%' === ( $values['width'] ?? '' ) && in_array( $values['height'] ?? 'auto', [ 'auto', 'none' ], true ) ) {
			$attrs['width']  = '100%';
			$attrs['height'] = 'auto';
			$img[]           = 'width:100%;height:auto';
			$figure[]        = 'is-resized';
		}

		return [
			'img'    => implode( ';', $img ),
			'figure' => $figure,
		];
	}

	/**
	 * The margins of some inline styles, or everything else.
	 *
	 * @param string $css  Inline styles.
	 * @param bool   $only Whether to keep the margins.
	 * @return string
	 */
	private static function margins( string $css, bool $only ): string {
		return implode( ';', array_filter( explode( ';', $css ), static fn( string $one ): bool => '' !== $one && str_starts_with( $one, 'margin' ) === $only ) );
	}

	/**
	 * The style engine's CSS as the editor writes it in a style attribute.
	 *
	 * @param string $css Declarations.
	 * @return string
	 */
	private static function inline( string $css ): string {
		return rtrim( $css, ';' );
	}

	/**
	 * An opening tag with more class names and inline styles.
	 *
	 * @param string   $tag     The tag as written.
	 * @param string[] $classes Class names to add.
	 * @param string   $css     Inline styles to add.
	 * @return string
	 */
	private static function dressed( string $tag, array $classes, string $css ): string {
		if ( $classes ) {
			$names = implode( ' ', array_unique( $classes ) );
			$tag   = str_contains( $tag, ' class="' )
				? (string) preg_replace( '/ class="[^"]*/', '$0 ' . $names, $tag, 1 )
				: (string) preg_replace( '/^<[a-zA-Z0-9]+/', '$0 class="' . $names . '"', $tag, 1 );
		}
		if ( '' !== $css ) {
			// Last, which also keeps a picture's attributes in the order image() explains.
			$tag = substr( $tag, 0, -1 ) . ' style="' . \esc_attr( $css ) . '">';
		}

		return $tag;
	}
}
