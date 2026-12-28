/// <reference types="@cloudflare/workers-types" />

// Limits on the fixed price features (seo, images, generator): what a request
// may hold, and the monthly count of replies that had no text.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import {
	FLAT_LIMITS,
	UNCHARGED_LIMIT,
	limitFlatRequest,
} from '../src/flatFeatures';
import {
	GENERATOR_CREDITS,
	IMAGE_CREDITS,
	SEO_CREDITS,
} from '../src/credits';
import { MAX_CALLS_AT_ONCE } from '../src/usageCounter';
import { counterFor } from '../src/usageStore';
import { BLOB, DOUBLE } from '../src/metrics';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { readUsage } from './helpers/usage';
import { makeCtx, readSse, sseResponse, sseText } from './helpers/stream';
import { claudeSseMessages, FIXTURES } from './fixtures/provider-usage';
import type { Env, ProxyRequest, SiteRecord } from '../src/types';

afterEach( () => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
} );

const TOKEN = 'cafe'.padEnd( 64, '7' );
const MONTH = currentMonthKey();
const HAIKU_5_5 = 'claude-haiku-5-5';
const SONNET_5_5 = 'claude-sonnet-5-5';
const IMAGE_DATA = 'A'.repeat( 409_600 );

const bytes = ( text: string ) => new TextEncoder().encode( text ).length;

/** The featured image message, as the plugin's Claude provider builds it. */
const IMAGE_MESSAGES = {
	claude: {
		role: 'user',
		content: [
			{
				type: 'image',
				source: {
					type: 'base64',
					media_type: 'image/jpeg',
					data: IMAGE_DATA,
				},
			},
			{ type: 'text', text: 'Describe this.' },
		],
	},
};

function request( extra: Record< string, unknown > ): ProxyRequest {
	return {
		messages: [ { role: 'user', content: 'Write it.' } ],
		provider: 'claude',
		feature: 'generator',
		...extra,
	} as ProxyRequest;
}

describe( 'limitFlatRequest: requests the plugin sends are unchanged', () => {
	const cases: Array< [ string, ProxyRequest ] > = [
		[
			'seo text',
			request( {
				feature: 'seo',
				system: 'You are an expert SEO specialist for WordPress blogs.',
				max_tokens: 512,
			} ),
		],
		[
			'images',
			request( { feature: 'images', system: 'Art director.', max_tokens: 400 } ),
		],
		[
			'generator with a long cached system prompt',
			request( {
				system: [
					{
						type: 'text',
						text: 'voice '.repeat( 2000 ),
						cache_control: { type: 'ephemeral' },
					},
				],
				model: 'claude-sonnet-4-6',
				max_tokens: 4096,
				stream: true,
				surface: 'generator',
			} ),
		],
		...Object.entries( IMAGE_MESSAGES ).map(
			( [ shape, message ] ): [ string, ProxyRequest ] => [
				`seo with a featured image (${ shape })`,
				request( { feature: 'seo', messages: [ message ], max_tokens: 100 } ),
			]
		),
		[
			'a background run',
			request( { run_id: 'run-1', system: 'Site voice.' } ),
		],
	];

	it.each( cases )( '%s', ( _name, body ) => {
		expect( limitFlatRequest( body ) ).toStrictEqual( body );
	} );

	it( 'returns a chat request as the same object', () => {
		const body = request( {
			feature: 'chat',
			messages: [
				{ role: 'user', content: 'x'.repeat( 100_000 ) },
				{ role: 'assistant', content: 'y' },
			],
			tools: [ { name: 't', description: 'd', parameters: {} } ],
		} );
		expect( limitFlatRequest( body ) ).toBe( body );
	} );
} );

