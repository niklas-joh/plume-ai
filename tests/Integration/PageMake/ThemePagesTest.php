<?php
/**
 * Tests for ThemePages theme detection.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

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
}
