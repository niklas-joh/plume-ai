#!/usr/bin/env node
// @ts-check
/* eslint-disable no-console -- CLI script: stdout carries workflow commands (::warning::) and counts. */
/**
 * Load side of the Analytics Engine export: BigQuery tables, partition loads and views.
 *
 *   node plume-proxy/analytics/load.mjs ensure [--dry-run]
 *   node plume-proxy/analytics/load.mjs load --dir <dir>
 *   node plume-proxy/analytics/load.mjs views [--dry-run]
 *
 * Talks to BigQuery only through the `bq` CLI (see bq.mjs). The dataset
 * `plume_product` is created once by the owner (docs/analytics-setup.md).
 * Logs and the step summary carry counts only, never row content.
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { parseArgs } from 'node:util';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { BQ_DATASET, PARTITION_EXPIRATION_SECONDS, TABLES, bigQuerySchema } from './columns.mjs';
import { BqError, DEFAULT_PROJECT, failureMessage, isNotFound, runBq } from './bq.mjs';
import { formatDay, parseDay } from './dates.mjs';

/** @typedef {import('./columns.mjs').TableDef} TableDef */
/** @typedef {import('./columns.mjs').SchemaField} SchemaField */
/** @typedef {import('./bq.mjs').BqResult} BqResult */
/** @typedef {import('./bq.mjs').BqOptions} BqOptions */
/** @typedef {(args: string[], opts?: BqOptions) => BqResult} BqFn */
/** @typedef {{ table: string, day: string, rows: number, path: string|null }} ManifestFile */
/** @typedef {{ table_name: string, partition_id: string, total_rows: number }} PartitionRow */
/**
 * @typedef {{ action: 'load'|'skip_empty'|'skip_shrink', table: string, day: string,
 *             partition: string, rows: number, existingRows: number|null,
 *             path: string|null, warning: string|null }} LoadAction
 */

export const VIEWS_DIR = path.join( path.dirname( fileURLToPath( import.meta.url ) ), 'views' );
/** A day older than this may not be replaced by fewer rows (R6). */
export const SHRINK_GUARD_DAYS = 7;
const DAY_MS = 24 * 60 * 60 * 1000;

const HELP = `Usage: node plume-proxy/analytics/load.mjs <command> [options]

Commands:
  ensure [--dry-run]   Create or check the BigQuery tables; prints first_run to $GITHUB_OUTPUT.
                       With --dry-run nothing is created or changed.
  load --dir <dir>     Load the NDJSON files listed in <dir>/manifest.json, one partition per day.
  views [--dry-run]    Apply views/*.sql in file order (--dry-run only validates them).

Environment: GCP_PROJECT (default ${ DEFAULT_PROJECT }), RUNNER_TEMP, GITHUB_OUTPUT,
GITHUB_STEP_SUMMARY, ANALYTICS_BQ_VERBOSE=1 (print bq errors; private runs only).`;

// ---------------------------------------------------------------------------
// Pure helpers (unit tested without bq)
// ---------------------------------------------------------------------------

/**
 * BigQuery reports legacy type names; map standard names onto them.
 *
 * @param {string} type Type name.
 * @return {string} Canonical name.
 */
export function normaliseType( type ) {
	/** @type {Record<string, string>} */
	const map = { INT64: 'INTEGER', FLOAT64: 'FLOAT', BOOL: 'BOOLEAN', STRUCT: 'RECORD' };
	const upper = String( type ).toUpperCase();
	return map[ upper ] ?? upper;
}

/**
 * Compare a live table schema with the checked-in definition (append-only rule).
 *
 * @param {Array<{name: string, type: string, mode?: string}>} live     Live fields.
 * @param {SchemaField[]}                                      expected Expected fields.
 * @return {{ action: 'none'|'update'|'fail', reason: string }} What to do.
 */
