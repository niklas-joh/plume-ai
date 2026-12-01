// @ts-check
/**
 * Turns a run's results.jsonl into summary.json and summary.md.
 *
 * Headline cost per message is the exact schema overhead (count_tokens deltas per
 * tool set, plus the tokens of the emitted suggestions), billed with the Worker's
 * credit formula. The A/B pair of live turns is a side-effect check only.
 *
 * Usage: node bench/chat-suggestions/report.mjs <run directory>
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { CONFIGS, MODEL_WEIGHTS, MONTHLY_LIMITS, TOKENS_PER_CREDIT, priceFor, schemaTokenMultiplier } from './credits.mjs';
import { median, quantile, sum } from './stats.mjs';
import { checkSuggestions } from './variant.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );
export const CATEGORIES = Object.freeze( [ 'qa', 'plan', 'seo', 'edit' ] );
export const MONTHLY_VOLUMES = Object.freeze( [ 30, 100, 300 ] );

/** Thresholds agreed on #1135 (owner decision 4). */
export const THRESHOLDS = Object.freeze( {
	managedMedianPct: 5,
	managedP90Pct: 10,
	minFillRate: 0.8,
	maxViolationRate: 0.05,
	ownKeyMedianUsd: 0.001,
} );

/**
 * @typedef {import('./credits.mjs').Usage} Usage
 * @typedef {{ iteration: number, tool_set_key: string, tool_calls: string[], usage: Usage,
 *   credits_raw: number, usd: number, latency_ms: number, input_overhead_tokens?: number }} RowCall
 * @typedef {{ config: string, shape: string, model: string, prompt_id: string, category: string,
 *   variant: 'A'|'B', exit: string, flow: string[], reply_chars: number, suggestions: unknown,
 *   suggestions_from: string|null, latency_ms: number, calls: RowCall[],
 *   totals: { input_tokens: number, output_tokens: number, cache_write: number, cache_read: number,
 *     credits_raw: number, usd: number },
 *   input_overhead_tokens?: number, output_overhead_tokens?: number }} ResultRow
 */

/**
 * Pair each prompt's A and B turns and compute the per-message deltas.
 *
 * @param {ResultRow[]}                        rows    Rows from results.jsonl.
 * @param {import('./credits.mjs').Pricing}    pricing Loaded pricing.json.
 * @return {{ pairs: any[], unpaired: number }} Paired deltas.
 */
/**
 * Escapes model text for a Markdown table cell: backslashes first, then pipes,
 * and newlines folded so a suggestion can never break the row.
 *
 * @param {unknown} value Raw suggestion.
 * @return {string} Cell-safe text.
 */
export function mdCell( value ) {
	return String( value )
		.replace( /\\/g, '\\\\' )
		.replace( /\|/g, '\\|' )
		.replace( /\r?\n/g, ' ' );
}

/**
 * Credit weight for a row's served model, falling back to its config's model.
 *
 * @param {string} config Config id.
 * @param {string} model  Served model id.
 * @return {number | undefined} Weight, or undefined when neither is known.
 */
function modelWeightFor( config, model ) {
	const configModel = CONFIGS[ /** @type {keyof typeof CONFIGS} */ ( config ) ]?.model;
	return (
		MODEL_WEIGHTS[ /** @type {keyof typeof MODEL_WEIGHTS} */ ( model ) ] ??
		MODEL_WEIGHTS[ /** @type {keyof typeof MODEL_WEIGHTS} */ ( configModel ) ]
	);
}

