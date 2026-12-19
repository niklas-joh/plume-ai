/// <reference types="@cloudflare/workers-types" />

// The Generator is answered by Claude Sonnet 5.5, chosen by the Worker so every
// plugin release gets it. Sonnet 5.5 can decline a request with HTTP 200 and
// `stop_reason: "refusal"`, so a stream that refuses before writing anything is
// retried once on Sonnet 4.6. Chat answers on Sonnet 5.5 by default, with its own
// thinking setting, and is never given the Generator's treatment.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker, { DEFAULT_MODEL_TOKEN_WEIGHT } from '../src/index';
import { GENERATOR_CREDITS } from '../src/credits';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { makeCtx, readSse, sseResponse, sseText, type SseOut } from './helpers/stream';
import type { Env } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'feed'.padEnd( 64, '2' );
const SONNET_4_6 = 'claude-sonnet-4-6';
const SONNET_5_5 = 'claude-sonnet-5-5';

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

function request( body: Record< string, unknown > ): Request {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( body ),
	} );
}

const GENERATOR = {
	messages: [ { role: 'user', content: 'Write a post about tea.' } ],
	provider: 'claude',
	feature: 'generator',
	// What every plugin release sends today.
	model: SONNET_4_6,
	max_tokens: 4096,
};

const start = ( input = 50 ): SseOut => ( {
	data: {
		type: 'message_start',
		message: { usage: { input_tokens: input, output_tokens: 1 } },
	},
} );
const textBlock: SseOut = {
	data: { type: 'content_block_start', index: 0, content_block: { type: 'text', text: '' } },
};
const text = ( t: string ): SseOut => ( {
	data: { type: 'content_block_delta', index: 0, delta: { type: 'text_delta', text: t } },
} );
const end = ( stopReason: string, details?: unknown ): SseOut[] => [
	{
		data: {
			type: 'message_delta',
			delta: {
				stop_reason: stopReason,
				...( details === undefined ? {} : { stop_details: details } ),
			},
			usage: { output_tokens: 7 },
		},
	},
	{ data: { type: 'message_stop' } },
];

const ANSWER = [ start(), textBlock, text( 'Tea is ' ), text( 'lovely.' ), ...end( 'end_turn' ) ];
const REFUSED_EARLY = [ start(), ...end( 'refusal', { type: 'refusal', category: 'frontier_llm' } ) ];
const REFUSED_LATE = [ start(), textBlock, text( 'Tea is ' ), ...end( 'refusal', { category: 'cyber' } ) ];

interface Call {
	body: Record< string, unknown >;
}

/** Answer each upstream call with the next stream in the list (the last repeats). */
function stubUpstream( streams: SseOut[][] ): Call[] {
	const calls: Call[] = [];
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( _url: string, init: RequestInit ) => {
			calls.push( { body: JSON.parse( init.body as string ) } );
			const next = streams[ Math.min( calls.length - 1, streams.length - 1 ) ];
			return sseResponse( sseText( next ), { signal: init.signal } );
		} )
	);
	return calls;
}

async function stream( env: Env, body: Record< string, unknown > = GENERATOR ) {
	const { ctx, flushWaitUntil } = makeCtx();
	const events = await readSse( await worker.fetch( request( { ...body, stream: true } ), env, ctx ) );
	await flushWaitUntil();
	return events;
}

const names = ( events: Array< { event: string } > ) => events.map( ( e ) => e.event );
const joined = ( events: Array< { event: string; data: any } > ) =>
	events
		.filter( ( e ) => e.event === 'text' )
		.map( ( e ) => e.data.delta )
		.join( '' );
const stored = async ( env: Env ) =>
	Number( ( await env.USAGE_KV.get( `usage:${ TOKEN }:${ currentMonthKey() }` ) ) ?? 0 );

