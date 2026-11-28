// @ts-check
/**
 * CLI for the #1135 cost harness.
 *
 *   node bench/chat-suggestions/run.mjs [--mode=mock|count|live] [--configs=a,b] [--prompts=all|id,id]
 *        [--fixture=path] [--out=dir] [--budget-usd=8] [--yes]
 *
 * mock  (default) no network; replays prompts.json mock flows with synthetic token counts.
 * count needs CLAUDE_API_KEY; mock turns, exact schema overhead from the free count_tokens endpoint.
 * live  needs CLAUDE_API_KEY, PLUME_BENCH_ALLOW_SPEND=1 and a confirmation (or --yes); real turns,
 *       stopped before the list-price spend would pass --budget-usd.
 *
 * The API key is only ever sent in a request header; it is never logged or written.
 */

import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import readline from 'node:readline/promises';
import { spawnSync } from 'node:child_process';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { parseArgs } from 'node:util';
import { createAnthropicClient, createMockClient, redact } from './anthropic.mjs';
import { buildBody } from './body.mjs';
import { CONFIGS, MODEL_WEIGHTS, callCredits, usd } from './credits.mjs';
import { createExecutor, runTurn } from './loop.mjs';
import { writeReport } from './report.mjs';
import { inputOverheadForTurn, sum } from './stats.mjs';
import { applySuggestionsVariant, SUGGESTION_TOOLS } from './variant.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );
export const MODES = Object.freeze( [ 'mock', 'count', 'live' ] );
export const DEFAULT_CONFIGS = 'managed-haiku,managed-sonnet,ownkey-sonnet';
export const DEFAULT_BUDGET_USD = 8;
export const RESULTS_DIR = path.join( '.artifacts', 'reports', '1135' );
export const COMMITTED_FIXTURE = path.join( here, '..', '..', 'test', 'bench', 'fixtures', 'request-fixture.json' );

/**
 * Repository root, so output lands in the gitignored .artifacts/ wherever the CLI runs from.
 *
 * @return {string} Absolute path.
 */
export function repoRoot() {
	const git = spawnSync( 'git', [ 'rev-parse', '--show-toplevel' ], { cwd: here, encoding: 'utf8', shell: false } );
	return git.status === 0 ? git.stdout.trim() : path.resolve( here, '..', '..', '..' );
}

/**
 * @param {string} root Repository root.
 * @return {string} HEAD sha, or "unknown".
 */
function gitSha( root ) {
	const git = spawnSync( 'git', [ 'rev-parse', 'HEAD' ], { cwd: root, encoding: 'utf8', shell: false } );
	return git.status === 0 ? git.stdout.trim() : 'unknown';
}

/**
 * Validate the exporter's fixture and fail loudly on anything unexpected.
 *
 * @param {any}    fixture Parsed JSON.
 * @param {string} source  Path, for messages.
 * @return {import('./loop.mjs').RequestFixture & { generated_from?: string }} The fixture.
 */
export function validateFixture( fixture, source ) {
	const fail = ( /** @type {string} */ why ) => {
		throw new Error( `Invalid request fixture ${ source }: ${ why }` );
	};
	if ( ! fixture || typeof fixture !== 'object' ) {
		fail( 'not a JSON object' );
	}
	if ( typeof fixture.system !== 'string' || fixture.system === '' ) {
		fail( '`system` must be a non-empty string' );
	}
	if ( ! Array.isArray( fixture.tools ) || fixture.tools.length === 0 ) {
		fail( '`tools` must be a non-empty array' );
	}
	for ( const tool of fixture.tools ) {
		if ( typeof tool?.name !== 'string' || typeof tool.description !== 'string' ) {
			fail( 'every tool needs a string `name` and `description`' );
		}
		const schema = tool.input_schema;
		if ( ! schema || schema.type !== 'object' || typeof schema.properties !== 'object' || ! Array.isArray( schema.required ) ) {
			fail( `tool ${ tool.name } needs input_schema { type: 'object', properties, required[] } (Claude format)` );
		}
	}
	if ( ! fixture.tools.some( ( /** @type {any} */ t ) => t.name === 'chat_response' ) ) {
		fail( 'chat_response is missing' );
	}
	if ( ! Array.isArray( fixture.single_use_tools ) ) {
		fail( '`single_use_tools` must be an array' );
	}
	if ( ! Number.isInteger( fixture.max_tool_iterations ) || fixture.max_tool_iterations < 1 ) {
		fail( '`max_tool_iterations` must be a positive integer' );
	}
	if ( ! Number.isInteger( fixture.max_tokens ) || fixture.max_tokens < 1 ) {
		fail( '`max_tokens` must be a positive integer' );
	}
	return fixture;
}

