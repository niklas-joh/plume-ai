/// <reference types="@cloudflare/workers-types" />

// Claude 5.6 models cannot have thinking turned off. These tests cover what the
// Worker sends them, what it does with a reply it must throw away, and what a
// reused prompt costs on each model.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { rawCreditsFor } from '../src/credits';
import {
	buildClaudeRequest,
	refusalFallbackModel,
	CLAUDE_OPUS_4_6,
	CLAUDE_OPUS_5_6,
	CLAUDE_SONNET_4_6,
	CLAUDE_SONNET_5_6,
	THINKING_HEADROOM_TOKENS,
} from '../src/providers';
import { makeEnv } from './helpers/kv-mock';
import { readUsage } from './helpers/usage';
import { makeCtx, readSse, sseResponse, sseText, type SseOut } from './helpers/stream';
import type { Env, ProxyRequest } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'feed'.padEnd( 64, '5' );

const CHAT = {
	messages: [ { role: 'user', content: 'Tell me about my site.' } ],
	provider: 'claude',
	feature: 'chat',
};

const AFTER_A_TOOL = [
	...CHAT.messages,
	{
		role: 'assistant',
		content: [
			{ type: 'thinking', thinking: '', signature: 'sig' },
			{ type: 'tool_use', id: 'toolu_1', name: 'get_site_info', input: {} },
		],
	},
	{
		role: 'user',
		content: [ { type: 'tool_result', tool_use_id: 'toolu_1', content: '{}' } ],
	},
];

const built = ( model: string, messages: unknown ) => {
	const { init } = buildClaudeRequest(
		{ ...CHAT, messages } as unknown as ProxyRequest,
		model,
		1000,
		{ ANTHROPIC_API_KEY: 'k' } as Env
	);
	return {
		headers: init.headers as Record< string, string >,
		body: JSON.parse( init.body as string ),
	};
};

describe( 'a model that always thinks: the request', () => {
	it.each( [ CLAUDE_SONNET_5_6, CLAUDE_OPUS_5_6 ] )(
		'asks %s for low effort with room to think, and no thinking setting',
		( model ) => {
			const { body, headers } = built( model, CHAT.messages );
			expect( body.output_config ).toEqual( { effort: 'low' } );
			expect( body.max_tokens ).toBe( 1000 + THINKING_HEADROOM_TOKENS );
			expect( body ).not.toHaveProperty( 'thinking' );
			expect( headers ).not.toHaveProperty( 'anthropic-beta' );
		}
	);

	it( 'lets the API drop a thinking block it cannot verify when one is given back', () => {
		const { body, headers } = built( CLAUDE_SONNET_5_6, AFTER_A_TOOL );
		expect( body.thinking ).toEqual( {
			type: 'adaptive',
			block_binding: { prefix_mismatch_behavior: 'drop_block' },
		} );
		expect( headers[ 'anthropic-beta' ] ).toBe(
			'thinking-binding-controls-2026-08-01'
		);
		expect( body.messages ).toEqual( AFTER_A_TOOL );
	} );

	it( 'sends none of that to the model that answers a refusal', () => {
		expect( refusalFallbackModel( CLAUDE_SONNET_5_6 ) ).toBe( CLAUDE_SONNET_4_6 );
		expect( refusalFallbackModel( CLAUDE_OPUS_5_6 ) ).toBe( CLAUDE_OPUS_4_6 );
		const { body, headers } = built( CLAUDE_SONNET_4_6, AFTER_A_TOOL );
		expect( body ).not.toHaveProperty( 'thinking' );
		expect( body ).not.toHaveProperty( 'output_config' );
		expect( body.max_tokens ).toBe( 1000 );
		expect( headers ).not.toHaveProperty( 'anthropic-beta' );
	} );
} );

async function makeSite(): Promise< Env > {
	const env = makeEnv();
	await env.USAGE_KV.put(
		`site:${ TOKEN }`,
		JSON.stringify( {
			site_url: 'https://example.com',
			tier: 'free',
			created_at: Date.now(),
		} )
	);
	return env;
}

