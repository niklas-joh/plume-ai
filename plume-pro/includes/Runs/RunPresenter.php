<?php
/**
 * Turns a stored run into what the Activity tabs show.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the JSON the Activity screen reads for one run.
 *
 * Every text is plain, never HTML: summaries came from a run that may have read text written by other
 * people, so they are stripped and cut here and the screen shows them as text. Nothing in this class
 * reads the database. The rows are passed in, and the time of the next step comes from an injectable
 * lookup so tests need no Action Scheduler.
 *
 * @since 2.5.0
 */
final class RunPresenter {

	/**
	 * Most characters for a skill label or owner display name shown in the list.
	 *
	 * @since 2.5.0
	 */
	public const MAX_LABEL_CHARS = 60;

	/**
	 * Most characters for a run summary shown in the list.
	 *
	 * @since 2.5.0
	 */
	public const MAX_RUN_SUMMARY_CHARS = 240;

	/**
	 * Looks up when a run's next step is due. Receives the run id; returns a Unix time, true or false.
	 *
	 * @var callable
	 */
	private $next_time;

	/**
	 * Build the presenter.
	 *
	 * @since 2.5.0
	 * @param callable|null $next_time Receives a run id and returns what as_next_scheduled_action() returns for its
	 *                                 step: a Unix time, true for a step that is due or in progress, or false. Default: Action Scheduler.
	 */
	public function __construct( ?callable $next_time = null ) {
		$this->next_time = $next_time ?? [ self::class, 'scheduled_time' ];
	}

	/**
	 * Whether Action Scheduler can say when a step will run.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public static function queue_available(): bool {
		return \function_exists( 'as_next_scheduled_action' )
			&& \class_exists( 'ActionScheduler' )
			&& \ActionScheduler::is_initialized();
	}

	/**
	 * Action Scheduler's answer for a run's next step.
	 *
	 * It is asked only when the store is ready: with a function name given, an unready store would raise a notice.
	 *
	 * @since 2.5.0
	 * @param int $run_id Run id.
	 * @return int|bool A Unix time for a step waiting for a later time, true for one that is due or in progress, false for none.
	 */
	public static function scheduled_time( int $run_id ): int|bool {
		if ( ! self::queue_available() ) {
			return false;
		}
		return \as_next_scheduled_action( RunEngine::STEP_HOOK, [ $run_id ], RunEngine::GROUP );
	}

	/**
	 * One run as the screen reads it.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $row      A row of RunStore::runs_for_activity().
	 * @param string              $view     upcoming, running or history.
	 * @param int                 $viewer   The person looking at it.
	 * @param bool                $can_stop Whether the viewer may stop it now.
	 * @return array<string,mixed>
	 */
	public function present( array $row, string $view, int $viewer, bool $can_stop ): array {
		$upcoming = 'upcoming' === $view;
		$history  = 'history' === $view;
		$next     = $upcoming ? $this->next_run( (int) $row['id'] ) : [
			'at'  => '',
			'due' => false,
		];

		return [
			'id'          => (int) $row['id'],
			'skill'       => (string) $row['skill'],
			'label'       => \wp_html_excerpt( self::skill_label( (string) $row['skill'] ), self::MAX_LABEL_CHARS, '…' ),
			'ownerName'   => $this->owner_name( (int) $row['user_id'], $viewer ),
			'status'      => (string) $row['status'],
			'triggerType' => (string) $row['trigger_type'],
			'createdAt'   => RunStore::iso( (string) $row['created_at'] ),
			'startedAt'   => $this->started_at( $row ),
			'finishedAt'  => RunStore::iso( (string) $row['finished_at'] ),
			'nextRunAt'   => $next['at'],
			'due'         => $next['due'],
			'waiting'     => $this->is_waiting( $row, $view ),
			'steps'       => (int) $row['steps'],
			'spent'       => (int) $row['spent'],
			'budget'      => (int) $row['budget'],
			'summary'     => $this->text( (string) $row['summary'], self::MAX_RUN_SUMMARY_CHARS ),
			'outcome'     => $history ? self::outcome( (string) $row['status'] ) : '',
			'errors'      => $history ? $this->errors( $row ) : [],
			'canStop'     => $can_stop && ! $history,
		];
	}

