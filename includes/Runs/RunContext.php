<?php
/**
 * What one step of a background run may do.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

use Plume\Proxy\ProxyClient;
use Plume\Tools\ScheduleDate;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolGate;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A step's only way to read or change the site, so the safety rules live in one place.
 *
 * Every call goes through the same ToolGate as the chat, as the run's user, so a tool the
 * site owner switched off, a capability the user has lost and invalid arguments are refused
 * on every call. Beyond that:
 *
 *  - A read runs, and taints the run unless the tool says its result is not outside text.
 *  - A write never runs. It is saved as a proposal for a person to decide. Anything the tool
 *    does not say is a read counts as a write, and anything it does not say is trusted
 *    counts as outside text, so a tool that forgot its labels is held back, not let through.
 *  - A tainted run, one that has read text written by others, can only ever propose. Today
 *    no run acts at all; the rule is recorded now so acting cannot be added without it.
 *
 * Extension API contract class. `state()`, `charge()`, `remaining()`, `taint()` and `call()` (capability
 * 'background.skills'), `free_days()`, `ideas()` and `draft()` (capability 'background.drafting', frozen:
 * a later method gets a capability of its own) and `submit_ideas()`, `collect_ideas()`, `submit_draft()` and
 * `collect_draft()` (capability 'background.batch') are listed in `includes/Extension/manifest.json` and may
 * not change within an API major. Everything else, including the constructor, `run_id()`, `user_id()`,
 * `steps()`, `is_tainted()`, `charged()` and `engine_state()`, belongs to the engine and is not promised.
 *
 * @since 2.5.0
 */
final class RunContext {

	/**
	 * Where the engine keeps its own notes in a run's state: the job a run waits for and how long it has waited.
	 *
	 * A skill never sees it (state() leaves it out) and RunEngine writes it back after every step, so a skill
	 * cannot forge it through the skill contract. An add-on runs in process and is trusted code, as everywhere
	 * else in the Extension API.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const ENGINE_KEY = '__plume_engine';

	/**
	 * The engine's notes for this run: `job` (the one batch job outstanding), `wait` (when the current
	 * series of waits began and how many checks it has made) and `uncertain` (a submit may have been sent
	 * and not answered, so no more work may be sent by any route).
	 *
	 * @var array{job?: string, wait?: array{since: int, tries: int}, uncertain?: bool}
	 */
	private array $engine;

	/**
	 * Credits the current step has reported so far.
	 *
	 * @var int
	 */
	private int $charged = 0;

	/**
	 * Whether the run has read outside text, now or in an earlier step.
	 *
	 * @var bool
	 */
	private bool $tainted;

	/**
	 * Tools, built when first used.
	 *
	 * @var ToolRegistry|null
	 */
	private ?ToolRegistry $registry;

	/**
	 * Executor for read calls, built when first used.
	 *
	 * @var ToolExecutor|null
	 */
	private ?ToolExecutor $executor = null;

	/**
	 * Drafting helpers, built when first used.
	 *
	 * @var BackgroundDrafting|null
	 */
	private ?BackgroundDrafting $drafting = null;

	/**
	 * Build the context for one step.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed>     $run      The run row, as RunStore::get() returns it.
	 * @param RunStore                $store    Where the run and its proposals are kept.
	 * @param ToolRegistry|null       $registry Tools. Built when omitted.
	 * @param BackgroundDrafting|null $drafting Drafting helpers. Built when omitted.
	 */
	public function __construct( private array $run, private RunStore $store, ?ToolRegistry $registry = null, ?BackgroundDrafting $drafting = null ) {
		$this->tainted  = (bool) ( $run['tainted'] ?? false );
		$this->registry = $registry;
		$this->drafting = $drafting;
		$this->engine   = self::read_engine_state( (array) ( $run['state'] ?? [] ) );
	}

