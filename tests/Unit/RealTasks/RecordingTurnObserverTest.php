<?php
/**
 * Unit test for the real tasks' recording observer.
 *
 * The real tasks only run on request, so nothing else loads this class on a pull request.
 * Loading it here means a change to the TurnObserver contract that the class has not
 * followed stops the unit run, instead of stopping the real tasks on their first turn.
 *
 * @package Plume\Tests\Unit\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\RealTasks;

use PHPUnit\Framework\TestCase;
use Plume\Modules\Chat\TurnObserver;
use Plume\Tests\RealTasks\RecordingTurnObserver;

/**
 * @covers \Plume\Tests\RealTasks\RecordingTurnObserver
 * @since NEXT_VERSION
 */
class RecordingTurnObserverTest extends TestCase {

	/**
	 * The class loads against the current contract and asks for a stream.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_it_follows_the_turn_observer_contract(): void {
		$observer = new RecordingTurnObserver();

		$this->assertInstanceOf( TurnObserver::class, $observer );
		$this->assertTrue( $observer->wants_stream() );
	}

	/**
	 * A step that starts and ends is recorded once, with its result.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_step_is_recorded_with_its_result(): void {
		$observer = new RecordingTurnObserver();

		$observer->on_step_start( 1, 'get_post_content' );
		$this->assertSame(
			[
				[
					'tool' => 'get_post_content',
					'ok'   => null,
				],
			],
			$observer->steps
		);

		$observer->on_step_end( 1, 'get_post_content', true, 'Read a post' );
		$this->assertSame(
			[
				[
					'tool' => 'get_post_content',
					'ok'   => true,
				],
			],
			$observer->steps
		);
	}

	/**
	 * The newest open step for a tool takes the result, and a failed step is kept as failed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_newest_open_step_for_a_tool_takes_the_result(): void {
		$observer = new RecordingTurnObserver();

		$observer->on_step_start( 1, 'get_post_content' );
		$observer->on_step_end( 1, 'get_post_content', true, 'Read a post' );
		$observer->on_step_start( 2, 'get_post_content' );
		$observer->on_step_end( 2, 'get_post_content', false, 'Read a post' );

		$this->assertTrue( $observer->steps[0]['ok'] );
		$this->assertFalse( $observer->steps[1]['ok'] );
	}

	/**
	 * When two steps for the same tool are open concurrently, on_step_end closes the newer one.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_concurrent_open_steps_newest_is_closed_first(): void {
		$observer = new RecordingTurnObserver();

		$observer->on_step_start( 1, 'get_post_content' );
		$observer->on_step_start( 2, 'get_post_content' );
		$observer->on_step_end( 2, 'get_post_content', false, 'Read a post' );

		$this->assertNull( $observer->steps[0]['ok'], 'Older open step must stay open.' );
		$this->assertFalse( $observer->steps[1]['ok'], 'Newer step must be closed with its result.' );
	}
}
