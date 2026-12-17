// Contract between the Worker's Analytics Engine slot layouts and the BigQuery export.
// Adding a slot to src/metrics.ts or src/events.ts without exporting it fails here.
import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BLOB, DOUBLE } from '../../src/metrics';
import { EVENT_BLOB, EVENT_DOUBLE } from '../../src/events';
import {
	ALLOWED_AE_DATASETS,
	EVENTS,
	PARTITION_EXPIRATION_SECONDS,
	PROXY_REQUESTS,
	TABLES,
	bigQuerySchema,
	payloadColumns,
} from '../../analytics/columns.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );

/**
 * Expected slot columns derived mechanically from the Worker constants.
 *
 * @param {string} index1  Name of the index column.
 * @param {Record<string, number>} blobs   Blob constant map.
 * @param {Record<string, number>} doubles Double constant map.
 * @return {Array<{name: string, slot: string, type: string}>} Columns.
 */
function expected( index1, blobs, doubles ) {
	const byPos = ( map, prefix, type ) =>
		Object.entries( map )
			.sort( ( a, b ) => a[ 1 ] - b[ 1 ] )
			.map( ( [ key, pos ] ) => ( { name: key.toLowerCase(), slot: `${ prefix }${ pos + 1 }`, type } ) );
	return [
		{ name: index1, slot: 'index1', type: 'STRING' },
		...byPos( blobs, 'blob', 'STRING' ),
		...byPos( doubles, 'double', 'INT64' ),
	];
}

/**
 * Slot columns in slot order (index, blobs, doubles), whatever their column order.
 * Slots added after the first export are columns at the end of the table, so the
 * mapping is compared here and the column order is locked separately below.
 *
 * @param {Array<{name: string, slot: string, type: string}>} cols Columns.
 * @return {Array<{name: string, slot: string, type: string}>} Sorted copy.
 */
function bySlot( cols ) {
	const rank = ( slot ) => {
		const [ , kind, n ] = /^(index|blob|double)(\d+)$/.exec( slot );
		return { index: 0, blob: 100, double: 200 }[ kind ] + Number( n );
	};
	return [ ...cols ].sort( ( a, b ) => rank( a.slot ) - rank( b.slot ) );
}

describe( 'columns contract', () => {
	it( 'proxy_requests mirrors BLOB / DOUBLE in metrics.ts exactly', () => {
		expect( bySlot( PROXY_REQUESTS.slots ) ).toEqual( expected( 'site_key', BLOB, DOUBLE ) );
	} );

	it( 'events mirrors EVENT_BLOB / EVENT_DOUBLE in events.ts exactly', () => {
		expect( bySlot( EVENTS.slots ) ).toEqual( expected( 'install_id', EVENT_BLOB, EVENT_DOUBLE ) );
	} );

	it( 'appends the upstream_error_type, country and lane slots after the doubles, in that order', () => {
		expect( PROXY_REQUESTS.slots.slice( -3 ) ).toEqual( [
			{ name: 'upstream_error_type', slot: 'blob11', type: 'STRING' },
			{ name: 'country', slot: 'blob12', type: 'STRING' },
			{ name: 'lane', slot: 'blob13', type: 'STRING' },
		] );
	} );

	it( 'keeps the retired site_key slot as blob19', () => {
		expect( EVENTS.slots.find( ( s ) => s.name === 'site_key' ) ).toEqual( { name: 'site_key', slot: 'blob19', type: 'STRING' } );
	} );

	it( 'uses no slot or column name twice', () => {
		for ( const def of TABLES ) {
			const slots = def.slots.map( ( s ) => s.slot );
			const names = bigQuerySchema( def ).map( ( f ) => f.name );
			expect( new Set( slots ).size ).toBe( slots.length );
			expect( new Set( names ).size ).toBe( names.length );
		}
	} );

	it( 'locks the column order (append-only)', () => {
		expect( bigQuerySchema( PROXY_REQUESTS ).map( ( f ) => f.name ) ).toEqual( [
			'request_at', 'request_date', '_sample_interval', 'loaded_at',
			'site_key', 'event', 'feature', 'provider', 'model', 'tier', 'outcome', 'error_code', 'site_ref',
			'requested_provider', 'http_status', 'latency_ms', 'upstream_ms', 'credits_charged', 'credits_used_after',
			'credit_limit', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'tool_calls', 'is_new',
			'surface', 'upstream_error_type', 'country', 'lane',
		] );
		expect( bigQuerySchema( EVENTS ).map( ( f ) => f.name ) ).toEqual( [
			'received_at', 'received_date', '_sample_interval', 'loaded_at',
			'install_id', 'event', 'plugin_version', 'feature', 'provider', 'model', 'route', 'outcome', 'error_code',
			'first_error_code', 'turn_id', 'origin', 'detail', 'plan', 'tier', 'providers', 'wp_version', 'php_version',
			'locale', 'site_key', 'client_ts', 'schema_version', 'http_status', 'latency_ms', 'input_tokens',
			'output_tokens', 'image_count', 'attempts', 'days_since_activation', 'days_since_last_ai',
		] );
	} );

	it( 'has a REQUIRED DATE partition column, REQUIRED meta columns and NULLABLE slots', () => {
		for ( const def of TABLES ) {
			const schema = bigQuerySchema( def );
			expect( schema.find( ( f ) => f.name === def.dateColumn ) ).toEqual( { name: def.dateColumn, type: 'DATE', mode: 'REQUIRED' } );
			expect( schema.find( ( f ) => f.name === '_sample_interval' ) ).toEqual( { name: '_sample_interval', type: 'FLOAT64', mode: 'REQUIRED' } );
			expect( schema.find( ( f ) => f.name === def.timeColumn )?.type ).toBe( 'TIMESTAMP' );
			expect( schema.slice( 4 ).every( ( f ) => f.mode === 'NULLABLE' ) ).toBe( true );
			expect( def.clustering.every( ( c ) => schema.some( ( f ) => f.name === c ) ) ).toBe( true );
		}
		expect( payloadColumns( EVENTS ) ).toEqual( EVENTS.slots.map( ( s ) => s.name ) );
	} );

	it( 'keeps partitions for 730 days', () => {
		expect( PARTITION_EXPIRATION_SECONDS ).toBe( 63072000 );
	} );

	it( 'only allows the production datasets declared at the top level of wrangler.toml', () => {
		const toml = fs.readFileSync( path.join( here, '../../wrangler.toml' ), 'utf8' );
		const topLevel = [];
		let block = null;
		for ( const line of toml.split( '\n' ) ) {
			const header = /^\s*\[\[?([^\]]+)\]\]?\s*$/.exec( line );
			if ( header ) {
				block = header[ 1 ].trim();
				continue;
			}
			const ds = /^\s*dataset\s*=\s*"([^"]+)"/.exec( line );
			if ( ds && block === 'analytics_engine_datasets' ) {
				topLevel.push( ds[ 1 ] );
			}
		}
		expect( [ ...ALLOWED_AE_DATASETS ].sort() ).toEqual( topLevel.sort() );
		expect( ALLOWED_AE_DATASETS.some( ( d ) => d.endsWith( '_dev' ) ) ).toBe( false );
		expect( TABLES.map( ( t ) => t.aeDataset ).sort() ).toEqual( [ ...ALLOWED_AE_DATASETS ].sort() );
	} );
} );
