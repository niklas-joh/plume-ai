<?php
/**
 * The safety check for the styling an AI writes.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rebuilds CSS from the parts of it that are allowed. Nothing is passed through as written: a rule or
 * declaration that is not understood is dropped. What comes out can only style the section it is on,
 * loads nothing, holds no words of its own and takes its colours from the page's palette.
 *
 * The form is the one WordPress keeps in a block's own CSS: declarations for the block, then rules
 * such as `& .pl-title{...}`. WordPress splits that text on `&`, so each selector gets its own rule.
 *
 * @since NEXT_VERSION
 */
final class DesignCss {

	/**
	 * Longest input read for one block and screen size.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_LENGTH = 6000;

	private const PROPERTIES = '/^(?:align-(?:content|items|self)|aspect-ratio|background(?:-(?:clip|color|image|position|repeat|size))?|-webkit-background-clip|border(?:-(?:top|right|bottom|left))?(?:-(?:color|style|width))?|border(?:-(?:top|bottom)-(?:left|right))?-radius|bottom|box-shadow|color|column-(?:count|gap)|columns|content|counter-(?:increment|reset)|display|filter|flex(?:-(?:basis|direction|grow|shrink|wrap))?|font-(?:family|size|stretch|style|variant-numeric|weight)|gap|grid-(?:area|auto-flow|auto-rows|column|row|template-columns|template-rows)|height|inset|isolation|justify-(?:content|items|self)|left|letter-spacing|line-height|list-style(?:-type)?|margin(?:-(?:top|right|bottom|left|inline|block))?|-?(?:webkit-)?mask-image|max-(?:height|width)|min-(?:height|width)|mix-blend-mode|object-(?:fit|position)|opacity|order|outline(?:-offset)?|overflow(?:-[xy]|-wrap)?|padding(?:-(?:top|right|bottom|left|inline|block))?|place-(?:content|items)|position|right|row-gap|text-(?:align|decoration(?:-(?:color|line|style|thickness))?|indent|transform|underline-offset|wrap)|top|transform(?:-origin)?|transition|vertical-align|white-space|width|word-(?:break|spacing)|z-index)$/';

	private const FUNCTIONS = [ 'var', 'calc', 'clamp', 'min', 'max', 'minmax', 'repeat', 'fit-content', 'rotate', 'translate', 'translatex', 'translatey', 'scale', 'skew', 'linear-gradient', 'radial-gradient', 'conic-gradient', 'repeating-linear-gradient', 'color-mix', 'blur', 'brightness', 'contrast', 'grayscale', 'saturate', 'counter' ];

	private const KEYWORDS = 'absolute all anywhere at auto auto-fill auto-fit back background-color balance baseline block bold bolder border-box both bottom break-all break-word capitalize center circle clip closest-corner closest-side color column column-reverse condensed contain content-box contents cover currentcolor darken dashed decimal decimal-leading-zero dense difference disc dotted double ease ease-in ease-in-out ease-out ellipse end expanded farthest-corner farthest-side fit-content flex flex-end flex-start grid hidden in inherit initial inline inline-block inline-flex inline-grid inside isolate italic left lighten lighter linear lining-nums lowercase max-content medium middle min-content monospace multiply no-repeat none normal nowrap oklab oldstyle-nums opacity outside over overlay padding-box pretty relative repeat repeat-x repeat-y right row row-reverse sans-serif screen scroll semi-condensed semi-expanded serif small-caps soft-light solid space-around space-between space-evenly span square srgb start static stretch sub super tabular-nums text thick thin to top transform transparent ultra-condensed underline unset uppercase visible white black wrap wrap-reverse';

	private const SIMPLE = '(?:\*|h[1-6]|p|a|img|ul|ol|li|strong|em|figure|figcaption|blockquote|cite|details|summary|table|tbody|tr|th|td|div|span|mark)?(?:\.(?:pl|wp-block|wp-element)[a-z0-9_-]*|\[open\]|:(?:hover|focus|focus-visible|focus-within|first-child|last-child|first-of-type|last-of-type|nth-child\((?:odd|even|[0-9n+ -]{1,10})\)|nth-of-type\((?:odd|even|[0-9n+ -]{1,10})\)))*(?:::(?:before|after|marker|first-line|first-letter))?';

	/**
	 * The allowed part of some CSS, or '' when none of it is.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $css What the AI wrote for one block and screen size.
	 * @return string
	 */
	public static function clean( mixed $css ): string {
		if ( ! is_string( $css ) ) {
			return '';
		}
		// Comments go, and so does any at-rule with what it holds.
		$css = (string) preg_replace( [ '#/\*.*?\*/#s', '/@[^{};]*(?:\{(?:[^{}]|\{[^{}]*\})*\}|;)/' ], '', substr( $css, 0, self::MAX_LENGTH ) );

		$rules = [];
		preg_match_all( '/&([^{};]*)\{([^{}]*)\}/', $css, $found, PREG_SET_ORDER );
		foreach ( $found as [ , $selectors, $body ] ) {
			$declarations = self::declarations( $body );
			if ( '' === $declarations ) {
				continue;
			}
			foreach ( explode( ',', $selectors ) as $index => $selector ) {
				$selector = $index ? (string) preg_replace( '/^\s*&/', '', $selector ) : $selector;
				// A selector after a comma that names no `&` reaches inside the section.
				if ( $index && ltrim( $selector ) === $selector ) {
					$selector = ' ' . $selector;
				}
				$selector = self::selector( rtrim( $selector ) );
				if ( null !== $selector ) {
					$rules[] = '&' . $selector . '{' . $declarations . '}';
				}
			}
		}

		// What is left outside the rules is the block's own. Anything with a brace or `&` is not.
		$rest = (string) preg_replace( '/&[^{};]*\{[^{}]*\}/', ';', $css );
		$rest = (string) preg_replace( '/[^;{}]*\{(?:[^{}]|\{[^{}]*\})*\}/', ';', $rest );

		return self::declarations( $rest ) . implode( '', $rules );
	}

