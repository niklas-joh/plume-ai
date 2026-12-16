<?php
/**
 * The weekly briefing: Plume's first background skill.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Skills;

use Plume\Content\CalendarSuggestions;
use Plume\Content\ContentGaps;
use Plume\Content\ProviderFailure;
use Plume\Content\SiteCalendar;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\WordPressAiProvider;
use Plume\Runs\RunContext;
use Plume\Runs\RunStore;
use Plume\Runs\StepHandler;
use Plume\Runs\StepResult;
use Plume\Settings\ProviderSettings;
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
 * **Money.** The Worker has no background lane yet, so a managed credit cannot be capped or kept apart from
 * the credits a person spends by hand. The skill therefore runs only when text goes to the site's own key,
 * Ollama or a provider connected in WordPress, decided by key and never by plan, and decided again in every
 * step that calls a provider, because a connection can go between steps.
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
	 * Whether text would go to a place the site owner pays for, not to Plume's metered service.
	 *
	 * Decided by key, never by plan: a provider connected in WordPress, Ollama, or a provider the site has its own
	 * key for. Everything else, including an own-key site that has no key for its default provider, would reach
	 * the managed service.
	 *
	 * @since NEXT_VERSION
	 * @param ProviderInterface $provider The provider a request would use.
	 * @return bool
	 */
	public function uses_site_key( ProviderInterface $provider ): bool {
		$settings = $this->settings ??= new ProviderSettings();

		return $provider instanceof WordPressAiProvider
			|| 'ollama' === $provider->get_slug()
			|| $settings->has_key( $provider->get_slug() );
	}

	/**
	 * The text provider, when it is one the site owner pays for.
	 *
	 * Builds it the way a real request does, which can ask the WordPress AI Client whether it can write text.
	 * So it belongs in a background step and in the request that switches the briefing on, never on a page load.
	 *
	 * @since NEXT_VERSION
	 * @return ProviderInterface|null Null when text would use Plume's own credits, or no provider can be built.
	 */
	public function own_provider(): ?ProviderInterface {
		$this->factory ??= new ProviderFactory( $this->settings ??= new ProviderSettings() );

		try {
			$provider = $this->factory->make_default();
		} catch ( ProviderException ) {
			return null;
		}

		return $this->uses_site_key( $provider ) ? $provider : null;
	}

	/**
	 * The sentence for a site that has no provider the skill may use.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function no_provider_message(): string {
		return \__( 'The weekly briefing needs an AI key of your own, or a provider connected in WordPress. Plume\'s included credits are not used for background work yet.', 'plume' );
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
		if ( null === $this->own_provider() ) {
			return StepResult::done( $line . ' ' . self::no_provider_message() );
		}

		$from = ( new \DateTimeImmutable( 'now', \wp_timezone() ) )->modify( '+' . self::DAYS_AHEAD . ' days' )->format( 'Y-m-d' );
		$days = CalendarSuggestions::empty_days( SiteCalendar::occupied_days( $context->user_id(), $from ), $from, CalendarSuggestions::WINDOW_DAYS, 1 );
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
		$provider = $this->own_provider();
		if ( null === $provider ) {
			return StepResult::done( (string) ( $state['line'] ?? '' ) . ' ' . self::no_provider_message() );
		}

		$voice = ( new VoiceInjector() )->build_system_prompt( 'Post ideas for a publishing calendar', $context->user_id() );
		try {
			$result = CalendarSuggestions::suggest(
				$provider,
				CalendarSuggestions::clip( $voice, CalendarSuggestions::MAX_VOICE_CHARS, false ),
				SiteCalendar::categories(),
				SiteCalendar::recent_titles(),
				[ $day ],
				\get_locale()
			);
		} catch ( ProviderException $e ) {
			return StepResult::fail( $this->code_for( $e ) );
		}

		if ( $result['credits'] > 0 ) {
			// Spent on a route that was meant to cost Plume nothing. Stop before the dearer call.
			$context->charge( $result['credits'] );
			( $this->schedule ??= new WeeklyBriefingSchedule() )->stop_after_charge( $context->run_id() );
			return StepResult::fail( 'unexpected_charge' );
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
		$provider = $this->own_provider();
		if ( null === $provider ) {
			return StepResult::done( $line . ' ' . self::no_provider_message() );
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
		$charged = $response->credits_charged;
		if ( $charged > 0 ) {
			$context->charge( $charged );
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

		if ( $charged > 0 ) {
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
