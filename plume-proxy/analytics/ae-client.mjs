// @ts-check
/**
 * Cloudflare Analytics Engine SQL API client for the export.
 *
 * Only the production datasets in ALLOWED_AE_DATASETS can be queried. Successful
 * response bodies (row data) and the token are never logged or put in errors.
 */

import { ALLOWED_AE_DATASETS } from './columns.mjs';
import { parseDay } from './dates.mjs';

/** @typedef {import('./columns.mjs').TableDef} TableDef */
/** @typedef {(ms: number) => Promise<void>} SleepFn */
/** @typedef {'unix'|'string'} TimeBounds */

export const DEFAULT_PAGE_SIZE = 10000;
export const REQUEST_TIMEOUT_MS = 60000;
/** Waits before the second and third attempt. */
export const RETRY_DELAYS_MS = Object.freeze( [ 2000, 8000 ] );
export const TIME_BOUNDS = Object.freeze( [ 'unix', 'string' ] );

const ERROR_BODY_CHARS = 300;
const SECONDS_PER_DAY = 86400;

/** @type {SleepFn} */
const defaultSleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

/**
 * Format one window bound for the WHERE clause.
 *
 * `unix` (default) passes integer seconds to `toDateTime()`, which is UTC. `string`
 * is the documented string form with an explicit UTC zone; switch to it with
 * ANALYTICS_AE_TIME_BOUNDS=string if Cloudflare rejects the integer form.
 *
 * @param {number}     sec   Unix seconds (integer).
 * @param {TimeBounds} style Bound style.
 * @return {string} SQL expression.
 */
function bound( sec, style ) {
	if ( style === 'string' ) {
		const text = new Date( sec * 1000 ).toISOString().slice( 0, 19 ).replace( 'T', ' ' );
		return `toDateTime('${ text }', 'Etc/UTC')`;
	}
	return `toDateTime(${ sec })`;
}

/**
 * Build the SQL for one time window. Columns come from `def.slots`, so the query
 * never selects an unmapped slot.
 *
 * @param {TableDef}   def      Table definition.
 * @param {number}     startSec Window start, inclusive (unix seconds).
 * @param {number}     endSec   Window end, exclusive (unix seconds).
 * @param {number}     limit    Row limit.
 * @param {TimeBounds} [style]  Bound style, default `unix`.
 * @return {string} SQL text.
 */
export function buildSql( def, startSec, endSec, limit, style = 'unix' ) {
	if ( ! ALLOWED_AE_DATASETS.includes( def.aeDataset ) ) {
		throw new Error( `Refusing to query dataset "${ def.aeDataset }": only ${ ALLOWED_AE_DATASETS.join( ', ' ) } are allowed.` );
	}
	for ( const n of [ startSec, endSec, limit ] ) {
		if ( ! Number.isSafeInteger( n ) || n < 0 ) {
			throw new Error( 'Window bounds and limit must be non-negative integers.' );
		}
	}
	if ( endSec <= startSec ) {
		throw new Error( 'Window end must be after its start.' );
	}
	if ( ! TIME_BOUNDS.includes( style ) ) {
		throw new Error( `Unknown time bound style "${ style }".` );
	}
	const columns = [ 'toUnixTimestamp(timestamp) AS ts', '_sample_interval', ...def.slots.map( ( s ) => s.slot ) ];
	return [
		`SELECT ${ columns.join( ', ' ) }`,
		`FROM ${ def.aeDataset }`,
		`WHERE timestamp >= ${ bound( startSec, style ) }`,
		`  AND timestamp < ${ bound( endSec, style ) }`,
		// Analytics Engine rejects ORDER BY on `timestamp` itself (HTTP 422, "unable to find
		// type of column") when only toUnixTimestamp(timestamp) is selected; the alias works.
		'ORDER BY ts',
		`LIMIT ${ limit }`,
		'FORMAT JSONEachRow',
	].join( '\n' );
}

/**
 * Parse a JSONEachRow body.
 *
 * @param {string} body Response body.
 * @return {Record<string, unknown>[]} Rows.
 */
export function parseJsonEachRow( body ) {
	/** @type {Record<string, unknown>[]} */
	const rows = [];
	for ( const line of body.split( '\n' ) ) {
		if ( line.trim() === '' ) {
			continue;
		}
		try {
			rows.push( JSON.parse( line ) );
		} catch {
			// Never quote the line: it is row data.
			throw new Error( `Analytics Engine returned a line that is not JSON (row ${ rows.length + 1 }).` );
		}
	}
	return rows;
}

