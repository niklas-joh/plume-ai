/// <reference types="@cloudflare/workers-types" />

/**
 * Requests that run at the same time count against the monthly allowance before
 * they are charged.
 */

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import {
	estimatedCreditUnits,
	ESTIMATE_BYTES_PER_TOKEN,
	MONTHLY_CREDIT_LIMITS,
	FLAT_FEATURE_CREDITS,
} from '../src/credits';
import { counterFor } from '../src/usageStore';
import {
	HOLD_LAPSE_MS,
	MAX_CALLS_AT_ONCE,
	UsageCounter,
} from '../src/usageCounter';
import type { Env, SiteRecord } from '../src/types';
import { makeEnv } from './helpers/kv-mock';
import { makeSqlStorage } from './helpers/sql-storage';
import { currentMonthKey } from './helpers/month';
import { claudeSseMessages, FIXTURES } from './fixtures/provider-usage';
import { makeCtx, readSse, readThenCancel, sseResponse, sseText } from './helpers/stream';
import { failCounterCharge, readUsage, seedUsage } from './helpers/usage';

afterEach( () => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	vi.useRealTimers();
} );

const TOKEN =
	'aaaa9999bbbb2222cccc3333dddd4444eeee5555ffff6666aaaa1111bbbb2222';
const MONTH = currentMonthKey();
const LIMIT = MONTHLY_CREDIT_LIMITS.free;

async function siteEnv(): Promise< Env > {
	const env = makeEnv();
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier: 'free',
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	return env;
}

function request( extra: Record< string, unknown > = {} ): Request {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
			feature: 'chat',
			...extra,
		} ),
	} );
}

const reply = ( text = 'Hi' ): Response =>
	new Response(
		JSON.stringify( {
			content: text ? [ { type: 'text', text } ] : [],
			usage: { input_tokens: 600, output_tokens: 10 },
		} ),
		{ status: 200 }
	);

function stubUpstream( make: () => Response = reply ) {
	const upstream = vi.fn< ( url: string, init: RequestInit ) => Promise< Response > >(
		async () => make()
	);
	vi.stubGlobal( 'fetch', upstream );
	return upstream;
}

async function send( env: Env, extra: Record< string, unknown > = {} ) {
	const { ctx, flushWaitUntil } = makeCtx();
	const response = await worker.fetch( request( extra ), env, ctx );
	return { response, flushWaitUntil };
}

/** Whether a call still gets through with one credit left. */
async function nextCallAdmitted( env: Env ): Promise< number > {
	await seedUsage( env, TOKEN, LIMIT - 1 );
	stubUpstream();
	return ( await send( env ) ).response.status;
}

