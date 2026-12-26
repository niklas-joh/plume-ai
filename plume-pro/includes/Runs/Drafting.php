<?php
/**
 * The text a background skill may ask for.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

use Plume\Extension\BackgroundText;
use Plume\Pro\Content\PostIdeas;
use Plume\Pro\Content\SiteCalendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free days, post ideas and drafts for a background run, now or as batch jobs.
 *
 * Plume AI writes the text (BackgroundText) on the route the site uses and at its price. This class says what
 * to write, reads the replies and words the failures. It reports the credits of every answer, and RunContext
 * counts them against the run.
 *
 * @since 2.6.0
 */
class Drafting {

	/**
	 * Days from today to the first day a plan may fill, so a person has time to review.
	 *
	 * @since 2.6.0
	 */
	private const DAYS_AHEAD = 2;

	/**
	 * Days looked at for free ones.
	 *
	 * @since 2.6.0
	 */
	private const WINDOW_DAYS = 7;

	/**
	 * Most days one ideas request fills.
	 *
	 * @since 2.6.0
	 */
	private const MAX_DAYS = 7;

	/**
	 * What the ideas request is for, so the site's voice is applied to it.
	 *
	 * @since 2.6.0
	 */
	private const IDEAS_PURPOSE = 'Post ideas for a publishing calendar';

	/**
	 * Build the helpers.
	 *
	 * @since 2.6.0
	 * @param RunStore $store Reads the proposals waiting for a decision.
	 */
	public function __construct( private RunStore $store = new RunStore() ) {}

	/**
	 * Free civil days in the next week.
	 *
	 * A day is taken when a post is on the calendar for it or a dated proposal is waiting for a decision.
	 *
	 * @since 2.6.0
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
	 * One request for post ideas, one per day given.
	 *
	 * @since 2.6.0
	 * @param int      $user_id   The person the run acts as.
	 * @param int      $run_id    The run.
	 * @param string[] $days      Civil dates (`Y-m-d`) to fill.
	 * @param int      $remaining Credits left in the run.
	 * @return array{ideas?: array<int,array{day: string, title: string, reason: string}>, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function ideas( int $user_id, int $run_id, array $days, int $remaining ): array {
		$days = $this->clean_days( $days );
		if ( [] === $days ) {
			return $this->failed( 'idea_unreadable', 0, false );
		}

		$written = BackgroundText::write( $this->ideas_task( $days ), $user_id, $run_id, $remaining );
		if ( ! $written['managed'] && $written['credits'] > 0 ) {
			// Charged on a route that was meant to cost Plume nothing, reply or not. Stop before a dearer call.
			return $this->failed( 'unexpected_charge', 0, false );
		}
		if ( isset( $written['error'] ) ) {
			return $this->refused( $written, 'idea_unreadable' );
		}

		return $this->read_ideas( $written, $days );
	}

	/**
	 * Write one post.
	 *
	 * @since 2.6.0
	 * @param int    $user_id   The person the run acts as.
	 * @param int    $run_id    The run.
	 * @param string $title     Post title.
	 * @param string $angle     What the post should cover, or ''.
	 * @param int    $remaining Credits left in the run.
	 * @return array{content?: string, unexpected_charge?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function draft( int $user_id, int $run_id, string $title, string $angle, int $remaining ): array {
		$written = BackgroundText::write( $this->draft_task( $title, $angle ), $user_id, $run_id, $remaining );
		if ( isset( $written['error'] ) ) {
			if ( ! $written['managed'] && $written['credits'] > 0 ) {
				// Nothing to save, and charged on a route that was meant to cost Plume nothing.
				return $this->failed( 'unexpected_charge', 0, false );
			}
			return $this->refused( $written, 'post_empty' );
		}

		return [
			'content'           => $written['text'],
			'unexpected_charge' => ! empty( $written['unexpected_charge'] ),
			'credits'           => $written['credits'],
			'managed'           => $written['managed'],
		];
	}

	/**
	 * Send the request for post ideas as a batch job.
	 *
	 * @since 2.6.0
	 * @param int      $user_id   The person the run acts as.
	 * @param int      $run_id    The run.
	 * @param string[] $days      Civil dates (`Y-m-d`) to fill.
	 * @param int      $remaining Credits left in the run.
	 * @return array{job?: string, retry_after?: int, use_sync?: bool, uncertain?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function submit_ideas( int $user_id, int $run_id, array $days, int $remaining ): array {
		$days = $this->clean_days( $days );
		if ( [] === $days ) {
			return $this->failed( 'idea_unreadable', 0, false );
		}

		return $this->submitted( BackgroundText::submit( $this->ideas_task( $days ), $user_id, $run_id, $remaining ) );
	}

	/**
	 * Collect the post ideas of a job from submit_ideas().
	 *
	 * The reply is checked as ideas() checks it, against the days given and the categories as they are now.
	 *
	 * @since 2.6.0
	 * @param int      $user_id The person the run acts as.
	 * @param int      $run_id  The run.
	 * @param string   $job     The job id.
	 * @param string[] $days    The civil dates (`Y-m-d`) it was asked to fill.
	 * @return array<string,mixed> As ideas(), or `pending` and `retry_after`.
	 */
	public function collect_ideas( int $user_id, int $run_id, string $job, array $days ): array {
		$collected = BackgroundText::collect( $job, $user_id, $run_id );
		if ( ! empty( $collected['pending'] ) ) {
			return $collected;
		}
		if ( isset( $collected['error'] ) ) {
			return $this->refused( $collected, 'idea_unreadable' );
		}

		$result            = $this->read_ideas( $collected, $this->clean_days( $days ) );
		$result['settled'] = true;

		return $result;
	}

