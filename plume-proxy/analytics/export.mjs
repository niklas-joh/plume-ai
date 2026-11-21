#!/usr/bin/env node
// @ts-check
/* eslint-disable no-console -- CLI script: stdout carries workflow commands (::notice::) and counts. */
/**
 * Export the production Analytics Engine datasets to NDJSON, one file per table and day.
 *
 *   node plume-proxy/analytics/export.mjs --out <dir> [--end YYYY-MM-DD] [--days N]
 *        [--first-run] [--earliest YYYY-MM-DD]
 *
 * Every option can also come from the environment (the workflow passes inputs only
 * this way): ANALYTICS_END_DATE, ANALYTICS_BACKFILL_DAYS, ANALYTICS_FIRST_RUN=true,
 * ANALYTICS_EARLIEST_DATE (required), ANALYTICS_AE_TIME_BOUNDS=unix|string.
 * Credentials: CLOUDFLARE_ANALYTICS_TOKEN, CLOUDFLARE_ACCOUNT_ID.
 *
 * Output: <out>/<table>/<YYYYMMDD>.ndjson (only for days with rows) and <out>/manifest.json.
 * Logs carry counts only, never row content.
 */

import fs from 'node:fs';
import path from 'node:path';
import { parseArgs } from 'node:util';
import { pathToFileURL } from 'node:url';
import { TABLES } from './columns.mjs';
import { resolveRange } from './dates.mjs';
import { fetchDay, TIME_BOUNDS } from './ae-client.mjs';
import { newStats, toBigQueryRow } from './transform.mjs';

const HELP = `Usage: node plume-proxy/analytics/export.mjs --out <dir> [options]

Copies plume_metrics and plume_events (production only) from Cloudflare Analytics
Engine to NDJSON files plus manifest.json.

Options (each also readable from the environment variable in brackets):
  --out <dir>             Output directory (required)
  --end <YYYY-MM-DD>      Last UTC day to copy, before today [ANALYTICS_END_DATE]; default yesterday
  --days <N>              Days to copy, 1 to 90 [ANALYTICS_BACKFILL_DAYS]; default 3, or 90 on a first run
  --first-run             Copy 90 days unless --days is given [ANALYTICS_FIRST_RUN=true]
  --earliest <YYYY-MM-DD> Never copy days before this one [ANALYTICS_EARLIEST_DATE]; required
  --time-bounds <style>   unix (default) or string [ANALYTICS_AE_TIME_BOUNDS]
  --help                  Show this help

Credentials: CLOUDFLARE_ANALYTICS_TOKEN, CLOUDFLARE_ACCOUNT_ID.`;

/**
 * @typedef {{
 *   fetchImpl?: typeof fetch,
 *   sleep?: (ms: number) => Promise<void>,
 *   now?: () => Date,
 *   log?: (line: string) => void,
 *   pageSize?: number,
 * }} ExportDeps
 */

/**
 * @typedef {{ table: string, day: string, rows: number, weightedRows: number,
 *             sampledRows: number, maxSampleInterval: number, roundedValues: number,
 *             path: string|null }} ManifestFile
 */

/**
 * Pick a flag value, falling back to an environment variable.
 *
 * @param {string|boolean|Array<string|boolean>|undefined} flag Parsed flag.
 * @param {string|undefined}         env  Environment value.
 * @return {string} Value or ''.
 */
function pick( flag, env ) {
	if ( typeof flag === 'string' ) {
		return flag.trim();
	}
	return ( env ?? '' ).trim();
}

/**
 * Run the export.
 *
 * @param {string[]}                           argv Arguments after the script name.
 * @param {Record<string, string|undefined>}   env  Environment.
 * @param {ExportDeps}                         [deps] Injected dependencies (tests).
 * @return {Promise<number>} Exit code.
 */
