<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Plume\Tools\ToolArguments;

/** @package Plume\Tests\Unit\Tools */
class ToolArgumentsTest extends TestCase {

	public function test_a_list_of_pairs_becomes_a_map(): void {
		$this->assertSame(
			[ '_price' => '9.99', 'sku' => 'ABC' ],
			ToolArguments::meta_fields( [ [ 'key' => '_price', 'value' => '9.99' ], [ 'key' => 'sku', 'value' => 'ABC' ] ] )
		);
	}

	public function test_the_earlier_map_shape_is_still_read(): void {
		$this->assertSame( [ '_price' => '9.99' ], ToolArguments::meta_fields( [ '_price' => '9.99' ] ) );
	}

	public function test_the_earlier_map_keeps_only_scalar_values(): void {
		$this->assertSame( [ 'a' => 'x', 'n' => 5 ], ToolArguments::meta_fields( [ 'a' => 'x', 'bad' => [ 'y' ], 'n' => 5 ] ) );
	}

	public function test_a_map_whose_keys_are_key_and_value_stays_a_map(): void {
		$this->assertSame( [ 'key' => 'k', 'value' => 'v' ], ToolArguments::meta_fields( [ 'key' => 'k', 'value' => 'v' ] ) );
	}

	public function test_nothing_usable_gives_an_empty_map(): void {
		foreach ( [ null, [], 'text', 5, true ] as $raw ) {
			$this->assertSame( [], ToolArguments::meta_fields( $raw ) );
		}
	}

	public function test_bad_pairs_are_dropped_and_the_last_duplicate_wins(): void {
		$this->assertSame(
			[ 'a' => 'two' ],
			ToolArguments::meta_fields(
				[
					[ 'key' => '', 'value' => 'v' ],
					[ 'key' => 'a' ],
					'text',
					[ 'key' => 'b', 'value' => [ 'x' ] ],
					[ 'key' => 'a', 'value' => 'one' ],
					[ 'key' => 'a', 'value' => 'two' ],
				]
			)
		);
	}
}
