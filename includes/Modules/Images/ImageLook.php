<?php
/**
 * Site Look for generated images: presets, storage, theme palette and prompt composition.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Images;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site Look is one house style the server writes into every image prompt.
 *
 * Each preset is kept as three separate parts (medium, look and what to avoid)
 * so that a keyword-style source can reuse them later (#1166). The parts are
 * Plume's own wording.
 *
 * Style is composed by ImageLook before this call; see #1166 before adding provider-specific style code.
 *
 * @since 2.4.0
 */
final class ImageLook {

	/**
	 * Option holding the chosen Look: `{ preset: string, use_palette: bool }`.
	 *
	 * @since 2.4.0
	 */
	public const OPTION = 'plume_image_look';

	/**
	 * Most theme colours named in a prompt.
	 *
	 * @since 2.4.0
	 */
	public const MAX_PALETTE_COLOURS = 5;

	/**
	 * Longest colour name kept, in characters, so a long name cannot swell the prompt.
	 *
	 * @since 2.4.0
	 */
	public const MAX_COLOUR_NAME_LENGTH = 40;

	/**
	 * Maximum characters appended by compose() in the worst case (longest preset passage +
	 * five full-length palette entries). ImagesModule::PROMPT_MAX_LENGTH leaves at least this
	 * much room under 4,000 characters, a cautious ceiling for any image provider.
	 *
	 * @since 2.4.0
	 */
	public const MAX_LOOK_SUFFIX_LENGTH = 600;

	/**
	 * Closing instruction appended to every composed prompt.
	 *
	 * @since 2.4.0
	 */
	public const PROMPT_NO_TEXT_INSTRUCTION = 'No text, letters, logos or watermarks.';

	/**
	 * How the theme colours are offered to a preset that needs its own wording, such as one
	 * whose colour rule leaves no room for a palette of up to five colours. Every other preset
	 * is offered the whole palette.
	 *
	 * @since NEXT_VERSION
	 * @var array<string, string>
	 */
	private const PALETTE_SENTENCES = [
		'photo'     => 'Lean the colour grading towards %s.',
		'risograph' => 'Choose the two or three ink colours from %s.',
		'line-art'  => 'Colour the ink lines with one or two of the darker colours from %s.',
		'duotone'   => 'Base the two colours, one dark and one light, on %s.',
	];

	/**
	 * Untranslated preset parts, in display order.
	 *
	 * Labels are added in presets() so each stays extractable for translation.
	 *
	 * @since 2.4.0
	 * @var array<string, array{medium: string, look: string, avoid: string}>
	 */
	private const PRESETS = [
		'photo'        => [
			'medium' => 'documentary-style photograph',
			'look'   => 'Natural light, true-to-life colour and texture, a realistic lens with a shallow depth of field, and a calm, uncluttered composition.',
			'avoid'  => 'illustration, painted or drawn effects, cartoon features, heavy filters',
		],
		'editorial'    => [
			'medium' => 'editorial illustration',
			'look'   => 'Bold, simplified shapes with confident outlines, a small set of flat and softly textured colours, and one clear idea told through a visual metaphor.',
			'avoid'  => 'photographic detail, clutter, glossy 3D rendering',
		],
		'flat-vector'  => [
			'medium' => 'flat vector illustration',
			'look'   => 'Clean geometric shapes, solid fills without gradients, even line weights and plenty of empty space around the subject.',
			'avoid'  => 'texture, shading, photographic detail, deep perspective',
		],
		'isometric-3d' => [
			'medium' => 'isometric 3D illustration',
			'look'   => 'A small scene seen from above at a fixed isometric angle, with smooth matte surfaces, soft even studio light and gentle shadows.',
			'avoid'  => 'vanishing-point perspective, photographic realism, harsh shadows',
		],
		'watercolour'  => [
			'medium' => 'watercolour illustration',
			'look'   => 'Loose, translucent washes that bleed softly into each other, visible paper grain, light pencil marks and some white paper left showing.',
			'avoid'  => 'hard digital edges, flat solid fills, photographic detail',
		],
		'risograph'    => [
			'medium' => 'risograph print',
			'look'   => 'Two or three bold ink colours layered with slight misregistration, a coarse grain and halftone texture, and simple shapes on off-white paper.',
			'avoid'  => 'smooth gradients, photographic detail, glossy finishes',
		],
		'line-art'     => [
			'medium' => 'line art drawing',
			'look'   => 'Clean, continuous ink lines of an even weight on a plain light background, with all detail shown through line alone.',
			'avoid'  => 'shading, colour fills, gradients, texture',
		],
		'duotone'      => [
			'medium' => 'duotone image',
			'look'   => 'A strong photograph or illustration printed in just two colours, one dark and one light, with high contrast and clear shapes.',
			'avoid'  => 'full colour, more than two tones, soft low-contrast detail',
		],
	];

