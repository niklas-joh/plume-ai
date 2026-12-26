<?php
/**
 * Tests for the site Look: presets, option, palette and prompt composition.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ImageLook;
use Plume\Modules\Images\ImagesModule;

/**
 * The Look is a house style the server writes into every image prompt.
 */
class ImageLookTest extends TestCase {

	private const PALETTE = [
		[
			'name' => 'Navy',
			'hex'  => '#1e3a5f',
		],
		[
			'name' => 'Sand',
			'hex'  => '#e9dcc3',
		],
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_presets_have_eight_slugs_in_order_with_all_parts(): void {
		$this->assertSame( [ 'photo', 'editorial', 'flat-vector', 'isometric-3d', 'watercolour', 'risograph', 'line-art', 'duotone' ], ImageLook::slugs() );
		foreach ( ImageLook::presets() as $preset ) {
			foreach ( [ 'label', 'medium', 'look', 'avoid' ] as $part ) {
				$this->assertNotSame( '', $preset[ $part ] );
			}
		}
		$this->assertSame( 'Editorial illustration', ImageLook::presets()['editorial']['label'] );
	}

	public function test_slugs_and_passages_need_no_translation_functions(): void {
		// Without the '__' stub, a call to __() would be an undefined function.
		Monkey\tearDown();
		Monkey\setUp();
		$this->assertCount( 8, ImageLook::slugs() );
		$this->assertNotSame( '', ImageLook::passage( 'photo' ) );
		$this->assertNotSame( '', ImageLook::compose( 'x', [ 'preset' => 'photo', 'use_palette' => true ], self::PALETTE ) );
	}

	public function test_passage_is_three_plain_sentences(): void {
		$this->assertSame(
			'Watercolour illustration. Loose, translucent washes that bleed softly into each other, visible paper grain, light pencil marks and some white paper left showing. Avoid hard digital edges, flat solid fills, photographic detail.',
			ImageLook::passage( 'watercolour' )
		);
		$this->assertSame( '', ImageLook::passage( 'oil-painting' ) );
		$this->assertSame( '', ImageLook::passage( '' ) );
	}

	public function test_no_look_sends_the_prompt_unchanged(): void {
		$this->assertSame( 'a lighthouse at dusk', ImageLook::compose( 'a lighthouse at dusk', [ 'preset' => '', 'use_palette' => true ], self::PALETTE ) );
		$this->assertSame( 'a lighthouse at dusk', ImageLook::compose( 'a lighthouse at dusk', [ 'preset' => 'bogus', 'use_palette' => true ], self::PALETTE ) );
	}

	public function test_look_missing_the_preset_key_sends_the_prompt_unchanged(): void {
		$this->assertSame( 'a lighthouse at dusk', ImageLook::compose( 'a lighthouse at dusk', [], self::PALETTE ) );
		$this->assertSame( 'a lighthouse at dusk', ImageLook::compose( 'a lighthouse at dusk', [ 'use_palette' => true ], self::PALETTE ) );
	}

	public function test_look_missing_the_use_palette_key_skips_the_colours_line(): void {
		$out = ImageLook::compose( 'x', [ 'preset' => 'flat-vector' ], self::PALETTE );
		$this->assertStringContainsString( 'Style: ' . ImageLook::passage( 'flat-vector' ), $out );
		$this->assertStringNotContainsString( 'Colours:', $out );
	}

	public function test_look_without_palette(): void {
		$this->assertSame(
			"a lighthouse at dusk\n\nStyle: " . ImageLook::passage( 'watercolour' ) . "\nNo text, letters, logos or watermarks.",
			ImageLook::compose( 'a lighthouse at dusk', [ 'preset' => 'watercolour', 'use_palette' => false ], self::PALETTE )
		);
	}

	public function test_look_with_palette_names_the_colours(): void {
		$out = ImageLook::compose( 'x', [ 'preset' => 'flat-vector', 'use_palette' => true ], self::PALETTE );
		$this->assertStringContainsString( "\nColours: Use a palette led by Navy (#1e3a5f), Sand (#e9dcc3).\nNo text", $out );
	}

	public function test_photo_leans_the_grading_instead(): void {
		$out = ImageLook::compose( 'x', [ 'preset' => 'photo', 'use_palette' => true ], self::PALETTE );
		$this->assertStringContainsString( 'Colours: Lean the colour grading towards Navy (#1e3a5f), Sand (#e9dcc3).', $out );
	}

	/**
	 * A Look that allows only a few colours, or no fills, must not be offered a full palette.
	 *
	 * @dataProvider limited_colour_looks
	 */
	public function test_limited_colour_looks_ask_for_no_more_colours_than_they_allow( string $preset, string $expected ): void {
		$out = ImageLook::compose( 'x', [ 'preset' => $preset, 'use_palette' => true ], self::PALETTE );
		$this->assertStringContainsString( "\nColours: {$expected}\nNo text", $out );
	}

	public static function limited_colour_looks(): array {
		return [
			'risograph' => [ 'risograph', 'Choose the two or three ink colours from Navy (#1e3a5f), Sand (#e9dcc3).' ],
			'line art'  => [ 'line-art', 'Colour the ink lines with one or two of the darker colours from Navy (#1e3a5f), Sand (#e9dcc3).' ],
			'duotone'   => [ 'duotone', 'Base the two colours, one dark and one light, on Navy (#1e3a5f), Sand (#e9dcc3).' ],
		];
	}

	public function test_empty_palette_skips_the_colours_line(): void {
		$this->assertStringNotContainsString( 'Colours:', ImageLook::compose( 'x', [ 'preset' => 'duotone', 'use_palette' => true ], [] ) );
	}

	public function test_compose_worst_case_stays_within_provider_limit(): void {
		// Every preset with a max-length prompt and five full-length palette entries must
		// fit within DALL-E 3's 4,000-char cap, which is what PROMPT_MAX_LENGTH targets.
		$max_palette = [];
		foreach ( range( 1, ImageLook::MAX_PALETTE_COLOURS ) as $i ) {
			$max_palette[] = [
				'name' => str_repeat( 'a', ImageLook::MAX_COLOUR_NAME_LENGTH ),
				'hex'  => '#' . str_repeat( (string) $i, 6 ),
			];
		}

		foreach ( ImageLook::slugs() as $slug ) {
			$composed = ImageLook::compose(
				str_repeat( 'a', ImagesModule::PROMPT_MAX_LENGTH ),
				[ 'preset' => $slug, 'use_palette' => true ],
				$max_palette
			);
			$this->assertLessThanOrEqual(
				4000,
				strlen( $composed ),
				"Composed prompt for preset '{$slug}' exceeds the 4,000-char provider limit."
			);
		}
	}

	// ── palette ──────────────────────────────────────────────────────────────

	/**
	 * Stub the theme's global colour settings.
	 *
	 * @param array<string, mixed> $palette Origins keyed by theme, custom and default.
	 */
	private function with_palette( array $palette ): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_get_global_settings' )->justReturn( $palette );
	}