describe( 'requests running at the same time', () => {
	it( 'sends only one of them on when one credit is left, and charges only that one', async () => {
		const env = await siteEnv();
		await seedUsage( env, TOKEN, LIMIT - 1 );
		const upstream = stubUpstream();

		const responses = await Promise.all(
			Array.from( { length: 20 }, () => send( env ) )
		);
		const statuses = responses.map( ( r ) => r.response.status );

		expect( upstream ).toHaveBeenCalledTimes( 1 );
		expect( statuses.filter( ( s ) => s === 200 ) ).toHaveLength( 1 );
		const refused = responses.find( ( r ) => r.response.status !== 200 )!;
		expect( refused.response.status ).toBe( 403 );
		expect( await refused.response.json() ).toMatchObject( {
			code: 'requests_busy',
		} );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBeLessThan( LIMIT + 1 );
	} );

	it( 'sends on no more long answers than the allowance can cover', async () => {
		const env = await siteEnv();
		const upstream = stubUpstream();

		await Promise.all(
			Array.from( { length: 40 }, () => send( env, { max_tokens: 100_000 } ) )
		);

		// Each may write 6,000 tokens, which alone is more than five credits.
		expect( upstream.mock.calls.length ).toBeGreaterThan( 1 );
		expect( upstream.mock.calls.length ).toBeLessThanOrEqual( MAX_CALLS_AT_ONCE );
	} );

	it( 'runs no more than ten of a site\'s calls at once, however small', async () => {
		const env = await siteEnv();
		const upstream = stubUpstream();

		await Promise.all(
			Array.from( { length: 30 }, () => send( env, { max_tokens: 1 } ) )
		);

		expect( upstream ).toHaveBeenCalledTimes( MAX_CALLS_AT_ONCE );
	} );

	it.each( [
		[ 'an image by address', { type: 'image', source: { type: 'url', url: 'https://example.com/a.png' } } ],
		[ 'an image sent inside the request', { type: 'image', source: { type: 'base64', media_type: 'image/png', data: 'AA==' } } ],
		[ 'a document held by another block', { type: 'web_fetch_tool_result', tool_use_id: 't', content: { type: 'web_fetch_result', content: { type: 'document', source: { type: 'url', url: 'https://example.com/a.pdf' } } } } ],
		[ 'a document', { type: 'document', source: { type: 'base64', media_type: 'application/pdf', data: 'AA==' } } ],
		[ 'an address inside a tool result', { type: 'tool_result', tool_use_id: 't', content: [ { type: 'image', source: { type: 'url', url: 'https://example.com/a.png' } } ] } ],
	] )( 'refuses %s in chat, without calling the provider', async ( _name, block ) => {
		const env = await siteEnv();
		const upstream = stubUpstream();

		const { response } = await send( env, {
			messages: [ { role: 'user', content: [ block ] } ],
		} );

		expect( response.status ).toBe( 400 );
		expect( await response.json() ).toMatchObject( { code: 'unsupported_content' } );
		expect( upstream ).not.toHaveBeenCalled();
	} );

	it( 'ends and charges a stream nobody reads before its hold can lapse', async () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'clearTimeout', 'Date' ] } );
		const env = await siteEnv();
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		vi.stubGlobal(
			'fetch',
			vi.fn( async ( _url: string, init: RequestInit ) =>
				sseResponse( sseText( claudeSseMessages( FIXTURES.plain ) ), {
					hang: true,
					signal: init.signal,
				} )
			)
		);
		const { flushWaitUntil } = await send( env, { stream: true } );

		await vi.advanceTimersByTimeAsync( HOLD_LAPSE_MS - 30_000 );
		await flushWaitUntil();

		expect( ( await readUsage( env, TOKEN ) ).total ).toBeGreaterThan( 0 );
	} );

	it( 'tells a reader whose stream ran out of time that it failed', async () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'clearTimeout', 'Date' ] } );
		const env = await siteEnv();
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		vi.stubGlobal(
			'fetch',
			vi.fn( async ( _url: string, init: RequestInit ) =>
				sseResponse( sseText( claudeSseMessages( FIXTURES.plain ).slice( 0, -2 ) ), {
					hang: true,
					signal: init.signal,
				} )
			)
		);
		const { response, flushWaitUntil } = await send( env, { stream: true } );
		const text = response.text();

		await vi.advanceTimersByTimeAsync( HOLD_LAPSE_MS - 30_000 );
		await flushWaitUntil();

		expect( await text ).toContain( 'event: error' );
		expect( await text ).not.toContain( 'event: done' );
	} );

	it( 'lets one call through while anything is left, however large it is', async () => {
		const env = await siteEnv();
		await seedUsage( env, TOKEN, LIMIT - 1 );
		stubUpstream();

		const { response } = await send( env, {
			messages: [ { role: 'user', content: 'a'.repeat( 600_000 ) } ],
		} );

		expect( response.status ).toBe( 200 );
	} );

	it.each( [ -1e12, 0, 'lots', null ] )(
		'treats max_tokens of %s as not given',
		async ( maxTokens ) => {
			const env = await siteEnv();
			await seedUsage( env, TOKEN, LIMIT - 1 );
			const upstream = stubUpstream();

			const responses = await Promise.all(
				Array.from( { length: 5 }, () => send( env, { max_tokens: maxTokens } ) )
			);

			expect( upstream ).toHaveBeenCalledTimes( 1 );
			expect(
				JSON.parse( upstream.mock.calls[ 0 ][ 1 ].body as string ).max_tokens
			).toBe( 1000 );
			expect( responses.filter( ( r ) => r.response.status === 403 ) ).toHaveLength( 4 );
		}
	);
} );