describe( 'limitFlatRequest: anything else is left out', () => {
	it( 'keeps only the last user message and drops tools', () => {
		const out = limitFlatRequest(
			request( {
				messages: [
					{ role: 'system', content: 'sys' },
					{ role: 'user', content: 'first' },
					{ role: 'assistant', content: 'earlier' },
					{ role: 'user', content: 'last' },
					{ role: 'assistant', content: 'prefill' },
				],
				tools: [ { name: 't', description: 'd', parameters: {} } ],
			} )
		);
		expect( out.messages ).toEqual( [ { role: 'user', content: 'last' } ] );
		expect( out ).not.toHaveProperty( 'tools' );
	} );

	it( 'drops documents, tool results, remote and non-image data', () => {
		const out = limitFlatRequest(
			request( {
				feature: 'seo',
				messages: [
					{
						role: 'user',
						content: [
							{ type: 'document', source: { type: 'base64', data: 'x' } },
							{ type: 'tool_result', content: 'x' },
							{ type: 'image', source: { type: 'url', url: 'https://x' } },
							{
								type: 'image',
								source: {
									type: 'base64',
									media_type: 'application/pdf',
									data: 'x',
								},
							},
							{ type: 'image_url', image_url: { url: 'https://x/a.png' } },
							{ type: 'text', text: 'hi', cache_control: { type: 'ephemeral' } },
						],
					},
				],
			} )
		);
		expect( out.messages ).toEqual( [
			{ role: 'user', content: [ { type: 'text', text: 'hi' } ] },
		] );
	} );

	it( 'keeps one image for seo and none for images or generator', () => {
		const image = IMAGE_MESSAGES.claude.content[ 0 ];
		const messages = [
			{ role: 'user', content: [ image, image, { type: 'text', text: 'a' } ] },
		];
		const content = ( feature: string ) =>
			limitFlatRequest( request( { feature, messages } ) ).messages[ 0 ]
				.content as unknown[];
		expect( content( 'seo' ) ).toHaveLength( 2 );
		expect( content( 'images' ) ).toEqual( [ { type: 'text', text: 'a' } ] );
		expect( content( 'generator' ) ).toEqual( [ { type: 'text', text: 'a' } ] );
	} );

	it.each( [ undefined, null, 'text', [], [ null, 5 ] ] )(
		'sends no message when there is none to send (%j)',
		( messages ) => {
			expect( limitFlatRequest( request( { messages } ) ).messages ).toEqual( [] );
		}
	);
} );

describe( 'limitFlatRequest: long text is shortened', () => {
	vi.spyOn( console, 'log' ).mockImplementation( () => {} );

	it.each( [
		[ 'ASCII', 'a' ],
		[ 'Greek', 'α' ],
		[ 'Japanese', '日' ],
		[ 'emoji', '😀' ],
	] )( '%s is cut on a whole character', ( _name, char ) => {
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const limit = FLAT_LIMITS.seo.userBytes;
		const out = limitFlatRequest(
			request( {
				feature: 'seo',
				messages: [ { role: 'user', content: char.repeat( limit ) } ],
			} )
		);
		const text = out.messages[ 0 ].content as string;
		expect( bytes( text ) ).toBeLessThanOrEqual( limit );
		expect( bytes( text ) ).toBeGreaterThan( limit - 4 );
		expect( char.repeat( limit ).startsWith( text ) ).toBe( true );
		// No half of a surrogate pair, which would encode as the replacement.
		expect( new TextDecoder().decode( new TextEncoder().encode( text ) ) ).toBe(
			text
		);
	} );

	it( 'shares one allowance between all text blocks', () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const block = { type: 'text', text: 'b'.repeat( 20_000 ) };
		const out = limitFlatRequest(
			request( {
				messages: [ { role: 'user', content: [ block, block, block ] } ],
			} )
		);
		const total = ( out.messages[ 0 ].content as Array< { text: string } > ).reduce(
			( sum, b ) => sum + b.text.length,
			0
		);
		expect( total ).toBe( FLAT_LIMITS.generator.userBytes );
	} );

	it( 'shortens the system prompt, as a string or as blocks, and logs no content', () => {
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const long = 'SECRET'.repeat( 10_000 );
		const asString = limitFlatRequest(
			request( { feature: 'seo', system: long } )
		);
		expect( asString.system ).toHaveLength( FLAT_LIMITS.seo.systemBytes );

		const asBlocks = limitFlatRequest(
			request( {
				system: [
					{ type: 'text', text: long },
					{ type: 'text', text: long, cache_control: { type: 'ephemeral' } },
				],
			} )
		);
		expect( asBlocks.system ).toEqual( [
			{
				type: 'text',
				text: long.repeat( 2 ).slice( 0, FLAT_LIMITS.generator.systemBytes ),
				cache_control: { type: 'ephemeral' },
			},
		] );
		expect( log ).toHaveBeenCalledWith( 'flat_request_clipped', {
			feature: 'seo',
			part: 'system',
		} );
		expect( JSON.stringify( log.mock.calls ) ).not.toContain( 'SECRET' );
	} );

	it( 'drops a system prompt of any other type', () => {
		expect( limitFlatRequest( request( { system: { a: 1 } } ) ) ).not.toHaveProperty(
			'system'
		);
	} );
} );