	public function test_palette_prefers_the_theme_origin(): void {
		$this->with_palette(
			[
				'theme'  => [ [ 'name' => 'Navy', 'color' => '#1E3A5F' ] ],
				'custom' => [ [ 'name' => 'Red', 'color' => '#f00' ] ],
			]
		);
		$this->assertSame( [ [ 'name' => 'Navy', 'hex' => '#1e3a5f' ] ], ImageLook::palette() );
	}

	public function test_palette_falls_back_to_custom_then_none(): void {
		$this->with_palette(
			[
				'theme'  => [],
				'custom' => [ [ 'name' => 'Red', 'color' => '#f00' ] ],
			]
		);
		$this->assertSame( [ [ 'name' => 'Red', 'hex' => '#f00' ] ], ImageLook::palette() );

		$this->with_palette(
			[
				'theme'   => [],
				'custom'  => [],
				'default' => [ [ 'name' => 'Black', 'color' => '#000' ] ],
			]
		);
		$this->assertSame( [], ImageLook::palette() );
	}

	public function test_palette_of_a_classic_theme_without_origins_is_empty(): void {
		$this->with_palette( [] );
		$this->assertSame( [], ImageLook::palette() );
	}

	public function test_palette_skips_odd_values_and_fills_missing_names(): void {
		$this->with_palette(
			[
				'theme' => [
					[ 'color' => 'var(--x)', 'name' => 'A' ],
					[ 'color' => 'rgb(0,0,0)', 'name' => 'B' ],
					[ 'color' => '#abcd', 'name' => 'C' ],
					[ 'color' => '#ABC', 'slug' => 'accent' ],
					[ 'color' => '#123456' ],
				],
			]
		);
		$this->assertSame(
			[
				[ 'name' => 'accent', 'hex' => '#abc' ],
				[ 'name' => '#123456', 'hex' => '#123456' ],
			],
			ImageLook::palette()
		);
	}

