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
import { chargedCredits } from './credits';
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
