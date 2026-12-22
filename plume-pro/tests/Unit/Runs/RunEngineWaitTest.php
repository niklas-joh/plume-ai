<?php
/**
 * Unit tests for how RunEngine saves a step that waits for a batch job.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\RunContext;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Runs\StepHandler;
use Plume\Pro\Runs\StepResult;
use Plume\Pro\Tests\Helpers\RequiresEngine;

/**
 * The series of waits: when a wait goes on, when it starts again, and what stops it. The same rules run on a
 * real WordPress in tests/Integration/Runs/RunEngineTest.php.
 */
class RunEngineWaitTest extends TestCase {

	use RequiresEngine;

	private const JOB   = '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e';
	private const OTHER = '11111111-2222-4333-8444-555555555555';

	/**
	 * What the engine saved for the run, or null.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $saved = null;

	/**
	 * Delays of the steps the engine queued. 0 is an immediate one.
	 *
	 * @var int[]
	 */
	private array $queued = [];

	protected function setUp(): void {
		parent::setUp();
		$this->require_engine();
		Monkey\setUp();
		$this->saved  = null;
		$this->queued = [];
		RunEngine::reset_handlers();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 1 ] );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( int $when ): int {
				$this->queued[] = $when - time();
				return 9;
			}
		);
		Functions\when( 'as_enqueue_async_action' )->alias(
			function (): int {
				$this->queued[] = 0;
				return 9;
			}
		);
	}

	protected function tearDown(): void {
		RunEngine::reset_handlers();
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * Run one step of a skill that returns the given result and report what the engine saved.
	 *
	 * @param array<string,mixed> $row      Fields of the run row to override.
	 * @param \Closure            $step     Receives the context and returns the step's result.
	 * @param int                 $max_step What the step cap filter says.
	 * @return array<string,mixed> The fields the engine saved.
	 */
	private function step( array $row, \Closure $step, int $max_step = 20 ): array {
		$run   = array_merge(
			[
				'id'      => 7,
				'user_id' => 1,
				'skill'   => 'scripted',
				'status'  => RunStore::QUEUED,
				'steps'   => 2,
				'spent'   => 0,
				'budget'  => 20,
				'state'   => [],
				'tainted' => 0,
			],
			$row
		);
		$store = Mockery::mock( RunStore::class );
		$store->shouldReceive( 'get' )->andReturn( $run );
		$store->shouldReceive( 'claim' )->andReturn( true );
		$store->shouldReceive( 'now' )->andReturn( '2026-12-19 10:00:00' );
		$store->shouldReceive( 'update' )->andReturnUsing(
			function ( int $id, array $fields, ?string $only_if_now = null ): int {
				// The engine's own save carries steps; a later finish() call replaces nothing here.
				if ( isset( $fields['steps'] ) ) {
					$this->saved = $fields;
				} elseif ( null === $this->saved ) {
					$this->saved = $fields;
				}
				return 1;
			}
		);

		$handler = new class( $step ) implements StepHandler {
			public function __construct( private \Closure $step ) {}

			public function capability(): string {
				return 'edit_posts';
			}

			public function step( RunContext $context ): StepResult {
				return ( $this->step )( $context );
			}
		};
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'plume_background_run_max_steps' === $hook ? $max_step : $value
		);
		RunEngine::add_handler( 'scripted', $handler );

		( new RunEngine( $store ) )->run_step( 7 );

		return (array) $this->saved;
	}

	/**
	 * A run row that is waiting for a job.
	 *
	 * @param string $job   The job.
	 * @param int    $since When the series began.
	 * @param int    $tries Checks made so far.
	 * @return array<string,mixed>
	 */
	private function waiting_row( string $job, int $since, int $tries = 1 ): array {
		return [
			'state' => [
				'mine'           => 'x',
				'__plume_engine' => [
					'job'  => $job,
					'wait' => [
						'since' => $since,
						'tries' => $tries,
					],
				],
			],
		];
	}

	/**
	 * A step that ends with the same wait whatever the context says, keeping the given job.
	 *
	 * @param string $job Job id the step keeps outstanding, by acting as submit would have.
	 * @return \Closure
	 */
	private function waits_for( string $job ): \Closure {
		return static function () use ( $job ): StepResult {
			return StepResult::wait( [ 'job' => $job ], 180 );
		};
	}

	public function test_the_delay_floor_grows_with_the_time_spent_waiting(): void {
		$now = 1_800_000_000;
		// The floor and the largest random extra, for how long the series has gone on. On the first floor the
		// extra is up to five minutes, otherwise up to 10 per cent.
		$cases = [
			'first minutes'          => [ 180, 0, 600, 300 ],
			'just under an hour'     => [ 180, 3599, 600, 300 ],
			'from one hour'          => [ 180, 3600, 900, 90 ],
			'just under six hours'   => [ 180, 6 * 3600 - 1, 900, 90 ],
			'from six hours'         => [ 180, 6 * 3600, 3600, 360 ],
			'asked for more'         => [ 1800, 0, 1800, 180 ],
			'asked for less'         => [ 10, 0, 600, 300 ],
			'asked for far too much' => [ 999999, 0, 3600, 360 ],
			'negative request'       => [ -5, 0, 600, 300 ],
		];
		foreach ( $cases as $name => [ $asked, $elapsed, $base, $extra ] ) {
			for ( $i = 0; $i < 20; $i++ ) {
				$delay = RunEngine::wait_delay( $asked, $now - $elapsed, $now );
				$this->assertGreaterThanOrEqual( $base, $delay, $name );
				$this->assertLessThanOrEqual( $base + $extra, $delay, $name );
			}
		}
	}

	public function test_a_clock_that_ran_backwards_does_not_break_the_floor(): void {
		$this->assertGreaterThanOrEqual( 180, RunEngine::wait_delay( 180, 2_000_000_000, 1_800_000_000 ) );
	}

	public function test_a_wait_after_a_submit_starts_a_series_and_counts_as_a_step(): void {
		$saved = $this->step(
			[],
			static function ( RunContext $context ): StepResult {
				return StepResult::wait( [ 'mine' => 'y' ], 200 );
			}
		);

		$this->assertSame( 3, $saved['steps'] );
		$this->assertSame( RunStore::QUEUED, $saved['status'] );
		$this->assertSame( 'y', $saved['state']['mine'] );
		$this->assertSame( 1, $saved['state']['__plume_engine']['wait']['tries'] );
		$this->assertEqualsWithDelta( time(), $saved['state']['__plume_engine']['wait']['since'], 5 );
		$this->assertGreaterThanOrEqual( 200, $this->queued[0] );
	}

	public function test_a_wait_with_the_same_job_continues_the_series_without_a_step(): void {
		$since = time() - 600;
		$saved = $this->step( $this->waiting_row( self::JOB, $since, 3 ), $this->waits_for( self::JOB ) );

		$this->assertSame( 2, $saved['steps'] );
		$this->assertSame(
			[
				'since' => $since,
				'tries' => 4,
			],
			$saved['state']['__plume_engine']['wait']
		);
		$this->assertSame( self::JOB, $saved['state']['__plume_engine']['job'] );
		$this->assertSame( RunStore::QUEUED, $saved['status'] );
	}

	public function test_a_continued_wait_ignores_the_budget_and_the_step_cap(): void {
		$row           = $this->waiting_row( self::JOB, time() - 600 );
		$row['spent']  = 20;
		$row['steps']  = 20;
		$saved         = $this->step( $row, $this->waits_for( self::JOB ), 20 );

		$this->assertSame( RunStore::QUEUED, $saved['status'] );
		$this->assertSame( 20, $saved['steps'] );
	}

	public function test_a_series_that_has_waited_more_than_a_day_ends_with_its_own_code(): void {
		$saved = $this->step( $this->waiting_row( self::JOB, time() - 26 * 3600 ), $this->waits_for( self::JOB ) );

		$this->assertSame( RunStore::FAILED, $saved['status'] );
		$this->assertSame( 'results_timeout', $saved['error_code'] );
	}

	public function test_a_wait_that_no_longer_has_its_job_restarts_the_series_and_counts_as_a_step(): void {
		// A step that collected its job and then waited (for example after submitting nothing new) did work.
		$before = time() - 90000;
		$row    = [
			'state' => [
				'__plume_engine' => [
					'wait' => [
						'since' => $before,
						'tries' => 9,
					],
				],
			],
		];
		$saved  = $this->step( $row, $this->waits_for( self::OTHER ) );

		$this->assertSame( 3, $saved['steps'] );
		$this->assertSame( 1, $saved['state']['__plume_engine']['wait']['tries'] );
		$this->assertGreaterThan( $before, $saved['state']['__plume_engine']['wait']['since'] );
		$this->assertSame( RunStore::QUEUED, $saved['status'] );
	}

	public function test_a_restarted_series_is_stopped_by_the_step_cap(): void {
		$row          = [];
		$row['steps'] = 19;
		$saved        = $this->step(
			$row,
			static function ( RunContext $context ): StepResult {
				return StepResult::wait( [], 180 );
			},
			20
		);

		$this->assertSame( RunStore::STOPPED, $saved['status'] );
		$this->assertSame( 'step_limit', $saved['error_code'] );
		$this->assertSame( [], $this->queued );
	}

	public function test_a_restarted_series_is_stopped_by_the_budget(): void {
		$row           = [];
		$row['budget'] = 10;
		$saved         = $this->step(
			$row,
			static function ( RunContext $context ): StepResult {
				$context->charge( 10 );
				return StepResult::wait( [], 180 );
			}
		);

		$this->assertSame( RunStore::STOPPED, $saved['status'] );
		$this->assertSame( 'budget_reached', $saved['error_code'] );
	}

	public function test_a_step_that_does_not_wait_drops_the_series(): void {
		$saved = $this->step(
			$this->waiting_row( self::JOB, time() - 600 ),
			static function ( RunContext $context ): StepResult {
				return StepResult::next( [ 'mine' => 'z' ] );
			}
		);

		$this->assertArrayNotHasKey( 'wait', $saved['state']['__plume_engine'] ?? [] );
		$this->assertSame( 3, $saved['steps'] );
	}

	public function test_a_skill_cannot_forge_the_engine_notes_through_its_own_state(): void {
		$saved = $this->step(
			[],
			static function ( RunContext $context ): StepResult {
				return StepResult::next(
					[
						'__plume_engine' => [
							'job'  => self::JOB,
							'wait' => [
								'since' => 1,
								'tries' => 1,
							],
						],
					]
				);
			}
		);

		$this->assertArrayNotHasKey( '__plume_engine', $saved['state'] );
	}

	public function test_a_skill_cannot_extend_a_wait_by_forging_the_job_it_waits_for(): void {
		// The step names a job in its own state, but the engine's note is the context's, which only a submit sets.
		$saved = $this->step(
			$this->waiting_row( self::JOB, time() - 600 ),
			static function ( RunContext $context ): StepResult {
				return StepResult::wait( [ '__plume_engine' => [ 'job' => self::OTHER ] ], 180 );
			}
		);

		$this->assertSame( self::JOB, $saved['state']['__plume_engine']['job'] );
	}

	public function test_a_job_the_run_still_holds_survives_a_step_that_ends_the_run(): void {
		$saved = $this->step(
			$this->waiting_row( self::JOB, time() - 600 ),
			static function ( RunContext $context ): StepResult {
				return StepResult::done( 'Finished.' );
			}
		);

		$this->assertSame( RunStore::DONE, $saved['status'] );
		$this->assertSame( self::JOB, $saved['state']['__plume_engine']['job'] );
	}

	public function test_the_budget_check_before_a_step_is_skipped_while_a_wait_is_open(): void {
		$row          = $this->waiting_row( self::JOB, time() - 600 );
		$row['spent'] = 20;
		$ran          = false;
		$this->step(
			$row,
			function ( RunContext $context ) use ( &$ran ): StepResult {
				$ran = true;
				return StepResult::wait( [], 180 );
			}
		);

		$this->assertTrue( $ran );
	}

	public function test_the_budget_check_before_a_step_still_stops_a_run_that_is_not_waiting(): void {
		$ran = false;
		$this->step(
			[
				'spent' => 20,
			],
			function ( RunContext $context ) use ( &$ran ): StepResult {
				$ran = true;
				return StepResult::next( [] );
			}
		);

		$this->assertFalse( $ran );
	}
}