const post = ( body: Record< string, unknown > ) =>
	new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( body ),
	} );

const reply = ( stopReason: string ) =>
	new Response(
		JSON.stringify( {
			content: [
				{ type: 'tool_use', id: 'toolu_1', name: 'get_site_info', input: {} },
			],
			stop_reason: stopReason,
			usage: { input_tokens: 2000, output_tokens: 100 },
		} ),
		{ status: 200 }
	);

const spent = async ( env: Env ) => ( await readUsage( env, TOKEN ) ).total;

describe( 'a reply whose tool call could not be held to its schema', () => {
	const stub = ( ...stops: string[] ) => {
		const mock = vi.fn( async () =>
			reply( stops[ Math.min( mock.mock.calls.length, stops.length ) - 1 ] )
		);
		vi.stubGlobal( 'fetch', mock );
		return mock;
	};

	it( 'is asked for once more, and only the usable reply is charged', async () => {
		const env = await makeSite();
		const mock = stub( 'schema_enforcement_failed', 'tool_use' );
		const res = await worker.fetch( post( CHAT ), env, makeCtx().ctx );
		expect( res.status ).toBe( 200 );
		expect( mock ).toHaveBeenCalledTimes( 2 );
		// 2,100 tokens on Sonnet 5.6 (weight 2.1).
		expect( await spent( env ) ).toBeCloseTo( ( 2100 * 2.1 ) / 2000, 10 );
	} );

	it( 'fails after the second try, with no tool call passed on and no charge', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const env = await makeSite();
		const mock = stub( 'schema_enforcement_failed' );
		const res = await worker.fetch( post( CHAT ), env, makeCtx().ctx );
		expect( res.status ).toBe( 503 );
		expect( await res.json() ).not.toHaveProperty( 'tool_calls' );
		expect( mock ).toHaveBeenCalledTimes( 2 );
		expect( await spent( env ) ).toBe( 0 );
	} );

	it( 'ends a stream with an error and no final reply, and charges nothing', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const env = await makeSite();
		const events: SseOut[] = [
			{ data: { type: 'message_start', message: { usage: { input_tokens: 2000 } } } },
			{ data: { type: 'content_block_start', index: 0, content_block: { type: 'text', text: 'One moment.' } } },
			{ data: { type: 'message_delta', delta: { stop_reason: 'schema_enforcement_failed' }, usage: { output_tokens: 100 } } },
			{ data: { type: 'message_stop' } },
		];
		vi.stubGlobal(
			'fetch',
			vi.fn( async () => sseResponse( sseText( events ) ) )
		);
		const { ctx, flushWaitUntil } = makeCtx();
		const out = await readSse(
			await worker.fetch( post( { ...CHAT, stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		expect( out.map( ( e ) => e.event ) ).not.toContain( 'done' );
		expect( out.at( -1 )!.event ).toBe( 'error' );
		expect( await spent( env ) ).toBe( 0 );
	} );
} );

describe( 'what a reused prompt costs', () => {
	const read = ( model: string ) =>
		rawCreditsFor(
			'chat',
			{ input_tokens: 0, output_tokens: 0, cache_read_input_tokens: 4000 },
			model,
			'claude',
			{},
			false
		);

	it.each( [
		[ CLAUDE_SONNET_5_6, 0.05 ],
		[ CLAUDE_OPUS_5_6, 0.05 ],
		[ 'claude-sonnet-5-5', 0.05 ],
		[ CLAUDE_SONNET_4_6, 0.1 ],
		[ CLAUDE_OPUS_4_6, 0.1 ],
		[ 'claude-haiku-5-5', 0.1 ],
	] )( 'on %s is %f of the input price', ( model, share ) => {
		// At weight 1, 4,000 tokens at the full price would be 2 credits.
		expect( read( model ) ).toBeCloseTo( 2 * share, 10 );
	} );
} );
