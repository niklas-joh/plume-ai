<?php
/**
 * Plan my week: drafts a post for each free day on the calendar, a week ahead.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Skills;

use Plume\Extension\Api;
use Plume\Extension\Hooks;
use Plume\Pro\Admin\PlanMyWeekNotice;
use Plume\Pro\Licensing\Freemius;
use Plume\Runs\RunContext;
use Plume\Runs\StepHandler;
use Plume\Runs\StepResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Looks at the next week of the calendar, thinks of a post for each free day and writes it.
 *
 * Every post is saved as a dated proposal in the review inbox. Nothing is scheduled or published
 * until a person approves it. The date is a fact this class computes from the calendar, never
 * something the model chooses. The run reads only the site's own categories and titles, so it never
 * reads outside text and is never tainted.
 *
 * Steps, with one text request at most in each, so no request runs long:
 *
 *  1. `gather`: checks it is on, licensed and not paused, takes a lock so two runs cannot overlap,
 *     and asks for the free days.
 *  2. `ideas`: one request for one idea per day.
 *  3. `write`: one post a step, each saved as a proposal before the next is written, so a run that
 *     stops part way keeps what it already paid for.
 *
 * Unless a person chose "Plan now", each request goes to Plume's background service as a batch job at
 * half the credits: the step sends it, then waits (`StepResult::wait()`) and collects it in a later
 * step. A run holds one job at a time. Where a batch is not available (an own key, a provider connected
 * in WordPress, an older Plume AI) Plume AI answers `use_sync` and the same step makes the request
 * straight away, as before. A job that was sent is never repeated through the synchronous route, so no
 * request is paid twice.
 *
 * The route (Plume's included service, an own key, Ollama or a provider connected in WordPress) is
 * chosen by Plume AI inside `RunContext::ideas()` and `draft()`. This class never sees a provider
 * or a key, and it reports no credits itself: Plume AI reports them to the run.
 *
 * @since 2.5.0
 */
final class PlanMyWeek implements StepHandler {

	/**
	 * The skill's slug, as runs are stored.
	 *
	 * @since 2.5.0
	 */
	public const SLUG = 'plan-my-week';

	/**
	 * Local time of day each proposed post is scheduled for.
	 *
	 * @since 2.5.0
	 */
	public const POST_TIME = '09:00';

	/**
	 * Credits one run may spend: four posts at 10 credits and the ideas at about 3, with room to spare.
	 * The Worker's Pro run limit is the same figure.
	 *
	 * @since 2.5.0
	 */
	public const RUN_BUDGET = 60;

	/**
	 * Option: holds `token:time` of the run that is planning, so a second run stops. It is taken with
	 * `add_option()`, which refuses to write when the option exists, so two runs starting together almost
	 * never both get it. It is not a database level guarantee, which is acceptable: a duplicate run is bounded
	 * by the run budget and the service's one call at a time. A lock older than LOCK_LIFETIME is ignored, so a run the engine ended without letting this
	 * class finish (budget reached, capability lost) cannot block the next one for long.
	 *
	 * @since 2.5.0
	 */
	public const LOCK = 'plume_pro_plan_week_lock';

	/**
	 * Seconds a lock holds after the owning run last refreshed it. Every step of a run refreshes it, and the
	 * longest gap Plume AI leaves between two steps of a waiting run is about 66 minutes (an hour and up to ten
	 * per cent), so a live run keeps its lock. A run the engine ends without letting this class finish (Stop, the
	 * person removed, 26 hours without a result) frees its lock after this long. A site that WP-Cron visits more than
	 * this late could start a second run; that is bounded by the run budget, one waiting job per run and the
	 * service's three waiting jobs per site, and a day that already holds a proposal is not planned twice.
	 *
	 * @since 2.5.0
	 */
	public const LOCK_LIFETIME = 7200;

	/**
	 * Most times a run waits and tries again to send a job because the service already holds three for this site.
	 * The count is for the whole run, so a week cannot spend its steps on retries.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_SUBMITS = 3;

	/**
	 * Most times a run waits and asks again after a result could not be fetched for a reason that may pass.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_COLLECT_ERRORS = 3;

	/**
	 * Seconds to wait before sending a job again when the service holds three already. The engine keeps this
	 * between three minutes and an hour.
	 *
	 * @since NEXT_VERSION
	 */
	public const SUBMIT_RETRY_SECONDS = 180;

