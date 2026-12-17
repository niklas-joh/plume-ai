<?php
/**
 * Plan my week: drafts a post for each free day on the calendar, a week ahead.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Skills;

use Plume\Extension\Hooks;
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
 * The route (Plume's included service, an own key, Ollama or a provider connected in WordPress) is
 * chosen by Plume AI inside `RunContext::ideas()` and `draft()`. This class never sees a provider
 * or a key, and it reports no credits itself: Plume AI reports them to the run.
 *
 * @since NEXT_VERSION
 */
final class PlanMyWeek implements StepHandler {

	/**
	 * The skill's slug, as runs are stored.
	 *
	 * @since NEXT_VERSION
	 */
	public const SLUG = 'plan-my-week';

	/**
	 * Local time of day each proposed post is scheduled for.
	 *
	 * @since NEXT_VERSION
	 */
	public const POST_TIME = '09:00';

	/**
	 * Credits one run may spend: four posts at 10 credits and the ideas at about 3, with room to spare.
	 * The Worker's Pro run limit is the same figure.
	 *
	 * @since NEXT_VERSION
	 */
	public const RUN_BUDGET = 60;

	/**
	 * Option: holds `token:time` of the run that is planning, so a second run stops. It is taken with
	 * `add_option()`, which refuses to write when the option exists, so two runs starting together almost
	 * never both get it. It is not a database level guarantee, which is acceptable: a duplicate run is bounded
	 * by the run budget and the service's one call at a time. A lock older than LOCK_LIFETIME is ignored, so a run the engine ended without letting this
	 * class finish (budget reached, capability lost) cannot block the next one for long.
	 *
	 * @since NEXT_VERSION
	 */
	public const LOCK = 'plume_pro_plan_week_lock';

	/**
	 * Seconds a lock holds. Longer than a run takes, and shorter than the half hour before a retry, so a
	 * retry is never blocked by a run that died.
	 *
	 * @since NEXT_VERSION
	 */
	public const LOCK_LIFETIME = 1500;

	/**
	 * Length of the random token used to identify a lock.
	 *
	 * @since NEXT_VERSION
	 */
	public const LOCK_TOKEN_LENGTH = 12;

	/**
	 * Transient: set by the "Plan now" button just before it starts a run, so that run is known to be a
	 * person's own and is not retried or held back by a pause.
	 *
	 * @since NEXT_VERSION
	 */
	public const MANUAL = 'plume_pro_plan_week_manual';

	/**
	 * Transient: set when a scheduled run has asked for its one retry, so the retry is not retried.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param callable|null $licensed Returns whether the licence is paid and active. Defaults to the Freemius check.
	 */
	public function __construct( ?callable $licensed = null ) {
		$this->licensed = $licensed;
	}

	/**
	 * Register the skill with the background run engine.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	private function gather( RunContext $context ): StepResult {
		// Both flags are site wide, set just before a run is queued, and read once by the next run to get here.
		// A button press while a retry is waiting can take the retry's flag. That costs at most one extra
		// retry, bounded by the service's one call at a time and its monthly run limit.
		$manual  = false !== get_transient( self::MANUAL );
		$retried = false !== get_transient( self::RETRY );
		delete_transient( self::MANUAL );
		delete_transient( self::RETRY );

		if ( ! PlanMyWeekSettings::enabled() ) {
			return StepResult::done( __( 'Plan my week is switched off, so nothing was planned.', 'plume-pro' ) );
		}
		if ( $manual ) {
			// A person pressing the button has seen the pause, so it ends here.
			PlanMyWeekSettings::set_paused( '' );
		} elseif ( '' !== PlanMyWeekSettings::paused() ) {
			return StepResult::done( PlanMyWeekSettings::paused() );
		}
		if ( ! $this->is_licensed() ) {
			return StepResult::done( __( 'Your Plume Pro licence is not active, so no posts were planned.', 'plume-pro' ) );
		}
		$token = wp_generate_password( self::LOCK_TOKEN_LENGTH, false );
		if ( ! self::take_lock( $token ) ) {
			return StepResult::done( __( 'Another planning run is already going, so this one stopped.', 'plume-pro' ) );
		}

		$days = $context->free_days( PlanMyWeekSettings::per_week() );
		if ( [] === $days ) {
			return $this->finish( $token, __( 'Your calendar is full for the next week, so no posts were planned.', 'plume-pro' ) );
		}

		return StepResult::next(
			[
				'stage'   => 'ideas',
				'token'   => $token,
				'days'    => $days,
				'manual'  => $manual,
				'retried' => $retried,
			]
		);
	}

	/**
	 * Step two: one idea for each free day.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext          $context The run.
	 * @param array<string,mixed> $state   What step one kept.
	 * @return StepResult
	 */
	private function ideas( RunContext $context, array $state ): StepResult {
		$token  = (string) ( $state['token'] ?? '' );
		$wanted = array_map( 'strval', (array) ( $state['days'] ?? [] ) );
		$result = $context->ideas( $wanted );

		if ( isset( $result['error'] ) ) {
			return $this->stopped( $state, 0, 0, (string) $result['error'], (string) ( $result['message'] ?? '' ) );
		}

		// The days are the calendar's. An idea for a day that was not asked for, or a second idea for a day, is dropped, so a
		// run never writes more posts than it asked for and never dates one on a day that was not free.
		$ideas = [];
		foreach ( (array) ( $result['ideas'] ?? [] ) as $idea ) {
			$day = (string) ( $idea['day'] ?? '' );
			if ( ! in_array( $day, $wanted, true ) || isset( $ideas[ $day ] ) ) {
				continue;
			}
			$ideas[ $day ] = [
				'day'    => $day,
				'title'  => (string) ( $idea['title'] ?? '' ),
				'reason' => (string) ( $idea['reason'] ?? '' ),
			];
		}
		$ideas = array_values( $ideas );
		if ( [] === $ideas ) {
			return $this->finish( $token, __( 'No post ideas could be read, so no posts were planned.', 'plume-pro' ) );
		}

		return StepResult::next(
			[
				'stage'   => 'write',
				'token'   => $token,
				'ideas'   => $ideas,
				'next'    => 0,
				'saved'   => 0,
				'manual'  => (bool) ( $state['manual'] ?? false ),
				'retried' => (bool) ( $state['retried'] ?? false ),
			]
		);
	}

