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
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Voice\SiteVoice;
use Plume\Voice\VoiceInjector;

/**
 * The work behind `RunContext::free_days()`, `ideas()` and `draft()` (capability 'background.drafting').
 *
 * A skill gets plain arrays and never a provider, a key or the managed service's address. Each call asks
 * `BackgroundRoute` where text goes, so a route that changed since the last step is used or refused here.
 * Every result says which credits the call was charged and whether they came from Plume's allowance,
 * so the run context can report them.
 *
 * @since NEXT_VERSION
 */
final class BackgroundDrafting {

	/**
	 * Days from today to the first day that may be proposed, so there is time to read it first.
	 *
	 * @since NEXT_VERSION
	 */
	public const DAYS_AHEAD = 2;

	/**
	 * Days looked at for a free one.
	 *
	 * @since NEXT_VERSION
	 */
	public const WINDOW_DAYS = 7;

	/**
	 * What the managed service charges for one generated post, in credits. Pinned to the Worker by a test.
	 *
	 * @since NEXT_VERSION
	 */
	public const DRAFT_CREDITS = 10;

	/**
	 * Sampling temperature for a post, the same as the Generator uses.
	 *
	 * @since NEXT_VERSION
	 */
	private const TEMPERATURE = 0.7;

	/**
	 * Most days one call to ideas() looks at.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_DAYS = 7;

	/**
	 * Longest title and angle sent, in characters, so a caller cannot make one request dear.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_TITLE_CHARS = 200;

	/**
	 * Longest angle sent, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_ANGLE_CHARS = 500;

	/**
	 * Inject the collaborators. Built when first needed.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param int      $user_id   The person the run acts as.
	 * @param int      $run_id    The run asking. It must be the run whose step is executing.
	 * @param string[] $days      Civil dates (`Y-m-d`) to fill.
	 * @param int      $remaining Credits left in the run's budget. A managed call is refused, with no request, when none are left.
	 * @return array{ideas?: array<int,array{day: string, title: string, reason: string}>, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function ideas( int $user_id, int $run_id, array $days, int $remaining ): array {
		$days  = array_slice( array_values( array_filter( array_map( 'strval', $days ), static fn ( string $day ): bool => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) ), 0, self::MAX_DAYS );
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
	 * @since NEXT_VERSION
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
		$title = PostIdeas::clip( $title, self::MAX_TITLE_CHARS );
		$angle = PostIdeas::clip( $angle, self::MAX_ANGLE_CHARS );
		$route = $this->route()->resolve();
		if ( null === $route['provider'] ) {
			return $this->skipped( $route['skip'] );
		}
		if ( $route['managed'] && $remaining < self::DRAFT_CREDITS ) {
			return $this->failed( 'background_run_limit', 0, true );
		}

		$provider = $route['provider'];
		$voice    = SiteVoice::get();
		$tone     = '' !== ( $voice['tone'] ?? '' ) ? $voice['tone'] : 'professional';
		try {
			$response = $provider->complete(
				new CompletionRequest(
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
				)
			);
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
	 * Days that a dated proposal is waiting on.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param int $run_id The run asking.
	 * @return bool
	 */
	private function in_scope( int $run_id ): bool {
		return BackgroundScope::active() && BackgroundScope::run_id() === $run_id;
	}

	/**
	 * The refusal for a call made outside the run's own step.
	 *
	 * @since NEXT_VERSION
	 * @return array{error: string, message: string, credits: int, managed: bool}
	 */
	private function out_of_scope(): array {
		return $this->failed( 'background_unavailable', 0, false );
	}

	/**
	 * A failure, worded for the person.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @return BackgroundRoute
	 */
	private function route(): BackgroundRoute {
		return $this->route ??= new BackgroundRoute();
	}

	/**
	 * The store, built when first used.
	 *
	 * @since NEXT_VERSION
	 * @return RunStore
	 */
	private function store(): RunStore {
		return $this->store ??= new RunStore();
	}
}
