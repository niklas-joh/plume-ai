<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Plume\Runs\StepResult;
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
}
