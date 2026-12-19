/// <reference types="@cloudflare/workers-types" />

// Behaviour of the streamed /v1/chat reply: pre-stream JSON answers, wire
// format, cancel billing, owner decision Q1, metrics and failure handling.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { ClaudeAccumulator } from '../src/streaming';
import { GENERATOR_CREDITS, generatorCancelCreditUnits, rawChatCreditUnits } from '../src/credits';
import { enableAllProviders, makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { FREE_CLAUDE_WEIGHT } from './helpers/free-claude-weight';
import {
	makeCtx,
	readSse,
	readThenCancel,
	sseResponse,
	sseText,
	type FakeBodyOptions,
	type ParsedEvent,
	type SseOut,
} from './helpers/stream';
import {
	FIXTURES,
	claudeSseMessages,
	geminiSseMessages,
	nativeSse,
	openaiSseMessages,
	type FixtureProvider,
} from './fixtures/provider-usage';
import type { Env, SiteRecord, ToolParam } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
	vi.useRealTimers();
} );

const TOKEN = 'feed'.padEnd( 64, '1' );
const USAGE_KEY = () => `usage:${ TOKEN }:${ currentMonthKey() }`;

interface SiteOptions {
	tier?: SiteRecord[ 'tier' ];
	prior?: number;
	allProviders?: boolean;
	points?: AnalyticsEngineDataPoint[];
	throwingMetrics?: boolean;
}

async function makeSite( opts: SiteOptions = {} ): Promise< Env > {
	const env = makeEnv(
		opts.points || opts.throwingMetrics
			? {
					PLUME_METRICS: {
						writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
							if ( opts.throwingMetrics ) {
								throw new Error( 'AE down' );
							}
							opts.points!.push( dp );
						},
					} as unknown as AnalyticsEngineDataset,
			  }
			: {}
	);
	await env.USAGE_KV.put(
		`site:${ TOKEN }`,
		JSON.stringify( {
			site_url: 'https://example.com',
			tier: opts.tier ?? 'free',
			created_at: Date.now(),
		} )
	);
	if ( opts.prior !== undefined ) {
		await env.USAGE_KV.put( USAGE_KEY(), String( opts.prior ) );
	}
	if ( opts.allProviders ) {
		await enableAllProviders( env );
	}
	return env;
}

function chatRequest(
	body: Record< string, unknown >,
	headers: Record< string, string > = {}
): Request {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
			...headers,
		},
		body: JSON.stringify( body ),
	} );
}

const BASE = {
	messages: [ { role: 'user', content: 'Hello' } ],
	provider: 'claude',
	feature: 'chat',
};

interface Captured {
	url: string;
	body: Record< string, unknown >;
	signal: AbortSignal;
}

/** Stub fetch with an SSE upstream; returns the captured calls. */
function stubSse(
	text: string | string[],
	opts: FakeBodyOptions = {}
): Captured[] {
	const calls: Captured[] = [];
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( url: string, init: RequestInit ) => {
			calls.push( {
				url: String( url ),
				body: JSON.parse( init.body as string ),
				signal: init.signal as AbortSignal,
			} );
			return sseResponse( text, { ...opts, signal: init.signal } );
		} )
	);
	return calls;
}

function msgs( list: SseOut[] ): string[] {
	return list.map( ( m ) => sseText( [ m ] ) );
}

async function stored( env: Env ): Promise< number > {
	return Number( ( await env.USAGE_KV.get( USAGE_KEY() ) ) ?? 0 );
}

function only( events: ParsedEvent[], name: string ): ParsedEvent[] {
	return events.filter( ( e ) => e.event === name );
}

const claudeStart = ( input: number, cacheRead = 0 ): SseOut => ( {
	data: {
		type: 'message_start',
		message: {
			usage: {
				input_tokens: input,
				output_tokens: 1,
				...( cacheRead ? { cache_read_input_tokens: cacheRead } : {} ),
			},
		},
	},
} );
const claudeTextBlock: SseOut = {
	data: { type: 'content_block_start', index: 0, content_block: { type: 'text', text: '' } },
};
const claudeText = ( text: string ): SseOut => ( {
	data: { type: 'content_block_delta', index: 0, delta: { type: 'text_delta', text } },
} );

// ── Pre-stream checks ────────────────────────────────────────────────────────

