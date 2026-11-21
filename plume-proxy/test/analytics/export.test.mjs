import { afterEach, describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { main } from '../../analytics/export.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const fixture = ( f ) => fs.readFileSync( path.join( here, 'fixtures', f ), 'utf8' );
const env = {
	CLOUDFLARE_ANALYTICS_TOKEN: 'secret-token-value',
	CLOUDFLARE_ACCOUNT_ID: '0123456789abcdef0123456789abcdef',
	ANALYTICS_EARLIEST_DATE: '2026-01-01',
};
const now = () => new Date( '2026-11-21T03:41:00Z' );
const NOV_20 = Date.UTC( 2026, 10, 20 ) / 1000;

/** Fake Analytics Engine: fixture rows on 2026-11-20 only. */
const fetchImpl = vi.fn( async ( _url, init ) => {
	const from = Number( /toDateTime\((\d+)\)/.exec( init.body )[ 1 ] );
	if ( from !== NOV_20 ) {
		return new Response( '', { status: 200 } );
	}
	const file = init.body.includes( 'FROM plume_events' ) ? 'ae-events.ndjson' : 'ae-metrics.ndjson';
	return new Response( fixture( file ), { status: 200 } );
} );

const dirs = [];
const tmp = () => {
	const d = fs.mkdtempSync( path.join( os.tmpdir(), 'plume-export-test-' ) );
	dirs.push( d );
	return d;
};
afterEach( () => {
	for ( const d of dirs.splice( 0 ) ) {
		fs.rmSync( d, { recursive: true, force: true } );
	}
} );

describe( 'export main()', () => {
	it( 'writes files only for non-empty days and a manifest with counts', async () => {
		const out = tmp();
		const lines = [];
		const code = await main( [ '--out', out ], env, { fetchImpl, now, log: ( l ) => lines.push( l ), sleep: async () => {} } );
		expect( code ).toBe( 0 );

		const manifest = JSON.parse( fs.readFileSync( path.join( out, 'manifest.json' ), 'utf8' ) );
		expect( manifest.range ).toEqual( { start: '2026-11-18', end: '2026-11-20' } );
		expect( manifest.firstRun ).toBe( false );
		expect( manifest.files ).toHaveLength( 6 );
		const ev = manifest.files.find( ( f ) => f.table === 'events' && f.day === '2026-11-20' );
		expect( ev ).toMatchObject( { rows: 3, weightedRows: 6, sampledRows: 1, maxSampleInterval: 4, roundedValues: 1, path: path.join( 'events', '20261120.ndjson' ) } );
		const empty = manifest.files.find( ( f ) => f.table === 'events' && f.day === '2026-11-19' );
		expect( empty ).toMatchObject( { rows: 0, path: null } );

		expect( fs.readdirSync( path.join( out, 'events' ) ) ).toEqual( [ '20261120.ndjson' ] );
		expect( fs.readdirSync( path.join( out, 'proxy_requests' ) ) ).toEqual( [ '20261120.ndjson' ] );
		const written = fs.readFileSync( path.join( out, 'events', '20261120.ndjson' ), 'utf8' ).trim().split( '\n' ).map( ( l ) => JSON.parse( l ) );
		expect( written[ 0 ].received_date ).toBe( '2026-11-20' );

		expect( lines.some( ( l ) => l.startsWith( '::warning::' ) && /sampled/.test( l ) ) ).toBe( true );
		expect( lines.some( ( l ) => l.startsWith( '::warning::' ) && /rounded/.test( l ) ) ).toBe( true );
		expect( lines ).toContain( 'events 2026-11-20: 3 rows (weighted 6)' );
	} );

	it( 'never logs row content or the token', async () => {
		const lines = [];
		await main( [ '--out', tmp() ], env, { fetchImpl, now, log: ( l ) => lines.push( l ), sleep: async () => {} } );
		const all = lines.join( '\n' );
		expect( all ).not.toContain( '11111111-2222-4333-8444' );
		expect( all ).not.toContain( 'example.com' );
		expect( all ).not.toContain( 'secret-token-value' );
	} );

	it( 'reads the range from the environment, including the first-run switch', async () => {
		const out = tmp();
		const code = await main( [ '--out', out ], { ...env, ANALYTICS_FIRST_RUN: 'true', ANALYTICS_EARLIEST_DATE: '2026-11-10' }, { fetchImpl, now, log: () => {} } );
		expect( code ).toBe( 0 );
		const manifest = JSON.parse( fs.readFileSync( path.join( out, 'manifest.json' ), 'utf8' ) );
		expect( manifest.range ).toEqual( { start: '2026-11-10', end: '2026-11-20' } );
		expect( manifest.firstRun ).toBe( true );
	} );

	it( 'exits 1 when credentials are missing', async () => {
		const lines = [];
		expect( await main( [ '--out', tmp() ], { ANALYTICS_EARLIEST_DATE: '2026-01-01' }, { fetchImpl, now, log: ( l ) => lines.push( l ) } ) ).toBe( 1 );
		expect( lines[ 0 ] ).toMatch( /^::error::CLOUDFLARE_ANALYTICS_TOKEN/ );
	} );

	it( 'exits 1 when the earliest date is missing or an input is invalid', async () => {
		const log = vi.fn();
		const { ANALYTICS_EARLIEST_DATE, ...noEarliest } = env;
		expect( ANALYTICS_EARLIEST_DATE ).toBeTruthy();
		expect( await main( [ '--out', tmp() ], noEarliest, { fetchImpl, now, log } ) ).toBe( 1 );
		expect( await main( [ '--out', tmp() ], { ...env, ANALYTICS_BACKFILL_DAYS: '1; rm -rf /' }, { fetchImpl, now, log } ) ).toBe( 1 );
		expect( await main( [ '--out', tmp() ], { ...env, ANALYTICS_END_DATE: '2026-11-21' }, { fetchImpl, now, log } ) ).toBe( 1 );
		expect( await main( [ '--out', tmp() ], { ...env, ANALYTICS_AE_TIME_BOUNDS: 'other' }, { fetchImpl, now, log } ) ).toBe( 1 );
		expect( await main( [ '--out', tmp(), '--unknown' ], env, { fetchImpl, now, log } ) ).toBe( 1 );
	} );

	it( 'prints help', async () => {
		const lines = [];
		expect( await main( [ '--help' ], {}, { log: ( l ) => lines.push( l ) } ) ).toBe( 0 );
		expect( lines[ 0 ] ).toMatch( /^Usage:/ );
	} );
} );
