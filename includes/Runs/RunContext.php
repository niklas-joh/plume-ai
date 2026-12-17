<?php
/**
 * What one step of a background run may do.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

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
 * 'background.skills') and `free_days()`, `ideas()` and `draft()` (capability 'background.drafting', frozen:
 * a later method gets a capability of its own) are listed in `includes/Extension/manifest.json` and may not
 * change within an API major. Everything else, including the constructor, `run_id()`, `user_id()`, `steps()`,
 * `is_tainted()` and `charged()`, belongs to the engine and is not promised.
 *
 * @since NEXT_VERSION
 */
final class RunContext {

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
	 * @since NEXT_VERSION
	 * @param array<string,mixed>     $run      The run row, as RunStore::get() returns it.
	 * @param RunStore                $store    Where the run and its proposals are kept.
	 * @param ToolRegistry|null       $registry Tools. Built when omitted.
	 * @param BackgroundDrafting|null $drafting Drafting helpers. Built when omitted.
	 */
	public function __construct( private array $run, private RunStore $store, ?ToolRegistry $registry = null, ?BackgroundDrafting $drafting = null ) {
		$this->tainted  = (bool) ( $run['tainted'] ?? false );
		$this->registry = $registry;
		$this->drafting = $drafting;
	}

	/**
	 * The run id.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public function run_id(): int {
		return (int) $this->run['id'];
	}

	/**
	 * The user the run acts as.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public function user_id(): int {
		return (int) $this->run['user_id'];
	}

	/**
	 * Steps already finished, so the first step sees 0.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public function steps(): int {
		return (int) $this->run['steps'];
	}

	/**
	 * What the last step kept.
	 *
	 * @since NEXT_VERSION
	 * @return array<string,mixed>
	 */
	public function state(): array {
		return (array) $this->run['state'];
	}

	/**
	 * Report credits this step spent, for example the charge a provider call returned.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @return int
	 */
	public function remaining(): int {
		return max( 0, (int) $this->run['budget'] - (int) $this->run['spent'] - $this->charged );
	}

	/**
	 * Credits this step has reported. The engine adds them to the run's total.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public function charged(): int {
		return $this->charged;
	}

	/**
	 * Mark the run as having read outside text. Call it for anything a tool does not already
	 * declare, such as a competitor's page or a search result. It cannot be undone.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param string[] $days Civil dates (`Y-m-d`), at most seven.
	 * @return array{ideas?: array<int,array{day: string, title: string, reason: string}>, error?: string, message?: string} Ideas, or an error code with a sentence for the person.
	 */
	public function ideas( array $days ): array {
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
	 * @since NEXT_VERSION
	 * @param string $title Post title.
	 * @param string $angle What the post should cover. Optional.
	 * @return array{content?: string, unexpected_charge?: bool, error?: string, message?: string} The post, or an error code with a sentence for the person.
	 *         `unexpected_charge` is true when a route that should cost nothing reported a charge: the skill should stop.
	 */
	public function draft( string $title, string $angle = '' ): array {
		return $this->shape( ( $this->drafting ??= new BackgroundDrafting() )->draft( $this->user_id(), $this->run_id(), $title, $angle, $this->remaining() ) );
	}

	/**
	 * Report the credits of a drafting result and strip the bookkeeping from it.
	 *
	 * Credits are counted against the run only when they came from Plume's allowance, as `charge()` is for.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $result What BackgroundDrafting returned.
	 * @return array<string,mixed>
	 */
	private function shape( array $result ): array {
		if ( ! empty( $result['managed'] ) && (int) $result['credits'] > 0 ) {
			$this->charge( (int) $result['credits'] );
		}
		unset( $result['credits'], $result['managed'] );

		return $result;
	}

	/**
	 * Whether the run has read outside text.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function is_tainted(): bool {
		return $this->tainted;
	}

	/**
	 * Call a tool as the run's user.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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
