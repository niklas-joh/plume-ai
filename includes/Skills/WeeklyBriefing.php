<?php
/**
 * The weekly briefing: Plume's first background skill.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Skills;

use Plume\Content\PostIdeas;
use Plume\Content\ContentGaps;
use Plume\Content\ProviderFailure;
use Plume\Content\SiteCalendar;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\WordPressAiProvider;
use Plume\Runs\RunContext;
use Plume\Runs\RunStore;
use Plume\Runs\StepHandler;
use Plume\Runs\StepResult;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;
use Plume\Tools\ToolPermissions;
use Plume\Voice\SiteVoice;
use Plume\Voice\VoiceInjector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Looks over the site, then proposes one post for the next free day on the calendar.
 *
 * Three steps, one provider call at most in each, so no request runs long:
 *
 *  1. `gather`: counts what needs attention (no model, no text sent anywhere), queues next Monday's run,
 *     and decides whether to go on. It stops when switched off, when last week's post is still waiting,
 *     when scheduling is switched off, when the text would be paid for with Plume's own credits, or
 *     when the calendar is full.
 *  2. `idea`: one post idea for the free day, from the calendar ideas code.
 *  3. `write`: the post, with the Generator's prompt, saved as a proposal dated on that day.
 *
 * Nothing is scheduled or published here. The only write is a proposal that a person reads and approves.
 * The day is a fact this class computes, never something the model chooses.
 *
 * **Money.** Text goes to the site's own key, Ollama or a provider connected in WordPress when it has one,
 * and none of that costs Plume anything. A site with none of them is served by Plume's managed service
 * through the Worker's background lane: a small monthly allowance kept apart from the credits a person
 * spends by hand, with a limit for every run. The route is decided by key, never by plan, and again in every
 * step that calls a provider, because a connection can go between steps. When the lane is not on, or the
 * Worker is an old one, the week is skipped with a plain sentence and nothing is sent.
 *
 * @since NEXT_VERSION
 */
final class WeeklyBriefing implements StepHandler {

	/**
	 * The skill's slug, as runs are stored.
	 *
	 * @since NEXT_VERSION
	 */
	public const SLUG = 'weekly-briefing';

	/**
	 * Local time of day the proposed post is scheduled for.
	 *
	 * @since NEXT_VERSION
	 */
	public const POST_TIME = '09:00';

	/**
	 * Days from today to the first day that may be proposed, so there is time to read it first.
	 *
	 * @since NEXT_VERSION
	 */
	public const DAYS_AHEAD = 2;

	/**
	 * Sampling temperature for the post, the same as the Generator uses.
	 *
	 * @since NEXT_VERSION
	 * @var float
	 */
	private const TEMPERATURE = 0.7;

	/**
	 * Inject the provider factory. Built when first needed, so registering the skill costs nothing.
	 *
	 * @since NEXT_VERSION
	 * @param ProviderFactory|null        $factory  Builds the text provider.
	 * @param ProviderSettings|null       $settings Reads which providers have a key.
	 * @param RunStore|null               $store    Reads waiting proposals.
	 * @param WeeklyBriefingSchedule|null $schedule The switch and the Monday chain.
	 */
	public function __construct(
		private ?ProviderFactory $factory = null,
		private ?ProviderSettings $settings = null,
		private ?RunStore $store = null,
		private ?WeeklyBriefingSchedule $schedule = null,
	) {}

	/**
	 * Register the skill with the background run engine, its REST routes and its daily check.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_filter(
			'plume_background_run_handlers',
			static function ( $handlers ) {
				$handlers               = is_array( $handlers ) ? $handlers : [];
				$handlers[ self::SLUG ] = new self();
				return $handlers;
			}
		);
		\add_action( 'plume_register_rest_routes', [ WeeklyBriefingRestController::class, 'register_routes' ] );
		WeeklyBriefingSchedule::register();
	}

	/**
	 * A person must be able to publish posts, because the post it proposes is a scheduled one.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function capability(): string {
		return 'publish_posts';
	}

	/**
	 * Do the next step.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	public function step( RunContext $context ): StepResult {
		$schedule = $this->schedule ??= new WeeklyBriefingSchedule();
		if ( ! $schedule->enabled() ) {
			return StepResult::done( \__( 'The weekly briefing is switched off, so nothing was proposed.', 'plume' ) );
		}

		$stage = (string) ( $context->state()['stage'] ?? 'gather' );

		return match ( $stage ) {
			'idea'  => $this->idea( $context ),
			'write' => $this->write( $context ),
			default => $this->gather( $context ),
		};
	}

	/**
	 * Credits one run may spend from the Worker's background allowance.
	 *
	 * The same figure as the Worker's per-run limit, pinned by a test, so a run stops here before the
	 * Worker has to refuse it. A run on an own, Ollama or connected route carries the number too but spends
	 * none of it, so every run starts with the same budget and a change of route between Mondays cannot stop one.
	 *
	 * @since NEXT_VERSION
	 */
	public const RUN_BUDGET = 20;