export function pairRows( rows, pricing ) {
	/** @type {Map<string, { A?: ResultRow, B?: ResultRow }>} */
	const byKey = new Map();
	for ( const row of rows ) {
		const key = `${ row.config }|${ row.prompt_id }`;
		const entry = byKey.get( key ) ?? {};
		entry[ row.variant ] = row;
		byKey.set( key, entry );
	}
	const pairs = [];
	let unpaired = 0;
	for ( const { A, B } of byKey.values() ) {
		if ( ! A || ! B ) {
			unpaired += 1;
			continue;
		}
		const weight = modelWeightFor( B.config, B.model );
		const price = priceFor( pricing, CONFIGS[ /** @type {keyof typeof CONFIGS} */ ( B.config ) ]?.model ?? B.model );
		const weightedIn = sum( B.calls.map( ( c ) => ( c.input_overhead_tokens ?? 0 ) * schemaTokenMultiplier( c.usage ) ) );
		const dPrompt = B.input_overhead_tokens ?? 0;
		const dCompletion = B.output_overhead_tokens ?? 0;
		const dCredits = ( ( weightedIn + dCompletion ) * weight ) / TOKENS_PER_CREDIT;
		const dUsd = ( weightedIn * price.input + dCompletion * price.output ) / 1e6;
		const check = checkSuggestions( B.suggestions );
		pairs.push( {
			config: B.config,
			prompt_id: B.prompt_id,
			category: B.category,
			d_prompt_tokens: dPrompt,
			d_completion_tokens: dCompletion,
			d_credits: dCredits,
			d_pct: A.totals.credits_raw > 0 ? ( 100 * dCredits ) / A.totals.credits_raw : 0,
			d_usd: dUsd,
			base_credits: A.totals.credits_raw,
			base_usd: A.totals.usd,
			observed: {
				input_tokens: B.totals.input_tokens - A.totals.input_tokens,
				cache_write: B.totals.cache_write - A.totals.cache_write,
				cache_read: B.totals.cache_read - A.totals.cache_read,
				completion_tokens: B.totals.output_tokens - A.totals.output_tokens,
				credits_raw: B.totals.credits_raw - A.totals.credits_raw,
			},
			flow_a: A.flow,
			flow_b: B.flow,
			flow_changed: A.flow.join( '>' ) !== B.flow.join( '>' ),
			filled: check.count > 0,
			violation: check.violation,
			reply_chars_a: A.reply_chars,
			reply_chars_b: B.reply_chars,
			latency_a: A.latency_ms,
			latency_b: B.latency_ms,
			suggestions: B.suggestions,
			suggestions_from: B.suggestions_from,
		} );
	}
	return { pairs, unpaired };
}

/**
 * @param {number[]} xs Values.
 * @return {{ median: number, p90: number }} Median and p90.
 */
const mp = ( xs ) => ( { median: median( xs ), p90: quantile( xs, 0.9 ) } );

/**
 * Build every table of the summary.
 *
 * @param {ResultRow[]}                     rows    Rows from results.jsonl.
 * @param {Record<string, any>}             run     run.json.
 * @param {import('./credits.mjs').Pricing} pricing Loaded pricing.json.
 * @return {Record<string, any>} Summary.
 */