	/**
	 * The presets with translated labels, in display order.
	 *
	 * @since 2.4.0
	 * @return array<string, array{label: string, medium: string, look: string, avoid: string}>
	 */
	public static function presets(): array {
		$labels = [
			'photo'        => __( 'Photo', 'plume' ),
			'editorial'    => __( 'Editorial illustration', 'plume' ),
			'flat-vector'  => __( 'Flat vector', 'plume' ),
			'isometric-3d' => __( 'Isometric 3D', 'plume' ),
			'watercolour'  => __( 'Watercolour', 'plume' ),
			'risograph'    => __( 'Risograph', 'plume' ),
			'line-art'     => __( 'Line art', 'plume' ),
			'duotone'      => __( 'Duotone', 'plume' ),
		];

		$presets = [];
		foreach ( self::PRESETS as $slug => $parts ) {
			$presets[ $slug ] = [ 'label' => $labels[ $slug ] ] + $parts;
		}
		return $presets;
	}

	/**
	 * The preset slugs in display order.
	 *
	 * Calls no translation function, so route registration can use it.
	 *
	 * @since 2.4.0
	 * @return list<string>
	 */
	public static function slugs(): array {
		return array_keys( self::PRESETS );
	}

	/**
	 * The English style passage for a preset.
	 *
	 * @since 2.4.0
	 * @param string $slug Preset slug.
	 * @return string The passage, or '' for an unknown slug or ''.
	 */
	public static function passage( string $slug ): string {
		if ( ! isset( self::PRESETS[ $slug ] ) ) {
			return '';
		}
		$parts = self::PRESETS[ $slug ];
		return ucfirst( $parts['medium'] ) . '. ' . $parts['look'] . ' Avoid ' . $parts['avoid'] . '.';
	}

	/**
	 * Write the Look into a prompt.
	 *
	 * With no preset (or an unknown one) the prompt is returned unchanged. A Look
	 * missing either key is treated as having no preset and not using the palette,
	 * so a caller passing a partial array cannot cause a TypeError.
	 *
	 * @since 2.4.0
	 * @param string                                     $prompt  The user's prompt.
	 * @param array{preset?: string, use_palette?: bool} $look    The site Look.
	 * @param list<array{name: string, hex: string}>     $palette Theme colours to name.
	 * @return string
	 */
	public static function compose( string $prompt, array $look, array $palette ): string {
		$preset  = $look['preset'] ?? '';
		$passage = self::passage( $preset );
		if ( '' === $passage ) {
			return $prompt;
		}

		$out = $prompt . "\n\nStyle: " . $passage . "\n";

		if ( ! empty( $look['use_palette'] ) && ! empty( $palette ) ) {
			$colours = implode(
				', ',
				array_map(
					static fn( array $colour ): string => $colour['name'] . ' (' . $colour['hex'] . ')',
					$palette
				)
			);
			$out    .= 'Colours: ' . sprintf( self::PALETTE_SENTENCES[ $preset ] ?? 'Use a palette led by %s.', $colours ) . "\n";
		}

		return $out . self::PROMPT_NO_TEXT_INSTRUCTION;
	}