// ── Through the Worker ──────────────────────────────────────────────────────

async function makeSite(
	tier: SiteRecord[ 'tier' ] = 'free',
	points: AnalyticsEngineDataPoint[] = []
): Promise< Env > {
	const env = makeEnv( {
		PLUME_METRICS: {
			writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
				points.push( dp );
			},
		} as AnalyticsEngineDataset,
	} );
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier,
		created_at: Date.now(),
		tier_sync_secret: 'a'.repeat( 64 ),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	return env;
}

function post( body: Record< string, unknown >, path = '/v1/chat' ): Request {
	return new Request( `https://worker.example.com${ path }`, {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( {
			messages: [ { role: 'user', content: 'Write it.' } ],
			provider: 'claude',
			feature: 'generator',
			...body,
		} ),
	} );
}

/** Upstream that answers with `text`. */
function stubClaude( text = 'Done.' ) {
	const mock = vi.fn().mockImplementation(
		async () =>
			new Response(
				JSON.stringify( {
					content: [ { type: 'text', text } ],
					stop_reason: 'end_turn',
					usage: { input_tokens: 100, output_tokens: 50 },
				} ),
				{ status: 200 }
			)
	);
	vi.stubGlobal( 'fetch', mock );
	return mock;
}

function sent( mock: ReturnType< typeof stubClaude >, call = 0 ) {
	return JSON.parse(
		( mock.mock.calls[ call ][ 1 ] as { body: string } ).body
	) as Record< string, unknown >;
}

async function send( env: Env, req: Request ) {
	const { ctx, flushWaitUntil } = makeCtx();
	const response = await worker.fetch( req, env, ctx );
	const json = ( await response.json() ) as Record< string, unknown >;
	await flushWaitUntil();
	return { status: response.status, json };
}

/** Make the counter's methods that `fails` picks throw. */
function breakCounter( env: Env, fails: ( method: string ) => boolean ) {
	const namespace = env.USAGE_COUNTER!;
	env.USAGE_COUNTER = {
		...namespace,
		idFromName: ( name: string ) => namespace.idFromName( name ),
		get: ( id: DurableObjectId ) =>
			new Proxy( namespace.get( id ), {
				get( target, method: string ) {
					if ( fails( method ) ) {
						return async () => {
							throw new Error( 'unavailable' );
						};
					}
					return ( target as unknown as Record< string, unknown > )[ method ];
				},
			} ),
	} as unknown as typeof namespace;
}

const uncharged = ( env: Env, month = MONTH ) =>
	counterFor( env, TOKEN ).unchargedRead( month );

const OVERSIZED = {
	messages: [
		{ role: 'user', content: 'earlier' },
		{ role: 'assistant', content: 'earlier' },
		{ role: 'user', content: 'z'.repeat( 200_000 ) },
	],
	system: 's'.repeat( 100_000 ),
	tools: [ { name: 't', description: 'd', parameters: { type: 'object' } } ],
	model: 'claude-opus-4-6',
	max_tokens: 999_999,
};

