<?php
/**
 * The site's colours by the job they do on a page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Works out, on the server, which theme colours to use for each tone of section.
 *
 * Theme values are untrusted: everything is turned into `#rrggbb` or skipped. A surface is
 * written by theme names only when its background and text stay readable in every style the
 * theme offers, so a later change of style cannot leave words unreadable. The brand colour is
 * always written as a plain value, because styles and themes change it freely.
 *
 * @since 2.7.0
 */
final class ThemeColours {

	/**
	 * Contrast text must reach against its background.
	 *
	 * @since 2.7.0
	 */
	private const READABLE = 4.5;

	/**
	 * Contrast preferred where the theme offers it.
	 *
	 * @since 2.7.0
	 */
	private const COMFORTABLE = 7.0;

	/**
	 * How many CSS variables may point at each other.
	 *
	 * @since 2.7.0
	 */
	private const MAX_VARIABLE_DEPTH = 6;

	/**
	 * Contrast with the page below which a colour is a light tint of it.
	 *
	 * @since NEXT_VERSION
	 */
	public const TINT = 1.25;

	/**
	 * Contrast with the page that a chosen brand colour needs, so that its buttons can be seen.
	 *
	 * @since NEXT_VERSION
	 */
	private const DISTINCT = 3.0;

	/**
	 * Most colours a design is offered.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_CHOICES = 12;

	/**
	 * The name people see for each palette colour, by its kebab-case name.
	 *
	 * @var array<string, string>
	 */
	private array $names = [];

	/**
	 * Theme palette, kebab-case name to `[ 'slug', 'hex' ]`.
	 *
	 * @var array<string, array{slug: string, hex: string}>
	 */
	private array $palette = [];

	/**
	 * What each of the theme's styles makes of those names: kebab-case name to colour value.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $styles = [];

	/**
	 * CSS variable name to raw value.
	 *
	 * @var array<string, mixed>
	 */
	private array $variables = [];

	/**
	 * Page background.
	 *
	 * @var array{hex: string, slug?: string}
	 */
	private array $page;

	/**
	 * Page text.
	 *
	 * @var array{hex: string, slug?: string}
	 */
	private array $ink;

	/**
	 * The four tones of the active theme.
	 *
	 * Each has a `bg`, `text` and `link` colour and a `button` pair. The plain tone is the page
	 * itself: its `bg` is for cards that sit on a toned section.
	 *
	 * @since 2.7.0
	 * @param string $colour Name of a theme colour to use as the brand colour. One the theme no longer
	 *                       has, or that does not stand out from the page, gives the theme's own.
	 * @param bool   $light  Whether no tone may be dark, whatever the theme's own page is.
	 * @return array<string, array{bg: array, text: array, link: array, button: array{bg: array, text: array}}>
	 */
	public static function surfaces( string $colour = '', bool $light = false ): array {
		return ( new self() )->build( $colour, $light );
	}

	/**
	 * Whether the theme draws its pages light on dark.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function dark(): bool {
		return ! self::is_light( self::surfaces()['plain']['bg']['hex'] );
	}

	/**
	 * The colours a design can be given: the theme's own brand colour, and every theme colour that
	 * stands out from the page.
	 *
	 * @since NEXT_VERSION
	 * @return array{own: string, colours: array<int, array{slug: string, name: string, hex: string}>}
	 *         `own` and each `hex` are `#rrggbb`.
	 */
	public static function choices(): array {
		$colours = new self();
		$own     = $colours->build()['accent']['bg']['hex'];
		$offered = [];
		foreach ( $colours->palette as $kebab => $entry ) {
			// One swatch for each shade, and none that repeats the theme's own.
			if ( $own !== $entry['hex'] && self::contrast( $entry['hex'], $colours->page['hex'] ) >= self::DISTINCT ) {
				$offered[ $entry['hex'] ] ??= [
					'slug' => $entry['slug'],
					'name' => $colours->names[ $kebab ] ?? $entry['slug'],
					'hex'  => $entry['hex'],
				];
			}
		}

		return [
			'own'     => $own,
			'colours' => array_slice( array_values( $offered ), 0, self::MAX_CHOICES ),
		];
	}

