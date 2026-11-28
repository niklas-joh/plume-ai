/// <reference types="@cloudflare/workers-types" />
// Tests for the #1135 cost harness (plume-proxy/bench/chat-suggestions/). No network:
// global fetch throws unless a test swaps in a local stub.

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import worker, { DEFAULT_MODEL_TOKEN_WEIGHT, DEFAULT_TIER_MODELS } from '../../src/index';
import {
	CACHE_PRICE_MULTIPLIERS,
	MONTHLY_CREDIT_LIMITS,
	TOKENS_PER_CREDIT as WORKER_TOKENS_PER_CREDIT,
	rawChatCreditUnits as workerRawChatCreditUnits,
} from '../../src/credits';
import { makeEnv } from '../helpers/kv-mock';
import {
	CLAUDE_CACHE_MULTIPLIERS,
	CONFIGS,
	MODEL_WEIGHTS,
	MONTHLY_LIMITS,
	TOKENS_PER_CREDIT,
	callCredits,
	rawChatCreditUnits,
} from '../../bench/chat-suggestions/credits.mjs';
import { buildBody, systemField, toClaudeTools, toProxyTools, CACHE_MIN_CHARS } from '../../bench/chat-suggestions/body.mjs';
import { appendToolExchange, createExecutor, phpJsonEncode, runTurn } from '../../bench/chat-suggestions/loop.mjs';
import { createMockClient, DEFAULT_MOCK_SUGGESTIONS } from '../../bench/chat-suggestions/anthropic.mjs';
import { applySuggestionsVariant, checkSuggestions, SUGGESTIONS_PROPERTY } from '../../bench/chat-suggestions/variant.mjs';
import { inputOverheadForTurn, median, quantile, toolSetKey } from '../../bench/chat-suggestions/stats.mjs';
import { main as runMain, validateFixture } from '../../bench/chat-suggestions/run.mjs';
import { assertDevWorkerUrl, main as workerCheckMain } from '../../bench/chat-suggestions/worker-check.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const benchDir = path.join( here, '..', '..', 'bench', 'chat-suggestions' );
const readJson = ( file ) => JSON.parse( fs.readFileSync( file, 'utf8' ) );
const fixture = readJson( path.join( here, 'fixtures', 'request-fixture.json' ) );
const site = readJson( path.join( benchDir, 'site-fixture.json' ) );
const prompts = readJson( path.join( benchDir, 'prompts.json' ) ).prompts;
const promptById = ( id ) => prompts.find( ( p ) => p.id === id );

const SITE_TOKEN = 'deadbeef1234567890abcdef1234567890abcdef1234567890abcdef12345678';
const CANARY = 'sk-ant-canary-5f0c9a1b2d3e4f';

let networkFetch;
beforeEach( () => {
	networkFetch = vi.fn( () => {
		throw new Error( 'network access in a harness test' );
	} );
	vi.stubGlobal( 'fetch', networkFetch );
} );
afterEach( () => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
} );

/** A client that answers each call from a list of content-block arrays. */
function scriptedClient( responses ) {
	const bodies = [];
	return {
		bodies,
		async messages( body ) {
			bodies.push( structuredClone( body ) );
			const content = responses[ Math.min( bodies.length - 1, responses.length - 1 ) ];
			return { content, usage: { input_tokens: 10, output_tokens: 5 }, stop_reason: 'tool_use', model: body.model };
		},
	};
}
const toolUse = ( id, name, input = {} ) => ( { type: 'tool_use', id, name, input } );

