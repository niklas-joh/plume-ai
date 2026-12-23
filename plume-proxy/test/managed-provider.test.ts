/// <reference types="@cloudflare/workers-types" />

// Managed credits run on Claude only. A plugin from before 2.1.0 still asks for
// OpenAI or Gemini by name, and it shows the `error` text as it stands, so that
// text has to tell the site owner what to do.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { makeCtx } from './helpers/stream';
import { readUsage } from './helpers/usage';
import type { SiteRecord } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'beef'.padEnd( 64, '2' );

async function makeSite( tier: SiteRecord[ 'tier' ] ) {
	const env = makeEnv();
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier,
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	// A switch left over from when KV could turn providers back on.
	await env.USAGE_KV.put(
		'config:models',
		JSON.stringify( { enabled_providers: [ 'claude', 'openai', 'gemini' ] } )
	);
	return env;
}

function chatRequest( body: Record< string, unknown > ) {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			feature: 'chat',
			...body,
		} ),
	} );
}

function stubClaude() {
	const fetchMock = vi.fn(
		async () =>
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

describe( 'a request for a provider managed credits no longer run on', () => {
	it.each(
		[ 'openai', 'gemini' ].flatMap( ( provider ) =>
			( [ 'free', 'pro_managed' ] as const ).flatMap( ( tier ) =>
				[ false, true ].map( ( stream ) => ( { provider, tier, stream } ) )
			)
		)
	)(
		'asks for an update: $provider on $tier, stream $stream',
		async ( { provider, tier, stream } ) => {
			const env = await makeSite( tier );
			const fetchMock = stubClaude();

			const res = await worker.fetch(
				chatRequest( { provider, stream } ),
				env,
				makeCtx().ctx
			);

			expect( res.status ).toBe( 400 );
			expect( res.headers.get( 'Content-Type' ) ).toBe( 'application/json' );
			const json = ( await res.json() ) as { error: string; code: string };
			expect( json.code ).toBe( 'plugin_update_required' );
			expect( json.error ).toContain( 'update the Plume AI plugin' );
			expect( fetchMock ).not.toHaveBeenCalled();
			expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
		}
	);

	// Plugins before 1.11.0 send no feature with the request.
	it( 'asks for an update when the request names no feature', async () => {
		const env = await makeSite( 'free' );
		const fetchMock = stubClaude();

		const res = await worker.fetch(
			chatRequest( { provider: 'openai', feature: undefined } ),
			env,
			makeCtx().ctx
		);

		expect( res.status ).toBe( 400 );
		expect( ( ( await res.json() ) as { code: string } ).code ).toBe(
			'plugin_update_required'
		);
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'still tells a pro_byok site to call its provider itself', async () => {
		const env = await makeSite( 'pro_byok' );
		const res = await worker.fetch(
			chatRequest( { provider: 'openai' } ),
			env,
			makeCtx().ctx
		);
		expect( res.status ).toBe( 403 );
	} );
} );

describe( 'a request that names Claude or no provider', () => {
	it.each( [ { provider: 'claude' }, {} ] )(
		'is answered by Claude (%j)',
		async ( extra ) => {
			const env = await makeSite( 'free' );
			const fetchMock = stubClaude();

			const res = await worker.fetch(
				chatRequest( extra ),
				env,
				makeCtx().ctx
			);

			expect( res.status ).toBe( 200 );
			expect( ( ( await res.json() ) as { model: string } ).model ).toBe(
				'claude-sonnet-5-5'
			);
			expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		}
	);
} );
