<?php
/**
 * Runs background runs one step at a time on Action Scheduler.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Starts, steps and stops background runs.
 *
 * A run is one execution of a skill for a named user, with a credit budget. It runs one step per
 * Action Scheduler job and saves its state between steps, so no single request runs for long. A
 * background run is not a chat streaming turn (Rest\RunControl).
 *
 * Nothing in the engine can start by itself: the first agent that needs a schedule or an event
 * calls start() from it. A skill registers with add_handler().
 *
 * @since 2.5.0
 */
final class RunEngine {

	/**
	 * Action Scheduler hook of one step. Its only argument is the run id.
	 *
	 * @since 2.5.0
	 * @var string
	 */
	public const STEP_HOOK = 'plume_background_run_step';

	/**
	 * Action Scheduler group of every Plume job.
	 *
	 * @since 2.5.0
	 * @var string
	 */
	public const GROUP = 'plume';

	/**
	 * Steps a run may take unless the filter says otherwise.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const DEFAULT_MAX_STEPS = 20;

	/**
	 * Most steps a LongRun may ask for.
	 *
	 * @since NEXT_VERSION
	 */
	private const LONG_RUN_MAX_STEPS = 200;

	/**
	 * Shortest wait between two checks for a batch job, in seconds. The Worker asks Anthropic no more often
	 * than this (`BATCH_POLL_SECONDS`), so a shorter wait would only be answered with the stored state.
	 *
	 * @since 2.6.0
	 * @var int
	 */
	private const WAIT_MIN_SECONDS = 180;

	/**
	 * Longest wait a skill may ask for, in seconds. The delay can still grow past it, see wait_delay().
	 *
	 * @since 2.6.0
	 * @var int
	 */
	private const WAIT_MAX_SECONDS = 3600;

	/**
	 * Longest a run may wait for results in a row, in seconds. Anthropic promises a batch within 24 hours and
	 * the Worker allows one hour of grace on top. There is no filter: a filter would let a site wait for ever.
	 *
	 * @since 2.6.0
	 * @var int
	 */
	private const WAIT_LIMIT_SECONDS = 26 * 3600;

	/**
	 * Shortest wait in the first hour, in seconds. Most batch jobs finish within it, and each check is a request.
	 *
	 * @since 2.6.0
	 * @var int
	 */
	private const WAIT_FIRST_FLOOR_SECONDS = 600;

	/**
	 * Most random seconds added to a wait at the first hour's floor, so sites do not check in step.
	 *
	 * @since 2.6.0
	 * @var int
	 */
	private const WAIT_FIRST_JITTER_SECONDS = 300;

	/**
	 * Most runs reconcile() looks at in one go.
	 *
	 * @since 2.6.0
	 * @var int
	 */
	private const RECONCILE_LIMIT = 100;

	/**
	 * The skills that may run, by slug.
	 *
	 * @var array<string,StepHandler>
	 */
	private static array $handlers = [];

	/**
	 * What can fire a run. Only `now` and `at` start from here; the others are recorded for the
	 * agent that registers the schedule or listener.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	public const TRIGGERS = [ 'now', 'at', 'schedule', 'event' ];

	/**
	 * Inject the store.
	 *
	 * @since 2.5.0
	 * @param RunStore $store Where runs are kept.
	 */
	public function __construct( private RunStore $store = new RunStore() ) {}

	/**
	 * Hook the engine into Action Scheduler. Called while the plugin boots.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register(): void {
		$engine = new self();
		\add_action( self::STEP_HOOK, [ $engine, 'run_step' ] );
		// A step that dies (fatal error, timeout) never reports back, so these mark its run failed.
		\add_action( 'action_scheduler_unexpected_shutdown', [ $engine, 'on_action_died' ] );
		\add_action( 'action_scheduler_failed_action', [ $engine, 'on_action_died' ] );
	}

	/**
	 * Let a skill run in the background.
	 *
	 * @since 2.6.0
	 * @param string      $slug    The skill's slug, as runs are stored.
	 * @param StepHandler $handler Its code.
	 * @return void
	 */
	public static function add_handler( string $slug, StepHandler $handler ): void {
		self::$handlers[ $slug ] = $handler;
	}

