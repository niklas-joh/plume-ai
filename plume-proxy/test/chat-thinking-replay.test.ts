/// <reference types="@cloudflare/workers-types" />

// A chat model that thinks (Claude Sonnet 5.5) expects its thinking blocks back,
// unchanged, with the tool results. The Worker returns the assistant turn to the
// plugin as `assistant_content` and passes the plugin's next request through to
// Claude as it is. Sonnet 5.5 is the default on both chat lists; these tests
// still set the free list through KV config so the list in use is stated here.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { buildClaudeParams, parseClaudeResult, CLAUDE_SONNET_4_6 as SONNET_4_6, CLAUDE_SONNET_5_5 as SONNET_5_5 } from '../src/providers';
import { toClaudeMessages } from '../src/substitution';
import { makeEnv } from './helpers/kv-mock';
import { makeCtx, readSse, sseResponse, sseText } from './helpers/stream';
import {
	THINKING_FIXTURES,
	claudeJson,
	claudeSseMessages,
} from './fixtures/provider-usage';
import type { Env, ProxyRequest } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'feed'.padEnd( 64, '3' );

async function makeSite( freeModel: string ): Promise< Env > {
	const env = makeEnv();
	await env.USAGE_KV.put(
		`site:${ TOKEN }`,
		JSON.stringify( {
			site_url: 'https://example.com',
			tier: 'free',
			created_at: Date.now(),
		} )
	);
	await env.USAGE_KV.put(
		'config:models',
		JSON.stringify( {
			tier_models: { claude: { free: [ freeModel ] } },
		} )
	);
	return env;
}

function chatRequest( body: Record< string, unknown > ): Request {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( body ),
	} );
}

const BASE = {
	messages: [ { role: 'user', content: 'Tell me about my site.' } ],
	provider: 'claude',
	feature: 'chat',
	tools: [
		{
			name: 'get_site_info',
			description: 'Site info',
			input_schema: { type: 'object', properties: {} },
		},
	],
};

interface Sent {
	body: Record< string, unknown >;
}

function stubUpstream( reply: 'sse' | 'json', fixture = THINKING_FIXTURES.summarised ) {
	const sent: Sent[] = [];
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( _url: string, init: RequestInit ) => {
			sent.push( { body: JSON.parse( init.body as string ) } );
			return reply === 'sse'
				? sseResponse( sseText( claudeSseMessages( fixture ) ), {
						signal: init.signal,
				  } )
				: new Response( JSON.stringify( claudeJson( fixture ) ), {
						status: 200,
						headers: { 'Content-Type': 'application/json' },
				  } );
		} )
	);
	return sent;
}

describe( 'chat on a model that thinks: what the Worker asks for', () => {
	it( 'sends between_tools thinking and a constant effort on Sonnet 5.5 chat', () => {
		const params = buildClaudeParams(
			{ ...BASE, model: SONNET_5_5 } as unknown as ProxyRequest,
			SONNET_5_5,
			1000
		);
		expect( params.thinking ).toEqual( { type: 'between_tools' } );
		expect( params.output_config ).toEqual( { effort: 'medium' } );
		expect( params ).not.toHaveProperty( 'temperature' );
		expect( params ).not.toHaveProperty( 'tool_choice' );
	} );

	it.each( [
		SONNET_4_6,
		'claude-haiku-4-5-20251001',
		'claude-opus-4-6',
	] )(
		'sends nothing about thinking or effort to %s in chat',
		( model ) => {
			const params = buildClaudeParams(
				BASE as unknown as ProxyRequest,
				model,
				1000
			);
			expect( params ).not.toHaveProperty( 'thinking' );
			expect( params ).not.toHaveProperty( 'output_config' );
		}
	);

	it( 'sends thinking disabled and no effort to Haiku 5.5 in chat', () => {
		const params = buildClaudeParams(
			BASE as unknown as ProxyRequest,
			'claude-haiku-5-5',
			1000
		);
		expect( params.thinking ).toEqual( { type: 'disabled' } );
		expect( params ).not.toHaveProperty( 'output_config' );
		expect( params ).not.toHaveProperty( 'temperature' );
		expect( params ).not.toHaveProperty( 'tool_choice' );
	} );

	it( 'keeps the one-shot settings for features outside chat', () => {
		const generator = buildClaudeParams(
			{ ...BASE, feature: 'generator' } as unknown as ProxyRequest,
			SONNET_5_5,
			1000
		);
		expect( generator.thinking ).toEqual( { type: 'between_tools' } );
		expect( generator ).not.toHaveProperty( 'output_config' );
		const seo = buildClaudeParams(
			{ ...BASE, feature: 'seo' } as unknown as ProxyRequest,
			'claude-haiku-5-5',
			1000
		);
		expect( seo.thinking ).toEqual( { type: 'disabled' } );
	} );
} );