describe( 'stream: checks before the stream answer JSON exactly as today', () => {
	async function both(
		setup: () => Promise< Env >,
		body: Record< string, unknown >,
		headers: Record< string, string > = {},
		token = TOKEN
	) {
		const results = [];
		for ( const stream of [ false, true ] ) {
			const env = await setup();
			const { ctx } = makeCtx();
			const req = chatRequest( stream ? { ...body, stream: true } : body, {
				...headers,
				Authorization: `Bearer ${ token }`,
			} );
			const res = await worker.fetch( req, env, ctx );
			results.push( {
				status: res.status,
				type: res.headers.get( 'Content-Type' ),
				json: await res.json(),
			} );
		}
		expect( results[ 1 ] ).toEqual( results[ 0 ] );
		expect( results[ 1 ].type ).toBe( 'application/json' );
		return results[ 1 ];
	}

	it( '401 unknown token', async () => {
		const r = await both( () => makeSite(), BASE, {}, 'nope' );
		expect( r.status ).toBe( 401 );
	} );

	it( '413 by Content-Length header', async () => {
		const r = await both( () => makeSite(), BASE, { 'Content-Length': '2000000' } );
		expect( r.status ).toBe( 413 );
	} );

	it( '413 by body size', async () => {
		const r = await both( () => makeSite(), {
			...BASE,
			messages: [ { role: 'user', content: 'x'.repeat( 1_100_000 ) } ],
		} );
		expect( r.status ).toBe( 413 );
	} );

	it( '400 missing feature', async () => {
		const { feature: _f, ...rest } = BASE;
		expect( ( await both( () => makeSite(), rest ) ).status ).toBe( 400 );
	} );

	it( '400 invalid feature', async () => {
		expect( ( await both( () => makeSite(), { ...BASE, feature: 'unicorn' } ) ).status ).toBe( 400 );
	} );

	it( '400 unknown provider', async () => {
		expect( ( await both( () => makeSite(), { ...BASE, provider: 'llama' } ) ).status ).toBe( 400 );
	} );

	it( '400 no model for the tier', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		const r = await both( async () => {
			const env = await makeSite();
			await env.USAGE_KV.put(
				'config:models',
				JSON.stringify( { tier_models: { claude: { free: [], pro_managed: [] } } } )
			);
			return env;
		}, BASE );
		expect( r.status ).toBe( 400 );
	} );

	it( '403 BYOK', async () => {
		expect( ( await both( () => makeSite( { tier: 'pro_byok' } ), BASE ) ).status ).toBe( 403 );
	} );

	it( '429 rate limit', async () => {
		expect( ( await both( () => makeSite( { prior: 100 } ), BASE ) ).status ).toBe( 429 );
	} );

	it.each( [ 'claude', 'openai', 'gemini' ] as const )(
		'%s upstream non-2xx at connect → 503 provider_unavailable JSON, nothing billed',
		async ( provider ) => {
			vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
			vi.stubGlobal(
				'fetch',
				vi.fn( async () => new Response( JSON.stringify( { error: 'overloaded' } ), { status: 529 } ) )
			);
			const env = await makeSite( { allProviders: true } );
			const { ctx, flushWaitUntil } = makeCtx();
			const res = await worker.fetch(
				chatRequest( { ...BASE, provider, stream: true } ),
				env,
				ctx
			);
			await flushWaitUntil();
			expect( res.status ).toBe( 503 );
			expect( res.headers.get( 'Content-Type' ) ).toBe( 'application/json' );
			expect( await res.json() ).toEqual( {
				error: 'This AI model is temporarily unavailable.',
				code: 'provider_unavailable',
			} );
			expect( await env.USAGE_KV.get( USAGE_KEY() ) ).toBeNull();
		}
	);
} );

describe( 'stream: only `stream === true` on chat or generator, with ctx, streams', () => {
	function stubJson() {
		const fetchMock = vi.fn( async () =>
			new Response(
				JSON.stringify( {
					content: [ { type: 'text', text: 'Hi' } ],
					usage: { input_tokens: 10, output_tokens: 5 },
				} ),
				{ status: 200 }
			)
		);
		vi.stubGlobal( 'fetch', fetchMock );
		return fetchMock;
	}

	it.each( [ [ 'yes' ], [ 1 ], [ 'true' ] ] )( 'stream: %j → JSON', async ( flag ) => {
		const fetchMock = stubJson();
		const env = await makeSite();
		const { ctx } = makeCtx();
		const res = await worker.fetch( chatRequest( { ...BASE, stream: flag } ), env, ctx );
		expect( res.headers.get( 'Content-Type' ) ).toBe( 'application/json' );
		const init = ( fetchMock.mock.calls[ 0 ] as unknown as [ string, RequestInit ] )[ 1 ];
		const sent = JSON.parse( init.body as string );
		expect( sent ).not.toHaveProperty( 'stream' );
	} );

	it( 'no ctx → JSON', async () => {
		stubJson();
		const env = await makeSite();
		const res = await worker.fetch( chatRequest( { ...BASE, stream: true } ), env );
		expect( res.headers.get( 'Content-Type' ) ).toBe( 'application/json' );
		expect( ( ( await res.json() ) as { content: string } ).content ).toBe( 'Hi' );
	} );

	it.each( [ 'seo', 'images' ] )( '%s ignores the flag and answers JSON', async ( feature ) => {
		stubJson();
		const env = await makeSite();
		const { ctx } = makeCtx();
		const res = await worker.fetch( chatRequest( { ...BASE, feature, stream: true } ), env, ctx );
		expect( res.status ).toBe( 200 );
		expect( res.headers.get( 'Content-Type' ) ).toBe( 'application/json' );
	} );
} );

// ── Upstream request ─────────────────────────────────────────────────────────