	/**
	 * Forget every handler. For tests only.
	 *
	 * @internal
	 * @since 2.6.0
	 * @return void
	 */
	public static function reset_handlers(): void {
		self::$handlers = [];
	}

	/**
	 * Whether any skill has registered a handler, so the engine can run something.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public static function has_handlers(): bool {
		return [] !== self::$handlers;
	}

	/**
	 * Start a run.
	 *
	 * This does not check who is asking, only that the user the run acts as may run the skill. A
	 * caller that takes a request from a person must pass that person's own id
	 * (`get_current_user_id()`) or check `manage_options` first, never an id the request supplied.
	 *
	 * @since 2.5.0
	 * @param string $skill        Skill slug a handler is registered for.
	 * @param int    $user_id      The user the run acts as.
	 * @param int    $budget       Most credits the run may spend. A run that spends none, on the site's own key, is bounded by the step cap.
	 * @param string $trigger_type One of TRIGGERS.
	 * @param string $trigger_ref  The event or schedule that fired it, or ''.
	 * @param int    $delay        Seconds to wait before the first step.
	 * @return int|\WP_Error The run id, or an error with the code unknown_skill, invalid_trigger, forbidden, queue_unavailable or run_not_saved.
	 */
	public function start( string $skill, int $user_id, int $budget, string $trigger_type = 'now', string $trigger_ref = '', int $delay = 0 ): int|\WP_Error {
		$handler = self::$handlers[ $skill ] ?? null;
		if ( null === $handler ) {
			return new \WP_Error( 'unknown_skill', \__( 'No such skill is available to run.', 'plume-pro' ) );
		}
		if ( ! \in_array( $trigger_type, self::TRIGGERS, true ) ) {
			return new \WP_Error( 'invalid_trigger', \__( 'That is not a way to start a run.', 'plume-pro' ) );
		}
		if ( ! \user_can( $user_id, $handler->capability() ) ) {
			return new \WP_Error( 'forbidden', \__( 'This user may not run that skill.', 'plume-pro' ) );
		}
		if ( ! \function_exists( 'as_enqueue_async_action' ) ) {
			return $this->queue_unavailable_error();
		}

		// A run asked to wait is upcoming, not running, until its time comes.
		if ( $delay > 0 && 'now' === $trigger_type ) {
			$trigger_type = 'at';
		}

		$run_id = $this->store->create( $skill, $user_id, max( 0, $budget ), $trigger_type, $trigger_ref );
		if ( 0 === $run_id ) {
			return new \WP_Error( 'run_not_saved', \__( 'The run could not be saved.', 'plume-pro' ) );
		}
		// From here on there is data to keep tidy, and a run can start from cron, where admin_init never fires.
		RunRetention::maybe_schedule();
		if ( 0 === $this->queue( $run_id, max( 0, $delay ) ) ) {
			$this->finish( $run_id, RunStore::QUEUED, RunStore::FAILED, 'queue_unavailable' );
			return $this->queue_unavailable_error();
		}

		return $run_id;
	}

	/**
	 * Stop a run for good, including the step that is queued for it.
	 *
	 * Like start(), it checks nothing about the caller: whoever offers it to a person must check
	 * that the person owns the run or manages the site. A step already running when this is called
	 * can still add proposals, so whatever applies a proposal must refuse those of a run that is
	 * cancelled or failed.
	 *
	 * @since 2.5.0
	 * @param int $run_id Run id.
	 * @return bool Whether the run was live and is now cancelled.
	 */
	public function cancel( int $run_id ): bool {
		$cancelled = $this->store->cancel( $run_id );
		if ( $cancelled && \function_exists( 'as_unschedule_all_actions' ) ) {
			\as_unschedule_all_actions( self::STEP_HOOK, [ $run_id ], self::GROUP );
		}
		return $cancelled;
	}