	/**
	 * Codes of a collected result that end the job for good. Any other trouble fetching a result may pass, and
	 * the job stays outstanding, so it is asked about again.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const FINAL_COLLECT_CODES = [
		'background_job_not_found',
		'background_job_refused',
		'background_job_expired',
		'background_job_failed',
		'idea_unreadable',
		'post_empty',
	];

	/**
	 * Length of the random token used to identify a lock.
	 *
	 * @since 2.5.0
	 */
	public const LOCK_TOKEN_LENGTH = 12;

	/**
	 * Transient: set by the Plan overnight and Plan now buttons just before they start a run, so that run is
	 * known to be a person's own and is not retried or held back by a pause. The value is '1' for a run that may
	 * wait for batch results and 'now' for one that must ask for every answer straight away.
	 *
	 * @since 2.5.0
	 */
	public const MANUAL = 'plume_pro_plan_week_manual';

	/**
	 * Transient: set when a scheduled run has asked for its one retry, so the retry is not retried.
	 *
	 * @since 2.5.0
	 */
	public const RETRY = 'plume_pro_plan_week_retry';

	/**
	 * Whether this site's Plume Pro licence is paid and active. Replaceable in tests.
	 *
	 * @var callable|null
	 */
	private $licensed;

	/**
	 * Build the skill.
	 *
	 * @since 2.5.0
	 * @param callable|null $licensed Returns whether the licence is paid and active. Defaults to the Freemius check.
	 */
	public function __construct( ?callable $licensed = null ) {
		$this->licensed = $licensed;
	}