describe( 'stream: upstream request flags', () => {
	const tool = ( name: string ): ToolParam => ( {
		name,
		description: name,
		parameters: { type: 'object', properties: {}, required: [] },
	} );
	const tools = [
		'get_post_content',
		'chat_response',
		'plan_post',
		'plan_update',
		'submit_post_content',
	].map( tool );

	it( 'Claude: stream:true and eager_input_streaming on exactly the four eager tools', async () => {
		const calls = stubSse( nativeSse( 'claude', FIXTURES.plain ) );
		const env = await makeSite();
		const { ctx, flushWaitUntil } = makeCtx();
		await readSse(
			await worker.fetch( chatRequest( { ...BASE, tools, stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		expect( calls[ 0 ].body.stream ).toBe( true );
		const sent = calls[ 0 ].body.tools as Array< Record< string, unknown > >;
		expect(
			sent.filter( ( t ) => t.eager_input_streaming === true ).map( ( t ) => t.name )
		).toEqual( [ 'chat_response', 'plan_post', 'plan_update', 'submit_post_content' ] );
		expect( sent[ 0 ] ).not.toHaveProperty( 'eager_input_streaming' );
		// The cache breakpoint still sits on the last tool only.
		expect( sent[ 4 ].cache_control ).toEqual( { type: 'ephemeral' } );
	} );

	it( 'Claude JSON request carries neither stream nor eager_input_streaming', async () => {
		const fetchMock = vi.fn( async () =>
			new Response(
				JSON.stringify( {
					content: [ { type: 'text', text: 'Hi' } ],
					usage: { input_tokens: 1, output_tokens: 1 },
				} ),
				{ status: 200 }
			)
		);
		vi.stubGlobal( 'fetch', fetchMock );
		const env = await makeSite();
		await worker.fetch( chatRequest( { ...BASE, tools } ), env );
		const sent = JSON.parse(
			( fetchMock.mock.calls[ 0 ] as unknown as [ string, RequestInit ] )[ 1 ].body as string
		);
		expect( sent ).not.toHaveProperty( 'stream' );
		expect( JSON.stringify( sent ) ).not.toContain( 'eager_input_streaming' );
	} );

	it( 'OpenAI: stream and stream_options.include_usage', async () => {
		const calls = stubSse( nativeSse( 'openai', FIXTURES.plain ) );
		const env = await makeSite( { allProviders: true } );
		const { ctx, flushWaitUntil } = makeCtx();
		await readSse(
			await worker.fetch( chatRequest( { ...BASE, provider: 'openai', stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		expect( calls[ 0 ].body.stream ).toBe( true );
		expect( calls[ 0 ].body.stream_options ).toEqual( { include_usage: true } );
	} );

	it( 'Gemini: streamGenerateContent with alt=sse', async () => {
		const calls = stubSse( nativeSse( 'gemini', FIXTURES.plain ) );
		const env = await makeSite( { allProviders: true } );
		const { ctx, flushWaitUntil } = makeCtx();
		await readSse(
			await worker.fetch( chatRequest( { ...BASE, provider: 'gemini', stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		expect( calls[ 0 ].url ).toContain( ':streamGenerateContent?alt=sse&key=' );
		expect( calls[ 0 ].body ).not.toHaveProperty( 'stream' );
	} );
} );

// ── Wire format ──────────────────────────────────────────────────────────────

describe( 'stream: wire format', () => {
	it.each( [ 'claude', 'openai', 'gemini' ] as const )(
		'%s: start → content events → done, one start, done keys equal the JSON keys',
		async ( provider ) => {
			stubSse( nativeSse( provider, FIXTURES.tool_call ) );
			const env = await makeSite( { allProviders: true } );
			const { ctx, flushWaitUntil } = makeCtx();
			const events = await readSse(
				await worker.fetch( chatRequest( { ...BASE, provider, stream: true } ), env, ctx )
			);
			await flushWaitUntil();
			const names = events.map( ( e ) => e.event );
			expect( names[ 0 ] ).toBe( 'start' );
			expect( names[ names.length - 1 ] ).toBe( 'done' );
			expect( only( events, 'start' ) ).toHaveLength( 1 );
			expect(
				names.slice( 1, -1 ).every( ( n ) =>
					[ 'text', 'tool_start', 'tool_delta', 'credits' ].includes( n )
				)
			).toBe( true );
			expect( Object.keys( only( events, 'done' )[ 0 ].data ).sort() ).toEqual(
				[ 'content', 'credits_charged', 'credits_month', 'credits_used', 'model', 'tool_calls', 'usage' ]
			);
		}
	);

	it( 'gives the same events when the upstream splits every byte', async () => {
		const run = async ( chunkBytes?: number ) => {
			stubSse( nativeSse( 'claude', FIXTURES.plain ), { chunkBytes } );
			const env = await makeSite();
			const { ctx, flushWaitUntil } = makeCtx();
			const events = await readSse(
				await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx )
			);
			await flushWaitUntil();
			return events;
		};
		expect( await run( 1 ) ).toEqual( await run() );
	} );

	it( 'sends credits at most once per second and never after done', async () => {
		let clock = 1_000_000;
		vi.spyOn( Date, 'now' ).mockImplementation( () => clock );
		const text = 'abcde'.repeat( 12 );
		stubSse(
			msgs( claudeSseMessages( { texts: [ text ], tools: [], input: 4000, output: 900 } ) ),
			{ onPull: () => ( clock += 400 ) }
		);
		const env = await makeSite( { prior: 0.7 } );
		const { ctx, flushWaitUntil } = makeCtx();
		const events = await readSse(
			await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		const credits = only( events, 'credits' );
		const chunks = claudeSseMessages( { texts: [ text ], tools: [], input: 4000, output: 900 } ).length;
		// chunks × 400 ms of upstream time → at most one credits event per 1000 ms.
		expect( credits.length ).toBeGreaterThan( 0 );
		expect( credits.length ).toBeLessThanOrEqual( Math.floor( ( chunks * 400 ) / 1000 ) );
		const doneAt = events.findIndex( ( e ) => e.event === 'done' );
		expect( events.slice( doneAt + 1 ) ).toEqual( [] );
		const soFar = credits.map( ( c ) => c.data.so_far as number );
		expect( soFar ).toEqual( [ ...soFar ].sort( ( a, b ) => a - b ) );
		expect( soFar[ soFar.length - 1 ] ).toBeLessThanOrEqual(
			only( events, 'done' )[ 0 ].data.credits_charged as number
		);
	} );
} );

describe( 'stream: a failure while writing the reply still ends the upstream call', () => {
	it( 'a throw in the credits estimate aborts upstream and bills the call as cancelled', async () => {
		let clock = 1_000_000;
		vi.spyOn( Date, 'now' ).mockImplementation( () => clock );
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		const calls = stubSse(
			msgs( claudeSseMessages( { texts: [ 'abcde'.repeat( 12 ) ], tools: [], input: 4000, output: 900 } ) ),
			{ onPull: () => ( clock += 400 ), hang: true }
		);
		// Throws once, for the periodic credits event; the cancel bill reads it again.
		const estimate = vi
			.spyOn( ClaudeAccumulator.prototype, 'partialUsage' )
			.mockImplementationOnce( () => {
				throw new Error( 'boom' );
			} );
		const env = await makeSite( { prior: 0 } );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx );
		try {
			await readSse( res );
		} catch {
			// The reply errors; what matters is that the upstream call is released.
		}
		await flushWaitUntil();
		expect( estimate ).toHaveBeenCalled();
		expect( calls[ 0 ].signal.aborted ).toBe( true );
		expect( await stored( env ) ).toBeGreaterThan( 0 );
	} );
} );

// ── Cancel ───────────────────────────────────────────────────────────────────

describe( 'stream: cancel (WordPress Stop) bills the partial call', () => {
	it( 'Claude: aborts upstream and bills message_start input/cache plus max(output, chars/4)', async () => {
		const logs = vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		const calls = stubSse(
			msgs( [
				claudeStart( 1000, 4000 ),
				claudeTextBlock,
				claudeText( 'a'.repeat( 100 ) ),
				claudeText( 'b'.repeat( 150 ) ),
				claudeText( 'c'.repeat( 150 ) ),
				{ data: { type: 'message_delta', delta: {}, usage: { output_tokens: 20 } } },
			] ),
			{ hang: true }
		);
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points } );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx );
		const events = await readThenCancel( res, 4 );
		await flushWaitUntil();

		expect( events.map( ( e ) => e.event ) ).toEqual( [ 'start', 'text', 'text', 'text' ] );
		expect( calls[ 0 ].signal.aborted ).toBe( true );
		// (1000 + max(20, 400/4) + 0.1 × 4000) × weight / 2000
		const expected = rawChatCreditUnits( 1000, 100, FREE_CLAUDE_WEIGHT, {
			provider: 'claude',
			cacheReadTokens: 4000,
		} );
		expect( expected ).toBeCloseTo(
			( 1500 * FREE_CLAUDE_WEIGHT ) / 2000,
			10
		);
		expect( await stored( env ) ).toBeCloseTo( expected, 10 );
		expect( put ).toHaveBeenCalledTimes( 1 );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'ok' );
		expect( points[ 0 ].blobs?.[ 6 ] ).toBe( 'cancelled' );
		expect( points[ 0 ].doubles?.[ 0 ] ).toBe( 200 );
		expect( points[ 0 ].doubles?.[ 3 ] ).toBe( Math.ceil( expected ) );
		expect( points[ 0 ].doubles?.[ 7 ] ).toBe( 100 );
		expect( logs ).toHaveBeenCalledWith( 'stream: cancel settled', expect.objectContaining( { provider: 'claude' } ) );
	} );

	it( 'Claude: the output estimate is capped at the clamped max tokens', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		stubSse(
			msgs( [ claudeStart( 10 ), claudeTextBlock, claudeText( 'x'.repeat( 10_000 ) ) ] ),
			{ hang: true }
		);
		const env = await makeSite();
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch(
			chatRequest( { ...BASE, max_tokens: 50, stream: true } ),
			env,
			ctx
		);
		await readThenCancel( res, 2 );
		await flushWaitUntil();
		expect( await stored( env ) ).toBeCloseTo( rawChatCreditUnits( 10, 50, FREE_CLAUDE_WEIGHT ), 10 );
	} );

	it( 'Gemini: aborts upstream and bills the last cumulative usageMetadata', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		const chunk = ( text: string, out: number ) => ( {
			data: {
				candidates: [ { content: { parts: [ { text } ] } } ],
				usageMetadata: {
					promptTokenCount: 3000,
					candidatesTokenCount: out,
					cachedContentTokenCount: 1000,
				},
			},
		} );
		const calls = stubSse( msgs( [ chunk( 'Hello ', 2 ), chunk( 'world', 7 ) ] ), { hang: true } );
		const env = await makeSite( { allProviders: true } );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch(
			chatRequest( { ...BASE, provider: 'gemini', stream: true } ),
			env,
			ctx
		);
		await readThenCancel( res, 3 );
		await flushWaitUntil();
		expect( calls[ 0 ].signal.aborted ).toBe( true );
		expect( await stored( env ) ).toBeCloseTo(
			rawChatCreditUnits( 2000, 7, 1, { provider: 'gemini', cacheReadTokens: 1000 } ),
			10
		);
	} );

	it( 'OpenAI: does not abort, drains to the usage chunk and bills it', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		let release!: () => void;
		const gate = new Promise< void >( ( r ) => ( release = r ) );
		const all = msgs( openaiSseMessages( { texts: [ 'abcdefghij' ], tools: [], input: 5000, output: 777 } ) );
		const calls = stubSse( all, { holdAfter: 3, release: gate } );
		const env = await makeSite( { allProviders: true } );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch(
			chatRequest( { ...BASE, provider: 'openai', stream: true } ),
			env,
			ctx
		);
		const events = await readThenCancel( res, 3 );
		expect( events.map( ( e ) => e.event ) ).toEqual( [ 'start', 'text', 'text' ] );
		expect( calls[ 0 ].signal.aborted ).toBe( false );
		release();
		await flushWaitUntil();
		expect( await stored( env ) ).toBeCloseTo(
			rawChatCreditUnits( 5000, 777, 0.1, { provider: 'openai' } ),
			10
		);
	} );

	it( 'OpenAI: the drain stops at 20 s and bills the estimate', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'clearTimeout' ] } );
		const calls = stubSse(
			msgs( [ { data: { choices: [ { delta: { content: 'x'.repeat( 40 ) } } ] } } ] ),
			{ hang: true }
		);
		const env = await makeSite( { allProviders: true } );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch(
			chatRequest( { ...BASE, provider: 'openai', stream: true } ),
			env,
			ctx
		);
		await readThenCancel( res, 2 );
		await vi.advanceTimersByTimeAsync( 19_900 );
		expect( await env.USAGE_KV.get( USAGE_KEY() ) ).toBeNull();
		expect( calls[ 0 ].signal.aborted ).toBe( false );
		await vi.advanceTimersByTimeAsync( 100 );
		await flushWaitUntil();
		expect( calls[ 0 ].signal.aborted ).toBe( true );
		const fallbackInput = Math.ceil( JSON.stringify( calls[ 0 ].body ).length / 4 );
		expect( await stored( env ) ).toBeCloseTo(
			rawChatCreditUnits( fallbackInput, 10, 0.1 ),
			10
		);
	} );

	it( 'never sends done after a cancel, and a second cancel bills nothing extra', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		stubSse( msgs( [ claudeStart( 10 ), claudeTextBlock, claudeText( 'hi' ) ] ), { hang: true } );
		const env = await makeSite();
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx );
		const reader = res.body!.getReader();
		await reader.read();
		await reader.cancel();
		await reader.cancel();
		await flushWaitUntil();
		expect( put ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'cancel after completion bills nothing extra', async () => {
		stubSse( nativeSse( 'claude', FIXTURES.plain ) );
		const env = await makeSite();
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx );
		const reader = res.body!.getReader();
		for ( let r = await reader.read(); ! r.done; r = await reader.read() ) {
			// Drain.
		}
		await reader.cancel();
		await flushWaitUntil();
		expect( put ).toHaveBeenCalledTimes( 1 );
	} );
} );