	/**
	 * Run one step. Action Scheduler calls this; a second call for a run that is not queued does nothing.
	 *
	 * Whatever fails after the run is claimed, the run ends as failed: a run left `running` would wait for ever.
	 *
	 * @since 2.5.0
	 * @param int $run_id Run id.
	 * @return void
	 */
	public function run_step( int $run_id ): void {
		$run = $this->store->get( $run_id );
		if ( null === $run || RunStore::QUEUED !== $run['status'] || ! $this->store->claim( $run_id ) ) {
			return;
		}

		$context = null;
		try {
			// Read again now the run is this step's: another worker may have saved a step since the first read.
			$run = $this->store->get( $run_id ) ?? $run;
			$this->take_step( $run, $context );
		} catch ( \Throwable ) {
			$fields = [
				'status'      => RunStore::FAILED,
				'error_code'  => 'step_exception',
				'finished_at' => $this->store->now(),
			];
			/**
			 * Set by take_step() before anything there can throw.
			 *
			 * @var RunContext|null $context
			 */
			if ( null !== $context ) {
				// The step ran, so what it was charged stays counted.
				$fields['spent'] = (int) $run['spent'] + $context->charged();
				$fields['steps'] = (int) $run['steps'] + 1;
			}
			$this->store->update( $run_id, $fields, RunStore::RUNNING );
		}
	}

