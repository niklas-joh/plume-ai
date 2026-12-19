<?php
/**
 * Site inputs and text drafts for a background skill.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\PostIdeas;
use Plume\Content\ProviderFailure;
use Plume\Content\SiteCalendar;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderInterface;
use Plume\Proxy\ProxyClient;
use Plume\Voice\SiteVoice;
use Plume\Voice\VoiceInjector;

/**
 * The work behind `RunContext::free_days()`, `ideas()` and `draft()` (capability 'background.drafting') and
 * behind `submit_ideas()`, `collect_ideas()`, `submit_draft()` and `collect_draft()` (capability 'background.batch').
 *
 * A skill gets plain arrays and never a provider, a key or the managed service's address. Each call asks
 * `BackgroundRoute` where text goes, so a route that changed since the last step is used or refused here.
 * Every result says which credits the call was charged and whether they came from Plume's allowance,
 * so the run context can report them.
 *
 * @since 2.5.0
 */
final class BackgroundDrafting {

	/**
	 * Days from today to the first day that may be proposed, so there is time to read it first.
	 *
	 * @since 2.5.0
	 */
	public const DAYS_AHEAD = 2;

	/**
	 * Days looked at for a free one.
	 *
	 * @since 2.5.0
	 */
	public const WINDOW_DAYS = 7;

	/**
	 * What the managed service charges for one generated post, in credits. Pinned to the Worker by a test.
	 *
	 * @since 2.5.0
	 */
	public const DRAFT_CREDITS = 10;

	/**
	 * What the managed service charges for one generated post sent as a batch job, in credits: half of
	 * DRAFT_CREDITS. Pinned to the Worker (GENERATOR_CREDITS times BATCH_CREDIT_FACTOR) by a test.
	 *
	 * @since NEXT_VERSION
	 */
	public const BATCH_DRAFT_CREDITS = 5;

	/**
	 * Refusals that mean nothing was accepted and nothing was spent, so the skill may use the synchronous method.
	 *
	 * Never a timeout: the Worker may have taken that job, and a second call could pay twice.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const USE_SYNC_CODES = [ 'background_batch_unavailable', 'background_unbilled_limit' ];

	/**
	 * Sampling temperature for a post, the same as the Generator uses.
	 *
	 * @since 2.5.0
	 */
	private const TEMPERATURE = 0.7;

	/**
	 * Most days one call to ideas() looks at.
	 *
	 * @since 2.5.0
	 */
	private const MAX_DAYS = 7;

	/**
	 * Longest title and angle sent, in characters, so a caller cannot make one request dear.
	 *
	 * @since 2.5.0
	 */
	private const MAX_TITLE_CHARS = 200;

	/**
	 * Longest angle sent, in characters.
	 *
	 * @since 2.5.0
	 */
	private const MAX_ANGLE_CHARS = 500;

	/**
	 * Inject the collaborators. Built when first needed.
	 *
	 * @since 2.5.0
	 * @param BackgroundRoute|null $route Decides where text goes.
	 * @param RunStore|null        $store Reads proposals waiting for a decision.
	 */
	public function __construct(
		private ?BackgroundRoute $route = null,
		private ?RunStore $store = null,
	) {}

	/**
	 * Free civil days in the next week.
	 *
	 * A day is taken when a post is on the calendar for it or a dated proposal is waiting for a decision.
	 *
	 * @since 2.5.0
	 * @param int $user_id The person the run acts as.
	 * @param int $max     Most days to return. Clamped to 1 to 7.
	 * @return string[] `Y-m-d`, earliest first.
	 */
	public function free_days( int $user_id, int $max ): array {
		$max  = max( 1, min( self::WINDOW_DAYS, $max ) );
		$from = ( new \DateTimeImmutable( 'now', \wp_timezone() ) )->modify( '+' . self::DAYS_AHEAD . ' days' )->format( 'Y-m-d' );
		$busy = array_merge( SiteCalendar::occupied_days( $user_id, $from ), $this->waiting_days( $user_id ) );

		return PostIdeas::empty_days( $busy, $from, self::WINDOW_DAYS, $max );
	}

