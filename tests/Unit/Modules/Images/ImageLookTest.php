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

	public function test_empty_palette_skips_the_colours_line(): void {
		$this->assertStringNotContainsString( 'Colours:', ImageLook::compose( 'x', [ 'preset' => 'duotone', 'use_palette' => true ], [] ) );
	}
}