export function compareSchema( live, expected ) {
	if ( live.length > expected.length ) {
		return { action: 'fail', reason: 'the live table has more columns than the definition (columns are never removed)' };
	}
	for ( let i = 0; i < live.length; i++ ) {
		const l = live[ i ];
		const e = expected[ i ];
		const sameMode = ( l.mode ?? 'NULLABLE' ).toUpperCase() === e.mode;
		if ( l.name !== e.name || normaliseType( l.type ) !== normaliseType( e.type ) || ! sameMode ) {
			return {
				action: 'fail',
				reason: `column ${ i + 1 } is ${ l.name } in BigQuery but ${ e.name } in the definition (rename, reorder or type change is not allowed)`,
			};
		}
	}
	if ( live.length < expected.length ) {
		return { action: 'update', reason: `adds ${ expected.length - live.length } column(s)` };
	}
	return { action: 'none', reason: '' };
}

/**
 * Decide what `ensure` must change on an existing table.
 *
 * @param {TableDef} def  Table definition.
 * @param {any}      info Parsed `bq show --format=json` output.
 * @return {{ schema: 'none'|'update', expiration: boolean, errors: string[] }} Plan.
 */
export function planTableUpdate( def, info ) {
	/** @type {string[]} */
	const errors = [];
	const fields = info?.schema?.fields ?? [];
	const cmp = compareSchema( fields, bigQuerySchema( def ) );
	if ( cmp.action === 'fail' ) {
		errors.push( `${ def.table }: ${ cmp.reason }.` );
	}
	const tp = info?.timePartitioning;
	if ( ! tp || tp.field !== def.dateColumn ) {
		errors.push( `${ def.table }: must be partitioned by ${ def.dateColumn }.` );
	}
	const expirationMs = String( PARTITION_EXPIRATION_SECONDS * 1000 );
	return {
		schema: cmp.action === 'update' ? 'update' : 'none',
		expiration: !! tp && String( tp.expirationMs ?? '' ) !== expirationMs,
		errors,
	};
}

/**
 * `bq mk` arguments for a new table.
 *
 * @param {TableDef} def        Table definition.
 * @param {string}   schemaPath Generated schema file.
 * @return {string[]} Arguments.
 */
export function mkArgs( def, schemaPath ) {
	return [
		'mk',
		'--table',
		'--time_partitioning_type=DAY',
		`--time_partitioning_field=${ def.dateColumn }`,
		`--time_partitioning_expiration=${ PARTITION_EXPIRATION_SECONDS }`,
		`--clustering_fields=${ def.clustering.join( ',' ) }`,
		`--schema=${ schemaPath }`,
		`--description=${ def.description }`,
		`${ BQ_DATASET }.${ def.table }`,
	];
}

/**
 * Parse `bq query --format=json` output of the partitions query.
 *
 * @param {string} stdout bq output.
 * @return {PartitionRow[]} Rows.
 */
export function parsePartitionRows( stdout ) {
	const text = stdout.trim();
	if ( text === '' ) {
		return [];
	}
	const data = JSON.parse( text );
	if ( ! Array.isArray( data ) ) {
		throw new Error( 'Unexpected partitions query output.' );
	}
	return data.map( ( r ) => ( {
		table_name: String( r.table_name ),
		partition_id: String( r.partition_id ),
		total_rows: Number( r.total_rows ?? 0 ),
	} ) );
}

/**
 * The first real run is when neither table holds any rows yet (not "ensure created
 * a table in this run"), so a failed first run still backfills next time.
 *
 * @param {PartitionRow[]} rows Partition rows.
 * @return {boolean} First run.
 */
export function isFirstRun( rows ) {
	const names = TABLES.map( ( t ) => t.table );
	return ! rows.some( ( r ) => names.includes( r.table_name ) && r.total_rows > 0 );
}

/**
 * Partition ID for a day.
 *
 * @param {string} day `YYYY-MM-DD` (validated).
 * @return {string} `YYYYMMDD`.
 */
export function partitionId( day ) {
	parseDay( day, 'day' );
	return day.replaceAll( '-', '' );
}

