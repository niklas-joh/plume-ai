<?php
/**
 * The looks a designed page can have.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What character a page designed by the AI has, chosen apart from its layout. On screen it is the
 * page's "Look". In code it is a "feel", since a "look" is already one of the ready-made layouts.
 *
 * Each has the words sent to the AI, its two fonts, and what is needed to draw an example of it on
 * the designer's sample page. The example's values are never saved into a page.
 *
 * @since NEXT_VERSION
 */
final class DesignFeels {

	/**
	 * The look that leaves the character to the layout, in the theme's own style.
	 *
	 * @since NEXT_VERSION
	 */
	public const THEME = 'theme';

	/**
	 * Where the example's fonts are. Latin subsets of open fonts, so nothing is fetched from elsewhere.
	 */
	private const FONTS = 'assets/samples/fonts/';

	/**
	 * Every look by its ID. `suits` names the kinds of business it suits, for the AI. `fonts` is
	 * heading then body, by their Google Fonts names. `sample` draws the example: `corners` as the
	 * designer's setting takes it, background and words for each tone in the order plain, soft, strong
	 * and accent, the two font files with the heading's weight, and CSS with `%%SCOPE%%` where the
	 * page's content is named.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{name: string, suits: string, text: string, fonts: string[], sample: array<string, mixed>}>
	 */
	public static function all(): array {
		return [
			self::THEME    => [
				'name'   => \__( 'My theme', 'plume' ),
				'suits'  => '',
				'text'   => '',
				'fonts'  => [],
				'sample' => [],
			],
			'professional' => [
				'name'   => \__( 'Professional', 'plume' ),
				'suits'  => 'accountants, clinics, advisers',
				'text'   => 'Professional: calm, clear and trustworthy, like a good practice or advisory firm. White and a pale neutral, one deep steady colour and dark ink. Firm headings of moderate size in bold, thin quiet lines, small corners of about 6px, even spacing. No decoration, no slang, nothing tilted.',
				'fonts'  => [ 'Public Sans', 'Public Sans' ],
				'sample' => [
					'corners' => 'soft',
					'colours' => [ [ '#ffffff', '#1b2631' ], [ '#eef1f3', '#1b2631' ], [ '#17384f', '#ffffff' ], [ '#2d5a73', '#ffffff' ] ],
					'files'   => [ 'public-sans-700', 'public-sans-400' ],
					'weight'  => 700,
					'css'     => '%%SCOPE%% img{border-radius:6px!important}%%SCOPE%% .wp-block-button__link{border-radius:6px!important}',
				],
			],
			'stylish'      => [
				'name'   => \__( 'Stylish', 'plume' ),
				'suits'  => 'fashion, hotels, interiors',
				'text'   => 'Stylish: a fashion house or a fine hotel. High contrast between thick and thin letters, very large light headlines with one part in italic, small widely spaced capitals for labels. Restrained colour: ivory, near black and one muted, unexpected tone. Hairlines, square corners, a great deal of air, buttons as a thin outline or an underlined word.',
				'fonts'  => [ 'Bodoni Moda', 'Jost' ],
				'sample' => [
					'corners' => 'square',
					'colours' => [ [ '#f4f0e6', '#1b1916' ], [ '#e4ddcd', '#1b1916' ], [ '#1b1916', '#f4f0e6' ], [ '#aeb4a0', '#1b1916' ] ],
					'files'   => [ 'bodoni-moda-400', 'jost-400' ],
					'weight'  => 400,
					'css'     => '%%SCOPE%% :is(h1,h2){font-style:italic;letter-spacing:-0.01em}%%SCOPE%% img{border-radius:0!important}%%SCOPE%% .wp-block-button__link{background:transparent!important;color:inherit!important;border:1px solid currentColor!important;border-radius:0!important;text-transform:uppercase;letter-spacing:0.18em;font-size:13px}',
				],
			],
			'playful'      => [
				'name'   => \__( 'Playful', 'plume' ),
				'suits'  => 'nurseries, toy shops, cafés',
				'text'   => "Playful: a cartoon or a children's book. Fat round letters, bright cheerful colours, thick dark outlines of 3px to 4px around things with a solid offset shadow (box-shadow with no blur), very round corners, circles and blobs drawn with radial-gradient and ::before, a few things tilted by 1 to 3 degrees with transform:rotate(), buttons like fat pills that move a little when pointed at.",
				'fonts'  => [ 'Bagel Fat One', 'Nunito' ],
				'sample' => [
					'corners' => 'round',
					'colours' => [ [ '#fff3d6', '#33190f' ], [ '#bde8ff', '#14264a' ], [ '#5b2a86', '#fff6e0' ], [ '#ff8a65', '#2b0f08' ] ],
					'files'   => [ 'bagel-fat-one-400', 'nunito-400' ],
					'weight'  => 400,
					'css'     => '%%SCOPE%% img{border:4px solid #33190f;border-radius:28px!important;box-shadow:7px 7px 0 #33190f;rotate:-1deg}%%SCOPE%% .wp-block-button__link{border:3px solid #33190f!important;border-radius:999px!important;box-shadow:4px 4px 0 #33190f;font-weight:700}',
				],
			],
			'painted'      => [
				'name'   => \__( 'Painted', 'plume' ),
				'suits'  => 'bakeries, crafts, florists',
				'text'   => 'Painted: made by hand with a brush and watercolour on paper. Warm paper colour and washed, slightly uneven colour laid on in layers with several soft radial-gradients, wobbly edges with uneven border-radius such as 255px 15px 225px 15px / 15px 225px 15px 255px on every shape and picture, brush strokes under headings with ::after, lettering by brush. Nothing perfectly straight, no hard black, no crisp shadow.',
				'fonts'  => [ 'Caveat Brush', 'Karla' ],
				'sample' => [
					'corners' => 'round',
					'colours' => [ [ '#f7efdc', '#3d2b21' ], [ '#efd8a6', '#3d2b21' ], [ '#365870', '#fcf4e3' ], [ '#a3482b', '#fff8ea' ] ],
					'files'   => [ 'caveat-brush-400', 'karla-400' ],
					'weight'  => 400,
					'css'     => '%%SCOPE%% > .wp-block-group{background-image:radial-gradient(ellipse at 12% 20%,rgba(255,255,255,0.28),transparent 55%),radial-gradient(ellipse at 88% 80%,rgba(0,0,0,0.09),transparent 50%)}%%SCOPE%% h2::after{content:"";display:block;width:180px;height:11px;margin:6px auto 0;background:#a3482b;opacity:0.7;border-radius:100% 6px 80% 14px/45% 100% 25% 90%;rotate:-1.5deg}%%SCOPE%% img{border-radius:255px 15px 225px 15px/15px 225px 15px 255px!important}%%SCOPE%% .wp-block-button__link{border-radius:225px 18px 200px 16px/18px 200px 20px 235px!important}',
				],
			],
			'strict'       => [
				'name'   => \__( 'Strict', 'plume' ),
				'suits'  => 'architects, printers, events',
				'text'   => 'Strict: a Swiss timetable. White, black and one single signal colour, used sparingly. One typeface, everything set flush left on a visible grid, thin black lines of 1px to 2px, square corners, figures lined up in columns (font-variant-numeric tabular-nums), small bold labels. No shadows, no gradients, no rounded corners, no decoration at all.',
				'fonts'  => [ 'Archivo', 'Archivo' ],
				'sample' => [
					'corners' => 'square',
					'colours' => [ [ '#ffffff', '#0a0a0a' ], [ '#eeeeee', '#0a0a0a' ], [ '#0a0a0a', '#ffffff' ], [ '#d0021b', '#ffffff' ] ],
					'files'   => [ 'archivo-700', 'archivo-400' ],
					'weight'  => 700,
					'css'     => '%%SCOPE%% > .wp-block-group{border-top:2px solid #0a0a0a;text-align:left}%%SCOPE%% :is(h1,h2,h3,p){text-align:left!important}%%SCOPE%% :is(h1,h2){letter-spacing:-0.025em}%%SCOPE%% img{border-radius:0!important}%%SCOPE%% .wp-block-button__link{border-radius:0!important;font-weight:700}',
				],
			],
			'solid'        => [
				'name'   => \__( 'Solid', 'plume' ),
				'suits'  => 'gyms, breweries, music',
				'text'   => 'Solid: cut from one block of stone. One dark colour family for the whole page in a few close shades, with pale words. Enormous heavy headings, big solid masses that press against each other, square corners, no outlines, no thin lines, no small ornaments. Pictures darkened and drained of colour with filter so that they belong to the block. Silent and heavy.',
				'fonts'  => [ 'Dela Gothic One', 'Archivo' ],
				'sample' => [
					'corners' => 'square',
					'colours' => [ [ '#0f0c0a', '#eadfce' ], [ '#362a21', '#f1e7d8' ], [ '#221b16', '#e6d9c6' ], [ '#513c2c', '#f8eede' ] ],
					'files'   => [ 'dela-gothic-one-400', 'archivo-400' ],
					'weight'  => 400,
					'css'     => '%%SCOPE%% img{border-radius:0!important;filter:grayscale(1) brightness(0.72)}%%SCOPE%% .wp-block-button__link{border-radius:0!important}',
				],
			],
			'colourful'    => [
				'name'   => \__( 'Colourful', 'plume' ),
				'suits'  => 'markets, festivals, food',
				'text'   => 'Colourful: a market on a sunny day. Every part has a colour of its own: strong, saturated and different from its neighbour, with words in a deep shade or white. Use all four colours of the palette at full strength and strong mixes of them, side by side. Flat colour, clean edges, corners of 16px or so, bold friendly headings. No white page, no grey, no outlines, no tilting.',
				'fonts'  => [ 'Bricolage Grotesque', 'Bricolage Grotesque' ],
				'sample' => [
					'corners' => 'soft',
					'colours' => [ [ '#ffc62e', '#321505' ], [ '#ff8db5', '#43061f' ], [ '#1c43b9', '#ffffff' ], [ '#c62f17', '#ffffff' ] ],
					'files'   => [ 'bricolage-grotesque-700', 'bricolage-grotesque-400' ],
					'weight'  => 700,
					'css'     => '%%SCOPE%% img{border-radius:16px!important}%%SCOPE%% .wp-block-button__link{border-radius:16px!important;font-weight:700}',
				],
			],
		];
	}