	/**
	 * One call to the text provider for post ideas, one per day given.
	 *
	 * @since 2.5.0
	 * @param int      $user_id   The person the run acts as.
	 * @param int      $run_id    The run asking. It must be the run whose step is executing.
	 * @param string[] $days      Civil dates (`Y-m-d`) to fill.
	 * @param int      $remaining Credits left in the run's budget. A managed call is refused, with no request, when none are left.
	 * @return array{ideas?: array<int,array{day: string, title: string, reason: string}>, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function ideas( int $user_id, int $run_id, array $days, int $remaining ): array {
		$days = $this->clean_days( $days );
		if ( ! $this->in_scope( $run_id ) ) {
			return $this->out_of_scope();
		}
		if ( [] === $days ) {
			return $this->failed( 'idea_unreadable', 0, false );
		}
		$route = $this->route()->resolve();
		if ( null === $route['provider'] ) {
			return $this->skipped( $route['skip'] );
		}
		if ( $route['managed'] && $remaining < 1 ) {
			return $this->failed( 'background_run_limit', 0, true );
		}

		$voice = ( new VoiceInjector() )->build_system_prompt( 'Post ideas for a publishing calendar', $user_id );
		try {
			$result = PostIdeas::suggest(
				$route['provider'],
				PostIdeas::clip( $voice, PostIdeas::MAX_VOICE_CHARS, false ),
				SiteCalendar::categories(),
				SiteCalendar::recent_titles(),
				$days,
				\get_locale()
			);
		} catch ( ProviderException $e ) {
			return $this->failed( ProviderFailure::describe( $e )[1], 0, $route['managed'] );
		}

		if ( $result['credits'] > 0 && ! $route['managed'] ) {
			// Charged on a route that was meant to cost Plume nothing. Stop before a dearer call.
			return $this->failed( 'unexpected_charge', 0, false );
		}
		if ( [] === $result['ideas'] ) {
			return $this->failed( 'idea_unreadable', $result['credits'], $route['managed'] );
		}

		$ideas = [];
		foreach ( $result['ideas'] as $idea ) {
			$ideas[] = [
				'day'    => (string) $idea['date'],
				'title'  => (string) $idea['title'],
				'reason' => (string) $idea['reason'],
			];
		}

		return [
			'ideas'   => $ideas,
			'credits' => $result['credits'],
			'managed' => $route['managed'],
		];
	}

	/**
	 * Write one post.
	 *
	 * @since 2.5.0
	 * @param int    $user_id   The person the run acts as.
	 * @param int    $run_id    The run asking. It must be the run whose step is executing.
	 * @param string $title     Post title.
	 * @param string $angle     What the post should cover, or ''.
	 * @param int    $remaining Credits left in the run's budget. A managed call is refused, with no request, when too few are left.
	 * @return array{content?: string, unexpected_charge?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function draft( int $user_id, int $run_id, string $title, string $angle, int $remaining ): array {
		if ( ! $this->in_scope( $run_id ) ) {
			return $this->out_of_scope();
		}
		$route = $this->route()->resolve();
		if ( null === $route['provider'] ) {
			return $this->skipped( $route['skip'] );
		}
		if ( $route['managed'] && $remaining < self::DRAFT_CREDITS ) {
			return $this->failed( 'background_run_limit', 0, true );
		}

		try {
			$response = $route['provider']->complete( $this->draft_request( $user_id, $title, $angle, $route['provider'] ) );
		} catch ( ProviderException $e ) {
			return $this->failed( ProviderFailure::describe( $e )[1], 0, $route['managed'] );
		}

		$content = trim( $response->content );
		if ( '' === $content ) {
			return $this->failed( 'post_empty', $response->credits_charged, $route['managed'] );
		}

		return [
			'content'           => $content,
			// A charge on a route that should cost Plume nothing is not taken from Plume's allowance. The
			// post is paid for and returned, and the skill decides to stop.
			'unexpected_charge' => $response->credits_charged > 0 && ! $route['managed'],
			'credits'           => $response->credits_charged,
			'managed'           => $route['managed'],
		];
	}

	/**
	 * Send one request for post ideas as a batch job, and get back only its id.
	 *
	 * Used only on the managed Claude route while the Worker says batch is on. Otherwise nothing is sent and
	 * `use_sync` is true, so the skill calls ideas() as before. Never retried: after a timeout the job may
	 * exist, and the result says `uncertain` so the run refuses any other route for the rest of the run.
	 *
	 * @since NEXT_VERSION
	 * @param int      $user_id   The person the run acts as.
	 * @param int      $run_id    The run asking. It must be the run whose step is executing.
	 * @param string[] $days      Civil dates (`Y-m-d`) to fill.
	 * @param int      $remaining Credits left in the run's budget. Refused, with no request, when none are left.
	 * @return array{job?: string, retry_after?: int, use_sync?: bool, uncertain?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function submit_ideas( int $user_id, int $run_id, array $days, int $remaining ): array {
		if ( ! $this->in_scope( $run_id ) ) {
			return $this->out_of_scope();
		}
		$days = $this->clean_days( $days );
		if ( [] === $days ) {
			return $this->failed( 'idea_unreadable', 0, false );
		}
		$route    = $this->route()->resolve();
		$provider = $route['provider'];
		if ( ! $provider instanceof ClaudeProvider || ! $this->route()->batch_available( $route ) ) {
			return $this->use_sync();
		}
		if ( $remaining < 1 ) {
			return $this->failed( 'background_run_limit', 0, true );
		}

		return $this->submitted( $provider, $this->ideas_request( $user_id, $days, $provider ) );
	}

	/**
	 * Collect the post ideas of a job from submit_ideas().
	 *
	 * Does not look at the route again: a job is reserved at the Worker once submitted, so it is collected
	 * whatever the site's route is now. The reply is checked as ideas() checks it, against the days given
	 * and the categories as they are now. Credits the Worker charged are reported with every answer that
	 * settles the job.
	 *
	 * @since NEXT_VERSION
	 * @param int      $user_id The person the run acts as.
	 * @param int      $run_id  The run asking. It must be the run whose step is executing.
	 * @param string   $job     The job id submit_ideas() returned.
	 * @param string[] $days    The civil dates (`Y-m-d`) it was asked to fill.
	 * @return array{pending?: bool, retry_after?: int, ideas?: array<int,array{day: string, title: string, reason: string}>, settled?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function collect_ideas( int $user_id, int $run_id, string $job, array $days ): array {
		if ( ! $this->in_scope( $run_id ) ) {
			return $this->out_of_scope();
		}
		$polled = $this->poll( $job );
		if ( isset( $polled['result'] ) ) {
			return $polled['result'];
		}
		$answer = $polled['answer'];
		if ( 'pending' === $answer['state'] ) {
			return $this->waiting( $answer );
		}
		if ( 'succeeded' !== $answer['state'] ) {
			return $this->ended( $answer, 'idea_unreadable' );
		}

		$days  = $this->clean_days( $days );
		$ideas = [] === $days ? [] : PostIdeas::parse_reply( $answer['response']->content, $days, array_column( SiteCalendar::categories(), 'name' ) );
		if ( [] === $ideas ) {
			return $this->settled( $this->failed( 'idea_unreadable', $answer['credits'], true ) );
		}

		return $this->settled(
			[
				'ideas'   => array_map(
					static fn( array $idea ): array => [
						'day'    => (string) $idea['date'],
						'title'  => (string) $idea['title'],
						'reason' => (string) $idea['reason'],
					],
					$ideas
				),
				'credits' => $answer['credits'],
				'managed' => true,
			]
		);
	}

	/**
	 * Send one post to be written as a batch job, and get back only its id.
	 *
	 * Used only on the managed Claude route while the Worker says batch is on. Otherwise nothing is sent and
	 * `use_sync` is true, so the skill calls draft() as before. Never retried, as for submit_ideas().
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id   The person the run acts as.
	 * @param int    $run_id    The run asking. It must be the run whose step is executing.
	 * @param string $title     Post title.
	 * @param string $angle     What the post should cover, or ''.
	 * @param int    $remaining Credits left in the run's budget. Refused, with no request, when fewer than a batch post costs are left.
	 * @return array{job?: string, retry_after?: int, use_sync?: bool, uncertain?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function submit_draft( int $user_id, int $run_id, string $title, string $angle, int $remaining ): array {
		if ( ! $this->in_scope( $run_id ) ) {
			return $this->out_of_scope();
		}
		$route    = $this->route()->resolve();
		$provider = $route['provider'];
		if ( ! $provider instanceof ClaudeProvider || ! $this->route()->batch_available( $route ) ) {
			return $this->use_sync();
		}
		if ( $remaining < self::BATCH_DRAFT_CREDITS ) {
			return $this->failed( 'background_run_limit', 0, true );
		}

		return $this->submitted( $provider, $this->draft_request( $user_id, $title, $angle, $provider ) );
	}

	/**
	 * Collect the post of a job from submit_draft(). Like collect_ideas(), it does not look at the route again.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id The person the run acts as.
	 * @param int    $run_id  The run asking. It must be the run whose step is executing.
	 * @param string $job     The job id submit_draft() returned.
	 * @return array{pending?: bool, retry_after?: int, content?: string, settled?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function collect_draft( int $user_id, int $run_id, string $job ): array {
		if ( ! $this->in_scope( $run_id ) ) {
			return $this->out_of_scope();
		}
		$polled = $this->poll( $job );
		if ( isset( $polled['result'] ) ) {
			return $polled['result'];
		}
		$answer = $polled['answer'];
		if ( 'pending' === $answer['state'] ) {
			return $this->waiting( $answer );
		}
		if ( 'succeeded' !== $answer['state'] ) {
			return $this->ended( $answer, 'post_empty' );
		}

		$content = trim( $answer['response']->content );
		if ( '' === $content ) {
			return $this->settled( $this->failed( 'post_empty', $answer['credits'], true ) );
		}

		return $this->settled(
			[
				'content' => $content,
				'credits' => $answer['credits'],
				'managed' => true,
			]
		);
	}

	/**
	 * The request that asks for a post. The synchronous and the batch route send the same one.
	 *
	 * @since NEXT_VERSION
	 * @param int               $user_id  The person the run acts as.
	 * @param string            $title    Post title.
	 * @param string            $angle    What the post should cover, or ''.
	 * @param ProviderInterface $provider The provider the request is for.
	 * @return CompletionRequest
	 */
	private function draft_request( int $user_id, string $title, string $angle, ProviderInterface $provider ): CompletionRequest {
		$title = PostIdeas::clip( $title, self::MAX_TITLE_CHARS );
		$angle = PostIdeas::clip( $angle, self::MAX_ANGLE_CHARS );
		$voice = SiteVoice::get();
		$tone  = '' !== ( $voice['tone'] ?? '' ) ? $voice['tone'] : 'professional';

		return new CompletionRequest(
			messages:    [
				[
					'role'    => 'user',
					'content' => GeneratorModule::build_prompt( $title, $angle, $tone, 'medium' ),
				],
			],
			system:      ( new VoiceInjector() )->build_system_prompt( 'Post generation', $user_id ),
			model:       $provider->get_default_model(),
			temperature: self::TEMPERATURE,
			max_tokens:  GeneratorModule::MAX_OUTPUT_TOKENS,
			timeout:     GeneratorModule::REQUEST_TIMEOUT,
			metadata:    [
				'feature'    => 'generator',
				'post_title' => $title,
				'surface'    => '',
			]
		);
	}