/**
 * Decide, per manifest file, whether to load (R6: never make history smaller by accident).
 *
 * @param {{ files: ManifestFile[] }} manifest Export manifest.
 * @param {PartitionRow[]}            existing Existing partitions.
 * @param {string}                    today    Current UTC day.
 * @return {LoadAction[]} One action per file.
 */
export function planLoads( manifest, existing, today ) {
	const known = new Set( TABLES.map( ( t ) => t.table ) );
	/** @type {Map<string, number>} */
	const sizes = new Map();
	for ( const r of existing ) {
		sizes.set( `${ r.table_name }:${ r.partition_id }`, r.total_rows );
	}
	const todayMs = parseDay( today, 'today' );

	return manifest.files.map( ( f ) => {
		if ( ! known.has( f.table ) ) {
			throw new Error( `Unknown table "${ f.table }" in the manifest.` );
		}
		const partition = partitionId( f.day );
		const existingRows = sizes.has( `${ f.table }:${ partition }` ) ? /** @type {number} */ ( sizes.get( `${ f.table }:${ partition }` ) ) : null;
		const base = { table: f.table, day: f.day, partition, rows: f.rows, existingRows, path: f.path };

		if ( f.rows === 0 || ! f.path ) {
			return {
				...base,
				action: /** @type {const} */ ( 'skip_empty' ),
				warning: existingRows ? `${ f.table } ${ f.day }: Analytics Engine returned no rows but BigQuery holds ${ existingRows }; kept.` : null,
			};
		}
		const ageDays = Math.round( ( todayMs - parseDay( f.day, 'day' ) ) / DAY_MS );
		if ( existingRows !== null && f.rows < existingRows && ageDays > SHRINK_GUARD_DAYS ) {
			return {
				...base,
				action: /** @type {const} */ ( 'skip_shrink' ),
				warning: `${ f.table } ${ f.day }: ${ f.rows } rows would replace ${ existingRows }; kept the larger copy (to force it, see docs/analytics-setup.md).`,
			};
		}
		return { ...base, action: /** @type {const} */ ( 'load' ), warning: null };
	} );
}

/**
 * `bq load` arguments for one day.
 *
 * @param {LoadAction} a          Load action.
 * @param {string}     schemaPath Generated schema file.
 * @param {string}     filePath   NDJSON file.
 * @return {string[]} Arguments.
 */
export function loadArgs( a, schemaPath, filePath ) {
	return [
		'load',
		'--source_format=NEWLINE_DELIMITED_JSON',
		'--replace',
		`--schema=${ schemaPath }`,
		`${ BQ_DATASET }.${ a.table }$${ a.partition }`,
		filePath,
	];
}

/**
 * Validate a Google Cloud project ID and substitute it into a view.
 *
 * @param {string} sql     View SQL with `{{PROJECT}}` placeholders.
 * @param {string} project Project ID.
 * @return {string} SQL.
 */
export function substituteProject( sql, project ) {
	if ( ! /^[a-z][a-z0-9-]{4,28}[a-z0-9]$/.test( project ) ) {
		throw new Error( 'GCP_PROJECT is not a valid project ID.' );
	}
	const out = sql.replaceAll( '{{PROJECT}}', project );
	if ( out.includes( '{{' ) ) {
		throw new Error( 'Unknown placeholder left in view SQL.' );
	}
	return out;
}

/**
 * `-- requires: <dataset>.<table>` header lines.
 *
 * @param {string} sql View SQL.
 * @return {string[]} Requirements, in file order.
 */
export function parseRequires( sql ) {
	return [ ...sql.matchAll( /^--\s*requires:\s*([A-Za-z0-9_]+\.[A-Za-z0-9_]+\*?)\s*$/gm ) ].map( ( m ) => m[ 1 ] );
}

/**
 * View name from a file name such as `10_funnel_daily.sql`.
 *
 * @param {string} file File name.
 * @return {string} View name.
 */
export function viewName( file ) {
	return path.basename( file, '.sql' ).replace( /^\d+_/, '' );
}

/**
 * View files in apply order.
 *
 * @param {string} [dir] Directory.
 * @return {string[]} File names.
 */