export function buildSummary( rows, run, pricing ) {
	const { pairs, unpaired } = pairRows( rows, pricing );
	const configs = [ ...new Set( pairs.map( ( p ) => p.config ) ) ];

	const perMessage = [];
	for ( const config of configs ) {
		for ( const category of [ 'all', ...CATEGORIES ] ) {
			const group = pairs.filter( ( p ) => p.config === config && ( category === 'all' || p.category === category ) );
			if ( group.length === 0 ) {
				continue;
			}
			perMessage.push( {
				config,
				category,
				n: group.length,
				d_prompt_tokens: mp( group.map( ( p ) => p.d_prompt_tokens ) ),
				d_completion_tokens: mp( group.map( ( p ) => p.d_completion_tokens ) ),
				d_credits: mp( group.map( ( p ) => p.d_credits ) ),
				d_pct: mp( group.map( ( p ) => p.d_pct ) ),
				d_usd: mp( group.map( ( p ) => p.d_usd ) ),
			} );
		}
	}

	const monthly = [];
	const quota = [];
	for ( const config of configs ) {
		const group = pairs.filter( ( p ) => p.config === config );
		const d = mp( group.map( ( p ) => p.d_credits ) );
		const dUsd = mp( group.map( ( p ) => p.d_usd ) );
		const base = median( group.map( ( p ) => p.base_credits ) );
		const shape = CONFIGS[ /** @type {keyof typeof CONFIGS} */ ( config ) ]?.shape;
		// Messages lost does not depend on the monthly volume, so it is one row per config.
		/** @type {Record<string, number>} */
		const lost = {};
		for ( const [ tier, limit ] of Object.entries( MONTHLY_LIMITS ) ) {
			lost[ tier ] = base > 0 ? limit / base - limit / ( base + d.median ) : 0;
		}
		quota.push( { config, shape, base_credits_median: base, d_credits_median: d.median, messages_lost: lost } );
		for ( const volume of MONTHLY_VOLUMES ) {
			monthly.push( {
				config,
				shape,
				messages: volume,
				d_credits_median: volume * d.median,
				d_credits_p90: volume * d.p90,
				pct_of_free: ( 100 * volume * d.median ) / MONTHLY_LIMITS.free,
				pct_of_pro: ( 100 * volume * d.median ) / MONTHLY_LIMITS.pro_managed,
				d_usd_median: volume * dUsd.median,
				d_usd_p90: volume * dUsd.p90,
			} );
		}
	}

	const sideEffects = configs.map( ( config ) => {
		const group = pairs.filter( ( p ) => p.config === config );
		const filled = group.filter( ( p ) => p.filled );
		return {
			config,
			n: group.length,
			fill_rate: group.length ? filled.length / group.length : 0,
			violation_rate: filled.length ? group.filter( ( p ) => p.violation ).length / filled.length : 0,
			violations: group.filter( ( p ) => p.violation ).length,
			flow_changes: group.filter( ( p ) => p.flow_changed ).map( ( p ) => p.prompt_id ),
			reply_chars: { a: median( group.map( ( p ) => p.reply_chars_a ) ), b: median( group.map( ( p ) => p.reply_chars_b ) ) },
			latency_ms: { a: median( group.map( ( p ) => p.latency_a ) ), b: median( group.map( ( p ) => p.latency_b ) ) },
			observed_median: {
				input_tokens: median( group.map( ( p ) => p.observed.input_tokens ) ),
				cache_write: median( group.map( ( p ) => p.observed.cache_write ) ),
				cache_read: median( group.map( ( p ) => p.observed.cache_read ) ),
				completion_tokens: median( group.map( ( p ) => p.observed.completion_tokens ) ),
				credits_raw: median( group.map( ( p ) => p.observed.credits_raw ) ),
			},
		};
	} );

	return {
		mode: run.mode,
		run_id: run.run_id,
		git_sha: run.git_sha,
		fixture_sha256: run.fixture_sha256,
		fixture_generated_from: run.fixture_generated_from,
		stopped_reason: run.stopped_reason ?? null,
		spend_usd: run.spend_usd ?? 0,
		unpaired,
		per_message: perMessage,
		monthly,
		quota,
		side_effects: sideEffects,
		tool_set_deltas: run.tool_set_deltas ?? {},
		option_a_deltas: run.option_a_deltas ?? {},
		thresholds: evaluateThresholds( perMessage, sideEffects ),
		suggestions: pairs.map( ( p ) => ( { config: p.config, prompt_id: p.prompt_id, from: p.suggestions_from, suggestions: p.suggestions } ) ),
		pairs,
	};
}

/**
 * Check the agreed thresholds. A hint for the owner, not the decision.
 *
 * @param {any[]} perMessage  Per-message rows.
 * @param {any[]} sideEffects Side-effect rows.
 * @return {{ outcome: string, checks: { name: string, pass: boolean, detail: string }[] }} Result.
 */