// ── Q1 ───────────────────────────────────────────────────────────────────────

describe( 'stream: Q1 — a stopped generator is billed by tokens, at most 10 credits', () => {
	async function cancelGenerator( input: number, chars: number, prior: number ) {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		stubSse(
			msgs( [ claudeStart( input ), claudeTextBlock, claudeText( 'x'.repeat( chars ) ) ] ),
			{ hang: true }
		);
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { tier: 'pro_managed', prior, points } );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch(
			chatRequest( { ...BASE, feature: 'generator', stream: true } ),
			env,
			ctx
		);
		await readThenCancel( res, 2 );
		await flushWaitUntil();
		return { env, charged: points[ 0 ].doubles?.[ 3 ] as number };
	}

	it( 'small output → the token-weighted amount', async () => {
		// Sonnet 5.5 weight 2.3 (3 / 1.3, as it counts 30% more tokens): (100 + 10) × 2.3 / 2000
		const { env, charged } = await cancelGenerator( 100, 40, 0 );
		expect( await stored( env ) ).toBeCloseTo( 0.12650, 10 );
		expect( charged ).toBe( 1 );
	} );

	it( 'huge output → exactly 10 with prior 0', async () => {
		const { env, charged } = await cancelGenerator( 50_000, 16_000, 0 );
		expect( await stored( env ) ).toBe( GENERATOR_CREDITS );
		expect( charged ).toBe( 10 );
	} );

	it( 'huge output → at most 10 with a fractional prior', async () => {
		const { charged } = await cancelGenerator( 50_000, 16_000, 0.7 );
		expect( charged ).toBeLessThanOrEqual( 10 );
	} );

	it( 'never charges more than 10 for any prior and raw amount', () => {
		for ( const prior of [ 0, 0.3, 0.7, 0.999, 41.5 ] ) {
			for ( const raw of [ 0.1, 9.99, 10, 25 ] ) {
				const units = generatorCancelCreditUnits( raw );
				expect( units ).toBeLessThanOrEqual( GENERATOR_CREDITS );
				const charged = Math.ceil( prior + units ) - Math.ceil( prior );
				expect( charged ).toBeLessThanOrEqual( GENERATOR_CREDITS );
			}
		}
	} );
} );

