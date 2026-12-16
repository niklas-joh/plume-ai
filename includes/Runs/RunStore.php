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
 * Nothing prunes these tables yet. `state`, `summary` and proposal `args` can hold draft text and
 * author details, so whatever shows a run or proposal needs retention, cleanup when a user is
 * deleted and the personal data eraser before any skill that reads posts ships (#1366).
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

	public const PROPOSAL_WAITING = 'waiting';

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
		return false === $saved ? 0 : (int) $wpdb->insert_id;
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
	 * @return int The proposal id, or 0 when it could not be saved.
	 */
	public function add_proposal( int $run_id, string $tool, array $args, string $summary ): int {
		global $wpdb;
		$json = \wp_json_encode( $args );
		if ( false === $json ) {
			return 0;
		}
		$saved = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Schema::table( 'proposals' ),
			[
				'run_id'     => $run_id,
				'tool'       => $tool,
				'args'       => $json,
				'summary'    => $summary,
				'status'     => self::PROPOSAL_WAITING,
				'created_at' => $this->now(),
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s' ]
		);
		return false === $saved ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * The proposals of a run, oldest first.
	 *
	 * @since NEXT_VERSION
	 * @param int $run_id Run id.
	 * @return array<int,array{id:int,tool:string,args:array<string,mixed>,summary:string,status:string}>
	 */
	public function proposals( int $run_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d ORDER BY id ASC', Schema::table( 'proposals' ), $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$proposals = [];
		foreach ( (array) $rows as $row ) {
			$args        = json_decode( (string) $row['args'], true );
			$proposals[] = [
				'id'      => (int) $row['id'],
				'tool'    => (string) $row['tool'],
				'args'    => is_array( $args ) ? $args : [],
				'summary' => (string) $row['summary'],
				'status'  => (string) $row['status'],
			];
		}
		return $proposals;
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
}
