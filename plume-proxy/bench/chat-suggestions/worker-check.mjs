// @ts-check
/**
 * Optional cross-check against the deployed dev Worker (#1135, section 3.5).
 *
 * Sends the first call of at most 3 prompts, variant A only, both to the dev Worker's
 * POST /v1/chat and directly to Anthropic with the body buildBody('managed') produces,
 * then reports whether the served model, usage and credits agree. The result is a
 * note, not a gate: a KV `config:models` weight override legitimately changes the
 * credits, and credits_charged is rounded against the site's running total.
 *
 *   PLUME_BENCH_ALLOW_SPEND=1 CLAUDE_API_KEY=… PLUME_BENCH_SITE_TOKEN=… \
 *     node bench/chat-suggestions/worker-check.mjs --spend [--config=managed-haiku] [--prompts=qa-01,qa-03,seo-02] [--yes]
 *
 * The Worker host is fixed to DEV_WORKER_URL; there is deliberately no flag to change it.
 *
 * PLUME_BENCH_SITE_TOKEN must belong to a dedicated dev-Worker site, never the CI or
 * staging4 site. Same spend guard as live mode: env flag, --spend and a confirmation.
 */

import fs from 'node:fs';
import path from 'node:path';
import readline from 'node:readline/promises';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { parseArgs } from 'node:util';
import { createAnthropicClient, redact, ERROR_BODY_CHARS } from './anthropic.mjs';
import { buildBody, systemField, toProxyTools } from './body.mjs';
import { CONFIGS, MODEL_WEIGHTS, callCredits } from './credits.mjs';
import { RESULTS_DIR, repoRoot, validateFixture } from './run.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );
export const DEV_WORKER_HOST = 'plume-proxy-dev.plumewp.workers.dev';
export const DEV_WORKER_URL = `https://${ DEV_WORKER_HOST }`;
export const MAX_PROMPTS = 3;
export const DEFAULT_PROMPTS = 'qa-01,qa-03,seo-02';

/**
 * Refuse every URL except the exact dev Worker host over HTTPS.
 *
 * @param {string} url Candidate base URL.
 * @return {URL} Parsed URL.
 */
export function assertDevWorkerUrl( url ) {
	let parsed;
	try {
		parsed = new URL( url );
	} catch {
		throw new Error( `Refusing ${ url }: not a URL.` );
	}
	if ( parsed.protocol !== 'https:' || parsed.hostname !== DEV_WORKER_HOST || parsed.port !== '' || parsed.username || parsed.password ) {
		throw new Error( `Refusing ${ parsed.origin }: only ${ DEV_WORKER_URL } is allowed.` );
	}
	return parsed;
}

/**
 * @param {string} question Question.
 * @return {Promise<boolean>} True on "yes"; false when stdin is not interactive.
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
 * @param {string[]} argv Arguments.
 * @param {Record<string, string|undefined>} env Environment.
 * @param {{ fetchImpl?: typeof fetch, confirm?: (q: string) => Promise<boolean>, log?: (line: string) => void,
 *   root?: string }} [deps] Injectable dependencies (tests).
 * @return {Promise<number>} Exit code.
 */
