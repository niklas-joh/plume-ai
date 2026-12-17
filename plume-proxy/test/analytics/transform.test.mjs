import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { EVENTS, PROXY_REQUESTS } from '../../analytics/columns.mjs';
import { newStats, toBigQueryRow } from '../../analytics/transform.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const read = ( f ) =>
	fs
		.readFileSync( path.join( here, 'fixtures', f ), 'utf8' )
		.trim()
		.split( '\n' )
		.map( ( l ) => JSON.parse( l ) );
const events = read( 'ae-events.ndjson' );
const metrics = read( 'ae-metrics.ndjson' );
const ctx = () => ( { day: '2026-11-20', loadedAt: '2026-11-21T03:41:00.000Z', stats: newStats() } );

describe( 'toBigQueryRow', () => {
	it( 'writes ISO time and date columns, the sample interval and loaded_at', () => {
		const row = toBigQueryRow( EVENTS, events[ 0 ], ctx() );
		expect( row.received_at ).toBe( '2026-11-20T10:01:00.000Z' );
		expect( row.received_date ).toBe( '2026-11-20' );
		expect( row._sample_interval ).toBe( 1 );
		expect( row.loaded_at ).toBe( '2026-11-21T03:41:00.000Z' );
		expect( row.site_key ).toBe( 'example.com' );
		expect( row.schema_version ).toBe( 2 );
		expect( row.days_since_last_ai ).toBe( -1 );
	} );

	it( 'maps every slot and nothing else', () => {
		const row = toBigQueryRow( PROXY_REQUESTS, metrics[ 0 ], ctx() );
		expect( Object.keys( row ) ).toEqual( [ 'request_at', 'request_date', '_sample_interval', 'loaded_at', ...PROXY_REQUESTS.slots.map( ( s ) => s.name ) ] );
		expect( row.site_key ).toBe( 'example.com' );
		expect( row.credits_charged ).toBe( 3 );
		expect( row.surface ).toBe( 'editor_chat' );
	} );

	it( 'carries the lane: NULL for an interactive row, background for the lane', () => {
		expect( toBigQueryRow( PROXY_REQUESTS, metrics[ 0 ], ctx() ).lane ).toBeNull();
		const row = toBigQueryRow( PROXY_REQUESTS, { ...metrics[ 0 ], blob13: 'background' }, ctx() );
		expect( row.lane ).toBe( 'background' );
	} );

	it( 'turns empty strings into NULL', () => {
		const row = toBigQueryRow( PROXY_REQUESTS, metrics[ 1 ], ctx() );
		expect( row.site_key ).toBeNull();
		expect( row.feature ).toBeNull();
		expect( row.site_ref ).toBe( 'abcdef012345' );
		expect( row.surface ).toBeNull();
	} );

	it( 'stores a NULL site_key for a schema-2 heartbeat with an empty blob19', () => {
		const row = toBigQueryRow( EVENTS, { ...events[ 0 ], blob19: '' }, ctx() );
		expect( row.event ).toBe( 'heartbeat' );
		expect( row.schema_version ).toBe( 2 );
		expect( row.site_key ).toBeNull();
	} );

	it( 'parses quoted numbers', () => {
		const row = toBigQueryRow( EVENTS, events[ 1 ], ctx() );
		expect( row.schema_version ).toBe( 2 );
		expect( row.latency_ms ).toBe( 1234 );
	} );

	it( 'rounds non-integers and counts them; keeps the sample interval and updates stats', () => {
		const c = ctx();
		const row = toBigQueryRow( EVENTS, events[ 2 ], c );
		expect( row.latency_ms ).toBe( 13 );
		expect( row._sample_interval ).toBe( 4 );
		toBigQueryRow( EVENTS, events[ 0 ], c );
		expect( c.stats ).toEqual( { rows: 2, weightedRows: 5, sampledRows: 1, maxSampleInterval: 4, roundedValues: 1 } );
	} );

	it( 'throws on a row from another day', () => {
		expect( () => toBigQueryRow( EVENTS, events[ 0 ], { ...ctx(), day: '2026-11-19' } ) ).toThrow( /returned for 2026-11-19/ );
	} );

	it( 'throws on a missing slot (schema drift) without quoting values', () => {
		const { blob19, ...rest } = events[ 0 ];
		expect( blob19 ).toBe( 'example.com' );
		expect( () => toBigQueryRow( EVENTS, rest, ctx() ) ).toThrow( /blob19 missing/ );
	} );

	it( 'throws on a bad sample interval or a non-numeric double', () => {
		expect( () => toBigQueryRow( EVENTS, { ...events[ 0 ], _sample_interval: 0 }, ctx() ) ).toThrow( /_sample_interval/ );
		expect( () => toBigQueryRow( EVENTS, { ...events[ 0 ], double3: 'example.com' }, ctx() ) ).toThrow( /double3 is not a finite number/ );
		try {
			toBigQueryRow( EVENTS, { ...events[ 0 ], double3: 'example.com' }, ctx() );
		} catch ( e ) {
			expect( String( e ) ).not.toContain( 'example.com' );
		}
	} );

	it( 'ignores extra keys', () => {
		const row = toBigQueryRow( EVENTS, { ...events[ 0 ], blob20: 'x', extra: 1 }, ctx() );
		expect( row ).not.toHaveProperty( 'blob20' );
		expect( row ).not.toHaveProperty( 'extra' );
	} );
} );
