<?php
/**
 * Unit tests for the background scope.
 *
 * @package Plume\Tests\Unit\Background
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Background;

use PHPUnit\Framework\TestCase;
use Plume\Background\BackgroundScope;

/**
 * The scope is a stack, so a nested run cannot end the outer one.
 *
 * @since NEXT_VERSION
 */
class BackgroundScopeTest extends TestCase {

	protected function tearDown(): void {
		while ( BackgroundScope::active() ) {
			BackgroundScope::leave();
		}
		parent::tearDown();
	}

	public function test_it_is_off_until_a_run_enters(): void {
		$this->assertFalse( BackgroundScope::active() );
		$this->assertSame( 0, BackgroundScope::run_id() );
	}

	public function test_enter_and_leave(): void {
		BackgroundScope::enter( 7 );
		$this->assertTrue( BackgroundScope::active() );
		$this->assertSame( 7, BackgroundScope::run_id() );

		BackgroundScope::leave();
		$this->assertFalse( BackgroundScope::active() );
	}

	public function test_an_inner_leave_leaves_the_outer_scope_on(): void {
		BackgroundScope::enter( 1 );
		BackgroundScope::enter( 2 );
		$this->assertSame( 2, BackgroundScope::run_id() );

		BackgroundScope::leave();

		$this->assertTrue( BackgroundScope::active() );
		$this->assertSame( 1, BackgroundScope::run_id() );
	}

	public function test_leave_on_an_empty_stack_does_nothing(): void {
		BackgroundScope::leave();
		BackgroundScope::leave();

		$this->assertFalse( BackgroundScope::active() );
		BackgroundScope::enter( 3 );
		$this->assertTrue( BackgroundScope::active(), 'a stray leave must not push the stack below empty' );
	}

	public function test_a_scope_ended_in_a_finally_is_off_after_an_exception(): void {
		try {
			BackgroundScope::enter( 5 );
			try {
				throw new \RuntimeException( 'step failed' );
			} finally {
				BackgroundScope::leave();
			}
		} catch ( \RuntimeException ) {
			$this->assertFalse( BackgroundScope::active() );
		}
	}
}