	public function test_palette_drops_duplicates_and_caps_at_five(): void {
		$entries = [];
		foreach ( [ '#aabbcc', '#AABBCC', '#111111', '#222222', '#333333', '#444444', '#555555' ] as $i => $hex ) {
			$entries[] = [ 'name' => 'C' . $i, 'color' => $hex ];
		}
		$this->with_palette( [ 'theme' => $entries ] );

		$palette = ImageLook::palette();

		$this->assertCount( 5, $palette );
		$this->assertSame( [ '#aabbcc', '#111111', '#222222', '#333333', '#444444' ], array_column( $palette, 'hex' ) );
	}

	public function test_palette_caps_long_names(): void {
		$this->with_palette( [ 'theme' => [ [ 'name' => str_repeat( 'a', 60 ), 'color' => '#123456' ] ] ] );
		$this->assertSame( 40, mb_strlen( ImageLook::palette()[0]['name'] ) );
	}

	// ── option and screen data ───────────────────────────────────────────────

	public function test_get_defaults_to_no_look_with_palette_on(): void {
		Functions\when( 'get_option' )->justReturn( false );
		$this->assertSame(
			[
				'preset'      => '',
				'use_palette' => true,
			],
			ImageLook::get()
		);
	}

	public function test_get_drops_an_unknown_preset(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'preset'      => 'oil',
				'use_palette' => '0',
			]
		);
		$this->assertSame(
			[
				'preset'      => '',
				'use_palette' => false,
			],
			ImageLook::get()
		);
	}

	public function test_save_writes_the_option_without_autoload(): void {
		$look = [
			'preset'      => 'risograph',
			'use_palette' => false,
		];
		Functions\expect( 'update_option' )->once()->with( 'plume_image_look', $look, false );

		$this->assertSame( $look, ImageLook::save( 'risograph', false ) );
	}

	public function test_save_stores_no_look_for_an_unknown_preset(): void {
		Functions\expect( 'update_option' )->once()->with(
			'plume_image_look',
			[
				'preset'      => '',
				'use_palette' => true,
			],
			false
		);
		$this->assertSame( '', ImageLook::save( 'oil', true )['preset'] );
	}

	public function test_compose_for_site_uses_the_stored_look_and_theme_palette(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'preset'      => 'duotone',
				'use_palette' => true,
			]
		);
		$this->with_palette( [ 'theme' => [ [ 'name' => 'Navy', 'color' => '#1e3a5f' ] ] ] );

		$out = ImageLook::compose_for_site( 'x' );

		$this->assertStringContainsString( 'Colours: Base the two colours, one dark and one light, on Navy (#1e3a5f).', $out );
	}

	public function test_compose_for_site_leaves_a_prompt_alone_without_a_look(): void {
		Functions\when( 'get_option' )->justReturn( false );
		Functions\expect( 'wp_get_global_settings' )->never();

		$this->assertSame( 'x', ImageLook::compose_for_site( 'x' ) );
	}

	public function test_for_screen_lists_presets_palette_and_permission(): void {
		Functions\when( 'get_option' )->justReturn( false );
		$this->with_palette( [ 'theme' => [ [ 'name' => 'Navy', 'color' => '#1e3a5f' ] ] ] );

		$data = ImageLook::for_screen( false );

		$this->assertSame(
			[
				'slug'  => 'photo',
				'label' => 'Photo',
			],
			$data['presets'][0]
		);
		$this->assertCount( 8, $data['presets'] );
		$this->assertSame( [ [ 'name' => 'Navy', 'hex' => '#1e3a5f' ] ], $data['palette'] );
		$this->assertSame(
			[
				'preset'      => '',
				'use_palette' => true,
			],
			$data['look']
		);
		$this->assertFalse( $data['canChange'] );
	}
}
