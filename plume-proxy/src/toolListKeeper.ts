// src/toolListKeeper.ts

/**
 * Keeps the chat tool list in Anthropic's prompt cache between messages.
 *
 * Every managed site sends through one Anthropic account, and the tool list comes first in each
 * request, so one stored copy serves every site with the same list. A chat call stores it for an
 * hour, and each further use starts the hour again. In a gap between chats this Durable Object asks
 * for it, with `max_tokens: 0`, before the hour is up, for up to RENEW_FOR_MS after the last chat.
 * A service with chats through the day keeps it stored; one person testing now and then causes only
 * a few renewals. Only tool definitions, the model and its settings are stored: no site key, message
 * or system text. A signed site chooses what it sends, so the limits below are hard.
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

/** How long Anthropic keeps a list after its last use. */
const STORED_MS = 60 * MINUTE_MS;

/** A list no chat has used for this long is not renewed until a chat uses it again. @since NEXT_VERSION */
export const RENEW_FOR_MS = 3 * 60 * MINUTE_MS;

/** A list no chat has used for this long is forgotten when the keeper next runs. @since NEXT_VERSION */
export const UNUSED_MS = 3 * DAY_MS;

/** Most lists touched: of those still stored and recently used, the most often heard. @since NEXT_VERSION */
export const MAX_LISTS = 2;

/** Most lists remembered, so that a new one can be heard often enough to be touched. @since NEXT_VERSION */
export const MAX_TRACKED = 8;

/** Most touches a UTC day that may store a list again instead of reading it. @since NEXT_VERSION */
export const MAX_WRITES_PER_DAY = 3;

/**
 * Most a UTC month's touches may use, in input token equivalents: a token read from the cache
 * counts 0.05, one stored for an hour counts 2, any other input token counts 1.
 *
 * @since NEXT_VERSION
 */
export const MONTHLY_BUDGET = 190_000;

/** Largest tool list kept, in characters of JSON. The real list is under half of this. @since NEXT_VERSION */
export const MAX_LIST_CHARS = 16_384;

/** How long one isolate waits before reporting the same list again. @since NEXT_VERSION */
export const NOTICE_GAP_MS = 10 * MINUTE_MS;

/** Most entries in the noticed map, to bound isolate-local memory. @since NEXT_VERSION */
export const MAX_NOTICED = 16;

/** Name of the single ToolListKeeper Durable Object instance. @since NEXT_VERSION */
export const KEEPER_DO_NAME = 'global';

/** Milliseconds one touch request may take before it is abandoned. @since NEXT_VERSION */
export const TOUCH_TIMEOUT_MS = 30_000;

/** Statuses that mean the request itself is refused, so trying again is pointless. */
const DROP_STATUSES: ReadonlySet< number > = new Set( [ 400, 403, 404, 413 ] );

const KEPT_NAMES: ReadonlySet< string > = new Set( names.tools );