	/**
	 * The looks that can be asked for.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function ids(): array {
		return array_keys( self::all() );
	}

	/**
	 * What the AI writing a page is told, so that it can name the look that suits the business.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function suggestion_rule(): string {
		$looks = [];
		foreach ( self::all() as $id => $feel ) {
			if ( '' !== $feel['suits'] ) {
				$looks[] = "{$id} ({$feel['suits']})";
			}
		}

		return 'If one of these looks clearly suits the kind of business the page is for, send its name in suggested_feel, otherwise leave that out: ' . implode( ', ', $looks ) . '.';
	}

	/**
	 * The look an AI suggested, when it is one that can be marked.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $sent What the AI sent.
	 * @return string One of ids() other than the theme's own, or ''.
	 */
	public static function suggested( mixed $sent ): string {
		return self::THEME !== $sent && in_array( $sent, self::ids(), true ) ? (string) $sent : '';
	}

	/**
	 * Each look's ID and name, for a list to pick from.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array{feel: string, name: string, picture: string}>
	 */
	public static function choices(): array {
		$choices = [];
		foreach ( self::all() as $id => $feel ) {
			$choices[] = [
				'feel'    => $id,
				'name'    => $feel['name'],
				'picture' => PLUME_URL . "assets/samples/feel-{$id}.webp",
			];
		}

		return $choices;
	}

