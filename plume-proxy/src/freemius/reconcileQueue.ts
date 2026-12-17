// src/freemius/reconcileQueue.ts

/**
 * Durable Object that re-checks the rest of a licence's sites after a Freemius event.
 *
 * A Workers Free invocation may make 50 subrequests and one install can cost 11, so a webhook
 * re-checks only the first few installs itself and hands the others to this queue, one object per
 * licence (`idFromName( licenceId )`). An alarm then works through them a few at a time, each alarm
 * being its own invocation with its own budget.
 *
 * Rows are never dropped because a check failed. A failing install backs off on its own
 * (`next_try_at`), so it cannot hold up healthy ones, and a row only leaves unfinished after seven
 * days, with an error log, so a site is never left on paid credits because Freemius was down.
 * Every row re-reads Freemius through reconcileInstall(), which writes only when the answer changed,
 * so repeats, reordering and overlap with the inline batch are safe.
 *
 * Only install ids, counts and attempt numbers are stored or logged.
 *
 * @since NEXT_VERSION
 */

import { DurableObject } from 'cloudflare:workers';
import { pushTierUpdate } from '../tierSync';
import type { Env } from '../types';
import { normaliseFreemiusId } from './api';
import { MAX_INDEXED_INSTALLS, makeLicenceReader, reconcileInstall, type ReconcileResult } from './link';

/** Installs re-checked per alarm. 3 x 11 subrequests plus two licence reads is 35 of the 50 allowed. @since NEXT_VERSION */
export const ALARM_BATCH = 3;

/** Most rows one licence's queue holds: the same ceiling as the licence index. @since NEXT_VERSION */
export const MAX_QUEUED_PER_LICENCE = MAX_INDEXED_INSTALLS;

/** Failed attempts that back off quickly before a row is parked. @since NEXT_VERSION */
export const FAST_ATTEMPTS = 5;

/** First retry delay in milliseconds; it doubles with each failed attempt. @since NEXT_VERSION */
export const RETRY_BASE_MS = 30_000;

/** Longest quick retry delay in milliseconds. Unreachable with current constants (largest quick delay is `RETRY_BASE_MS * 2 ** (FAST_ATTEMPTS - 1)` = 480 000 ms < this cap); kept as a guard against a future `FAST_ATTEMPTS` bump. @since NEXT_VERSION */
export const RETRY_CAP_MS = 600_000;

/** Retry delay for a parked row: six hours. @since NEXT_VERSION */
export const PARKED_RETRY_MS = 21_600_000;

/** Age at which an unfinished row is given up on, with an error log: seven days. @since NEXT_VERSION */
export const MAX_ROW_AGE_MS = 7 * 24 * 60 * 60 * 1000;

/** Pause between batches while rows are due, and before the first batch. @since NEXT_VERSION */
export const NEXT_BATCH_MS = 2_000;

interface PendingRow extends Record< string, SqlStorageValue > {
	seq: number;
	install_id: string;
	attempts: number;
	enqueued_at: number;
	next_try_at: number;
}

/**
 * Delay before the next try of a row that has now failed `attempts` times.
 *
 * @since NEXT_VERSION
 * @param {number} attempts Failed attempts so far, including this one (1 or more).
 * @return {number} Delay in milliseconds.
 */
export function retryDelay( attempts: number ): number {
	return attempts < FAST_ATTEMPTS
		? Math.min( RETRY_BASE_MS * 2 ** attempts, RETRY_CAP_MS )
		: PARKED_RETRY_MS;
}

/**
 * Per-licence queue of installs still to re-check. See the file header.
 *
 * @since NEXT_VERSION
 */
