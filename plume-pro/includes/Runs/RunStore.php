<?php
/**
 * Reads and writes the background run tables.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only code that touches `plume_runs`.
 *
 * Times are stored in UTC. A run is not a chat streaming turn (Rest\RunControl).
 *
 * `state` and `summary` can hold draft text and author details. RunRetention prunes them and
 * deletes them with a deleted user, and RunPrivacy exports and erases them; both go through the methods at the end of this class.
 *
 * @since 2.5.0
 */
class RunStore {

	public const QUEUED = 'queued';

	public const RUNNING = 'running';

	public const PAUSED = 'paused';

	public const STOPPED = 'stopped';

	public const DONE = 'done';

	public const FAILED = 'failed';

	public const CANCELLED = 'cancelled';

	/**
	 * Statuses of a run that has stopped for good (nothing resumes a paused one).
	 *
	 * @since 2.5.0
	 */
	public const RUN_ENDED = [ 'done', 'failed', 'cancelled', 'stopped', 'paused' ];

	/**
	 * Option set once the engine has stored a run, so the menu and the housekeeping job know it is in use.
	 * Autoloaded: it is one character and read on every admin page.
	 *
	 * @since 2.5.0
	 */
	public const USED_OPTION = 'plume_inbox_used';

	/**
	 * Add a queued run.
	 *
	 * @since 2.5.0
	 * @param string $skill        Skill slug.
	 * @param int    $user_id      The user the run acts as.
	 * @param int    $budget       Most credits the run may spend.
	 * @param string $trigger_type now, at, schedule or event.
	 * @param string $trigger_ref  The event name or schedule that fired it, or ''.
	 * @return int The new run id, or 0 when it could not be saved.
	 */
	public function create( string $skill, int $user_id, int $budget, string $trigger_type, string $trigger_ref ): int {
		global $wpdb;
		$saved = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Schema::table( 'runs' ),
			[
				'skill'        => $skill,
				'trigger_type' => $trigger_type,
				'trigger_ref'  => $trigger_ref,
				'user_id'      => $user_id,
				'status'       => self::QUEUED,
				'budget'       => $budget,
				'created_at'   => $this->now(),
			],
			[ '%s', '%s', '%s', '%d', '%s', '%d', '%s' ]
		);
		if ( false === $saved ) {
			return 0;
		}
		// Read before mark_used(): saving the option is an insert too and replaces insert_id.
		$id = (int) $wpdb->insert_id;
		$this->mark_used();
		return $id;
	}

	/**
	 * One run.
	 *
	 * @since 2.5.0
	 * @param int $id Run id.
	 * @return array{id:int,skill:string,trigger_type:string,trigger_ref:string,user_id:int,status:string,tainted:bool,budget:int,spent:int,steps:int,state:array<string,mixed>,error_code:string,summary:string}|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'runs' ), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_array( $row ) ) {
			return null;
		}

		$state = json_decode( (string) $row['state'], true );
		return [
			'id'           => (int) $row['id'],
			'skill'        => (string) $row['skill'],
			'trigger_type' => (string) $row['trigger_type'],
			'trigger_ref'  => (string) $row['trigger_ref'],
			'user_id'      => (int) $row['user_id'],
			'status'       => (string) $row['status'],
			'tainted'      => 1 === (int) $row['tainted'],
			'budget'       => (int) $row['budget'],
			'spent'        => (int) $row['spent'],
			'steps'        => (int) $row['steps'],
			'state'        => is_array( $state ) ? $state : [],
			'error_code'   => (string) $row['error_code'],
			'summary'      => (string) $row['summary'],
		];
	}

	/**
	 * Take a queued run for a step. Only one caller can win, so a duplicate action does nothing.
	 *
	 * The first claim also records when the run started. Later steps keep that time, so Activity can say
	 * when a run began rather than when it was created.
	 *
	 * @since 2.5.0
	 * @param int $id Run id.
	 * @return bool Whether this caller now holds the run.
	 */
	public function claim( int $id ): bool {
		global $wpdb;
		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'UPDATE %i SET status = %s, started_at = COALESCE(started_at, %s) WHERE id = %d AND status = %s',
				Schema::table( 'runs' ),
				self::RUNNING,
				$this->now(),
				$id,
				self::QUEUED
			)
		);
		return 1 === $changed;
	}

	/**
	 * Change columns of a run.
	 *
	 * @since 2.5.0
	 * @param int                 $id          Run id.
	 * @param array<string,mixed> $fields      Column values: ints and strings only. `state` may be an array.
	 * @param string|null         $only_if_now Change the row only while it has this status, so a run that was
	 *                                         cancelled meanwhile stays cancelled.
	 * @return int Rows changed: 1, or 0 when the run is missing or not in that status.
	 */
	public function update( int $id, array $fields, ?string $only_if_now = null ): int {
		global $wpdb;
		if ( isset( $fields['state'] ) && is_array( $fields['state'] ) ) {
			$fields['state'] = (string) wp_json_encode( $fields['state'] );
		}
		$formats = array_map( static fn( $value ): string => is_int( $value ) ? '%d' : '%s', $fields );
		$where   = [ 'id' => $id ];
		$where_f = [ '%d' ];
		if ( null !== $only_if_now ) {
			$where['status'] = $only_if_now;
			$where_f[]       = '%s';
		}

		$changed = $wpdb->update( Schema::table( 'runs' ), $fields, $where, array_values( $formats ), $where_f ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false === $changed ? 0 : (int) $changed;
	}

	/**
	 * End a run, unless it has ended already.
	 *
	 * @since 2.5.0
	 * @param int $id Run id.
	 * @return bool Whether the run was live and is now cancelled.
	 */
	public function cancel( int $id ): bool {
		global $wpdb;
		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'UPDATE %i SET status = %s, finished_at = %s WHERE id = %d AND status IN (%s, %s, %s)',
				Schema::table( 'runs' ),
				self::CANCELLED,
				$this->now(),
				$id,
				self::QUEUED,
				self::RUNNING,
				self::PAUSED
			)
		);
		return 1 === $changed;
	}

	/**
	 * The runs that are not over and not paused, oldest first, for the engine to check they still have a job.
	 *
	 * @since 2.6.0
	 * @param int $limit Most rows.
	 * @return array<int,array{id: int, status: string, created_at: string}>
	 */
	public function open_runs( int $limit ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, status, created_at FROM %i WHERE status IN (%s, %s) ORDER BY id ASC LIMIT %d', Schema::table( 'runs' ), self::QUEUED, self::RUNNING, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map(
			static fn( array $row ): array => [
				'id'         => (int) $row['id'],
				'status'     => (string) $row['status'],
				'created_at' => (string) $row['created_at'],
			],
			$rows
		);
	}

	/**
	 * Runs for one Activity tab, newest or soonest first as the tab reads best.
	 *
	 * Every run is in at most one tab, decided from this table alone (Action Scheduler is not consulted):
	 *  - upcoming: queued, no step taken yet, started by a time or a schedule;
	 *  - running: running, or queued between steps or started by `now` or an event;
	 *  - history: any status in RUN_ENDED.
	 * A status outside the known ones is in no tab. Never selects `state`, which can be large.
	 *
	 * @since 2.5.0
	 * @param string   $view     upcoming, running or history. Anything else finds nothing.
	 * @param int|null $owner_id Only runs acting as this user, or null for every run.
	 * @param int      $page     Page, from 1.
	 * @param int      $per_page Rows a page.
	 * @return array{items: array<int,array{id:int,skill:string,trigger_type:string,user_id:int,status:string,budget:int,spent:int,steps:int,error_code:string,summary:string,created_at:string,started_at:string,finished_at:string}>, total: int}
	 */
	public function runs_for_activity( string $view, ?int $owner_id, int $page, int $per_page ): array {
		global $wpdb;
		$runs  = Schema::table( 'runs' );
		$where = match ( $view ) {
			'upcoming' => $wpdb->prepare( 'status = %s AND steps = 0 AND trigger_type IN (%s, %s)', self::QUEUED, 'at', 'schedule' ),
			'running'  => $wpdb->prepare( '(status = %s OR (status = %s AND (steps > 0 OR trigger_type NOT IN (%s, %s))))', self::RUNNING, self::QUEUED, 'at', 'schedule' ),
			'history'  => 'status IN (' . $this->placeholders( self::RUN_ENDED, $wpdb ) . ')',
			default    => '',
		};
		if ( '' === $where ) {
			return [
				'items' => [],
				'total' => 0,
			];
		}
		// Rows with no finish time sort last: NULL is the smallest value in both MySQL and SQLite.
		$order = match ( $view ) {
			'upcoming' => 'created_at ASC, id ASC',
			'running'  => 'id DESC',
			default    => 'finished_at DESC, id DESC',
		};
		if ( null !== $owner_id ) {
			$where .= $wpdb->prepare( ' AND user_id = %d', $owner_id );
		}

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $runs ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where is built from prepare() calls above.
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT id, skill, trigger_type, user_id, status, budget, spent, steps, error_code, summary, created_at, started_at, finished_at FROM %i WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", $runs, max( 1, $per_page ), max( 0, ( $page - 1 ) * $per_page ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where and $order are built above from constants and prepare() calls.
			ARRAY_A
		);

		return [
			'items' => array_map(
				static fn( array $row ): array => [
					'id'           => (int) $row['id'],
					'skill'        => (string) $row['skill'],
					'trigger_type' => (string) $row['trigger_type'],
					'user_id'      => (int) $row['user_id'],
					'status'       => (string) $row['status'],
					'budget'       => (int) $row['budget'],
					'spent'        => (int) $row['spent'],
					'steps'        => (int) $row['steps'],
					'error_code'   => (string) $row['error_code'],
					'summary'      => (string) ( $row['summary'] ?? '' ),
					'created_at'   => (string) $row['created_at'],
					'started_at'   => (string) ( $row['started_at'] ?? '' ),
					'finished_at'  => (string) ( $row['finished_at'] ?? '' ),
				],
				$rows
			),
			'total' => $total,
		];
	}

	/**
	 * Housekeeping: delete one batch of runs that ended before a time.
	 *
	 * @since 2.5.0
	 * @param string $before UTC time.
	 * @param int    $limit  Most runs in this batch.
	 * @return int Runs deleted, so the caller can run another batch while it equals a full batch.
	 */
	public function prune( string $before, int $limit ): int {
		global $wpdb;
		return $this->delete_runs(
			$this->ids(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE status IN (' . $this->placeholders( self::RUN_ENDED, $wpdb ) . ') AND finished_at < %s ORDER BY id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					Schema::table( 'runs' ),
					$before,
					$limit
				)
			)
		);
	}

	/**
	 * Ids of the runs a user has that are not over yet, so they can be cancelled before the user goes.
	 *
	 * @since 2.5.0
	 * @param int $user_id User id.
	 * @return int[]
	 */
	public function live_run_ids_for_user( int $user_id ): array {
		global $wpdb;
		return $this->ids( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND status IN (%s, %s, %s)', Schema::table( 'runs' ), $user_id, self::QUEUED, self::RUNNING, self::PAUSED ) );
	}

	/**
	 * Whether a live run is still waiting on a background job at the managed service.
	 *
	 * A run holds its job id as `job` in its state, which is stored as JSON.
	 *
	 * @since 2.7.0
	 * @return bool
	 */
	public function has_open_job(): bool {
		if ( ! $this->in_use() ) {
			return false;
		}
		global $wpdb;
		return [] !== $this->ids( $wpdb->prepare( 'SELECT id FROM %i WHERE status IN (%s, %s, %s) AND state LIKE %s LIMIT 1', Schema::table( 'runs' ), self::QUEUED, self::RUNNING, self::PAUSED, '%' . $wpdb->esc_like( '"job":"' ) . '%' ) );
	}

	/**
	 * Whether a run of this skill is queued or working now.
	 *
	 * @since NEXT_VERSION
	 * @param string $skill Skill slug.
	 * @return bool
	 */
	public function has_live_run( string $skill ): bool {
		if ( ! $this->in_use() ) {
			return false;
		}
		global $wpdb;
		return [] !== $this->ids( $wpdb->prepare( 'SELECT id FROM %i WHERE skill = %s AND status IN (%s, %s) LIMIT 1', Schema::table( 'runs' ), $skill, self::QUEUED, self::RUNNING ) );
	}

	/**
	 * Delete every run a user had.
	 *
	 * @since 2.5.0
	 * @param int $user_id User id.
	 * @return int Runs deleted.
	 */
	public function delete_for_user( int $user_id ): int {
		global $wpdb;
		$ids = $this->ids( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d', Schema::table( 'runs' ), $user_id ) );
		$this->delete_runs( $ids );
		return count( $ids );
	}

	/**
	 * Ids of the runs that touch a person: runs acting as them, and any run whose stored text names their email address.
	 *
	 * A full scan of text columns, which is acceptable for a request made once in a while. JSON escapes
	 * characters outside ASCII, so only an ASCII address is found by text. The match is a plain substring, so an address
	 * inside a longer one (`bob@x.com` in `rbob@x.com`) also matches. Over-deleting is the safe side for an erase
	 * request, and a post-filter would break the paging, so it is left as it is.
	 *
	 * @since 2.5.0
	 * @param int    $user_id User id, or 0 when no account has that email.
	 * @param string $email   Email address.
	 * @param int    $limit   Most ids.
	 * @param int    $offset  Skip this many.
	 * @return int[]
	 */
	public function run_ids_for_person( int $user_id, string $email, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$like    = '%' . $wpdb->esc_like( $email ) . '%';
		$user_id = $user_id > 0 ? $user_id : -1; // No account: match no run by user.
		return $this->ids(
			$wpdb->prepare(
				'SELECT r.id FROM %i r WHERE r.user_id = %d OR r.state LIKE %s OR r.summary LIKE %s ORDER BY r.id ASC LIMIT %d OFFSET %d',
				Schema::table( 'runs' ),
				$user_id,
				$like,
				$like,
				$limit,
				$offset
			)
		);
	}

	/**
	 * What the data export lists for some runs: no run state.
	 *
	 * @since 2.5.0
	 * @param int[] $run_ids Run ids.
	 * @return array<int,array{id:int,user_id:int,skill:string,status:string,spent:int,created_at:string,summary:string}>
	 */
	public function export_rows( array $run_ids ): array {
		global $wpdb;
		$run_ids = array_values( array_map( 'intval', $run_ids ) );
		if ( array() === $run_ids ) {
			return [];
		}
		$list = implode( ',', $run_ids );
		$runs = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, skill, status, spent, created_at, summary FROM %i WHERE id IN ({$list}) ORDER BY id ASC", Schema::table( 'runs' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.

		return array_map(
			static fn( array $row ): array => [
				'id'         => (int) $row['id'],
				'user_id'    => (int) $row['user_id'],
				'skill'      => (string) $row['skill'],
				'status'     => (string) $row['status'],
				'spent'      => (int) $row['spent'],
				'created_at' => (string) $row['created_at'],
				'summary'    => (string) $row['summary'],
			],
			$runs
		);
	}

	/**
	 * Delete runs, whatever state they are in.
	 *
	 * @since 2.5.0
	 * @param int[] $run_ids Run ids.
	 * @return int Runs deleted.
	 */
	public function erase_runs( array $run_ids ): int {
		return $this->delete_runs( array_values( array_map( 'intval', $run_ids ) ) );
	}

	/**
	 * Whether the engine has ever stored a run, so the menu and the housekeeping job know it is in use.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public function in_use(): bool {
		return '1' === (string) \get_option( self::USED_OPTION, '0' );
	}

	/**
	 * The current time as the tables store it, in UTC.
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * A time as the tables store it, as an ISO 8601 string the browser can read.
	 *
	 * @since 2.7.0
	 * @param string $utc UTC time from a table, or ''.
	 * @return string '' when there is no time or it cannot be read.
	 */
	public static function iso( string $utc ): string {
		if ( '' === $utc ) {
			return '';
		}
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * Remember that the engine has been used. Autoloaded, one character.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	private function mark_used(): void {
		// add_option() does nothing when the option exists, so this costs one cached read after the first run.
		\add_option( self::USED_OPTION, '1', '', true );
	}

	/**
	 * Read a column of ids.
	 *
	 * @since 2.5.0
	 * @param string $sql A prepared SELECT of one id column.
	 * @return int[]
	 */
	private function ids( string $sql ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller.
	}

	/**
	 * Delete runs by id.
	 *
	 * @since 2.5.0
	 * @param int[] $run_ids Run ids.
	 * @return int Rows deleted.
	 */
	private function delete_runs( array $run_ids ): int {
		global $wpdb;
		if ( array() === $run_ids ) {
			return 0;
		}
		$list = implode( ',', array_map( 'intval', $run_ids ) );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ({$list})", Schema::table( 'runs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
	}

	/**
	 * `%s, %s, ...` for a list of strings, already prepared.
	 *
	 * @since 2.5.0
	 * @param string[] $values Values.
	 * @param \wpdb    $wpdb   Database.
	 * @return string
	 */
	private function placeholders( array $values, $wpdb ): string {
		return implode( ', ', array_map( static fn( string $value ): string => $wpdb->prepare( '%s', $value ), $values ) );
	}
}