// ── Metrics ──────────────────────────────────────────────────────────────────

describe( 'stream: exactly one metric per request', () => {
	it( 'complete stream → one ok point with tokens and credits', async () => {
		stubSse( nativeSse( 'claude', FIXTURES.plain ) );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points } );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx );
		expect( points ).toHaveLength( 0 );
		const events = await readSse( res );
		await flushWaitUntil();
		expect( points ).toHaveLength( 1 );
		const dp = points[ 0 ];
		expect( dp.doubles?.[ 0 ] ).toBe( 200 );
		expect( dp.blobs?.[ 5 ] ).toBe( 'ok' );
		expect( dp.blobs?.[ 6 ] ).toBe( '' );
		expect( dp.doubles?.[ 6 ] ).toBe( FIXTURES.plain.input );
		expect( dp.doubles?.[ 7 ] ).toBe( FIXTURES.plain.output );
		expect( dp.doubles?.[ 3 ] ).toBe( only( events, 'done' )[ 0 ].data.credits_charged );
		expect( dp.doubles?.[ 4 ] ).toBe( only( events, 'done' )[ 0 ].data.credits_used );
	} );

	it( 'pre-stream 429 with stream:true → one point, from the outer handler', async () => {
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { prior: 100, points } );
		const { ctx, flushWaitUntil } = makeCtx();
		await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx );
		await flushWaitUntil();
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].doubles?.[ 0 ] ).toBe( 429 );
	} );

	it( 'X-Plume-No-Stats: 1 → no point on the stream path', async () => {
		stubSse( nativeSse( 'claude', FIXTURES.plain ) );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points } );
		const { ctx, flushWaitUntil } = makeCtx();
		await readSse(
			await worker.fetch(
				chatRequest( { ...BASE, stream: true }, { 'X-Plume-No-Stats': '1' } ),
				env,
				ctx
			)
		);
		await flushWaitUntil();
		expect( points ).toHaveLength( 0 );
		expect( await stored( env ) ).toBeGreaterThan( 0 );
	} );

	it( 'a throwing writeDataPoint never breaks the stream', async () => {
		vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
		stubSse( nativeSse( 'claude', FIXTURES.plain ) );
		const env = await makeSite( { throwingMetrics: true } );
		const { ctx, flushWaitUntil } = makeCtx();
		const events = await readSse(
			await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		expect( only( events, 'done' ) ).toHaveLength( 1 );
	} );
} );