	/**
	 * A look's fonts by the place they go.
	 *
	 * @since NEXT_VERSION
	 * @param string $id One of ids().
	 * @return array{heading: string, body: string}|array{} None for the theme's own look.
	 */
	public static function fonts( string $id ): array {
		$fonts = self::all()[ $id ]['fonts'] ?? [];

		return $fonts ? array_combine( [ 'heading', 'body' ], $fonts ) : [];
	}

	/**
	 * The colours of a look's example, in the shape the section kits draw with.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array{0: string, 1: string}> $colours Background and words by tone, as in all().
	 * @return array<string, array<string, array>>
	 */
	public static function surfaces( array $colours ): array {
		$colour = static fn( string $hex ): array => [ 'hex' => $hex ];
		$button = static fn( array $pair ): array => [
			'bg'   => $colour( $pair[0] ),
			'text' => $colour( $pair[1] ),
		];

		$surfaces = [];
		foreach ( array_combine( [ 'plain', 'soft', 'strong', 'accent' ], $colours ) as $tone => $pair ) {
			$surfaces[ $tone ] = [
				'bg'     => $colour( $pair[0] ),
				'text'   => $colour( $pair[1] ),
				'link'   => $colour( $pair[1] ),
				// The brand colour's button, or the page's where the section is already dark or coloured.
				'button' => $button( in_array( $tone, [ 'plain', 'soft' ], true ) ? $colours[3] : $colours[0] ),
			];
		}

		return $surfaces;
	}

	/**
	 * The styling of a look's example, for the sample page only.
	 *
	 * @since NEXT_VERSION
	 * @param string $id          One of ids(), not the theme's own.
	 * @param bool   $own_colours Whether the theme's colours stay.
	 * @param bool   $own_fonts   Whether the theme's fonts stay.
	 * @return string CSS.
	 */
	public static function sample_css( string $id, bool $own_colours, bool $own_fonts ): string {
		$sample  = self::all()[ $id ]['sample'];
		$content = 'body :is(.entry-content,.wp-block-post-content)';
		$css     = str_replace( '%%SCOPE%%', $content, $sample['css'] );

		if ( ! $own_colours ) {
			[ $bg, $ink ] = $sample['colours'][0];
			// A section with a tone of its own has its colours written on it, which win.
			$css = "{$content} > .wp-block-group{background-color:{$bg};color:{$ink}}" . $css;
		}
		if ( ! $own_fonts ) {
			foreach ( array_combine( [ 'heading', 'body' ], $sample['files'] ) as $role => $file ) {
				$url  = PLUME_URL . self::FONTS . $file . '.woff2';
				$css .= "@font-face{font-family:plume-sample-{$role};src:url('{$url}') format('woff2');font-display:swap}";
			}
			$css .= "{$content}{font-family:plume-sample-body,system-ui,sans-serif}{$content} :is(h1,h2,h3){font-family:plume-sample-heading,system-ui,sans-serif!important;font-weight:{$sample['weight']}}";
		}

		return $css;
	}
}
