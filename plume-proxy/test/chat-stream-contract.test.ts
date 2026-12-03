/// <reference types="@cloudflare/workers-types" />

// Parity contract (spec §5.3): a completed stream bills and answers exactly
// like the same JSON request, driven by the same upstream fixture.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { enableAllProviders, makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { FREE_CLAUDE_WEIGHT } from './helpers/free-claude-weight';
import { makeCtx, readSse, sseResponse } from './helpers/stream';
import {
	FIXTURES,
	TEXT_AND_TOOL,
	nativeJson,
	nativeSse,
	type FixtureProvider,
	type ReplyFixture,
} from './fixtures/provider-usage';
import type { SiteRecord } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'c0ffee'.padEnd( 64, '0' );
const PRIOR = '0.7';

async function makeSiteEnv( provider: FixtureProvider ) {
	const env = makeEnv();
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier: 'free',
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	await env.USAGE_KV.put( `usage:${ TOKEN }:${ currentMonthKey() }`, PRIOR );
	if ( provider !== 'claude' ) {
		await enableAllProviders( env );
	}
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
function stubUpstream( provider: FixtureProvider, fixture: ReplyFixture ) {
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( url: string, init: RequestInit ) => {
			const sent = JSON.parse( init.body as string ) as { stream?: boolean };
			const streaming =
				sent.stream === true || String( url ).includes( ':streamGenerateContent' );
			return streaming
				? sseResponse( nativeSse( provider, fixture ), {
						chunkBytes: 7,
						signal: init.signal,
				  } )
				: new Response( JSON.stringify( nativeJson( provider, fixture ) ), {
						status: 200,
				  } );
		} )
	);
}

async function storedUsage( env: ReturnType< typeof makeEnv > ) {
	return env.USAGE_KV.getWithMetadata( `usage:${ TOKEN }:${ currentMonthKey() }` );
}

type Body = Record< string, unknown > & {
	content: string;
	tool_calls?: Array< Record< string, unknown > & { id: string; arguments: unknown } >;
};

interface Row {
	provider: FixtureProvider;
	fixture: string;
	feature: 'chat' | 'generator';
	requestProvider?: FixtureProvider;
}

const rows: Row[] = [];
for ( const feature of [ 'chat', 'generator' ] as const ) {
	for ( const provider of [ 'claude', 'openai', 'gemini' ] as const ) {
		for ( const fixture of Object.keys( FIXTURES ) ) {
			if (
				provider !== 'claude' &&
				( fixture === 'cache_write' || fixture === 'two_text_blocks' )
			) {
				continue;
			}
			rows.push( { provider, fixture, feature } );
		}
	}
	// TEMPORARY(#1020): OpenAI requested while disabled is served by Claude.
	rows.push( { provider: 'claude', fixture: 'plain', feature, requestProvider: 'openai' } );
}