	/**
	 * The request that asks for post ideas, as ideas() sends it.
	 *
	 * @since NEXT_VERSION
	 * @param int               $user_id  The person the run acts as.
	 * @param string[]          $days     Civil dates to fill, already cleaned.
	 * @param ProviderInterface $provider The provider the request is for.
	 * @return CompletionRequest
	 */
	private function ideas_request( int $user_id, array $days, ProviderInterface $provider ): CompletionRequest {
		$voice = ( new VoiceInjector() )->build_system_prompt( 'Post ideas for a publishing calendar', $user_id );

		return PostIdeas::request(
			PostIdeas::clip( $voice, PostIdeas::MAX_VOICE_CHARS, false ),
			SiteCalendar::categories(),
			SiteCalendar::recent_titles(),
			$days,
			\get_locale(),
			$provider->get_default_model()
		);
	}

	/**
	 * Valid civil dates only, in the order given, at most MAX_DAYS.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $days Candidate dates.
	 * @return string[]
	 */
	private function clean_days( array $days ): array {
		return array_slice( array_values( array_filter( array_map( 'strval', $days ), static fn ( string $day ): bool => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) ), 0, self::MAX_DAYS );
	}

	/**
	 * Send a request as a job and word the outcome.
	 *
	 * @since NEXT_VERSION
	 * @param ClaudeProvider    $provider The managed Claude provider.
	 * @param CompletionRequest $request  What to send.
	 * @return array{job?: string, retry_after?: int, use_sync?: bool, uncertain?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	private function submitted( ClaudeProvider $provider, CompletionRequest $request ): array {
		try {
			$job = $provider->submit_job( $request );
		} catch ( ProviderException $e ) {
			$code   = ProviderFailure::describe( $e )[1];
			$result = $this->failed( $code, 0, true );
			if ( in_array( $code, self::USE_SYNC_CODES, true ) ) {
				$result['use_sync'] = true;
			}
			// The job may exist at the Worker, so the run must not send this work again by any route.
			if ( ! empty( $e->get_raw_response()['uncertain'] ) ) {
				$result['uncertain'] = true;
			}
			return $result;
		}

		return [
			'job'         => $job['job_id'],
			'retry_after' => $job['retry_after'],
			'credits'     => 0,
			'managed'     => true,
		];
	}

	/**
	 * Ask the Worker about a job, always through the managed Claude route and never through the default provider.
	 *
	 * @since NEXT_VERSION
	 * @param string $job The job id.
	 * @return array{answer?: array{state: string, retry_after?: int, response?: \Plume\Providers\CompletionResponse, code?: string, credits: int}, result?: array<string,mixed>} The Worker's answer, or the finished result when the job cannot be asked about.
	 */
	private function poll( string $job ): array {
		$provider = $this->route()->managed_claude();
		if ( null === $provider ) {
			// No managed Claude route any more: nothing is sent and the job is lost to this site.
			return [ 'result' => $this->settled( $this->failed( 'background_job_not_found', 0, true ) ) ];
		}

		try {
			return [ 'answer' => $provider->collect_job( $job ) ];
		} catch ( ProviderException $e ) {
			$code   = ProviderFailure::describe( $e )[1];
			$result = $this->failed( $code, 0, true );
			// A lost job is an answer. Any other trouble leaves the job outstanding.
			return [ 'result' => 'background_job_not_found' === $code ? $this->settled( $result ) : $result ];
		}
	}

