<?php
/**
 * The colours chosen for each tone of section.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageKit;

use Plume\PageKit\SectionKit;
use Plume\PageKit\ThemeColours;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Whatever the theme holds, every surface is readable and only plain colour values get through.
 */
class ThemeColoursTest extends IntegrationTestCase {

	/**
	 * The filter that stands in for a theme's own theme.json.
	 *
	 * @var callable|null
	 */
	private $theme;

	/**
	 * The theme that was active before a test switched it.
	 *
	 * @var string
	 */
	private string $previous = '';

	/**
	 * Put the real theme back.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		if ( $this->theme ) {
			remove_filter( 'wp_theme_json_data_theme', $this->theme );
			wp_clean_theme_json_cache();
		}
		if ( '' !== $this->previous ) {
			switch_theme( $this->previous );
			wp_clean_themes_cache();
			wp_clean_theme_json_cache();
		}
		parent::tearDown();
	}

	/**
	 * Switch to a theme with a style that changes what its colour names mean.
	 *
	 * @return void
	 */
	private function theme_with_styles(): void {
		$this->previous = get_stylesheet();
		register_theme_directory( dirname( __DIR__, 2 ) . '/fixtures/page-kit/themes' );
		wp_clean_themes_cache();
		switch_theme( 'kit-styles' );
		wp_clean_theme_json_cache();
	}

	/**
	 * A theme name is only used where every style of the theme keeps the words readable.
	 *
	 * @return void
	 */
	public function test_a_name_is_used_only_if_every_style_stays_readable(): void {
		$this->theme_with_styles();

		$surfaces = ThemeColours::surfaces();

		// Base and contrast swap places in the other style, so they still read.
		$this->assertSame( 'base', $surfaces['plain']['bg']['slug'] ?? '' );
		$this->assertSame( 'contrast', $surfaces['strong']['bg']['slug'] ?? '' );
		// The tint stays light there while the text turns white.
		$this->assertArrayNotHasKey( 'slug', $surfaces['soft']['bg'] );
		// The brand colour is never written by name.
		$this->assertArrayNotHasKey( 'slug', $surfaces['accent']['bg'] );
		$this->assertArrayNotHasKey( 'slug', $surfaces['plain']['button']['bg'] );
	}

	/**
	 * What sits on a section written in plain values is written in plain values too, so that a
	 * theme without the names cannot leave its own dark headings on the section's colour.
	 *
	 * @return void
	 */
	public function test_cards_on_a_plain_valued_section_use_no_names(): void {
		$this->theme_with_styles();
		$cards = [
			'type'  => 'cards',
			'tone'  => 'accent',
			'items' => [
				[
					'title' => 'One',
					'text'  => 'First.',
				],
				[
					'title' => 'Two',
					'text'  => 'Second.',
				],
			],
		];

		$markup = ( new SectionKit() )->section( $cards );

		$this->assertStringNotContainsString( '"backgroundColor"', $markup );
		$this->assertStringNotContainsString( '"textColor"', $markup );
	}

	/**
	 * Give the active theme a palette and page colours.
	 *
	 * @param array<string, string> $palette Name to colour.
	 * @param array<string, string> $colours Page background and text.
	 * @return void
	 */
	private function theme_has( array $palette, array $colours = [] ): void {
		$entries = [];
		foreach ( $palette as $slug => $colour ) {
			$entries[] = [
				'slug'  => $slug,
				'name'  => $slug,
				'color' => $colour,
			];
		}
		$this->theme = static fn( $data ) => $data->update_with(
			[
				'version'  => 3,
				'settings' => [ 'color' => [ 'palette' => $entries ] ],
				'styles'   => [ 'color' => $colours ],
			]
		);
		add_filter( 'wp_theme_json_data_theme', $this->theme );
		wp_clean_theme_json_cache();
	}

	/**
	 * Themes of different kinds.
	 *
	 * @return array<string, array{0: array<string, string>, 1: array<string, string>}>
	 */
	public static function themes(): array {
		return [
			'no colours at all' => [ [], [] ],
			'light'             => [
				[
					'base'     => '#ffffff',
					'contrast' => '#111111',
					'accent'   => '#0a7d55',
				],
				[
					'background' => 'var:preset|color|base',
					'text'       => 'var:preset|color|contrast',
				],
			],
			'dark'              => [
				[
					'base'     => '#101010',
					'contrast' => '#f0f0f0',
					'accent'   => '#ffd166',
				],
				[
					'background' => 'var(--wp--preset--color--base)',
					'text'       => 'var(--wp--preset--color--contrast)',
				],
			],
			'faint and awkward' => [
				[
					'base'     => '#eeeeee',
					'contrast' => '#cccccc',
					'accent'   => '#dddddd',
				],
				[
					'background' => 'var:preset|color|base',
					'text'       => 'var:preset|color|contrast',
				],
			],
			'hostile values'    => [
				[
					'base'     => 'red;}<style>',
					'contrast' => 'var(--wp--preset--color--contrast)',
					'"><x'     => '#123456',
					'accent'   => 'rgba(0,0,0,0.2)',
				],
				[
					'background' => 'url(https://example.com/x)',
					'text'       => 'expression(alert(1))',
				],
			],
		];
	}