describe( 'limits through the Worker', () => {
	const rules = [
		[ 'seo', HAIKU_5_5, SEO_CREDITS ],
		[ 'images', SONNET_5_5, IMAGE_CREDITS ],
		[ 'generator', SONNET_5_5, GENERATOR_CREDITS ],
	] as const;
	const cases = ( [ 'free', 'pro_managed' ] as const ).flatMap( ( tier ) =>
		rules.map( ( rule ) => [ tier, ...rule ] as const )
	);

	it.each( cases )(
		'%s %s: one short message on %s, with the flat fee of %i',
		async ( tier, feature, model, fee ) => {
			vi.spyOn( console, 'log' ).mockImplementation( () => {} );
			const env = await makeSite( tier );
			const mock = stubClaude();
			const { status, json } = await send(
				env,
				post( { ...OVERSIZED, feature } )
			);

			expect( status ).toBe( 200 );
			expect( json.credits_charged ).toBe( fee );
			const body = sent( mock );
			expect( body.model ).toBe( model );
			expect( body.max_tokens ).toBe( FLAT_LIMITS[ feature ].maxTokens );
			expect( body ).not.toHaveProperty( 'tools' );
			expect( body.messages ).toEqual( [
				{
					role: 'user',
					content: 'z'.repeat( FLAT_LIMITS[ feature ].userBytes ),
				},
			] );
			expect( body.system ).toBe(
				's'.repeat( FLAT_LIMITS[ feature ].systemBytes )
			);
		}
	);

	it.each( [ 100, 400, 2000 ] )(
		'leaves a smaller max_tokens of %i alone',
		async ( maxTokens ) => {
			const env = await makeSite();
			const mock = stubClaude();
			await send( env, post( { max_tokens: maxTokens } ) );
			expect( sent( mock ).max_tokens ).toBe( maxTokens );
		}
	);

	it( 'applies the same limits to a streamed generator call', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const env = await makeSite();
		const mock = vi
			.fn()
			.mockImplementation( async () =>
				sseResponse( sseText( claudeSseMessages( FIXTURES.plain ) ) )
			);
		vi.stubGlobal( 'fetch', mock );
		const { ctx, flushWaitUntil } = makeCtx();
		const response = await worker.fetch(
			post( { ...OVERSIZED, stream: true } ),
			env,
			ctx
		);
		await readSse( response );
		await flushWaitUntil();

		const body = sent( mock );
		expect( body.max_tokens ).toBe( FLAT_LIMITS.generator.maxTokens );
		expect( body ).not.toHaveProperty( 'tools' );
		expect( body.messages ).toHaveLength( 1 );
	} );

	it( 'applies the same limits on the background lane', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const env = await makeSite( 'pro_managed' );
		const mock = stubClaude();
		const { status } = await send(
			env,
			post(
				{
					run_id: 'run-1',
					system: 's'.repeat( 1000 ),
					tools: OVERSIZED.tools,
					max_tokens: 999_999,
				},
				'/v1/chat/background'
			)
		);
		expect( status ).toBe( 200 );
		expect( sent( mock ) ).not.toHaveProperty( 'tools' );
		expect( sent( mock ).max_tokens ).toBeLessThanOrEqual(
			FLAT_LIMITS.generator.maxTokens
		);
	} );
} );