describe( 'streamed /v1/chat matches the JSON reply', () => {
	it.each( rows )(
		'$provider / $fixture / $feature (requested: $requestProvider)',
		async ( { provider, fixture, feature, requestProvider } ) => {
			vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
			const f = FIXTURES[ fixture ];
			stubUpstream( provider, f );
			const payload = {
				messages: [ { role: 'user', content: 'Hello' } ],
				provider: requestProvider ?? provider,
				feature,
			};
			const envA = await makeSiteEnv( provider );
			const envB = await makeSiteEnv( provider );
			if ( requestProvider ) {
				// Keep OpenAI disabled so the request is substituted.
				await envA.USAGE_KV.delete( 'config:models' );
				await envB.USAGE_KV.delete( 'config:models' );
			}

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
			if ( provider === 'gemini' ) {
				const strip = ( calls?: Body[ 'tool_calls' ] ) =>
					calls?.map( ( { id: _id, ...rest } ) => rest );
				expect( strip( b.tool_calls ) ).toEqual( strip( a.tool_calls ) );
			} else {
				expect( b.tool_calls ).toEqual( a.tool_calls );
			}
			expect( starts.map( ( s ) => s.id ) ).toEqual(
				( b.tool_calls ?? [] ).map( ( t ) => t.id )
			);

			const storedA = await storedUsage( envA );
			const storedB = await storedUsage( envB );
			expect( storedB.value ).toBe( storedA.value );
			expect( storedB.metadata ).toEqual( storedA.metadata );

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

			// Exactly one start, first; only Claude's carries usage.
			const startEvents = events.filter( ( e ) => e.event === 'start' );
			expect( startEvents ).toHaveLength( 1 );
			expect( events[ 0 ].event ).toBe( 'start' );
			expect( startEvents[ 0 ].data.model ).toBe( a.model );
			if ( provider === 'claude' ) {
				expect( startEvents[ 0 ].data.usage ).toEqual( {
					input_tokens: f.input,
					output_tokens: 1,
					...( f.cacheWrite ? { cache_creation_input_tokens: f.cacheWrite } : {} ),
					...( f.cacheRead ? { cache_read_input_tokens: f.cacheRead } : {} ),
				} );
			} else {
				expect( startEvents[ 0 ].data ).not.toHaveProperty( 'usage' );
			}
		}
	);

	// Absolute values already proven for the JSON path in chat-proxy.test.ts.
	// The Claude rows are the weight-1 figure times the free Claude weight.
	it.each( [
		[ 'claude', 'cache_write', 1.125 * FREE_CLAUDE_WEIGHT ],
		[ 'claude', 'cache_read', 1.1 * FREE_CLAUDE_WEIGHT ],
		[ 'openai', 'cache_read', 0.11 ],
		[ 'gemini', 'cache_read', 1.1 ],
	] as const )(
		'%s %s stream stores the expected raw units',
		async ( provider, fixture, raw ) => {
			stubUpstream( provider, FIXTURES[ fixture ] );
			const env = await makeSiteEnv( provider );
			await env.USAGE_KV.put( `usage:${ TOKEN }:${ currentMonthKey() }`, '0' );
			const { ctx, flushWaitUntil } = makeCtx();
			const res = await worker.fetch(
				request( {
					messages: [ { role: 'user', content: 'Hello' } ],
					provider,
					feature: 'chat',
					stream: true,
				} ),
				env,
				ctx
			);
			await readSse( res );
			await flushWaitUntil();
			expect( Number( ( await storedUsage( env ) ).value ) ).toBeCloseTo( raw, 10 );
		}
	);
} );

// The `done` event is authoritative: for OpenAI and Gemini a reply with text and a tool
// call streams the text as a preview, yet the final body (and so the JSON reply) has no
// content. Claude keeps its first text block. The PHP client builds its result from `done`.
describe( 'text next to a tool call', () => {
	it.each( [
		[ 'claude', TEXT_AND_TOOL.texts[ 0 ] ],
		[ 'openai', '' ],
		[ 'gemini', '' ],
	] as const )(
		'%s: done carries content %j, equal to the JSON reply',
		async ( provider, content ) => {
			vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
			stubUpstream( provider, TEXT_AND_TOOL );
			const payload = {
				messages: [ { role: 'user', content: 'Hello' } ],
				provider,
				feature: 'chat',
			};

			const resA = await worker.fetch( request( payload ), await makeSiteEnv( provider ) );
			const a = ( await resA.json() ) as Body;

			const { ctx, flushWaitUntil } = makeCtx();
			const resB = await worker.fetch(
				request( { ...payload, stream: true } ),
				await makeSiteEnv( provider ),
				ctx
			);
			const events = await readSse( resB );
			await flushWaitUntil();
			const b = events.find( ( e ) => e.event === 'done' )?.data as Body;

			expect( a.content ).toBe( content );
			expect( b.content ).toBe( content );
			expect( b.tool_calls ).toHaveLength( 1 );

			// The text preview was streamed in full, whatever done says.
			const preview = events
				.filter( ( e ) => e.event === 'text' )
				.map( ( e ) => e.data.delta )
				.join( '' );
			expect( preview ).toBe( TEXT_AND_TOOL.texts[ 0 ] );
		}
	);
} );