describe( 'credit contract with src/credits.ts', () => {
	const cases = [
		[ 0, 0, 1, undefined ],
		[ 1000, 200, 1, undefined ],
		[ 8600, 1300, 3, undefined ],
		[ 500, 50, 3, { provider: 'claude', cacheWriteTokens: 3000 } ],
		[ 200, 40, 1, { provider: 'claude', cacheReadTokens: 2500 } ],
		[ 123, 45, 0.1, { provider: 'claude', cacheWriteTokens: 10, cacheReadTokens: 20 } ],
	];

	it.each( cases )( 'rawChatCreditUnits(%s, %s, %s) matches the Worker', ( input, output, weight, cache ) => {
		expect( rawChatCreditUnits( input, output, weight, cache ) ).toBe( workerRawChatCreditUnits( input, output, weight, cache ) );
	} );

	it( 'callCredits() bills a usage block the way the Worker does', () => {
		const usage = { input_tokens: 900, output_tokens: 120, cache_creation_input_tokens: 2600, cache_read_input_tokens: 0 };
		expect( callCredits( usage, 3 ) ).toBe(
			workerRawChatCreditUnits( 900, 120, 3, { provider: 'claude', cacheWriteTokens: 2600, cacheReadTokens: 0 } )
		);
	} );

	it( 'mirrors the weights, cache multipliers, credit size and monthly limits', () => {
		for ( const [ model, weight ] of Object.entries( MODEL_WEIGHTS ) ) {
			expect( weight ).toBe( DEFAULT_MODEL_TOKEN_WEIGHT[ model ] );
		}
		expect( CLAUDE_CACHE_MULTIPLIERS ).toEqual( CACHE_PRICE_MULTIPLIERS.claude );
		expect( TOKENS_PER_CREDIT ).toBe( WORKER_TOKENS_PER_CREDIT );
		expect( MONTHLY_LIMITS ).toEqual( MONTHLY_CREDIT_LIMITS );
	} );

	it( 'measures models the managed service serves', () => {
		for ( const config of Object.values( CONFIGS ) ) {
			expect( DEFAULT_TIER_MODELS.claude.pro_managed ).toContain( config.model );
			expect( MODEL_WEIGHTS[ config.model ] ).toBeGreaterThan( 0 );
		}
	} );
} );

describe( 'request body parity', () => {
	/** Send the plugin's ProxyClient payload through the real Worker and capture the upstream body. */
	async function workerUpstreamBody( { model, messages, tools } ) {
		const env = makeEnv();
		await env.USAGE_KV.put(
			`site:${ SITE_TOKEN }`,
			JSON.stringify( { site_url: 'https://example.com', tier: 'pro_managed', created_at: Date.now() } )
		);
		let captured = null;
		vi.stubGlobal(
			'fetch',
			vi.fn( async ( url, init ) => {
				expect( String( url ) ).toBe( 'https://api.anthropic.com/v1/messages' );
				captured = JSON.parse( init.body );
				return new Response(
					JSON.stringify( { content: [ { type: 'text', text: 'ok' } ], usage: { input_tokens: 10, output_tokens: 5 } } ),
					{ status: 200 }
				);
			} )
		);
		const response = await worker.fetch(
			new Request( 'https://worker.example.com/v1/chat', {
				method: 'POST',
				headers: { Authorization: `Bearer ${ SITE_TOKEN }`, 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					messages,
					provider: 'claude',
					feature: 'chat',
					model,
					max_tokens: fixture.max_tokens,
					system: systemField( fixture.system ),
					tools: toProxyTools( tools ),
				} ),
			} ),
			env
		);
		expect( response.status ).toBe( 200 );
		return captured;
	}

	const history = [
		{ role: 'user', content: promptById( 'qa-05' ).prompt },
		{ role: 'assistant', content: [ toolUse( 'toolu_1', 'search_posts', { query: 'tomatoes' } ) ] },
		{ role: 'user', content: [ { type: 'tool_result', tool_use_id: 'toolu_1', content: '{"posts":[]}' } ] },
	];

	it.each( [
		[ 'managed-haiku', 'A' ],
		[ 'managed-sonnet', 'A' ],
		[ 'managed-sonnet', 'B' ],
	] )( 'buildBody("managed") equals what the Worker sends upstream (%s, variant %s)', async ( configId, variant ) => {
		const { model } = CONFIGS[ configId ];
		const tools = variant === 'B' ? applySuggestionsVariant( fixture.tools ) : fixture.tools;
		const upstream = await workerUpstreamBody( { model, messages: history, tools } );
		expect( buildBody( 'managed', { model, system: fixture.system, messages: history, tools, maxTokens: fixture.max_tokens } ) ).toEqual( upstream );
	} );

	it( 'managed bodies have no tool_choice and cache only the last tool', () => {
		const body = buildBody( 'managed', { model: 'claude-sonnet-4-6', system: fixture.system, messages: history, tools: fixture.tools } );
		expect( body ).not.toHaveProperty( 'tool_choice' );
		expect( body.max_tokens ).toBe( 8000 );
		const tools = body.tools;
		expect( tools.at( -1 ).cache_control ).toEqual( { type: 'ephemeral' } );
		expect( tools.slice( 0, -1 ).every( ( t ) => ! ( 'cache_control' in t ) ) ).toBe( true );
		expect( toClaudeTools( toProxyTools( fixture.tools ) ) ).toEqual( tools );
	} );

	it( 'own-key bodies force a tool call and keep the requested max_tokens', () => {
		const body = buildBody( 'ownkey', { model: 'claude-sonnet-4-6', system: fixture.system, messages: history, tools: fixture.tools, maxTokens: 8192 } );
		expect( body.tool_choice ).toEqual( { type: 'any' } );
		expect( body.max_tokens ).toBe( 8192 );
		expect( body.tools.at( -1 ).cache_control ).toEqual( { type: 'ephemeral' } );
		expect( body.tools.slice( 0, -1 ).every( ( t ) => ! ( 'cache_control' in t ) ) ).toBe( true );
		// The fixture's own tools are not mutated by adding cache_control.
		expect( fixture.tools.some( ( t ) => 'cache_control' in t ) ).toBe( false );
	} );

	it( 'caches the system prompt only above CACHE_MIN_CHARS, as build_system_field() does', () => {
		expect( systemField( 'short' ) ).toBe( 'short' );
		const long = 'x'.repeat( CACHE_MIN_CHARS + 1 );
		expect( systemField( long ) ).toEqual( [ { type: 'text', text: long, cache_control: { type: 'ephemeral' } } ] );
		expect( systemField( 'é'.repeat( CACHE_MIN_CHARS ) ) ).toBe( 'é'.repeat( CACHE_MIN_CHARS ) );
	} );

	it( 'leaves tool_choice out of a body without tools', () => {
		const body = buildBody( 'ownkey', { model: 'm', system: 's', messages: [], tools: [] } );
		expect( body ).not.toHaveProperty( 'tools' );
		expect( body ).not.toHaveProperty( 'tool_choice' );
	} );
} );