describe( 'replies with no text', () => {
	const quiet = () => {
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
	};

	it( 'counts the fee that was not charged', async () => {
		quiet();
		const env = await makeSite();
		stubClaude( '' );
		await send( env, post( { feature: 'seo' } ) );
		expect( await uncharged( env ) ).toBe( SEO_CREDITS );
		await send( env, post( {} ) );
		expect( await uncharged( env ) ).toBe( SEO_CREDITS + GENERATOR_CREDITS );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
	} );

	it( 'does not count chat, images or a reply with text', async () => {
		const env = await makeSite();
		stubClaude( '' );
		await send( env, post( { feature: 'chat' } ) );
		await send( env, post( { feature: 'images' } ) );
		stubClaude( 'Text.' );
		await send( env, post( {} ) );
		expect( await uncharged( env ) ).toBe( 0 );
	} );

	it( 'pauses seo and generator at the limit, with nothing sent or charged', async () => {
		quiet();
		const env = await makeSite();
		const mock = stubClaude( '' );
		// The call that reaches the limit is let through, so the count is rounded up.
		const drafts = Math.ceil( UNCHARGED_LIMIT / GENERATOR_CREDITS );
		for ( let i = 0; i < drafts; i++ ) {
			expect( ( await send( env, post( {} ) ) ).status ).toBe( 502 );
		}

		for ( const feature of [ 'generator', 'seo' ] ) {
			const { status, json } = await send( env, post( { feature } ) );
			expect( status ).toBe( 403 );
			expect( json.code ).toBe( 'empty_answer_limit' );
			expect( json.error ).toContain( 'Nothing was charged' );
		}
		expect( mock ).toHaveBeenCalledTimes( drafts );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );

		stubClaude( 'Text.' );
		expect( ( await send( env, post( { feature: 'chat' } ) ) ).status ).toBe( 200 );
		expect( ( await send( env, post( { feature: 'images' } ) ) ).status ).toBe( 200 );
	} );

	it( 'lets no more calls run at once than the limit has room for', async () => {
		quiet();
		const env = await makeSite();
		const mock = stubClaude( '' );
		// Room for half as many calls as a site may have running.
		const room = MAX_CALLS_AT_ONCE / 2;
		await counterFor( env, TOKEN ).unchargedSettle(
			'',
			MONTH,
			UNCHARGED_LIMIT - room * GENERATOR_CREDITS
		);

		const replies = await Promise.all(
			Array.from( { length: room * 2 }, () => send( env, post( {} ) ) )
		);

		expect( mock ).toHaveBeenCalledTimes( room );
		const refused = replies.filter( ( reply ) => reply.status === 403 );
		expect( refused ).toHaveLength( room );
		for ( const { json } of refused ) {
			expect( json.code ).toBe( 'requests_busy' );
			expect( json.error ).toContain( 'Nothing was charged' );
		}
		expect( await uncharged( env ) ).toBe( UNCHARGED_LIMIT );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
	} );

	/** A site with room under the limit for exactly one more generator call. */
	async function nearlyPaused( tier: SiteRecord[ 'tier' ] = 'free' ) {
		const env = await makeSite( tier );
		await counterFor( env, TOKEN ).unchargedSettle(
			'',
			MONTH,
			UNCHARGED_LIMIT - GENERATOR_CREDITS
		);
		return env;
	}

	it( 'gives the room back after a reply with text', async () => {
		const env = await nearlyPaused();
		stubClaude( 'Text.' );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 200 );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 200 );
	} );

	it( 'gives the room back after a failed call, streamed or not', async () => {
		quiet();
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const env = await nearlyPaused();
		const mock = vi
			.fn()
			.mockImplementation( async () => new Response( '{}', { status: 500 } ) );
		vi.stubGlobal( 'fetch', mock );

		for ( const stream of [ false, true, false ] ) {
			const { ctx, flushWaitUntil } = makeCtx();
			const response = await worker.fetch( post( { stream } ), env, ctx );
			expect( response.status ).not.toBe( 403 );
			await response.text();
			await flushWaitUntil();
		}
		stubClaude( 'Text.' );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 200 );
	} );

	it( 'gives the room back when a stream fails after it has started', async () => {
		quiet();
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const env = await nearlyPaused();
		const [ start ] = claudeSseMessages( FIXTURES.plain );
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () =>
				sseResponse(
					sseText( [
						start,
						{
							event: 'error',
							data: { type: 'error', error: { type: 'overloaded_error' } },
						},
					] )
				)
			)
		);
		const { ctx, flushWaitUntil } = makeCtx();
		const response = await worker.fetch( post( { stream: true } ), env, ctx );
		expect( response.status ).toBe( 200 );
		await readSse( response );
		await flushWaitUntil();

		stubClaude( 'Text.' );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 200 );
	} );

	it( 'gives the room back when the background gate fails', async () => {
		quiet();
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const env = await nearlyPaused( 'pro_managed' );
		const mock = stubClaude( 'Text.' );
		const counters = env.USAGE_COUNTER!;
		breakCounter( env, ( method ) => method === 'backgroundOpen' );
		const { status } = await send(
			env,
			post( { run_id: 'run-1' }, '/v1/chat/background' )
		);
		expect( status ).toBe( 500 );
		expect( mock ).not.toHaveBeenCalled();

		env.USAGE_COUNTER = counters;
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 200 );
	} );

	it( 'asks a background run to retry while running calls fill the room', async () => {
		const env = await nearlyPaused( 'pro_managed' );
		await counterFor( env, TOKEN ).unchargedHold(
			MONTH,
			GENERATOR_CREDITS,
			UNCHARGED_LIMIT
		);
		const mock = stubClaude();
		const { status, json } = await send(
			env,
			post( { run_id: 'run-1' }, '/v1/chat/background' )
		);
		expect( status ).toBe( 429 );
		expect( json.code ).toBe( 'background_busy' );
		expect( mock ).not.toHaveBeenCalled();
	} );

	it( 'gives the room back when the background gate refuses', async () => {
		const env = await nearlyPaused( 'pro_managed' );
		await counterFor( env, TOKEN ).backgroundCharge(
			MONTH,
			'run-0',
			'none',
			1_000_000_000
		);
		stubClaude( 'Text.' );
		const { status } = await send(
			env,
			post( { run_id: 'run-1' }, '/v1/chat/background' )
		);
		expect( status ).toBe( 429 );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 200 );
	} );

	it( 'starts again in a new month', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( new Date( '2026-12-31T12:00:00Z' ) );
		const env = await makeSite();
		await counterFor( env, TOKEN ).unchargedSettle( '', '2026-12', UNCHARGED_LIMIT );
		stubClaude( 'Text.' );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 403 );

		vi.setSystemTime( new Date( '2027-01-01T00:00:01Z' ) );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 200 );
	} );

	it( 'counts an empty streamed draft', async () => {
		quiet();
		const env = await makeSite();
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () =>
				sseResponse(
					sseText( claudeSseMessages( { ...FIXTURES.plain, texts: [] } ) )
				)
			)
		);
		const { ctx, flushWaitUntil } = makeCtx();
		const response = await worker.fetch( post( { stream: true } ), env, ctx );
		await readSse( response );
		await flushWaitUntil();
		expect( await uncharged( env ) ).toBe( GENERATOR_CREDITS );
	} );

	it( 'refuses the background lane with its own code and leaves nothing in flight', async () => {
		const env = await makeSite( 'pro_managed' );
		await counterFor( env, TOKEN ).unchargedSettle( '', MONTH, UNCHARGED_LIMIT );
		const mock = stubClaude();
		const lane = () =>
			send( env, post( { run_id: 'run-1' }, '/v1/chat/background' ) );

		for ( let i = 0; i < 2; i++ ) {
			const { status, json } = await lane();
			expect( status ).toBe( 429 );
			expect( json.code ).toBe( 'background_unbilled_limit' );
		}
		expect( mock ).not.toHaveBeenCalled();
	} );

	it( 'serves the request when the count cannot be read or written', async () => {
		quiet();
		const error = vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const env = await makeSite();
		breakCounter( env, ( method ) => method.startsWith( 'uncharged' ) );

		stubClaude( 'Text.' );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 200 );
		stubClaude( '' );
		expect( ( await send( env, post( {} ) ) ).status ).toBe( 502 );
		expect( error ).toHaveBeenCalledWith( 'uncharged: hold failed', {
			name: 'Error',
		} );
		expect( error ).toHaveBeenCalledWith( 'uncharged: write failed', {
			name: 'Error',
		} );
	} );
} );