	/**
	 * A skill's slug as a name a person can read.
	 *
	 * @since 2.5.0
	 * @param string $slug Skill slug.
	 * @return string
	 */
	private static function skill_label( string $slug ): string {
		return 'site-check' === $slug ? \__( 'Site check', 'plume-pro' ) : ucfirst( str_replace( [ '-', '_' ], ' ', $slug ) );
	}

	/**
	 * When a run's next step is due. Only Upcoming asks.
	 *
	 * A time gives that time, and `due` once it has passed. `true` (a step that is waiting to be picked up or
	 * running) is due now with no time. `false`, a missing function or a store that is not ready give no time:
	 * the screen says the time is not available.
	 *
	 * @since 2.5.0
	 * @param int $run_id Run id.
	 * @return array{at: string, due: bool}
	 */
	public function next_run( int $run_id ): array {
		$found = ( $this->next_time )( $run_id );
		if ( \is_int( $found ) ) {
			return [
				'at'  => gmdate( 'Y-m-d\TH:i:s\Z', $found ),
				'due' => $found <= time(),
			];
		}
		return [
			'at'  => '',
			'due' => true === $found,
		];
	}

	/**
	 * Whether a run is waiting for batch results: queued after a step, with its next step due at a later time.
	 *
	 * A normal next step is queued to run at once, so only a wait has a future time. Only the Running tab asks
	 * (one Action Scheduler lookup per row, on a paged and short list). Upcoming runs have not started and
	 * History runs have ended.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $row  A row of RunStore::runs_for_activity().
	 * @param string              $view upcoming, running or history.
	 * @return bool
	 */
	private function is_waiting( array $row, string $view ): bool {
		if ( 'running' !== $view || RunStore::QUEUED !== $row['status'] || (int) $row['steps'] < 1 || RunEngine::is_long( (string) $row['skill'] ) ) {
			return false;
		}
		$next = $this->next_run( (int) $row['id'] );

		return '' !== $next['at'] && ! $next['due'];
	}

	/**
	 * One sentence on a run that did not finish. A finished one is described by its summary.
	 *
	 * @since 2.5.0
	 * @param string $status A status of RunStore::RUN_ENDED.
	 * @return string
	 */
	public static function outcome( string $status ): string {
		return match ( $status ) {
			'failed'    => \__( 'Stopped by an error.', 'plume-pro' ),
			'stopped'   => \__( 'Stopped early.', 'plume-pro' ),
			'cancelled' => \__( 'Stopped before it finished.', 'plume-pro' ),
			'paused'    => \__( 'Paused and not resumed.', 'plume-pro' ),
			default     => '',
		};
	}

	/**
	 * What the run itself went wrong with.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $row The run.
	 * @return array<int,array{code: string, message: string, next: string}>
	 */
	private function errors( array $row ): array {
		$code = (string) $row['error_code'];
		if ( '' === $code || RunStore::DONE === $row['status'] ) {
			return [];
		}
		$text = RunErrors::describe( $code );
		return [
			[
				'code'    => (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $code ) ), // A skill chooses its codes, so only safe characters leave the server.
				'message' => $text['message'],
				'next'    => $text['next'],
			],
		];
	}

	/**
	 * The name of the person a run acts as, when it is not the viewer.
	 *
	 * @since 2.5.0
	 * @param int $owner  The run's user.
	 * @param int $viewer The person looking.
	 * @return string
	 */
	private function owner_name( int $owner, int $viewer ): string {
		if ( $owner === $viewer ) {
			return '';
		}
		$user = \get_userdata( $owner );
		return false === $user ? '' : $this->text( (string) $user->display_name, self::MAX_LABEL_CHARS );
	}

	/**
	 * When a run started. A run claimed before the column was written falls back to when it was created.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $row The run.
	 * @return string ISO 8601, or '' for a run that has not taken a step.
	 */
	private function started_at( array $row ): string {
		if ( '' !== (string) $row['started_at'] ) {
			return RunStore::iso( (string) $row['started_at'] );
		}
		return RunStore::QUEUED === $row['status'] && 0 === (int) $row['steps'] ? '' : RunStore::iso( (string) $row['created_at'] );
	}

	/**
	 * Plain text, cut to a length. Tags go, so nothing stored can reach the page as markup.
	 *
	 * @since 2.5.0
	 * @param string $text  Text.
	 * @param int    $limit Most characters.
	 * @return string
	 */
	private function text( string $text, int $limit ): string {
		return \wp_html_excerpt( $text, $limit, '…' );
	}
}