describe( 'chat on a model that thinks: what the Worker returns', () => {
	it( 'puts the assistant turn in the streamed done body and in the JSON body alike', async () => {
		const env = await makeSite( SONNET_5_5 );

		stubUpstream( 'sse' );
		const { ctx, flushWaitUntil } = makeCtx();
		const events = await readSse(
			await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		const done = events.find( ( e ) => e.event === 'done' )!.data;

		stubUpstream( 'json' );
		const json = ( await (
			await worker.fetch( chatRequest( BASE ), env, makeCtx().ctx )
		 ).json() ) as Record< string, unknown >;

		const expected = [
			{ type: 'thinking', thinking: 'I should look the post up first.', signature: 'EqQBsig-two' },
			{ type: 'text', text: 'Let me check.' },
			{ type: 'tool_use', id: 'toolu_t2', name: 'get_post_content', input: { post_id: 9 } },
		];
		expect( done.assistant_content ).toEqual( expected );
		expect( json.assistant_content ).toEqual( expected );
		// The plugin still gets the plain fields it reads today.
		expect( done.tool_calls ).toEqual( json.tool_calls );
		expect( done.model ).toBe( SONNET_5_5 );
	} );

	it( 'sends the thinking settings upstream and no assistant_content on a reply without thinking', async () => {
		const env = await makeSite( SONNET_5_5 );
		const sent = stubUpstream( 'json', {
			texts: [ 'Hi' ],
			tools: [],
			input: 10,
			output: 2,
		} );
		const res = await worker.fetch( chatRequest( BASE ), env, makeCtx().ctx );
		expect( sent[ 0 ].body.model ).toBe( SONNET_5_5 );
		expect( sent[ 0 ].body.thinking ).toEqual( { type: 'between_tools' } );
		expect( sent[ 0 ].body.output_config ).toEqual( { effort: 'medium' } );
		expect( await res.json() ).not.toHaveProperty( 'assistant_content' );
	} );

	it( 'leaves a Sonnet 4.6 chat reply and request exactly as they were', async () => {
		const env = await makeSite( SONNET_4_6 );
		const sent = stubUpstream( 'json', {
			texts: [],
			tools: [ { id: 'toolu_x', name: 'get_site_info', args: {} } ],
			input: 10,
			output: 2,
		} );
		const res = await worker.fetch( chatRequest( BASE ), env, makeCtx().ctx );
		expect( sent[ 0 ].body ).not.toHaveProperty( 'thinking' );
		expect( sent[ 0 ].body ).not.toHaveProperty( 'output_config' );
		expect( await res.json() ).not.toHaveProperty( 'assistant_content' );
	} );
} );

describe( 'chat on a model that thinks: the next request', () => {
	const assistantTurn = [
		{ type: 'redacted_thinking', data: 'opaque-redacted-data' },
		{ type: 'thinking', thinking: '', signature: 'EqQBsig-one' },
		{ type: 'tool_use', id: 'toolu_t1', name: 'get_site_info', input: {} },
	];
	const history = [
		{ role: 'user', content: 'Tell me about my site.' },
		{ role: 'assistant', content: assistantTurn },
		{
			role: 'user',
			content: [ { type: 'tool_result', tool_use_id: 'toolu_t1', content: '{}' } ],
		},
	];

	it( 'reaches Claude with every thinking block, in order, byte for byte', async () => {
		const env = await makeSite( SONNET_5_5 );
		const sent = stubUpstream( 'json', {
			texts: [ 'Done.' ],
			tools: [],
			input: 10,
			output: 2,
		} );
		await worker.fetch(
			chatRequest( { ...BASE, messages: history } ),
			env,
			makeCtx().ctx
		);
		expect( sent[ 0 ].body.messages ).toEqual( history );
	} );

	it( 'is not rewritten by the history converter either', () => {
		expect(
			toClaudeMessages( history as unknown as ProxyRequest[ 'messages' ] )[ 1 ]
		).toEqual( { role: 'assistant', content: assistantTurn } );
	} );
} );

describe( 'chat on a model that thinks: the assistant turn is built from the reply only', () => {
	it( 'leaves out a tool call with no name or id, as tool_calls does', () => {
		const result = parseClaudeResult( {
			content: [
				{ type: 'thinking', thinking: '', signature: 'sig' },
				{ type: 'tool_use', id: 'toolu_ok', name: 'get_site_info', input: {} },
				{ type: 'tool_use', id: 'toolu_noname', input: {} },
				{ type: 'tool_use', name: 'get_post_content', input: {} },
			],
			stop_reason: 'tool_use',
			usage: { input_tokens: 1, output_tokens: 1 },
		} );
		expect( result.assistant_content?.map( ( b ) => b.type ) ).toEqual( [
			'thinking',
			'tool_use',
		] );
		expect( result.tool_calls?.map( ( t ) => t.id ) ).toEqual( [ 'toolu_ok' ] );
	} );

	it( 'keeps the next request under the body cap when every earlier turn carries the largest signature', () => {
		// The largest thinking a turn can hold is bounded by max_tokens (8,000 for
		// pro_managed); the signature is an encrypted copy of it, so size it generously
		// at 8 bytes a token, then replay the four earlier turns a five call loop holds.
		const signature = 'S'.repeat( 8_000 * 8 );
		const turn = [
			{ type: 'thinking', thinking: '', signature },
			{ type: 'tool_use', id: 'toolu_1', name: 'get_site_info', input: {} },
		];
		const history = [ { role: 'user', content: 'Hello' } ];
		for ( let i = 0; i < 4; i++ ) {
			history.push(
				{ role: 'assistant', content: turn as unknown as string },
				{ role: 'user', content: [ { type: 'tool_result', tool_use_id: 'toolu_1', content: '{}' } ] as unknown as string }
			);
		}
		// 512 KB: a generous sanity ceiling well below any real request size limit
		expect( new TextEncoder().encode( JSON.stringify( { messages: history } ) ).length ).toBeLessThan(
			1_048_576 / 2
		);
	} );
} );
