<?php
/**
 * @package Plume
 */
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tools\StrictSchema;
use Plume\Tools\ToolWireFormat;

/**
 * The strict form of a tool schema, checked against the file the managed Worker's
 * mirror (plume-proxy/test/strict-schema.test.ts) is checked against, so the two
 * cannot drift apart.
 */
class StrictSchemaTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, $value ) => $value );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Cases from tests/fixtures/strict-tools.json.
	 *
	 * @return array<string, array{0: int}>
	 */
	public static function cases(): array {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/strict-tools.json' ) );
		$cases   = [];
		foreach ( $fixture->cases as $i => $case ) {
			$cases[ $case->name ] = [ $i ];
		}
		return $cases;
	}

	/**
	 * @dataProvider cases
	 * @param int $index Position of the case in the fixture.
	 */
	public function test_the_fixture_case_matches( int $index ): void {
		$path    = dirname( __DIR__, 2 ) . '/fixtures/strict-tools.json';
		$assoc   = json_decode( (string) file_get_contents( $path ), true )['cases'][ $index ];
		$objects = json_decode( (string) file_get_contents( $path ) )->cases[ $index ];

		$tools = array_map(
			static fn( array $t ): array => [
				'name'        => $t['name'],
				'description' => 'd',
				'parameters'  => $t['parameters'],
			],
			$assoc['tools']
		);
		$wire  = ToolWireFormat::claude( $tools );

		$this->assertSame( array_column( $tools, 'name' ), array_column( $wire, 'name' ), 'The order is kept.' );

		if ( isset( $objects->expected ) ) {
			foreach ( $objects->expected as $i => $expected ) {
				if ( null === $expected ) {
					$this->assertArrayNotHasKey( 'strict', $wire[ $i ] );
					$this->assertArrayNotHasKey( 'additionalProperties', $wire[ $i ]['input_schema'] );
					continue;
				}
				$this->assertTrue( $wire[ $i ]['strict'] );
				$this->assertEquals( $expected, json_decode( (string) json_encode( $wire[ $i ]['input_schema'] ) ) );
			}
			return;
		}

		$strict = [];
		foreach ( $wire as $i => $tool ) {
			if ( ! empty( $tool['strict'] ) ) {
				$strict[] = $i;
			}
		}
		$this->assertSame( $assoc['strict_indexes'], $strict );
	}

	public function test_the_limits_are_anthropics(): void {
		$this->assertSame( 20, StrictSchema::MAX_TOOLS );
		$this->assertSame( 24, StrictSchema::MAX_OPTIONAL );
	}

	public function test_derive_counts_optional_parameters_at_every_depth(): void {
		$derived = StrictSchema::derive(
			ToolWireFormat::schema(
				[
					'properties' => [
						'a' => [ 'type' => 'string' ],
						'b' => [
							'type'       => 'object',
							'properties' => [ 'c' => [ 'type' => 'string' ], 'd' => [ 'type' => 'string' ] ],
							'required'   => [ 'c' ],
						],
					],
					'required'   => [ 'b' ],
				]
			)
		);

		$this->assertSame( 2, $derived['optional'] );
	}

	public function test_a_schema_without_an_object_at_the_top_is_not_strict(): void {
		$this->assertNull( StrictSchema::derive( [ 'type' => 'string' ] ) );
	}
}
