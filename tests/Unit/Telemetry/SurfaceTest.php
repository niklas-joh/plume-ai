<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Telemetry;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Telemetry\EventSchema;
use Plume\Telemetry\Surface;
use PHPUnit\Framework\TestCase;

class SurfaceTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_every_allow_listed_value_is_kept(): void {
		foreach ( Surface::VALUES as $value ) {
			$this->assertSame( $value, Surface::normalise( $value ) );
		}
	}

	/**
	 * @dataProvider invalid_values
	 */
	public function test_anything_else_becomes_empty( mixed $value ): void {
		$this->assertSame( '', Surface::normalise( $value ) );
	}

	public static function invalid_values(): array {
		return [
			'unknown string' => [ 'evil' ],
			'wrong case'     => [ 'Editor_Block' ],
			'padded'         => [ ' editor_block' ],
			'empty string'   => [ '' ],
			'integer'        => [ 123 ],
			'array'          => [ [ 'editor_block' ] ],
			'null'           => [ null ],
			'boolean'        => [ true ],
		];
	}

	public function test_extra_sanitize_callback_arguments_are_ignored(): void {
		$this->assertSame( 'admin_seo', Surface::normalise( 'admin_seo', new \stdClass(), 'surface' ) );
	}

	public function test_values_are_unique(): void {
		$this->assertSame( array_values( array_unique( Surface::VALUES ) ), Surface::VALUES );
	}

	public function test_values_are_the_ai_request_surface_enum(): void {
		$this->assertSame( Surface::VALUES, EventSchema::SPEC['ai_request']['surface']['values'] );
		$this->assertSame( 'enum', EventSchema::SPEC['ai_request']['surface']['type'] );
	}

	public function test_rest_arg_coerces_and_never_rejects(): void {
		$arg = Surface::rest_arg();

		$this->assertSame( 'string', $arg['type'] );
		$this->assertSame( '', $arg['default'] );
		$this->assertSame( [ Surface::class, 'normalise' ], $arg['sanitize_callback'] );
		$this->assertIsCallable( $arg['sanitize_callback'] );
		$this->assertArrayNotHasKey( 'enum', $arg );
		$this->assertArrayNotHasKey( 'validate_callback', $arg );
		$this->assertArrayNotHasKey( 'required', $arg );
	}
}
