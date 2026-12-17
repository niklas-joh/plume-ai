<?php
/**
 * Runs background runs one step at a time on Action Scheduler.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

use Plume\Extension\Hooks;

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
 * calls start() from it.
 *
 * @since NEXT_VERSION
 */
final class RunEngine {

	/**
	 * Action Scheduler hook of one step. Its only argument is the run id.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const STEP_HOOK = 'plume_background_run_step';

	/**
	 * Action Scheduler group of every Plume job.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const GROUP = 'plume';

	/**
	 * Steps a run may take unless the filter says otherwise.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	public const DEFAULT_MAX_STEPS = 20;

	/**
	 * What can fire a run. Only `now` and `at` start from here; the others are recorded for the
	 * agent that registers the schedule or listener.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const TRIGGERS = [ 'now', 'at', 'schedule', 'event' ];

	/**
	 * Inject the store.
	 *
	 * @since NEXT_VERSION
	 * @param RunStore $store Where runs are kept.
	 */
	public function __construct( private RunStore $store = new RunStore() ) {}

	/**
	 * Hook the engine into Action Scheduler. Called while the plugin boots.
	 *
	 * @since NEXT_VERSION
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
	 * Whether any skill has registered a handler, so the engine can run something.
	 *
	 * Runs the `plume_background_run_handlers` filter, so call it late (after plugins have loaded).
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function has_handlers(): bool {
		return [] !== ( new self() )->handlers();
	}

	/**
	 * Start a run.
	 *
	 * This does not check who is asking, only that the user the run acts as may run the skill. A
	 * caller that takes a request from a person must pass that person's own id
	 * (`get_current_user_id()`) or check `manage_options` first, never an id the request supplied.
	 *
	 * @since NEXT_VERSION
	 * @param string $skill        Skill slug a handler is registered for.
	 * @param int    $user_id      The user the run acts as.
	 * @param int    $budget       Most credits the run may spend. A run that spends none, on the site's own key, is bounded by the step cap.
	 * @param string $trigger_type One of TRIGGERS.
	 * @param string $trigger_ref  The event or schedule that fired it, or ''.
	 * @param int    $delay        Seconds to wait before the first step.
	 * @return int|\WP_Error The run id, or an error with the code unknown_skill, invalid_trigger, forbidden, queue_unavailable or run_not_saved.
	 */
	public function start( string $skill, int $user_id, int $budget, string $trigger_type = 'now', string $trigger_ref = '', int $delay = 0 ): int|\WP_Error {
		$handler = $this->handlers()[ $skill ] ?? null;
		if ( null === $handler ) {
			return new \WP_Error( 'unknown_skill', \__( 'No such skill is available to run.', 'plume' ) );
		}
		if ( ! \in_array( $trigger_type, self::TRIGGERS, true ) ) {
			return new \WP_Error( 'invalid_trigger', \__( 'That is not a way to start a run.', 'plume' ) );
		}
		if ( ! \user_can( $user_id, $handler->capability() ) ) {
			return new \WP_Error( 'forbidden', \__( 'This user may not run that skill.', 'plume' ) );
		}
		if ( ! \function_exists( 'as_enqueue_async_action' ) ) {
			return $this->queue_unavailable_error();
		}

		$run_id = $this->store->create( $skill, $user_id, max( 0, $budget ), $trigger_type, $trigger_ref );
		if ( 0 === $run_id ) {
			return new \WP_Error( 'run_not_saved', \__( 'The run could not be saved.', 'plume' ) );
		}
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
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param int $run_id Run id.
	 * @return void
	 */
	public function run_step( int $run_id ): void {
		$run = $this->store->get( $run_id );
		if ( null === $run || RunStore::QUEUED !== $run['status'] || ! $this->store->claim( $run_id ) ) {
			return;
		}

		/**
		 * Switch background runs off for the whole site. A run that meets this is paused.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Whether background runs may take a step. Default true.
		 */
		if ( true !== \apply_filters( 'plume_background_runs_enabled', true ) ) {
			$this->finish( $run_id, RunStore::RUNNING, RunStore::PAUSED, 'runs_off' );
			return;
		}

		$handler = $this->handlers()[ $run['skill'] ] ?? null;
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

		if ( $this->budget_reached( $run['spent'], $run['budget'] ) ) {
			$this->finish( $run_id, RunStore::RUNNING, RunStore::STOPPED, 'budget_reached' );
			return;
		}

		$context  = new RunContext( $run, $this->store );
		$previous = \get_current_user_id();
		\wp_set_current_user( $run['user_id'] );
		// Every managed request in the step goes to the Worker's background lane, whatever the skill does.
		BackgroundScope::enter( (int) $run['id'] );
		try {
			$result = $handler->step( $context );
		} catch ( \Throwable ) {
			$result = StepResult::fail( 'step_exception' );
		} finally {
			BackgroundScope::leave();
			\wp_set_current_user( $previous );
		}

		$this->save_step( $run, $context, $result );
	}

	/**
	 * Mark the run of an Action Scheduler job that died as failed.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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

		$steps  = (int) $run['steps'] + 1;
		$spent  = (int) $run['spent'] + $context->charged();
		$fields = [
			'steps' => $steps,
			'spent' => $spent,
			'state' => $result->state,
		];

		$status = RunStore::QUEUED;
		if ( StepResult::DONE === $result->kind ) {
			$status = RunStore::DONE;
		} elseif ( StepResult::FAIL === $result->kind ) {
			$status = RunStore::FAILED;
		} elseif ( $this->budget_reached( $spent, (int) $run['budget'] ) ) {
			$status = RunStore::STOPPED;
		} elseif ( $steps >= $this->max_steps() ) {
			$status = RunStore::STOPPED;
		}

		$fields['status'] = $status;
		if ( RunStore::QUEUED !== $status ) {
			$fields['finished_at'] = $this->store->now();
			$fields['summary']     = StepResult::DONE === $result->kind ? $result->text : '';
			$fields['error_code']  = $this->end_code( $result, $spent, (int) $run['budget'] );
		}

		// Only while still running, so a run cancelled during the step stays cancelled and queues nothing.
		if ( 1 === $this->store->update( (int) $run['id'], $fields, RunStore::RUNNING ) && RunStore::QUEUED === $status && 0 === $this->queue( (int) $run['id'] ) ) {
			// Left queued with nothing behind it, the run would wait for ever.
			$this->finish( (int) $run['id'], RunStore::QUEUED, RunStore::FAILED, 'queue_unavailable' );
		}
	}

	/**
	 * The code recorded when a run ends: the step's own, or why the engine stopped it.
	 *
	 * @since NEXT_VERSION
	 * @param StepResult $result The last step's result.
	 * @param int        $spent  Credits spent in total.
	 * @param int        $budget Credits the run may spend.
	 * @return string
	 */
	private function end_code( StepResult $result, int $spent, int $budget ): string {
		if ( StepResult::FAIL === $result->kind ) {
			return substr( $result->text, 0, 40 );
		}
		if ( StepResult::NEXT !== $result->kind ) {
			return '';
		}
		return $this->budget_reached( $spent, $budget ) ? 'budget_reached' : 'step_limit';
	}

	/**
	 * Whether a run has used its budget. A run that has spent nothing never has.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @return int
	 */
	private function max_steps(): int {
		/**
		 * Most steps one background run may take before it is stopped.
		 *
		 * @since NEXT_VERSION
		 * @param mixed $max Default 20. Treated as a whole number of at least 1.
		 */
		$max = \apply_filters( 'plume_background_run_max_steps', self::DEFAULT_MAX_STEPS );
		return \is_numeric( $max ) ? max( 1, (int) $max ) : self::DEFAULT_MAX_STEPS;
	}

	/**
	 * The standard error returned when the queue is unavailable.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_Error
	 */
	private function queue_unavailable_error(): \WP_Error {
		return new \WP_Error( 'queue_unavailable', \__( 'The job queue is not available.', 'plume' ) );
	}

	/**
	 * Queue a step.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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

	/**
	 * The skills that can run in the background, by slug.
	 *
	 * @since NEXT_VERSION
	 * @return array<string,StepHandler>
	 */
	private function handlers(): array {
		/**
		 * The handlers of the skills that may run in the background, keyed by skill slug.
		 *
		 * Part of the Extension API (capability 'background.skills'): the name is Hooks::BACKGROUND_SKILLS.
		 *
		 * @since NEXT_VERSION
		 * @param array<string,mixed> $handlers Slug to StepHandler. Anything else is ignored.
		 */
		$handlers = \apply_filters( Hooks::BACKGROUND_SKILLS, [] );
		return array_filter( (array) $handlers, static fn( $handler ): bool => $handler instanceof StepHandler );
	}
}
