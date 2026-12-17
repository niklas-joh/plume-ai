// src/usageCounter.ts

/**
 * Durable Object that holds one site's monthly credit counters (#665, #1121).
 *
 * KV has no atomic increment, so two chat calls that finish together both read
 * the same total and one increment is lost. A Durable Object runs one request
 * at a time per site, so the read, the addition and the write below can never
 * interleave. The rule that keeps this true: no `await` between reading a row
 * and writing it back (an `await` on anything but storage lets another request
 * in). The only awaited step, seeding from KV, runs inside
 * `blockConcurrencyWhile()`.
 *
 * One object per site, named by the site token, with one row per month. Rows
 * for months older than the breakdown window are deleted on write, so storage
 * stays at a few rows per site and needs no alarm.
 *
 * Totals that existed in KV before the switch are copied in the first time a
 * month is touched (see `ensureMonth()`), so turning this on does not reset
 * anyone's credits. KV is only read for that copy and is never written here.
 *
 * Methods take the site token on every call because a Durable Object cannot
 * recover the name it was created from; it is only used to build the KV key
 * for the one-off copy. It is never stored or logged.
 *
 * @since NEXT_VERSION
 */

import { DurableObject } from 'cloudflare:workers';
import { chargedCredits, type BackgroundLimits } from './credits';
import type { BackgroundCode } from './background';
import type { Env } from './types';
import {
	addToBreakdown,
	parseUsageMetadata,
	recentMonthKeys,
	usageKey,
	type UsageCharge,
	type UsageMetadata,
} from './usageBreakdown';

/**
 * What one billed call adds. The whole-credit charge is not an input: it
 * depends on the stored total, so the counter works it out.
 *
 * @since NEXT_VERSION
 */
export type CounterCharge = Omit< UsageCharge, 'creditsCharged' >;

/**
 * Result of one atomic charge.
 *
 * @since NEXT_VERSION
 */
export interface ChargeResult {
	/** Raw running total before this call. */
	previousTotal: number;
	/** Raw running total after this call. */
	total: number;
	/** Whole credits this call was charged. */
	creditsCharged: number;
}

/**
 * One stored month, as `/v1/usage-breakdown` reads it.
 *
 * @since NEXT_VERSION
 */
export interface StoredMonth {
	month: string;
	total: number;
	breakdown: UsageMetadata | null;
}

/**
 * Answer of the background gate: a pass carries the token that clears the
 * in-flight mark, a refusal carries the code the lane answers 429 with.
 *
 * @since NEXT_VERSION
 */
export type BackgroundGate =
	| { ok: true; token: string; poolUsed: number; runUsed: number }
	| {
			ok: false;
			code: Extract<
				BackgroundCode,
				| 'background_budget_exhausted'
				| 'background_run_limit'
				| 'background_runs_limit'
				| 'background_busy'
			>;
			poolUsed: number;
	  };

interface UsageRow extends Record< string, SqlStorageValue > {
	total: number;
	breakdown: string | null;
}

/**
 * One site's monthly credit counters. See the file header.
 *
 * @since NEXT_VERSION
 */