// ── An answer with no text ───────────────────────────────────────────────────

// A generator stream that ends with no text is a failed call: an `error` event
// instead of `done`, and no charge. The empty cases fail on the code before this
// change (it sent `done` and billed the flat fee). Cases marked "regression
// guard" pass before and after.
describe( 'stream: an answer with no text ends in an error event and is not billed', () => {
	const noText = [
		claudeStart( 100 ),
		claudeTextBlock,
		{
			data: {
				type: 'message_delta',
				delta: { stop_reason: 'max_tokens' },
				usage: { output_tokens: 4096 },
			},
		} as SseOut,
		{ data: { type: 'message_stop' } } as SseOut,
	];

	async function runEmpty( feature: string, prior = 3 ) {
		vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
		stubSse( msgs( noText ) );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points, prior } );
		const { ctx, flushWaitUntil } = makeCtx();
		const events = await readSse(
			await worker.fetch( chatRequest( { ...BASE, feature, stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		return { env, points, events };
	}

	it( 'generator: one error event, no done, total unchanged, one row naming the cause', async () => {
		const { env, points, events } = await runEmpty( 'generator' );
		expect( only( events, 'done' ) ).toHaveLength( 0 );
		expect( only( events, 'error' ) ).toHaveLength( 1 );
		expect( events.at( -1 )?.event ).toBe( 'error' );
		expect( only( events, 'error' )[ 0 ].data.code ).toBe( 'empty_answer' );
		expect( await stored( env ) ).toBe( 3 );

		expect( points ).toHaveLength( 1 );
		const dp = points[ 0 ];
		expect( dp.doubles?.[ 0 ] ).toBe( 502 );
		expect( dp.blobs?.[ 5 ] ).toBe( 'empty_answer' );
		expect( dp.blobs?.[ 6 ] ).toBe( 'empty_answer' );
		expect( dp.blobs?.[ 10 ] ).toBe( 'max_tokens' );
		expect( dp.doubles?.[ 3 ] ).toBe( 0 );
		expect( dp.doubles?.[ 7 ] ).toBe( 4096 );
	} );

	it( 'regression guard: a chat stream with no text is left as it was (billed)', async () => {
		const { env, events } = await runEmpty( 'chat', 0 );
		expect( only( events, 'done' ) ).toHaveLength( 1 );
		expect( await stored( env ) ).toBeGreaterThan( 0 );
	} );

	it( 'regression guard: a generator stream with text still ends in done and is billed 10', async () => {
		stubSse(
			msgs( [
				claudeStart( 100 ),
				claudeTextBlock,
				claudeText( 'A post.' ),
				{
					data: {
						type: 'message_delta',
						delta: { stop_reason: 'end_turn' },
						usage: { output_tokens: 20 },
					},
				} as SseOut,
				{ data: { type: 'message_stop' } } as SseOut,
			] )
		);
		const env = await makeSite();
		const { ctx, flushWaitUntil } = makeCtx();
		const events = await readSse(
			await worker.fetch( chatRequest( { ...BASE, feature: 'generator', stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		expect( only( events, 'error' ) ).toHaveLength( 0 );
		expect( only( events, 'done' )[ 0 ].data.credits_charged ).toBe( GENERATOR_CREDITS );
		expect( await stored( env ) ).toBe( GENERATOR_CREDITS );
	} );

	it( 'regression guard: a generator stream stopped while it has written only whitespace is still billed by tokens', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		stubSse(
			msgs( [ claudeStart( 1000 ), claudeTextBlock, claudeText( ' \n' ) ] ),
			{ hang: true }
		);
		const env = await makeSite();
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch(
			chatRequest( { ...BASE, feature: 'generator', stream: true } ),
			env,
			ctx
		);
		await readThenCancel( res, 2 );
		await flushWaitUntil();
		// A Stop is billed by tokens by design; only a finished call is checked.
		expect( await stored( env ) ).toBeGreaterThan( 0 );
	} );
} );

// ── Failures after commit ────────────────────────────────────────────────────

describe( 'stream: failures after commit end with exactly one error event', () => {
	const head = [ claudeStart( 10 ), claudeTextBlock, claudeText( 'partial' ) ];

	it.each( [
		{
			name: 'Claude error event',
			setup: () => stubSse( msgs( [ ...head, { event: 'error', data: { type: 'error', error: { type: 'overloaded_error', message: 'SECRET_UPSTREAM' } } } ] ) ),
			code: 'provider_unavailable',
			status: 503,
			blob: 'upstream_stream',
		},
		{
			name: 'upstream body rejects mid-read',
			setup: () => stubSse( msgs( head ), { failAfter: true } ),
			code: 'provider_unavailable',
			status: 503,
			blob: 'upstream_stream',
		},
		{
			name: 'non-JSON data chunk',
			setup: () => stubSse( [ ...msgs( head ), 'data: {not json SECRET_UPSTREAM\n\n' ] ),
			code: 'provider_unavailable',
			status: 503,
			blob: 'upstream_stream',
		},
		{
			name: 'Worker throw inside pull()',
			setup: () => {
				const original = ClaudeAccumulator.prototype.push;
				let n = 0;
				vi.spyOn( ClaudeAccumulator.prototype, 'push' ).mockImplementation( function (
					this: ClaudeAccumulator,
					msg
				) {
					if ( ++n === 4 ) {
						throw new TypeError( 'boom' );
					}
					return original.call( this, msg );
				} );
				return stubSse( msgs( [ ...head, claudeText( 'more' ) ] ) );
			},
			code: 'internal_error',
			status: 500,
			blob: 'internal',
		},
	] )( '$name', async ( { setup, code, status, blob } ) => {
		const errors = vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		setup();
		const points: AnalyticsEngineDataPoint[] = [];
		// Sonnet 4.6 on pro_managed: the default chat model, Sonnet 5.5, has a
		// refusal fallback, so its stream is peeked at before it commits and the
		// two cases below that count pushes or error the body early behave
		// differently there (see the Sonnet 5.5 test after this table).
		const env = await makeSite( { points, tier: 'pro_managed' } );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch(
			chatRequest( { ...BASE, model: 'claude-sonnet-4-6', stream: true } ),
			env,
			ctx
		);
		// Reads to completion without rejecting: no controller.error() anywhere.
		const text = await res.text();
		const events = parseEvents( text );
		await flushWaitUntil();

		expect( only( events, 'error' ) ).toHaveLength( 1 );
		expect( only( events, 'done' ) ).toHaveLength( 0 );
		expect( events[ events.length - 1 ] ).toEqual( {
			event: 'error',
			data: {
				code,
				error:
					code === 'internal_error'
						? 'Internal proxy error'
						: 'This AI model is temporarily unavailable.',
			},
		} );
		expect( only( events, 'text' ).length ).toBeGreaterThan( 0 );
		// Not billed (Decision 8).
		expect( put ).not.toHaveBeenCalled();
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].doubles?.[ 0 ] ).toBe( status );
		expect( points[ 0 ].blobs?.[ 6 ] ).toBe( blob );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe(
			status === 503 ? 'upstream_error' : 'internal_error'
		);
		// Nothing from the upstream or the prompt reaches a log line or the client.
		expect( JSON.stringify( errors.mock.calls ) ).not.toContain( 'SECRET_UPSTREAM' );
		expect( text ).not.toContain( 'SECRET_UPSTREAM' );
	} );

	it.each( [
		{
			name: 'upstream body rejects mid-read',
			setup: () => stubSse( msgs( head ), { failAfter: true } ),
		},
		{
			name: 'Claude error event',
			setup: () =>
				stubSse(
					msgs( [
						...head,
						{
							event: 'error',
							data: {
								type: 'error',
								error: { type: 'overloaded_error', message: 'SECRET_UPSTREAM' },
							},
						},
					] )
				),
		},
	] )(
		'on the default model, Sonnet 5.5, $name still ends with exactly one error event, no done and no charge',
		async ( { setup } ) => {
			vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
			setup();
			const env = await makeSite();
			const put = vi.spyOn( env.USAGE_KV, 'put' );
			const { ctx, flushWaitUntil } = makeCtx();
			const res = await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx );
			const text = await res.text();
			const events = parseEvents( text );
			await flushWaitUntil();

			// Sonnet 5.5 has a refusal fallback, so its stream is read ahead of the
			// client. Text read before the upstream failed may not reach the client,
			// so this does not assert any text events.
			expect( only( events, 'error' ) ).toHaveLength( 1 );
			expect( only( events, 'done' ) ).toHaveLength( 0 );
			expect( events[ events.length - 1 ].event ).toBe( 'error' );
			expect( put ).not.toHaveBeenCalled();
			expect( text ).not.toContain( 'SECRET_UPSTREAM' );
		}
	);

	it( 'a settlement failure after a complete upstream sends error internal_error and no done', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		const original = ClaudeAccumulator.prototype.finalResponse;
		vi.spyOn( ClaudeAccumulator.prototype, 'finalResponse' ).mockImplementation( function (
			this: ClaudeAccumulator,
			fallback: number
		) {
			const real = original.call( this, fallback );
			return {
				...real,
				usage: {
					get input_tokens(): number {
						throw new TypeError( 'settle boom' );
					},
					output_tokens: 1,
				},
			};
		} );
		stubSse( nativeSse( 'claude', FIXTURES.plain ) );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points } );
		const { ctx, flushWaitUntil } = makeCtx();
		const events = await readSse(
			await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		expect( only( events, 'done' ) ).toHaveLength( 0 );
		expect( only( events, 'error' ) ).toEqual( [
			{ event: 'error', data: { code: 'internal_error', error: 'Internal proxy error' } },
		] );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].doubles?.[ 0 ] ).toBe( 500 );
	} );
} );