	/**
	 * The engine's notes inside a stored state, checked.
	 *
	 * A job id that is not a UUID is dropped, so a run whose stored state was changed cannot send anything
	 * to the Worker by it. A job a skill names is then unknown (`background_job_not_found`). A wait without a
	 * usable start time is dropped too, so it cannot make a run wait without end.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $state A run's stored state.
	 * @return array{job?: string, wait?: array{since: int, tries: int}, uncertain?: bool}
	 */
	public static function read_engine_state( array $state ): array {
		$stored = is_array( $state[ self::ENGINE_KEY ] ?? null ) ? $state[ self::ENGINE_KEY ] : [];
		$notes  = [];
		if ( ProxyClient::is_job_id( $stored['job'] ?? null ) ) {
			$notes['job'] = (string) $stored['job'];
		}
		if ( is_array( $stored['wait'] ?? null ) && (int) ( $stored['wait']['since'] ?? 0 ) > 0 ) {
			$notes['wait'] = [
				'since' => (int) $stored['wait']['since'],
				'tries' => max( 0, (int) ( $stored['wait']['tries'] ?? 0 ) ),
			];
		}
		if ( true === ( $stored['uncertain'] ?? false ) ) {
			$notes['uncertain'] = true;
		}

		return $notes;
	}

	/**
	 * A skill's state with the engine's notes written into it, whatever the skill put under the same key.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $state A skill's state.
	 * @param array<string,mixed> $notes The engine's notes. Left out when empty.
	 * @return array<string,mixed>
	 */
	public static function with_engine_state( array $state, array $notes ): array {
		unset( $state[ self::ENGINE_KEY ] );
		if ( [] !== $notes ) {
			$state[ self::ENGINE_KEY ] = $notes;
		}

		return $state;
	}

	/**
	 * The engine's notes for this run, as this step has left them.
	 *
	 * Belongs to the engine and is not promised to add-ons.
	 *
	 * @since NEXT_VERSION
	 * @return array{job?: string, wait?: array{since: int, tries: int}, uncertain?: bool}
	 */
	public function engine_state(): array {
		return $this->engine;
	}

	/**
	 * The run id.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public function run_id(): int {
		return (int) $this->run['id'];
	}

	/**
	 * The user the run acts as.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public function user_id(): int {
		return (int) $this->run['user_id'];
	}

	/**
	 * Steps already finished, so the first step sees 0.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public function steps(): int {
		return (int) $this->run['steps'];
	}

	/**
	 * What the last step kept.
	 *
	 * @since 2.5.0
	 * @return array<string,mixed>
	 */
	public function state(): array {
		$state = (array) $this->run['state'];
		unset( $state[ self::ENGINE_KEY ] );

		return $state;
	}

	/**
	 * Report credits this step spent, for example the charge a provider call returned.
	 *
	 * @since 2.5.0
	 * @param int $credits Credits spent. Negative values are ignored.
	 * @return int Credits left in the budget, never below 0. Stop when it reaches 0.
	 */
	public function charge( int $credits ): int {
		$this->charged += max( 0, $credits );
		return $this->remaining();
	}

	/**
	 * Credits left in the budget.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public function remaining(): int {
		return max( 0, (int) $this->run['budget'] - (int) $this->run['spent'] - $this->charged );
	}

	/**
	 * Credits this step has reported. The engine adds them to the run's total.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public function charged(): int {
		return $this->charged;
	}

	/**
	 * Mark the run as having read outside text. Call it for anything a tool does not already
	 * declare, such as a competitor's page or a search result. It cannot be undone.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function taint(): void {
		if ( $this->tainted ) {
			return;
		}
		$this->tainted = true;
		// Saved now, so a step that dies later still leaves the run marked.
		$this->store->update( $this->run_id(), [ 'tainted' => 1 ] );
	}

	/**
	 * Free civil days in the next week, starting two days ahead.
	 *
	 * Capability 'background.drafting'. A day is taken when a post is on the calendar for it or a dated
	 * proposal is waiting for a decision.
	 *
	 * @since 2.5.0
	 * @param int $max Most days to return, 1 to 7.
	 * @return string[] Civil dates (`Y-m-d`), earliest first.
	 */
	public function free_days( int $max ): array {
		return ( $this->drafting ??= new BackgroundDrafting() )->free_days( $this->user_id(), $max );
	}

	/**
	 * One post idea for each day given, in one call to the text provider.
	 *
	 * Capability 'background.drafting'. Plume chooses the route (the managed service, an own key, Ollama or a
	 * provider connected in WordPress), gathers the site's recent titles, categories and voice, and reports any
	 * credits it spent to the run. A failure the provider reports comes back as an `error`; call it only from a
	 * step of the run it belongs to, otherwise it is refused.
	 *
	 * @since 2.5.0
	 * @param string[] $days Civil dates (`Y-m-d`), at most seven.
	 * @return array{ideas?: array<int,array{day: string, title: string, reason: string}>, error?: string, message?: string} Ideas, or an error code with a sentence for the person.
	 */
	public function ideas( array $days ): array {
		if ( ! empty( $this->engine['uncertain'] ) ) {
			return $this->refuse( 'background_job_pending' );
		}
		return $this->shape( ( $this->drafting ??= new BackgroundDrafting() )->ideas( $this->user_id(), $this->run_id(), $days, $this->remaining() ) );
	}

