<?php
/**
 * Plain-language text for the error codes a run or a proposal can carry.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Says what happened and what to do next, for a code stored on a run or a proposal.
 *
 * The codes the engine writes are a short list, but a skill chooses the code of a step that fails
 * (StepResult::fail()), so the set is not closed. A code this class does not know gets a general
 * sentence, and the raw code is never shown to a site owner.
 *
 * @since NEXT_VERSION
 */
final class RunErrors {

	/**
	 * What a person reads for a code.
	 *
	 * @since NEXT_VERSION
	 * @param string $code A run's or a proposal's `error_code`.
	 * @return array{message: string, next: string} What happened, and what to do about it.
	 */
	public static function describe( string $code ): array {
		return match ( $code ) {
			'queue_unavailable' => self::pair(
				\__( 'Plume could not queue the next step.', 'plume' ),
				\__( 'Check that your site\'s background tasks (cron) are running, then try again.', 'plume' )
			),
			'state_not_saved'   => self::pair(
				\__( 'Plume could not save its progress between steps.', 'plume' ),
				\__( 'Nothing was applied to your site. Try again, and check that your site\'s database is working.', 'plume' )
			),
			'budget_reached'    => self::pair(
				\__( 'It used up its credit limit and stopped.', 'plume' ),
				\__( 'Anything it prepared is under Needs your review.', 'plume' )
			),
			'step_limit'        => self::pair(
				\__( 'It reached its step limit before finishing.', 'plume' ),
				\__( 'Anything it prepared is under Needs your review.', 'plume' )
			),
			'step_exception'    => self::pair(
				\__( 'A step ran into an unexpected error.', 'plume' ),
				\__( 'Nothing was applied to your site. Try again later.', 'plume' )
			),
			'step_died'         => self::pair(
				\__( 'A step stopped unexpectedly, for example when the server ran out of time or memory.', 'plume' ),
				\__( 'Try again. If it keeps happening, ask your host to raise the PHP time and memory limits.', 'plume' )
			),
			'unknown_skill'     => self::pair(
				\__( 'The skill that ran this is no longer available.', 'plume' ),
				\__( 'Reactivate the plugin that provides it.', 'plume' )
			),
			'runs_off'          => self::pair(
				\__( 'Background work is switched off on this site.', 'plume' ),
				\__( 'Nothing to do unless you want it on again.', 'plume' )
			),
			'user_gone'         => self::pair(
				\__( 'The person this ran for no longer has an account.', 'plume' ),
				\__( 'Nothing to do.', 'plume' )
			),
			'capability_lost'   => self::pair(
				\__( 'The person this ran for can no longer do this.', 'plume' ),
				\__( 'Check their role, then run it again.', 'plume' )
			),
			'apply_interrupted' => self::pair(
				\__( 'A change was being made when something interrupted it.', 'plume' ),
				\__( 'Check the post before approving anything again.', 'plume' )
			),
			'apply_exception'   => self::pair(
				\__( 'A change could not be made.', 'plume' ),
				\__( 'Check the post before trying again.', 'plume' )
			),
			'provider_key_missing' => self::pair(
				\__( 'There is no AI key for the provider this site is set to use.', 'plume' ),
				\__( 'Add the key in the Plume settings, or choose another provider.', 'plume' )
			),
			'rate_limit_exceeded' => self::pair(
				\__( 'Your AI provider said it was out of allowance or busy.', 'plume' ),
				\__( 'It will try again next week. Use "Run it now" to try sooner.', 'plume' )
			),
			'request_timeout'     => self::pair(
				\__( 'Your AI provider took too long to answer.', 'plume' ),
				\__( 'Try again later. A slower model may need more time than the host allows.', 'plume' )
			),
			'provider_error'      => self::pair(
				\__( 'Your AI provider returned an error.', 'plume' ),
				\__( 'Check the key in the Plume settings, then try again.', 'plume' )
			),
			'idea_unreadable'     => self::pair(
				\__( 'Plume could not read the post idea that came back.', 'plume' ),
				\__( 'Try again. If it keeps happening, try a different model in the Plume settings.', 'plume' )
			),
			'post_empty'          => self::pair(
				\__( 'The post that came back was empty.', 'plume' ),
				\__( 'Try again later.', 'plume' )
			),
			'unexpected_charge'   => self::pair(
				\__( 'The request was charged, which a background run should never be.', 'plume' ),
				\__( 'It stopped. Nothing was proposed.', 'plume' )
			),
			'background_budget_exhausted' => self::pair(
				\__( 'Plume\'s monthly allowance for background work is used up.', 'plume' ),
				\__( 'It starts again at the beginning of next month. Your own credits for chat and writing are untouched, and the briefing keeps trying each week.', 'plume' )
			),
			'background_run_limit'        => self::pair(
				\__( 'This run used up its limit and stopped.', 'plume' ),
				\__( 'If it prepared anything, it is under Needs your review.', 'plume' )
			),
			'background_runs_limit'       => self::pair(
				\__( 'There were too many background runs this month.', 'plume' ),
				\__( 'Try again next month.', 'plume' )
			),
			'background_busy'             => self::pair(
				\__( 'Another background request was still running.', 'plume' ),
				\__( 'Try again in a few minutes.', 'plume' )
			),
			'background_unavailable'      => self::pair(
				\__( 'Background work with Plume\'s included service is not available on this site right now.', 'plume' ),
				\__( 'Try again later, or use an AI key of your own or a provider connected in WordPress.', 'plume' )
			),
			'proposal_refused'    => self::pair(
				\__( 'The post could not be saved for your review.', 'plume' ),
				\__( 'Check that you may publish posts and that scheduling is switched on in the Plume settings.', 'plume' )
			),
			'queue_lost'          => self::pair(
				\__( 'It was waiting to start, but its place in the queue was lost.', 'plume' ),
				\__( 'Plume queues the next one by itself.', 'plume' )
			),
			default             => self::pair(
				\__( 'Something went wrong while this ran.', 'plume' ),
				\__( 'Try again later. If it keeps happening, check your site\'s PHP error log.', 'plume' )
			),
		};
	}

	/**
	 * Name the two parts.
	 *
	 * @since NEXT_VERSION
	 * @param string $message What happened.
	 * @param string $next    What to do about it.
	 * @return array{message: string, next: string}
	 */
	private static function pair( string $message, string $next ): array {
		return [
			'message' => $message,
			'next'    => $next,
		];
	}
}