	/**
	 * A job that is still being worked on.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $answer What collect_job() returned.
	 * @return array{pending: bool, retry_after: int, credits: int, managed: bool}
	 */
	private function waiting( array $answer ): array {
		return [
			'pending'     => true,
			'retry_after' => (int) ( $answer['retry_after'] ?? ProxyClient::RETRY_MIN_SECONDS ),
			'credits'     => 0,
			'managed'     => true,
		];
	}

	/**
	 * A job the Worker ended without a reply: refused, failed or expired. Any credits it charged still count.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $answer     What collect_job() returned.
	 * @param string              $empty_code What an empty answer is called for this kind of work.
	 * @return array<string,mixed>
	 */
	private function ended( array $answer, string $empty_code ): array {
		$credits = (int) ( $answer['credits'] ?? 0 );
		$code    = match ( true ) {
			'refused' === $answer['state']                                  => 'background_job_refused',
			'expired' === $answer['state']                                  => 'background_job_expired',
			'failed' === $answer['state'] && 'empty_answer' === ( $answer['code'] ?? '' ) => $empty_code,
			default                                                         => 'background_job_failed',
		};

		return $this->settled( $this->failed( $code, $credits, true ) );
	}

	/**
	 * Mark a result as the Worker's final answer for a job, so the run stops holding the job id.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $result A result.
	 * @return array<string,mixed>
	 */
	private function settled( array $result ): array {
		$result['settled'] = true;

		return $result;
	}