	/**
	 * Register the skill with the background run engine.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register(): void {
		add_filter(
			Hooks::BACKGROUND_SKILLS,
			static function ( $handlers ) {
				$list = is_array( $handlers ) ? $handlers : [];

				$list[ self::SLUG ] = new self();

				return $list;
			}
		);
	}

	/**
	 * A person must be able to publish posts, because each post it proposes is a scheduled one.
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public function capability(): string {
		return 'publish_posts';
	}

	/**
	 * Do the next step.
	 *
	 * @since 2.5.0
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	public function step( RunContext $context ): StepResult {
		$state = $context->state();
		$stage = (string) ( $state['stage'] ?? 'gather' );

		return match ( $stage ) {
			'ideas' => $this->ideas( $context, $state ),
			'write' => $this->write( $context, $state ),
			default => $this->gather( $context ),
		};
	}

	/**
	 * Step one: the checks, the lock and the free days.
	 *
	 * @since 2.5.0
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	private function gather( RunContext $context ): StepResult {
		// Both flags are site wide, set just before a run is queued, and read once by the next run to get here.
		// A button press while a retry is waiting can take the retry's flag. That costs at most one extra
		// retry, bounded by the service's one call at a time and its monthly run limit.
		$flag    = get_transient( self::MANUAL );
		$manual  = false !== $flag;
		$sync    = 'now' === $flag;
		$retried = false !== get_transient( self::RETRY );
		delete_transient( self::MANUAL );
		delete_transient( self::RETRY );

		// A person who pressed Plan overnight was promised a notice, so every way their run can end leaves one.
		$notify = $manual && ! $sync;

		if ( ! PlanMyWeekSettings::enabled() ) {
			return $this->ended( __( 'Plan my week is switched off, so nothing was planned.', 'plume-pro' ), $notify );
		}
		if ( $manual ) {
			// A person pressing the button has seen the pause, so it ends here.
			PlanMyWeekSettings::set_paused( '' );
		} elseif ( '' !== PlanMyWeekSettings::paused() ) {
			return StepResult::done( PlanMyWeekSettings::paused() );
		}
		if ( ! $this->is_licensed() ) {
			return $this->ended( __( 'Your Plume Pro licence is not active, so no posts were planned.', 'plume-pro' ), $notify );
		}
		$token = wp_generate_password( self::LOCK_TOKEN_LENGTH, false );
		if ( ! self::take_lock( $token ) ) {
			return $this->ended( __( 'Another planning run is already going, so this one stopped.', 'plume-pro' ), $notify );
		}

		$days = $context->free_days( PlanMyWeekSettings::per_week() );
		if ( [] === $days ) {
			return $this->finish( $token, __( 'Your calendar is full for the next week, so no posts were planned.', 'plume-pro' ), $notify ? [ 'sync' => false ] : null );
		}

		return StepResult::next(
			[
				'stage'   => 'ideas',
				'token'   => $token,
				'days'    => $days,
				'manual'  => $manual,
				'retried' => $retried,
				'sync'    => $sync,
			]
		);
	}

	/**
	 * Step two: one idea for each free day. On a batch run this step sends the request and the next ones collect it.
	 *
	 * @since 2.5.0
	 * @param RunContext          $context The run.
	 * @param array<string,mixed> $state   What the last step kept.
	 * @return StepResult
	 */
	private function ideas( RunContext $context, array $state ): StepResult {
		$token  = (string) ( $state['token'] ?? '' );
		$wanted = array_map( 'strval', (array) ( $state['days'] ?? [] ) );

		if ( ! self::keep_lock( $token ) ) {
			return StepResult::done( self::taken_over_notice() );
		}

		// A job that was sent is always collected, whatever the installed Plume AI offers now, so it is never asked for twice.
		$result = null;
		$job    = (string) ( $state['job'] ?? '' );
		if ( '' !== $job ) {
			$got = $context->collect_ideas( $job, $wanted );
			if ( $this->still_waiting( $got ) ) {
				return $this->wait_again( $state, $got );
			}
			unset( $state['job'] );
			$result = $got;
		} elseif ( $this->may_batch( $state ) ) {
			$sent = $context->submit_ideas( $wanted );
			if ( ! empty( $sent['use_sync'] ) ) {
				$state['direct'] = true;
			} else {
				return $this->after_submit( $state, $sent );
			}
		}
		$result ??= $context->ideas( $wanted );

		if ( isset( $result['error'] ) ) {
			return $this->stopped( $state, 0, 0, (string) $result['error'], (string) ( $result['message'] ?? '' ) );
		}

		// The days are the calendar's. An idea for a day that was not asked for, or a second idea for a day, is dropped, so a
		// run never writes more posts than it asked for and never dates one on a day that was not free.
		$ideas = [];
		foreach ( (array) ( $result['ideas'] ?? [] ) as $idea ) {
			$day = (string) $idea['day'];
			if ( ! in_array( $day, $wanted, true ) || isset( $ideas[ $day ] ) ) {
				continue;
			}
			$ideas[ $day ] = [
				'day'    => $day,
				'title'  => (string) $idea['title'],
				'reason' => (string) $idea['reason'],
			];
		}
		$ideas = array_values( $ideas );
		if ( [] === $ideas ) {
			return $this->finish( $token, __( 'No post ideas could be read, so no posts were planned.', 'plume-pro' ), $state );
		}

		return StepResult::next(
			[
				'stage'    => 'write',
				'token'    => $token,
				'ideas'    => $ideas,
				'next'     => 0,
				'saved'    => 0,
				'manual'   => (bool) ( $state['manual'] ?? false ),
				'retried'  => (bool) ( $state['retried'] ?? false ),
				'sync'     => (bool) ( $state['sync'] ?? false ),
				'direct'   => (bool) ( $state['direct'] ?? false ),
				'submits'  => (int) ( $state['submits'] ?? 0 ),
				'collects' => 0,
			]
		);
	}