describe( 'loop parity with send_message()', () => {
	const mock = createMockClient( { prompts, site } );
	const turnFor = ( id, variant, shape = 'managed' ) =>
		runTurn( {
			prompt: promptById( id ).prompt,
			client: mock,
			shape,
			model: 'claude-haiku-4-5-20251001',
			fixture,
			tools: variant === 'B' ? applySuggestionsVariant( fixture.tools ) : fixture.tools,
			executor: createExecutor( site ),
		} );

	it.each( [ 'edit-01', 'edit-02', 'edit-03', 'edit-04' ] )(
		'%s keeps the suggestions from plan_update although the turn ends on submit_post_content',
		async ( id ) => {
			const turn = await turnFor( id, 'B' );
			expect( turn.exit ).toBe( 'pending_approval' );
			expect( turn.tools_called.slice( -2 ) ).toEqual( [ 'plan_update', 'submit_post_content' ] );
			expect( turn.suggestions_from ).toBe( 'plan_update' );
			expect( turn.suggestions ).toEqual( [ ...DEFAULT_MOCK_SUGGESTIONS ] );
			const planUpdate = promptById( id ).mock_flow.find( ( s ) => s.tool === 'plan_update' );
			expect( turn.reply ).toBe( planUpdate.input.analysis );
			// The forced call offers submit_post_content only, so it carries no overhead.
			expect( turn.calls.at( -1 ).tool_set ).toEqual( [ 'submit_post_content' ] );
		}
	);

	it( 'takes suggestions from plan_post on a pending_approval exit', async () => {
		const turn = await turnFor( 'plan-04', 'B' );
		expect( turn.exit ).toBe( 'pending_approval' );
		expect( turn.suggestions_from ).toBe( 'plan_post' );
		expect( turn.suggestions ).toEqual( [ ...DEFAULT_MOCK_SUGGESTIONS ] );
	} );

	it( 'reports no suggestions for variant A', async () => {
		const turn = await turnFor( 'qa-05', 'A' );
		expect( turn.exit ).toBe( 'chat_response' );
		expect( turn.suggestions ).toBeNull();
		expect( turn.suggestions_from ).toBeNull();
	} );

	it.each( prompts.map( ( p ) => [ p.id ] ) )( '%s mock flow finishes within the cap and as expected', async ( id ) => {
		const prompt = promptById( id );
		for ( const shape of [ 'managed', 'ownkey' ] ) {
			const turn = await turnFor( id, 'B', shape );
			expect( turn.calls.length ).toBeLessThanOrEqual( fixture.max_tool_iterations );
			expect( turn.calls.length ).toBe( prompt.mock_flow.length );
			const last = prompt.mock_flow.at( -1 ).tool;
			expect( turn.exit ).toBe( last === 'chat_response' ? 'chat_response' : 'pending_approval' );
			expect( turn.suggestions ).toEqual( [ ...DEFAULT_MOCK_SUGGESTIONS ] );
		}
	} );

	it( 'strips a single-use tool after it was called, even when it failed', async () => {
		const client = scriptedClient( [
			[ toolUse( 't1', 'plan_post', { analysis: 'a', title: 'T' } ) ],
			[ toolUse( 't2', 'chat_response', { message: 'done' } ) ],
		] );
		const turn = await runTurn( { prompt: 'x', client, shape: 'managed', model: 'm', fixture, tools: fixture.tools, executor: createExecutor( site ) } );
		expect( turn.exit ).toBe( 'chat_response' );
		expect( turn.calls[ 0 ].tool_set ).toContain( 'plan_post' );
		expect( turn.calls[ 1 ].tool_set ).not.toContain( 'plan_post' );
		expect( turn.calls[ 1 ].tool_set ).toContain( 'plan_update' );
		const result = JSON.parse( client.bodies[ 1 ].messages.at( -1 ).content[ 0 ].content );
		expect( result ).toEqual( { error: 'The full post content (content) is required.' } );
	} );

	it( 'stops at the iteration cap', async () => {
		const client = scriptedClient( [ [ toolUse( 't', 'get_site_info' ) ] ] );
		const turn = await runTurn( { prompt: 'x', client, shape: 'managed', model: 'm', fixture, tools: fixture.tools, executor: createExecutor( site ) } );
		expect( turn.exit ).toBe( 'max_iterations' );
		expect( turn.calls ).toHaveLength( fixture.max_tool_iterations );
	} );

	it( 'ends on a response without tool calls', async () => {
		const client = scriptedClient( [ [ { type: 'text', text: 'plain' } ] ] );
		const turn = await runTurn( { prompt: 'x', client, shape: 'ownkey', model: 'm', fixture, tools: fixture.tools, executor: createExecutor( site ) } );
		expect( turn ).toMatchObject( { exit: 'text', reply: 'plain', suggestions: null } );
	} );

	it( 'answers an unknown post id with "Post not found."', () => {
		const exec = createExecutor( site );
		expect( exec( 'get_post_content', { post_id: 999 } ) ).toEqual( { error: 'Post not found.' } );
		expect( exec( 'no_such_tool', {} ) ).toEqual( { error: 'Unknown tool: no_such_tool' } );
	} );

	it( 'rebuilds tool_use blocks for managed history and keeps raw content for own-key', () => {
		const content = [ { type: 'text', text: 'Let me look.' }, toolUse( 'a', 'search_posts', { query: 'compost' } ) ];
		const results = { a: { posts: [ { permalink: 'https://smallplot.example/composting/' } ] } };
		const managed = appendToolExchange( [], 'managed', content, results );
		const ownkey = appendToolExchange( [], 'ownkey', content, results );
		expect( managed[ 0 ].content ).toEqual( [ toolUse( 'a', 'search_posts', { query: 'compost' } ) ] );
		expect( ownkey[ 0 ].content ).toEqual( content );
		expect( managed[ 1 ] ).toEqual( ownkey[ 1 ] );
		expect( managed[ 1 ].content[ 0 ].content ).toBe( '{"posts":[{"permalink":"https:\\/\\/smallplot.example\\/composting\\/"}]}' );
	} );

	it( 'encodes tool results like wp_json_encode()', () => {
		expect( phpJsonEncode( { a: 'é/–' } ) ).toBe( '{"a":"\\u00e9\\/\\u2013"}' );
		expect( phpJsonEncode( [] ) ).toBe( '[]' );
	} );
} );