	/**
	 * Several pieces of checked CSS as one. A block's own declarations have to come before its first
	 * rule, or WordPress reads them as part of the rule above them.
	 *
	 * @since NEXT_VERSION
	 * @param string ...$pieces CSS from clean(), or of the same form. A later piece wins.
	 * @return string
	 */
	public static function join( string ...$pieces ): string {
		$own   = '';
		$rules = '';
		foreach ( $pieces as $piece ) {
			$at     = strpos( $piece, '&' );
			$own   .= false === $at ? $piece : substr( $piece, 0, $at );
			$rules .= false === $at ? '' : substr( $piece, $at );
		}

		return $own . $rules;
	}

	/**
	 * A selector that stays inside the section, or null.
	 *
	 * @param string $selector What follows `&`.
	 * @return string|null
	 */
	private static function selector( string $selector ): ?string {
		$selector = (string) preg_replace( '/\s+/', ' ', $selector );
		$simple   = self::SIMPLE;
		// Every step after the first names something. The first one goes down or stays: a sibling
		// of the section is not part of it.
		$step    = '(?=[a-z*.:\[])' . $simple;
		$pattern = '/^' . $simple . '(?:(?: ?> ?| )' . $step . '(?:(?: ?[>+~] ?| )' . $step . ')*)?$/D';

		return strlen( $selector ) <= 200 && 1 === preg_match( $pattern, $selector ) ? $selector : null;
	}

	/**
	 * The allowed declarations of a list, each ending in a semicolon.
	 *
	 * @param string $body Declarations separated by semicolons.
	 * @return string
	 */
	private static function declarations( string $body ): string {
		$allowed = '';
		foreach ( explode( ';', $body ) as $declaration ) {
			$parts = explode( ':', $declaration, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$property = strtolower( trim( $parts[0] ) );
			$value    = trim( $parts[1] );
			if ( 1 === preg_match( self::PROPERTIES, $property ) && self::is_value( $property, $value ) ) {
				$allowed .= $property . ':' . $value . ';';
			}
		}

		return $allowed;
	}

	/**
	 * Whether a value holds only what is allowed.
	 *
	 * @param string $property Property.
	 * @param string $value    Value.
	 * @return bool
	 */
	private static function is_value( string $property, string $value ): bool {
		if ( '' === $value || strlen( $value ) > 300 ) {
			return false;
		}
		// Words on the page are the person's: `content` may only hold a mark or a number.
		if ( 'content' === $property ) {
			return 1 === preg_match( '/^(?:(["\'])[^\p{L}\p{N}"\'\\\\<>&{}]{0,3}\1|counter\([a-z-]+(?:,\s*decimal(?:-leading-zero)?)?\))$/Du', $value );
		}
		// The page keeps the person's words in view, and fixed or stuck parts could cover the site.
		if ( ( 'display' === $property && 'none' === $value ) || ( 'position' === $property && ! in_array( $value, [ 'relative', 'absolute', 'static' ], true ) ) ) {
			return false;
		}

		// Colours and fonts come from the page's palette and the theme's fonts, by name.
		$value = (string) preg_replace( '/var\(--(?:pl-[a-z-]+|wp--preset--(?:font-family|font-size|spacing)--[a-z0-9-]+)\)/i', ' 0 ', $value );
		if ( 1 === preg_match( '/var\(|[^a-z0-9\s\-_.,%()\/*+]/i', $value ) ) {
			return false;
		}

		static $keywords = null;
		$keywords      ??= array_flip( explode( ' ', self::KEYWORDS ) );

		preg_match_all( '/(-?(?:\d*\.)?\d+(?:px|rem|em|%|vw|vh|svh|dvh|vmin|vmax|ch|ex|lh|fr|deg|turn|ms|s)?)|([a-z][a-z0-9-]*)(\s*\()?/i', $value, $tokens, PREG_SET_ORDER );
		foreach ( $tokens as $token ) {
			$word = strtolower( $token[2] ?? '' );
			if ( '' === $word ) {
				continue;
			}
			if ( isset( $token[3] ) ? ! in_array( $word, self::FUNCTIONS, true ) : ! isset( $keywords[ $word ] ) ) {
				return false;
			}
		}

		return true;
	}
}