	/**
	 * Decide where text would go, and whether the briefing may run on that route.
	 *
	 * Builds the provider the way a real request does, which can ask the WordPress AI Client whether it can write
	 * text. So it belongs in a background step and in the request that switches the briefing on, never on a page load.
	 *
	 * - Own route: a provider connected in WordPress, Ollama, or a provider the site has a key for. Plume is not paid.
	 * - Managed route: Claude through the Plume service, which needs the Worker's background lane to be on.
	 * - Anything else is skipped with a sentence: no provider, or a Pro site with its own keys and none for this
	 *   provider (the Worker refuses it), or the lane is off.
	 *
	 * @since NEXT_VERSION
	 * @return array{provider: ?ProviderInterface, managed: bool, skip: string} The provider and the route, or the sentence for a site that cannot run it.
	 */
	public function resolve(): array {
		$settings      = $this->settings ??= new ProviderSettings();
		$this->factory ??= new ProviderFactory( $settings );

		try {
			$provider = $this->factory->make_default();
		} catch ( ProviderException ) {
			return [
				'provider' => null,
				'managed'  => false,
				'skip'     => self::no_provider_message(),
			];
		}

		$slug = $provider->get_slug();
		$tier = TierManager::get_user_tier();
		if ( $this->factory->is_managed_route( $slug, $tier ) ) {
			// The lane serves Claude only, and only when the Worker has said it is on. Nothing is sent otherwise.
			if ( 'claude' !== $slug || ! ManagedCatalogue::background( $tier ) ) {
				return [
					'provider' => null,
					'managed'  => false,
					'skip'     => self::lane_unavailable_message(),
				];
			}
			return [
				'provider' => $provider,
				'managed'  => true,
				'skip'     => '',
			];
		}

		if ( $provider instanceof WordPressAiProvider || 'ollama' === $slug || $settings->has_key( $slug ) ) {
			return [
				'provider' => $provider,
				'managed'  => false,
				'skip'     => '',
			];
		}

		return [
			'provider' => null,
			'managed'  => false,
			'skip'     => self::no_provider_message(),
		];
	}