/**
 * Run one SQL query, with retries on 429, 5xx and network errors.
 *
 * @param {Object}       args
 * @param {string}       args.accountId Cloudflare account ID.
 * @param {string}       args.token     Read-only Account Analytics token.
 * @param {string}       args.sql       SQL text.
 * @param {typeof fetch} [args.fetchImpl] Fetch implementation.
 * @param {SleepFn}      [args.sleep]     Sleep implementation.
 * @return {Promise<Record<string, unknown>[]>} Rows.
 */
export async function queryWindow( { accountId, token, sql, fetchImpl = globalThis.fetch, sleep = defaultSleep } ) {
	if ( ! /^[0-9a-f]{32}$/i.test( accountId ) ) {
		throw new Error( 'CLOUDFLARE_ACCOUNT_ID must be the 32-character account ID.' );
	}
	const url = `https://api.cloudflare.com/client/v4/accounts/${ accountId }/analytics_engine/sql`;
	const attempts = RETRY_DELAYS_MS.length + 1;
	/** @type {Error|null} */
	let lastError = null;

	for ( let attempt = 1; attempt <= attempts; attempt++ ) {
		if ( attempt > 1 ) {
			await sleep( RETRY_DELAYS_MS[ attempt - 2 ] );
		}
		/** @type {Response} */
		let res;
		try {
			res = await fetchImpl( url, {
				method: 'POST',
				headers: { Authorization: `Bearer ${ token }`, 'Content-Type': 'text/plain' },
				body: sql,
				signal: AbortSignal.timeout( REQUEST_TIMEOUT_MS ),
			} );
		} catch ( err ) {
			const name = err instanceof Error ? err.name : 'Error';
			lastError = new Error( `Analytics Engine request failed (${ name }), attempt ${ attempt } of ${ attempts }.` );
			continue;
		}
		const body = await res.text();
		if ( res.ok ) {
			return parseJsonEachRow( body );
		}
		// An error body, not data; truncated and stripped of the token just in case.
		const snippet = body.slice( 0, ERROR_BODY_CHARS ).split( token ).join( '[token]' );
		lastError = new Error( `Analytics Engine query failed with HTTP ${ res.status }: ${ snippet }` );
		if ( res.status !== 429 && res.status < 500 ) {
			throw lastError;
		}
	}
	throw lastError ?? new Error( 'Analytics Engine query failed.' );
}

/**
 * Fetch all rows of one UTC day, splitting the window in half while a response
 * hits the page size (no OFFSET paging: rows sharing a second have no stable order).
 *
 * @param {Object}       args
 * @param {TableDef}     args.def       Table definition.
 * @param {string}       args.day       Day, `YYYY-MM-DD`.
 * @param {string}       args.accountId Cloudflare account ID.
 * @param {string}       args.token     Token.
 * @param {typeof fetch} [args.fetchImpl] Fetch implementation.
 * @param {SleepFn}      [args.sleep]     Sleep implementation.
 * @param {number}       [args.pageSize]  Rows per response before splitting.
 * @param {TimeBounds}   [args.timeBounds] Bound style.
 * @return {Promise<Record<string, unknown>[]>} Rows in time order.
 */
export async function fetchDay( {
	def,
	day,
	accountId,
	token,
	fetchImpl,
	sleep,
	pageSize = DEFAULT_PAGE_SIZE,
	timeBounds = 'unix',
} ) {
	const startSec = parseDay( day, 'day' ) / 1000;

	/**
	 * @param {number} from Window start.
	 * @param {number} to   Window end.
	 * @return {Promise<Record<string, unknown>[]>} Rows.
	 */
	const window = async ( from, to ) => {
		const sql = buildSql( def, from, to, pageSize + 1, timeBounds );
		const rows = await queryWindow( { accountId, token, sql, fetchImpl, sleep } );
		if ( rows.length <= pageSize ) {
			return rows;
		}
		if ( to - from <= 1 ) {
			throw new Error( `More than ${ pageSize } rows in one second of ${ def.aeDataset } on ${ day }; the window cannot be split further.` );
		}
		const mid = from + Math.floor( ( to - from ) / 2 );
		return [ ...( await window( from, mid ) ), ...( await window( mid, to ) ) ];
	};

	return window( startSec, startSec + SECONDS_PER_DAY );
}
