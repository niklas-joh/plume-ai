<?php
/**
 * What a design changes about the way a look draws.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A design is a look (`style`) and four adjustments: colour, corners, spacing and headings. An
 * empty adjustment leaves the look as it is. Only these fixed values are ever stored or drawn.
 *
 * @since NEXT_VERSION
 */
final class DesignSettings {

	/**
	 * Values each adjustment can take, besides the empty one. The colour is a theme colour's name.
	 *
	 * @since NEXT_VERSION
	 */
	public const CHOICES = [
		'corners'  => [ 'square', 'soft', 'round' ],
		'spacing'  => [ 'compact', 'roomy' ],
		'headings' => [ 'regular', 'large' ],
	];

	/**
	 * What each look already does for an adjustment that has only two values.
	 *
	 * @since NEXT_VERSION
	 */
	public const OWN = [
		'clear'    => [
			'spacing'  => 'roomy',
			'headings' => 'regular',
		],
		'magazine' => [
			'spacing'  => 'compact',
			'headings' => 'regular',
		],
		'mosaic'   => [
			'spacing'  => 'compact',
			'headings' => 'regular',
		],
		'showcase' => [
			'spacing'  => 'roomy',
			'headings' => 'large',
		],
		'sidebar'  => [
			'spacing'  => 'compact',
			'headings' => 'regular',
		],
		'poster'   => [
			'spacing'  => 'roomy',
			'headings' => 'large',
		],
	];

	/**
	 * A design with every part present and known. Anything else becomes empty, as does a
	 * value the look already has, so that one design is only ever written one way.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $input Any of `style`, `colour`, `corners`, `spacing` and `headings`.
	 * @return array{style: string, colour: string, corners: string, spacing: string, headings: string, background?: string}
	 */
	public static function clean( mixed $input ): array {
		$input = \is_array( $input ) ? $input : [];
		$style = \in_array( $input['style'] ?? '', SectionKit::LOOKS, true ) ? $input['style'] : SectionKit::LOOKS[0];
		$out   = [
			'style'  => $style,
			// Only the form of a name is checked here. Whether the theme has it is asked at every drawing.
			'colour' => \is_string( $input['colour'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,80}\z/', $input['colour'] ) ? $input['colour'] : '',
		];
		foreach ( self::CHOICES as $key => $values ) {
			$value       = $input[ $key ] ?? '';
			$out[ $key ] = \in_array( $value, $values, true ) && ( self::OWN[ $style ][ $key ] ?? '' ) !== $value ? $value : '';
		}

		// Set only when asked for, so that every other design stays as it was.
		if ( self::light( $input ) ) {
			$out['background'] = 'light';
		}

		return $out;
	}

	/**
	 * Whether a design was asked to have no dark background.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $design Design, list entry, or tool arguments.
	 * @return bool
	 */
	public static function light( array $design ): bool {
		return 'light' === ( $design['background'] ?? '' );
	}
}