	/**
	 * Write one post in the site's voice.
	 *
	 * Capability 'background.drafting'. Plume chooses the route and reports any credits it spent to the run.
	 * On the managed service the call is refused, and nothing is sent, when fewer credits than a post costs are
	 * left in the run. A failure the provider reports comes back as an `error`; call it only from a step of the
	 * run it belongs to, otherwise it is refused.
	 *
	 * @since 2.5.0
	 * @param string $title Post title.
	 * @param string $angle What the post should cover. Optional.
	 * @return array{content?: string, unexpected_charge?: bool, error?: string, message?: string} The post, or an error code with a sentence for the person.
	 *         `unexpected_charge` is true when a route that should cost nothing reported a charge: the skill should stop.
	 */
	public function draft( string $title, string $angle = '' ): array {
		if ( ! empty( $this->engine['uncertain'] ) ) {
			return $this->refuse( 'background_job_pending' );
		}
		return $this->shape( ( $this->drafting ??= new BackgroundDrafting() )->draft( $this->user_id(), $this->run_id(), $title, $angle, $this->remaining() ) );
	}

	/**
	 * Send a request for post ideas as a batch job, and get back only its id.
	 *
	 * Capability 'background.batch'. Use it on the managed service, which charges half the credits for a job. Plume
	 * decides whether it is used: on any other route, or when the service has batch switched off, nothing is sent
	 * and `use_sync` is true, so call `ideas()` now as before. The same holds for `background_unbilled_limit`.
	 * Anything else in `error` is a failure as `ideas()` would report it. In particular, never fall back to
	 * `ideas()` after a timeout: the job may have been accepted, and a second request could be paid twice. Plume
	 * refuses `ideas()` and `draft()` for the rest of the run once a submit may have been sent without an answer.
	 *
	 * Keep the `job` in your state and end the step with `StepResult::wait( $state, $retry_after )`. Only one job
	 * can be outstanding in a run: a second submit is refused with `background_job_pending` and sends nothing.
	 * A submit is also refused, with `background_run_limit`, when the run could not take another step, so no job
	 * is left without a step to collect it. Call it only from a step of the run it belongs to.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $days Civil dates (`Y-m-d`), at most seven.
	 * @return array{job?: string, retry_after?: int, error?: string, message?: string, use_sync?: bool} The job id and the seconds to wait before
	 *         asking for it, or an error code with a sentence for the person. `use_sync` is true when nothing was submitted and nothing was spent.
	 */
	public function submit_ideas( array $days ): array {
		return $this->submit( fn(): array => ( $this->drafting ??= new BackgroundDrafting() )->submit_ideas( $this->user_id(), $this->run_id(), $days, $this->remaining() ) );
	}

	/**
	 * Collect the post ideas of a job from `submit_ideas()`.
	 *
	 * Capability 'background.batch'. Only a job id this run submitted is accepted: any other is refused with
	 * `background_job_not_found` and nothing is sent. Give the same `$days` the job was submitted with, because the
	 * reply is checked against them, and the site's categories are read fresh. While the job is not finished
	 * `pending` is true: end the step with `StepResult::wait()` and the same state. Any other answer settles the
	 * job, so drop it from your state. The credits it cost are reported to the run as `ideas()` reports its own.
	 * The ideas are model output, exactly like those of `ideas()`, and follow the same rules.
	 *
	 * @since NEXT_VERSION
	 * @param string   $job  The id `submit_ideas()` returned.
	 * @param string[] $days The civil dates (`Y-m-d`) it was asked to fill.
	 * @return array{pending?: bool, retry_after?: int, ideas?: array<int,array{day: string, title: string, reason: string}>, error?: string, message?: string}
	 */
	public function collect_ideas( string $job, array $days ): array {
		return $this->collect( $job, fn(): array => ( $this->drafting ??= new BackgroundDrafting() )->collect_ideas( $this->user_id(), $this->run_id(), $job, $days ) );
	}