/**
 * @param {string} file Path.
 * @return {any} Parsed JSON.
 */
const readJson = ( file ) => JSON.parse( fs.readFileSync( file, 'utf8' ) );

/**
 * Ask on the terminal; refuses when stdin is not interactive.
 *
 * @param {string} question Question.
 * @return {Promise<boolean>} True when the answer is "yes".
 */
async function terminalConfirm( question ) {
	if ( ! process.stdin.isTTY ) {
		return false;
	}
	const rl = readline.createInterface( { input: process.stdin, output: process.stdout } );
	try {
		return ( await rl.question( `${ question } Type "yes" to continue: ` ) ).trim().toLowerCase() === 'yes';
	} finally {
		rl.close();
	}
}

/**
 * Tools named in `names`, in fixture order, optionally as variant B.
 *
 * @param {any[]}    tools Fixture tools.
 * @param {string[]} names Names offered on a call.
 * @param {boolean}  b     Apply the variant.
 * @return {any[]} Tool list.
 */
function subset( tools, names, b ) {
	const picked = tools.filter( ( t ) => names.includes( t.name ) );
	return b ? applySuggestionsVariant( picked ) : picked;
}

/**
 * Run every configured turn and record one row per turn.
 *
 * @param {{
 *   configs: string[], prompts: import('./anthropic.mjs').BenchPrompt[],
 *   messagesClient: import('./anthropic.mjs').BenchClient, countClient: import('./anthropic.mjs').BenchClient,
 *   fixture: import('./loop.mjs').RequestFixture, site: import('./loop.mjs').SiteFixture,
 *   pricing: import('./credits.mjs').Pricing,
 *   onRow?: (row: any) => void,
 *   budget?: { limitUsd: number, estimates: Map<string, number> } | null,
 *   log?: (line: string) => void,
 * }} args Inputs.
 * @return {Promise<{ rows: any[], spendUsd: number, stoppedReason: string|null,
 *   toolSetDeltas: Record<string, Record<string, number>>, optionADeltas: Record<string, number> }>} Results.
 */
