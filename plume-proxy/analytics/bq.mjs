// @ts-check
/**
 * Thin wrapper around the `bq` CLI (installed by setup-gcloud, signed in through
 * Workload Identity Federation). Arguments are always passed as an array with
 * `shell: false`.
 *
 * The repository is public, so run logs are world-readable, and BigQuery error
 * messages can quote field values (site addresses). A failure is therefore reported
 * with the command, target, exit code and job ID only; bq output is never printed unless
 * ANALYTICS_BQ_VERBOSE=1 is set (for private runs in Cloud Shell, never in the workflow).
 */

import { spawnSync } from 'node:child_process';

export const DEFAULT_PROJECT = 'gen-lang-client-0450123411';
export const LOCATION = 'EU';

/** @typedef {{ status: number, stdout: string, stderr: string }} BqResult */
/**
 * @typedef {{
 *   input?: string,
 *   allowFailure?: boolean,
 *   target?: string,
 *   spawn?: typeof spawnSync,
 *   env?: Record<string, string|undefined>,
 * }} BqOptions
 */

/**
 * Pull a BigQuery job ID out of bq's stderr without keeping anything else.
 *
 * @param {string} stderr bq stderr.
 * @return {string|null} Job reference, for example `project:EU.bqjob_r1_0001`.
 */
export function extractJobId( stderr ) {
	const quoted = /Error processing job '([A-Za-z0-9_.:-]+)'/.exec( stderr );
	if ( quoted ) {
		return quoted[ 1 ];
	}
	const bare = /\b((?:[A-Za-z0-9_-]+:)?(?:[A-Z]+[0-9]*\.)?bqjob_[A-Za-z0-9_]+)\b/.exec( stderr );
	return bare ? bare[ 1 ] : null;
}

/**
 * Error raised when a bq command fails. Its message never contains bq's output
 * (unless verbose), so it is safe to print in a public log.
 */
export class BqError extends Error {
	/**
	 * @param {string}      message Safe message.
	 * @param {BqResult}    result  Raw result (kept for callers, never printed).
	 */
	constructor( message, result ) {
		super( message );
		this.name = 'BqError';
		this.result = result;
	}
}

/**
 * Run `bq` with the global flags for this project.
 *
 * @param {string[]}  args Command and its arguments, for example `[ 'show', '--format=json', 'plume_product.events' ]`.
 * @param {BqOptions} [opts] Options.
 * @return {BqResult} Exit status and output.
 */
export function runBq( args, opts = {} ) {
	const env = opts.env ?? process.env;
	const spawn = opts.spawn ?? spawnSync;
	const project = env.GCP_PROJECT || DEFAULT_PROJECT;
	const fullArgs = [ '--headless', '--quiet', `--project_id=${ project }`, `--location=${ LOCATION }`, ...args ];
	const res = spawn( 'bq', fullArgs, {
		shell: false,
		input: opts.input,
		encoding: 'utf8',
		maxBuffer: 64 * 1024 * 1024,
	} );
	/** @type {BqResult} */
	const result = {
		status: typeof res.status === 'number' ? res.status : 1,
		stdout: String( res.stdout ?? '' ),
		stderr: String( res.stderr ?? '' ),
	};
	if ( res.error ) {
		throw new BqError( `Could not run bq (${ res.error.name }). Is the Google Cloud SDK installed?`, result );
	}
	if ( result.status !== 0 && ! opts.allowFailure ) {
		throw new BqError( failureMessage( args[ 0 ], opts.target, result, env.ANALYTICS_BQ_VERBOSE === '1' ), result );
	}
	return result;
}

/**
 * Safe failure message.
 *
 * @param {string}           command bq command (`load`, `query`, ...).
 * @param {string|undefined} target  Table, partition or file name.
 * @param {BqResult}         result  Result.
 * @param {boolean}          verbose Append bq's output (private runs only).
 * @return {string} Message.
 */
export function failureMessage( command, target, result, verbose ) {
	// bq prints its own errors ("BigQuery error in ... operation") to stdout, while
	// wrapper and Python errors go to stderr, so both are searched (and never printed).
	const output = [ result.stdout, result.stderr ].filter( ( t ) => t.trim() !== '' ).join( '\n' );
	const jobId = extractJobId( output );
	let msg = `bq ${ command }${ target ? ` ${ target }` : '' } failed (exit ${ result.status })`;
	msg += jobId
		? `, job ${ jobId }. Inspect it with: bq show -j ${ jobId } (in Cloud Shell).`
		: '. Re-run it in Cloud Shell with ANALYTICS_BQ_VERBOSE=1 to see the error.';
	if ( verbose ) {
		msg += `\n${ output }`;
	}
	return msg;
}

/**
 * True when a failed bq call means "the table or dataset does not exist".
 *
 * @param {BqResult} result Result of a call made with allowFailure.
 * @return {boolean} Not found.
 */
export function isNotFound( result ) {
	return result.status !== 0 && /Not found|was not found|does not exist/i.test( result.stderr + result.stdout );
}