describe( 'what a call set aside is given back', () => {
	it( 'after a reply', async () => {
		const env = await siteEnv();
		stubUpstream();
		await send( env, { max_tokens: 6000 } );
		expect( await nextCallAdmitted( env ) ).toBe( 200 );
	} );

	it( 'after the provider refuses the call', async () => {
		const env = await siteEnv();
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		stubUpstream( () => new Response( '{}', { status: 500 } ) );
		expect( ( await send( env ) ).response.status ).toBe( 503 );
		expect( await nextCallAdmitted( env ) ).toBe( 200 );
	} );

	it( 'after a reply with no text', async () => {
		const env = await siteEnv();
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		await seedUsage( env, TOKEN, LIMIT - 1 );
		stubUpstream( () => reply( '' ) );
		const { response } = await send( env, { feature: 'seo' } );
		expect( response.status ).toBe( 502 );
		expect( await nextCallAdmitted( env ) ).toBe( 200 );
	} );

	it( 'after the charge fails', async () => {
		const env = await siteEnv();
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		failCounterCharge( env );
		stubUpstream();
		expect( ( await send( env, { max_tokens: 6000 } ) ).response.status ).toBe( 200 );
		vi.restoreAllMocks();
		expect( await nextCallAdmitted( env ) ).toBe( 200 );
	} );

	it( 'after a SEO call is turned away for too many empty replies', async () => {
		const env = await siteEnv();
		await counterFor( env, TOKEN ).unchargedSettle( '', MONTH, 100 );
		await seedUsage( env, TOKEN, LIMIT - 1 );
		stubUpstream();
		const { response } = await send( env, { feature: 'seo' } );
		expect( response.status ).toBe( 403 );
		expect( await nextCallAdmitted( env ) ).toBe( 200 );
	} );

	it.each( [
		[ 'a finished stream', () => sseResponse( sseText( claudeSseMessages( FIXTURES.plain ) ) ), false ],
		[ 'a stream that breaks', () => sseResponse( '', { failAfter: true } ), false ],
		[ 'a stopped stream', () => sseResponse( sseText( claudeSseMessages( FIXTURES.plain ) ), { chunkBytes: 40 } ), true ],
	] )( 'after %s', async ( _name, upstream, stop ) => {
		const env = await siteEnv();
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		stubUpstream( upstream as () => Response );
		const { response, flushWaitUntil } = await send( env, { stream: true, max_tokens: 6000 } );
		if ( stop ) {
			await readThenCancel( response, 1 );
		} else {
			await readSse( response );
		}
		await flushWaitUntil();
		expect( await nextCallAdmitted( env ) ).toBe( 200 );
	} );
} );

describe( 'UsageCounter holds', () => {
	it( 'counts what is set aside until it is released or lapses', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		// Not returned from an async function: awaiting a stub would call `then`.
		const env = await siteEnv();
		const stub = counterFor( env, TOKEN );
		const first = await stub.reserve( TOKEN, MONTH, 10, 10 );
		expect( first ).toMatchObject( { ok: true, used: 0 } );
		expect( await stub.reserve( TOKEN, MONTH, 1, 10 ) ).toEqual( {
			ok: false,
			reached: false,
			used: 0,
		} );

		vi.advanceTimersByTime( HOLD_LAPSE_MS + 1 );
		const later = await stub.reserve( TOKEN, MONTH, 10, 10 );
		expect( later.ok ).toBe( true );

		await stub.release( ( later as { token: string } ).token );
		expect( ( await stub.reserve( TOKEN, MONTH, 1, 10 ) ).ok ).toBe( true );
	} );

	it( 'lets a call through when the hold cannot be stored', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const sql = makeSqlStorage();
		const stored = {
			exec( query: string, ...bindings: unknown[] ) {
				if ( query.startsWith( 'INSERT INTO credit_holds' ) ) {
					throw new Error( 'write limit' );
				}
				return sql.exec( query, ...bindings );
			},
		};
		const counter = new UsageCounter(
			{
				storage: { sql: stored },
				blockConcurrencyWhile: ( run: () => Promise< unknown > ) => run(),
			} as unknown as DurableObjectState,
			await siteEnv()
		);

		expect( await counter.reserve( TOKEN, MONTH, 5, 10 ) ).toEqual( {
			ok: true,
			used: 0,
		} );
	} );
} );

describe( 'estimatedCreditUnits', () => {
	it( 'is the fee for a fixed price feature, whatever the size', () => {
		expect( estimatedCreditUnits( 'seo', 1_000_000, 512, 3 ) ).toBe(
			FLAT_FEATURE_CREDITS.seo
		);
	} );

	it( 'counts the request size and the most the reply may be for chat', () => {
		expect(
			estimatedCreditUnits( 'chat', 3000 * ESTIMATE_BYTES_PER_TOKEN, 1000, 1 )
		).toBe( 2 );
	} );
} );