	/**
	 * Up to five colours from the active theme's palette.
	 *
	 * The theme's own origin is used, else the custom one; WordPress's core
	 * default palette says nothing about the site, so it is never used. Only plain
	 * 3 or 6 digit hex values are kept (not var(), rgb() or alpha hex), and a
	 * colour already taken in another letter case is skipped.
	 *
	 * @since 2.4.0
	 * @return list<array{name: string, hex: string}>
	 */
	public static function palette(): array {
		$origins = (array) \wp_get_global_settings( [ 'color', 'palette' ] );
		$source  = [];
		foreach ( [ 'theme', 'custom' ] as $origin ) {
			if ( ! empty( $origins[ $origin ] ) && is_array( $origins[ $origin ] ) ) {
				$source = $origins[ $origin ];
				break;
			}
		}

		$palette = [];
		$seen    = [];
		foreach ( $source as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['color'] ?? null ) ) {
				continue;
			}
			$hex = strtolower( trim( $entry['color'] ) );
			if ( ! preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/', $hex ) || isset( $seen[ $hex ] ) ) {
				continue;
			}
			$seen[ $hex ] = true;

			$name = '';
			foreach ( [ 'name', 'slug' ] as $field ) {
				if ( '' === $name && is_string( $entry[ $field ] ?? null ) ) {
					$name = \sanitize_text_field( $entry[ $field ] );
				}
			}
			if ( '' === $name ) {
				$name = $hex;
			}

			$palette[] = [
				'name' => mb_substr( $name, 0, self::MAX_COLOUR_NAME_LENGTH ),
				'hex'  => $hex,
			];
			if ( count( $palette ) >= self::MAX_PALETTE_COLOURS ) {
				break;
			}
		}
		return $palette;
	}

	/**
	 * The saved site Look, normalised.
	 *
	 * @since 2.4.0
	 * @return array{preset: string, use_palette: bool} No Look (an empty preset) and the
	 *                                                    palette on by default.
	 */
	public static function get(): array {
		$stored = \get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$preset = is_string( $stored['preset'] ?? null ) ? $stored['preset'] : '';

		return [
			'preset'      => in_array( $preset, self::slugs(), true ) ? $preset : '',
			'use_palette' => (bool) ( $stored['use_palette'] ?? true ),
		];
	}

	/**
	 * Save the site Look.
	 *
	 * @since 2.4.0
	 * @param string $preset      Preset slug, or '' for no Look.
	 * @param bool   $use_palette Whether to name the theme colours in the prompt.
	 * @return array{preset: string, use_palette: bool} The Look as stored.
	 */
	public static function save( string $preset, bool $use_palette ): array {
		$look = [
			'preset'      => in_array( $preset, self::slugs(), true ) ? $preset : '',
			'use_palette' => $use_palette,
		];
		// Not autoloaded: only the Images screen and generate requests read it.
		\update_option( self::OPTION, $look, false );
		return $look;
	}

	/**
	 * Write the saved site Look into a prompt.
	 *
	 * The theme palette is only read when a Look is set and uses it.
	 *
	 * @since 2.4.0
	 * @param string $prompt The user's prompt.
	 * @return string
	 */
	public static function compose_for_site( string $prompt ): string {
		$look = self::get();
		return self::compose( $prompt, $look, $look['use_palette'] && '' !== $look['preset'] ? self::palette() : [] );
	}

	/**
	 * Everything the Images screen needs to show and change the Look.
	 *
	 * The palette is always read and returned — it drives the swatch list regardless
	 * of whether a Look preset is active.
	 *
	 * @since 2.4.0
	 * @param bool $can_change      Whether the current user may change the site Look.
	 * @param bool $plume_pictures  Whether pictures are made with Plume credits, whose AI cannot draw Duotone.
	 * @return array{look: array{preset: string, use_palette: bool}, presets: list<array{slug: string, label: string}>, palette: list<array{name: string, hex: string}>, canChange: bool}
	 */
	public static function for_screen( bool $can_change, bool $plume_pictures = false ): array {
		$look    = self::get();
		$presets = [];
		foreach ( self::presets() as $slug => $preset ) {
			// A saved Look stays in the list, or the screen could not name it.
			if ( $plume_pictures && 'duotone' === $slug && $slug !== $look['preset'] ) {
				continue;
			}
			$presets[] = [
				'slug'  => $slug,
				'label' => $preset['label'],
			];
		}

		return [
			'look'      => $look,
			'presets'   => $presets,
			'palette'   => self::palette(),
			'canChange' => $can_change,
		];
	}
}