export async function runPass( { configs, prompts, messagesClient, countClient, fixture, site, pricing, onRow, budget, log } ) {
	const rows = [];
	/** @type {Record<string, Record<string, number>>} */
	const toolSetDeltas = {};
	/** @type {Record<string, number>} */
	const optionADeltas = {};
	let spendUsd = 0;
	/** @type {string|null} */
	let stoppedReason = null;
	const toolsA = structuredClone( fixture.tools );
	const toolsB = applySuggestionsVariant( fixture.tools );
	const probe = [ { role: 'user', content: 'Hello' } ];

	outer: for ( const configId of configs ) {
		const config = CONFIGS[ /** @type {keyof typeof CONFIGS} */ ( configId ) ];
		const weight = MODEL_WEIGHTS[ /** @type {keyof typeof MODEL_WEIGHTS} */ ( config.model ) ];
		/** @type {Record<string, number>} */
		const deltas = {};
		toolSetDeltas[ configId ] = deltas;

		const count = ( /** @type {any[]} */ tools ) =>
			countClient.countTokens( buildBody( config.shape, { model: config.model, system: fixture.system, messages: probe, tools } ) );
		const deltaFor = async ( /** @type {string} */ key, /** @type {string[]} */ names ) => {
			if ( deltas[ key ] === undefined ) {
				deltas[ key ] = ( await count( subset( fixture.tools, names, true ) ) ) - ( await count( subset( fixture.tools, names, false ) ) );
			}
			return deltas[ key ];
		};
		const fullNames = fixture.tools.map( ( t ) => t.name );
		optionADeltas[ configId ] =
			( await count( applySuggestionsVariant( fixture.tools, [ SUGGESTION_TOOLS[ 0 ] ] ) ) ) - ( await count( subset( fixture.tools, fullNames, false ) ) );

		for ( const prompt of prompts ) {
			for ( const variant of /** @type {const} */ ( [ 'A', 'B' ] ) ) {
				const key = `${ configId }|${ prompt.id }|${ variant }`;
				if ( budget ) {
					const next = budget.estimates.get( key ) ?? 0;
					if ( spendUsd + next > budget.limitUsd ) {
						stoppedReason = `budget: $${ spendUsd.toFixed( 4 ) } spent, next turn (${ key }) estimated at $${ next.toFixed( 4 ) }, cap $${ budget.limitUsd }`;
						break outer;
					}
				}
				const turn = await runTurn( {
					prompt: prompt.prompt,
					client: messagesClient,
					shape: config.shape,
					model: config.model,
					fixture,
					tools: variant === 'B' ? toolsB : toolsA,
					executor: createExecutor( site ),
				} );
				/** @type {Array<{ tool_set_key: string, [key: string]: any }>} */
				const calls = turn.calls.map( ( c ) => ( {
					iteration: c.iteration,
					tool_set_key: c.tool_set_key,
					tool_set: c.tool_set,
					tool_calls: c.tool_calls,
					usage: c.usage,
					stop_reason: c.stop_reason,
					latency_ms: c.latency_ms,
					credits_raw: callCredits( c.usage, weight ),
					usd: usd( c.usage, pricing, config.model ),
				} ) );
				/** @type {Record<string, any>} */
				const row = {
					config: configId,
					shape: config.shape,
					model: config.model,
					served_model: turn.model,
					prompt_id: prompt.id,
					category: prompt.category,
					variant,
					exit: turn.exit,
					flow: [ ...turn.tools_called, turn.exit ],
					tools_called: turn.tools_called,
					iterations: calls.length,
					reply_chars: [ ...turn.reply ].length,
					reply: turn.reply,
					suggestions: turn.suggestions,
					suggestions_from: turn.suggestions_from,
					latency_ms: sum( calls.map( ( c ) => c.latency_ms ) ),
					totals: {
						input_tokens: sum( calls.map( ( c ) => c.usage.input_tokens ) ),
						output_tokens: sum( calls.map( ( c ) => c.usage.output_tokens ) ),
						cache_write: sum( calls.map( ( c ) => c.usage.cache_creation_input_tokens ?? 0 ) ),
						cache_read: sum( calls.map( ( c ) => c.usage.cache_read_input_tokens ?? 0 ) ),
						credits_raw: sum( calls.map( ( c ) => c.credits_raw ) ),
						usd: sum( calls.map( ( c ) => c.usd ) ),
					},
					calls,
				};
				if ( variant === 'B' ) {
					for ( const call of calls ) {
						call.input_overhead_tokens = await deltaFor( call.tool_set_key, call.tool_set );
					}
					row.input_overhead_tokens = inputOverheadForTurn( calls, deltas );
					row.output_overhead_tokens = Array.isArray( turn.suggestions )
						? ( await countClient.countTokens( { model: config.model, messages: [ { role: 'user', content: JSON.stringify( { suggestions: turn.suggestions } ) } ] } ) ) -
						  ( await countClient.countTokens( { model: config.model, messages: [ { role: 'user', content: JSON.stringify( {} ) } ] } ) )
						: 0;
				}
				spendUsd += messagesClient.mock ? 0 : row.totals.usd;
				rows.push( row );
				onRow?.( row );
				log?.( `${ key }: ${ row.flow.join( ' > ' ) } (${ calls.length } call(s))` );
			}
		}
	}
	return { rows, spendUsd, stoppedReason, toolSetDeltas, optionADeltas };
}

/**
 * CLI entry point.
 *
 * @param {string[]} argv Arguments after the script name.
 * @param {Record<string, string|undefined>} env Environment.
 * @param {{ fetchImpl?: typeof fetch, confirm?: (q: string) => Promise<boolean>, log?: (line: string) => void,
 *   root?: string, now?: () => Date }} [deps] Injectable dependencies (tests).
 * @return {Promise<number>} Exit code.
 */