	/**
	 * Step three, repeated: write the next post and save it as a proposal dated on its day. On a batch run a post
	 * takes two or more steps: one sends it, the next collect it, and the one that collects it also saves it.
	 *
	 * @since 2.5.0
	 * @param RunContext          $context The run.
	 * @param array<string,mixed> $state   What the last step kept.
	 * @return StepResult
	 */
	private function write( RunContext $context, array $state ): StepResult {
		$token = (string) ( $state['token'] ?? '' );
		$ideas = (array) ( $state['ideas'] ?? [] );
		$index = (int) ( $state['next'] ?? 0 );
		$saved = (int) ( $state['saved'] ?? 0 );

		if ( ! self::keep_lock( $token ) ) {
			return StepResult::done( self::taken_over_notice() );
		}
		if ( ! isset( $ideas[ $index ] ) ) {
			return $this->finish( $token, $this->summary( $saved, count( $ideas ) ), $state );
		}

		$idea  = (array) $ideas[ $index ];
		$title = (string) ( $idea['title'] ?? '' );
		$angle = (string) ( $idea['reason'] ?? '' );
		$day   = (string) ( $idea['day'] ?? '' );
		$draft = null;
		$job   = (string) ( $state['job'] ?? '' );

		// A job that was sent is always collected, whatever the installed Plume AI offers now.
		if ( '' !== $job ) {
			$got = $context->collect_draft( $job );
			if ( $this->still_waiting( $got ) ) {
				return $this->wait_again( $state, $got );
			}
			unset( $state['job'] );
			$draft = $got;
		} elseif ( $this->may_batch( $state ) ) {
			$sent = $context->submit_draft( $title, $angle );
			if ( ! empty( $sent['use_sync'] ) ) {
				$state['direct'] = true;
			} else {
				return $this->after_submit( $state, $sent );
			}
		}
		$draft ??= $context->draft( $title, $angle );

		if ( isset( $draft['error'] ) ) {
			return $this->stopped( $state, $saved, count( $ideas ), (string) $draft['error'], (string) ( $draft['message'] ?? '' ) );
		}

		$proposed = $context->call(
			'plan_post',
			[
				'analysis' => '' !== $angle ? $angle : $title,
				'title'    => $title,
				'outline'  => $angle,
				'content'  => (string) ( $draft['content'] ?? '' ),
				'status'   => 'draft',
			],
			sprintf(
				/* translators: %s: post title. */
				__( 'Publish the new post "%s" on its day', 'plume-pro' ),
				$title
			),
			[ 'scheduled_for' => $day . 'T' . self::POST_TIME ]
		);
		$charged = ! empty( $draft['unexpected_charge'] );
		if ( isset( $proposed['error'] ) ) {
			// Refused, for example because scheduling is switched off in Plume. The post was paid for, so
			// pause the weeks that follow instead of paying for another one every week.
			$reason = (string) $proposed['error'];
			if ( $charged ) {
				PlanMyWeekSettings::set_enabled( false, 0 );
			} elseif ( 0 === $saved ) {
				PlanMyWeekSettings::set_paused(
					sprintf(
						/* translators: %s: the reason Plume gave, for example that scheduling is switched off. */
						__( 'Planning is paused. Plume could not save a post for review: %s Fix that, then press Plan now.', 'plume-pro' ),
						$reason
					)
				);
			}
			$text = sprintf(
				/* translators: %s: the reason Plume gave. */
				__( 'Plume could not save a post for review: %s', 'plume-pro' ),
				$reason
			);
			return $this->finish( $token, $charged ? $text . ' ' . self::charge_notice() : $text, $state );
		}

		++$saved;

		if ( $charged ) {
			// A route that should cost Plume nothing reported a charge. The post is saved. Never a second week of it.
			PlanMyWeekSettings::set_enabled( false, 0 );
			return $this->finish( $token, $this->summary( $saved, count( $ideas ) ) . ' ' . self::charge_notice(), $state );
		}

		$state['next']     = $index + 1;
		$state['saved']    = $saved;
		$state['collects'] = 0;

		return StepResult::next( $state );
	}

	/**
	 * End a run before it began, leaving a note for the person when they were promised one.
	 *
	 * @since NEXT_VERSION
	 * @param string $summary One plain sentence.
	 * @param bool   $notify  Whether to leave a note.
	 * @return StepResult
	 */
	private function ended( string $summary, bool $notify ): StepResult {
		if ( $notify ) {
			PlanMyWeekNotice::record( $summary );
		}

		return StepResult::done( $summary );
	}

	/**
	 * Whether this step may send its request as a batch job: the installed Plume AI offers it, the person did not
	 * choose Plan now, and no earlier request of this run came back as one to make straight away (`direct`: an own
	 * key, a provider connected in WordPress). Plume AI still decides, per request, whether a batch is possible.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $state The run's state.
	 * @return bool
	 */
	private function may_batch( array $state ): bool {
		return empty( $state['sync'] ) && empty( $state['direct'] ) && Api::supports( 'background.batch' );
	}

