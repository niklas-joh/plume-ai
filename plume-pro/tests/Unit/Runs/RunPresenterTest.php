<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\RunPresenter;

class RunPresenterTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $number ) => 1 === $number ? $single : $plural );
		// wp_sprintf( '%l' ) joins as the English locale does: "a and b", "a, b, and c".
		Functions\when( 'wp_sprintf' )->alias(
			static function ( string $format, array $parts ): string {
				$last = array_pop( $parts );
				if ( array() === $parts ) {
					return (string) $last;
				}
				return implode( ', ', $parts ) . ( \count( $parts ) > 1 ? ', and ' : ' and ' ) . $last;
			}
		);
		Functions\when( 'wp_html_excerpt' )->alias( static fn( string $text, int $limit, string $more = '' ) => mb_substr( strip_tags( $text ), 0, $limit ) );
		Functions\when( 'esc_url_raw' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A run row as RunStore::runs_for_activity() returns it.
	 *
	 * @param array<string,mixed> $extra Values that replace the defaults.
	 * @return array<string,mixed>
	 */
	private function row( array $extra = [] ): array {
		return $extra + [
			'id'           => 12,
			'skill'        => 'weekly_briefing',
			'trigger_type' => 'schedule',
			'user_id'      => 3,
			'status'       => 'done',
			'budget'       => 20,
			'spent'        => 7,
			'steps'        => 4,
			'error_code'   => '',
			'summary'      => 'Reviewed the site.',
			'created_at'   => '2026-12-16 08:00:00',
			'started_at'   => '2026-12-16 09:00:00',
			'finished_at'  => '2026-12-16 09:05:00',
		];
	}

	/**
	 * A presenter whose next step is the given answer.
	 *
	 * @param int|bool $answer What as_next_scheduled_action() would return.
	 * @return RunPresenter
	 */
	private function presenter( int|bool $answer = false ): RunPresenter {
		return new RunPresenter( static fn( int $run_id ) => $answer );
	}

	// ── next_run ────────────────────────────────────────────────────────────────

	public function test_an_int_gives_the_time_and_whether_it_has_passed(): void {
		$future = time() + 3600;
		$next   = $this->presenter( $future )->next_run( 12 );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $future ), $next['at'] );
		$this->assertFalse( $next['due'] );

		$past = time() - 60;
		$next = $this->presenter( $past )->next_run( 12 );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $past ), $next['at'] );
		$this->assertTrue( $next['due'] );
	}

	public function test_true_is_due_now_with_no_time(): void {
		$this->assertSame(
			[
				'at'  => '',
				'due' => true,
			],
			$this->presenter( true )->next_run( 12 )
		);
	}

	public function test_false_gives_no_time_and_is_not_due(): void {
		$this->assertSame(
			[
				'at'  => '',
				'due' => false,
			],
			$this->presenter( false )->next_run( 12 )
		);
	}

	public function test_the_lookup_receives_the_run_id(): void {
		$seen      = null;
		$presenter = new RunPresenter(
			static function ( int $run_id ) use ( &$seen ) {
				$seen = $run_id;
				return false;
			}
		);
		$presenter->next_run( 77 );
		$this->assertSame( 77, $seen );
	}

	public function test_without_action_scheduler_the_default_lookup_gives_false_and_no_notice(): void {
		// No ActionScheduler class in the unit suite, so the queue is not available.
		$this->assertFalse( RunPresenter::queue_available() );
		$this->assertFalse( RunPresenter::scheduled_time( 12 ) );
		$this->assertSame(
			[
				'at'  => '',
				'due' => false,
			],
			( new RunPresenter() )->next_run( 12 )
		);
	}

	// ── outcome ─────────────────────────────────────────────────────────────────

	public function test_only_a_run_that_did_not_finish_has_an_outcome_sentence(): void {
		$this->assertSame( 'Stopped by an error.', RunPresenter::outcome( 'failed' ) );
		$this->assertSame( 'Stopped early.', RunPresenter::outcome( 'stopped' ) );
		$this->assertSame( 'Stopped before it finished.', RunPresenter::outcome( 'cancelled' ) );
		$this->assertSame( 'Paused and not resumed.', RunPresenter::outcome( 'paused' ) );
		$this->assertSame( '', RunPresenter::outcome( 'done' ) );
		$this->assertSame( '', RunPresenter::outcome( 'queued' ) );
	}

	// ── present ─────────────────────────────────────────────────────────────────

	public function test_a_history_run_has_the_full_shape(): void {
		Functions\when( 'get_userdata' )->justReturn( (object) [ 'display_name' => 'Sam Editor' ] );
		$run = $this->presenter()->present( $this->row(), 'history', 9, false );

		$this->assertSame(
			[ 'id', 'skill', 'label', 'ownerName', 'status', 'triggerType', 'createdAt', 'startedAt', 'finishedAt', 'nextRunAt', 'due', 'waiting', 'steps', 'spent', 'budget', 'summary', 'outcome', 'errors', 'canStop' ],
			array_keys( $run )
		);
		$this->assertSame( 12, $run['id'] );
		$this->assertSame( 'Weekly briefing', $run['label'] );
		$this->assertSame( 'Sam Editor', $run['ownerName'] );
		$this->assertSame( '2026-12-16T09:05:00Z', $run['finishedAt'] );
		$this->assertSame( '2026-12-16T09:00:00Z', $run['startedAt'] );
		$this->assertSame( '', $run['outcome'] );
		$this->assertSame( '', $run['nextRunAt'] );
		$this->assertFalse( $run['due'] );
		$this->assertFalse( $run['canStop'] );
	}

	public function test_the_owner_name_is_empty_for_the_viewers_own_run_and_for_a_missing_user(): void {
		Functions\expect( 'get_userdata' )->once()->with( 5 )->andReturn( false );
		$this->assertSame( '', $this->presenter()->present( $this->row( [ 'user_id' => 3 ] ), 'history', 3, false )['ownerName'] );
		$this->assertSame( '', $this->presenter()->present( $this->row( [ 'user_id' => 5 ] ), 'history', 3, false )['ownerName'] );
	}

	public function test_only_upcoming_has_a_next_time_and_only_history_has_outcome_and_errors(): void {
		$presenter = $this->presenter( time() + 600 );
		$row       = $this->row(
			[
				'status'      => 'queued',
				'steps'       => 0,
				'started_at'  => '',
				'finished_at' => '',
				'error_code'  => 'step_died',
			]
		);

		$upcoming = $presenter->present( $row, 'upcoming', 3, true );
		$this->assertNotSame( '', $upcoming['nextRunAt'] );
		$this->assertSame( '', $upcoming['startedAt'], 'A queued run that took no step has not started.' );

		$running = $presenter->present( $row, 'running', 3, true );
		$this->assertSame( '', $running['nextRunAt'] );
		$this->assertSame( '', $running['outcome'] );
		$this->assertSame( [], $running['errors'] );
		$this->assertTrue( $running['canStop'] );
		$this->assertSame( '', $running['finishedAt'], 'A time that was never stored stays empty, not now.' );
	}

	public function test_a_running_run_with_no_started_time_falls_back_to_when_it_was_created(): void {
		$run = $this->presenter()->present( $this->row( [ 'status' => 'running', 'started_at' => '' ] ), 'running', 3, true );
		$this->assertSame( '2026-12-16T08:00:00Z', $run['startedAt'] );
	}

	public function test_a_history_run_can_never_be_stopped_even_when_allowed(): void {
		$run = $this->presenter()->present( $this->row(), 'history', 3, true );
		$this->assertFalse( $run['canStop'] );
	}

	public function test_a_run_the_viewer_may_not_stop_has_no_stop(): void {
		$run = $this->presenter()->present( $this->row( [ 'status' => 'running' ] ), 'running', 3, false );
		$this->assertFalse( $run['canStop'] );
	}

	// ── errors ──────────────────────────────────────────────────────────────────

	public function test_a_done_run_with_a_stray_code_has_no_errors(): void {
		$run = $this->presenter()->present( $this->row( [ 'error_code' => 'step_limit' ] ), 'history', 3, false );
		$this->assertSame( [], $run['errors'] );
	}

	public function test_a_failed_run_says_what_went_wrong(): void {
		$run = $this->presenter()->present(
			$this->row(
				[
					'status'     => 'failed',
					'error_code' => 'step_died',
				]
			),
			'history',
			3,
			false
		);

		$this->assertSame( [ 'step_died' ], array_column( $run['errors'], 'code' ) );
		$this->assertSame( [ 'code', 'message', 'next' ], array_keys( $run['errors'][0] ) );
		$this->assertSame( 'Stopped by an error.', $run['outcome'] );
	}

	public function test_an_unknown_code_is_listed_with_the_general_text_not_printed_raw(): void {
		$run = $this->presenter()->present( $this->row( [ 'status' => 'failed', 'error_code' => 'weird' ] ), 'history', 3, false );
		$this->assertSame( 'Something went wrong while this ran.', $run['errors'][0]['message'] );
		$this->assertStringNotContainsString( 'weird', $run['errors'][0]['message'] . $run['errors'][0]['next'] );
	}

	// ── plain text ──────────────────────────────────────────────────────────────

	public function test_text_from_a_run_goes_through_the_excerpt_at_its_limit(): void {
		$seen = [];
		Functions\when( 'wp_html_excerpt' )->alias(
			static function ( string $text, int $limit, string $more = '' ) use ( &$seen ): string {
				$seen[] = [ $text, $limit, $more ];
				return 'cut';
			}
		);
		Functions\when( 'get_userdata' )->justReturn( (object) [ 'display_name' => '<i>Sam</i>' ] );

		$run = $this->presenter()->present( $this->row( [ 'summary' => '<script>alert(1)</script>Hi' ] ), 'history', 9, false );

		$this->assertSame( 'cut', $run['summary'] );
		$this->assertContains( [ '<script>alert(1)</script>Hi', 240, '…' ], $seen );
		$this->assertContains( [ 'Weekly briefing', 60, '…' ], $seen );
		$this->assertContains( [ '<i>Sam</i>', 60, '…' ], $seen );
	}

	public function test_the_stripped_summary_has_no_tags(): void {
		$run = $this->presenter()->present( $this->row( [ 'summary' => '<script>alert(1)</script>Hi <img src=x onerror=alert(1)>' ] ), 'history', 3, false );
		$this->assertStringNotContainsString( '<', $run['summary'] );
	}

	// ── waiting ─────────────────────────────────────────────────────────────────

	/**
	 * A queued run, between steps, as the Running tab lists it.
	 *
	 * @param array<string,mixed> $extra Values that replace the defaults.
	 * @return array<string,mixed>
	 */
	private function queued( array $extra = [] ): array {
		return $extra + $this->row(
			[
				'status'       => 'queued',
				'trigger_type' => 'now',
				'steps'        => 1,
				'finished_at'  => '',
			]
		);
	}

	public function test_a_queued_run_with_a_step_taken_and_a_later_step_time_is_waiting(): void {
		$run = $this->presenter( time() + 600 )->present( $this->queued(), 'running', 3, true );

		$this->assertTrue( $run['waiting'] );
	}

	public function test_a_step_that_is_due_or_in_progress_or_unknown_is_not_waiting(): void {
		foreach ( [ time() - 5, true, false ] as $answer ) {
			$run = $this->presenter( $answer )->present( $this->queued(), 'running', 3, true );
			$this->assertFalse( $run['waiting'], var_export( $answer, true ) );
		}
	}

	public function test_a_run_that_has_taken_no_step_a_running_step_and_the_other_tabs_are_not_waiting(): void {
		$later = time() + 600;

		$fresh = $this->presenter( $later )->present( $this->queued( [ 'steps' => 0 ] ), 'running', 3, true );
		$this->assertFalse( $fresh['waiting'], 'no step taken yet' );

		$busy = $this->presenter( $later )->present( $this->queued( [ 'status' => 'running' ] ), 'running', 3, true );
		$this->assertFalse( $busy['waiting'], 'a step is running' );

		$upcoming = $this->presenter( $later )->present( $this->queued( [ 'trigger_type' => 'at', 'steps' => 0 ] ), 'upcoming', 3, true );
		$this->assertFalse( $upcoming['waiting'] );

		$history = $this->presenter( $later )->present( $this->row(), 'history', 3, false );
		$this->assertFalse( $history['waiting'] );
	}

	public function test_the_lookup_is_made_only_for_a_row_that_could_be_waiting(): void {
		$asked = 0;
		$presenter = new RunPresenter(
			static function () use ( &$asked ) {
				++$asked;
				return time() + 600;
			}
		);

		$presenter->present( $this->row(), 'history', 3, false );
		$presenter->present( $this->queued( [ 'status' => 'running' ] ), 'running', 3, true );
		$presenter->present( $this->queued( [ 'steps' => 0 ] ), 'running', 3, true );
		$this->assertSame( 0, $asked, 'one Action Scheduler lookup per queued row on the Running tab, and no other' );

		$presenter->present( $this->queued(), 'running', 3, true );
		$this->assertSame( 1, $asked );
	}
}
