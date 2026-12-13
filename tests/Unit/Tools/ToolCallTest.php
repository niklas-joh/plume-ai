<?php
/**
 * @package Plume\Tests\Unit\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\ToolCall;
use PHPUnit\Framework\TestCase;

class ToolCallTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_outside_a_call_the_current_user_applies(): void {
		$this->assertSame( 3, ToolCall::user_id() );
		$this->assertSame( '', ToolCall::surface() );
	}

	public function test_inside_a_call_the_given_user_and_surface_apply(): void {
		$seen = ToolCall::as_user( 9, static fn(): array => [ ToolCall::user_id(), ToolCall::surface() ], 'chat' );

		$this->assertSame( [ 9, 'chat' ], $seen );
		$this->assertSame( 3, ToolCall::user_id() );
	}

	public function test_a_nested_call_restores_the_outer_one(): void {
		$seen = ToolCall::as_user(
			9,
			static function (): array {
				$inner = ToolCall::as_user( 5, static fn(): int => ToolCall::user_id() );
				return [ $inner, ToolCall::user_id() ];
			}
		);

		$this->assertSame( [ 5, 9 ], $seen );
	}

	public function test_the_call_is_restored_when_the_callback_throws(): void {
		try {
			ToolCall::as_user( 9, static fn() => throw new \RuntimeException( 'x' ) );
		} catch ( \RuntimeException ) {
			// Expected.
		}

		$this->assertSame( 3, ToolCall::user_id() );
	}
}