describe( 'Generator on Claude Sonnet 5.5: the request', () => {
	it( 'streams from Sonnet 5.5 with thinking at its lowest setting and no sampling or tool fields', async () => {
		const calls = stubUpstream( [ ANSWER ] );
		const env = await makeSite();
		const events = await stream( env );
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ].body.model ).toBe( SONNET_5_5 );
		// `disabled` returns a 400 on this model.
		expect( calls[ 0 ].body.thinking ).toEqual( { type: 'between_tools' } );
		for ( const key of [ 'temperature', 'top_p', 'top_k', 'tool_choice', 'tools' ] ) {
			expect( calls[ 0 ].body ).not.toHaveProperty( key );
		}
		expect( joined( events ) ).toBe( 'Tea is lovely.' );
		expect( names( events )[ 0 ] ).toBe( 'start' );
		expect( ( events[ 0 ].data as { model: string } ).model ).toBe( SONNET_5_5 );
		expect( names( events ).at( -1 ) ).toBe( 'done' );
		expect( await stored( env ) ).toBe( GENERATOR_CREDITS );
	} );

	it( 'answers a JSON request from Sonnet 5.5 too, at the flat generator credits', async () => {
		const calls: Call[] = [];
		vi.stubGlobal(
			'fetch',
			vi.fn( async ( _url: string, init: RequestInit ) => {
				calls.push( { body: JSON.parse( init.body as string ) } );
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'Tea is lovely.' } ],
						stop_reason: 'end_turn',
						usage: { input_tokens: 50, output_tokens: 7 },
					} ),
					{ status: 200 }
				);
			} )
		);
		const env = await makeSite();
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch( request( GENERATOR ), env, ctx );
		await flushWaitUntil();
		const json = ( await res.json() ) as { content: string; model: string };
		expect( calls[ 0 ].body.model ).toBe( SONNET_5_5 );
		expect( calls[ 0 ].body.thinking ).toEqual( { type: 'between_tools' } );
		expect( json.content ).toBe( 'Tea is lovely.' );
		expect( json.model ).toBe( SONNET_5_5 );
		expect( await stored( env ) ).toBe( GENERATOR_CREDITS );
	} );

	it( 'weights a stopped draft at 2.1, below what Sonnet 4.6 cost for the same text (5.x counts about 30% more tokens, so 3 / 1.3 would be about 2.3)', () => {
		expect( DEFAULT_MODEL_TOKEN_WEIGHT[ SONNET_5_5 ] ).toBe( 2.1 );
		// The owner passes the cheaper model's saving on to the customer: the same
		// text costs fewer credits than the 4.6 weight, with the 30% extra counted.
		expect( DEFAULT_MODEL_TOKEN_WEIGHT[ SONNET_5_5 ] ).toBeLessThan(
			DEFAULT_MODEL_TOKEN_WEIGHT[ SONNET_4_6 ]
		);
		expect( DEFAULT_MODEL_TOKEN_WEIGHT[ SONNET_5_5 ] * 1.3 ).toBeLessThan(
			DEFAULT_MODEL_TOKEN_WEIGHT[ SONNET_4_6 ]
		);
	} );

	it( 'leaves chat on its own model and settings, apart from the Generator', async () => {
		const calls = stubUpstream( [ ANSWER ] );
		const env = await makeSite();
		const events = await stream( env, { ...GENERATOR, feature: 'chat' } );
		expect( calls ).toHaveLength( 1 );
		// Free chat is answered by Sonnet 5.5 whatever the plugin names (it names 4.6 here).
		expect( calls[ 0 ].body.model ).toBe( SONNET_5_5 );
		expect( calls[ 0 ].body.thinking ).toEqual( { type: 'between_tools' } );
		expect( calls[ 0 ].body.output_config ).toEqual( { effort: 'medium' } );
		expect( joined( events ) ).toBe( 'Tea is lovely.' );
	} );
} );

describe( 'Generator on Claude Sonnet 5.5: a refusal on the stream', () => {
	it( 'retries once on Sonnet 4.6 when the model declines before writing, and charges once', async () => {
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		const calls = stubUpstream( [ REFUSED_EARLY, ANSWER ] );
		const env = await makeSite();
		const events = await stream( env );
		expect( calls.map( ( c ) => c.body.model ) ).toEqual( [ SONNET_5_5, SONNET_4_6 ] );
		// The fallback must not carry the setting only Sonnet 5.5 accepts.
		expect( calls[ 1 ].body ).not.toHaveProperty( 'thinking' );
		expect( joined( events ) ).toBe( 'Tea is lovely.' );
		expect( only( events, 'start' ) ).toHaveLength( 1 );
		expect( ( events[ 0 ].data as { model: string } ).model ).toBe( SONNET_4_6 );
		expect( names( events ).at( -1 ) ).toBe( 'done' );
		expect( await stored( env ) ).toBe( GENERATOR_CREDITS );
		const logged = log.mock.calls.find( ( c ) => c[ 0 ] === 'claude_refusal_fallback' );
		expect( logged?.[ 1 ] ).toEqual( {
			from: SONNET_5_5,
			to: SONNET_4_6,
			category: 'frontier_llm',
			stream: true,
		} );
	} );

	it( 'does not loop when the fallback declines as well, and charges nothing for the empty reply', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
		const calls = stubUpstream( [ REFUSED_EARLY ] );
		const env = await makeSite();
		const events = await stream( env );
		expect( calls ).toHaveLength( 2 );
		expect( joined( events ) ).toBe( '' );
		// Two refusals leave no text: an error event, never `done`, and no charge.
		expect( names( events ).at( -1 ) ).toBe( 'error' );
		expect( names( events ) ).not.toContain( 'done' );
		expect( await stored( env ) ).toBe( 0 );
	} );

	it( 'passes a refusal through once text has reached the client', async () => {
		const calls = stubUpstream( [ REFUSED_LATE, ANSWER ] );
		const env = await makeSite();
		const events = await stream( env );
		expect( calls ).toHaveLength( 1 );
		expect( joined( events ) ).toBe( 'Tea is ' );
	} );

	it( 'logs only the category, never the prompt or the reply', async () => {
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		stubUpstream( [
			[ start(), ...end( 'refusal', { category: 'bio', explanation: 'Write a post about tea.' } ) ],
			ANSWER,
		] );
		await stream( await makeSite() );
		const text = JSON.stringify( log.mock.calls );
		expect( text ).toContain( 'bio' );
		expect( text ).not.toContain( 'tea' );
	} );

	it( 'reports an upstream failure on the fallback as the usual 503, unbilled', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		let n = 0;
		vi.stubGlobal(
			'fetch',
			vi.fn( async ( _url: string, init: RequestInit ) => {
				n++;
				return n === 1
					? sseResponse( sseText( REFUSED_EARLY ), { signal: init.signal } )
					: new Response( JSON.stringify( { error: { type: 'overloaded_error' } } ), { status: 529 } );
			} )
		);
		const env = await makeSite();
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch( request( { ...GENERATOR, stream: true } ), env, ctx );
		await flushWaitUntil();
		expect( res.status ).toBe( 503 );
		expect( await stored( env ) ).toBe( 0 );
	} );
} );

function only< T extends { event: string } >( events: T[], name: string ): T[] {
	return events.filter( ( e ) => e.event === name );
}