	/**
	 * What to do with the answer of a submit that did not say `use_sync`: wait for the job, wait and send again
	 * when the service already holds three jobs for this site, or stop. A job that was sent is never repeated
	 * through the synchronous route.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $state The run's state.
	 * @param array<string,mixed> $sent  What submit_ideas() or submit_draft() answered.
	 * @return StepResult
	 */
	private function after_submit( array $state, array $sent ): StepResult {
		$job = (string) ( $sent['job'] ?? '' );
		if ( '' !== $job ) {
			$state['job'] = $job;

			return StepResult::wait( $state, (int) ( $sent['retry_after'] ?? self::SUBMIT_RETRY_SECONDS ) );
		}

		$code = (string) ( $sent['error'] ?? '' );
		if ( 'background_jobs_limit' === $code && (int) ( $state['submits'] ?? 0 ) < self::MAX_SUBMITS ) {
			$state['submits'] = (int) ( $state['submits'] ?? 0 ) + 1;

			return StepResult::wait( $state, self::SUBMIT_RETRY_SECONDS );
		}

		return $this->stopped( $state, (int) ( $state['saved'] ?? 0 ), count( (array) ( $state['ideas'] ?? [] ) ), $code, (string) ( $sent['message'] ?? '' ) );
	}

	/**
	 * Whether a collected result says the job is not ready, or could not be fetched for a reason that may pass.
	 *
	 * A trouble that is not final leaves the job outstanding in Plume AI, and asking again is only a poll, so it
	 * costs nothing. After MAX_COLLECT_ERRORS of them in a row the run stops, because the answer may never come.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $got What collect_ideas() or collect_draft() answered.
	 * @return bool
	 */
	private function still_waiting( array $got ): bool {
		if ( ! empty( $got['pending'] ) ) {
			return true;
		}

		return isset( $got['error'] ) && ! in_array( (string) $got['error'], self::FINAL_COLLECT_CODES, true );
	}

	/**
	 * Wait again for the job the state holds, at the pace Plume AI asked for. A fetch that failed counts, and
	 * after MAX_COLLECT_ERRORS in a row the run stops.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $state The run's state, which keeps its job.
	 * @param array<string,mixed> $got   What collect_ideas() or collect_draft() answered.
	 * @return StepResult
	 */
	private function wait_again( array $state, array $got ): StepResult {
		if ( isset( $got['error'] ) ) {
			if ( (int) ( $state['collects'] ?? 0 ) < self::MAX_COLLECT_ERRORS ) {
				$state['collects'] = (int) ( $state['collects'] ?? 0 ) + 1;
			} else {
				return $this->stopped( $state, (int) ( $state['saved'] ?? 0 ), count( (array) ( $state['ideas'] ?? [] ) ), (string) $got['error'], (string) ( $got['message'] ?? '' ) );
			}
		} else {
			$state['collects'] = 0;
		}

		return StepResult::wait( $state, (int) ( $got['retry_after'] ?? self::SUBMIT_RETRY_SECONDS ) );
	}

	/**
	 * End the run because a request failed, keeping any posts already saved, and ask for one retry when the
	 * service was busy and the run was a scheduled one.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $state   The run's state.
	 * @param int                 $saved   Posts saved so far.
	 * @param int                 $planned Posts planned.
	 * @param string              $code    Error code from Plume AI.
	 * @param string              $message A sentence for the person from Plume AI.
	 * @return StepResult
	 */
	private function stopped( array $state, int $saved, int $planned, string $code, string $message ): StepResult {
		$token = (string) ( $state['token'] ?? '' );
		$text  = '' !== $message ? $message : __( 'Plume could not reach the text service.', 'plume-pro' );

		if ( 'unexpected_charge' === $code ) {
			// A route that should cost Plume nothing reported a charge. Never a second week of it.
			PlanMyWeekSettings::set_enabled( false, 0 );
			$text .= ' ' . self::charge_notice();
		}

		if ( in_array( $code, [ 'background_busy', 'background_jobs_limit' ], true ) && empty( $state['manual'] ) && empty( $state['retried'] ) && 0 === $saved ) {
			$queued = PlanMyWeekSchedule::queue_retry();
			if ( $queued ) {
				return $this->finish( $token, __( 'Plume was busy with another background task, so it will try again in 30 minutes.', 'plume-pro' ), $state );
			}
		}

		$lead = $saved > 0 ? $this->summary( $saved, $planned ) . ' ' . __( 'It then stopped.', 'plume-pro' ) : __( 'No posts were planned.', 'plume-pro' );

		return $this->finish( $token, $lead . ' ' . $text, $state );
	}

	/**
	 * The sentence for a run that switched planning off because a route that should be free reported a cost.
	 *
	 * @since 2.5.0
	 * @return string
	 */
	private static function charge_notice(): string {
		return __( 'Plan my week was switched off because your AI provider reported a cost Plume did not expect. Check your provider account, then switch it on again.', 'plume-pro' );
	}