	/**
	 * Check that a claimed run may take its step, run it and save what it did.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $run     The claimed run.
	 * @param RunContext|null     $context Set to the step's context once there is one, for the caller's clean-up.
	 * @return void
	 */
	private function take_step( array $run, ?RunContext &$context ): void {
		$run_id = (int) $run['id'];

		/**
		 * Switch background runs off for the whole site. A run that meets this is paused.
		 *
		 * @since 2.5.0
		 * @param bool $enabled Whether background runs may take a step. Default true.
		 */
		if ( true !== \apply_filters( 'plume_background_runs_enabled', true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A filter Plume has had since 2.5.0.
			$this->finish( $run_id, RunStore::RUNNING, RunStore::PAUSED, 'runs_off' );
			return;
		}

		$handler = self::$handlers[ $run['skill'] ] ?? null;
		if ( null === $handler ) {
			$this->finish( $run_id, RunStore::RUNNING, RunStore::FAILED, 'unknown_skill' );
			return;
		}

		// The person may have been deleted or demoted since the run was queued.
		if ( false === \get_userdata( $run['user_id'] ) ) {
			$this->finish( $run_id, RunStore::RUNNING, RunStore::PAUSED, 'user_gone' );
			return;
		}
		if ( ! \user_can( $run['user_id'], $handler->capability() ) ) {
			$this->finish( $run_id, RunStore::RUNNING, RunStore::PAUSED, 'capability_lost' );
			return;
		}

		// While a wait is open the budget check is skipped: collecting a job costs nothing the run has not
		// already reserved, and stopping now would waste a job that is paid for at the Worker.
		$waiting = isset( RunContext::read_engine_state( $run['state'] )['wait'] );
		if ( ! $waiting && $this->budget_reached( $run['spent'], $run['budget'] ) ) {
			$this->finish( $run_id, RunStore::RUNNING, RunStore::STOPPED, 'budget_reached' );
			return;
		}

		$context  = new RunContext( $run, $this->store );
		$previous = \get_current_user_id();
		\wp_set_current_user( $run['user_id'] );
		try {
			$result = $handler->step( $context );
		} catch ( \Throwable ) {
			$result = StepResult::fail( 'step_exception' );
		} finally {
			\wp_set_current_user( $previous );
		}

		$this->save_step( $run, $context, $result );
	}

	/**
	 * Mark the run of an Action Scheduler job that died as failed.
	 *
	 * @since 2.5.0
	 * @param int|string $action_id Action Scheduler action id.
	 * @return void
	 */
	public function on_action_died( $action_id ): void {
		if ( ! \class_exists( 'ActionScheduler' ) ) {
			return;
		}
		$action = \ActionScheduler::store()->fetch_action( (string) $action_id );
		if ( self::STEP_HOOK !== $action->get_hook() ) {
			return;
		}
		$args = $action->get_args();
		$this->finish( (int) ( $args[0] ?? 0 ), RunStore::RUNNING, RunStore::FAILED, 'step_died' );
	}

	/**
	 * Save what a step did, then queue the next step or end the run.
	 *
	 * A run's state holds the skill's own state and, under one key the skill cannot set, the engine's notes
	 * (see RunContext::read_engine_state()): the batch job it waits for and when its series of waits began.
	 * The notes are written back on every path, so the skill contract cannot forge them.
	 *
	 * A series of waits belongs to one job. It continues, adding no step and skipping the budget and step
	 * cap checks, while a step returns WAIT with the same job outstanding that it started with: that step
	 * collected nothing. Anything else restarts it, so the step counts and is checked like any other, and a
	 * new series begins if the result is WAIT. A chain of collect then submit steps therefore cannot run past
	 * the budget or the cap. A series may last WAIT_LIMIT_SECONDS.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $run     The run as the step started.
	 * @param RunContext          $context The step's context, which holds what it charged.
	 * @param StepResult          $result  What the step decided.
	 * @return void
	 */
	private function save_step( array $run, RunContext $context, StepResult $result ): void {
		// State that cannot be stored (invalid UTF-8 from fetched text) would be lost without a sign.
		if ( false === \wp_json_encode( $result->state ) ) {
			$result = StepResult::fail( 'state_not_saved' );
		}

		$before = RunContext::read_engine_state( (array) $run['state'] );
		$notes  = $context->engine_state();
		unset( $notes['wait'] );
		$now       = time();
		$waits     = StepResult::WAIT === $result->kind;
		$continues = $waits && isset( $before['wait'], $notes['job'] ) && ( $before['job'] ?? null ) === $notes['job'];
		$since     = $continues ? $before['wait']['since'] : $now;
		if ( $waits ) {
			$notes['wait'] = [
				'since' => $since,
				'tries' => ( $continues ? $before['wait']['tries'] : 0 ) + 1,
			];
		}

		$steps  = (int) $run['steps'] + ( $continues ? 0 : 1 );
		$spent  = (int) $run['spent'] + $context->charged();
		$fields = [
			'steps' => $steps,
			'spent' => $spent,
			'state' => RunContext::with_engine_state( $result->state, $notes ),
		];

		$status = RunStore::QUEUED;
		$code   = '';
		$delay  = 0;
		if ( StepResult::DONE === $result->kind ) {
			$status = RunStore::DONE;
		} elseif ( StepResult::FAIL === $result->kind ) {
			$status = RunStore::FAILED;
		} elseif ( $continues ) {
			if ( $now - $since >= self::WAIT_LIMIT_SECONDS ) {
				$status = RunStore::FAILED;
				$code   = 'results_timeout';
			} else {
				$delay = self::wait_delay( $result->delay, $since, $now );
			}
		} elseif ( $this->budget_reached( $spent, (int) $run['budget'] ) ) {
			$status = RunStore::STOPPED;
		} elseif ( $steps >= self::cap_for( (string) $run['skill'] ) ) {
			$status = RunStore::STOPPED;
		} elseif ( $waits ) {
			$delay = self::wait_delay( $result->delay, $now, $now );
		} else {
			$delay = $result->delay;
		}

		$fields['status'] = $status;
		if ( RunStore::QUEUED !== $status ) {
			$fields['finished_at'] = $this->store->now();
			$fields['summary']     = StepResult::DONE === $result->kind ? $result->text : '';
			$fields['error_code']  = '' !== $code ? $code : $this->end_code( $result, $spent, (int) $run['budget'] );
		}

		// Only while still running, so a run cancelled during the step stays cancelled and queues nothing.
		if ( 1 !== $this->store->update( (int) $run['id'], $fields, RunStore::RUNNING ) ) {
			// The database refused the row, for example a value too long for its column. End the run with the
			// small columns alone. A cancelled run is not `running`, so it is left as it is.
			$this->store->update(
				(int) $run['id'],
				[
					'status'      => RunStore::FAILED,
					'error_code'  => 'state_not_saved',
					'steps'       => $steps,
					'spent'       => $spent,
					'finished_at' => $this->store->now(),
				],
				RunStore::RUNNING
			);
			return;
		}
		if ( RunStore::QUEUED === $status && 0 === $this->queue( (int) $run['id'], $delay ) ) {
			// Left queued with nothing behind it, the run would wait for ever.
			$this->finish( (int) $run['id'], RunStore::QUEUED, RunStore::FAILED, 'queue_unavailable' );
		}
	}

	/**
	 * Put right the runs that have no job behind them.
	 *
	 * A process killed outright, or a queue that was emptied, leaves a run nothing will ever touch again. A
	 * `running` one is failed, because its step may have done part of its work. A `queued` one is queued again,
	 * unless it is older than a run may wait: then the plugin was switched off for a while, and carrying on
	 * would spend credits on a week that has passed.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public function reconcile(): void {
		if ( ! RunPresenter::queue_available() || ! \function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$too_old = gmdate( 'Y-m-d H:i:s', time() - self::WAIT_LIMIT_SECONDS );
		foreach ( $this->store->open_runs( self::RECONCILE_LIMIT ) as $run ) {
			// Pending or in progress.
			if ( \as_has_scheduled_action( self::STEP_HOOK, [ $run['id'] ], self::GROUP ) ) {
				continue;
			}
			if ( RunStore::RUNNING === $run['status'] ) {
				$this->finish( $run['id'], RunStore::RUNNING, RunStore::FAILED, 'step_died' );
			} elseif ( $run['created_at'] < $too_old ) {
				$this->finish( $run['id'], RunStore::QUEUED, RunStore::FAILED, 'run_interrupted' );
			} else {
				$this->queue( $run['id'] );
			}
		}
	}

	/**
	 * Seconds to wait before the next check for a batch job.
	 *
	 * The skill's request is kept between WAIT_MIN_SECONDS and WAIT_MAX_SECONDS, then raised to a floor that
	 * grows with the wait: 10 minutes in the first hour, 15 minutes from one to six hours, an hour after that.
	 * Most batches are done inside the first hour, and the 26 hour limit is the one limit. A random extra
	 * keeps sites from checking in step: up to 5 minutes when the delay lands exactly at the first-hour
	 * floor (10 minutes), up to 10 per cent otherwise. The delay never exceeds about an hour and six minutes.
	 *
	 * Public so it can be tested. It is not part of the Extension API.
	 *
	 * @since 2.6.0
	 * @param int $requested Seconds the skill asked for.
	 * @param int $since     Unix time the series of waits began.
	 * @param int $now       Unix time now.
	 * @return int Seconds.
	 */
	public static function wait_delay( int $requested, int $since, int $now ): int {
		$asked   = max( self::WAIT_MIN_SECONDS, min( self::WAIT_MAX_SECONDS, $requested ) );
		$elapsed = max( 0, $now - $since );
		if ( $elapsed >= 6 * 3600 ) {
			$floor = 3600;
		} elseif ( $elapsed >= 3600 ) {
			$floor = 900;
		} else {
			$floor = self::WAIT_FIRST_FLOOR_SECONDS;
		}
		$delay = max( $asked, $floor );

		return $delay + random_int( 0, self::WAIT_FIRST_FLOOR_SECONDS === $delay ? self::WAIT_FIRST_JITTER_SECONDS : intdiv( $delay, 10 ) );
	}

	/**
	 * The code recorded when a run ends: the step's own, or why the engine stopped it.
	 *
	 * @since 2.5.0
	 * @param StepResult $result The last step's result.
	 * @param int        $spent  Credits spent in total.
	 * @param int        $budget Credits the run may spend.
	 * @return string
	 */
	private function end_code( StepResult $result, int $spent, int $budget ): string {
		if ( StepResult::FAIL === $result->kind ) {
			return function_exists( 'mb_substr' ) ? mb_substr( $result->text, 0, 40 ) : substr( $result->text, 0, 40 );
		}
		if ( ! in_array( $result->kind, [ StepResult::NEXT, StepResult::WAIT ], true ) ) {
			return '';
		}
		return $this->budget_reached( $spent, $budget ) ? 'budget_reached' : 'step_limit';
	}

	/**
	 * Whether a run has used its budget. A run that has spent nothing never has.
	 *
	 * @since 2.5.0
	 * @param int $spent  Credits spent.
	 * @param int $budget Credits allowed.
	 * @return bool
	 */
	private function budget_reached( int $spent, int $budget ): bool {
		return $spent > 0 && $spent >= $budget;
	}

	/**
	 * Most steps a run may take.
	 *
	 * Public so a step can refuse to submit a batch job it would have no step left to collect. It is not
	 * part of the Extension API.
	 *
	 * @since 2.5.0
	 * @since 2.6.0 Public and static.
	 * @return int
	 */
	public static function step_cap(): int {
		/**
		 * Most steps one background run may take before it is stopped.
		 *
		 * @since 2.5.0
		 * @param mixed $max Default 20. Treated as a whole number of at least 1.
		 */
		$max = \apply_filters( 'plume_background_run_max_steps', self::DEFAULT_MAX_STEPS ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A filter Plume has had since 2.5.0.
		return \is_numeric( $max ) ? max( 1, (int) $max ) : self::DEFAULT_MAX_STEPS;
	}

	/**
	 * Whether a skill looks through a whole site and proposes nothing.
	 *
	 * @since NEXT_VERSION
	 * @param string $slug The skill.
	 */
	public static function is_long( string $slug ): bool {
		return ( self::$handlers[ $slug ] ?? null ) instanceof LongRun;
	}

	/**
	 * Most steps a run of this skill may take.
	 *
	 * @since NEXT_VERSION
	 * @param string $slug The skill.
	 */
	private static function cap_for( string $slug ): int {
		$handler = self::$handlers[ $slug ] ?? null;

		return $handler instanceof LongRun ? max( self::step_cap(), min( self::LONG_RUN_MAX_STEPS, $handler->max_steps() ) ) : self::step_cap();
	}

	/**
	 * The standard error returned when the queue is unavailable.
	 *
	 * @since 2.5.0
	 * @return \WP_Error
	 */
	private function queue_unavailable_error(): \WP_Error {
		return new \WP_Error( 'queue_unavailable', \__( 'The job queue is not available.', 'plume-pro' ) );
	}

	/**
	 * Queue a step.
	 *
	 * @since 2.5.0
	 * @param int $run_id Run id.
	 * @param int $delay  Seconds to wait first.
	 * @return int Action Scheduler's action id, or 0 when it could not be queued.
	 */
	private function queue( int $run_id, int $delay = 0 ): int {
		if ( $delay > 0 ) {
			return (int) \as_schedule_single_action( time() + $delay, self::STEP_HOOK, [ $run_id ], self::GROUP );
		}
		return (int) \as_enqueue_async_action( self::STEP_HOOK, [ $run_id ], self::GROUP );
	}

	/**
	 * End a run that has not saved a step: record why, only while it still has the expected status.
	 *
	 * @since 2.5.0
	 * @param int    $run_id Run id.
	 * @param string $from   Status the run must have.
	 * @param string $status Status to leave it in.
	 * @param string $code   Why.
	 * @return void
	 */
	private function finish( int $run_id, string $from, string $status, string $code ): void {
		$this->store->update(
			$run_id,
			[
				'status'      => $status,
				'error_code'  => $code,
				'finished_at' => $this->store->now(),
			],
			$from
		);
	}
}