export class LicenceReconcileQueue extends DurableObject< Env > {
	constructor( ctx: DurableObjectState, env: Env ) {
		super( ctx, env );
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS pending (
				seq INTEGER PRIMARY KEY AUTOINCREMENT,
				install_id TEXT NOT NULL UNIQUE,
				attempts INTEGER NOT NULL DEFAULT 0,
				enqueued_at INTEGER NOT NULL,
				next_try_at INTEGER NOT NULL
			)`
		);
	}

	/**
	 * Queue installs for re-checking, newest first, up to the per-licence ceiling. An id already
	 * queued keeps its row, attempts and backoff. The alarm is brought forward when it is later
	 * than one batch pause away, and never pushed later.
	 *
	 * @since NEXT_VERSION
	 * @param {string[]} installIds Install ids, in the order to re-check them.
	 * @param {number}   [now]      Current time in milliseconds.
	 * @return {Promise<{queued: number, pending: number}>} Rows added and rows now waiting.
	 */
	async enqueue( installIds: string[], now: number = Date.now() ): Promise< { queued: number; pending: number } > {
		const sql = this.ctx.storage.sql;
		// One synchronous transaction, so concurrent events cannot interleave.
		const result = this.ctx.storage.transactionSync( () => {
			const known = new Set(
				sql.exec< PendingRow >( 'SELECT install_id FROM pending' ).toArray().map( ( r ) => r.install_id )
			);
			let queued = 0;
			for ( const raw of installIds ) {
				if ( known.size >= MAX_QUEUED_PER_LICENCE ) {
					break;
				}
				const id = normaliseFreemiusId( raw );
				if ( ! id ) {
					continue;
				}
				if ( known.has( id ) ) {
					// A new event means Freemius has news, so a row parked after an outage is due
					// again now rather than at its six-hour retry. Its attempt count is kept.
					sql.exec( 'UPDATE pending SET next_try_at = ? WHERE install_id = ? AND next_try_at > ?', now, id, now );
					continue;
				}
				sql.exec( 'INSERT OR IGNORE INTO pending (install_id, enqueued_at, next_try_at) VALUES (?, ?, ?)', id, now, now );
				known.add( id );
				queued++;
			}
			return { queued, pending: known.size };
		} );
		if ( result.pending > 0 ) {
			const current = await this.ctx.storage.getAlarm();
			if ( current === null || current > now + NEXT_BATCH_MS ) {
				await this.ctx.storage.setAlarm( now + NEXT_BATCH_MS );
			}
		}
		return result;
	}

	/**
	 * Rows still waiting. Read only, for tests.
	 *
	 * @since NEXT_VERSION
	 * @return {Promise<number>} Row count.
	 */
	async pendingCount(): Promise< number > {
		const [ row ] = this.ctx.storage.sql.exec< { n: number } >( 'SELECT COUNT(*) AS n FROM pending' ).toArray();
		return row?.n ?? 0;
	}

	/**
	 * Work through one batch of due rows, then arm the next alarm. Never throws: Cloudflare's own
	 * retry of a failed alarm stops after six tries, which is not the retry policy wanted here.
	 *
	 * @since NEXT_VERSION
	 * @return {Promise<void>}
	 */
	async alarm(): Promise< void > {
		try {
			await this.drainBatch();
		} catch ( error ) {
			console.error( 'freemius_reconcile_queue', { outcome: 'exception', error: error instanceof Error ? error.name : 'unknown' } );
			try {
				await this.ctx.storage.setAlarm( Date.now() + RETRY_BASE_MS );
			} catch {
				// Nothing more can be done; the next event for this licence arms the alarm again.
			}
		}
	}

	private async drainBatch(): Promise< void > {
		const sql = this.ctx.storage.sql;
		const started = Date.now();

		for ( const row of sql
			.exec< PendingRow >( 'SELECT * FROM pending WHERE enqueued_at < ?', started - MAX_ROW_AGE_MS )
			.toArray() ) {
			console.error( 'freemius_reconcile_queue', { outcome: 'gave_up', install_id: row.install_id, attempts: row.attempts } );
			sql.exec( 'DELETE FROM pending WHERE seq = ?', row.seq );
		}

		const due = sql
			.exec< PendingRow >( 'SELECT * FROM pending WHERE next_try_at <= ? ORDER BY next_try_at, seq LIMIT ?', started, ALARM_BATCH )
			.toArray();
		const tally = { done: 0, failed: 0, unreadable: 0 };
		// One licence read per batch, however many of its installs are in it.
		const readLicence = makeLicenceReader( this.env );
		const pushes: Array< Promise< void > > = [];

		for ( const row of due ) {
			let result: ReconcileResult;
			try {
				result = await reconcileInstall( this.env, row.install_id, Date.now(), readLicence );
			} catch ( error ) {
				console.error( 'freemius_reconcile_queue', { outcome: 'exception', install_id: row.install_id, error: error instanceof Error ? error.name : 'unknown' } );
				result = { status: 'failed', error: 'freemius_unavailable' };
			}

			if ( result.status === 'failed' && result.error !== 'licence_unreadable' ) {
				// Never deleted on failure: back off this row only.
				const attempts = row.attempts + 1;
				sql.exec( 'UPDATE pending SET attempts = ?, next_try_at = ? WHERE seq = ?', attempts, Date.now() + retryDelay( attempts ), row.seq );
				tally.failed++;
				continue;
			}

			// A licence date that cannot be read would fail the same way on every retry (the inline
			// path answers 200 for it too), and nothing was lowered.
			sql.exec( 'DELETE FROM pending WHERE seq = ?', row.seq );
			if ( result.status === 'failed' ) {
				tally.unreadable++;
				continue;
			}
			tally.done++;
			if ( result.status !== 'no_site' && result.push ) {
				pushes.push( pushTierUpdate( result.push.site_url, result.push.secret, result.push.tier ) );
			}
		}
		// No ExecutionContext in an alarm, so pushes are awaited. Pushes are independent and ALARM_BATCH
		// is small, so running them concurrently bounds the alarm to one backoff cycle instead of N.
		await Promise.all( pushes );

		const [ left ] = sql
			.exec< { n: number; first: number | null } >( 'SELECT COUNT(*) AS n, MIN(next_try_at) AS first FROM pending' )
			.toArray();
		const pending = left?.n ?? 0;
		console.log( 'freemius_reconcile_queue', { outcome: 'batch', licence_id: this.ctx.id?.name ?? null, ...tally, pending } );
		if ( pending > 0 && left?.first !== null && left?.first !== undefined ) {
			const now = Date.now();
			await this.ctx.storage.setAlarm( left.first <= now ? now + NEXT_BATCH_MS : left.first );
		}
	}
}