	/**
	 * Take the lock, unless a run that refreshed it within LOCK_LIFETIME holds it.
	 *
	 * @since 2.5.0
	 * @param string $token This run's token.
	 * @return bool Whether this run now holds the lock.
	 */
	private static function take_lock( string $token ): bool {
		$value = $token . ':' . time();
		if ( add_option( self::LOCK, $value, '', false ) ) {
			return true;
		}

		if ( self::is_planning() ) {
			return false;
		}

		// An old lock from a run that never finished. Clear it and try once more, so two late runs still cannot both win.
		// A small gap remains between the delete and the add, which the run budget and the service's limits bound.
		delete_option( self::LOCK );

		return (bool) add_option( self::LOCK, $value, '', false );
	}

	/**
	 * Keep the lock for the run that holds it, at the start of each of its steps.
	 *
	 * Writes only when the held lock is this run's own. A lock that has gone (it aged out and nobody took it) is
	 * taken again. A lock another run now holds means this run is late and must stop without writing anything.
	 *
	 * @since NEXT_VERSION
	 * @param string $token This run's token.
	 * @return bool Whether this run still holds the lock.
	 */
	private static function keep_lock( string $token ): bool {
		if ( '' === $token ) {
			return false;
		}

		$held  = (string) get_option( self::LOCK, '' );
		$value = $token . ':' . time();
		if ( str_starts_with( $held, $token . ':' ) ) {
			update_option( self::LOCK, $value, false );

			return true;
		}

		return '' === $held && (bool) add_option( self::LOCK, $value, '', false );
	}

	/**
	 * Whether a run that refreshed the lock within LOCK_LIFETIME is planning now.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_planning(): bool {
		$held = (string) get_option( self::LOCK, '' );
		if ( '' === $held ) {
			return false;
		}
		$when = (int) substr( $held, (int) strrpos( $held, ':' ) + 1 );

		return $when > time() - self::LOCK_LIFETIME;
	}

	/**
	 * The sentence for a run that found another run holding the lock.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	private static function taken_over_notice(): string {
		return __( 'Another planning run took over, so this one stopped.', 'plume-pro' );
	}

	/**
	 * Release the lock and end the run.
	 *
	 * A run a person started or the schedule started, other than a Plan now run, also leaves a short note for
	 * the Plan my week screens, because it may have finished long after it began.
	 *
	 * @since 2.5.0
	 * @param string                   $token   The run's lock token.
	 * @param string                   $summary One plain sentence.
	 * @param array<string,mixed>|null $state   The run's state, or null before the run has any.
	 * @return StepResult
	 */
	private function finish( string $token, string $summary, ?array $state = null ): StepResult {
		if ( '' !== $token && str_starts_with( (string) get_option( self::LOCK, '' ), $token . ':' ) ) {
			delete_option( self::LOCK );
		}
		if ( null !== $state && empty( $state['sync'] ) ) {
			PlanMyWeekNotice::record( $summary );
		}

		return StepResult::done( $summary );
	}

	/**
	 * What a run planned, in one sentence.
	 *
	 * @since 2.5.0
	 * @param int $saved   Posts saved.
	 * @param int $planned Posts it set out to write.
	 * @return string
	 */
	private function summary( int $saved, int $planned ): string {
		if ( $saved >= $planned ) {
			return sprintf(
				/* translators: %d: number of posts. */
				_n( 'Proposed %d post for the coming week. It is waiting for your review.', 'Proposed %d posts for the coming week. They are waiting for your review.', $saved, 'plume-pro' ),
				$saved
			);
		}

		return sprintf(
			/* translators: 1: posts saved, 2: posts it set out to write. */
			__( 'Proposed %1$d of %2$d posts for the coming week.', 'plume-pro' ),
			$saved,
			$planned
		);
	}

	/**
	 * Whether the licence is paid and active. Fails closed: no SDK, no licence.
	 *
	 * Plume's Worker stays the authority for money: it reads the tier from its own record at every call.
	 * This check only stops a lapsed site from starting weekly runs that the Worker would then refuse.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	private function is_licensed(): bool {
		if ( null !== $this->licensed ) {
			return (bool) ( $this->licensed )();
		}

		$sdk = Freemius::instance();
		if ( null === $sdk ) {
			return false;
		}

		return (bool) $sdk->is_paying();
	}
}