function parseEvents( text: string ): ParsedEvent[] {
	return text
		.split( '\n\n' )
		.filter( ( b ) => b.trim() )
		.map( ( b ) => {
			const [ ev, data ] = b.split( '\n' );
			return { event: ev.slice( 7 ), data: JSON.parse( data.slice( 6 ) ) };
		} );
}

// ── Truncated upstream body ──────────────────────────────────────────────────

describe( 'stream: an upstream body that ends before the end marker is an unbilled error', () => {
	const truncated: Record< FixtureProvider, () => string[] > = {
		// Everything up to, but without, message_stop.
		claude: () => msgs( claudeSseMessages( FIXTURES.plain ).slice( 0, -1 ) ),
		// Text and usage chunk, but no [DONE].
		openai: () => msgs( openaiSseMessages( FIXTURES.plain ).slice( 0, -1 ) ),
		// Text chunks, but not the finishReason chunk.
		gemini: () => msgs( geminiSseMessages( FIXTURES.plain ).slice( 0, -1 ) ),
	};

	async function run( provider: FixtureProvider, body: string | string[] ) {
		const errors = vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		stubSse( body );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { allProviders: true, points } );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch(
			chatRequest( { ...BASE, provider, stream: true } ),
			env,
			ctx
		);
		expect( res.status ).toBe( 200 );
		const events = parseEvents( await res.text() );
		await flushWaitUntil();
		expect( only( events, 'done' ) ).toHaveLength( 0 );
		expect( only( events, 'error' ) ).toHaveLength( 1 );
		expect( events[ events.length - 1 ] ).toEqual( {
			event: 'error',
			data: {
				code: 'provider_unavailable',
				error: 'This AI model is temporarily unavailable.',
			},
		} );
		expect( put ).not.toHaveBeenCalled();
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].doubles?.[ 0 ] ).toBe( 503 );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'upstream_error' );
		expect( points[ 0 ].blobs?.[ 6 ] ).toBe( 'upstream_stream' );
		expect( errors ).toHaveBeenCalledWith( 'stream: upstream error', expect.anything() );
		return events;
	}

	it.each( [ 'claude', 'openai', 'gemini' ] as const )(
		'%s: body closes without the end marker',
		async ( provider ) => {
			const events = await run( provider, truncated[ provider ]() );
			expect( only( events, 'text' ).length ).toBeGreaterThan( 0 );
		}
	);

	it.each( [ 'claude', 'openai', 'gemini' ] as const )(
		'%s: empty body',
		async ( provider ) => {
			const events = await run( provider, [] );
			expect( only( events, 'text' ) ).toHaveLength( 0 );
		}
	);
} );