export function viewFiles( dir = VIEWS_DIR ) {
	return fs
		.readdirSync( dir )
		.filter( ( f ) => /^\d+_[a-z0-9_]+\.sql$/.test( f ) )
		.sort();
}

// ---------------------------------------------------------------------------
// Commands
// ---------------------------------------------------------------------------

/**
 * Throw the safe error for a failed call made with allowFailure.
 *
 * @param {string}                           command bq command.
 * @param {string}                           target  Target.
 * @param {BqResult}                         res     Result.
 * @param {Record<string, string|undefined>} env     Environment.
 * @return {never} Always throws.
 */
function raise( command, target, res, env ) {
	throw new BqError( failureMessage( command, target, res, env.ANALYTICS_BQ_VERBOSE === '1' ), res );
}

/**
 * Write the generated schema for every table to a temporary directory.
 *
 * @param {Record<string, string|undefined>} env Environment.
 * @return {Record<string, string>} Table name to schema path.
 */
function writeSchemas( env ) {
	const base = env.RUNNER_TEMP || os.tmpdir();
	const dir = fs.mkdtempSync( path.join( base, 'plume-analytics-schema-' ) );
	/** @type {Record<string, string>} */
	const paths = {};
	for ( const def of TABLES ) {
		paths[ def.table ] = path.join( dir, `${ def.table }.schema.json` );
		fs.writeFileSync( paths[ def.table ], JSON.stringify( bigQuerySchema( def ), null, 2 ) + '\n' );
	}
	return paths;
}

/**
 * Query the existing partition sizes of both tables.
 *
 * @param {BqFn}   bq      bq runner.
 * @param {string} project Project ID.
 * @return {PartitionRow[]} Rows.
 */
function existingPartitions( bq, project ) {
	const names = TABLES.map( ( t ) => `'${ t.table }'` ).join( ', ' );
	const sql = `SELECT table_name, partition_id, total_rows FROM \`${ project }.${ BQ_DATASET }.INFORMATION_SCHEMA.PARTITIONS\` WHERE table_name IN (${ names })`;
	const res = bq( [ 'query', '--use_legacy_sql=false', '--format=json', '--max_rows=100000' ], { input: sql, target: 'INFORMATION_SCHEMA.PARTITIONS' } );
	return parsePartitionRows( res.stdout );
}

/**
 * @param {BqFn}                             bq     bq runner.
 * @param {boolean}                          dryRun Change nothing.
 * @param {Record<string, string|undefined>} env    Environment.
 * @param {(line: string) => void}           log    Logger.
 * @return {number} Exit code.
 */
function cmdEnsure( bq, dryRun, env, log ) {
	const project = env.GCP_PROJECT || DEFAULT_PROJECT;
	const schemas = writeSchemas( env );
	for ( const def of TABLES ) {
		const ref = `${ BQ_DATASET }.${ def.table }`;
		const show = bq( [ 'show', '--format=json', ref ], { allowFailure: true, target: ref } );
		if ( show.status !== 0 ) {
			if ( ! isNotFound( show ) ) {
				raise( 'show', ref, show, env );
			}
			if ( dryRun ) {
				log( `::notice::${ ref } does not exist yet; the first real run creates it.` );
				continue;
			}
			bq( mkArgs( def, schemas[ def.table ] ), { target: ref } );
			log( `Created ${ ref } (partitions expire after ${ PARTITION_EXPIRATION_SECONDS / 86400 } days).` );
			continue;
		}
		const plan = planTableUpdate( def, JSON.parse( show.stdout ) );
		if ( plan.errors.length > 0 ) {
			for ( const e of plan.errors ) {
				log( `::error::${ e }` );
			}
			return 1;
		}
		if ( plan.schema === 'update' ) {
			if ( dryRun ) {
				log( `::notice::${ ref } would get new columns.` );
			} else {
				bq( [ 'update', `--schema=${ schemas[ def.table ] }`, ref ], { target: ref } );
				log( `Added new columns to ${ ref }.` );
			}
		}
		if ( plan.expiration ) {
			if ( dryRun ) {
				log( `::notice::${ ref } would get its partition expiration set to ${ PARTITION_EXPIRATION_SECONDS } seconds.` );
			} else {
				bq( [ 'update', `--time_partitioning_expiration=${ PARTITION_EXPIRATION_SECONDS }`, ref ], { target: ref } );
				log( `Set partition expiration on ${ ref }.` );
			}
		}
		log( `${ ref } OK.` );
	}

	const firstRun = isFirstRun( existingPartitions( bq, project ) );
	log( `first_run=${ firstRun }` );
	if ( env.GITHUB_OUTPUT ) {
		fs.appendFileSync( env.GITHUB_OUTPUT, `first_run=${ firstRun }\n` );
	}
	return 0;
}