export function evaluateThresholds( perMessage, sideEffects ) {
	const checks = [];
	const managed = Object.entries( CONFIGS ).filter( ( [ , c ] ) => c.shape === 'managed' ).map( ( [ id ] ) => id );
	let managedPass = true;
	for ( const config of managed ) {
		const all = perMessage.find( ( r ) => r.config === config && r.category === 'all' );
		const side = sideEffects.find( ( r ) => r.config === config );
		if ( ! all || ! side ) {
			managedPass = false;
			checks.push( { name: `${ config }: measured`, pass: false, detail: 'not in this run' } );
			continue;
		}
		const pairs = [
			[ `${ config }: median Δcredits ≤ ${ THRESHOLDS.managedMedianPct }%`, all.d_pct.median <= THRESHOLDS.managedMedianPct, `${ fmt( all.d_pct.median, 1 ) }%` ],
			[ `${ config }: p90 Δcredits ≤ ${ THRESHOLDS.managedP90Pct }%`, all.d_pct.p90 <= THRESHOLDS.managedP90Pct, `${ fmt( all.d_pct.p90, 1 ) }%` ],
			[ `${ config }: fill rate ≥ ${ THRESHOLDS.minFillRate * 100 }%`, side.fill_rate >= THRESHOLDS.minFillRate, `${ fmt( side.fill_rate * 100, 0 ) }%` ],
			[ `${ config }: violations ≤ ${ THRESHOLDS.maxViolationRate * 100 }%`, side.violation_rate <= THRESHOLDS.maxViolationRate, `${ fmt( side.violation_rate * 100, 0 ) }%` ],
			[ `${ config }: no tool-flow changes`, side.flow_changes.length === 0, side.flow_changes.join( ', ' ) || 'none' ],
		];
		for ( const [ name, pass, detail ] of pairs ) {
			checks.push( { name: String( name ), pass: Boolean( pass ), detail: String( detail ) } );
			managedPass = managedPass && Boolean( pass );
		}
	}
	const own = perMessage.find( ( r ) => r.config === 'ownkey-sonnet' && r.category === 'all' );
	const ownPass = Boolean( own ) && own.d_usd.median <= THRESHOLDS.ownKeyMedianUsd;
	checks.push( {
		name: `ownkey-sonnet: median Δ ≤ $${ THRESHOLDS.ownKeyMedianUsd } per message`,
		pass: ownPass,
		detail: own ? `$${ fmt( own.d_usd.median, 5 ) }` : 'not in this run',
	} );
	let outcome = 'drop';
	if ( managedPass ) {
		outcome = 'ship';
	} else if ( ownPass ) {
		outcome = 'own-key only';
	}
	return { outcome, checks };
}

/**
 * @param {number} n        Number.
 * @param {number} decimals Decimals.
 * @return {string} Formatted value ("–" for NaN).
 */
export function fmt( n, decimals ) {
	return Number.isFinite( n ) ? n.toFixed( decimals ) : '–';
}

/**
 * @param {{ median: number, p90: number }} v        Median and p90.
 * @param {number}                          decimals Decimals.
 * @return {string} "median / p90".
 */
const pair = ( v, decimals ) => `${ fmt( v.median, decimals ) } / ${ fmt( v.p90, decimals ) }`;

/**
 * Render the summary as Markdown for the owner. It holds cost figures, so keep it
 * private: never paste it into a public issue, PR or comment.
 *
 * @param {Record<string, any>} s Summary from buildSummary().
 * @return {string} Markdown.
 */
