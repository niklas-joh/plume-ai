<?php
/**
 * Tests for ThemePages theme detection.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\PageMake\PageMaker;
use Plume\PageMake\ThemePages;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * ThemePages::for_page() always returns a complete, correctly typed shape.
 */
class ThemePagesTest extends IntegrationTestCase {

	/**
	 * for_page() returns a map with the three required keys.
	 *
	 * @return void
	 */
	public function test_for_page_returns_expected_shape(): void {
		$result = ThemePages::for_page();

		$this->assertArrayHasKey( 'shows_title', $result );
		$this->assertArrayHasKey( 'template', $result );
		$this->assertArrayHasKey( 'meta', $result );
		$this->assertIsBool( $result['shows_title'] );
		$this->assertIsString( $result['template'] );
		$this->assertIsArray( $result['meta'] );
	}

	/**
	 * for_page() returns a consistent result on repeated calls within the same request.
	 *
	 * @return void
	 */
	public function test_for_page_is_consistent(): void {
		$first  = ThemePages::for_page();
		$second = ThemePages::for_page();

		$this->assertSame( $first, $second );
	}

	/**
	 * When no known theme is active, the meta map is empty and no custom template is set.
	 *
	 * The wp-env default theme is not in the known-theme lists, so this exercises the
	 * generic block-theme fallback.
	 *
	 * @return void
	 */
	public function test_unknown_theme_returns_empty_meta_and_no_template(): void {
		$result = ThemePages::for_page();

		$this->assertSame( '', $result['template'] );
		$this->assertSame( [], $result['meta'] );
	}

	/**
	 * The model is told not to repeat the title only where the theme shows one.
	 *
	 * @return void
	 */
	public function test_only_a_theme_that_shows_the_title_gets_the_title_rule(): void {
		$theme = 'a-theme-with-titles';
		add_filter(
			'pre_option_stylesheet',
			static function () use ( &$theme ): string {
				return $theme;
			}
		);
		add_filter(
			'pre_option_template',
			static function () use ( &$theme ): string {
				return $theme;
			}
		);
		$this->assertStringContainsString( 'Do not repeat the words of that title', ThemePages::title_rule() );

		$theme = 'hello-elementor';
		$this->assertSame( '', ThemePages::title_rule() );
	}

	/**
	 * Only a page Plume made under a title it could not turn off is told about that title.
	 *
	 * @return void
	 */
	public function test_only_a_made_page_under_a_theme_title_gets_the_repeated_title_rule(): void {
		$rule = static fn( int $id ): string => ThemePages::repeated_title_rule( get_post( $id ) );
		$page = static function ( ?bool $shows_title, string $type = 'page' ): int {
			$id = self::factory()->post->create( [ 'post_type' => $type ] );
			if ( null !== $shows_title ) {
				update_post_meta( $id, PageMaker::META, [ 'shows_title' => $shows_title ] );
			}

			return $id;
		};

		$made = $page( true );

		$this->assertStringContainsString( 'comes from their theme', $rule( $made ) );
		$this->assertSame( '', $rule( $page( false ) ), 'Plume turned the title off.' );
		$this->assertSame( '', $rule( $page( null ) ), 'Not a page Plume made.' );
		$this->assertSame( '', $rule( $page( true, 'post' ) ) );

		// Another template may print no title, so nothing is claimed.
		update_post_meta( $made, '_wp_page_template', 'page-no-title' );
		$this->assertSame( '', $rule( $made ) );
	}
}
