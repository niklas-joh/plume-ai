import { describe, expect, it, vi } from 'vitest';
import { buildSql, fetchDay, parseJsonEachRow, queryWindow } from '../../analytics/ae-client.mjs';
import { EVENTS, PROXY_REQUESTS } from '../../analytics/columns.mjs';

const ACCOUNT = '0123456789abcdef0123456789abcdef';
const TOKEN = 'secret-token-value';
const DAY_START = Date.UTC( 2026, 10, 20 ) / 1000;
const noSleep = async () => {};

/**
 * @param {number} status HTTP status.
 * @param {string} body   Body.
 * @return {Response} Response.
 */
const res = ( status, body ) => new Response( body, { status } );

describe( 'buildSql', () => {
	it( 'selects exactly the mapped slots plus ts and _sample_interval', () => {
		const sql = buildSql( EVENTS, DAY_START, DAY_START + 86400, 10001 );
		const select = /^SELECT (.*)$/m.exec( sql )[ 1 ].split( ', ' );
		expect( select ).toEqual( [ 'toUnixTimestamp(timestamp) AS ts', '_sample_interval', ...EVENTS.slots.map( ( s ) => s.slot ) ] );
		expect( select ).toContain( 'blob19' );
		expect( select ).not.toContain( 'blob20' );
		expect( sql ).toContain( 'FROM plume_events\n' );
		expect( sql ).toContain( `timestamp >= toDateTime(${ DAY_START })` );
		expect( sql ).toContain( `timestamp < toDateTime(${ DAY_START + 86400 })` );
		expect( sql ).toContain( 'LIMIT 10001' );
		expect( sql.trim().endsWith( 'FORMAT JSONEachRow' ) ).toBe( true );
	} );

	it( 'orders by the selected ts alias, never by timestamp (Analytics Engine returns 422)', () => {
		for ( const style of [ 'unix', 'string' ] ) {
			const sql = buildSql( PROXY_REQUESTS, DAY_START, DAY_START + 86400, 5, style );
			expect( sql ).toContain( '\nORDER BY ts\n' );
			expect( sql ).not.toMatch( /ORDER BY[^\n]*timestamp/ );
		}
	} );

	it( 'supports the string bound form with an explicit UTC zone', () => {
		const sql = buildSql( PROXY_REQUESTS, DAY_START, DAY_START + 86400, 5, 'string' );
		expect( sql ).toContain( "timestamp >= toDateTime('2026-11-20 00:00:00', 'Etc/UTC')" );
		expect( sql ).toContain( "timestamp < toDateTime('2026-11-21 00:00:00', 'Etc/UTC')" );
		expect( sql ).toContain( 'FROM plume_metrics\n' );
	} );

	it( 'refuses dev and unknown datasets', () => {
		expect( () => buildSql( { ...EVENTS, aeDataset: 'plume_events_dev' }, 0, 1, 1 ) ).toThrow( /Refusing/ );
		expect( () => buildSql( { ...EVENTS, aeDataset: 'other; DROP' }, 0, 1, 1 ) ).toThrow( /Refusing/ );
	} );

	it( 'refuses non-integer bounds and bad styles', () => {
		expect( () => buildSql( EVENTS, 1.5, 10, 1 ) ).toThrow();
		expect( () => buildSql( EVENTS, 10, 10, 1 ) ).toThrow();
		expect( () => buildSql( EVENTS, 0, 10, 1, 'sql' ) ).toThrow();
	} );
} );

describe( 'parseJsonEachRow', () => {
	it( 'treats an empty body as zero rows and skips blank lines', () => {
		expect( parseJsonEachRow( '' ) ).toEqual( [] );
		expect( parseJsonEachRow( '{"a":1}\n\n{"a":2}\n' ) ).toEqual( [ { a: 1 }, { a: 2 } ] );
	} );

	it( 'never quotes a bad line in the error', () => {
		expect( () => parseJsonEachRow( 'example.com secret' ) ).toThrow( /row 1/ );
		try {
			parseJsonEachRow( 'example.com secret' );
		} catch ( e ) {
			expect( String( e ) ).not.toContain( 'example.com' );
		}
	} );
} );