describe( 'where the fee hold sits among the checks', () => {
	it( 'records the model and the allowance when the fee limit refuses', async () => {
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( 'free', points );
		stubClaude();
		await counterFor( env, TOKEN ).unchargedSettle( '', MONTH, UNCHARGED_LIMIT );

		const { status } = await send( env, post( {} ) );

		expect( status ).toBe( 403 );
		const point = points.at( -1 )!;
		expect( point.blobs?.[ BLOB.ERROR_CODE ] ).toBe( 'empty_answer_limit' );
		expect( point.blobs?.[ BLOB.MODEL ] ).toBe( SONNET_5_5 );
		expect( point.doubles?.[ DOUBLE.CREDIT_LIMIT ] ).toBe( 100 );
	} );

	it( 'sets no fee aside for a request no model can serve', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const env = await makeSite();
		await env.USAGE_KV.put(
			'config:models',
			JSON.stringify( { tier_models: { claude: { free: [] } } } )
		);
		await counterFor( env, TOKEN ).unchargedSettle( '', MONTH, UNCHARGED_LIMIT - GENERATOR_CREDITS );

		const { status, json } = await send( env, post( {} ) );

		expect( status ).toBe( 400 );
		expect( json.code ).toBe( 'model_unavailable' );
		const room = await counterFor( env, TOKEN ).unchargedHold( MONTH, GENERATOR_CREDITS, UNCHARGED_LIMIT );
		expect( room?.ok ).toBe( true );
	} );
} );