	/**
	 * Send one post to be written as a batch job, and get back only its id.
	 *
	 * Capability 'background.batch'. The rules of `submit_ideas()` apply: `use_sync` true means call `draft()` now,
	 * one job at a time, and never fall back after a timeout. A batch post costs half of what `draft()` does, so
	 * the call is refused, with nothing sent, when fewer than that are left in the run.
	 *
	 * @since NEXT_VERSION
	 * @param string $title Post title.
	 * @param string $angle What the post should cover. Optional.
	 * @return array{job?: string, retry_after?: int, error?: string, message?: string, use_sync?: bool} The job id and the seconds to wait, or an error code with a sentence for the person.
	 */
	public function submit_draft( string $title, string $angle = '' ): array {
		return $this->submit( fn(): array => ( $this->drafting ??= new BackgroundDrafting() )->submit_draft( $this->user_id(), $this->run_id(), $title, $angle, $this->remaining() ) );
	}

	/**
	 * Collect the post of a job from `submit_draft()`.
	 *
	 * Capability 'background.batch'. The rules of `collect_ideas()` apply. The post is model output, exactly like
	 * that of `draft()`, and follows the same rules.
	 *
	 * @since NEXT_VERSION
	 * @param string $job The id `submit_draft()` returned.
	 * @return array{pending?: bool, retry_after?: int, content?: string, error?: string, message?: string}
	 */
	public function collect_draft( string $job ): array {
		return $this->collect( $job, fn(): array => ( $this->drafting ??= new BackgroundDrafting() )->collect_draft( $this->user_id(), $this->run_id(), $job ) );
	}

	/**
	 * Run a submit, after the rules every submit follows, and note the job.
	 *
	 * @since NEXT_VERSION
	 * @param \Closure $send Sends the request. Returns what BackgroundDrafting returned.
	 * @return array<string,mixed>
	 */
	private function submit( \Closure $send ): array {
		// One job per run at a time keeps the overshoot of a run to one job, and after an unanswered submit nothing may be sent again.
		if ( isset( $this->engine['job'] ) || ! empty( $this->engine['uncertain'] ) ) {
			return $this->refuse( 'background_job_pending' );
		}
		// A job needs a step after this one to collect it; a run that is about to be stopped would leave it behind.
		if ( $this->steps() + 1 >= RunEngine::step_cap() ) {
			return $this->refuse( 'background_run_limit' );
		}

		$result = $send();
		if ( ProxyClient::is_job_id( $result['job'] ?? null ) ) {
			$this->engine['job'] = (string) $result['job'];
		}
		if ( ! empty( $result['uncertain'] ) ) {
			$this->engine['uncertain'] = true;
		}

		return $this->shape( $result );
	}

	/**
	 * Run a collect for a job this run submitted, and let go of the job when the Worker has given its final answer.
	 *
	 * @since NEXT_VERSION
	 * @param string   $job   The job id the skill gave.
	 * @param \Closure $fetch Asks for the result. Returns what BackgroundDrafting returned.
	 * @return array<string,mixed>
	 */
	private function collect( string $job, \Closure $fetch ): array {
		if ( ! ProxyClient::is_job_id( $job ) || ( $this->engine['job'] ?? null ) !== $job ) {
			return $this->refuse( 'background_job_not_found' );
		}

		$result = $fetch();
		if ( ! empty( $result['settled'] ) ) {
			// Cleared here, in memory, and written in the same save as the credits the answer carried.
			unset( $this->engine['job'] );
		}

		return $this->shape( $result );
	}

	/**
	 * A refusal made here, before anything is sent, worded for the person.
	 *
	 * @since NEXT_VERSION
	 * @param string $code Stored error code.
	 * @return array{error: string, message: string}
	 */
	private function refuse( string $code ): array {
		$text = RunErrors::describe( $code );

		return [
			'error'   => $code,
			'message' => trim( $text['message'] . ' ' . $text['next'] ),
		];
	}

	/**
	 * Report the credits of a drafting result and strip the bookkeeping from it.
	 *
	 * Credits are counted against the run only when they came from Plume's allowance, as `charge()` is for.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $result What BackgroundDrafting returned.
	 * @return array<string,mixed>
	 */
	private function shape( array $result ): array {
		if ( ! empty( $result['managed'] ) && (int) $result['credits'] > 0 ) {
			$this->charge( (int) $result['credits'] );
		}
		unset( $result['credits'], $result['managed'], $result['settled'], $result['uncertain'] );

		return $result;
	}

