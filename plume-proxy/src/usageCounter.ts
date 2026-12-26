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
 * for months older than the breakdown window are deleted on a month's first
 * charge, so storage stays at a few rows per site and needs no alarm.
 *
 * This is the only store credits are counted in. A month's total that an older
 * Worker left in KV is copied in the first time the month is touched (see
 * `ensureMonth()`), so nobody's used credits are reset. KV is only read for that
 * copy and is never written.
 *
 * The copy is temporary. A KV key for month M expires at 00:00 UTC on the 1st of
 * M+3, the moment M also leaves the three-month history, so `ensureMonth()`,
 * `usageKey()` and their tests may be removed from the 1st of (last month written
 * to KV) + 3, and not before: without the copy a site would start the month with a
 * fresh allowance. `read()`, `charge()` and `months()` already treat a missing row
 * as 0.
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
 * How long a running call's hold counts if the Worker never says how it ended
 * (an invocation the platform stopped, say). Longer than a call normally takes,
 * so a lost one cannot block a site for the month.
 *
 * @since NEXT_VERSION
 */
export const HOLD_LAPSE_MS = 10 * 60 * 1000;

/**
 * Direct calls one site may have running at once, whatever they are estimated
 * to cost. An estimate made from a request's size can be too low, so it is not
 * the only limit.
 *
 * @since NEXT_VERSION
 */
export const MAX_CALLS_AT_ONCE = 10;

/**
 * Answer of `reserve()`. A pass carries the token that ends the hold, unless the
 * hold could not be stored. A refusal says whether the charged total alone has
 * reached the limit, or the call has to wait for those still running. `used` is
 * the charged total.
 *
 * @since NEXT_VERSION
 */
export type Reservation =
	| { ok: true; used: number; token?: string }
	| { ok: false; reached: boolean; used: number };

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

/**
 * One background batch job as the counter stores it. Holds identifiers and
 * credit figures only: never the prompt, the reply or the batch's own error
 * text. `state` is `submitting`, `pending`, `settled` (charged) or `released`
 * (nothing charged, `outcome` says why).
 *
 * @since NEXT_VERSION
 */
export interface BackgroundJobRow extends Record< string, SqlStorageValue > {
	job_id: string;
	month: string;
	run: string;
	feature: string;
	model: string;
	provider: string;
	state: string;
	outcome: string;
	batch_id: string | null;
	reserved: number;
	created_at: number;
	last_poll: number;
	credits: number;
}

/**
 * Answer of the job gate: a pass carries the new job id, a refusal the code the
 * lane answers 429 with.
 *
 * @since NEXT_VERSION
 */
export type JobGate =
	| { ok: true; jobId: string; poolUsed: number }
	| {
			ok: false;
			code: Extract<
				BackgroundCode,
				| 'background_budget_exhausted'
				| 'background_run_limit'
				| 'background_runs_limit'
				| 'background_jobs_limit'
				| 'background_unbilled_limit'
			>;
			poolUsed: number;
	  };

/**
 * Answer of a poll claim: whether this caller may ask Anthropic now.
 *
 * @since NEXT_VERSION
 */
export type PollClaim =
	| { found: false }
	| { found: true; claim: boolean; retryAfter: number; row: BackgroundJobRow };

/**
 * Answer of `unchargedHold()`: a pass carries the token that settles the call,
 * a refusal says whether the month's count alone has reached the limit or only
 * the calls still running take it there.
 *
 * @since NEXT_VERSION
 */