export async function main( argv, env, deps = {} ) {
	const apiKey = env.CLAUDE_API_KEY;
	const log = ( /** @type {string} */ line ) => ( deps.log ?? console.log )( redact( line, apiKey ) );
	/** @type {Record<string, any>} */
	let values;
	try {
		( { values } = parseArgs( {
			args: argv,
			options: {
				mode: { type: 'string', default: 'mock' },
				configs: { type: 'string', default: DEFAULT_CONFIGS },
				prompts: { type: 'string', default: 'all' },
				fixture: { type: 'string' },
				out: { type: 'string' },
				'budget-usd': { type: 'string', default: String( DEFAULT_BUDGET_USD ) },
				yes: { type: 'boolean', default: false },
				help: { type: 'boolean', default: false },
			},
			strict: true,
			allowPositionals: false,
		} ) );
	} catch ( err ) {
		log( `Error: ${ err instanceof Error ? err.message : String( err ) }` );
		return 2;
	}
	if ( values.help ) {
		log( 'Usage: run.mjs [--mode=mock|count|live] [--configs=...] [--prompts=all|ids] [--fixture=path] [--out=dir] [--budget-usd=8] [--yes]' );
		return 0;
	}

	const mode = values.mode;
	if ( ! MODES.includes( mode ) ) {
		log( `Error: --mode must be one of ${ MODES.join( ', ' ) }` );
		return 2;
	}
	// Guards first: nothing below may reach the network without them.
	if ( mode !== 'mock' && ! apiKey ) {
		log( `Error: --mode=${ mode } needs CLAUDE_API_KEY.` );
		return 2;
	}
	if ( mode === 'live' && env.PLUME_BENCH_ALLOW_SPEND !== '1' ) {
		log( 'Error: --mode=live spends money; set PLUME_BENCH_ALLOW_SPEND=1 to allow it.' );
		return 2;
	}
	const budgetUsd = Number( values[ 'budget-usd' ] );
	if ( ! Number.isFinite( budgetUsd ) || budgetUsd <= 0 ) {
		log( 'Error: --budget-usd must be a positive number.' );
		return 2;
	}
	const configs = String( values.configs ).split( ',' ).map( ( c ) => c.trim() ).filter( Boolean );
	const unknown = configs.filter( ( c ) => ! ( c in CONFIGS ) );
	if ( configs.length === 0 || unknown.length > 0 ) {
		log( `Error: unknown config(s) ${ unknown.join( ', ' ) }; choose from ${ Object.keys( CONFIGS ).join( ', ' ) }.` );
		return 2;
	}

	const root = deps.root ?? repoRoot();
	const promptData = readJson( path.join( here, 'prompts.json' ) );
	/** @type {import('./anthropic.mjs').BenchPrompt[]} */
	let prompts = promptData.prompts;
	if ( values.prompts !== 'all' ) {
		const ids = String( values.prompts ).split( ',' ).map( ( p ) => p.trim() );
		const missing = ids.filter( ( id ) => ! prompts.some( ( p ) => p.id === id ) );
		if ( missing.length > 0 ) {
			log( `Error: unknown prompt id(s) ${ missing.join( ', ' ) }.` );
			return 2;
		}
		prompts = prompts.filter( ( p ) => ids.includes( p.id ) );
	}

	let fixturePath = values.fixture ? path.resolve( root, values.fixture ) : path.join( root, RESULTS_DIR, 'request-fixture.json' );
	if ( ! fs.existsSync( fixturePath ) ) {
		if ( ! values.fixture && mode === 'mock' ) {
			log( `No exported fixture at ${ fixturePath }; using the committed test fixture. Run bin/bench/export-chat-request.php for current tools.` );
			fixturePath = COMMITTED_FIXTURE;
		} else {
			log( `Error: fixture ${ fixturePath } not found. Run: php bin/bench/export-chat-request.php --out=${ path.join( RESULTS_DIR, 'request-fixture.json' ) }` );
			return 2;
		}
	}
	const fixtureRaw = fs.readFileSync( fixturePath );
	let fixture;
	try {
		fixture = validateFixture( JSON.parse( fixtureRaw.toString( 'utf8' ) ), fixturePath );
	} catch ( err ) {
		log( `Error: ${ err instanceof Error ? err.message : String( err ) }` );
		return 2;
	}
	const site = readJson( path.join( here, 'site-fixture.json' ) );
	const pricing = readJson( path.join( here, 'pricing.json' ) );

	const mock = createMockClient( { prompts, site } );
	const real = mode === 'mock' ? null : createAnthropicClient( { apiKey: /** @type {string} */ ( apiKey ), fetchImpl: deps.fetchImpl } );
	const messagesClient = mode === 'live' && real ? real : mock;
	const countClient = real ?? mock;

	/** @type {{ limitUsd: number, estimates: Map<string, number> } | null} */
	let budget = null;
	if ( mode === 'live' ) {
		const estimate = await runPass( { configs, prompts, messagesClient: mock, countClient: mock, fixture, site, pricing } );
		const estimates = new Map( estimate.rows.map( ( r ) => [ `${ r.config }|${ r.prompt_id }|${ r.variant }`, r.totals.usd ] ) );
		const total = sum( [ ...estimates.values() ] );
		log( `Live run: ${ estimate.rows.length } turns across ${ configs.join( ', ' ) }, estimated at $${ total.toFixed( 2 ) } list price (mock-based), cap $${ budgetUsd }.` );
		const confirm = deps.confirm ?? terminalConfirm;
		if ( ! values.yes && ! ( await confirm( 'This calls the Anthropic API and is billed to CLAUDE_API_KEY.' ) ) ) {
			log( 'Cancelled: nothing was sent.' );
			return 1;
		}
		budget = { limitUsd: budgetUsd, estimates };
	}

	const started = ( deps.now ?? ( () => new Date() ) )();
	const runId = `${ started.toISOString().replace( /[-:]/g, '' ).replace( /\..*$/, '' ).replace( 'T', '-' ) }-${ mode }`;
	const outDir = values.out ? path.resolve( root, values.out ) : path.join( root, RESULTS_DIR, runId );
	fs.mkdirSync( outDir, { recursive: true } );
	const resultsPath = path.join( outDir, 'results.jsonl' );
	fs.writeFileSync( resultsPath, '' );

	/** @type {Record<string, any>} */
	const runJson = {
		run_id: runId,
		mode,
		git_sha: gitSha( root ),
		fixture_path: path.relative( root, fixturePath ),
		fixture_sha256: crypto.createHash( 'sha256' ).update( fixtureRaw ).digest( 'hex' ),
		fixture_generated_from: fixture.generated_from ?? 'unknown',
		flags: { configs, prompts: prompts.map( ( p ) => p.id ), budget_usd: budgetUsd, yes: values.yes },
		started_at: started.toISOString(),
	};
	fs.writeFileSync( path.join( outDir, 'run.json' ), JSON.stringify( runJson, null, 2 ) + '\n' );

	let pass;
	try {
		pass = await runPass( {
			configs,
			prompts,
			messagesClient,
			countClient,
			fixture,
			site,
			pricing,
			budget,
			log,
			onRow: ( row ) => fs.appendFileSync( resultsPath, JSON.stringify( row ) + '\n' ),
		} );
	} catch ( err ) {
		const message = redact( err instanceof Error ? err.message : String( err ), apiKey );
		runJson.error = message;
		runJson.finished_at = new Date().toISOString();
		fs.writeFileSync( path.join( outDir, 'run.json' ), JSON.stringify( runJson, null, 2 ) + '\n' );
		log( `Error: ${ message }` );
		return 1;
	}

	Object.assign( runJson, {
		finished_at: new Date().toISOString(),
		spend_usd: pass.spendUsd,
		stopped_reason: pass.stoppedReason,
		tool_set_deltas: pass.toolSetDeltas,
		option_a_deltas: pass.optionADeltas,
	} );
	fs.writeFileSync( path.join( outDir, 'run.json' ), JSON.stringify( runJson, null, 2 ) + '\n' );
	writeReport( outDir, pricing );
	if ( pass.stoppedReason ) {
		log( `Stopped early (${ pass.stoppedReason }).` );
	}
	log( `Wrote ${ path.join( outDir, 'summary.md' ) }` );
	return 0;
}

if ( process.argv[ 1 ] && import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	main( process.argv.slice( 2 ), process.env ).then(
		( code ) => {
			process.exitCode = code;
		},
		( err ) => {
			console.error( redact( err instanceof Error ? err.message : String( err ), process.env.CLAUDE_API_KEY ) );
			process.exitCode = 1;
		}
	);
}