	/**
	 * Whether the run has read outside text.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public function is_tainted(): bool {
		return $this->tainted;
	}

	/**
	 * Call a tool as the run's user.
	 *
	 * @since 2.5.0
	 * @param string              $tool    Tool name, for example `get_post_content`.
	 * @param array<string,mixed> $args    Arguments.
	 * @param string              $summary For a write: one plain sentence saying what would change. The tool's label is used when empty.
	 * @param array<string,mixed> $facts   For a write: facts the step collected itself. `base_hash` is the version of the post
	 *                                     (ToolExecutor::post_version()) when the step read it, so an edit is refused if the post changed since.
	 *                                     Without it the version at this moment is used and the proposal is marked unverified.
	 *                                     For `plan_post`, `scheduled_for` is the local date and time (`2026-12-24T09:30`, the site's zone) the
	 *                                     post is proposed for: it then appears on the calendar on that day and is scheduled, not published, when
	 *                                     approved. It is refused when it is too close, further ahead than a proposal lives (it would expire first),
	 *                                     or when this person could not schedule it. The model's own arguments can never carry a date.
	 * @return array<string,mixed> A read gives the tool's result. A write gives `proposed` and `proposal_id`. A refusal gives `error`, which a model can read.
	 */
	public function call( string $tool, array $args, string $summary = '', array $facts = [] ): array {
		$this->registry ??= new ToolRegistry();
		$ability          = $this->registry->ability( $tool );
		$meta             = null === $ability ? [] : $ability->get_meta_item( 'plume' );
		$meta             = is_array( $meta ) ? $meta : [];

		if ( false === ( $meta['writes'] ?? null ) ) {
			$this->executor ??= new ToolExecutor( $this->registry );
			$result           = $this->executor->execute( $tool, $args, $this->user_id() );
			if ( ! isset( $result['error'] ) && false !== ( $meta['untrusted_input'] ?? null ) ) {
				$this->taint();
			}
			return $result;
		}

		$checked = ( new ToolGate( $this->registry ) )->check( $tool, $args, $this->user_id() );
		if ( isset( $checked['error'] ) ) {
			return [ 'error' => $checked['error'] ];
		}

		if ( array_key_exists( 'scheduled_for', $facts ) ) {
			$refusal = $this->refuse_date( $tool, $checked['args'], $facts['scheduled_for'] );
			if ( null !== $refusal ) {
				return [ 'error' => $refusal ];
			}
		}

		$summary = '' !== $summary ? $summary : ( null === $ability ? $tool : $ability->get_label() );
		$id      = $this->store->add_proposal( $this->run_id(), $tool, $checked['args'], $summary, ProposalApplier::context_for( $tool, $checked['args'], $facts ) );
		if ( 0 === $id ) {
			return [ 'error' => \__( 'The change could not be saved for review. It may be too long.', 'plume' ) ];
		}

		return [
			'proposed'    => true,
			'proposal_id' => $id,
		];
	}

	/**
	 * Why a date a step wants to give a new post cannot be saved, or null when it can.
	 *
	 * @since 2.5.0
	 * @param string              $tool  Tool name.
	 * @param array<string,mixed> $args  Arguments the gate has cleaned.
	 * @param mixed               $raw   The `scheduled_for` the step gave.
	 * @return string|null A sentence a model can read.
	 */
	private function refuse_date( string $tool, array $args, mixed $raw ): ?string {
		if ( 'plan_post' !== $tool ) {
			return \__( 'Only a new post can be given a date.', 'plume' );
		}

		$date = ScheduleDate::parse( $raw );
		if ( isset( $date['error'] ) ) {
			return $date['error'];
		}
		if ( $date['timestamp'] > time() + RunRetention::proposal_expiry_seconds() ) {
			return \__( 'That date is further ahead than a proposal is kept for waiting. Choose an earlier date.', 'plume' );
		}
		if ( ToolPermissions::publishing_is_off( 'future' ) ) {
			return \__( 'Scheduling posts is switched off in the Plume settings.', 'plume' );
		}

		if ( ! ProposalApplier::may_publish( $args, $this->user_id() ) ) {
			return \__( 'This person may not schedule that kind of post.', 'plume' );
		}

		return null;
	}
}