describe( 'variant', () => {
	const before = structuredClone( fixture.tools );
	const variant = applySuggestionsVariant( fixture.tools );
	const byName = ( tools, name ) => tools.find( ( t ) => t.name === name );

	it( 'adds suggestions to the three reply tools only, straight after the reply field', () => {
		expect( Object.keys( byName( variant, 'chat_response' ).input_schema.properties ) ).toEqual( [ 'message', 'suggestions' ] );
		expect( Object.keys( byName( variant, 'plan_post' ).input_schema.properties ).slice( 0, 2 ) ).toEqual( [ 'analysis', 'suggestions' ] );
		expect( Object.keys( byName( variant, 'plan_update' ).input_schema.properties ).slice( 0, 2 ) ).toEqual( [ 'analysis', 'suggestions' ] );
		for ( const tool of variant ) {
			const has = 'suggestions' in tool.input_schema.properties;
			expect( has ).toBe( [ 'chat_response', 'plan_post', 'plan_update' ].includes( tool.name ) );
			if ( has ) {
				expect( tool.input_schema.properties.suggestions ).toEqual( SUGGESTIONS_PROPERTY );
			}
		}
		expect( byName( variant, 'submit_post_content' ) ).toEqual( byName( before, 'submit_post_content' ) );
	} );

	it( 'leaves required unchanged and does not mutate its input', () => {
		for ( const tool of variant ) {
			expect( tool.input_schema.required ).toEqual( byName( before, tool.name ).input_schema.required );
		}
		expect( fixture.tools ).toEqual( before );
	} );

	it( 'variant A is the fixture as exported', () => {
		expect( applySuggestionsVariant( fixture.tools, [] ) ).toEqual( fixture.tools );
		expect( fixture.tools.some( ( t ) => 'suggestions' in t.input_schema.properties ) ).toBe( false );
	} );

	it( 'flags suggestions that break the schema limits', () => {
		expect( checkSuggestions( null ) ).toEqual( { count: 0, violation: false } );
		expect( checkSuggestions( [ 'a', 'b' ] ) ).toEqual( { count: 2, violation: false } );
		expect( checkSuggestions( [ 'a', 'b', 'c', 'd' ] ).violation ).toBe( true );
		expect( checkSuggestions( [ 'x'.repeat( 61 ) ] ).violation ).toBe( true );
		expect( checkSuggestions( 'Write SEO fields' ).violation ).toBe( true );
	} );
} );