export async function main( argv, env, deps = {} ) {
	const log = deps.log ?? ( ( line ) => console.log( line ) );
	const now = deps.now ?? ( () => new Date() );

	const options = /** @type {const} */ ( {
		out: { type: 'string' },
		end: { type: 'string' },
		days: { type: 'string' },
		'first-run': { type: 'boolean' },
		earliest: { type: 'string' },
		'time-bounds': { type: 'string' },
		help: { type: 'boolean' },
	} );
	let values;
	try {
		( { values } = parseArgs( { args: argv, options, strict: true, allowPositionals: false } ) );
	} catch ( err ) {
		log( `::error::${ err instanceof Error ? err.message : String( err ) }` );
		return 1;
	}
	if ( values.help ) {
		log( HELP );
		return 0;
	}

	const out = pick( values.out, undefined );
	const token = ( env.CLOUDFLARE_ANALYTICS_TOKEN ?? '' ).trim();
	const accountId = ( env.CLOUDFLARE_ACCOUNT_ID ?? '' ).trim();
	if ( ! out ) {
		log( '::error::--out <dir> is required.' );
		return 1;
	}
	if ( ! token || ! accountId ) {
		log( '::error::CLOUDFLARE_ANALYTICS_TOKEN and CLOUDFLARE_ACCOUNT_ID must be set (see docs/analytics-setup.md).' );
		return 1;
	}
	const timeBounds = pick( values[ 'time-bounds' ], env.ANALYTICS_AE_TIME_BOUNDS ) || 'unix';
	if ( ! TIME_BOUNDS.includes( timeBounds ) ) {
		log( '::error::ANALYTICS_AE_TIME_BOUNDS must be "unix" or "string".' );
		return 1;
	}
	const firstRun = values[ 'first-run' ] === true || pick( undefined, env.ANALYTICS_FIRST_RUN ) === 'true';

	let range;
	try {
		range = resolveRange( {
			today: now(),
			endInput: pick( values.end, env.ANALYTICS_END_DATE ),
			daysInput: pick( values.days, env.ANALYTICS_BACKFILL_DAYS ),
			firstRun,
			earliest: pick( values.earliest, env.ANALYTICS_EARLIEST_DATE ),
		} );
	} catch ( err ) {
		log( `::error::${ err instanceof Error ? err.message : String( err ) }` );
		return 1;
	}
	for ( const notice of range.notices ) {
		log( `::notice::${ notice }` );
	}
	log( `Copying ${ range.days.length } day(s)${ range.start ? `: ${ range.start } to ${ range.end }` : '' }${ firstRun ? ' (first run)' : '' }.` );

	const loadedAt = now().toISOString();
	fs.mkdirSync( out, { recursive: true } );
	/** @type {ManifestFile[]} */
	const files = [];
	let sampledTotal = 0;
	let roundedTotal = 0;

	try {
		for ( const def of TABLES ) {
			for ( const day of range.days ) {
				const aeRows = await fetchDay( {
					def,
					day,
					accountId,
					token,
					fetchImpl: deps.fetchImpl,
					sleep: deps.sleep,
					pageSize: deps.pageSize,
					timeBounds: /** @type {import('./ae-client.mjs').TimeBounds} */ ( timeBounds ),
				} );
				const stats = newStats();
				const lines = aeRows.map( ( r ) => JSON.stringify( toBigQueryRow( def, r, { day, loadedAt, stats } ) ) );
				/** @type {string|null} */
				let rel = null;
				if ( lines.length > 0 ) {
					rel = path.join( def.table, `${ day.replaceAll( '-', '' ) }.ndjson` );
					fs.mkdirSync( path.join( out, def.table ), { recursive: true } );
					fs.writeFileSync( path.join( out, rel ), lines.join( '\n' ) + '\n' );
				}
				files.push( { table: def.table, day, ...stats, path: rel } );
				sampledTotal += stats.sampledRows;
				roundedTotal += stats.roundedValues;
				log( `${ def.table } ${ day }: ${ stats.rows } rows (weighted ${ stats.weightedRows })` );
			}
		}
	} catch ( err ) {
		log( `::error::${ err instanceof Error ? err.message : String( err ) }` );
		return 1;
	}

	fs.writeFileSync(
		path.join( out, 'manifest.json' ),
		JSON.stringify( { range: { start: range.start, end: range.end }, firstRun, files }, null, 2 ) + '\n'
	);

	if ( sampledTotal > 0 ) {
		log( `::warning::${ sampledTotal } row(s) were sampled by Analytics Engine (_sample_interval above 1). Counts stay correct through the _sample_interval column.` );
	}
	if ( roundedTotal > 0 ) {
		log( `::warning::${ roundedTotal } non-integer value(s) were rounded to fit INT64 columns.` );
	}
	return 0;
}

if ( process.argv[ 1 ] && import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	main( process.argv.slice( 2 ), process.env ).then(
		( code ) => {
			process.exitCode = code;
		},
		( err ) => {
			console.log( `::error::${ err instanceof Error ? err.message : String( err ) }` );
			process.exitCode = 1;
		}
	);
}
