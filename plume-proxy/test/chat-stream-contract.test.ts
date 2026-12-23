/// <reference types="@cloudflare/workers-types" />

// Parity contract (spec §5.3): a completed stream bills and answers exactly
// like the same JSON request, driven by the same upstream fixture.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { FREE_CLAUDE_WEIGHT } from './helpers/free-claude-weight';
import { makeCtx, readSse, sseResponse, sseText } from './helpers/stream';
import { readUsage, seedUsage } from './helpers/usage';
import {
	FIXTURES,
	TEXT_AND_TOOL,
	claudeJson,
	claudeSseMessages,
	type ReplyFixture,
} from './fixtures/provider-usage';
import type { SiteRecord } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'c0ffee'.padEnd( 64, '0' );
const PRIOR = 0.7;

async function makeSiteEnv() {
	const env = makeEnv();
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier: 'free',
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	await seedUsage( env, TOKEN, PRIOR );
	return env;
}

function request( body: Record< string, unknown > ) {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( body ),
	} );
}

/** Upstream stub: JSON for a JSON request, SSE for a streaming one. */
function stubUpstream( fixture: ReplyFixture ) {
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( _url: string, init: RequestInit ) => {
			const sent = JSON.parse( init.body as string ) as { stream?: boolean };
			return sent.stream === true
				? sseResponse( sseText( claudeSseMessages( fixture ) ), {
						chunkBytes: 7,
						signal: init.signal,
				  } )
				: new Response( JSON.stringify( claudeJson( fixture ) ), {
						status: 200,
				  } );
		} )
	);
}

async function storedUsage( env: ReturnType< typeof makeEnv > ) {
	return readUsage( env, TOKEN );
}

type Body = Record< string, unknown > & {
	content: string;
	tool_calls?: Array< Record< string, unknown > & { id: string; arguments: unknown } >;
};

const rows = ( [ 'chat', 'generator' ] as const ).flatMap( ( feature ) =>
	Object.keys( FIXTURES ).map( ( fixture ) => ( { fixture, feature } ) )
);

describe( 'streamed /v1/chat matches the JSON reply', () => {
	it.each( rows )(
		'$fixture / $feature',
		async ( { fixture, feature } ) => {
			vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
			const f = FIXTURES[ fixture ];
			stubUpstream( f );
			const payload = {
				messages: [ { role: 'user', content: 'Hello' } ],
				provider: 'claude',
				feature,
			};
			const envA = await makeSiteEnv();
			const envB = await makeSiteEnv();

			const resA = await worker.fetch( request( payload ), envA );
			expect( resA.status ).toBe( 200 );
			const a = ( await resA.json() ) as Body;

			const { ctx, flushWaitUntil } = makeCtx();
			const resB = await worker.fetch( request( { ...payload, stream: true } ), envB, ctx );
			expect( resB.status ).toBe( 200 );
			expect( resB.headers.get( 'Content-Type' ) ).toBe(
				'text/event-stream; charset=utf-8'
			);
			const events = await readSse( resB );
			await flushWaitUntil();

			const dones = events.filter( ( e ) => e.event === 'done' );
			expect( dones ).toHaveLength( 1 );
			expect( events[ events.length - 1 ].event ).toBe( 'done' );
			const b = dones[ 0 ].data as Body;

			expect( Object.keys( b ).sort() ).toEqual( Object.keys( a ).sort() );
			expect( b.credits_charged ).toBe( a.credits_charged );
			expect( b.usage ).toEqual( a.usage );
			expect( b.content ).toBe( a.content );
			expect( b.model ).toBe( a.model );
			expect( b.credits_used ).toBe( a.credits_used );
			expect( b.credits_month ).toBe( a.credits_month );

			const starts = events
				.filter( ( e ) => e.event === 'tool_start' )
				.map( ( e ) => e.data as { index: number; id: string; name: string } );
			expect( b.tool_calls ).toEqual( a.tool_calls );
			expect( starts.map( ( s ) => s.id ) ).toEqual(
				( b.tool_calls ?? [] ).map( ( t ) => t.id )
			);

			const storedA = await storedUsage( envA );
			const storedB = await storedUsage( envB );
			expect( storedB ).toEqual( storedA );

			// Text deltas add up to the reply, and each tool's deltas to its arguments.
			const text = events
				.filter( ( e ) => e.event === 'text' )
				.map( ( e ) => e.data.delta )
				.join( '' );
			expect( text ).toBe( b.content );
			( b.tool_calls ?? [] ).forEach( ( call, index ) => {
				const json = events
					.filter(
						( e ) => e.event === 'tool_delta' && e.data.index === index
					)
					.map( ( e ) => e.data.partial_json )
					.join( '' );
				expect( JSON.parse( json ) ).toEqual( call.arguments );
			} );

			// Exactly one start, first, carrying the input usage.
			const startEvents = events.filter( ( e ) => e.event === 'start' );
			expect( startEvents ).toHaveLength( 1 );
			expect( events[ 0 ].event ).toBe( 'start' );
			expect( startEvents[ 0 ].data.model ).toBe( a.model );
			expect( startEvents[ 0 ].data.usage ).toEqual( {
				input_tokens: f.input,
				output_tokens: 1,
				...( f.cacheWrite ? { cache_creation_input_tokens: f.cacheWrite } : {} ),
				...( f.cacheRead ? { cache_read_input_tokens: f.cacheRead } : {} ),
			} );
		}
	);

	// Absolute values already proven for the JSON path in chat-proxy.test.ts.
	// The weight-1 figure times the free Claude weight.
	it.each( [
		[ 'cache_write', 1.125 * FREE_CLAUDE_WEIGHT ],
		[ 'cache_read', 1.05 * FREE_CLAUDE_WEIGHT ],
	] as const )(
		'%s stream stores the expected raw units',
		async ( fixture, raw ) => {
			stubUpstream( FIXTURES[ fixture ] );
			const env = await makeSiteEnv();
			await seedUsage( env, TOKEN, 0 );
			const { ctx, flushWaitUntil } = makeCtx();
			const res = await worker.fetch(
				request( {
					messages: [ { role: 'user', content: 'Hello' } ],
					provider: 'claude',
					feature: 'chat',
					stream: true,
				} ),
				env,
				ctx
			);
			await readSse( res );
			await flushWaitUntil();
			expect( ( await storedUsage( env ) ).total ).toBeCloseTo( raw, 10 );
		}
	);
} );

// The `done` event is authoritative: a reply with text next to a tool call keeps its first
// text block, the same as the JSON reply. The PHP client builds its result from `done`.
describe( 'text next to a tool call', () => {
	it( 'done carries the first text block, equal to the JSON reply', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		stubUpstream( TEXT_AND_TOOL );
		const content = TEXT_AND_TOOL.texts[ 0 ];
		const payload = {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
			feature: 'chat',
		};

		const resA = await worker.fetch( request( payload ), await makeSiteEnv() );
		const a = ( await resA.json() ) as Body;

		const { ctx, flushWaitUntil } = makeCtx();
		const resB = await worker.fetch(
			request( { ...payload, stream: true } ),
			await makeSiteEnv(),
			ctx
		);
		const events = await readSse( resB );
		await flushWaitUntil();
		const b = events.find( ( e ) => e.event === 'done' )?.data as Body;

		expect( a.content ).toBe( content );
		expect( b.content ).toBe( content );
		expect( b.tool_calls ).toHaveLength( 1 );

		// The text preview was streamed in full.
		const preview = events
			.filter( ( e ) => e.event === 'text' )
			.map( ( e ) => e.data.delta )
			.join( '' );
		expect( preview ).toBe( content );
	} );
} );