export async function main( argv, env, deps = {} ) {
	const secrets = [ env.CLAUDE_API_KEY, env.PLUME_BENCH_SITE_TOKEN ];
	const clean = ( /** @type {string} */ text ) => secrets.reduce( ( t, s ) => redact( t, s ), text );
	const log = ( /** @type {string} */ line ) => ( deps.log ?? console.log )( clean( line ) );
	const fetchImpl = deps.fetchImpl ?? fetch;

	/** @type {Record<string, any>} */
	let values;
	try {
		( { values } = parseArgs( {
			args: argv,
			options: {
				spend: { type: 'boolean', default: false },
				yes: { type: 'boolean', default: false },
				config: { type: 'string', default: 'managed-haiku' },
				prompts: { type: 'string', default: DEFAULT_PROMPTS },
				fixture: { type: 'string' },
				out: { type: 'string' },
			},
			strict: true,
			allowPositionals: false,
		} ) );
	} catch ( err ) {
		log( `Error: ${ err instanceof Error ? err.message : String( err ) }` );
		return 2;
	}

	// The host is fixed; the assertion stays as defence in depth against an edit to the constant.
	const base = assertDevWorkerUrl( DEV_WORKER_URL );
	if ( env.PLUME_BENCH_ALLOW_SPEND !== '1' || ! values.spend ) {
		log( 'Error: the cross-check spends money; set PLUME_BENCH_ALLOW_SPEND=1 and pass --spend.' );
		return 2;
	}
	if ( ! env.CLAUDE_API_KEY || ! env.PLUME_BENCH_SITE_TOKEN ) {
		log( 'Error: needs CLAUDE_API_KEY and PLUME_BENCH_SITE_TOKEN (a dedicated dev-Worker site).' );
		return 2;
	}
	const config = CONFIGS[ /** @type {keyof typeof CONFIGS} */ ( values.config ) ];
	if ( ! config || config.shape !== 'managed' ) {
		log( 'Error: --config must be a managed configuration (managed-haiku or managed-sonnet).' );
		return 2;
	}
	const ids = String( values.prompts ).split( ',' ).map( ( p ) => p.trim() ).filter( Boolean );
	if ( ids.length === 0 || ids.length > MAX_PROMPTS ) {
		log( `Error: --prompts takes 1 to ${ MAX_PROMPTS } prompt ids.` );
		return 2;
	}
	const allPrompts = JSON.parse( fs.readFileSync( path.join( here, 'prompts.json' ), 'utf8' ) ).prompts;
	const prompts = ids.map( ( id ) => allPrompts.find( ( /** @type {any} */ p ) => p.id === id ) );
	if ( prompts.some( ( p ) => ! p ) ) {
		log( 'Error: unknown prompt id.' );
		return 2;
	}

	const root = deps.root ?? repoRoot();
	const fixturePath = values.fixture ? path.resolve( root, values.fixture ) : path.join( root, RESULTS_DIR, 'request-fixture.json' );
	if ( ! fs.existsSync( fixturePath ) ) {
		log( `Error: fixture ${ fixturePath } not found; run bin/bench/export-chat-request.php first.` );
		return 2;
	}
	const fixture = validateFixture( JSON.parse( fs.readFileSync( fixturePath, 'utf8' ) ), fixturePath );

	const confirm = deps.confirm ?? terminalConfirm;
	if ( ! values.yes && ! ( await confirm( `This sends ${ prompts.length } call(s) to ${ base.origin } (about ${ prompts.length * 3 } credits on that site) and the same number to Anthropic.` ) ) ) {
		log( 'Cancelled: nothing was sent.' );
		return 1;
	}

	const anthropic = createAnthropicClient( { apiKey: env.CLAUDE_API_KEY, fetchImpl } );
	const weight = MODEL_WEIGHTS[ /** @type {keyof typeof MODEL_WEIGHTS} */ ( config.model ) ];
	const outDir = values.out ? path.resolve( root, values.out ) : path.join( root, RESULTS_DIR );
	/** @type {Record<string, any>[]} */
	const results = [];
	const save = () => {
		fs.mkdirSync( outDir, { recursive: true } );
		fs.writeFileSync( path.join( outDir, 'worker-check.json' ), JSON.stringify( { config: values.config, results }, null, 2 ) + '\n' );
	};

	for ( const prompt of prompts ) {
		const messages = [ { role: 'user', content: prompt.prompt } ];
		try {
			const response = await fetchImpl( new URL( '/v1/chat', base ), {
				method: 'POST',
				headers: {
					Authorization: `Bearer ${ env.PLUME_BENCH_SITE_TOKEN }`,
					'content-type': 'application/json',
					'X-Plume-No-Stats': '1',
				},
				body: JSON.stringify( {
					messages,
					provider: 'claude',
					feature: 'chat',
					model: config.model,
					max_tokens: fixture.max_tokens,
					system: systemField( fixture.system ),
					tools: toProxyTools( fixture.tools ),
				} ),
			} );
			const text = await response.text();
			if ( ! response.ok ) {
				throw new Error( `Worker returned ${ response.status }: ${ clean( text ).slice( 0, ERROR_BODY_CHARS ) }` );
			}
			const worker = JSON.parse( text );
			const direct = await anthropic.messages(
				buildBody( 'managed', { model: config.model, system: fixture.system, messages, tools: fixture.tools, maxTokens: fixture.max_tokens } )
			);
			const workerUsage = worker.usage ?? { input_tokens: 0, output_tokens: 0 };
			results.push( {
				prompt_id: prompt.id,
				model_requested: config.model,
				model_served: worker.model,
				model_matches: worker.model === config.model,
				worker_usage: workerUsage,
				direct_usage: direct.usage,
				input_tokens_match: totalInput( workerUsage ) === totalInput( direct.usage ),
				credits_charged: worker.credits_charged,
				credits_raw_expected: callCredits( workerUsage, weight ),
			} );
		} catch ( err ) {
			// Keep what was already measured (and paid for), and say where it stopped.
			const error = clean( err instanceof Error ? err.message : String( err ) ).slice( 0, ERROR_BODY_CHARS );
			results.push( { prompt_id: prompt.id, model_requested: config.model, error } );
			save();
			log( `Error on ${ prompt.id }: ${ error }` );
			log( `Wrote the ${ results.length - 1 } earlier result(s) to ${ path.join( outDir, 'worker-check.json' ) }.` );
			return 1;
		}
	}

	save();
	log( '| Prompt | Model served | Total input Worker / direct | Output Worker / direct | credits_charged | credits_raw |' );
	log( '|---|---|---|---|---|---|' );
	for ( const r of results ) {
		log(
			`| ${ r.prompt_id } | ${ r.model_served }${ r.model_matches ? '' : ' (MISMATCH)' } | ${ totalInput( r.worker_usage ) } / ${ totalInput( r.direct_usage ) } | ${ r.worker_usage.output_tokens } / ${ r.direct_usage.output_tokens } | ${ r.credits_charged } | ${ r.credits_raw_expected.toFixed( 3 ) } |`
		);
	}
	log( 'A note, not a gate: a KV weight override or rounding against the running total can explain credit differences.' );
	return results.every( ( r ) => r.model_matches ) ? 0 : 1;
}

/**
 * Input tokens including cache writes and reads.
 *
 * @param {import('./credits.mjs').Usage} u Usage block.
 * @return {number} Total input tokens.
 */
function totalInput( u ) {
	return u.input_tokens + ( u.cache_creation_input_tokens ?? 0 ) + ( u.cache_read_input_tokens ?? 0 );
}

if ( process.argv[ 1 ] && import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	main( process.argv.slice( 2 ), process.env ).then(
		( code ) => {
			process.exitCode = code;
		},
		( err ) => {
			const text = err instanceof Error ? err.message : String( err );
			console.error( [ process.env.CLAUDE_API_KEY, process.env.PLUME_BENCH_SITE_TOKEN ].reduce( ( t, s ) => redact( t, s ), text ) );
			process.exitCode = 1;
		}
	);
}
