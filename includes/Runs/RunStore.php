<?php
/**
 * Reads and writes the background run tables.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

use Plume\DB\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only code that touches `plume_runs` and `plume_proposals`.
 *
 * Times are stored in UTC. A run is not a chat streaming turn (Rest\RunControl).
 *
 * `state`, `summary` and proposal `args` can hold draft text and author details. RunRetention
 * expires and prunes them, deletes them with a deleted user, and RunPrivacy exports and erases
 * them; both go through the methods at the end of this class.
 *
 * @since NEXT_VERSION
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
	 * Waiting for a person to decide.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROPOSAL_WAITING = 'waiting';

	/**
	 * Claimed by someone, being applied right now.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROPOSAL_APPROVED = 'approved';

	/**
	 * Approved and made.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROPOSAL_APPLIED = 'applied';

	/**
	 * Turned down by a person.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROPOSAL_REJECTED = 'rejected';

	/**
	 * Nobody decided in time.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROPOSAL_EXPIRED = 'expired';

	/**
	 * Approved, but could not be made.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROPOSAL_FAILED = 'failed';

	/**
	 * Statuses of a proposal nobody needs to decide any more.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROPOSAL_DECIDED = [ 'applied', 'rejected', 'expired', 'failed' ];

	/**
	 * Statuses of a run that has stopped for good (nothing resumes a paused one).
	 *
	 * @since NEXT_VERSION
	 */
	public const RUN_ENDED = [ 'done', 'failed', 'cancelled', 'stopped', 'paused' ];

	/**
	 * Option set once the engine has stored a run, so the menu and the housekeeping job know it is in use.
	 * Autoloaded: it is one character and read on every admin page.
	 *
	 * @since NEXT_VERSION
	 */
	public const USED_OPTION = 'plume_inbox_used';

	/**
	 * Most characters of text a proposal may carry, so the person approves what they were shown.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_PROPOSAL_CHARS = 200000;

	/**
	 * Add a queued run.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param int $id Run id.
	 * @return bool Whether this caller now holds the run.
	 */
	public function claim( int $id ): bool {
		return 1 === $this->update( $id, [ 'status' => self::RUNNING ], self::QUEUED );
	}

	/**
	 * Change columns of a run.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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
	 * Record a change a run wants to make. It stays waiting until a person decides.
	 *
	 * @since NEXT_VERSION
	 * @param int                 $run_id  Run id.
	 * @param string              $tool    Tool name, as the gate knows it.
	 * @param array<string,mixed> $args    Arguments the gate has cleaned. May hold personal data and text written
	 *                                     by other people, so whatever shows them must escape them.
	 * @param string              $summary Plain sentence saying what would change.
	 * @param array<string,mixed> $context What the server knew when the run proposed it (`post_id`, `base_hash`, `unverified_base`). Never taken from the model.
	 * @return int The proposal id, or 0 when it could not be saved, including when its text is longer than MAX_PROPOSAL_CHARS.
	 */
	public function add_proposal( int $run_id, string $tool, array $args, string $summary, array $context = [] ): int {
		global $wpdb;
		$json    = \wp_json_encode( $args );
		$context = \wp_json_encode( $context );
		if ( false === $json || false === $context || strlen( $json ) > self::MAX_PROPOSAL_CHARS ) {
			return 0;
		}
		$saved = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Schema::table( 'proposals' ),
			[
				'run_id'     => $run_id,
				'tool'       => $tool,
				'args'       => $json,
				'summary'    => $summary,
				'context'    => $context,
				'status'     => self::PROPOSAL_WAITING,
				'created_at' => $this->now(),
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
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
	 * The proposals of a run, oldest first.
	 *
	 * @since NEXT_VERSION
	 * @param int $run_id Run id.
	 * @return array<int,array<string,mixed>> Rows as proposal() returns them.
	 */
	public function proposals( int $run_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d ORDER BY id ASC', Schema::table( 'proposals' ), $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( [ $this, 'proposal_from_row' ], (array) $rows );
	}

	/**
	 * One proposal with the facts of its run.
	 *
	 * @since NEXT_VERSION
	 * @param int $id Proposal id.
	 * @return array<string,mixed>|null See proposal_from_row(); null when it does not exist.
	 */
	public function proposal( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT p.*, r.user_id AS run_user_id, r.skill AS run_skill, r.status AS run_status, r.tainted AS run_tainted, r.spent AS run_spent, r.summary AS run_summary FROM %i p LEFT JOIN %i r ON r.id = p.run_id WHERE p.id = %d', Schema::table( 'proposals' ), Schema::table( 'runs' ), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_array( $row ) ? $this->proposal_from_row( $row ) : null;
	}

	/**
	 * Proposals for the review screen, newest first.
	 *
	 * @since NEXT_VERSION
	 * @param int|null $owner_id Only the proposals of runs acting as this user, or null for every run.
	 * @param bool     $waiting  True for the proposals waiting for a decision, false for the ones already decided.
	 * @param int      $page     Page, from 1.
	 * @param int      $per_page Rows a page.
	 * @return array{items: array<int,array<string,mixed>>, total: int}
	 */
	public function proposals_for_review( ?int $owner_id, bool $waiting, int $page, int $per_page ): array {
		global $wpdb;
		$proposals = Schema::table( 'proposals' );
		$runs      = Schema::table( 'runs' );

		$where = $waiting
			? $wpdb->prepare( 'p.status IN (%s, %s)', self::PROPOSAL_WAITING, self::PROPOSAL_APPROVED )
			: 'p.status IN (' . $this->placeholders( self::PROPOSAL_DECIDED, $wpdb ) . ')';
		if ( null !== $owner_id ) {
			$where .= $wpdb->prepare( ' AND r.user_id = %d', $owner_id );
		}

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i p JOIN %i r ON r.id = p.run_id WHERE {$where}", $proposals, $runs ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where is built from prepare() calls above.
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT p.*, r.user_id AS run_user_id, r.skill AS run_skill, r.status AS run_status, r.tainted AS run_tainted, r.spent AS run_spent, r.summary AS run_summary FROM %i p JOIN %i r ON r.id = p.run_id WHERE {$where} ORDER BY p.id DESC LIMIT %d OFFSET %d", $proposals, $runs, max( 1, $per_page ), max( 0, ( $page - 1 ) * $per_page ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where is built from prepare() calls above.
			ARRAY_A
		);

		return [
			'items' => array_map( [ $this, 'proposal_from_row' ], (array) $rows ),
			'total' => $total,
		];
	}

	/**
	 * Take a waiting proposal to apply it. Only one caller can win, and only while its run has not been
	 * cancelled or failed, so a step that was still running when the run was cancelled cannot get a change applied.
	 *
	 * @since NEXT_VERSION
	 * @param int $id          Proposal id.
	 * @param int $approver_id The user applying it.
	 * @return bool Whether this caller now holds the proposal.
	 */
	public function claim_proposal( int $id, int $approver_id ): bool {
		global $wpdb;
		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'UPDATE %i SET status = %s, decided_by = %d, decided_at = %s WHERE id = %d AND status = %s AND run_id IN (SELECT id FROM %i WHERE status NOT IN (%s, %s))',
				Schema::table( 'proposals' ),
				self::PROPOSAL_APPROVED,
				$approver_id,
				$this->now(),
				$id,
				self::PROPOSAL_WAITING,
				Schema::table( 'runs' ),
				self::CANCELLED,
				self::FAILED
			)
		);
		return 1 === $changed;
	}

	/**
	 * Record the outcome of a claimed proposal.
	 *
	 * @since NEXT_VERSION
	 * @param int                 $id         Proposal id.
	 * @param string              $status     PROPOSAL_APPLIED or PROPOSAL_FAILED.
	 * @param string              $error_code Why it failed, or ''.
	 * @param array<string,mixed> $result     `post_id` and `edit_url` on success, or `message`.
	 * @return bool Whether the proposal was claimed and is now finished.
	 */
	public function finish_proposal( int $id, string $status, string $error_code, array $result ): bool {
		$fields = [
			'status'     => $status,
			'error_code' => $error_code,
			'result'     => (string) \wp_json_encode( $result ),
		];
		return 1 === $this->update_proposal( $id, $fields, self::PROPOSAL_APPROVED );
	}

	/**
	 * Give a claimed proposal back, because applying it was refused before anything was written. Another
	 * approver can then still decide it.
	 *
	 * @since NEXT_VERSION
	 * @param int                 $id         Proposal id.
	 * @param string              $error_code Why it was refused.
	 * @param array<string,mixed> $result     `message`.
	 * @return bool
	 */
	public function release_proposal( int $id, string $error_code, array $result ): bool {
		global $wpdb;
		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'UPDATE %i SET status = %s, decided_by = 0, decided_at = NULL, error_code = %s, result = %s WHERE id = %d AND status = %s',
				Schema::table( 'proposals' ),
				self::PROPOSAL_WAITING,
				$error_code,
				(string) \wp_json_encode( $result ),
				$id,
				self::PROPOSAL_APPROVED
			)
		);
		return 1 === $changed;
	}

	/**
	 * Reject a waiting proposal.
	 *
	 * @since NEXT_VERSION
	 * @param int $id         Proposal id.
	 * @param int $decider_id The user rejecting it.
	 * @return bool Whether it was waiting and is now rejected.
	 */
	public function reject_proposal( int $id, int $decider_id ): bool {
		$fields = [
			'status'     => self::PROPOSAL_REJECTED,
			'decided_by' => $decider_id,
			'decided_at' => $this->now(),
		];
		return 1 === $this->update_proposal( $id, $fields, self::PROPOSAL_WAITING );
	}

	/**
	 * Housekeeping: expire waiting proposals made before a time, and fail claims that never finished.
	 *
	 * A claim older than the cut-off was interrupted (a timeout, a fatal error). It becomes `failed`, never
	 * `waiting`, because the change may already have been made and applying it twice would duplicate a post.
	 *
	 * @since NEXT_VERSION
	 * @param string $expire_before    Waiting proposals created before this UTC time expire.
	 * @param string $interrupt_before Claims taken before this UTC time are failed.
	 * @return int Rows changed.
	 */
	public function settle_proposals( string $expire_before, string $interrupt_before ): int {
		global $wpdb;
		$proposals = Schema::table( 'proposals' );
		$expired   = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'UPDATE %i SET status = %s, decided_at = %s WHERE status = %s AND created_at < %s', $proposals, self::PROPOSAL_EXPIRED, $this->now(), self::PROPOSAL_WAITING, $expire_before )
		);
		$failed    = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'UPDATE %i SET status = %s, error_code = %s WHERE status = %s AND decided_at < %s', $proposals, self::PROPOSAL_FAILED, 'apply_interrupted', self::PROPOSAL_APPROVED, $interrupt_before )
		);
		return (int) $expired + (int) $failed;
	}

	/**
	 * Housekeeping: delete one batch of old rows.
	 *
	 * Decided proposals go once decided before the cut-off. A run goes once it has ended before the cut-off
	 * and has no proposal that is waiting, being applied or decided since then, together with its proposals. Proposals with no
	 * run are swept too.
	 *
	 * @since NEXT_VERSION
	 * @param string $before UTC time.
	 * @param int    $limit  Most rows of each kind in this batch.
	 * @return int Rows deleted, so the caller can run another batch while it equals a full batch.
	 */
	public function prune( string $before, int $limit ): int {
		global $wpdb;
		$proposals = Schema::table( 'proposals' );
		$runs      = Schema::table( 'runs' );
		$deleted   = 0;

		$ids      = $this->ids( $wpdb->prepare( 'SELECT id FROM %i WHERE status IN (' . $this->placeholders( self::PROPOSAL_DECIDED, $wpdb ) . ') AND decided_at < %s ORDER BY id ASC LIMIT %d', $proposals, $before, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$deleted += $this->delete_ids( $proposals, $ids );

		$run_ids  = $this->ids(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE status IN (' . $this->placeholders( self::RUN_ENDED, $wpdb ) . ') AND finished_at < %s AND id NOT IN (SELECT run_id FROM %i WHERE status IN (%s, %s) OR decided_at >= %s) ORDER BY id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$runs,
				$before,
				$proposals,
				self::PROPOSAL_WAITING,
				self::PROPOSAL_APPROVED,
				$before,
				$limit
			)
		);
		$deleted += $this->delete_runs( $run_ids );

		$orphans  = $this->ids( $wpdb->prepare( 'SELECT id FROM %i WHERE run_id NOT IN (SELECT id FROM %i) ORDER BY id ASC LIMIT %d', $proposals, $runs, $limit ) );
		$deleted += $this->delete_ids( $proposals, $orphans );

		return $deleted;
	}

	/**
	 * Ids of the runs a user has that are not over yet, so they can be cancelled before the user goes.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id User id.
	 * @return int[]
	 */
	public function live_run_ids_for_user( int $user_id ): array {
		global $wpdb;
		return $this->ids( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND status IN (%s, %s, %s)', Schema::table( 'runs' ), $user_id, self::QUEUED, self::RUNNING, self::PAUSED ) );
	}

	/**
	 * Delete every run a user had, with their proposals, and forget that the user decided anything.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id User id.
	 * @return int Runs deleted.
	 */
	public function delete_for_user( int $user_id ): int {
		global $wpdb;
		$ids = $this->ids( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d', Schema::table( 'runs' ), $user_id ) );
		$this->delete_runs( $ids );
		$this->update_where( 'proposals', [ 'decided_by' => 0 ], [ 'decided_by' => $user_id ] );
		return count( $ids );
	}

	/**
	 * Ids of the runs that touch a person: runs acting as them, and any run whose stored text names their email address.
	 *
	 * A full scan of text columns, which is acceptable for a request made once in a while. JSON escapes
	 * characters outside ASCII, so only an ASCII address is found by text.
	 *
	 * @since NEXT_VERSION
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
		$ids     = $this->ids(
			$wpdb->prepare(
				'SELECT r.id FROM %i r WHERE r.user_id = %d OR r.state LIKE %s OR r.summary LIKE %s OR r.id IN (SELECT p.run_id FROM %i p WHERE p.args LIKE %s OR p.summary LIKE %s OR p.context LIKE %s OR p.result LIKE %s) ORDER BY r.id ASC LIMIT %d OFFSET %d',
				Schema::table( 'runs' ),
				$user_id,
				$like,
				$like,
				Schema::table( 'proposals' ),
				$like,
				$like,
				$like,
				$like,
				$limit,
				$offset
			)
		);
		if ( array() === $ids ) {
			return [];
		}
		// The LIKE above can over-match (e.g. bob@x.com also matches rbob@x.com); verify exact word boundaries in PHP.
		return $this->filter_email_word_match( $ids, $user_id, $email );
	}

	/**
	 * What the data export lists for some runs: no run state and no proposal text beyond the summary.
	 *
	 * @since NEXT_VERSION
	 * @param int[] $run_ids Run ids.
	 * @return array<int,array{id:int,user_id:int,skill:string,status:string,spent:int,created_at:string,summary:string,proposals:array<int,array{summary:string,status:string,created_at:string}>}>
	 */
	public function export_rows( array $run_ids ): array {
		global $wpdb;
		$run_ids = array_values( array_map( 'intval', $run_ids ) );
		if ( array() === $run_ids ) {
			return [];
		}
		$list  = implode( ',', $run_ids );
		$runs  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, skill, status, spent, created_at, summary FROM %i WHERE id IN ({$list}) ORDER BY id ASC", Schema::table( 'runs' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
		$props = (array) $wpdb->get_results( $wpdb->prepare( "SELECT run_id, summary, status, created_at FROM %i WHERE run_id IN ({$list}) ORDER BY id ASC", Schema::table( 'proposals' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.

		$by_run = [];
		foreach ( $props as $row ) {
			$by_run[ (int) $row['run_id'] ][] = [
				'summary'    => (string) $row['summary'],
				'status'     => (string) $row['status'],
				'created_at' => (string) $row['created_at'],
			];
		}
		return array_map(
			static fn( array $row ): array => [
				'id'         => (int) $row['id'],
				'user_id'    => (int) $row['user_id'],
				'skill'      => (string) $row['skill'],
				'status'     => (string) $row['status'],
				'spent'      => (int) $row['spent'],
				'created_at' => (string) $row['created_at'],
				'summary'    => (string) $row['summary'],
				'proposals'  => $by_run[ (int) $row['id'] ] ?? [],
			],
			$runs
		);
	}

	/**
	 * Forget who decided proposals, for a person who asked to be erased.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id User id.
	 * @return void
	 */
	public function forget_decider( int $user_id ): void {
		$this->update_where( 'proposals', [ 'decided_by' => 0 ], [ 'decided_by' => $user_id ] );
	}

	/**
	 * Delete runs and their proposals, whatever state they are in.
	 *
	 * @since NEXT_VERSION
	 * @param int[] $run_ids Run ids.
	 * @return int Runs deleted.
	 */
	public function erase_runs( array $run_ids ): int {
		return $this->delete_runs( array_values( array_map( 'intval', $run_ids ) ) );
	}

	/**
	 * Whether the engine has ever stored a run, so the menu and the housekeeping job know it is in use.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function in_use(): bool {
		return '1' === (string) \get_option( self::USED_OPTION, '0' );
	}

	/**
	 * The current time as the tables store it, in UTC.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Remember that the engine has been used. Autoloaded, one character.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function mark_used(): void {
		// add_option() does nothing when the option exists, so this costs one cached read after the first run.
		\add_option( self::USED_OPTION, '1', '', true );
	}

	/**
	 * Turn a proposal row into the shape the rest of the plugin reads.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $row Row, with the run columns when it was joined.
	 * @return array<string,mixed>
	 */
	private function proposal_from_row( array $row ): array {
		$args    = json_decode( (string) ( $row['args'] ?? '' ), true );
		$context = json_decode( (string) ( $row['context'] ?? '' ), true );
		$result  = json_decode( (string) ( $row['result'] ?? '' ), true );
		return [
			'id'          => (int) $row['id'],
			'run_id'      => (int) $row['run_id'],
			'tool'        => (string) $row['tool'],
			'args'        => is_array( $args ) ? $args : [],
			'summary'     => (string) $row['summary'],
			'context'     => is_array( $context ) ? $context : [],
			'status'      => (string) $row['status'],
			'result'      => is_array( $result ) ? $result : [],
			'error_code'  => (string) ( $row['error_code'] ?? '' ),
			'decided_by'  => (int) ( $row['decided_by'] ?? 0 ),
			'decided_at'  => (string) ( $row['decided_at'] ?? '' ),
			'created_at'  => (string) ( $row['created_at'] ?? '' ),
			'run_user_id' => (int) ( $row['run_user_id'] ?? 0 ),
			'run_skill'   => (string) ( $row['run_skill'] ?? '' ),
			'run_status'  => (string) ( $row['run_status'] ?? '' ),
			'run_tainted' => 1 === (int) ( $row['run_tainted'] ?? 0 ),
			'run_spent'   => (int) ( $row['run_spent'] ?? 0 ),
			'run_summary' => (string) ( $row['run_summary'] ?? '' ),
		];
	}

	/**
	 * Change columns of a proposal, only while it has a status.
	 *
	 * @since NEXT_VERSION
	 * @param int                 $id          Proposal id.
	 * @param array<string,mixed> $fields      Column values.
	 * @param string              $only_if_now Status it must have.
	 * @return int Rows changed.
	 */
	private function update_proposal( int $id, array $fields, string $only_if_now ): int {
		global $wpdb;
		$formats = array_map( static fn( $value ): string => is_int( $value ) ? '%d' : '%s', $fields );
		$where   = [
			'id'     => $id,
			'status' => $only_if_now,
		];
		$changed = $wpdb->update( Schema::table( 'proposals' ), $fields, $where, array_values( $formats ), [ '%d', '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false === $changed ? 0 : (int) $changed;
	}

	/**
	 * Change columns of every row of a table that matches.
	 *
	 * @since NEXT_VERSION
	 * @param string              $table  Logical table name.
	 * @param array<string,mixed> $fields Column values.
	 * @param array<string,mixed> $where  Column values the row must have.
	 * @return void
	 */
	private function update_where( string $table, array $fields, array $where ): void {
		global $wpdb;
		$format = static fn( $value ): string => is_int( $value ) ? '%d' : '%s';
		$wpdb->update( Schema::table( $table ), $fields, $where, array_values( array_map( $format, $fields ) ), array_values( array_map( $format, $where ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Read a column of ids.
	 *
	 * @since NEXT_VERSION
	 * @param string $sql A prepared SELECT of one id column.
	 * @return int[]
	 */
	private function ids( string $sql ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller.
	}

	/**
	 * Delete rows by id.
	 *
	 * @since NEXT_VERSION
	 * @param string $table Full table name.
	 * @param int[]  $ids   Ids.
	 * @return int Rows deleted.
	 */
	private function delete_ids( string $table, array $ids ): int {
		global $wpdb;
		if ( array() === $ids ) {
			return 0;
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ({$list})", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
	}

	/**
	 * Delete runs with their proposals.
	 *
	 * @since NEXT_VERSION
	 * @param int[] $run_ids Run ids.
	 * @return int Rows deleted.
	 */
	private function delete_runs( array $run_ids ): int {
		global $wpdb;
		if ( array() === $run_ids ) {
			return 0;
		}
		$list = implode( ',', array_map( 'intval', $run_ids ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ({$list})", Schema::table( 'proposals' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
		return $this->delete_ids( Schema::table( 'runs' ), $run_ids );
	}

	/**
	 * Keep only the run IDs that really touch the person: owned by them or the email is a whole word in the stored text.
	 *
	 * @since NEXT_VERSION
	 * @param int[]  $ids     Candidate IDs, as integers, from the LIKE scan.
	 * @param int    $user_id User id (already -1 when there is no account).
	 * @param string $email   Email address.
	 * @return int[]
	 */
	private function filter_email_word_match( array $ids, int $user_id, string $email ): array {
		global $wpdb;
		$list  = implode( ',', $ids );
		$runs  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, state, summary FROM %i WHERE id IN ({$list})", Schema::table( 'runs' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
		$props = (array) $wpdb->get_results( $wpdb->prepare( "SELECT run_id, args, summary, context, result FROM %i WHERE run_id IN ({$list})", Schema::table( 'proposals' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.

		$run_map = [];
		foreach ( $runs as $row ) {
			$run_map[ (int) $row['id'] ] = [
				'owner' => (int) $row['user_id'],
				'texts' => [ (string) $row['state'], (string) $row['summary'] ],
			];
		}
		foreach ( $props as $row ) {
			$rid = (int) $row['run_id'];
			if ( isset( $run_map[ $rid ] ) ) {
				array_push( $run_map[ $rid ]['texts'], (string) $row['args'], (string) $row['summary'], (string) $row['context'], (string) $row['result'] );
			}
		}

		return array_values(
			array_filter(
				$ids,
				function ( int $id ) use ( $user_id, $email, $run_map ): bool {
					if ( ! isset( $run_map[ $id ] ) ) {
						return false;
					}
					if ( $user_id > 0 && $run_map[ $id ]['owner'] === $user_id ) {
						return true;
					}
					foreach ( $run_map[ $id ]['texts'] as $text ) {
						if ( $this->email_in_text( $email, $text ) ) {
							return true;
						}
					}
					return false;
				}
			)
		);
	}

	/**
	 * Whether an email address appears as a whole word in a text, not as part of a longer address.
	 *
	 * @since NEXT_VERSION
	 * @param string $email Email address.
	 * @param string $text  Text to search.
	 * @return bool
	 */
	private function email_in_text( string $email, string $text ): bool {
		$len = strlen( $email );
		$pos = 0;
		while ( false !== ( $pos = stripos( $text, $email, $pos ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Intentional pattern for iterating string matches.
			$before = $pos > 0 ? $text[ $pos - 1 ] : "\0";
			$after  = ( $pos + $len < strlen( $text ) ) ? $text[ $pos + $len ] : "\0";
			if ( ! preg_match( '/[a-zA-Z0-9._%+\-]/', $before ) && ! preg_match( '/[a-zA-Z0-9._%+\-]/', $after ) ) {
				return true;
			}
			++$pos;
		}
		return false;
	}

	/**
	 * `%s, %s, ...` for a list of strings, already prepared.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $values Values.
	 * @param \wpdb    $wpdb   Database.
	 * @return string
	 */
	private function placeholders( array $values, $wpdb ): string {
		return implode( ', ', array_map( static fn( string $value ): string => $wpdb->prepare( '%s', $value ), $values ) );
	}
}