export function renderMarkdown( s ) {
	const out = [];
	out.push( '## #1135: cost of model-generated suggested next steps' );
	out.push( '' );
	if ( s.mode === 'mock' ) {
		out.push( '> **Mock run.** Token counts are synthetic (about 4 characters per token) and no model was called. These figures only check the harness.' );
		out.push( '' );
	} else if ( s.mode === 'count' ) {
		out.push( '> **Count run.** Schema overhead is exact (`count_tokens`); turns, cache counts and suggestions are mocked, so Δ % of A and the monthly shares use mock base costs.' );
		out.push( '' );
	}
	out.push( `Run \`${ s.run_id }\`, mode \`${ s.mode }\`, plugin at \`${ String( s.git_sha ).slice( 0, 7 ) }\`, fixture from \`${ String( s.fixture_generated_from ).slice( 0, 7 ) }\` (sha-256 \`${ String( s.fixture_sha256 ).slice( 0, 12 ) }\`). List-price spend: $${ fmt( s.spend_usd, 2 ) }.` );
	if ( s.stopped_reason ) {
		out.push( '' );
		out.push( `**Stopped early:** ${ s.stopped_reason }` );
	}
	if ( s.unpaired > 0 ) {
		out.push( '' );
		out.push( `${ s.unpaired } prompt(s) have only one variant and are left out.` );
	}
	out.push( '' );
	out.push( 'Δ = variant B (with `suggestions`) minus variant A (today). Headline cost = exact schema overhead on every call plus the tokens of the emitted suggestions, billed with the Worker formula `(in + out + 1.25·write + 0.1·read) × weight / 2000`. Values are median / p90 across prompts.' );
	out.push( '' );

	out.push( '### Per message' );
	out.push( '' );
	out.push( '| Config | Category | n | Δ prompt tokens | Δ completion tokens | Δ credits | Δ % of A | Δ USD |' );
	out.push( '|---|---|---|---|---|---|---|---|' );
	for ( const r of s.per_message ) {
		out.push( `| ${ r.config } | ${ r.category } | ${ r.n } | ${ pair( r.d_prompt_tokens, 0 ) } | ${ pair( r.d_completion_tokens, 0 ) } | ${ pair( r.d_credits, 3 ) } | ${ pair( r.d_pct, 1 ) } | ${ pair( r.d_usd, 5 ) } |` );
	}
	out.push( '' );

	out.push( '### Per month' );
	out.push( '' );
	out.push( 'Own-key sites are not metered, so they get USD only.' );
	out.push( '' );
	out.push( '| Config | Messages / month | Δ credits (median / p90) | % of free 100 | % of pro 500 | Δ USD (median / p90) |' );
	out.push( '|---|---|---|---|---|---|' );
	for ( const r of s.monthly ) {
		const metered = r.shape === 'managed';
		out.push(
			`| ${ r.config } | ${ r.messages } | ${ metered ? `${ fmt( r.d_credits_median, 2 ) } / ${ fmt( r.d_credits_p90, 2 ) }` : 'n/a' } | ${ metered ? `${ fmt( r.pct_of_free, 1 ) }%` : 'n/a' } | ${ metered ? `${ fmt( r.pct_of_pro, 1 ) }%` : 'n/a' } | $${ fmt( r.d_usd_median, 4 ) } / $${ fmt( r.d_usd_p90, 4 ) } |`
		);
	}
	out.push( '' );

	out.push( '### Messages lost to quota' );
	out.push( '' );
	out.push( 'Messages lost per month = L/A − L/(A+Δ), with A the median credits per message today, Δ the median increase and L the monthly allowance. It does not depend on how many messages a site sends.' );
	out.push( '' );
	out.push( '| Config | A: credits per message today | Δ credits per message | Lost of free 100 | Lost of pro 500 |' );
	out.push( '|---|---|---|---|---|' );
	for ( const r of s.quota.filter( ( q ) => q.shape === 'managed' ) ) {
		out.push( `| ${ r.config } | ${ fmt( r.base_credits_median, 3 ) } | ${ fmt( r.d_credits_median, 3 ) } | ${ fmt( r.messages_lost.free, 2 ) } | ${ fmt( r.messages_lost.pro_managed, 2 ) } |` );
	}
	out.push( '' );

	out.push( '### Side effects (single-sample A/B, noisy)' );
	out.push( '' );
	out.push( '| Config | n | Fill rate | Violations | Flow changes | Reply chars A → B | Latency ms A → B | Observed Δ input / write / read / completion | Observed Δ credits |' );
	out.push( '|---|---|---|---|---|---|---|---|---|' );
	for ( const r of s.side_effects ) {
		const o = r.observed_median;
		out.push(
			`| ${ r.config } | ${ r.n } | ${ fmt( r.fill_rate * 100, 0 ) }% | ${ r.violations } (${ fmt( r.violation_rate * 100, 0 ) }%) | ${ r.flow_changes.length ? r.flow_changes.join( ', ' ) : 'none' } | ${ fmt( r.reply_chars.a, 0 ) } → ${ fmt( r.reply_chars.b, 0 ) } | ${ fmt( r.latency_ms.a, 0 ) } → ${ fmt( r.latency_ms.b, 0 ) } | ${ fmt( o.input_tokens, 0 ) } / ${ fmt( o.cache_write, 0 ) } / ${ fmt( o.cache_read, 0 ) } / ${ fmt( o.completion_tokens, 0 ) } | ${ fmt( o.credits_raw, 3 ) } |`
		);
	}
	out.push( '' );

	out.push( '### Schema overhead per tool set' );
	out.push( '' );
	out.push( '| Config | Tool set | Δ input tokens per call |' );
	out.push( '|---|---|---|' );
	for ( const [ config, sets ] of Object.entries( s.tool_set_deltas ) ) {
		for ( const [ key, delta ] of Object.entries( /** @type {Record<string, number>} */ ( sets ) ) ) {
			out.push( `| ${ config } | ${ key.split( ',' ).length } tool(s): ${ key } | ${ delta } |` );
		}
		if ( typeof s.option_a_deltas[ config ] === 'number' ) {
			out.push( `| ${ config } | full set, \`chat_response\` only (option a) | ${ s.option_a_deltas[ config ] } |` );
		}
	}
	out.push( '' );

	out.push( '### Against the agreed thresholds' );
	out.push( '' );
	for ( const c of s.thresholds.checks ) {
		out.push( `- ${ c.pass ? 'Pass' : 'Fail' }: ${ c.name } (${ c.detail })` );
	}
	out.push( '' );
	out.push( `Computed outcome: **${ s.thresholds.outcome }** (a hint; the owner decides).` );
	out.push( '' );

	out.push( '### Suggestions emitted' );
	out.push( '' );
	out.push( '| Config | Prompt | From | Suggestions |' );
	out.push( '|---|---|---|---|' );
	for ( const r of s.suggestions ) {
		const list = Array.isArray( r.suggestions ) ? r.suggestions.map( mdCell ).join( ' · ' ) : '(none)';
		out.push( `| ${ r.config } | ${ r.prompt_id } | ${ r.from ?? '–' } | ${ list } |` );
	}
	out.push( '' );
	out.push( '### Decision' );
	out.push( '' );
	out.push( 'Ship / own-key only / drop: ______' );
	out.push( '' );
	return out.join( '\n' );
}