	/**
	 * The sentence for a site that has no provider the skill can use.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function no_provider_message(): string {
		return \__( 'The weekly briefing needs an AI key of your own for the provider this site uses, Ollama, or a provider connected in WordPress.', 'plume' );
	}

	/**
	 * The sentence for a site that would use Plume's included service, when that cannot be used for background work.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function lane_unavailable_message(): string {
		return \__( 'Plume\'s included service is not available for background work on this site right now, so no post was proposed. It tries again next week. You can also add an AI key of your own or connect a provider in WordPress.', 'plume' );
	}

	/**
	 * The sentence shown when someone tries to switch the briefing on and Plume's included service cannot do it.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function lane_off_message(): string {
		return \__( 'Plume\'s included service cannot do background work on this site right now, so the weekly briefing stays off. You can also add an AI key of your own or connect a provider in WordPress.', 'plume' );
	}

	/**
	 * Step one: count, queue next Monday, and decide whether to go on.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	private function gather( RunContext $context ): StepResult {
		// First, so a week that is skipped for any reason below does not end the chain. A run a person started never does.
		if ( 'schedule' === $context->trigger_type() ) {
			( $this->schedule ??= new WeeklyBriefingSchedule() )->arm();
		}

		$line = $this->counts_line( $context->user_id() );

		if ( ( $this->store ??= new RunStore() )->has_waiting_proposal( self::SLUG ) ) {
			return StepResult::done( $line . ' ' . \__( 'Last week\'s post is still waiting for your review.', 'plume' ) );
		}
		if ( $this->earlier_run_in_progress( $context->run_id() ) ) {
			return StepResult::done( $line . ' ' . \__( 'Another briefing is already being prepared, so this one stopped.', 'plume' ) );
		}
		if ( ToolPermissions::publishing_is_off( 'future' ) ) {
			return StepResult::done( $line . ' ' . \__( 'Scheduling posts is switched off in the Plume settings, so no post was proposed.', 'plume' ) );
		}
		$route = $this->resolve();
		if ( null === $route['provider'] ) {
			return StepResult::done( $line . ' ' . $route['skip'] );
		}

		$from = ( new \DateTimeImmutable( 'now', \wp_timezone() ) )->modify( '+' . self::DAYS_AHEAD . ' days' )->format( 'Y-m-d' );
		$days = PostIdeas::empty_days( SiteCalendar::occupied_days( $context->user_id(), $from ), $from, PostIdeas::WINDOW_DAYS, 1 );
		if ( [] === $days ) {
			return StepResult::done( $line . ' ' . \__( 'Your calendar is full for the next two weeks, so no post was proposed.', 'plume' ) );
		}

		return StepResult::next(
			[
				'stage' => 'idea',
				'day'   => $days[0],
				'line'  => $line,
			]
		);
	}

	/**
	 * Step two: one post idea for the free day.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	private function idea( RunContext $context ): StepResult {
		$state    = $context->state();
		$day      = (string) ( $state['day'] ?? '' );
		$route    = $this->resolve();
		$provider = $route['provider'];
		if ( null === $provider ) {
			return StepResult::done( (string) ( $state['line'] ?? '' ) . ' ' . $route['skip'] );
		}

		$voice = ( new VoiceInjector() )->build_system_prompt( 'Post ideas for a publishing calendar', $context->user_id() );
		try {
			$result = PostIdeas::suggest(
				$provider,
				PostIdeas::clip( $voice, PostIdeas::MAX_VOICE_CHARS, false ),
				SiteCalendar::categories(),
				SiteCalendar::recent_titles(),
				[ $day ],
				\get_locale()
			);
		} catch ( ProviderException $e ) {
			return StepResult::fail( $this->code_for( $e ) );
		}

		if ( $result['credits'] > 0 ) {
			if ( ! $route['managed'] ) {
				// Reported on a route that was meant to cost Plume nothing. It is not counted against Plume's
				// allowance, because it was not taken from it. Stop before the dearer call.
				( $this->schedule ??= new WeeklyBriefingSchedule() )->stop_after_charge( $context->run_id() );
				return StepResult::fail( 'unexpected_charge' );
			}
			// On Plume's included service a charge is the normal case. The run's limit and the Worker's allowance cap it.
			$context->charge( $result['credits'] );
		}
		if ( [] === $result['ideas'] ) {
			return StepResult::fail( 'idea_unreadable' );
		}

		return StepResult::next(
			[
				'stage'  => 'write',
				'day'    => $day,
				'line'   => (string) ( $state['line'] ?? '' ),
				'title'  => $result['ideas'][0]['title'],
				'reason' => $result['ideas'][0]['reason'],
			]
		);
	}

	/**
	 * Step three: write the post and save it as a proposal dated on its day.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	private function write( RunContext $context ): StepResult {
		$state    = $context->state();
		$line     = (string) ( $state['line'] ?? '' );
		$day      = (string) ( $state['day'] ?? '' );
		$title    = (string) ( $state['title'] ?? '' );
		$reason   = (string) ( $state['reason'] ?? '' );
		$route    = $this->resolve();
		$provider = $route['provider'];
		if ( null === $provider ) {
			return StepResult::done( $line . ' ' . $route['skip'] );
		}

		$voice = SiteVoice::get();
		$tone  = '' !== ( $voice['tone'] ?? '' ) ? $voice['tone'] : 'professional';
		try {
			$response = $provider->complete(
				new CompletionRequest(
					messages:    [
						[
							'role'    => 'user',
							'content' => GeneratorModule::build_prompt( $title, '', $tone, 'medium' ),
						],
					],
					system:      ( new VoiceInjector() )->build_system_prompt( 'Post generation', $context->user_id() ),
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
			return StepResult::fail( $this->code_for( $e ) );
		}

		// A charge after the post is written is reported, but the paid post is still saved below.
		// A charge on a route that should cost Plume nothing switches the briefing off. On Plume's included
		// service it is the normal case and is only counted.
		$charged    = $response->credits_charged;
		$unexpected = $charged > 0 && ! $route['managed'];
		if ( $charged > 0 && $route['managed'] ) {
			$context->charge( $charged );
		}
		if ( $unexpected ) {
			// Never a second week of it: the switch goes off and what is queued is cancelled.
			( $this->schedule ??= new WeeklyBriefingSchedule() )->stop_after_charge( $context->run_id() );
		}

		$content = trim( $response->content );
		if ( '' === $content ) {
			return StepResult::fail( 'post_empty' );
		}

		$proposed = $context->call(
			'plan_post',
			[
				'analysis' => '' !== $reason ? $reason : $title,
				'title'    => $title,
				'outline'  => $reason,
				'content'  => $content,
				'status'   => 'draft',
			],
			\sprintf(
				/* translators: %s: post title. */
				\__( 'Publish the new post "%s" on its day', 'plume' ),
				$title
			),
			[ 'scheduled_for' => $day . 'T' . self::POST_TIME ]
		);
		if ( isset( $proposed['error'] ) ) {
			return StepResult::fail( 'proposal_refused' );
		}

		$when = \wp_date( \_x( 'l j F', 'weekday, day and month', 'plume' ), ( new \DateTimeImmutable( $day . ' ' . self::POST_TIME, \wp_timezone() ) )->getTimestamp() );
		$text = \sprintf(
			/* translators: 1: post title, 2: weekday and date, for example "Thursday 24 December". */
			\__( 'Proposed "%1$s" for %2$s.', 'plume' ),
			$title,
			$when
		);

		if ( $unexpected ) {
			$text .= ' ' . \__( 'The weekly briefing was switched off because your AI provider reported a charge.', 'plume' );
		}

		return StepResult::done( $line . ' ' . $text );
	}

	/**
	 * Whether an older run of this skill is running or part way through, so two cannot both call the provider.
	 *
	 * Runs waiting for their Monday (queued, started by the schedule, no step taken) do not count. A run that
	 * has taken a step always counts. When two runs are both at their first step the newer one stops, so exactly
	 * one goes on.
	 *
	 * @since NEXT_VERSION
	 * @param int $run_id This run.
	 * @return bool
	 */
	private function earlier_run_in_progress( int $run_id ): bool {
		foreach ( ( $this->store ??= new RunStore() )->skill_runs( self::SLUG, [ RunStore::QUEUED, RunStore::RUNNING ] ) as $other ) {
			if ( $other['id'] === $run_id ) {
				continue;
			}
			$waiting = 'schedule' === $other['trigger_type'] && 0 === $other['steps'] && RunStore::QUEUED === $other['status'];
			if ( $waiting ) {
				continue;
			}
			// A run that has taken a step is past this check and may be calling the provider, whatever its id.
			// Two runs still at their first step settle it by id, so exactly one goes on.
			if ( $other['steps'] > 0 || $other['id'] < $run_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What the site needs looked at, in one sentence. Counts only: no post text is read.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person the run acts as.
	 * @return string
	 */
	private function counts_line( int $user_id ): string {
		$parts = [];

		$seo = (int) ( ContentGaps::get_for_user( $user_id )['gaps']['seo_fields']['count'] ?? 0 );
		if ( $seo > 0 ) {
			/* translators: %d: number of posts. */
			$parts[] = \sprintf( \_n( '%d post needs SEO details', '%d posts need SEO details', $seo, 'plume' ), $seo );
		}

		$drafts = $this->drafts_waiting( $user_id );
		if ( $drafts > 0 ) {
			/* translators: %d: number of drafts. */
			$parts[] = \sprintf( \_n( '%d draft waiting', '%d drafts waiting', $drafts, 'plume' ), $drafts );
		}

		if ( \user_can( $user_id, 'moderate_comments' ) ) {
			$comments = (int) \wp_count_comments()->moderated;
			if ( $comments > 0 ) {
				/* translators: %d: number of comments. */
				$parts[] = \sprintf( \_n( '%d comment to moderate', '%d comments to moderate', $comments, 'plume' ), $comments );
			}
		}

		if ( [] === $parts ) {
			return \__( 'Nothing needs your attention this week.', 'plume' );
		}

		return \ucfirst( \implode( ', ', $parts ) ) . '.';
	}

	/**
	 * Drafts a person could edit: all of them, or only their own.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return int
	 */
	private function drafts_waiting( int $user_id ): int {
		$counts = \wp_count_posts( 'post' );
		if ( \user_can( $user_id, 'edit_others_posts' ) ) {
			return (int) $counts->draft;
		}

		$own = new \WP_Query(
			[
				'post_type'      => 'post',
				'post_status'    => 'draft',
				'author'         => $user_id,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			]
		);

		return (int) $own->found_posts;
	}

	/**
	 * The stored error code for a provider failure: the same codes the calendar ideas route uses.
	 *
	 * @since NEXT_VERSION
	 * @param ProviderException $e What went wrong.
	 * @return string
	 */
	private function code_for( ProviderException $e ): string {
		return ProviderFailure::describe( $e )[1];
	}
}