	/**
	 * A background as it looks on the page, a see-through one blended over it.
	 *
	 * @since NEXT_VERSION
	 * @param string|null $slug  Theme colour name, as in a block's backgroundColor.
	 * @param mixed       $value Otherwise the colour as written in the block.
	 * @param string      $page  The page's colour, as `#rrggbb`.
	 * @return string|null `#rrggbb`, or null when it cannot be worked out.
	 */
	public static function seen( ?string $slug, mixed $value, string $page ): ?string {
		$colours = new self();
		$colours->read_palette();
		if ( null !== $slug ) {
			$value = $colours->variables[ '--wp--preset--color--' . \_wp_to_kebab_case( $slug ) ] ?? null;
		}

		return $colours->hex( $value ) ?? self::blended( $value, $page );
	}

	/**
	 * A see-through `#rrggbbaa` or `rgba()` colour over the page.
	 *
	 * @since NEXT_VERSION
	 * @param mixed  $value The colour.
	 * @param string $page  The page's colour, as `#rrggbb`.
	 * @return string|null Null for anything else.
	 */
	private static function blended( mixed $value, string $page ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 200 ) {
			return null;
		}
		$value = strtolower( trim( $value ) );

		if ( 1 === preg_match( '/^(#[0-9a-f]{6})([0-9a-f]{2})\z/', $value, $match ) ) {
			return self::mix( $page, $match[1], hexdec( $match[2] ) / 255 );
		}
		if ( 1 === preg_match( '/^rgba\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(0?\.\d+|0)\s*\)\z/', $value, $match ) ) {
			[ , $red, $green, $blue ] = array_map( 'intval', $match );
			if ( $red <= 255 && $green <= 255 && $blue <= 255 ) {
				return self::mix( $page, sprintf( '#%02x%02x%02x', $red, $green, $blue ), (float) $match[4] );
			}
		}

