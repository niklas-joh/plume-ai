// src/toolListKeeper.ts

/**
 * Keeps the chat tool list in Anthropic's prompt cache between messages.
 *
 * Every managed site sends through one Anthropic account, and the tool list comes first in each
 * request, so one stored copy serves every site with the same list. A chat call stores it for an
 * hour. This Durable Object then asks for it again, with `max_tokens: 0`, before the hour is up,
 * which renews it. Only tool definitions, the model and its settings are stored: no site key,
 * message or system text. A signed site chooses what it sends, so the limits below are hard.
 *
 * KV `config:models` `keep_tools_ready: false` turns it off.
 *
 * @since NEXT_VERSION
 */

import { DurableObject } from 'cloudflare:workers';
import names from './chat-tool-names.json';
import { buildToolListTouch } from './providers';
import type { Env, ToolParam } from './types';

const MINUTE_MS = 60_000;
const DAY_MS = 24 * 60 * MINUTE_MS;

/** Time between touches, inside the hour an entry is stored for. @since NEXT_VERSION */
export const TOUCH_EVERY_MS = 50 * MINUTE_MS;

/** Wait before retrying a touch that failed for a passing reason. @since NEXT_VERSION */
export const RETRY_MS = 5 * MINUTE_MS;

/** A list no chat has used for this long is dropped. @since NEXT_VERSION */
export const UNUSED_MS = 3 * DAY_MS;

/** Most lists kept at once. A further one replaces the least recently used. @since NEXT_VERSION */
export const MAX_LISTS = 2;

/** Most touches a UTC day that may store a list again instead of reading it. @since NEXT_VERSION */
export const MAX_WRITES_PER_DAY = 3;

/**
 * Most a UTC month's touches may use, in input token equivalents: a token read from the cache
 * counts 0.05, one stored for an hour counts 2, any other input token counts 1.
 *
 * @since NEXT_VERSION
 */
export const MONTHLY_BUDGET = 200_000;

/** Largest tool list kept, in characters of JSON. The real list is under half of this. @since NEXT_VERSION */
export const MAX_LIST_CHARS = 16_384;

/** How long one isolate waits before reporting the same list again. @since NEXT_VERSION */
export const NOTICE_GAP_MS = 10 * MINUTE_MS;

/** Statuses that mean the request itself is refused, so trying again is pointless. */
const DROP_STATUSES: ReadonlySet< number > = new Set( [ 400, 403, 404, 413 ] );

const KEPT_NAMES: ReadonlySet< string > = new Set( names.tools );

interface ListRow extends Record< string, SqlStorageValue > {
	fingerprint: string;
	touch: string;
	touched_at: number;
}

interface SpendRow extends Record< string, SqlStorageValue > {
	month: string;
	day: string;
	units: number;
	writes: number;
}

interface TouchUsage {
	input_tokens?: number;
	cache_read_input_tokens?: number;
	cache_creation_input_tokens?: number;
}

/**
 * Whether a chat request's tool list is one worth keeping: Plume's own tools, and small.
 *
 * @since NEXT_VERSION
 * @param {ToolParam[]|undefined} tools Tool list of the request.
 * @return {boolean} True if it may be kept.
 */
export function isKeepableToolList( tools: ToolParam[] | undefined ): boolean {
	return (
		Array.isArray( tools ) &&
		tools.length > 0 &&
		tools.every( ( t ) => KEPT_NAMES.has( t?.name ) ) &&
		JSON.stringify( tools ).length <= MAX_LIST_CHARS
	);
}

const noticed = new Map< string, number >();

/**
 * Tell the keeper a chat call has just stored or read a list. Never throws.
 *
 * @since NEXT_VERSION
 * @param {Env}                     env    Worker environment.
 * @param {string}                  key    Model and tool list of the call, to report each once per gap.
 * @param {Record<string, unknown>} params The call's parameters, from buildClaudeParams().
 * @return {Promise<void>} Resolves when reported or skipped.
 */
export async function noteToolList(
	env: Env,
	key: string,
	params: () => Record< string, unknown >
): Promise< void > {
	const now = Date.now();
	if ( ! env.TOOL_LIST_KEEPER || now - ( noticed.get( key ) ?? -Infinity ) < NOTICE_GAP_MS ) {
		return;
	}
	if ( noticed.size >= 16 ) {
		noticed.clear();
	}
	noticed.set( key, now );
	try {
		const keeper = env.TOOL_LIST_KEEPER.get( env.TOOL_LIST_KEEPER.idFromName( 'global' ) );
		await keeper.seen( JSON.stringify( buildToolListTouch( params() ) ) );
	} catch ( error ) {
		noticed.delete( key );
		// eslint-disable-next-line no-console
		console.error( 'tool_list_keeper: notice failed', { name: ( error as { name?: unknown } )?.name } );
	}
}

