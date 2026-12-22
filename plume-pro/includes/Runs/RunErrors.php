<?php
/**
 * Plain-language text for the error codes a run or a proposal can carry.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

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
 * @since 2.5.0
 */
final class RunErrors {

	/**
	 * What a person reads for a code.
	 *
	 * @since 2.5.0
	 * @param string $code A run's or a proposal's `error_code`.
	 * @return array{message: string, next: string} What happened, and what to do about it.
	 */
	public static function describe( string $code ): array {
		return match ( $code ) {
			'background_no_provider'      => self::pair(
				\__( 'Background work needs an AI key of your own for the provider this site uses, Ollama, or a provider connected in WordPress.', 'plume-pro' ),
				''
			),
			'background_service_unavailable' => self::pair(
				\__( 'Plume\'s included service is not available for background work on this site right now.', 'plume-pro' ),
				\__( 'You can also add an AI key of your own or connect a provider in WordPress.', 'plume-pro' )
			),
			'queue_unavailable'           => self::pair(
				\__( 'Plume could not queue the next step.', 'plume-pro' ),
				\__( 'Check that your site\'s background tasks (cron) are running, then try again.', 'plume-pro' )
			),
			'state_not_saved'             => self::pair(
				\__( 'Plume could not save its progress between steps.', 'plume-pro' ),
				\__( 'Nothing was applied to your site. Try again, and check that your site\'s database is working.', 'plume-pro' )
			),
			'budget_reached'              => self::pair(
				\__( 'It used up its limit and stopped.', 'plume-pro' ),
				\__( 'Anything it prepared is under Needs your review.', 'plume-pro' )
			),
			'step_limit'                  => self::pair(
				\__( 'It reached its step limit before finishing.', 'plume-pro' ),
				\__( 'Anything it prepared is under Needs your review.', 'plume-pro' )
			),
			'step_exception'              => self::pair(
				\__( 'A step ran into an unexpected error.', 'plume-pro' ),
				\__( 'Nothing was applied to your site. Try again later.', 'plume-pro' )
			),
			'step_died'                   => self::pair(
				\__( 'A step stopped unexpectedly, for example when the server ran out of time or memory.', 'plume-pro' ),
				\__( 'Try again. If it keeps happening, ask your host to raise the PHP time and memory limits.', 'plume-pro' )
			),
			'run_interrupted'             => self::pair(
				\__( 'It was interrupted for too long to carry on, for example because Plume Pro was switched off.', 'plume-pro' ),
				\__( 'Start it again when you are ready.', 'plume-pro' )
			),
			'unknown_skill'               => self::pair(
				\__( 'The skill that ran this is no longer available.', 'plume-pro' ),
				\__( 'Reactivate the plugin that provides it.', 'plume-pro' )
			),
			'runs_off'                    => self::pair(
				\__( 'Background work is switched off on this site.', 'plume-pro' ),
				\__( 'Nothing to do unless you want it on again.', 'plume-pro' )
			),
			'user_gone'                   => self::pair(
				\__( 'The person this ran for no longer has an account.', 'plume-pro' ),
				\__( 'Nothing to do.', 'plume-pro' )
			),
			'capability_lost'             => self::pair(
				\__( 'The person this ran for can no longer do this.', 'plume-pro' ),
				\__( 'Check their role, then run it again.', 'plume-pro' )
			),
			'apply_interrupted'           => self::pair(
				\__( 'A change was being made when something interrupted it.', 'plume-pro' ),
				\__( 'Check the post before approving anything again.', 'plume-pro' )
			),
			'apply_exception'             => self::pair(
				\__( 'A change could not be made.', 'plume-pro' ),
				\__( 'Check the post before trying again.', 'plume-pro' )
			),
			'connection_not_chosen'       => self::pair(
				\__( 'Plume is not connected yet.', 'plume-pro' ),
				\__( 'An administrator can connect it from the Plume AI screen.', 'plume-pro' )
			),
			'provider_key_missing'        => self::pair(
				\__( 'There is no AI key for the provider this site is set to use.', 'plume-pro' ),
				\__( 'Add the key in the Plume settings, or choose another provider.', 'plume-pro' )
			),
			'rate_limit_exceeded'         => self::pair(
				\__( 'Your AI provider said it was out of allowance or busy.', 'plume-pro' ),
				\__( 'Try again a little later.', 'plume-pro' )
			),
			'request_timeout'             => self::pair(
				\__( 'Your AI provider took too long to answer.', 'plume-pro' ),
				\__( 'Try again later. A slower model may need more time than the host allows.', 'plume-pro' )
			),
			'provider_error'              => self::pair(
				\__( 'Your AI provider returned an error.', 'plume-pro' ),
				\__( 'Check the key in the Plume settings, then try again.', 'plume-pro' )
			),
			'idea_unreadable'             => self::pair(
				\__( 'Plume could not read the post idea that came back.', 'plume-pro' ),
				\__( 'Try again. If it keeps happening, try a different model in the Plume settings.', 'plume-pro' )
			),
			'post_empty'                  => self::pair(
				\__( 'The post that came back was empty.', 'plume-pro' ),
				\__( 'Try again later.', 'plume-pro' )
			),
			'unexpected_charge'           => self::pair(
				\__( 'The request was charged, which a background run should never be.', 'plume-pro' ),
				\__( 'It stopped. Nothing was proposed.', 'plume-pro' )
			),
			'background_budget_exhausted' => self::pair(
				\__( 'Plume\'s monthly allowance for background work is used up.', 'plume-pro' ),
				\__( 'It starts again at the beginning of next month. Your Plume credits for chat and writing are untouched.', 'plume-pro' )
			),
			'background_run_limit'        => self::pair(
				\__( 'This run used up its limit and stopped.', 'plume-pro' ),
				\__( 'If it prepared anything, it is under Needs your review.', 'plume-pro' )
			),
			'background_runs_limit'       => self::pair(
				\__( 'There were too many background runs this month.', 'plume-pro' ),
				\__( 'Try again next month.', 'plume-pro' )
			),
			'background_busy'             => self::pair(
				\__( 'Another background request was still running.', 'plume-pro' ),
				\__( 'Try again in a few minutes.', 'plume-pro' )
			),
			'background_unavailable'      => self::pair(
				\__( 'Background work with Plume\'s included service is not available on this site right now.', 'plume-pro' ),
				\__( 'Try again later, or use an AI key of your own or a provider connected in WordPress.', 'plume-pro' )
			),
			'background_jobs_limit'       => self::pair(
				\__( 'Too many background requests were waiting at once.', 'plume-pro' ),
				\__( 'Try again a little later.', 'plume-pro' )
			),
			'background_unbilled_limit'   => self::pair(
				\__( 'Plume has reached this month\'s limit for requests of this kind.', 'plume-pro' ),
				\__( 'Try again next month.', 'plume-pro' )
			),
			'background_batch_unavailable' => self::pair(
				\__( 'Plume\'s background service is not available for this request right now.', 'plume-pro' ),
				\__( 'Try again later.', 'plume-pro' )
			),
			'background_job_pending'      => self::pair(
				\__( 'A request from this run was still waiting for its result.', 'plume-pro' ),
				\__( 'Nothing new was sent.', 'plume-pro' )
			),
			'background_job_not_found'    => self::pair(
				\__( 'Plume could not find the result it was waiting for.', 'plume-pro' ),
				\__( 'Try again later.', 'plume-pro' )
			),
			'background_job_refused'      => self::pair(
				\__( 'The AI model declined this request.', 'plume-pro' ),
				\__( 'Try a different topic.', 'plume-pro' )
			),
			'background_job_failed'       => self::pair(
				\__( 'The request could not be completed.', 'plume-pro' ),
				\__( 'Try again later.', 'plume-pro' )
			),
			'background_job_expired'      => self::pair(
				\__( 'The result did not arrive in time.', 'plume-pro' ),
				\__( 'Try again later.', 'plume-pro' )
			),
			'results_timeout'             => self::pair(
				\__( 'The results did not arrive within about a day, so the run stopped.', 'plume-pro' ),
				\__( 'Check Needs your review for anything it had already prepared.', 'plume-pro' )
			),
			'proposal_refused'            => self::pair(
				\__( 'The post could not be saved for your review.', 'plume-pro' ),
				\__( 'Check that you may publish posts and that scheduling is switched on in the Plume settings.', 'plume-pro' )
			),
			default                       => self::pair(
				\__( 'Something went wrong while this ran.', 'plume-pro' ),
				\__( 'Try again later. If it keeps happening, check your site\'s PHP error log.', 'plume-pro' )
			),
		};
	}

	/**
	 * Name the two parts.
	 *
	 * @since 2.5.0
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