	/**
	 * Send one post to be written as a batch job.
	 *
	 * @since 2.6.0
	 * @param int    $user_id   The person the run acts as.
	 * @param int    $run_id    The run.
	 * @param string $title     Post title.
	 * @param string $angle     What the post should cover, or ''.
	 * @param int    $remaining Credits left in the run.
	 * @return array{job?: string, retry_after?: int, use_sync?: bool, uncertain?: bool, error?: string, message?: string, credits: int, managed: bool}
	 */
	public function submit_draft( int $user_id, int $run_id, string $title, string $angle, int $remaining ): array {
		return $this->submitted( BackgroundText::submit( $this->draft_task( $title, $angle ), $user_id, $run_id, $remaining ) );
	}

	/**
	 * Collect the post of a job from submit_draft().
	 *
	 * @since 2.6.0
	 * @param int    $user_id The person the run acts as.
	 * @param int    $run_id  The run.
	 * @param string $job     The job id.
	 * @return array<string,mixed> As draft(), or `pending` and `retry_after`.
	 */
	public function collect_draft( int $user_id, int $run_id, string $job ): array {
		$collected = BackgroundText::collect( $job, $user_id, $run_id );
		if ( ! empty( $collected['pending'] ) ) {
			return $collected;
		}
		if ( isset( $collected['error'] ) ) {
			return $this->refused( $collected, 'post_empty' );
		}

		$collected['content'] = $collected['text'];
		unset( $collected['text'] );

		return $collected;
	}

	/**
	 * The task that asks for ideas.
	 *
	 * @since 2.6.0
	 * @param string[] $days Civil dates, already cleaned.
	 * @return array{kind: string, prompt: string, voice_for: string}
	 */
	private function ideas_task( array $days ): array {
		return [
			'kind'      => 'text',
			'prompt'    => PostIdeas::build_prompt( SiteCalendar::categories(), SiteCalendar::recent_titles(), $days, \get_locale() ),
			'voice_for' => self::IDEAS_PURPOSE,
		];
	}

	/**
	 * The task that asks for one post.
	 *
	 * @since 2.6.0
	 * @param string $title Post title.
	 * @param string $angle What the post should cover, or ''.
	 * @return array{kind: string, title: string, angle: string}
	 */
	private function draft_task( string $title, string $angle ): array {
		return [
			'kind'  => 'draft',
			'title' => $title,
			'angle' => $angle,
		];
	}