describe( 'queryWindow', () => {
	it( 'POSTs the SQL with a Bearer token', async () => {
		const fetchImpl = vi.fn( async () => res( 200, '{"x":1}\n' ) );
		const rows = await queryWindow( { accountId: ACCOUNT, token: TOKEN, sql: 'SELECT 1', fetchImpl, sleep: noSleep } );
		expect( rows ).toEqual( [ { x: 1 } ] );
		const [ url, init ] = fetchImpl.mock.calls[ 0 ];
		expect( url ).toBe( `https://api.cloudflare.com/client/v4/accounts/${ ACCOUNT }/analytics_engine/sql` );
		expect( init.method ).toBe( 'POST' );
		expect( init.headers.Authorization ).toBe( `Bearer ${ TOKEN }` );
		expect( init.body ).toBe( 'SELECT 1' );
		expect( init.signal ).toBeInstanceOf( AbortSignal );
	} );

	it( 'retries 429 and 503, then succeeds', async () => {
		const fetchImpl = vi
			.fn()
			.mockResolvedValueOnce( res( 429, 'slow down' ) )
			.mockResolvedValueOnce( res( 503, 'unavailable' ) )
			.mockResolvedValueOnce( res( 200, '' ) );
		const sleep = vi.fn( noSleep );
		await expect( queryWindow( { accountId: ACCOUNT, token: TOKEN, sql: 'S', fetchImpl, sleep } ) ).resolves.toEqual( [] );
		expect( fetchImpl ).toHaveBeenCalledTimes( 3 );
		expect( sleep.mock.calls.map( ( c ) => c[ 0 ] ) ).toEqual( [ 2000, 8000 ] );
	} );

	it( 'retries network errors and gives up after 3 attempts', async () => {
		const fetchImpl = vi.fn( async () => {
			throw new TypeError( 'fetch failed' );
		} );
		await expect( queryWindow( { accountId: ACCOUNT, token: TOKEN, sql: 'S', fetchImpl, sleep: noSleep } ) ).rejects.toThrow( /attempt 3 of 3/ );
		expect( fetchImpl ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'fails at once on 403 with the status and a truncated body, never the token', async () => {
		const body = `denied for ${ TOKEN } ` + 'x'.repeat( 1000 );
		const fetchImpl = vi.fn( async () => res( 403, body ) );
		const err = await queryWindow( { accountId: ACCOUNT, token: TOKEN, sql: 'S', fetchImpl, sleep: noSleep } ).catch( ( e ) => e );
		expect( fetchImpl ).toHaveBeenCalledTimes( 1 );
		expect( err.message ).toContain( 'HTTP 403' );
		expect( err.message ).not.toContain( TOKEN );
		expect( err.message.length ).toBeLessThan( 400 );
	} );

	it( 'rejects a malformed account ID before calling out', async () => {
		const fetchImpl = vi.fn();
		await expect( queryWindow( { accountId: '../x', token: TOKEN, sql: 'S', fetchImpl } ) ).rejects.toThrow( /account ID/ );
		expect( fetchImpl ).not.toHaveBeenCalled();
	} );
} );

describe( 'fetchDay', () => {
	/**
	 * Fake Analytics Engine holding rows at the given unix seconds.
	 *
	 * @param {number[]} seconds Row times.
	 * @return {import('vitest').Mock} fetch mock.
	 */
	const fakeAe = ( seconds ) =>
		vi.fn( async ( _url, init ) => {
			const from = Number( /timestamp >= toDateTime\((\d+)\)/.exec( init.body )[ 1 ] );
			const to = Number( /timestamp < toDateTime\((\d+)\)/.exec( init.body )[ 1 ] );
			const limit = Number( /LIMIT (\d+)/.exec( init.body )[ 1 ] );
			const rows = seconds.filter( ( s ) => s >= from && s < to ).slice( 0, limit );
			return res( 200, rows.map( ( s ) => JSON.stringify( { ts: s } ) ).join( '\n' ) );
		} );

	it( 'bisects a window that returns pageSize + 1 rows and returns every row exactly once', async () => {
		const seconds = Array.from( { length: 25 }, ( _, i ) => DAY_START + i * 3001 );
		const fetchImpl = fakeAe( seconds );
		const rows = await fetchDay( { def: EVENTS, day: '2026-11-20', accountId: ACCOUNT, token: TOKEN, fetchImpl, sleep: noSleep, pageSize: 4 } );
		expect( rows.map( ( r ) => r.ts ) ).toEqual( seconds );
		expect( fetchImpl.mock.calls.length ).toBeGreaterThan( 1 );
	} );

	it( 'does one query when the day fits in a page', async () => {
		const fetchImpl = fakeAe( [ DAY_START + 5, DAY_START + 86399 ] );
		const rows = await fetchDay( { def: EVENTS, day: '2026-11-20', accountId: ACCOUNT, token: TOKEN, fetchImpl, sleep: noSleep } );
		expect( rows ).toHaveLength( 2 );
		expect( fetchImpl ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'returns zero rows for an empty body', async () => {
		const fetchImpl = vi.fn( async () => res( 200, '' ) );
		await expect( fetchDay( { def: EVENTS, day: '2026-11-20', accountId: ACCOUNT, token: TOKEN, fetchImpl } ) ).resolves.toEqual( [] );
	} );

	it( 'throws on a one-second window that is still over the limit', async () => {
		const fetchImpl = fakeAe( Array.from( { length: 5 }, () => DAY_START + 100 ) );
		await expect(
			fetchDay( { def: EVENTS, day: '2026-11-20', accountId: ACCOUNT, token: TOKEN, fetchImpl, sleep: noSleep, pageSize: 2 } )
		).rejects.toThrow( /cannot be split/ );
	} );
} );
