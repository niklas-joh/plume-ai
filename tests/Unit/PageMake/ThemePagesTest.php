<?php
/**
 * Unit tests for ThemePages::over().
 *
 * @package Plume\Tests\Unit\PageMake
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\PageMake;

use PHPUnit\Framework\TestCase;
use Plume\PageMake\ThemePages;

/**
 * The merge direction and edge cases of ThemePages::over().
 */
class ThemePagesTest extends TestCase {

	public function test_stored_extra_keys_survive_and_theme_required_keys_win(): void {
		$meta   = [ 'colors' => [ 'bg' => 'white', 'text' => 'black' ] ];
		$stored = [ 'colors' => [ 'bg' => 'blue', 'extra' => 'kept' ] ];

		$result = ThemePages::over( $meta, $stored );

		// Theme-required key wins.
		$this->assertSame( 'white', $result['colors']['bg'] );
		// Theme-required key wins.
		$this->assertSame( 'black', $result['colors']['text'] );
		// Stored extra key survives.
		$this->assertSame( 'kept', $result['colors']['extra'] );
	}

	public function test_missing_stored_meta_leaves_meta_value_unchanged(): void {
		$meta   = [ 'colors' => [ 'bg' => 'white' ] ];
		// get_metadata_raw returns false for a missing key; the method receives that as a missing entry.
		$stored = [];

		$result = ThemePages::over( $meta, $stored );

		$this->assertSame( [ 'bg' => 'white' ], $result['colors'] );
	}

	public function test_scalar_meta_value_is_returned_unchanged_even_if_stored_is_array(): void {
		$meta   = [ 'template' => 'blank.php' ];
		$stored = [ 'template' => [ 'something' => 'here' ] ];

		$result = ThemePages::over( $meta, $stored );

		$this->assertSame( 'blank.php', $result['template'] );
	}

	public function test_empty_stored_array_is_replaced_by_meta_value(): void {
		$meta   = [ 'colors' => [ 'bg' => 'white' ] ];
		$stored = [ 'colors' => [] ];

		$result = ThemePages::over( $meta, $stored );

		$this->assertSame( [ 'bg' => 'white' ], $result['colors'] );
	}
}