		return null;
	}

	/**
	 * Contrast ratio between two `#rrggbb` colours, as WCAG defines it.
	 *
	 * @since 2.7.0
	 * @param string $first  A colour.
	 * @param string $second Another.
	 * @return float 1 to 21.
	 */
	public static function contrast( string $first, string $second ): float {
		$one = self::luminance( $first );
		$two = self::luminance( $second );

		return ( max( $one, $two ) + 0.05 ) / ( min( $one, $two ) + 0.05 );
	}

	/**
	 * Read the theme and choose the colours.
	 *
	 * @since 2.7.0
	 * @param string $colour As for surfaces().
	 * @param bool   $light  As for surfaces().
	 * @return array<string, array<string, array>>
	 */
	private function build( string $colour = '', bool $light = false ): array {
		$theme = $this->theme_values();
		$this->read_palette();
		$this->read_styles();

		$styles     = (array) \wp_get_global_styles( [ 'color' ] );
		$this->page = $this->first_colour(
			[
				$theme['background'],
				\maybe_hash_hex_color( (string) \get_theme_mod( 'background_color', '' ) ),
				$styles['background'] ?? '',
				\maybe_hash_hex_color( (string) \get_background_color() ),
			]
		) ?? $this->named( '#ffffff' );
		$this->ink  = $this->first_colour( [ $theme['text'], $styles['text'] ?? '' ] )
			?? $this->named( self::is_light( $this->page['hex'] ) ? '#222222' : '#f5f5f5' );

		$soft   = $this->soft();
		$strong = $this->strong();
		$chosen = $this->palette[ \_wp_to_kebab_case( $colour ) ] ?? null;
		if ( null === $chosen || self::contrast( $chosen['hex'], $this->page['hex'] ) < self::DISTINCT ) {
			$chosen = $this->accent( $strong );
		}
		$accent = [ 'hex' => $chosen['hex'] ];
		if ( $light ) {
			// The brand colour is the one the theme's own page would give, so it stays the same.
			return $this->light_tones( $accent );
		}

		$plain_button = $this->pair( $accent, $this->on( $accent['hex'] ) );
		$toned_button = $this->pair( $this->page, $this->on( $this->page['hex'] ) );

		$surfaces = [];
		foreach (
			[
				'plain'  => [ $this->page, $plain_button ],
				'soft'   => [ $soft, $plain_button ],
				'strong' => [ $strong, $toned_button ],
				'accent' => [ $accent, $toned_button ],
			] as $tone => [ $background, $button ]
		) {
			$surfaces[ $tone ] = $this->surface( $background, $accent ) + [ 'button' => $button ];
		}

		return $surfaces;
	}

	/**
	 * The four tones with no dark background among them. A dark theme's page colour becomes the
	 * colour of the words.
	 *
	 * @since NEXT_VERSION
	 * @param array{hex: string} $accent The brand colour.
	 * @return array<string, array<string, array>>
	 */
	private function light_tones( array $accent ): array {
		if ( ! self::is_light( $this->page['hex'] ) ) {
			[ $this->page, $this->ink ] = [ $this->named( '#ffffff' ), $this->page ];
		}
		$page = $this->page['hex'];
		$tint = $this->named( self::mix( $page, $accent['hex'], 0.15 ) );
		// The brand colour is a background only where it is light and the dark words stand out on it.
		$band = self::is_light( $accent['hex'] ) && self::contrast( $this->ink['hex'], $accent['hex'] ) >= self::DISTINCT ? $accent : $tint;

		$surfaces = [];
		foreach (
			[
				'plain'  => $this->page,
				'soft'   => $this->soft(),
				'strong' => $tint,
				'accent' => $band,
			] as $tone => $background
		) {
			// A pale brand colour makes a button nobody sees, so the dark colour of the words takes over.
			$fill = min( self::contrast( $accent['hex'], $background['hex'] ), self::contrast( $accent['hex'], $page ) ) >= self::DISTINCT ? $accent : $this->ink;

			$surfaces[ $tone ] = $this->surface( $background, $accent ) + [ 'button' => $this->pair( $fill, $this->on( $fill['hex'] ) ) ];
		}

		return $surfaces;
	}

	/**
	 * Astra, Kadence and GeneratePress keep their colours in their own settings and hand
	 * WordPress only CSS variables. A reader that fails or returns something odd is ignored.
	 *
	 * @since 2.7.0
	 * @return array{background: mixed, text: mixed} The theme's own page colours, when it has them.
	 */
	private function theme_values(): array {
		$found = [
			'background' => '',
			'text'       => '',
		];

		try {
			if ( function_exists( 'astra_get_option' ) ) {
				$stored = \astra_get_option( 'global-color-palette' );
				foreach ( (array) ( $stored['palette'] ?? [] ) as $index => $colour ) {
					$this->variables[ "--ast-global-color-{$index}" ] = $colour;
				}
				$found['text'] = \astra_get_option( 'text-color' );
			}
			if ( function_exists( 'Kadence\kadence' ) ) {
				for ( $index = 1; $index <= 15; $index++ ) {
					$this->variables[ "--global-palette{$index}" ] = \Kadence\kadence()->palette_option( "palette{$index}" );
				}
				$content = \Kadence\kadence()->option( 'content_background' );
				$name    = $content['desktop']['color'] ?? '';
				$font    = \Kadence\kadence()->option( 'base_font' );

				$found['background'] = is_string( $name ) && str_starts_with( $name, 'palette' ) ? "var(--global-{$name})" : $name;
				$name                = $font['color'] ?? '';
				$found['text']       = is_string( $name ) && str_starts_with( $name, 'palette' ) ? "var(--global-{$name})" : $name;
			}
			if ( function_exists( 'generate_get_global_colors' ) ) {
				foreach ( (array) \generate_get_global_colors() as $entry ) {
					if ( is_array( $entry ) && is_string( $entry['slug'] ?? null ) ) {
						$this->variables[ "--{$entry['slug']}" ] = $entry['color'] ?? '';
					}
				}
			}
			if ( function_exists( 'generate_get_option' ) ) {
				$found['background'] = \generate_get_option( 'content_background_color' );
				if ( ! is_string( $found['background'] ) || '' === $found['background'] ) {
					$found['background'] = \generate_get_option( 'background_color' );
				}
				$found['text'] = \generate_get_option( 'text_color' );
			}
		} catch ( \Throwable $error ) {
			\do_action( 'plume_log', 'Page kit could not read the theme colours: ' . $error->getMessage(), 'warning' );
		}

		return $found;
	}

	/**
	 * The theme's and the site's own palette. A colour the site added wins over a theme colour
	 * of the same name, as it does in the stylesheet. WordPress's default palette is left out.
	 *
	 * @since 2.7.0
	 * @return void
	 */
	private function read_palette(): void {
		$settings = (array) \wp_get_global_settings( [ 'color', 'palette' ] );
		$entries  = [];

		foreach ( [ 'theme', 'custom' ] as $origin ) {
			foreach ( (array) ( $settings[ $origin ] ?? [] ) as $entry ) {
				if ( ! is_array( $entry ) || ! is_string( $entry['slug'] ?? null ) || ! is_string( $entry['color'] ?? null ) ) {
					continue;
				}
				$kebab = \_wp_to_kebab_case( $entry['slug'] );
				if ( 1 !== preg_match( '/^[a-z0-9-]+\z/', $kebab ) ) {
					continue;
				}
				$entries[ $kebab ] = $entry;

				$this->variables[ "--wp--preset--color--{$kebab}" ] = $entry['color'];
			}
		}

		foreach ( $entries as $kebab => $entry ) {
			$hex = $this->hex( $entry['color'] );
			// A name with anything unusual in it is never written into a page.
			if ( null !== $hex && 1 === preg_match( '/^[A-Za-z0-9_-]+\z/', $entry['slug'] ) ) {
				$this->palette[ $kebab ] = [
					'slug' => $entry['slug'],
					'hex'  => $hex,
				];
				if ( is_string( $entry['name'] ?? null ) ) {
					$this->names[ $kebab ] = \sanitize_text_field( $entry['name'] );
				}
			}
		}
	}

	/**
	 * The colours each of the theme's style variations gives the palette names.
	 *
	 * @since 2.7.0
	 * @return void
	 */
	private function read_styles(): void {
		foreach ( (array) \WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			$entries = [];
			foreach ( (array) ( $variation['settings']['color']['palette']['theme'] ?? [] ) as $entry ) {
				if ( is_array( $entry ) && is_string( $entry['slug'] ?? null ) ) {
					$entries[ \_wp_to_kebab_case( $entry['slug'] ) ] = $entry['color'] ?? '';
				}
			}
			if ( $entries ) {
				$this->styles[] = $entries;
			}
		}
	}

	/**
	 * Whether two colours may be written by their theme names: both have one, and they stay
	 * readable against each other whichever of the theme's styles is chosen.
	 *
	 * @since 2.7.0
	 * @param array{hex: string, slug?: string} $background A background.
	 * @param array{hex: string, slug?: string} $text       Text on it.
	 * @return bool
	 */
	private function safe_by_name( array $background, array $text ): bool {
		if ( ! isset( $background['slug'], $text['slug'] ) ) {
			return false;
		}

		foreach ( $this->styles as $style ) {
			$pair = [];
			foreach ( [ $background, $text ] as $colour ) {
				$name   = \_wp_to_kebab_case( $colour['slug'] );
				$pair[] = isset( $style[ $name ] ) ? $this->hex( $style[ $name ] ) : $colour['hex'];
			}
			if ( null === $pair[0] || null === $pair[1] || self::contrast( $pair[0], $pair[1] ) < self::READABLE ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A colour value as `#rrggbb`.
	 *
	 * @since 2.7.0
	 * @param mixed $value A hex, rgb(), preset reference or CSS variable.
	 * @param int   $depth How many variables have been followed.
	 * @return string|null Null for anything else, anything see-through included.
	 */
	private function hex( mixed $value, int $depth = 0 ): ?string {
		if ( ! is_string( $value ) || $depth > self::MAX_VARIABLE_DEPTH || strlen( $value ) > 200 ) {
			return null;
		}
		$value = trim( $value );

		if ( 1 === preg_match( '/^var:preset\|color\|([A-Za-z0-9_-]+)\z/', $value, $match ) ) {
			return $this->hex( $this->variables[ '--wp--preset--color--' . \_wp_to_kebab_case( $match[1] ) ] ?? null, $depth + 1 );
		}
		if ( 1 === preg_match( '/^var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,\s*(.+?)\s*)?\)\z/', $value, $match ) ) {
			return $this->hex( $this->variables[ $match[1] ] ?? ( $match[2] ?? null ), $depth + 1 );
		}

		$value = strtolower( $value );
		if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])\z/', $value, $match ) ) {
			return "#{$match[1]}{$match[1]}{$match[2]}{$match[2]}{$match[3]}{$match[3]}";
		}
		if ( 1 === preg_match( '/^(#[0-9a-f]{6})(?:ff)?\z/', $value, $match ) ) {
			return $match[1];
		}
		if ( 1 === preg_match( '/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*1(?:\.0+)?\s*)?\)\z/', $value, $match ) ) {
			[ , $red, $green, $blue ] = array_map( 'intval', $match );
			if ( $red <= 255 && $green <= 255 && $blue <= 255 ) {
				return sprintf( '#%02x%02x%02x', $red, $green, $blue );
			}
		}

		return null;
	}

	/**
	 * The first value that is a colour.
	 *
	 * @since 2.7.0
	 * @param mixed[] $values Values to try in order.
	 * @return array{hex: string, slug?: string}|null
	 */
	private function first_colour( array $values ): ?array {
		foreach ( $values as $value ) {
			$hex = $this->hex( $value );
			if ( null === $hex ) {
				continue;
			}
			// A value that points at a theme colour keeps that name, not another of the same shade.
			if ( 1 === preg_match( '/(?:^var:preset\|color\||--wp--preset--color--)([A-Za-z0-9_-]+)/', (string) $value, $match ) ) {
				$entry = $this->palette[ \_wp_to_kebab_case( $match[1] ) ] ?? null;
				if ( null !== $entry && $entry['hex'] === $hex ) {
					return $entry;
				}
			}

			return $this->named( $hex );
		}

		return null;
	}

	/**
	 * A colour, with its theme name when the palette has that exact shade.
	 *
	 * @since 2.7.0
	 * @param string $hex A colour.
	 * @return array{hex: string, slug?: string}
	 */
	private function named( string $hex ): array {
		foreach ( $this->palette as $entry ) {
			if ( $entry['hex'] === $hex ) {
				return $entry;
			}
		}

		return [ 'hex' => $hex ];
	}

	/**
	 * A light tint of the page background.
	 *
	 * @since 2.7.0
	 * @return array{hex: string, slug?: string}
	 */
	private function soft(): array {
		$page  = $this->page['hex'];
		$tints = array_filter(
			$this->palette,
			fn( array $colour ): bool => $colour['hex'] !== $page
				&& self::contrast( $colour['hex'], $page ) < self::TINT
				&& self::saturation( $colour['hex'] ) < 0.2
				&& self::contrast( $colour['hex'], $this->ink['hex'] ) >= self::READABLE
		);
		usort( $tints, static fn( array $a, array $b ): int => self::contrast( $b['hex'], $page ) <=> self::contrast( $a['hex'], $page ) );

		return $tints[0] ?? $this->named( self::mix( $page, $this->ink['hex'], self::is_light( $page ) ? 0.05 : 0.09 ) );
	}

	/**
	 * The reverse of the page: a dark band on a light site and the other way round.
	 *
	 * @since 2.7.0
	 * @return array{hex: string, slug?: string}
	 */
	private function strong(): array {
		$page  = $this->page['hex'];
		$bands = array_filter( $this->palette, static fn( array $colour ): bool => self::contrast( $colour['hex'], $page ) >= 9 );
		// On a dark site a vivid light colour is the brand colour, not a band to reverse the page with.
		if ( ! self::is_light( $page ) ) {
			$bands = array_filter( $bands, static fn( array $colour ): bool => self::saturation( $colour['hex'] ) <= 0.45 );
		}
		usort( $bands, static fn( array $a, array $b ): int => self::saturation( $b['hex'] ) <=> self::saturation( $a['hex'] ) );

		if ( $bands ) {
			return $bands[0];
		}
		if ( self::contrast( $this->ink['hex'], $page ) >= 9 ) {
			return $this->ink;
		}

		return $this->named( self::is_light( $page ) ? '#1f2933' : '#f1f3f5' );
	}

	/**
	 * The brand colour: the most vivid one that stands out from the page.
	 *
	 * @since 2.7.0
	 * @param array{hex: string, slug?: string} $strong The strong colour, which the accent should differ from.
	 * @return array{hex: string, slug?: string}
	 */
	private function accent( array $strong ): array {
		$page = $this->page['hex'];

		foreach ( [ [ 0.45, 3.0 ], [ 0.35, 1.5 ] ] as [ $saturation, $contrast ] ) {
			$vivid = array_filter(
				$this->palette,
				static fn( array $colour ): bool => $colour['hex'] !== $strong['hex']
					&& self::saturation( $colour['hex'] ) > $saturation
					&& self::contrast( $colour['hex'], $page ) >= $contrast
			);
			usort( $vivid, static fn( array $a, array $b ): int => self::vividness( $b['hex'] ) <=> self::vividness( $a['hex'] ) );
			if ( $vivid ) {
				return $vivid[0];
			}
		}

		return $this->named( self::is_light( $page ) ? '#1f5fbf' : '#9cc2ff' );
	}

	/**
	 * A text colour for a background: a theme colour that reaches 7 to 1, else the best theme
	 * colour that reaches 4.5 to 1, else near black or white.
	 *
	 * @since 2.7.0
	 * @param string $background A colour.
	 * @return array{hex: string, slug?: string}
	 */
	private function on( string $background ): array {
		$score = static fn( array $colour ): float => self::contrast( $colour['hex'], $background );

		$others = array_values( $this->palette );
		usort( $others, static fn( array $a, array $b ): int => $score( $b ) <=> $score( $a ) );
		$candidates = array_merge( [ $this->ink, $this->page ], $others );

		foreach ( $candidates as $colour ) {
			if ( $score( $colour ) >= self::COMFORTABLE ) {
				return $colour;
			}
		}
		usort( $candidates, static fn( array $a, array $b ): int => $score( $b ) <=> $score( $a ) );
		if ( $score( $candidates[0] ) >= self::READABLE ) {
			return $candidates[0];
		}

		foreach ( [ '#ffffff', '#111111' ] as $hex ) {
			if ( self::contrast( $hex, $background ) >= self::READABLE ) {
				return $this->named( $hex );
			}
		}

		// Only a mid grey gets here, and black reads on it.
		return $this->named( '#000000' );
	}

	/**
	 * Background, text and link colour of one tone, all by name or all as plain values.
	 *
	 * A named surface puts its links in the text colour, underlined by the theme: the brand
	 * colour is not safe to rely on once names can change.
	 *
	 * @since 2.7.0
	 * @param array{hex: string, slug?: string} $background The background.
	 * @param array{hex: string}                $accent     The brand colour, used for links where it reads.
	 * @return array{bg: array, text: array, link: array}
	 */
	private function surface( array $background, array $accent ): array {
		$text = $this->on( $background['hex'] );
		if ( $this->safe_by_name( $background, $text ) ) {
			return [
				'bg'   => $background,
				'text' => $text,
				'link' => $text,
			];
		}
		$link = self::contrast( $accent['hex'], $background['hex'] ) >= self::READABLE ? $accent : $text;

		return [
			'bg'   => [ 'hex' => $background['hex'] ],
			'text' => [ 'hex' => $text['hex'] ],
			'link' => [ 'hex' => $link['hex'] ],
		];
	}

	/**
	 * A button's background and label, both by name or both as plain values.
	 *
	 * @since 2.7.0
	 * @param array{hex: string, slug?: string} $background The button.
	 * @param array{hex: string, slug?: string} $text       Its label.
	 * @return array{bg: array, text: array}
	 */
	private function pair( array $background, array $text ): array {
		return $this->safe_by_name( $background, $text )
			? [
				'bg'   => $background,
				'text' => $text,
			]
			: [
				'bg'   => [ 'hex' => $background['hex'] ],
				'text' => [ 'hex' => $text['hex'] ],
			];
	}

	/**
	 * The red, green and blue of a colour.
	 *
	 * @since 2.7.0
	 * @param string $hex A `#rrggbb` colour.
	 * @return int[]
	 */
	private static function channels( string $hex ): array {
		return [ (int) hexdec( substr( $hex, 1, 2 ) ), (int) hexdec( substr( $hex, 3, 2 ) ), (int) hexdec( substr( $hex, 5, 2 ) ) ];
	}

	/**
	 * Relative luminance, as WCAG defines it.
	 *
	 * @since 2.7.0
	 * @param string $hex A colour.
	 * @return float 0 to 1.
	 */
	private static function luminance( string $hex ): float {
		[ $red, $green, $blue ] = array_map(
			static function ( int $channel ): float {
				$share = $channel / 255;
				return $share <= 0.04045 ? $share / 12.92 : ( ( $share + 0.055 ) / 1.055 ) ** 2.4;
			},
			self::channels( $hex )
		);

		return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
	}

	/**
	 * Whether black text reads better than white on a colour.
	 *
	 * @since 2.7.0
	 * @param string $hex A colour.
	 * @return bool
	 */
	private static function is_light( string $hex ): bool {
		return self::contrast( $hex, '#000000' ) > self::contrast( $hex, '#ffffff' );
	}

	/**
	 * How far a colour is from grey.
	 *
	 * @since 2.7.0
	 * @param string $hex A colour.
	 * @return float 0 to 1.
	 */
	private static function saturation( string $hex ): float {
		$channels = self::channels( $hex );
		$highest  = max( $channels );

		return $highest ? ( $highest - min( $channels ) ) / $highest : 0.0;
	}

	/**
	 * Saturation weighted by brightness.
	 *
	 * @since 2.7.0
	 * @param string $hex A colour.
	 * @return float
	 */
	private static function vividness( string $hex ): float {
		return self::saturation( $hex ) * max( self::channels( $hex ) );
	}

	/**
	 * A colour part of the way from one to another.
	 *
	 * @since 2.7.0
	 * @param string $from  Starting colour.
	 * @param string $to    Colour to move towards.
	 * @param float  $share 0 to 1.
	 * @return string
	 */
	private static function mix( string $from, string $to, float $share ): string {
		$mixed = array_map(
			static fn( int $a, int $b ): int => (int) round( $a + ( $b - $a ) * $share ),
			self::channels( $from ),
			self::channels( $to )
		);

		return sprintf( '#%02x%02x%02x', ...$mixed );
	}
}
