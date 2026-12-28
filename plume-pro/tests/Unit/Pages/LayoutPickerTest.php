<?php
/**
 * Unit tests for choosing layouts.
 *
 * @package Plume\Pro\Tests\Unit\Pages
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;
use Plume\Pro\Pages\LayoutPicker;

/**
 * The choice follows from the page alone, and neighbours differ.
 *
 * @since NEXT_VERSION
 */
class LayoutPickerTest extends TestCase {

	public function test_the_same_page_always_gets_the_same_layouts(): void {
		$sections = [ self::quotes(), self::quotes() ];

		$this->assertSame( LayoutPicker::choose( $sections, 'Bread' ), LayoutPicker::choose( $sections, 'Bread' ) );
	}

	public function test_two_sections_of_one_kind_never_share_a_layout_in_a_row(): void {
		foreach ( range( 1, 50 ) as $number ) {
			[ $first, $second ] = LayoutPicker::choose( [ self::quotes(), self::quotes() ], "Page {$number}" );

			$this->assertNotSame( $first['variant'] ?? '', $second['variant'] ?? '', "Page {$number}" );
		}
	}

	public function test_words_on_a_picture_keep_their_layout(): void {
		$hero = [
			'type'    => 'hero',
			'title'   => 'Fresh bread',
			'layout'  => 'picture_behind',
			'picture' => [ 'id' => 5 ],
		];

		$this->assertSame( [], LayoutPicker::fitting( $hero ) );
	}

	/**
	 * A button to a page that is not made is taken out, and the split layout would draw nothing.
	 */
	public function test_an_opening_is_not_split_for_its_buttons_alone(): void {
		$hero = [
			'type'    => 'hero',
			'title'   => 'Fresh bread',
			'buttons' => [ [ 'label' => 'Find us' ] ],
		];

		$this->assertSame( [], LayoutPicker::fitting( $hero ) );
	}

	public function test_anything_the_model_leaves_out_is_left_as_it_is(): void {
		$sections = [ 'not a section', [], [ 'type' => 'quotes' ] ];

		$this->assertSame( $sections, LayoutPicker::choose( $sections, 'Bread' ) );
		$this->assertNull( LayoutPicker::choose( null, 'Bread' ) );
	}

	/**
	 * Three quotations.
	 *
	 * @return array<string, mixed>
	 */
	private static function quotes(): array {
		return [
			'type'  => 'quotes',
			'title' => 'What people say',
			'items' => array_fill( 0, 3, [ 'text' => 'Good bread.' ] ),
		];
	}
}