interface ListRow extends Record< string, SqlStorageValue > {
	fingerprint: string;
	touch: string;
	seen_at: number;
	due_at: number;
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

/**
 * Whether a `keep_tools_ready` value leaves keeping on: absent or `true`.
 *
 * @since NEXT_VERSION
 * @param {unknown} value The KV `config:models` value.
 * @return {boolean} True if on.
 */
export function keepSwitchOn( value: unknown ): boolean {
	return value === undefined || value === true;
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
	if ( noticed.size >= MAX_NOTICED ) {
		// Drop only the oldest, so many different lists cannot reset the gap for the rest.
		noticed.delete( noticed.keys().next().value as string );
	}
	noticed.set( key, now );
	try {
		const keeper = env.TOOL_LIST_KEEPER.get( env.TOOL_LIST_KEEPER.idFromName( KEEPER_DO_NAME ) );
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
				due_at INTEGER NOT NULL,
				hits INTEGER NOT NULL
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
		// The chat call has just stored or read the list, so its hour starts again now.
		sql.exec(
			`INSERT INTO lists (fingerprint, touch, seen_at, due_at, hits) VALUES (?, ?, ?, ?, 1)
			ON CONFLICT (fingerprint) DO UPDATE SET seen_at = excluded.seen_at, due_at = excluded.due_at, hits = hits + 1`,
			fingerprint,
			touch,
			now,
			now + TOUCH_EVERY_MS
		);
		const others = this.ranked( now ).filter( ( row ) => row.fingerprint !== fingerprint );
		for ( const row of others.slice( MAX_TRACKED - 1 ) ) {
			sql.exec( 'DELETE FROM lists WHERE fingerprint = ?', row.fingerprint );
		}
		if ( ( await this.ctx.storage.getAlarm() ) === null ) {
			await this.ctx.storage.setAlarm( now + TOUCH_EVERY_MS );
		}
	}

	/**
	 * Remembered lists, the ones to touch first. A list heard many times ranks above a newer one
	 * heard once, so that a single unusual request cannot take the place of the list sites use.
	 *
	 * @param {number} now Current time in milliseconds.
	 * @return {ListRow[]} All rows, best first.
	 */
	private ranked( now: number ): ListRow[] {
		return this.ctx.storage.sql
			.exec< ListRow >(
				'SELECT fingerprint, touch, seen_at, due_at FROM lists ORDER BY (seen_at > ?) DESC, hits DESC, seen_at DESC',
				now - DAY_MS
			)
			.toArray();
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
		// A list that missed its renewal, such as one that has just moved up the ranking, is left
		// for the next chat to store.
		const recent = this.ranked( now ).filter(
			( row ) => row.seen_at > now - RENEW_FOR_MS && row.due_at - TOUCH_EVERY_MS + STORED_MS > now
		);
		let next: number | null = null;
		let dropped = 0;
		for ( const row of recent.slice( 0, MAX_LISTS ) ) {
			let due = row.due_at;
			// A minute's grace, so a list added just before the alarm is not left past its hour.
			if ( due <= now + MINUTE_MS ) {
				const spend = this.spend( now );
				if ( spend.writes >= MAX_WRITES_PER_DAY || spend.units >= MONTHLY_BUDGET ) {
					// eslint-disable-next-line no-console
					console.warn( 'tool_list_keeper: over limit, not touching today', { writes: spend.writes, units: Math.round( spend.units ) } );
					return ( Math.floor( now / DAY_MS ) + 1 ) * DAY_MS;
				}
				const result = await this.touch( row );
				if ( result === 'drop' ) {
					sql.exec( 'DELETE FROM lists WHERE fingerprint = ?', row.fingerprint );
					dropped++;
					continue;
				}
				due = now + ( result === 'retry' ? RETRY_MS : TOUCH_EVERY_MS );
				sql.exec( 'UPDATE lists SET due_at = ? WHERE fingerprint = ?', due, row.fingerprint );
			}
			next = next === null ? due : Math.min( next, due );
		}
		// A list that moves up after a drop still needs the alarm.
		return next ?? ( recent.length > dropped ? now + TOUCH_EVERY_MS : null );
	}

	/**
	 * One touch, counted against the day's and month's limits.
	 *
	 * @param {ListRow} row List to renew.
	 * @return {Promise<'done'|'retry'|'drop'>} What to do with the row.
	 */
	private async touch( row: ListRow ): Promise< 'done' | 'retry' | 'drop' > {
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
				signal: AbortSignal.timeout( TOUCH_TIMEOUT_MS ),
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

/** Read and JSON-parse `config:models` from KV. Empty when absent; throws on a parse error. */
async function readModelsConfigKv( env: Env ): Promise< Record< string, unknown > > {
	const raw = await env.USAGE_KV.get( 'config:models' );
	return raw ? ( JSON.parse( raw ) as Record< string, unknown > ) : {};
}

/**
 * Whether KV turns keeping off. An entry that cannot be read counts as off, as for `strict_tools`.
 *
 * @param {Env} env Worker environment.
 * @return {Promise<boolean>} True when nothing may be kept.
 */
async function switchedOff( env: Env ): Promise< boolean > {
	try {
		const config = await readModelsConfigKv( env );
		return ! keepSwitchOn( config.keep_tools_ready );
	} catch {
		return true;
	}
}