export type UnchargedHold =
	| { ok: true; token: string }
	| { ok: false; reached: boolean };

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
		// Background lane (see background.ts). Independent of `usage`: its pool is
		// kept apart from the interactive credits. The in-flight mark is one row for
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
		// Background batch jobs: one row per job, no content. A pending job holds
		// `reserved` credits against the pool and its run until it settles or is
		// released, so a synchronous call and a job cannot spend the same credits.
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS background_jobs (
				job_id TEXT PRIMARY KEY,
				month TEXT NOT NULL,
				run TEXT NOT NULL,
				feature TEXT NOT NULL,
				model TEXT NOT NULL,
				provider TEXT NOT NULL,
				state TEXT NOT NULL,
				outcome TEXT NOT NULL DEFAULT '',
				batch_id TEXT,
				reserved REAL NOT NULL,
				created_at INTEGER NOT NULL,
				last_poll INTEGER NOT NULL DEFAULT 0,
				credits INTEGER NOT NULL DEFAULT 0
			)`
		);
		// Credits set aside for interactive calls still running (see reserve()).
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS credit_holds (
				token TEXT PRIMARY KEY,
				units REAL NOT NULL,
				at INTEGER NOT NULL
			) WITHOUT ROWID`
		);
		// Fees not charged for replies with no text (see flatFeatures.ts).
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS uncharged (
				month TEXT PRIMARY KEY,
				units REAL NOT NULL
			)`
		);
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS uncharged_holds (
				token TEXT PRIMARY KEY,
				units REAL NOT NULL,
				at INTEGER NOT NULL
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
	 * Running total for a month. For inspection and tests: the request path goes
	 * through `reserve()`.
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
	 * Admit an interactive call and set its estimated cost aside, so that the
	 * limit takes calls still running into account. Refused once
	 * the charged total plus what is already set aside has reached the limit, so
	 * one call can always start while anything is left and nothing else runs.
	 * Also refused while `MAX_CALLS_AT_ONCE` calls are running.
	 * A hold that cannot be stored lets the call through: chat must not stop
	 * because a write failed. A hold nobody ends lapses after `HOLD_LAPSE_MS`.
	 *
	 * @since NEXT_VERSION
	 * @param {string} siteToken Authenticated site token.
	 * @param {string} month     Month key in `YYYY-MM` form.
	 * @param {number} units     Estimated credit units of the call.
	 * @param {number} limit     The plan's monthly allowance.
	 * @return {Promise<Reservation>} The hold, or why it was refused.
	 */
	async reserve(
		siteToken: string,
		month: string,
		units: number,
		limit: number
	): Promise< Reservation > {
		await this.ensureMonth( siteToken, month );

		// Synchronous from here to the end: nothing else can run in between.
		const used = this.row( month )?.total ?? 0;
		if ( used >= limit ) {
			return { ok: false, reached: true, used };
		}
		const sql = this.ctx.storage.sql;
		const now = Date.now();
		const running = sql
			.exec< { calls: number; units: number } >(
				'SELECT COUNT(*) AS calls, COALESCE( SUM( units ), 0 ) AS units FROM credit_holds WHERE at >= ?',
				now - HOLD_LAPSE_MS
			)
			.toArray()[ 0 ] ?? { calls: 0, units: 0 };
		if (
			running.calls >= MAX_CALLS_AT_ONCE ||
			used + running.units >= limit
		) {
			return { ok: false, reached: false, used };
		}
		const token = crypto.randomUUID();
		try {
			sql.exec(
				'DELETE FROM credit_holds WHERE at < ?',
				now - HOLD_LAPSE_MS
			);
			sql.exec(
				'INSERT INTO credit_holds (token, units, at) VALUES (?, ?, ?)',
				token,
				units,
				now
			);
		} catch ( error ) {
			// eslint-disable-next-line no-console
			console.error( 'usage: hold failed', {
				name: ( error as { name?: unknown } )?.name,
			} );
			return { ok: true, used };
		}
		return { ok: true, used, token };
	}

	/**
	 * End a hold for a call that is not charged.
	 *
	 * @since NEXT_VERSION
	 * @param {string} token Token from `reserve()`.
	 * @return {Promise<void>}
	 */
	async release( token: string ): Promise< void > {
		this.ctx.storage.sql.exec(
			'DELETE FROM credit_holds WHERE token = ?',
			token
		);
	}

	/**
	 * Add one billed call to a month and return the totals either side of it.
	 *
	 * @since NEXT_VERSION
	 * @param {string}        siteToken Authenticated site token.
	 * @param {string}        month     Month key in `YYYY-MM` form.
	 * @param {number}        raw       Raw credit units to add.
	 * @param {CounterCharge} charge    Feature and action flag for the breakdown.
	 * @param {string}        [hold]    Token from `reserve()`, ended by this charge.
	 * @return {Promise<ChargeResult>} Totals and whole credits charged.
	 */
	async charge(
		siteToken: string,
		month: string,
		raw: number,
		charge: CounterCharge,
		hold?: string
	): Promise< ChargeResult > {
		await this.ensureMonth( siteToken, month );

		// Synchronous from here to the end: nothing else can run in between.
		if ( hold ) {
			// Ended in the same step as the addition, so a call running beside
			// this one never sees it counted twice or not at all.
			this.ctx.storage.sql.exec(
				'DELETE FROM credit_holds WHERE token = ?',
				hold
			);
		}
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
		// Older months can only need dropping when a new one starts, so this runs on
		// a month's first charge, not on every one. The total is tested, not the
		// row: ensureMonth() may already have written an empty row.
		if ( previousTotal === 0 ) {
			this.ctx.storage.sql.exec(
				'DELETE FROM usage WHERE month < ?',
				recentMonthKeys( new Date() ).at( -1 ) ?? month
			);
		}
		return { previousTotal, total, creditsCharged };
	}

	/**
	 * Credits' worth of replies with no text the site has had this month. For
	 * inspection and tests: the request path goes through `unchargedHold()`.
	 *
	 * @since NEXT_VERSION
	 * @param {string} month Month key in `YYYY-MM` form.
	 * @return {Promise<number>} Fees not charged.
	 */
	async unchargedRead( month: string ): Promise< number > {
		return this.uncharged( month );
	}

	private uncharged( month: string ): number {
		return (
			this.ctx.storage.sql
				.exec< { units: number } >(
					'SELECT units FROM uncharged WHERE month = ?',
					month
				)
				.toArray()[ 0 ]?.units ?? 0
		);
	}

	/**
	 * Set a call's fee aside before it starts, so that calls running at the same
	 * time cannot all pass the limit together. Refused when the month's count
	 * plus the fees already set aside have reached it. A hold nobody settles
	 * lapses after `HOLD_LAPSE_MS`.
	 *
	 * @since NEXT_VERSION
	 * @param {string} month Month key in `YYYY-MM` form.
	 * @param {number} units Credits the call would cost.
	 * @param {number} limit Credits' worth of empty replies allowed in a month.
	 * @return {Promise<UnchargedHold>} The token, or why it was refused.
	 */
	async unchargedHold(
		month: string,
		units: number,
		limit: number
	): Promise< UnchargedHold > {
		// Synchronous from here to the end: nothing else can run in between.
		const counted = this.uncharged( month );
		const sql = this.ctx.storage.sql;
		sql.exec(
			'DELETE FROM uncharged_holds WHERE at < ?',
			Date.now() - HOLD_LAPSE_MS
		);
		const held =
			sql
				.exec< { units: number } >(
					'SELECT COALESCE( SUM( units ), 0 ) AS units FROM uncharged_holds'
				)
				.toArray()[ 0 ]?.units ?? 0;
		if ( counted + held >= limit ) {
			return { ok: false, reached: counted >= limit };
		}
		const token = crypto.randomUUID();
		sql.exec(
			'INSERT INTO uncharged_holds (token, units, at) VALUES (?, ?, ?)',
			token,
			units,
			Date.now()
		);
		return { ok: true, token };
	}

	/**
	 * End a call's hold and, when its reply had no text, count the fee that was
	 * not charged.
	 *
	 * @since NEXT_VERSION
	 * @param {string} token Token from `unchargedHold()`, or '' if it had none.
	 * @param {string} month Month key in `YYYY-MM` form.
	 * @param {number} units Credits to count: 0 for a call that was billed or
	 *                       never answered.
	 * @return {Promise<void>}
	 */
	async unchargedSettle(
		token: string,
		month: string,
		units: number
	): Promise< void > {
		this.ctx.storage.sql.exec(
			'DELETE FROM uncharged_holds WHERE token = ?',
			token
		);
		if ( units <= 0 ) {
			return;
		}
		this.ctx.storage.sql.exec(
			`INSERT INTO uncharged (month, units) VALUES (?, ?)
			ON CONFLICT(month) DO UPDATE SET units = units + excluded.units`,
			month,
			units
		);
		this.ctx.storage.sql.exec(
			'DELETE FROM uncharged WHERE month < ?',
			recentMonthKeys( new Date() ).at( -1 ) ?? month
		);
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
		// Credits held by pending batch jobs count as spent, so a synchronous call
		// cannot spend what a job is about to.
		const poolHeld = this.heldCredits( month );
		const runHeld = this.heldCredits( month, run );

		if ( poolUsed + poolHeld >= limits.monthlyCredits ) {
			return { ok: false, code: 'background_budget_exhausted', poolUsed };
		}
		if ( runUsed + runHeld >= limits.runCredits ) {
			return { ok: false, code: 'background_run_limit', poolUsed };
		}
		if ( runRow === undefined && runHeld === 0 ) {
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

	/**
	 * Credits held back by live (submitting or pending) batch jobs in a month,
	 * for the whole pool or for one run. Read-only.
	 *
	 * @param {string} month Month key in `YYYY-MM` form.
	 * @param {string} [run] Run id, to count one run only.
	 * @return {number} Reserved credits.
	 */
	private heldCredits( month: string, run?: string ): number {
		const sql = this.ctx.storage.sql;
		const cursor =
			run === undefined
				? sql.exec< { held: number | null } >(
						`SELECT SUM(reserved) AS held FROM background_jobs
						WHERE month = ? AND state IN ('submitting', 'pending')`,
						month
				  )
				: sql.exec< { held: number | null } >(
						`SELECT SUM(reserved) AS held FROM background_jobs
						WHERE month = ? AND run = ? AND state IN ('submitting', 'pending')`,
						month,
						run
				  );
		return cursor.toArray()[ 0 ]?.held ?? 0;
	}

	/**
	 * The job gate: reserve credits for one background batch job. Refuses, in
	 * this order, when the pool (charged plus held) is used up, the run (charged
	 * plus held) is at its cap, a new run would be one too many for the month,
	 * the site already has `pendingLimit` live jobs, or the month already holds
	 * `unchargedLimit` jobs that were refused or answered empty (Anthropic bills
	 * those and the site is charged nothing). When it passes it writes the
	 * job row as `submitting`. A `submitting` row older than the in-flight expiry
	 * is released first, so a crashed submit cannot hold credits for ever.
	 *
	 * Check and write happen with no `await` between them, as the file header
	 * requires. Never reads or writes the interactive `usage` table.
	 *
	 * @since NEXT_VERSION
	 * @param {object}           job          Job facts: month, run, feature, model, provider, reserved credits.
	 * @param {BackgroundLimits} limits       The lane's limits.
	 * @param {number}           pendingLimit Live jobs a site may have.
	 * @param {number}           unchargedLimit Refused or empty jobs a site may have in a month.
	 * @param {number}           now          Current time in milliseconds.
	 * @return {Promise<JobGate>} Pass with a job id, or a refusal code.
	 */
	async jobOpen(
		job: {
			month: string;
			run: string;
			feature: string;
			model: string;
			provider: string;
			reserved: number;
		},
		limits: BackgroundLimits,
		pendingLimit: number,
		unchargedLimit: number,
		now: number
	): Promise< JobGate > {
		const sql = this.ctx.storage.sql;
		sql.exec(
			`UPDATE background_jobs SET state = 'released', outcome = 'failed'
			WHERE state = 'submitting' AND created_at < ?`,
			now - limits.inflightSeconds * 1000
		);
		const { month, run } = job;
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
		const runHeld = this.heldCredits( month, run );

		if ( poolUsed + this.heldCredits( month ) >= limits.monthlyCredits ) {
			return { ok: false, code: 'background_budget_exhausted', poolUsed };
		}
		if ( ( runRow?.spent ?? 0 ) + runHeld >= limits.runCredits ) {
			return { ok: false, code: 'background_run_limit', poolUsed };
		}
		if ( runRow === undefined && runHeld === 0 ) {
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
		const live =
			sql
				.exec< { n: number } >(
					`SELECT COUNT(*) AS n FROM background_jobs
					WHERE state IN ('submitting', 'pending')`
				)
				.toArray()[ 0 ]?.n ?? 0;
		if ( live >= pendingLimit ) {
			return { ok: false, code: 'background_jobs_limit', poolUsed };
		}
		const unbilled =
			sql
				.exec< { n: number } >(
					`SELECT COUNT(*) AS n FROM background_jobs
					WHERE month = ? AND state = 'released'
						AND outcome IN ('refused', 'empty')`,
					month
				)
				.toArray()[ 0 ]?.n ?? 0;
		if ( unbilled >= unchargedLimit ) {
			return { ok: false, code: 'background_unbilled_limit', poolUsed };
		}
		const jobId = crypto.randomUUID();
		sql.exec(
			`INSERT INTO background_jobs
				(job_id, month, run, feature, model, provider, state, reserved, created_at)
			VALUES (?, ?, ?, ?, ?, ?, 'submitting', ?, ?)`,
			jobId,
			month,
			run,
			job.feature,
			job.model,
			job.provider,
			job.reserved,
			now
		);
		return { ok: true, jobId, poolUsed };
	}

	/**
	 * Record the batch Anthropic created for a job, which makes it `pending`.
	 * Only a `submitting` row changes.
	 *
	 * @since NEXT_VERSION
	 * @param {string} jobId   Job id.
	 * @param {string} batchId Anthropic's batch id.
	 * @param {number} now     Current time in milliseconds (the first poll waits from here).
	 * @return {Promise<boolean>} True when the job is now pending, false when it was no longer `submitting` (released while Anthropic was slow to answer).
	 */
	async jobAttach(
		jobId: string,
		batchId: string,
		now: number
	): Promise< boolean > {
		const row = this.ctx.storage.sql
			.exec< { state: string } >(
				'SELECT state FROM background_jobs WHERE job_id = ?',
				jobId
			)
			.toArray()[ 0 ];
		if ( row?.state !== 'submitting' ) {
			return false;
		}
		this.ctx.storage.sql.exec(
			`UPDATE background_jobs SET state = 'pending', batch_id = ?, last_poll = ?
			WHERE job_id = ? AND state = 'submitting'`,
			batchId,
			now,
			jobId
		);
		return true;
	}

	/**
	 * Release a job that never reached Anthropic. Only a `submitting` row
	 * changes, so a live job can never be released by a late error.
	 *
	 * @since NEXT_VERSION
	 * @param {string} jobId Job id.
	 * @return {Promise<void>}
	 */
	async jobAbort( jobId: string ): Promise< void > {
		this.ctx.storage.sql.exec(
			`UPDATE background_jobs SET state = 'released', outcome = 'failed'
			WHERE job_id = ? AND state = 'submitting'`,
			jobId
		);
	}

	/**
	 * Read one job, without changing anything.
	 *
	 * @since NEXT_VERSION
	 * @param {string} jobId Job id.
	 * @return {Promise<BackgroundJobRow|null>} The row, or null when this site has no such job.
	 */
	async jobGet( jobId: string ): Promise< BackgroundJobRow | null > {
		return (
			this.ctx.storage.sql
				.exec< BackgroundJobRow >(
					'SELECT * FROM background_jobs WHERE job_id = ?',
					jobId
				)
				.toArray()[ 0 ] ?? null
		);
	}

	/**
	 * Ask whether the caller may talk to Anthropic about a job now. The poll time
	 * is written here, before the caller's first `await`, so parallel polls of
	 * one job cannot all pass. A released job never needs Anthropic.
	 *
	 * @since NEXT_VERSION
	 * @param {string} jobId    Job id.
	 * @param {number} now      Current time in milliseconds.
	 * @param {number} minGapMs Fewest milliseconds between two claims.
	 * @return {Promise<PollClaim>} Not found, or the row with the verdict.
	 */
	async jobClaimPoll(
		jobId: string,
		now: number,
		minGapMs: number
	): Promise< PollClaim > {
		// Read and write with no `await` between them (see the file header).
		const row = this.ctx.storage.sql
			.exec< BackgroundJobRow >(
				'SELECT * FROM background_jobs WHERE job_id = ?',
				jobId
			)
			.toArray()[ 0 ];
		if ( row === undefined ) {
			return { found: false };
		}
		if ( row.state === 'released' ) {
			return { found: true, claim: false, retryAfter: 0, row };
		}
		const wait = row.last_poll + minGapMs - now;
		if ( row.state === 'submitting' || wait > 0 ) {
			return {
				found: true,
				claim: false,
				retryAfter: Math.max( 1, Math.ceil( Math.max( wait, 0 ) / 1000 ) ),
				row,
			};
		}
		this.ctx.storage.sql.exec(
			'UPDATE background_jobs SET last_poll = ? WHERE job_id = ?',
			now,
			jobId
		);
		return { found: true, claim: true, retryAfter: 0, row };
	}

	/**
	 * Charge a finished job to the pool and its run, once. In one block it flips
	 * the row from `pending` to `settled` only if it is still `pending`, adds the
	 * units to the pool and the run of the month the gate read, and stores the
	 * whole credits charged. A second call changes nothing and returns the stored
	 * figure. The money is charged whatever the kill switch says: Anthropic has
	 * been paid.
	 *
	 * @since NEXT_VERSION
	 * @param {string} jobId Job id.
	 * @param {number} raw   Raw credit units to add.
	 * @return {Promise<{settled: boolean, creditsCharged: number, total: number, state: string}>} Whether this call charged, the credits charged, the pool total after (0 when nothing was charged), and the job's state (`missing` for an unknown id).
	 */
	async jobSettle(
		jobId: string,
		raw: number
	): Promise< {
		settled: boolean;
		creditsCharged: number;
		total: number;
		state: string;
	} > {
		const sql = this.ctx.storage.sql;
		const row = sql
			.exec< BackgroundJobRow >(
				'SELECT * FROM background_jobs WHERE job_id = ?',
				jobId
			)
			.toArray()[ 0 ];
		if ( row === undefined || row.state !== 'pending' ) {
			return {
				settled: false,
				creditsCharged: row?.credits ?? 0,
				total: 0,
				state: row?.state ?? 'missing',
			};
		}
		const previousTotal =
			sql
				.exec< { total: number } >(
					'SELECT total FROM background WHERE month = ?',
					row.month
				)
				.toArray()[ 0 ]?.total ?? 0;
		const creditsCharged = chargedCredits( previousTotal, raw );
		sql.exec(
			`INSERT INTO background (month, total) VALUES (?, ?)
			ON CONFLICT(month) DO UPDATE SET total = excluded.total`,
			row.month,
			previousTotal + raw
		);
		sql.exec(
			`INSERT INTO background_runs (month, run, spent) VALUES (?, ?, ?)
			ON CONFLICT(month, run) DO UPDATE SET spent = background_runs.spent + excluded.spent`,
			row.month,
			row.run,
			raw
		);
		sql.exec(
			`UPDATE background_jobs SET state = 'settled', credits = ? WHERE job_id = ?`,
			creditsCharged,
			jobId
		);
		const cutoff = recentMonthKeys( new Date() ).at( -1 ) ?? row.month;
		sql.exec( 'DELETE FROM background WHERE month < ?', cutoff );
		sql.exec( 'DELETE FROM background_runs WHERE month < ?', cutoff );
		sql.exec( 'DELETE FROM background_jobs WHERE month < ?', cutoff );
		return {
			settled: true,
			creditsCharged,
			total: previousTotal + raw,
			state: 'settled',
		};
	}

	/**
	 * Release a job without charging it, and give its reserved credits back.
	 * Only a live row changes.
	 *
	 * @since NEXT_VERSION
	 * @param {string} jobId   Job id.
	 * @param {string} outcome Why: `failed`, `refused`, `empty` or `expired`.
	 * @return {Promise<boolean>} True when this call released it, false when it was not live.
	 */
	async jobRelease( jobId: string, outcome: string ): Promise< boolean > {
		const sql = this.ctx.storage.sql;
		const live = sql
			.exec< { state: string } >(
				`SELECT state FROM background_jobs
				WHERE job_id = ? AND state IN ('submitting', 'pending')`,
				jobId
			)
			.toArray()[ 0 ];
		if ( live === undefined ) {
			return false;
		}
		sql.exec(
			'UPDATE background_jobs SET state = ?, outcome = ? WHERE job_id = ?',
			'released',
			outcome,
			jobId
		);
		return true;
	}

	/**
	 * Pending jobs created before the cut-off, oldest first, at most ten, for
	 * the one last check before a stale job is released.
	 *
	 * @since NEXT_VERSION
	 * @param {number} cutoffMs Jobs created before this time (milliseconds).
	 * @return {Promise<BackgroundJobRow[]>} Stale pending rows.
	 */
	async jobsStale( cutoffMs: number ): Promise< BackgroundJobRow[] > {
		return this.ctx.storage.sql
			.exec< BackgroundJobRow >(
				`SELECT * FROM background_jobs
				WHERE state = 'pending' AND created_at < ?
				ORDER BY created_at LIMIT 10`,
				cutoffMs
			)
			.toArray();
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
	 * hand the site a fresh allowance. Temporary: the file header says when it may
	 * be removed.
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