export class UsageCounter extends DurableObject< Env > {
	constructor( ctx: DurableObjectState, env: Env ) {
		super( ctx, env );
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS usage (
				month TEXT PRIMARY KEY,
				total REAL NOT NULL,
				breakdown TEXT
			)`
		);
		// Background lane (see background.ts). Independent of `usage`, so the lane
		// works whatever `USAGE_BACKEND` says. The in-flight mark is one row for
		// the site, not a column of a month, so a call that straddles midnight on
		// the 1st cannot leave a mark the new month's gate never sees.
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS background (
				month TEXT PRIMARY KEY,
				total REAL NOT NULL
			)`
		);
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS background_runs (
				month TEXT NOT NULL,
				run TEXT NOT NULL,
				spent REAL NOT NULL,
				PRIMARY KEY ( month, run )
			)`
		);
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS background_inflight (
				id INTEGER PRIMARY KEY CHECK ( id = 1 ),
				token TEXT NOT NULL,
				at INTEGER NOT NULL
			)`
		);
	}

	/**
	 * Running total for a month, for the pre-call limit check.
	 *
	 * @since NEXT_VERSION
	 * @param {string} siteToken Authenticated site token.
	 * @param {string} month     Month key in `YYYY-MM` form.
	 * @return {Promise<number>} Raw running total.
	 */
	async read( siteToken: string, month: string ): Promise< number > {
		await this.ensureMonth( siteToken, month );
		return this.row( month )?.total ?? 0;
	}

	/**
	 * Add one billed call to a month and return the totals either side of it.
	 *
	 * @since NEXT_VERSION
	 * @param {string}        siteToken Authenticated site token.
	 * @param {string}        month     Month key in `YYYY-MM` form.
	 * @param {number}        raw       Raw credit units to add.
	 * @param {CounterCharge} charge    Feature and action flag for the breakdown.
	 * @return {Promise<ChargeResult>} Totals and whole credits charged.
	 */
	async charge(
		siteToken: string,
		month: string,
		raw: number,
		charge: CounterCharge
	): Promise< ChargeResult > {
		await this.ensureMonth( siteToken, month );

		// Synchronous from here to the end: nothing else can run in between.
		const stored = this.row( month );
		const previousTotal = stored?.total ?? 0;
		const total = previousTotal + raw;
		const creditsCharged = chargedCredits( previousTotal, raw );
		const breakdown = addToBreakdown(
			parseUsageMetadata( parseJson( stored?.breakdown ?? null ) ),
			{ ...charge, creditsCharged }
		);
		this.ctx.storage.sql.exec(
			`INSERT INTO usage (month, total, breakdown) VALUES (?, ?, ?)
			ON CONFLICT(month) DO UPDATE SET total = excluded.total, breakdown = excluded.breakdown`,
			month,
			total,
			JSON.stringify( breakdown )
		);
		this.ctx.storage.sql.exec(
			'DELETE FROM usage WHERE month < ?',
			recentMonthKeys( new Date() ).at( -1 ) ?? month
		);
		return { previousTotal, total, creditsCharged };
	}

	/**
	 * Totals and breakdowns for several months, in the order given.
	 *
	 * @since NEXT_VERSION
	 * @param {string}   siteToken Authenticated site token.
	 * @param {string[]} months    Month keys in `YYYY-MM` form.
	 * @return {Promise<StoredMonth[]>} One entry per month.
	 */
	async months( siteToken: string, months: string[] ): Promise< StoredMonth[] > {
		const result: StoredMonth[] = [];
		for ( const month of months ) {
			await this.ensureMonth( siteToken, month );
			const stored = this.row( month );
			result.push( {
				month,
				total: stored?.total ?? 0,
				breakdown: parseUsageMetadata(
					parseJson( stored?.breakdown ?? null )
				),
			} );
		}
		return result;
	}

	/**
	 * Set a month's total outright and clear its breakdown, which cannot match
	 * an arbitrary total. Backs the dev-only `/dev/set-usage` and `/dev/reset-usage`.
	 *
	 * @since NEXT_VERSION
	 * @param {string} month Month key in `YYYY-MM` form.
	 * @param {number} total Raw running total.
	 * @return {Promise<void>}
	 */
	async setTotal( month: string, total: number ): Promise< void > {
		this.ctx.storage.sql.exec(
			`INSERT INTO usage (month, total, breakdown) VALUES (?, ?, NULL)
			ON CONFLICT(month) DO UPDATE SET total = excluded.total, breakdown = NULL`,
			month,
			total
		);
	}

	/**
	 * The background gate: one atomic read of the pool, the run, the run count
	 * and the in-flight mark. When it passes it replaces the in-flight mark with
	 * a fresh token. A run counts toward the month's limit once a call in it has
	 * been charged, not when it opens, so a failed call uses up no run. Refuses,
	 * in this order, when the pool is used up, the run is at its cap, a new run
	 * would be one too many for the month, or another call is in flight and
	 * younger than the expiry.
	 *
	 * No `await` between the reads and the writes, as the file header requires.
	 * Never reads or writes the interactive `usage` table.
	 *
	 * @since NEXT_VERSION
	 * @param {string}           month  Month key in `YYYY-MM` form, read once by the caller.
	 * @param {string}           run    Run id, already validated.
	 * @param {BackgroundLimits} limits The lane's limits.
	 * @return {Promise<BackgroundGate>} Pass with a token, or a refusal code.
	 */
	async backgroundOpen(
		month: string,
		run: string,
		limits: BackgroundLimits
	): Promise< BackgroundGate > {
		const sql = this.ctx.storage.sql;
		const poolUsed =
			sql
				.exec< { total: number } >(
					'SELECT total FROM background WHERE month = ?',
					month
				)
				.toArray()[ 0 ]?.total ?? 0;
		const runRow = sql
			.exec< { spent: number } >(
				'SELECT spent FROM background_runs WHERE month = ? AND run = ?',
				month,
				run
			)
			.toArray()[ 0 ];
		const runUsed = runRow?.spent ?? 0;

		if ( poolUsed >= limits.monthlyCredits ) {
			return { ok: false, code: 'background_budget_exhausted', poolUsed };
		}
		if ( runRow !== undefined && runUsed >= limits.runCredits ) {
			return { ok: false, code: 'background_run_limit', poolUsed };
		}
		if ( runRow === undefined ) {
			const count =
				sql
					.exec< { n: number } >(
						'SELECT COUNT(*) AS n FROM background_runs WHERE month = ?',
						month
					)
					.toArray()[ 0 ]?.n ?? 0;
			if ( count >= limits.runsPerMonth ) {
				return { ok: false, code: 'background_runs_limit', poolUsed };
			}
		}
		const inflight = sql
			.exec< { at: number } >( 'SELECT at FROM background_inflight WHERE id = 1' )
			.toArray()[ 0 ];
		if (
			inflight !== undefined &&
			Date.now() - inflight.at < limits.inflightSeconds * 1000
		) {
			return { ok: false, code: 'background_busy', poolUsed };
		}

		// The run row is NOT written here. It is created by backgroundCharge(), so
		// a call that passes the gate and then fails never uses up one of the
		// month's runs, and a caller cannot burn the slots with ids that fail.
		const token = crypto.randomUUID();
		sql.exec(
			`INSERT INTO background_inflight (id, token, at) VALUES (1, ?, ?)
			ON CONFLICT(id) DO UPDATE SET token = excluded.token, at = excluded.at`,
			token,
			Date.now()
		);
		return { ok: true, token, poolUsed, runUsed };
	}

	/**
	 * Charge a finished background call to the pool and the run of the month the
	 * gate read, and clear the in-flight mark if it is still this call's. The
	 * money is charged whether or not the token still matches: the provider has
	 * been paid. Both rows are upserted, so a missing row cannot make a paid call
	 * throw. Old rows are pruned as `charge()` does.
	 *
	 * @since NEXT_VERSION
	 * @param {string} month Month key the gate read; never recomputed.
	 * @param {string} run   Run id.
	 * @param {string} token Token the gate issued.
	 * @param {number} raw   Raw credit units to add.
	 * @return {Promise<{creditsCharged: number, total: number}>} Whole credits charged and the pool total after.
	 */
	async backgroundCharge(
		month: string,
		run: string,
		token: string,
		raw: number
	): Promise< { creditsCharged: number; total: number } > {
		const sql = this.ctx.storage.sql;
		const previousTotal =
			sql
				.exec< { total: number } >(
					'SELECT total FROM background WHERE month = ?',
					month
				)
				.toArray()[ 0 ]?.total ?? 0;
		const total = previousTotal + raw;
		const creditsCharged = chargedCredits( previousTotal, raw );
		sql.exec(
			`INSERT INTO background (month, total) VALUES (?, ?)
			ON CONFLICT(month) DO UPDATE SET total = excluded.total`,
			month,
			total
		);
		sql.exec(
			`INSERT INTO background_runs (month, run, spent) VALUES (?, ?, ?)
			ON CONFLICT(month, run) DO UPDATE SET spent = background_runs.spent + excluded.spent`,
			month,
			run,
			raw
		);
		const cutoff = recentMonthKeys( new Date() ).at( -1 ) ?? month;
		sql.exec( 'DELETE FROM background WHERE month < ?', cutoff );
		sql.exec( 'DELETE FROM background_runs WHERE month < ?', cutoff );
		sql.exec( 'DELETE FROM background_inflight WHERE token = ?', token );
		return { creditsCharged, total };
	}

	/**
	 * What a month's pool and one run have spent, without opening a call or
	 * changing anything. Read-only, for tests and later usage screens.
	 *
	 * @since NEXT_VERSION
	 * @param {string} month Month key in `YYYY-MM` form.
	 * @param {string} run   Run id.
	 * @return {Promise<{pool: number, run: number, runs: number, inflight: boolean}>} Raw totals, the number of runs this month and whether a call is marked in flight.
	 */
	async backgroundRead(
		month: string,
		run: string
	): Promise< { pool: number; run: number; runs: number; inflight: boolean } > {
		const sql = this.ctx.storage.sql;
		const one = < T extends Record< string, SqlStorageValue > >(
			query: string,
			...args: SqlStorageValue[]
		): T | undefined => sql.exec< T >( query, ...args ).toArray()[ 0 ];
		return {
			pool:
				one< { total: number } >(
					'SELECT total FROM background WHERE month = ?',
					month
				)?.total ?? 0,
			run:
				one< { spent: number } >(
					'SELECT spent FROM background_runs WHERE month = ? AND run = ?',
					month,
					run
				)?.spent ?? 0,
			runs:
				one< { n: number } >(
					'SELECT COUNT(*) AS n FROM background_runs WHERE month = ?',
					month
				)?.n ?? 0,
			inflight:
				one< { id: number } >( 'SELECT id FROM background_inflight' ) !==
				undefined,
		};
	}

	/**
	 * Clear the in-flight mark when it is still this call's. Never charges.
	 *
	 * @since NEXT_VERSION
	 * @param {string} token Token the gate issued.
	 * @return {Promise<void>}
	 */
	async backgroundRelease( token: string ): Promise< void > {
		this.ctx.storage.sql.exec(
			'DELETE FROM background_inflight WHERE token = ?',
			token
		);
	}

	private row( month: string ): UsageRow | undefined {
		return this.ctx.storage.sql
			.exec< UsageRow >(
				'SELECT total, breakdown FROM usage WHERE month = ?',
				month
			)
			.toArray()[ 0 ];
	}

	/**
	 * Copy a month's legacy KV total and breakdown in, once. A failed or
	 * unreadable KV value throws instead of seeding zero: a silent zero would
	 * hand the site a fresh allowance.
	 *
	 * @param {string} siteToken Authenticated site token.
	 * @param {string} month     Month key in `YYYY-MM` form.
	 * @return {Promise<void>}
	 */
	private async ensureMonth( siteToken: string, month: string ): Promise< void > {
		if ( this.row( month ) ) {
			return;
		}
		// Holds other requests back during the KV read, and the second check
		// stops a request that queued behind this one from seeding again. The
		// callback must never throw: an exception inside blockConcurrencyWhile()
		// resets the whole object and fails every call in flight for the site,
		// so the failure is carried out and thrown for this caller alone.
		let failure: unknown = null;
		await this.ctx.blockConcurrencyWhile( async () => {
			try {
				if ( this.row( month ) ) {
					return;
				}
				const { value, metadata } =
					await this.env.USAGE_KV.getWithMetadata(
						usageKey( siteToken, month )
					);
				const total = parseFloat( value ?? '0' );
				if ( ! Number.isFinite( total ) || total < 0 ) {
					throw new Error( 'usage_seed_invalid' );
				}
				const breakdown = parseUsageMetadata( metadata );
				this.ctx.storage.sql.exec(
					'INSERT OR IGNORE INTO usage (month, total, breakdown) VALUES (?, ?, ?)',
					month,
					total,
					breakdown ? JSON.stringify( breakdown ) : null
				);
			} catch ( error ) {
				failure = error;
			}
		} );
		if ( failure !== null ) {
			throw failure;
		}
	}
}

function parseJson( raw: string | null ): unknown {
	if ( raw === null ) {
		return null;
	}
	try {
		return JSON.parse( raw );
	} catch {
		return null;
	}
}