/**
 * Read a run directory and write summary.json and summary.md into it.
 *
 * @param {string} dir     Run directory.
 * @param {import('./credits.mjs').Pricing} [pricing] Pricing (defaults to pricing.json).
 * @return {Record<string, any>} Summary.
 */
export function writeReport( dir, pricing ) {
	const prices = pricing ?? JSON.parse( fs.readFileSync( path.join( here, 'pricing.json' ), 'utf8' ) );
	const run = JSON.parse( fs.readFileSync( path.join( dir, 'run.json' ), 'utf8' ) );
	const rows = fs
		.readFileSync( path.join( dir, 'results.jsonl' ), 'utf8' )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => JSON.parse( line ) );
	const summary = buildSummary( rows, run, prices );
	fs.writeFileSync( path.join( dir, 'summary.json' ), JSON.stringify( summary, null, 2 ) + '\n' );
	fs.writeFileSync( path.join( dir, 'summary.md' ), renderMarkdown( summary ) );
	return summary;
}

if ( process.argv[ 1 ] && import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	const dir = process.argv[ 2 ];
	if ( ! dir ) {
		console.error( 'Usage: node bench/chat-suggestions/report.mjs <run directory>' );
		process.exitCode = 1;
	} else {
		writeReport( path.resolve( dir ) );
		console.log( `Wrote ${ path.join( dir, 'summary.md' ) }` );
	}
}