describe( 'stats', () => {
	const oneToTen = [ 10, 9, 8, 7, 6, 5, 4, 3, 2, 1 ];

	it( 'computes type 7 quantiles', () => {
		expect( median( oneToTen ) ).toBe( 5.5 );
		expect( quantile( oneToTen, 0.9 ) ).toBeCloseTo( 9.1, 10 );
		expect( quantile( [ 1, 2, 3, 4 ], 0.25 ) ).toBeCloseTo( 1.75, 10 );
		expect( quantile( [ 7 ], 0.9 ) ).toBe( 7 );
		expect( Number.isNaN( median( [] ) ) ).toBe( true );
	} );

	it( 'sums the per-tool-set overhead over a turn', () => {
		const full = toolSetKey( [ 'chat_response', 'plan_update', 'submit_post_content' ] );
		const forced = toolSetKey( [ 'submit_post_content' ] );
		const calls = [ { tool_set_key: full }, { tool_set_key: full }, { tool_set_key: full }, { tool_set_key: forced } ];
		expect( inputOverheadForTurn( calls, { [ full ]: 210, [ forced ]: 0 } ) ).toBe( 630 );
		expect( () => inputOverheadForTurn( calls, { [ full ]: 210 } ) ).toThrow( /No token delta/ );
	} );
} );