async function fingerprintOf( text: string ): Promise< string > {
	const digest = await crypto.subtle.digest( 'SHA-256', new TextEncoder().encode( text ) );
	return [ ...new Uint8Array( digest ) ].map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
}

/**
 * The single keeper. See the file header.
 *
 * @since NEXT_VERSION
 */
export class ToolListKeeper extends DurableObject< Env > {
	constructor( ctx: DurableObjectState, env: Env ) {
		super( ctx, env );
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS lists (
				fingerprint TEXT PRIMARY KEY,
				touch TEXT NOT NULL,
				seen_at INTEGER NOT NULL,
				touched_at INTEGER NOT NULL
			)`
		);
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS spend (
				id INTEGER PRIMARY KEY,
				month TEXT NOT NULL,
				day TEXT NOT NULL,
				units REAL NOT NULL,
				writes INTEGER NOT NULL
			)`
		);
	}

	/**
	 * Record that a chat call has just used a list, and arm the alarm.
	 *
	 * @since NEXT_VERSION
	 * @param {string} touch JSON body of the request that renews it.
	 * @return {Promise<void>} Resolves when stored.
	 */
	async seen( touch: string ): Promise< void > {
		const now = Date.now();
		const fingerprint = await fingerprintOf( touch );
		const sql = this.ctx.storage.sql;
		const known = sql.exec( 'SELECT fingerprint FROM lists WHERE fingerprint = ?', fingerprint ).toArray().length > 0;
		if ( known ) {
			sql.exec( 'UPDATE lists SET seen_at = ? WHERE fingerprint = ?', now, fingerprint );
		} else {
			// The chat call has just stored the list, so it counts as touched now.
			sql.exec( 'INSERT INTO lists (fingerprint, touch, seen_at, touched_at) VALUES (?, ?, ?, ?)', fingerprint, touch, now, now );
			sql.exec( 'DELETE FROM lists WHERE fingerprint NOT IN (SELECT fingerprint FROM lists ORDER BY seen_at DESC LIMIT ?)', MAX_LISTS );
		}
		if ( ( await this.ctx.storage.getAlarm() ) === null ) {
			await this.ctx.storage.setAlarm( now + TOUCH_EVERY_MS );
		}
	}

	/**
	 * Touch every list that is due, then arm the next alarm if any list is left. Never throws.
	 *
	 * @since NEXT_VERSION
	 * @return {Promise<void>} Resolves when done.
	 */
	async alarm(): Promise< void > {
		let next: number | null = null;
		try {
			next = await this.touchDue( Date.now() );
		} catch ( error ) {
			// eslint-disable-next-line no-console
			console.error( 'tool_list_keeper: alarm failed', { name: ( error as { name?: unknown } )?.name } );
			next = Date.now() + TOUCH_EVERY_MS;
		}
		if ( next !== null ) {
			await this.ctx.storage.setAlarm( next );
		}
	}

	/**
	 * @param {number} now Current time in milliseconds.
	 * @return {Promise<number|null>} When to run again, or null when nothing is left to keep.
	 */
	private async touchDue( now: number ): Promise< number | null > {
		const sql = this.ctx.storage.sql;
		sql.exec( 'DELETE FROM lists WHERE seen_at <= ?', now - UNUSED_MS );
		if ( await switchedOff( this.env ) ) {
			sql.exec( 'DELETE FROM lists' );
			return null;
		}
		const rows = sql.exec< ListRow >( 'SELECT fingerprint, touch, touched_at FROM lists ORDER BY seen_at DESC' ).toArray();
		let next: number | null = null;
		for ( const row of rows ) {
			let due = row.touched_at + TOUCH_EVERY_MS;
			// A minute's grace, so a list added just before the alarm is not left past its hour.
			if ( due <= now + MINUTE_MS ) {
				const result = await this.touch( row, now );
				if ( result === 'drop' ) {
					sql.exec( 'DELETE FROM lists WHERE fingerprint = ?', row.fingerprint );
					continue;
				}
				due = now + ( result === 'retry' ? RETRY_MS : TOUCH_EVERY_MS );
				if ( result === 'done' ) {
					sql.exec( 'UPDATE lists SET touched_at = ? WHERE fingerprint = ?', now, row.fingerprint );
				} else if ( result === 'retry' ) {
					sql.exec( 'UPDATE lists SET touched_at = ? WHERE fingerprint = ?', due - TOUCH_EVERY_MS, row.fingerprint );
				}
			}
			next = next === null ? due : Math.min( next, due );
		}
		return next;
	}

	/**
	 * One touch, inside the day's and month's limits.
	 *
	 * @param {ListRow} row List to renew.
	 * @param {number}  now Current time in milliseconds.
	 * @return {Promise<'done'|'retry'|'drop'|'over_limit'>} What to do with the row.
	 */
	private async touch( row: ListRow, now: number ): Promise< 'done' | 'retry' | 'drop' | 'over_limit' > {
		const spend = this.spend( now );
		if ( spend.writes >= MAX_WRITES_PER_DAY || spend.units >= MONTHLY_BUDGET ) {
			// eslint-disable-next-line no-console
			console.warn( 'tool_list_keeper: over limit, not touching', { writes: spend.writes, units: Math.round( spend.units ) } );
			return 'over_limit';
		}
		let response: Response;
		let usage: TouchUsage;
		try {
			response = await fetch( 'https://api.anthropic.com/v1/messages', {
				method: 'POST',
				headers: {
					'x-api-key': this.env.ANTHROPIC_API_KEY,
					'anthropic-version': '2023-06-01',
					'content-type': 'application/json',
				},
				body: row.touch,
				signal: AbortSignal.timeout( 30_000 ),
			} );
			if ( ! response.ok ) {
				// eslint-disable-next-line no-console
				console.error( 'tool_list_keeper: touch refused', { status: response.status } );
				await response.body?.cancel();
				return DROP_STATUSES.has( response.status ) ? 'drop' : 'retry';
			}
			usage = ( ( await response.json() ) as { usage?: TouchUsage } ).usage ?? {};
		} catch ( error ) {
			// eslint-disable-next-line no-console
			console.error( 'tool_list_keeper: touch failed', { name: ( error as { name?: unknown } )?.name } );
			return 'retry';
		}
		const read = usage.cache_read_input_tokens ?? 0;
		const written = usage.cache_creation_input_tokens ?? 0;
		this.ctx.storage.sql.exec(
			'UPDATE spend SET units = units + ?, writes = writes + ? WHERE id = 1',
			read * 0.05 + written * 2 + ( usage.input_tokens ?? 0 ),
			written > 0 ? 1 : 0
		);
		// eslint-disable-next-line no-console
		console.log( 'tool_list_keeper: touched', {
			list: row.fingerprint.slice( 0, 8 ),
			model: ( JSON.parse( row.touch ) as { model?: unknown } ).model,
			read,
			written,
		} );
		return 'done';
	}

	/**
	 * Today's and this month's use, starting again when either changes.
	 *
	 * @param {number} now Current time in milliseconds.
	 * @return {SpendRow} Current figures.
	 */
	private spend( now: number ): SpendRow {
		const sql = this.ctx.storage.sql;
		const day = new Date( now ).toISOString().slice( 0, 10 );
		const month = day.slice( 0, 7 );
		const [ row ] = sql.exec< SpendRow >( 'SELECT month, day, units, writes FROM spend WHERE id = 1' ).toArray();
		const current: SpendRow = {
			month,
			day,
			units: row?.month === month ? row.units : 0,
			writes: row?.day === day ? row.writes : 0,
		};
		sql.exec( 'INSERT OR REPLACE INTO spend (id, month, day, units, writes) VALUES (1, ?, ?, ?, ?)', month, day, current.units, current.writes );
		return current;
	}
}

/**
 * Whether KV turns keeping off. An entry that cannot be read counts as off, as for `strict_tools`.
 *
 * @param {Env} env Worker environment.
 * @return {Promise<boolean>} True when nothing may be kept.
 */
async function switchedOff( env: Env ): Promise< boolean > {
	try {
		const raw = await env.USAGE_KV.get( 'config:models' );
		if ( ! raw ) {
			return false;
		}
		const value = ( JSON.parse( raw ) as { keep_tools_ready?: unknown } ).keep_tools_ready;
		return value !== undefined && value !== true;
	} catch {
		return true;
	}
}
