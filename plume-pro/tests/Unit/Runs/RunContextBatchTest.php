<?php
/**
 * Unit tests for the batch methods of RunContext and the engine's notes they keep.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
use Plume\Pro\Runs\Drafting;
use Plume\Background\BackgroundRoute;
use Plume\Background\BackgroundScope;
use Plume\Extension\BackgroundText;
use Plume\Pro\Runs\RunContext;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Tests\Helpers\RequiresEngine;
use Plume\Tiers\WorkerConfig;

/**
 * What a skill can and cannot do with a batch job: one job at a time, only its own, and never through a forged note.
 */
class RunContextBatchTest extends TestCase {

	use RequiresEngine;

	private const JOB = '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e';

	protected function setUp(): void {
		parent::setUp();
		$this->require_engine();
		Monkey\setUp();
		WorkerConfig::reset_memo();
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );
		Functions\when( '__' )->returnArg();
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'user_can' )->justReturn( true );
	}

	protected function tearDown(): void {
		$this->use_route( null );
		BackgroundScope::leave();
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * A run row.
	 *
	 * @param array<string,mixed> $state Stored state.
	 * @param int                 $steps Steps finished.
	 * @return array<string,mixed>
	 */
	private function run_row( array $state = [], int $steps = 1 ): array {
		return [
			'id'      => 7,
			'user_id' => 1,
			'steps'   => $steps,
			'state'   => $state,
			'budget'  => 20,
			'spent'   => 0,
			'tainted' => 0,
		];
	}

	/**
	 * A managed Claude provider the test can script.
	 *
	 * @return \Mockery\MockInterface&ClaudeProvider
	 */
	private function claude() {
		$claude = Mockery::mock( ClaudeProvider::class );
		$claude->shouldReceive( 'get_default_model' )->andReturn( 'claude-sonnet-4-6' );

		return $claude;
	}

	/**
	 * A context over the run whose drafting uses the given provider as the managed Claude route.
	 *
	 * @param array<string,mixed> $run    Run row.
	 * @param ClaudeProvider      $claude Provider for submits and collects.
	 * @param bool                $batch  What the route says about batch.
	 * @return RunContext
	 */
	private function context( array $run, ClaudeProvider $claude, bool $batch = true ): RunContext {
		$route = Mockery::mock( BackgroundRoute::class );
		$route->shouldReceive( 'resolve' )->andReturn(
			[
				'provider' => $claude,
				'managed'  => true,
				'skip'     => '',
			]
		);
		$route->shouldReceive( 'batch_available' )->andReturn( $batch );
		$route->shouldReceive( 'managed_claude' )->andReturn( $claude );

		$this->use_route( $route );
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );
		Functions\when( 'get_user_meta' )->justReturn( '' );

		$store = Mockery::mock( RunStore::class );

		return new RunContext( $run, $store, new Drafting( $store ) );
	}

	/**
	 * Point the free plugin's background text at a scripted route, or back at its own.
	 *
	 * @param BackgroundRoute|null $route Route.
	 */
	private function use_route( ?BackgroundRoute $route ): void {
		( new \ReflectionProperty( BackgroundText::class, 'route' ) )->setValue( null, $route );
	}

	/**
	 * A succeeded answer for collect_job().
	 *
	 * @param string $content Reply text.
	 * @param int    $credits Credits charged.
	 * @return array<string,mixed>
	 */
	private function succeeded( string $content, int $credits ): array {
		return [
			'state'    => 'succeeded',
			'response' => new CompletionResponse( $content, 'claude-sonnet-4-6', 1, 1, [], null, 0, 0, $credits ),
			'credits'  => $credits,
		];
	}

	public function test_a_submitted_job_is_recorded_as_its_id_and_the_skill_state_never_shows_the_notes(): void {
		$claude = $this->claude();
		$claude->shouldReceive( 'submit_job' )->once()->andReturn(
			[
				'job_id'      => self::JOB,
				'retry_after' => 180,
			]
		);
		$context = $this->context( $this->run_row( [ 'mine' => 1 ] ), $claude );

		$result = $context->submit_draft( 'A title' );

		$this->assertSame(
			[
				'job'         => self::JOB,
				'retry_after' => 180,
			],
			$result
		);
		$this->assertSame( [ 'job' => self::JOB ], $context->engine_state() );
		$this->assertSame( [ 'mine' => 1 ], $context->state() );
	}

	public function test_a_second_submit_is_refused_and_nothing_is_sent(): void {
		$claude = $this->claude();
		$claude->shouldNotReceive( 'submit_job' );
		$context = $this->context( $this->run_row( [ '__plume_engine' => [ 'job' => self::JOB ] ] ), $claude );

		$this->assertSame( 'background_job_pending', $context->submit_draft( 'A title' )['error'] );
		$this->assertSame( 'background_job_pending', $context->submit_ideas( [ '2026-12-24' ] )['error'] );
	}

	public function test_a_job_id_the_run_did_not_submit_is_unknown_and_nothing_is_sent(): void {
		$claude = $this->claude();
		$claude->shouldNotReceive( 'collect_job' );
		$context = $this->context( $this->run_row( [ '__plume_engine' => [ 'job' => self::JOB ] ] ), $claude );

		$others = [
			'another well formed id' => '11111111-2222-4333-8444-555555555555',
			'empty'                  => '',
			'upper case'             => strtoupper( self::JOB ),
			'trailing newline'       => self::JOB . "\n",
			'leading space'          => ' ' . self::JOB,
			'a path'                 => '../' . self::JOB,
		];
		foreach ( $others as $name => $job ) {
			$this->assertSame( 'background_job_not_found', $context->collect_draft( $job )['error'], $name );
			$this->assertSame( 'background_job_not_found', $context->collect_ideas( $job, [ '2026-12-24' ] )['error'], $name );
		}
	}

	public function test_a_run_with_no_job_cannot_collect_one_a_skill_made_up(): void {
		$claude = $this->claude();
		$claude->shouldNotReceive( 'collect_job' );

		$this->assertSame( 'background_job_not_found', $this->context( $this->run_row(), $claude )->collect_draft( self::JOB )['error'] );
	}

	public function test_a_stored_note_that_is_not_a_job_id_is_dropped(): void {
		$claude = $this->claude();
		$claude->shouldNotReceive( 'collect_job' );
		$forged  = [
			'__plume_engine' => [
				'job'  => '../../etc/passwd',
				'wait' => [
					'since' => 0,
					'tries' => 3,
				],
			],
		];
		$context = $this->context( $this->run_row( $forged ), $claude );

		$this->assertSame( [], $context->engine_state() );
		$this->assertSame( 'background_job_not_found', $context->collect_draft( '../../etc/passwd' )['error'] );
	}

	public function test_a_pending_answer_keeps_the_job_and_asks_for_a_wait(): void {
		$claude = $this->claude();
		$claude->shouldReceive( 'collect_job' )->once()->with( self::JOB )->andReturn(
			[
				'state'       => 'pending',
				'retry_after' => 240,
				'credits'     => 0,
			]
		);
		$context = $this->context( $this->run_row( [ '__plume_engine' => [ 'job' => self::JOB ] ] ), $claude );

		$result = $context->collect_draft( self::JOB );

		$this->assertSame(
			[
				'pending'     => true,
				'retry_after' => 240,
			],
			$result
		);
		$this->assertSame( [ 'job' => self::JOB ], $context->engine_state() );
		$this->assertSame( 0, $context->charged() );
	}

	public function test_a_settled_answer_clears_the_job_and_its_credits_reach_the_run(): void {
		$claude = $this->claude();
		$claude->shouldReceive( 'collect_job' )->once()->andReturn( $this->succeeded( 'A post.', 5 ) );
		$context = $this->context( $this->run_row( [ '__plume_engine' => [ 'job' => self::JOB ] ] ), $claude );

		$result = $context->collect_draft( self::JOB );

		$this->assertSame( [ 'content' => 'A post.' ], $result );
		$this->assertArrayNotHasKey( 'job', $context->engine_state() );
		$this->assertSame( 5, $context->charged() );
		$this->assertSame( 15, $context->remaining() );
	}

	public function test_an_empty_answer_that_settled_still_reports_credits_and_clears_the_job(): void {
		$claude = $this->claude();
		$claude->shouldReceive( 'collect_job' )->once()->andReturn( $this->succeeded( '  ', 5 ) );
		$context = $this->context( $this->run_row( [ '__plume_engine' => [ 'job' => self::JOB ] ] ), $claude );

		$result = $context->collect_draft( self::JOB );

		$this->assertSame( 'post_empty', $result['error'] );
		$this->assertArrayNotHasKey( 'settled', $result );
		$this->assertSame( [], $context->engine_state() );
		$this->assertSame( 5, $context->charged() );
	}

	public function test_a_lost_job_is_cleared_so_the_run_is_not_stuck_on_it(): void {
		$claude = $this->claude();
		$claude->shouldReceive( 'collect_job' )->once()->andThrow( new ProviderException( 'x', 'claude', 0, [], null, 'background_job_not_found' ) );
		$context = $this->context( $this->run_row( [ '__plume_engine' => [ 'job' => self::JOB ] ] ), $claude );

		$this->assertSame( 'background_job_not_found', $context->collect_draft( self::JOB )['error'] );
		$this->assertSame( [], $context->engine_state() );
	}

	public function test_a_collect_that_could_not_ask_leaves_the_job_outstanding(): void {
		$claude = $this->claude();
		$claude->shouldReceive( 'collect_job' )->once()->andThrow( new ProviderException( 'x', 'claude', 0, [], null, 'background_busy' ) );
		$context = $this->context( $this->run_row( [ '__plume_engine' => [ 'job' => self::JOB ] ] ), $claude );

		$this->assertSame( 'background_busy', $context->collect_draft( self::JOB )['error'] );
		$this->assertSame( [ 'job' => self::JOB ], $context->engine_state() );
	}

	public function test_a_submit_that_may_have_been_sent_marks_the_run_and_blocks_every_other_route(): void {
		$claude = $this->claude();
		$claude->shouldReceive( 'submit_job' )->once()->andThrow( new ProviderException( 'x', 'claude', 0, [ 'uncertain' => true ], null, 'background_busy' ) );
		$claude->shouldNotReceive( 'complete' );
		$context = $this->context( $this->run_row(), $claude );

		$first = $context->submit_draft( 'A title' );

		$this->assertSame( 'background_busy', $first['error'] );
		$this->assertArrayNotHasKey( 'uncertain', $first );
		$this->assertTrue( $context->engine_state()['uncertain'] );
		$this->assertSame( 'background_job_pending', $context->draft( 'A title' )['error'] );
		$this->assertSame( 'background_job_pending', $context->ideas( [ '2026-12-24' ] )['error'] );
		$this->assertSame( 'background_job_pending', $context->submit_ideas( [ '2026-12-24' ] )['error'] );
	}

	public function test_a_refusal_that_proves_nothing_was_accepted_does_not_mark_the_run(): void {
		$claude = $this->claude();
		$claude->shouldReceive( 'submit_job' )->once()->andThrow( new ProviderException( 'x', 'claude', 0, [], null, 'background_unbilled_limit' ) );
		$context = $this->context( $this->run_row(), $claude );

		$result = $context->submit_draft( 'A title' );

		$this->assertSame( 'background_unbilled_limit', $result['error'] );
		$this->assertTrue( $result['use_sync'] );
		$this->assertSame( [], $context->engine_state() );
	}

	public function test_a_stored_uncertain_note_still_blocks_the_next_step(): void {
		$claude = $this->claude();
		$claude->shouldNotReceive( 'complete' );
		$context = $this->context( $this->run_row( [ '__plume_engine' => [ 'uncertain' => true ] ] ), $claude );

		$this->assertSame( 'background_job_pending', $context->draft( 'A title' )['error'] );
	}

	public function test_a_submit_in_the_last_step_a_run_may_take_is_refused_and_nothing_is_sent(): void {
		$claude = $this->claude();
		$claude->shouldNotReceive( 'submit_job' );

		$result = $this->context( $this->run_row( [], 19 ), $claude )->submit_draft( 'A title' );

		$this->assertSame( 'background_run_limit', $result['error'] );
	}

	public function test_a_run_that_cannot_pay_the_batch_fee_sends_nothing(): void {
		$claude = $this->claude();
		$claude->shouldNotReceive( 'submit_job' );
		$row           = $this->run_row();
		$row['budget'] = 4;

		$this->assertSame( 'background_run_limit', $this->context( $row, $claude )->submit_draft( 'A title' )['error'] );
	}

	public function test_the_engine_notes_are_read_and_written_over_whatever_a_skill_stored(): void {
		$state = RunContext::with_engine_state(
			[
				'mine'           => 1,
				'__plume_engine' => [ 'job' => '../forged' ],
			],
			[ 'job' => self::JOB ]
		);

		$this->assertSame( [ 'job' => self::JOB ], $state['__plume_engine'] );
		$this->assertSame( [ 'mine' => 1 ], array_diff_key( $state, [ '__plume_engine' => 1 ] ) );
		$this->assertArrayNotHasKey( '__plume_engine', RunContext::with_engine_state( $state, [] ) );
	}

	public function test_reading_the_notes_keeps_a_wait_with_a_start_time_only(): void {
		$read = RunContext::read_engine_state(
			[
				'__plume_engine' => [
					'job'  => self::JOB,
					'wait' => [
						'since' => '1700000000',
						'tries' => '2',
					],
				],
			]
		);

		$this->assertSame(
			[
				'job'  => self::JOB,
				'wait' => [
					'since' => 1700000000,
					'tries' => 2,
				],
			],
			$read
		);
		$this->assertSame( [], RunContext::read_engine_state( [ '__plume_engine' => 'junk' ] ) );
		$this->assertSame( [], RunContext::read_engine_state( [ '__plume_engine' => [ 'wait' => [ 'tries' => 1 ] ] ] ) );
	}
}