describe( 'safety', () => {
	let tmp;
	let lines;
	const log = ( line ) => lines.push( line );
	beforeEach( () => {
		tmp = fs.mkdtempSync( path.join( os.tmpdir(), 'plume-1135-' ) );
		lines = [];
	} );
	afterEach( () => {
		fs.rmSync( tmp, { recursive: true, force: true } );
	} );
	const outputText = () =>
		lines.join( '\n' ) +
		( fs.existsSync( path.join( tmp, 'out' ) )
			? fs.readdirSync( path.join( tmp, 'out' ) ).map( ( f ) => fs.readFileSync( path.join( tmp, 'out', f ), 'utf8' ) ).join( '\n' )
			: '' );

	it( 'mock mode runs end to end without any fetch and writes the results tables', async () => {
		const fetchImpl = vi.fn();
		const code = await runMain( [ '--out', path.join( tmp, 'out' ) ], {}, { fetchImpl, log, root: tmp } );
		expect( code ).toBe( 0 );
		expect( fetchImpl ).not.toHaveBeenCalled();
		expect( networkFetch ).not.toHaveBeenCalled();
		const out = path.join( tmp, 'out' );
		const rows = fs.readFileSync( path.join( out, 'results.jsonl' ), 'utf8' ).trim().split( '\n' );
		expect( rows ).toHaveLength( 20 * 2 * 3 );
		const md = fs.readFileSync( path.join( out, 'summary.md' ), 'utf8' );
		for ( const heading of [ '### Per message', '### Per month', '### Side effects', '### Schema overhead per tool set', '### Suggestions emitted', '### Decision' ] ) {
			expect( md ).toContain( heading );
		}
		expect( md ).toContain( '**Mock run.**' );
		expect( md ).toMatch( /\| managed-haiku \| all \| 20 \| \d+ \/ \d+ \|/ );
		expect( md ).toMatch( /\| ownkey-sonnet \| 300 \| n\/a \|/ );
		const run = readJson( path.join( out, 'run.json' ) );
		expect( run.fixture_sha256 ).toMatch( /^[0-9a-f]{64}$/ );
		const summary = readJson( path.join( out, 'summary.json' ) );
		expect( summary.side_effects.every( ( s ) => s.fill_rate === 1 && s.flow_changes.length === 0 ) ).toBe( true );
	} );

	it( 'live mode exits before any fetch without PLUME_BENCH_ALLOW_SPEND=1', async () => {
		const fetchImpl = vi.fn();
		const confirm = vi.fn( async () => true );
		const code = await runMain( [ '--mode=live', '--yes', '--out', path.join( tmp, 'out' ) ], { CLAUDE_API_KEY: CANARY }, { fetchImpl, confirm, log, root: tmp } );
		expect( code ).toBe( 2 );
		expect( fetchImpl ).not.toHaveBeenCalled();
		expect( confirm ).not.toHaveBeenCalled();
		expect( fs.existsSync( path.join( tmp, 'out' ) ) ).toBe( false );
	} );

	it( 'live mode sends nothing when the confirmation is declined', async () => {
		const fetchImpl = vi.fn();
		const code = await runMain(
			[ '--mode=live', '--fixture', path.join( here, 'fixtures', 'request-fixture.json' ), '--out', path.join( tmp, 'out' ) ],
			{ CLAUDE_API_KEY: CANARY, PLUME_BENCH_ALLOW_SPEND: '1' },
			{ fetchImpl, confirm: async () => false, log, root: tmp }
		);
		expect( code ).toBe( 1 );
		expect( fetchImpl ).not.toHaveBeenCalled();
		expect( lines.join( '\n' ) ).toMatch( /estimated at \$\d+\.\d\d/ );
	} );

	it( 'count and live modes need CLAUDE_API_KEY', async () => {
		const fetchImpl = vi.fn();
		expect( await runMain( [ '--mode=count' ], {}, { fetchImpl, log, root: tmp } ) ).toBe( 2 );
		expect( await runMain( [ '--mode=live' ], { PLUME_BENCH_ALLOW_SPEND: '1' }, { fetchImpl, log, root: tmp } ) ).toBe( 2 );
		expect( fetchImpl ).not.toHaveBeenCalled();
	} );

	it( 'count mode only calls count_tokens and never writes or logs the key', async () => {
		const urls = [];
		const fetchImpl = vi.fn( async ( url, init ) => {
			urls.push( String( url ) );
			expect( init.headers[ 'x-api-key' ] ).toBe( CANARY );
			expect( init.body ).not.toContain( CANARY );
			return new Response( JSON.stringify( { input_tokens: Math.ceil( init.body.length / 4 ) } ), { status: 200 } );
		} );
		const code = await runMain(
			[ '--mode=count', '--configs=managed-haiku', '--fixture', path.join( here, 'fixtures', 'request-fixture.json' ), '--out', path.join( tmp, 'out' ) ],
			{ CLAUDE_API_KEY: CANARY },
			{ fetchImpl, log, root: tmp }
		);
		expect( code ).toBe( 0 );
		expect( urls.length ).toBeGreaterThan( 0 );
		expect( urls.every( ( u ) => u === 'https://api.anthropic.com/v1/messages/count_tokens' ) ).toBe( true );
		expect( outputText() ).not.toContain( CANARY );
	} );

	it( 'redacts the key from API error messages', async () => {
		const fetchImpl = vi.fn( async () => new Response( `{"error":"invalid x-api-key ${ CANARY }"}`, { status: 401 } ) );
		const code = await runMain(
			[ '--mode=count', '--configs=managed-haiku', '--fixture', path.join( here, 'fixtures', 'request-fixture.json' ), '--out', path.join( tmp, 'out' ) ],
			{ CLAUDE_API_KEY: CANARY },
			{ fetchImpl, log, root: tmp }
		);
		expect( code ).toBe( 1 );
		expect( lines.join( '\n' ) ).toContain( '[redacted]' );
		expect( outputText() ).not.toContain( CANARY );
	} );

	it( 'rejects a malformed fixture loudly', () => {
		expect( () => validateFixture( { system: 's', tools: [ { name: 'chat_response', description: 'd', parameters: {} } ] }, 'x.json' ) ).toThrow(
			/Invalid request fixture x\.json/
		);
	} );

	it( 'worker-check refuses every host but the dev Worker', () => {
		expect( assertDevWorkerUrl( 'https://plume-proxy-dev.plumewp.workers.dev' ).hostname ).toBe( 'plume-proxy-dev.plumewp.workers.dev' );
		for ( const url of [
			'https://plume-proxy.plumewp.workers.dev',
			'https://plume-proxy-dev.plumewp.workers.dev.example.com',
			'http://plume-proxy-dev.plumewp.workers.dev',
			'https://plume-proxy-dev.plumewp.workers.dev:8443',
			'https://user:pass@plume-proxy-dev.plumewp.workers.dev',
			'https://staging4.blog.njohansson.eu',
			'not a url',
		] ) {
			expect( () => assertDevWorkerUrl( url ), url ).toThrow( /Refusing/ );
		}
	} );

	it( 'worker-check uses the live-mode spend guard and sends nothing without it', async () => {
		const fetchImpl = vi.fn();
		const confirm = vi.fn( async () => false );
		const env = { CLAUDE_API_KEY: CANARY, PLUME_BENCH_SITE_TOKEN: 'site-token', PLUME_BENCH_ALLOW_SPEND: '1' };
		const fx = [ '--fixture', path.join( here, 'fixtures', 'request-fixture.json' ) ];
		expect( await workerCheckMain( [ ...fx ], env, { fetchImpl, confirm, log, root: tmp } ) ).toBe( 2 );
		expect( await workerCheckMain( [ '--spend', ...fx ], { ...env, PLUME_BENCH_ALLOW_SPEND: undefined }, { fetchImpl, confirm, log, root: tmp } ) ).toBe( 2 );
		expect( await workerCheckMain( [ '--spend', '--url=https://plume-proxy.plumewp.workers.dev', ...fx ], env, { fetchImpl, confirm, log, root: tmp } ) ).toBe( 2 );
		expect( await workerCheckMain( [ '--spend', '--prompts=qa-01,qa-02,qa-03,qa-04', ...fx ], env, { fetchImpl, confirm, log, root: tmp } ) ).toBe( 2 );
		expect( await workerCheckMain( [ '--spend', '--config=ownkey-sonnet', ...fx ], env, { fetchImpl, confirm, log, root: tmp } ) ).toBe( 2 );
		expect( confirm ).not.toHaveBeenCalled();
		expect( await workerCheckMain( [ '--spend', ...fx ], env, { fetchImpl, confirm, log, root: tmp } ) ).toBe( 1 );
		expect( confirm ).toHaveBeenCalledTimes( 1 );
		expect( fetchImpl ).not.toHaveBeenCalled();
		expect( networkFetch ).not.toHaveBeenCalled();
		expect( lines.join( '\n' ) ).not.toContain( CANARY );
	} );
} );