	/**
	 * Nothing was submitted and nothing was spent: the skill may use the synchronous method.
	 *
	 * @since NEXT_VERSION
	 * @return array{error: string, message: string, use_sync: bool, credits: int, managed: bool}
	 */
	private function use_sync(): array {
		return $this->failed( 'background_batch_unavailable', 0, false ) + [ 'use_sync' => true ];
	}

	/**
	 * Days that a dated proposal is waiting on.
	 *
	 * @since 2.5.0
	 * @param int $user_id The person the run acts as.
	 * @return string[]
	 */
	private function waiting_days( int $user_id ): array {
		$days = [];
		// The calendar is site wide for someone who may edit others' posts, and their own otherwise, as on the grid.
		$owner = \user_can( $user_id, 'edit_others_posts' ) ? null : $user_id;
		foreach ( $this->store()->proposals_for_review( $owner, true, 1, 100 )['items'] as $proposal ) {
			$when = ProposalApplier::scheduled_for( $proposal );
			if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})T/', $when, $match ) ) {
				$days[] = $match[1];
			}
		}

		return $days;
	}

	/**
	 * Whether the step of the run asking is the one executing, so a request always goes through the background lane.
	 *
	 * A skill that keeps its context and calls it later, outside a step, would otherwise reach the ordinary route and
	 * spend the person's own credits.
	 *
	 * @since 2.5.0
	 * @param int $run_id The run asking.
	 * @return bool
	 */
	private function in_scope( int $run_id ): bool {
		return BackgroundScope::active() && BackgroundScope::run_id() === $run_id;
	}

	/**
	 * The refusal for a call made outside the run's own step.
	 *
	 * @since 2.5.0
	 * @return array{error: string, message: string, credits: int, managed: bool}
	 */
	private function out_of_scope(): array {
		return $this->failed( 'background_unavailable', 0, false );
	}

	/**
	 * A failure, worded for the person.
	 *
	 * @since 2.5.0
	 * @param string $code    Stored error code.
	 * @param int    $credits Credits charged before it failed.
	 * @param bool   $managed Whether those credits came from Plume's allowance.
	 * @return array{error: string, message: string, credits: int, managed: bool}
	 */
	private function failed( string $code, int $credits, bool $managed ): array {
		$text = RunErrors::describe( $code );

		return [
			'error'   => $code,
			'message' => trim( $text['message'] . ' ' . $text['next'] ),
			'credits' => $credits,
			'managed' => $managed,
		];
	}

	/**
	 * No usable route.
	 *
	 * @since 2.5.0
	 * @param string $reason Sentence for the person.
	 * @return array{error: string, message: string, credits: int, managed: bool}
	 */
	private function skipped( string $reason ): array {
		return [
			'error'   => 'background_unavailable',
			'message' => $reason,
			'credits' => 0,
			'managed' => false,
		];
	}

	/**
	 * The route, built when first used.
	 *
	 * @since 2.5.0
	 * @return BackgroundRoute
	 */
	private function route(): BackgroundRoute {
		return $this->route ??= new BackgroundRoute();
	}

	/**
	 * The store, built when first used.
	 *
	 * @since 2.5.0
	 * @return RunStore
	 */
	private function store(): RunStore {
		return $this->store ??= new RunStore();
	}
}