	/**
	 * Text, links and buttons stand out from what is behind them, in every tone.
	 *
	 * @dataProvider themes
	 *
	 * @param array<string, string> $palette Theme palette.
	 * @param array<string, string> $colours Page colours.
	 * @return void
	 */
	public function test_every_tone_is_readable( array $palette, array $colours ): void {
		$this->theme_has( $palette, $colours );

		$surfaces = ThemeColours::surfaces();

		$this->assertSame( [ 'plain', 'soft', 'strong', 'accent' ], array_keys( $surfaces ) );
		foreach ( $surfaces as $tone => $surface ) {
			foreach ( [ 'text', 'link' ] as $part ) {
				$this->assertGreaterThanOrEqual( 4.5, ThemeColours::contrast( $surface['bg']['hex'], $surface[ $part ]['hex'] ), "$tone $part" );
			}
			$this->assertGreaterThanOrEqual( 4.5, ThemeColours::contrast( $surface['button']['bg']['hex'], $surface['button']['text']['hex'] ), "$tone button" );
			foreach ( [ $surface['bg'], $surface['text'], $surface['link'], $surface['button']['bg'], $surface['button']['text'] ] as $colour ) {
				$this->assertMatchesRegularExpression( '/^#[0-9a-f]{6}\z/', $colour['hex'] );
				$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]*\z/', $colour['slug'] ?? '' );
			}
		}
	}

	/**
	 * A surface uses the theme's colour names for all of its colours or for none, so that a
	 * later style change cannot move one half of a pair and not the other.
	 *
	 * @dataProvider themes
	 *
	 * @param array<string, string> $palette Theme palette.
	 * @param array<string, string> $colours Page colours.
	 * @return void
	 */
	public function test_a_surface_is_named_whole_or_not_at_all( array $palette, array $colours ): void {
		$this->theme_has( $palette, $colours );

		foreach ( ThemeColours::surfaces() as $tone => $surface ) {
			$named = array_map(
				static fn( array $colour ): bool => isset( $colour['slug'] ),
				[ $surface['bg'], $surface['text'], $surface['link'] ]
			);
			$this->assertCount( 1, array_unique( $named ), $tone );
			$this->assertCount( 1, array_unique( [ isset( $surface['button']['bg']['slug'] ), isset( $surface['button']['text']['slug'] ) ] ), $tone );
		}
	}

	/**
	 * The page's own colours are the theme's, kept by name.
	 *
	 * @return void
	 */
	public function test_the_plain_tone_is_the_theme_s_page(): void {
		$this->theme_has( self::themes()['dark'][0], self::themes()['dark'][1] );

		$plain = ThemeColours::surfaces()['plain'];

		$this->assertSame(
			[
				'slug' => 'base',
				'hex'  => '#101010',
			],
			[
				'slug' => $plain['bg']['slug'] ?? '',
				'hex'  => $plain['bg']['hex'],
			]
		);
	}

	/**
	 * Brand colours from very pale to deep.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function brands(): array {
		return [
			'very pale' => [ '#fef3c7' ],
			'pale'      => [ '#ffd166' ],
			'mid-tone'  => [ '#06b6d4' ],
			'deep'      => [ '#2563eb' ],
		];
	}

	/**
	 * A light page on a dark theme has no dark background, and its words, links and buttons still
	 * stand out, whatever the brand colour.
	 *
	 * @dataProvider brands
	 *
	 * @param string $brand The theme's brand colour.
	 * @return void
	 */
	public function test_a_light_page_on_a_dark_theme_is_light_and_readable( string $brand ): void {
		$this->theme_has( [ 'accent' => $brand ] + self::themes()['dark'][0], self::themes()['dark'][1] );

		$surfaces = ThemeColours::surfaces( '', true );
		$page     = $surfaces['plain']['bg']['hex'];

		$this->assertTrue( ThemeColours::dark() );
		foreach ( $surfaces as $tone => $surface ) {
			$background = $surface['bg']['hex'];
			$fill       = $surface['button']['bg']['hex'];
			// Light means black stands out on it more than white does.
			$this->assertGreaterThan( ThemeColours::contrast( $background, '#ffffff' ), ThemeColours::contrast( $background, '#000000' ), "$tone background" );
			foreach ( [ 'text', 'link' ] as $part ) {
				$this->assertGreaterThanOrEqual( 4.5, ThemeColours::contrast( $background, $surface[ $part ]['hex'] ), "$tone $part" );
			}
			$this->assertGreaterThanOrEqual( 4.5, ThemeColours::contrast( $fill, $surface['button']['text']['hex'] ), "$tone button words" );
			$this->assertGreaterThanOrEqual( 3, ThemeColours::contrast( $fill, $background ), "$tone button" );
			$this->assertGreaterThanOrEqual( 3, ThemeColours::contrast( $fill, $page ), "$tone button on the page" );
		}
	}

	/**
	 * Asking for a light page on a theme that is light already keeps the theme's page.
	 *
	 * @return void
	 */
	public function test_a_light_theme_keeps_its_own_page_on_a_light_request(): void {
		$this->theme_has( self::themes()['light'][0], self::themes()['light'][1] );

		$surfaces = ThemeColours::surfaces( '', true );

		$this->assertFalse( ThemeColours::dark() );
		$this->assertSame( ThemeColours::surfaces()['plain']['bg']['hex'], $surfaces['plain']['bg']['hex'] );
		foreach ( $surfaces as $tone => $surface ) {
			$this->assertGreaterThan( ThemeColours::contrast( $surface['bg']['hex'], '#ffffff' ), ThemeColours::contrast( $surface['bg']['hex'], '#000000' ), $tone );
		}
	}
}
