<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Plume\Pro\Runs\StepResult;
use PHPUnit\Framework\TestCase;

class StepResultTest extends TestCase {

	/**
	 * Each constructor sets the kind, and only done() and fail() carry text.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_each_result_carries_its_kind_state_and_text(): void {
		$next = StepResult::next( [ 'n' => 1 ] );
		$this->assertSame( [ StepResult::NEXT, [ 'n' => 1 ], '' ], [ $next->kind, $next->state, $next->text ] );

		$done = StepResult::done( 'Finished', [ 'n' => 2 ] );
		$this->assertSame( [ StepResult::DONE, [ 'n' => 2 ], 'Finished' ], [ $done->kind, $done->state, $done->text ] );

		$fail = StepResult::fail( 'no_post' );
		$this->assertSame( [ StepResult::FAIL, [], 'no_post' ], [ $fail->kind, $fail->state, $fail->text ] );
	}

	/**
	 * wait() asks to be run again later, keeping the state, with the delay the skill asked for.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_wait_keeps_the_state_and_stores_the_requested_delay_with_no_text(): void {
		$wait = StepResult::wait( [ 'job' => 'abc' ], 600 );

		$this->assertSame( StepResult::WAIT, $wait->kind );
		$this->assertSame( 'wait', $wait->kind );
		$this->assertSame( [ 'job' => 'abc' ], $wait->state );
		$this->assertSame( '', $wait->text );
		$this->assertSame( 600, $wait->delay );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_wait_defaults_to_the_shortest_check_and_the_other_results_have_no_delay(): void {
		$this->assertSame( 180, StepResult::wait( [] )->delay );
		$this->assertSame( 0, StepResult::next( [ 'n' => 1 ] )->delay );
		$this->assertSame( 0, StepResult::done( 'Finished' )->delay );
		$this->assertSame( 0, StepResult::fail( 'no_post' )->delay );
	}
}
