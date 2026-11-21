import { afterEach, describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { EVENTS, PROXY_REQUESTS, bigQuerySchema } from '../../analytics/columns.mjs';
import { BqError, extractJobId, runBq } from '../../analytics/bq.mjs';
import {
	compareSchema,
	isFirstRun,
	loadArgs,
	main,
	mkArgs,
	parsePartitionRows,
	planLoads,
	planTableUpdate,
	substituteProject,
} from '../../analytics/load.mjs';

const today = '2026-11-21';
const file = ( table, day, rows ) => ( { table, day, rows, path: rows ? `${ table }/${ day.replaceAll( '-', '' ) }.ndjson` : null } );
const part = ( table_name, partition_id, total_rows ) => ( { table_name, partition_id, total_rows } );

describe( 'planLoads', () => {
	it( 'loads a normal day into its partition', () => {
		const [ a ] = planLoads( { files: [ file( 'events', '2026-11-20', 5 ) ] }, [], today );
		expect( a ).toMatchObject( { action: 'load', partition: '20261120', existingRows: null, warning: null } );
		const args = loadArgs( a, '/tmp/s.json', '/tmp/f.ndjson' );
		expect( args ).toContain( '--replace' );
		expect( args ).toContain( 'plume_product.events$20261120' );
		expect( args ).toContain( '--source_format=NEWLINE_DELIMITED_JSON' );
		expect( args ).toContain( '--schema=/tmp/s.json' );
	} );

	it( 'skips a zero-row day and warns when a partition exists (never wipes history)', () => {
		const [ a, b ] = planLoads(
			{ files: [ file( 'events', '2026-11-20', 0 ), file( 'proxy_requests', '2026-11-20', 0 ) ] },
			[ part( 'events', '20261120', 9 ) ],
			today
		);
		expect( a.action ).toBe( 'skip_empty' );
		expect( a.warning ).toMatch( /holds 9/ );
		expect( b.action ).toBe( 'skip_empty' );
		expect( b.warning ).toBeNull();
	} );

	it( 'skips a shrinking day older than 7 days', () => {
		const [ a ] = planLoads( { files: [ file( 'proxy_requests', '2026-11-10', 3 ) ] }, [ part( 'proxy_requests', '20261110', 10 ) ], today );
		expect( a.action ).toBe( 'skip_shrink' );
		expect( a.warning ).toMatch( /3 rows would replace 10/ );
	} );

	it( 'accepts a shrinking day within the last 7 days, and growth on any day', () => {
		const actions = planLoads(
			{ files: [ file( 'events', '2026-11-15', 3 ), file( 'events', '2026-09-01', 12 ) ] },
			[ part( 'events', '20261115', 10 ), part( 'events', '20260901', 10 ) ],
			today
		);
		expect( actions.map( ( a ) => a.action ) ).toEqual( [ 'load', 'load' ] );
	} );

	it( 'derives the partition ID from the validated day and rejects unknown tables', () => {
		expect( () => planLoads( { files: [ file( 'events', '2026-02-30', 1 ) ] }, [], today ) ).toThrow();
		expect( () => planLoads( { files: [ file( 'users', '2026-11-20', 1 ) ] }, [], today ) ).toThrow( /Unknown table/ );
	} );
} );

describe( 'first run detection', () => {
	it( 'is a first run when neither table holds rows', () => {
		expect( isFirstRun( [] ) ).toBe( true );
		expect( isFirstRun( [ part( 'events', '20261120', 0 ) ] ) ).toBe( true );
		expect( isFirstRun( parsePartitionRows( '' ) ) ).toBe( true );
		expect( isFirstRun( parsePartitionRows( '[]' ) ) ).toBe( true );
	} );

	it( 'is not a first run once either table holds rows (bq returns strings)', () => {
		expect( isFirstRun( parsePartitionRows( '[{"table_name":"proxy_requests","partition_id":"20261120","total_rows":"4"}]' ) ) ).toBe( false );
	} );
} );

describe( 'table schema checks', () => {
	const live = ( def, n ) =>
		bigQuerySchema( def )
			.slice( 0, n )
			.map( ( f ) => ( { name: f.name, type: f.type.replace( 'INT64', 'INTEGER' ).replace( 'FLOAT64', 'FLOAT' ), mode: f.mode } ) );
	const info = ( def, fields, expirationMs = '63072000000', field = def.dateColumn ) => ( {
		schema: { fields },
		timePartitioning: { type: 'DAY', field, expirationMs },
	} );

	it( 'accepts an identical schema with legacy type names', () => {
		const full = bigQuerySchema( EVENTS ).length;
		expect( compareSchema( live( EVENTS, full ), bigQuerySchema( EVENTS ) ).action ).toBe( 'none' );
		expect( planTableUpdate( EVENTS, info( EVENTS, live( EVENTS, full ) ) ) ).toEqual( { schema: 'none', expiration: false, errors: [] } );
	} );

	it( 'updates when the live schema is a prefix (new slot appended)', () => {
		const full = bigQuerySchema( EVENTS ).length;
		expect( planTableUpdate( EVENTS, info( EVENTS, live( EVENTS, full - 1 ) ) ).schema ).toBe( 'update' );
	} );

	it( 'fails on a rename, reorder, type or mode change, or a removed column', () => {
		const fields = live( PROXY_REQUESTS, bigQuerySchema( PROXY_REQUESTS ).length );
		const renamed = fields.map( ( f, i ) => ( i === 5 ? { ...f, name: 'evt' } : f ) );
		const retyped = fields.map( ( f, i ) => ( i === 5 ? { ...f, type: 'INTEGER' } : f ) );
		const remoded = fields.map( ( f, i ) => ( i === 1 ? { ...f, mode: 'NULLABLE' } : f ) );
		const longer = [ ...fields, { name: 'extra', type: 'STRING', mode: 'NULLABLE' } ];
		for ( const f of [ renamed, retyped, remoded, longer ] ) {
			expect( planTableUpdate( PROXY_REQUESTS, info( PROXY_REQUESTS, f ) ).errors ).toHaveLength( 1 );
		}
	} );

	it( 'sets the 730-day partition expiration when it differs', () => {
		const fields = live( EVENTS, bigQuerySchema( EVENTS ).length );
		expect( planTableUpdate( EVENTS, info( EVENTS, fields, null ) ).expiration ).toBe( true );
		expect( planTableUpdate( EVENTS, info( EVENTS, fields, '5184000000' ) ).expiration ).toBe( true );
		expect( planTableUpdate( EVENTS, info( EVENTS, fields, '63072000000' ) ).expiration ).toBe( false );
	} );

	it( 'fails when the table is partitioned on another column', () => {
		const fields = live( EVENTS, bigQuerySchema( EVENTS ).length );
		expect( planTableUpdate( EVENTS, info( EVENTS, fields, '63072000000', 'received_at' ) ).errors[ 0 ] ).toMatch( /partitioned by received_date/ );
	} );

	it( 'creates tables with the partition field, 730-day expiration and clustering', () => {
		const args = mkArgs( EVENTS, '/tmp/events.schema.json' );
		expect( args ).toEqual(
			expect.arrayContaining( [
				'mk',
				'--table',
				'--time_partitioning_type=DAY',
				'--time_partitioning_field=received_date',
				'--time_partitioning_expiration=63072000',
				'--clustering_fields=event,install_id',
				'--schema=/tmp/events.schema.json',
				'plume_product.events',
			] )
		);
	} );
} );

describe( 'runBq', () => {
	it( 'passes an argument array with shell false and the global flags', () => {
		const spawn = vi.fn( () => ( { status: 0, stdout: 'ok', stderr: '' } ) );
		const r = runBq( [ 'show', 'plume_product.events' ], { spawn, env: { GCP_PROJECT: 'my-project-1' }, input: 'SQL' } );
		expect( r.stdout ).toBe( 'ok' );
		const [ cmd, args, opts ] = spawn.mock.calls[ 0 ];
		expect( cmd ).toBe( 'bq' );
		expect( Array.isArray( args ) ).toBe( true );
		expect( args.slice( 0, 4 ) ).toEqual( [ '--headless', '--quiet', '--project_id=my-project-1', '--location=EU' ] );
		expect( opts.shell ).toBe( false );
		expect( opts.input ).toBe( 'SQL' );
	} );

	it( 'never puts bq stderr in the error (public logs), only command, target, exit code and job ID', () => {
		const stderr =
			"BigQuery error in load operation: Error processing job 'gen-lang-client-0450123411:bqjob_r1a2b3_0000019a_1': Invalid value. Value: example.com";
		const spawn = vi.fn( () => ( { status: 2, stdout: '', stderr } ) );
		let err;
		try {
			runBq( [ 'load', 'x' ], { spawn, env: {}, target: 'events$20261120' } );
		} catch ( e ) {
			err = e;
		}
		expect( err ).toBeInstanceOf( BqError );
		expect( err.message ).not.toContain( 'example.com' );
		expect( err.message ).not.toContain( 'Invalid value' );
		expect( err.message ).toContain( 'bq load events$20261120 failed (exit 2)' );
		expect( err.message ).toContain( 'bq show -j gen-lang-client-0450123411:bqjob_r1a2b3_0000019a_1' );
	} );

	it( 'finds the job ID in stdout, where bq prints its own errors, and never prints stdout', () => {
		const stdout =
			"BigQuery error in load operation: Error processing job 'gen-lang-client-0450123411:bqjob_r4_0002': Invalid value. Value: example.com";
		const spawn = vi.fn( () => ( { status: 1, stdout, stderr: '' } ) );
		let err;
		try {
			runBq( [ 'load', 'x' ], { spawn, env: {}, target: 'events$20261120' } );
		} catch ( e ) {
			err = e;
		}
		expect( err.message ).not.toContain( 'example.com' );
		expect( err.message ).toContain( 'bq show -j gen-lang-client-0450123411:bqjob_r4_0002' );
		expect( () => runBq( [ 'load', 'x' ], { spawn, env: { ANALYTICS_BQ_VERBOSE: '1' } } ) ).toThrow( /example\.com/ );
	} );

	it( 'adds stderr only when ANALYTICS_BQ_VERBOSE=1 (private Cloud Shell runs)', () => {
		const spawn = vi.fn( () => ( { status: 1, stdout: '', stderr: 'Value: example.com' } ) );
		expect( () => runBq( [ 'query' ], { spawn, env: { ANALYTICS_BQ_VERBOSE: '1' } } ) ).toThrow( /example\.com/ );
		expect( () => runBq( [ 'query' ], { spawn, env: {} } ) ).toThrow( /ANALYTICS_BQ_VERBOSE=1/ );
	} );

	it( 'returns failures when allowFailure is set', () => {
		const spawn = vi.fn( () => ( { status: 1, stdout: '', stderr: 'Not found: Table' } ) );
		expect( runBq( [ 'show' ], { spawn, env: {}, allowFailure: true } ).status ).toBe( 1 );
	} );

	it( 'extracts bare job IDs too', () => {
		expect( extractJobId( 'Waiting on bqjob_r9_01 ... (0s) Current status: DONE' ) ).toBe( 'bqjob_r9_01' );
		expect( extractJobId( 'nothing here' ) ).toBeNull();
	} );

	it( 'refuses an invalid project ID in view SQL', () => {
		expect( () => substituteProject( 'x `{{PROJECT}}.a.b`', 'bad project' ) ).toThrow();
		expect( () => substituteProject( 'x {{OTHER}}', 'my-project-1' ) ).toThrow( /placeholder/ );
		expect( substituteProject( '`{{PROJECT}}.a.b`', 'my-project-1' ) ).toBe( '`my-project-1.a.b`' );
	} );
} );

describe( 'load.mjs main() with a fake bq', () => {
	const dirs = [];
	afterEach( () => {
		for ( const d of dirs.splice( 0 ) ) {
			fs.rmSync( d, { recursive: true, force: true } );
		}
	} );
	const tmp = () => {
		const d = fs.mkdtempSync( path.join( os.tmpdir(), 'plume-load-test-' ) );
		dirs.push( d );
		return d;
	};

	/**
	 * @param {Record<string, any>} tables  Existing tables by name (bq show JSON).
	 * @param {Array<object>}       partitions Partition rows.
	 * @return {import('vitest').Mock} bq fake.
	 */
	const fakeBq = ( tables, partitions = [] ) =>
		vi.fn( ( args ) => {
			if ( args[ 0 ] === 'show' ) {
				const ref = args[ args.length - 1 ];
				return tables[ ref ] ? { status: 0, stdout: JSON.stringify( tables[ ref ] ), stderr: '' } : { status: 2, stdout: '', stderr: `Not found: Table ${ ref }` };
			}
			if ( args[ 0 ] === 'query' && args.includes( '--format=json' ) ) {
				return { status: 0, stdout: JSON.stringify( partitions ), stderr: '' };
			}
			return { status: 0, stdout: '', stderr: '' };
		} );

	it( 'ensure creates missing tables and reports first_run=true', () => {
		const dir = tmp();
		const out = path.join( dir, 'out' );
		const bq = fakeBq( {} );
		const code = main( [ 'ensure' ], { RUNNER_TEMP: dir, GITHUB_OUTPUT: out }, { bq, log: () => {} } );
		expect( code ).toBe( 0 );
		expect( bq.mock.calls.filter( ( c ) => c[ 0 ][ 0 ] === 'mk' ) ).toHaveLength( 2 );
		expect( fs.readFileSync( out, 'utf8' ) ).toBe( 'first_run=true\n' );
	} );

	it( 'ensure --dry-run creates nothing but still detects the first run', () => {
		const dir = tmp();
		const out = path.join( dir, 'out' );
		const bq = fakeBq( {} );
		expect( main( [ 'ensure', '--dry-run' ], { RUNNER_TEMP: dir, GITHUB_OUTPUT: out }, { bq, log: () => {} } ) ).toBe( 0 );
		expect( bq.mock.calls.some( ( c ) => [ 'mk', 'update' ].includes( c[ 0 ][ 0 ] ) ) ).toBe( false );
		expect( fs.readFileSync( out, 'utf8' ) ).toBe( 'first_run=true\n' );
	} );

	it( 'ensure keeps first_run=true when the tables exist but hold no rows (a failed first run)', () => {
		const dir = tmp();
		const out = path.join( dir, 'out' );
		const show = ( def ) => ( {
			schema: { fields: bigQuerySchema( def ) },
			timePartitioning: { type: 'DAY', field: def.dateColumn, expirationMs: '63072000000' },
		} );
		const bq = fakeBq( { 'plume_product.events': show( EVENTS ), 'plume_product.proxy_requests': show( PROXY_REQUESTS ) } );
		expect( main( [ 'ensure' ], { RUNNER_TEMP: dir, GITHUB_OUTPUT: out }, { bq, log: () => {} } ) ).toBe( 0 );
		expect( bq.mock.calls.some( ( c ) => [ 'mk', 'update' ].includes( c[ 0 ][ 0 ] ) ) ).toBe( false );
		expect( fs.readFileSync( out, 'utf8' ) ).toBe( 'first_run=true\n' );
	} );

	it( 'ensure updates the expiration and reports first_run=false once rows exist', () => {
		const dir = tmp();
		const out = path.join( dir, 'out' );
		const show = ( def ) => ( { schema: { fields: bigQuerySchema( def ) }, timePartitioning: { type: 'DAY', field: def.dateColumn } } );
		const bq = fakeBq(
			{ 'plume_product.events': show( EVENTS ), 'plume_product.proxy_requests': show( PROXY_REQUESTS ) },
			[ { table_name: 'events', partition_id: '20261120', total_rows: '3' } ]
		);
		expect( main( [ 'ensure' ], { RUNNER_TEMP: dir, GITHUB_OUTPUT: out }, { bq, log: () => {} } ) ).toBe( 0 );
		const updates = bq.mock.calls.filter( ( c ) => c[ 0 ][ 0 ] === 'update' ).map( ( c ) => c[ 0 ][ 1 ] );
		expect( updates ).toEqual( [ '--time_partitioning_expiration=63072000', '--time_partitioning_expiration=63072000' ] );
		expect( fs.readFileSync( out, 'utf8' ) ).toBe( 'first_run=false\n' );
	} );

	it( 'ensure fails on a schema mismatch and changes nothing', () => {
		const dir = tmp();
		const fields = bigQuerySchema( EVENTS ).map( ( f, i ) => ( i === 6 ? { ...f, name: 'version' } : f ) );
		const bq = fakeBq( { 'plume_product.proxy_requests': { schema: { fields: bigQuerySchema( PROXY_REQUESTS ) }, timePartitioning: { field: 'request_date', expirationMs: '63072000000' } }, 'plume_product.events': { schema: { fields }, timePartitioning: { field: 'received_date', expirationMs: '63072000000' } } } );
		const lines = [];
		expect( main( [ 'ensure' ], { RUNNER_TEMP: dir }, { bq, log: ( l ) => lines.push( l ) } ) ).toBe( 1 );
		expect( lines.some( ( l ) => /^::error::events: column 7/.test( l ) ) ).toBe( true );
		expect( bq.mock.calls.some( ( c ) => [ 'mk', 'update' ].includes( c[ 0 ][ 0 ] ) ) ).toBe( false );
	} );

	it( 'load runs one bq load per non-empty day and writes a counts-only summary', () => {
		const dir = tmp();
		fs.mkdirSync( path.join( dir, 'events' ) );
		fs.writeFileSync( path.join( dir, 'events', '20261120.ndjson' ), '{"install_id":"11111111-2222-4333-8444-555555555551"}\n' );
		fs.writeFileSync(
			path.join( dir, 'manifest.json' ),
			JSON.stringify( { files: [ file( 'events', '2026-11-20', 1 ), file( 'events', '2026-11-19', 0 ), file( 'proxy_requests', '2026-11-20', 0 ) ] } )
		);
		const summary = path.join( dir, 'summary.md' );
		const bq = fakeBq( {} );
		const lines = [];
		const code = main( [ 'load', '--dir', dir ], { RUNNER_TEMP: dir, GITHUB_STEP_SUMMARY: summary }, { bq, log: ( l ) => lines.push( l ), now: () => new Date( '2026-11-21T04:00:00Z' ) } );
		expect( code ).toBe( 0 );
		const loads = bq.mock.calls.filter( ( c ) => c[ 0 ][ 0 ] === 'load' );
		expect( loads ).toHaveLength( 1 );
		expect( loads[ 0 ][ 0 ] ).toContain( 'plume_product.events$20261120' );
		expect( loads[ 0 ][ 0 ].at( -1 ) ).toBe( path.join( dir, 'events', '20261120.ndjson' ) );
		const text = fs.readFileSync( summary, 'utf8' ) + lines.join( '\n' );
		expect( text ).toContain( '| events | 2026-11-20 | 1 |' );
		expect( text ).not.toContain( '11111111-2222' );
	} );

	it( 'load refuses a manifest path outside the export directory', () => {
		const dir = tmp();
		fs.writeFileSync( path.join( dir, 'manifest.json' ), JSON.stringify( { files: [ { table: 'events', day: '2026-11-20', rows: 1, path: '../../etc/passwd' } ] } ) );
		const lines = [];
		expect( main( [ 'load', '--dir', dir ], { RUNNER_TEMP: dir }, { bq: fakeBq( {} ), log: ( l ) => lines.push( l ), now: () => new Date( '2026-11-21T04:00:00Z' ) } ) ).toBe( 1 );
		expect( lines.join( '\n' ) ).toMatch( /outside the export directory/ );
	} );

	it( 'rejects unknown commands and a load without --dir', () => {
		const log = vi.fn();
		expect( main( [ 'drop' ], {}, { bq: fakeBq( {} ), log } ) ).toBe( 1 );
		expect( main( [ 'load' ], {}, { bq: fakeBq( {} ), log } ) ).toBe( 1 );
		expect( main( [ '--help' ], {}, { bq: fakeBq( {} ), log } ) ).toBe( 0 );
	} );
} );