	/**
	 * Step three, repeated: write the next post and save it as a proposal dated on its day.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext          $context The run.
	 * @param array<string,mixed> $state   What the last step kept.
	 * @return StepResult
	 */
	private function write( RunContext $context, array $state ): StepResult {
		$token = (string) ( $state['token'] ?? '' );
		$ideas = (array) ( $state['ideas'] ?? [] );
		$index = (int) ( $state['next'] ?? 0 );
		$saved = (int) ( $state['saved'] ?? 0 );

		if ( ! isset( $ideas[ $index ] ) ) {
			return $this->finish( $token, $this->summary( $saved, count( $ideas ) ) );
		}

		$idea  = (array) $ideas[ $index ];
		$title = (string) ( $idea['title'] ?? '' );
		$day   = (string) ( $idea['day'] ?? '' );

		$draft = $context->draft( $title, (string) ( $idea['reason'] ?? '' ) );
		if ( isset( $draft['error'] ) ) {
			return $this->stopped( $state, $saved, count( $ideas ), (string) $draft['error'], (string) ( $draft['message'] ?? '' ) );
		}

		$proposed = $context->call(
			'plan_post',
			[
				'analysis' => '' !== (string) ( $idea['reason'] ?? '' ) ? (string) $idea['reason'] : $title,
				'title'    => $title,
				'outline'  => (string) ( $idea['reason'] ?? '' ),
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
			return $this->finish( $token, $charged ? $text . ' ' . self::charge_notice() : $text );
		}

		++$saved;

		if ( $charged ) {
			// A route that should cost Plume nothing reported a charge. The post is saved. Never a second week of it.
			PlanMyWeekSettings::set_enabled( false, 0 );
			return $this->finish( $token, $this->summary( $saved, count( $ideas ) ) . ' ' . self::charge_notice() );
		}

		$state['next']  = $index + 1;
		$state['saved'] = $saved;

		return StepResult::next( $state );
	}

	/**
	 * End the run because a request failed, keeping any posts already saved, and ask for one retry when the
	 * service was busy and the run was a scheduled one.
	 *
	 * @since NEXT_VERSION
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

		if ( 'background_busy' === $code && empty( $state['manual'] ) && empty( $state['retried'] ) && 0 === $saved ) {
			$queued = PlanMyWeekSchedule::queue_retry();
			if ( $queued ) {
				return $this->finish( $token, __( 'Plume was busy with another background task, so it will try again in 30 minutes.', 'plume-pro' ) );
			}
		}

		$lead = $saved > 0 ? $this->summary( $saved, $planned ) . ' ' . __( 'It then stopped.', 'plume-pro' ) : __( 'No posts were planned.', 'plume-pro' );

		return $this->finish( $token, $lead . ' ' . $text );
	}

	/**
	 * The sentence for a run that switched planning off because a route that should be free reported a cost.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	private static function charge_notice(): string {
		return __( 'Plan my week was switched off because your AI provider reported a cost Plume did not expect. Check your provider account, then switch it on again.', 'plume-pro' );
	}

	/**
	 * Take the lock, unless a run younger than LOCK_LIFETIME holds it.
	 *
	 * @since NEXT_VERSION
	 * @param string $token This run's token.
	 * @return bool Whether this run now holds the lock.
	 */
	private static function take_lock( string $token ): bool {
		$value = $token . ':' . time();
		if ( add_option( self::LOCK, $value, '', false ) ) {
			return true;
		}

		$held = (string) get_option( self::LOCK, '' );
		$when = (int) substr( $held, (int) strrpos( $held, ':' ) + 1 );
		if ( $when > time() - self::LOCK_LIFETIME ) {
			return false;
		}

		// An old lock from a run that never finished. Clear it and try once more, so two late runs still cannot both win.
		delete_option( self::LOCK );

		return (bool) add_option( self::LOCK, $value, '', false );
	}

	/**
	 * Release the lock and end the run.
	 *
	 * @since NEXT_VERSION
	 * @param string $token   The run's lock token.
	 * @param string $summary One plain sentence.
	 * @return StepResult
	 */
	private function finish( string $token, string $summary ): StepResult {
		if ( '' !== $token && str_starts_with( (string) get_option( self::LOCK, '' ), $token . ':' ) ) {
			delete_option( self::LOCK );
		}

		return StepResult::done( $summary );
	}

	/**
	 * What a run planned, in one sentence.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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