// ── Usage write failure ──────────────────────────────────────────────────────

describe( 'stream: usage write failure', () => {
	function failUsagePut( env: Env ) {
		const original = env.USAGE_KV.put.bind( env.USAGE_KV );
		vi.spyOn( env.USAGE_KV, 'put' ).mockImplementation( async ( key, ...rest ) => {
			if ( String( key ).startsWith( 'usage:' ) ) {
				const e = new Error( 'KV put() limit exceeded' );
				e.name = 'KVLimitError';
				throw e;
			}
			return original( key, ...( rest as [ string ] ) );
		} );
	}

	it( 'still sends done, without credits_used / credits_month, and records usage_write_failed', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		stubSse( nativeSse( 'claude', FIXTURES.plain ) );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points } );
		failUsagePut( env );
		const { ctx, flushWaitUntil } = makeCtx();
		const events = await readSse(
			await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx )
		);
		await flushWaitUntil();
		const done = only( events, 'done' );
		expect( done ).toHaveLength( 1 );
		expect( done[ 0 ].data ).not.toHaveProperty( 'credits_used' );
		expect( done[ 0 ].data ).not.toHaveProperty( 'credits_month' );
		expect( points[ 0 ].blobs?.[ 6 ] ).toBe( 'usage_write_failed' );
	} );

	it( 'a cancel whose usage write fails records usage_write_failed, not cancelled', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		stubSse( msgs( [ claudeStart( 10 ), claudeTextBlock, claudeText( 'hi' ) ] ), { hang: true } );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points } );
		failUsagePut( env );
		const { ctx, flushWaitUntil } = makeCtx();
		const res = await worker.fetch( chatRequest( { ...BASE, stream: true } ), env, ctx );
		await readThenCancel( res, 2 );
		await flushWaitUntil();
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].doubles?.[ 0 ] ).toBe( 200 );
		expect( points[ 0 ].blobs?.[ 6 ] ).toBe( 'usage_write_failed' );
	} );
} );