	/**
	 * Read a reply into ideas. A reply that holds none is a failure that still costs what it cost.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $answer Plume AI's answer, with `text`.
	 * @param string[]            $days   The days asked for.
	 * @return array<string,mixed>
	 */
	private function read_ideas( array $answer, array $days ): array {
		$ideas = [] === $days ? [] : PostIdeas::parse_reply( (string) $answer['text'], $days, array_column( SiteCalendar::categories(), 'name' ) );
		if ( [] === $ideas ) {
			return $this->failed( 'idea_unreadable', (int) $answer['credits'], (bool) $answer['managed'] );
		}

		return [
			'ideas'   => array_map(
				static fn( array $idea ): array => [
					'day'    => (string) $idea['date'],
					'title'  => (string) $idea['title'],
					'reason' => (string) $idea['reason'],
				],
				$ideas
			),
			'credits' => $answer['credits'],
			'managed' => $answer['managed'],
		];
	}

	/**
	 * The answer of a submit, with a sentence on any failure.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $answer Plume AI's answer.
	 * @return array<string,mixed>
	 */
	private function submitted( array $answer ): array {
		// A submit reads no reply, so no code of an empty one can reach here.
		return isset( $answer['error'] ) ? $this->refused( $answer, 'post_empty' ) : $answer;
	}

	/**
	 * A failure from Plume AI in the codes and sentences a run stores. Its other flags stay.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $answer Plume AI's answer, with `error`.
	 * @param string              $when_empty The code for a reply with nothing in it.
	 * @return array<string,mixed>
	 */
	private function refused( array $answer, string $when_empty ): array {
		$code     = (string) $answer['error'];
		$sentence = $code;
		if ( 'empty_answer' === $code ) {
			$code     = $when_empty;
			$sentence = $when_empty;
		} elseif ( \in_array( $code, [ 'background_no_provider', 'background_service_unavailable' ], true ) ) {
			// Both end the run the same way; the sentence says which it was.
			$code = 'background_unavailable';
		}

		return array_merge( $answer, $this->failed( $code, (int) $answer['credits'], (bool) $answer['managed'], $sentence ) );
	}

	/**
	 * A failure, worded for the person.
	 *
	 * @since 2.6.0
	 * @param string $code     Stored error code.
	 * @param int    $credits  Credits charged before it failed.
	 * @param bool   $managed  Whether those credits came from Plume's allowance.
	 * @param string $sentence The code whose sentence to use, when it differs.
	 * @return array{error: string, message: string, credits: int, managed: bool}
	 */
	private function failed( string $code, int $credits, bool $managed, string $sentence = '' ): array {
		$text = RunErrors::describe( '' !== $sentence ? $sentence : $code );

		return [
			'error'   => $code,
			'message' => trim( $text['message'] . ' ' . $text['next'] ),
			'credits' => $credits,
			'managed' => $managed,
		];
	}

	/**
	 * Valid civil dates only, in the order given, at most MAX_DAYS.
	 *
	 * @since 2.6.0
	 * @param string[] $days Candidate dates.
	 * @return string[]
	 */
	private function clean_days( array $days ): array {
		return array_slice( array_values( array_filter( array_map( 'strval', $days ), static fn ( string $day ): bool => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) ), 0, self::MAX_DAYS );
	}

	/**
	 * Days a waiting proposal already proposes a post for.
	 *
	 * @since 2.6.0
	 * @param int $user_id The person.
	 * @return string[]
	 */
	private function waiting_days( int $user_id ): array {
		$owner = \user_can( $user_id, 'edit_others_posts' ) ? null : $user_id;
		$days  = [];
		foreach ( $this->store->proposals_for_review( $owner, true, 1, 100 )['items'] as $proposal ) {
			$date = ProposalApplier::scheduled_for( $proposal );
			if ( '' !== $date ) {
				$days[] = substr( $date, 0, 10 );
			}
		}

		return $days;
	}
}