/**
 * @param {BqFn}                             bq   bq runner.
 * @param {string}                           dir  Export directory.
 * @param {Record<string, string|undefined>} env  Environment.
 * @param {(line: string) => void}           log  Logger.
 * @param {Date}                             now  Current time.
 * @return {number} Exit code.
 */
function cmdLoad( bq, dir, env, log, now ) {
	const project = env.GCP_PROJECT || DEFAULT_PROJECT;
	const manifest = JSON.parse( fs.readFileSync( path.join( dir, 'manifest.json' ), 'utf8' ) );
	const actions = planLoads( manifest, existingPartitions( bq, project ), formatDay( now.getTime() ) );
	const schemas = writeSchemas( env );
	const resolvedDir = path.resolve( dir );

	for ( const a of actions ) {
		if ( a.warning ) {
			log( `::warning::${ a.warning }` );
		}
		if ( a.action !== 'load' || ! a.path ) {
			continue;
		}
		const file = path.resolve( resolvedDir, a.path );
		if ( ! file.startsWith( resolvedDir + path.sep ) ) {
			throw new Error( 'Manifest path points outside the export directory.' );
		}
		bq( loadArgs( a, schemas[ a.table ], file ), { target: `${ a.table }$${ a.partition }` } );
	}

	const lines = [
		'| Table | Day | Rows | Rows before | Action |',
		'|---|---|---:|---:|---|',
		...actions.map( ( a ) => `| ${ a.table } | ${ a.day } | ${ a.rows } | ${ a.existingRows ?? '' } | ${ a.action } |` ),
	];
	for ( const a of actions ) {
		log( `${ a.table } ${ a.day }: ${ a.action } (${ a.rows } rows, before ${ a.existingRows ?? 'none' })` );
	}
	if ( env.GITHUB_STEP_SUMMARY ) {
		fs.appendFileSync( env.GITHUB_STEP_SUMMARY, `### Analytics export\n\n${ lines.join( '\n' ) }\n` );
	}
	return 0;
}

/**
 * Check whether one `-- requires:` entry exists.
 *
 * @param {BqFn}   bq  bq runner.
 * @param {string} req `dataset.table` or `dataset.prefix*`.
 * @param {Record<string, string|undefined>} env Environment.
 * @return {boolean} Exists.
 */
function requirementExists( bq, req, env ) {
	const [ dataset, table ] = req.split( '.' );
	if ( table.endsWith( '*' ) ) {
		const res = bq( [ 'ls', '--format=json', '--max_results=10000', dataset ], { allowFailure: true, target: dataset } );
		if ( res.status !== 0 ) {
			if ( isNotFound( res ) ) {
				return false;
			}
			raise( 'ls', dataset, res, env );
		}
		const prefix = table.slice( 0, -1 );
		const re = new RegExp( `^${ prefix.replace( /[^A-Za-z0-9_]/g, '' ) }\\d{8}$` );
		const list = res.stdout.trim() === '' ? [] : JSON.parse( res.stdout );
		return list.some( ( /** @type {any} */ t ) => re.test( t?.tableReference?.tableId ?? '' ) );
	}
	const res = bq( [ 'show', '--format=json', req ], { allowFailure: true, target: req } );
	if ( res.status === 0 ) {
		return true;
	}
	if ( ! isNotFound( res ) ) {
		raise( 'show', req, res, env );
	}
	return false;
}

