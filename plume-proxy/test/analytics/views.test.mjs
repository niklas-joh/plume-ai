// Static checks on the BigQuery views (no Google auth in CI; the real SQL check is
// `load.mjs views --dry-run`). Enforces rules R1 to R3 and the dedupe key.
import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { EVENTS, payloadColumns } from '../../analytics/columns.mjs';
import { VIEWS_DIR, main, parseRequires, viewFiles, viewName } from '../../analytics/load.mjs';

const files = viewFiles();
const read = ( f ) => fs.readFileSync( path.join( VIEWS_DIR, f ), 'utf8' );
/** SQL without `--` comments (keeps line structure). */
const code = ( sql ) => sql.replace( /--.*$/gm, '' );
const BASE_TABLES = [ 'events', 'proxy_requests' ];

describe( 'views', () => {
	it( 'has the ten planned views, applied with events_unique first', () => {
		expect( files.map( viewName ) ).toEqual( [
			'events_unique',
			'install_sites',
			'funnel_daily',
			'feature_usage',
			'byok_failures',
			'retention_cohorts',
			'feature_value',
			'site_monthly',
			'acquisition_sources',
			'acquisition',
		] );
		expect( files[ 0 ] ).toBe( '00_events_unique.sql' );
	} );

	describe.each( files )( '%s', ( file ) => {
		const sql = read( file );
		const body = code( sql );
		const name = viewName( file );
		const refs = [ ...sql.matchAll( /`([^`]+)`/g ) ].map( ( m ) => m[ 1 ] );
		const requires = parseRequires( sql );

		it( 'starts (after the header comments) with CREATE OR REPLACE VIEW of its own name', () => {
			const first = sql.split( '\n' ).find( ( l ) => l.trim() !== '' && ! l.trim().startsWith( '--' ) );
			expect( first ).toBe( `CREATE OR REPLACE VIEW \`{{PROJECT}}.plume_product.${ name }\` AS` );
			expect( body.match( /CREATE OR REPLACE VIEW/g ) ).toHaveLength( 1 );
			expect( body ).not.toMatch( /;\s*\S/ );
		} );

		it( 'uses only the {{PROJECT}} placeholder and fully qualified references', () => {
			for ( const p of sql.match( /\{\{[^}]*\}\}/g ) ?? [] ) {
				expect( p ).toBe( '{{PROJECT}}' );
			}
			for ( const r of refs ) {
				expect( r ).toMatch( /^\{\{PROJECT\}\}\.[a-z0-9_]+\.[a-z0-9_]+\*?$/ );
			}
			const ctes = [ ...body.matchAll( /(?:WITH|,)\s*([a-z_][a-z0-9_]*)\s+AS\s*\(/gi ) ].map( ( m ) => m[ 1 ] );
			for ( const m of body.matchAll( /\b(?:FROM|JOIN)\s+([A-Za-z_][A-Za-z0-9_]*)/gi ) ) {
				const target = m[ 1 ];
				if ( /^UNNEST$/i.test( target ) ) {
					continue;
				}
				expect( ctes, `${ target } must be a CTE or a fully qualified table` ).toContain( target );
			}
		} );

		it( 'declares -- requires: for every table or view it reads', () => {
			const reads = refs.filter( ( r ) => r !== `{{PROJECT}}.plume_product.${ name }` ).map( ( r ) => r.replace( '{{PROJECT}}.', '' ) );
			expect( [ ...new Set( reads ) ].sort() ).toEqual( [ ...new Set( requires ) ].sort() );
		} );

		it( 'only requires plume_product objects that exist before it in apply order', () => {
			const earlier = files.slice( 0, files.indexOf( file ) ).map( viewName );
			for ( const r of requires.filter( ( x ) => x.startsWith( 'plume_product.' ) ) ) {
				const obj = r.split( '.' )[ 1 ];
				expect( [ ...BASE_TABLES, ...earlier ] ).toContain( obj );
			}
		} );

		it( 'R2: only events_unique reads the raw events table', () => {
			const readsRaw = refs.includes( '{{PROJECT}}.plume_product.events' );
			expect( readsRaw ).toBe( name === 'events_unique' );
		} );

		it( 'R3: no COUNT(*) or COUNT(1) over events or proxy requests', () => {
			if ( /events_unique|proxy_requests/.test( body ) ) {
				expect( body ).not.toMatch( /COUNT\s*\(\s*(\*|1)\s*\)/i );
			}
		} );

		it( 'R1: plugin events are never combined with site-keyed data', () => {
			const readsEvents = /plume_product\.events(_unique)?`/.test( body );
			if ( readsEvents ) {
				expect( body ).not.toMatch( /plume_product\.install_sites`/ );
				if ( name === 'feature_value' ) {
					// The only view that reads both, stacked with UNION ALL and never joined.
					expect( body ).not.toMatch( /\bJOIN\b/i );
				} else {
					expect( body ).not.toMatch( /plume_product\.proxy_requests`/ );
				}
			}
			if ( name === 'install_sites' ) {
				// References no table at all: the only reference is its own name.
				expect( refs ).toEqual( [ '{{PROJECT}}.plume_product.install_sites' ] );
			}
		} );

		it( 'GA4 wildcard reads only daily tables and declares the requirement', () => {
			if ( body.includes( 'analytics_534483561.events_*' ) ) {
				expect( body ).toContain( "REGEXP_CONTAINS(_TABLE_SUFFIX, r'^\\d{8}$')" );
				expect( requires ).toContain( 'analytics_534483561.events_*' );
				// Aggregate only: user_pseudo_id is never a plain output column.
				expect( body ).not.toMatch( /^\s*user_pseudo_id\s*(,|AS\b|$)/m );
			}
		} );
	} );

	it( 'install_sites is an empty, typed, deprecated view', () => {
		const sql = read( '05_install_sites.sql' );
		expect( sql ).toContain( 'LIMIT 0' );
		expect( sql ).toContain( 'CAST(NULL AS INT64) AS site_keys_reported' );
		expect( parseRequires( sql ) ).toEqual( [] );
	} );

	it( 'events_unique masks site_key as NULL', () => {
		const sql = code( read( '00_events_unique.sql' ) );
		expect( sql ).toContain( 'CAST(NULL AS STRING) AS site_key' );
		expect( sql ).toMatch( /\* EXCEPT \([^)]*\bsite_key\b[^)]*\)/ );
	} );

	it( 'funnel_daily keeps linked_installs as CAST(0 AS INT64)', () => {
		expect( code( read( '10_funnel_daily.sql' ) ) ).toContain( 'CAST(0 AS INT64) AS linked_installs' );
	} );

	it( 'site_monthly keeps typed NULL plugin columns', () => {
		const sql = code( read( '55_site_monthly.sql' ) );
		expect( sql ).toContain( 'CAST(NULL AS INT64) AS installs' );
		for ( const col of [ 'plugin_ai_requests', 'byok_requests', 'byok_failures', 'ollama_requests', 'upgrade_clicks' ] ) {
			expect( sql ).toContain( `CAST(NULL AS FLOAT64) AS ${ col }` );
		}
		expect( sql ).toContain( 'CAST(NULL AS STRING) AS latest_tier' );
		expect( sql ).toContain( 'FALSE AS has_plugin_statistics' );
		expect( sql ).toContain( 'TRUE AS has_managed_statistics' );
	} );

	it( 'funnel_daily derives managed-service use from plugin events, not proxy_requests', () => {
		const sql = read( '10_funnel_daily.sql' );
		expect( sql ).toContain( "LOGICAL_OR(event = 'ai_request' AND route = 'proxy') AS used_managed_service" );
		expect( code( sql ) ).not.toContain( 'proxy_requests' );
	} );

	it( 'feature_usage reads the surface from origin, only for ai_request rows', () => {
		const sql = code( read( '20_feature_usage.sql' ) );
		expect( sql ).toMatch( /^\s*origin AS surface,$/m );
		expect( sql ).toContain( "WHERE event = 'ai_request'" );
		expect( sql ).toContain( 'GROUP BY 1, 2, 3, 4, 5, 6, 7' );
	} );

	it( 'site_monthly keeps typed NULL revenue placeholders', () => {
		const sql = read( '55_site_monthly.sql' );
		expect( sql ).toContain( 'CAST(NULL AS NUMERIC) AS revenue' );
		expect( sql ).toContain( 'CAST(NULL AS INT64) AS orders' );
	} );

	it( 'events_unique dedupe key equals every payload column of events', () => {
		const sql = read( '00_events_unique.sql' );
		const block = /-- dedupe-key:start([\s\S]*?)-- dedupe-key:end/.exec( sql )[ 1 ];
		const cols = block
			.split( ',' )
			.map( ( c ) => c.trim() )
			.filter( Boolean );
		expect( cols ).toEqual( payloadColumns( EVENTS ) );
	} );
} );

describe( 'load.mjs views', () => {
	/**
	 * @param {string[]} missing Requirements that do not exist.
	 * @return {import('vitest').Mock} bq fake.
	 */
	const fakeBq = ( missing ) =>
		vi.fn( ( args ) => {
			if ( args[ 0 ] === 'show' ) {
				const ref = args.at( -1 );
				return missing.includes( ref ) ? { status: 2, stdout: '', stderr: `Not found: ${ ref }` } : { status: 0, stdout: '{}', stderr: '' };
			}
			if ( args[ 0 ] === 'ls' ) {
				const ok = ! missing.includes( 'analytics_534483561.events_*' );
				const list = ok ? [ { tableReference: { tableId: 'events_intraday_20261121' } }, { tableReference: { tableId: 'events_20261119' } } ] : [ { tableReference: { tableId: 'events_intraday_20261121' } } ];
				return { status: 0, stdout: JSON.stringify( list ), stderr: '' };
			}
			return { status: 0, stdout: '', stderr: '' };
		} );

	it( 'applies every view in order, SQL on stdin with the project substituted', () => {
		const bq = fakeBq( [] );
		const lines = [];
		expect( main( [ 'views' ], { GCP_PROJECT: 'my-project-1' }, { bq, log: ( l ) => lines.push( l ) } ) ).toBe( 0 );
		const queries = bq.mock.calls.filter( ( c ) => c[ 0 ][ 0 ] === 'query' );
		expect( queries ).toHaveLength( files.length );
		expect( queries[ 0 ][ 1 ].input ).toContain( 'CREATE OR REPLACE VIEW `my-project-1.plume_product.events_unique`' );
		expect( queries.every( ( q ) => ! q[ 0 ].includes( '--dry_run' ) && ! q[ 1 ].input.includes( '{{' ) ) ).toBe( true );
		expect( lines ).toContain( 'events_unique: applied' );
	} );

	it( 'skips views whose requirements are missing (Search Console, fresh dataset on a dry run)', () => {
		const bq = fakeBq( [ 'searchconsole.searchdata_site_impression', 'plume_product.events' ] );
		const lines = [];
		expect( main( [ 'views', '--dry-run' ], {}, { bq, log: ( l ) => lines.push( l ) } ) ).toBe( 0 );
		expect( lines ).toContain( '::warning::Skipped view acquisition: searchconsole.searchdata_site_impression does not exist yet.' );
		expect( lines ).toContain( '::notice::Skipped view events_unique: plume_product.events does not exist yet.' );
		expect( lines ).toContain( 'acquisition_sources: dry run OK' );
		const queries = bq.mock.calls.filter( ( c ) => c[ 0 ][ 0 ] === 'query' );
		expect( queries.every( ( q ) => q[ 0 ].includes( '--dry_run' ) ) ).toBe( true );
	} );

	it( 'treats a GA4 dataset with only intraday tables as missing', () => {
		const bq = fakeBq( [ 'analytics_534483561.events_*' ] );
		const lines = [];
		main( [ 'views' ], {}, { bq, log: ( l ) => lines.push( l ) } );
		expect( lines.some( ( l ) => /Skipped view acquisition_sources/.test( l ) ) ).toBe( true );
	} );
} );