/**
 * @param {BqFn}                             bq     bq runner.
 * @param {boolean}                          dryRun Validate only.
 * @param {Record<string, string|undefined>} env    Environment.
 * @param {(line: string) => void}           log    Logger.
 * @param {string}                           dir    Views directory.
 * @return {number} Exit code.
 */
function cmdViews( bq, dryRun, env, log, dir ) {
	const project = env.GCP_PROJECT || DEFAULT_PROJECT;
	for ( const file of viewFiles( dir ) ) {
		const name = viewName( file );
		const raw = fs.readFileSync( path.join( dir, file ), 'utf8' );
		const sql = substituteProject( raw, project );
		const missing = parseRequires( raw ).filter( ( req ) => ! requirementExists( bq, req, env ) );
		if ( missing.length > 0 ) {
			const internal = missing.every( ( m ) => m.startsWith( `${ BQ_DATASET }.` ) );
			const kind = dryRun && internal ? 'notice' : 'warning';
			log( `::${ kind }::Skipped view ${ name }: ${ missing.join( ', ' ) } does not exist yet.` );
			continue;
		}
		bq( [ 'query', '--use_legacy_sql=false', ...( dryRun ? [ '--dry_run' ] : [] ) ], { input: sql, target: file } );
		log( `${ name }: ${ dryRun ? 'dry run OK' : 'applied' }` );
	}
	return 0;
}

/**
 * @typedef {{
 *   bq?: BqFn,
 *   log?: (line: string) => void,
 *   now?: () => Date,
 *   viewsDir?: string,
 * }} LoadDeps
 */

/**
 * Run a load.mjs command.
 *
 * @param {string[]}                         argv Arguments after the script name.
 * @param {Record<string, string|undefined>} env  Environment.
 * @param {LoadDeps}                         [deps] Injected dependencies (tests).
 * @return {number} Exit code.
 */
export function main( argv, env, deps = {} ) {
	const log = deps.log ?? ( ( line ) => console.log( line ) );
	const bq = deps.bq ?? ( ( args, opts = {} ) => runBq( args, { ...opts, env } ) );
	const now = deps.now ?? ( () => new Date() );

	let parsed;
	try {
		parsed = parseArgs( {
			args: argv,
			options: {
				'dry-run': { type: 'boolean' },
				dir: { type: 'string' },
				help: { type: 'boolean' },
			},
			strict: true,
			allowPositionals: true,
		} );
	} catch ( err ) {
		log( `::error::${ err instanceof Error ? err.message : String( err ) }` );
		return 1;
	}
	const { values, positionals } = parsed;
	const command = positionals[ 0 ];
	if ( values.help || ! command ) {
		log( HELP );
		return values.help ? 0 : 1;
	}
	if ( positionals.length > 1 ) {
		log( '::error::Only one command is allowed.' );
		return 1;
	}
	const dryRun = values[ 'dry-run' ] === true;

	try {
		switch ( command ) {
			case 'ensure':
				return cmdEnsure( bq, dryRun, env, log );
			case 'load':
				if ( ! values.dir ) {
					log( '::error::load needs --dir <dir>.' );
					return 1;
				}
				if ( dryRun ) {
					log( '::error::load has no --dry-run; skip the step instead.' );
					return 1;
				}
				return cmdLoad( bq, values.dir, env, log, now() );
			case 'views':
				return cmdViews( bq, dryRun, env, log, deps.viewsDir ?? VIEWS_DIR );
			default:
				log( `::error::Unknown command "${ command }".` );
				return 1;
		}
	} catch ( err ) {
		log( `::error::${ err instanceof Error ? err.message : String( err ) }` );
		return 1;
	}
}

if ( process.argv[ 1 ] && import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	process.exitCode = main( process.argv.slice( 2 ), process.env );
}
