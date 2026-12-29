/// <reference types="@cloudflare/workers-types" />

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import worker from '../src/index';
import { BLOCKLIST_KEY } from '../src/blocklist';
import { PICTURE_LIMITS } from '../src/registrationQuota';
import type { Env, SiteTier } from '../src/types';
import { counterFor } from '../src/usageStore';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { makeCtx } from './helpers/stream';
import {
	failCounterCharge,
	readUsage,
	seedUsage,
	spyCounterCharge,
} from './helpers/usage';

const TOKEN = 'c0de'.padEnd( 64, '0' );
const PROMPT = 'A lighthouse at dusk, watercolour';
const PICTURE = 'aGVsbG8+/w==';
const SAFETY = '@cf/meta/llama-guard-3-8b';
const DRAWING = '@cf/black-forest-labs/flux-2-klein-4b';

type Answer = unknown | ( () => unknown );

interface Site {
	env: Env;
	/** Stand-in for Cloudflare's AI. */
	run: ReturnType< typeof vi.fn >;
	writeDataPoint: ReturnType< typeof vi.fn >;
}

/** A signed-in site on a service that draws pictures. */
async function site( {
	tier = 'free' as SiteTier,
	verdict = { response: '\n\nsafe' } as Answer,
	drawing = { image: PICTURE } as Answer,
	overrides = {} as Partial< Env >,
} = {} ): Promise< Site > {
	const give = async ( answer: Answer ) =>
		typeof answer === 'function' ? answer() : answer;
	const run = vi.fn( ( model: string ) =>
		give( model === SAFETY ? verdict : drawing )
	);
	const writeDataPoint = vi.fn();
	const env = makeEnv( {
		AI: { run } as unknown as Ai,
		PICTURES_ENABLED: '1',
		PLUME_METRICS: { writeDataPoint } as unknown as AnalyticsEngineDataset,
		...overrides,
	} );
	await addSite( env, TOKEN, tier );
	return { env, run, writeDataPoint };
}

function addSite( env: Env, token: string, tier: SiteTier ): Promise< void > {
	return env.USAGE_KV.put(
		`site:${ token }`,
		JSON.stringify( {
			site_url: 'https://shop.example.com',
			tier,
			created_at: Date.now(),
		} )
	);
}

function send(
	env: Env,
	path: string,
	body?: string,
	{ token = TOKEN, headers = {} as Record< string, string > } = {}
) {
	const { ctx, promises, flushWaitUntil } = makeCtx();
	const response = worker.fetch(
		new Request( `https://proxy.example${ path }`, {
			method: body === undefined ? 'GET' : 'POST',
			headers: { Authorization: `Bearer ${ token }`, ...headers },
			body,
		} ),
		env,
		ctx
	);
	return { response, promises, flushWaitUntil };
}

const ask = (
	env: Env,
	fields: Record< string, unknown > = {},
	options: Parameters< typeof send >[ 3 ] = {}
) =>
	send(
		env,
		'/v1/images',
		JSON.stringify( { prompt: PROMPT, aspect_ratio: '16:9', ...fields } ),
		options
	).response;

/** Status and code of a reply. */
async function outcome( reply: Response | Promise< Response > ) {
	const response = await reply;
	const { code } = ( await response.json() ) as { code?: string };
	return [ response.status, code ];
}

const drawings = ( run: Site[ 'run' ] ) =>
	run.mock.calls.filter( ( [ model ] ) => model === DRAWING );

const quota = ( env: Env ) =>
	env.REGISTRATION_QUOTA.get( env.REGISTRATION_QUOTA.idFromName( 'pictures' ) );

/** Credits that can still be set aside, which shows a hold that was left behind. */
async function creditsFree( env: Env, limit: number ): Promise< boolean > {
	const answer = await counterFor( env, TOKEN ).reserve(
		TOKEN,
		currentMonthKey(),
		limit,
		limit
	);
	return answer.ok;
}

/** What was sent to be drawn. */
async function drawn( run: Site[ 'run' ], call = 0 ) {
	const { body, contentType } = drawings( run )[ call ][ 1 ].multipart;
	const form = await new Response( body, {
		headers: { 'content-type': contentType },
	} ).formData();
	return Object.fromEntries( form.entries() );
}

let logged: string[];

beforeEach( () => {
	logged = [];
	for ( const method of [ 'error', 'warn', 'log', 'info', 'debug' ] as const ) {
		vi.spyOn( console, method ).mockImplementation( ( ...args ) => {
			logged.push( JSON.stringify( args ) + args.map( String ).join() );
		} );
	}
} );

afterEach( () => {
	// Whatever a test did, the description stays out of the logs.
	expect( logged.join() ).not.toContain( 'lighthouse' );
	vi.useRealTimers();
	vi.restoreAllMocks();
} );

describe( 'POST /v1/images', () => {
	it( 'draws the picture and charges 2 credits under its own name', async () => {
		const { env, run, writeDataPoint } = await site();
		const res = await ask( env, { surface: 'admin_images' } );

		expect( res.status ).toBe( 200 );
		expect( res.headers.get( 'content-type' ) ).toContain( 'application/json' );
		expect( await res.json() ).toEqual( {
			image: PICTURE,
			model: DRAWING,
			credits_charged: 2,
			credits_used: 2,
			credits_month: currentMonthKey(),
		} );
		expect( run.mock.calls[ 0 ][ 1 ] ).toEqual( {
			messages: [ { role: 'user', content: PROMPT } ],
		} );
		const { total, breakdown } = await readUsage( env, TOKEN );
		expect( total ).toBe( 2 );
		expect( breakdown?.features.picture ).toMatchObject( { credits: 2, actions: 1 } );

		expect( writeDataPoint ).toHaveBeenCalledTimes( 1 );
		const { blobs } = writeDataPoint.mock.calls[ 0 ][ 0 ];
		expect( blobs ).toEqual(
			expect.arrayContaining( [ 'picture', 'cloudflare', DRAWING, 'ok', 'admin_images' ] )
		);
		expect( blobs.join() ).not.toContain( 'lighthouse' );
	} );

	it.each( [
		[ '16:9', '1280', '720' ],
		[ '9:16', '720', '1280' ],
		[ '4:3', '1152', '864' ],
		[ '1:1', '1024', '1024' ],
	] )( 'draws %s at %s by %s', async ( shape, width, height ) => {
		const { env, run } = await site();
		const fields = { aspect_ratio: shape, prompt: ` ${ PROMPT }\n`, model: 'x', width: 9999 };
		expect( ( await ask( env, fields ) ).status ).toBe( 200 );
		expect( await drawn( run ) ).toEqual( { prompt: PROMPT, width, height } );
	} );

	it( 'needs a known site on a plan with credits', async () => {
		const { env, run } = await site( { tier: 'pro_byok' } );
		expect( await outcome( ask( env ) ) ).toEqual( [ 403, 'direct_key_only' ] );
		expect( await outcome( ask( env, {}, { token: 'nobody' } ) ) ).toEqual( [
			401,
			'unauthorised',
		] );
		expect( run ).not.toHaveBeenCalled();
	} );

	it( 'does nothing for a blocked site', async () => {
		const { env, run } = await site();
		await env.USAGE_KV.put( BLOCKLIST_KEY, JSON.stringify( { domains: [ 'example.com' ] } ) );
		expect( await outcome( ask( env ) ) ).toEqual( [ 401, 'unauthorised' ] );
		expect( run ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'no description', JSON.stringify( { prompt: ' ', aspect_ratio: '1:1' } ) ],
		[
			'a description over 4,000 characters',
			JSON.stringify( { prompt: 'a'.repeat( 4001 ), aspect_ratio: '1:1' } ),
		],
		[
			'a description that is no text',
			JSON.stringify( { prompt: [ PROMPT ], aspect_ratio: '1:1' } ),
		],
		[ 'an unknown shape', JSON.stringify( { prompt: PROMPT, aspect_ratio: '3:2' } ) ],
		[
			'a shape named after an object method',
			JSON.stringify( { prompt: PROMPT, aspect_ratio: 'constructor' } ),
		],
		[ 'broken JSON', `{"prompt":"${ PROMPT }` ],
		[ 'null', 'null' ],
	] )( 'refuses %s before anything is spent', async ( _name, body ) => {
		const { env, run } = await site();
		expect( await outcome( send( env, '/v1/images', body ).response ) ).toEqual( [
			400,
			'invalid_picture_request',
		] );
		expect( run ).not.toHaveBeenCalled();
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
	} );

	it( 'takes 4,000 letters as WordPress escapes them, and refuses a body over 32 KB', async () => {
		const { env } = await site();
		const escaped = `{"aspect_ratio":"1:1","prompt":"${ '\\u4e2d'.repeat( 4000 ) }"}`;
		expect( ( await send( env, '/v1/images', escaped ).response ).status ).toBe( 200 );
		expect(
			await outcome( ask( env, { extra: 'x'.repeat( 32_768 ) } ) )
		).toEqual( [ 413, 'request_too_large' ] );
	} );

	it( 'draws nothing the safety check refuses', async () => {
		const { env, run, writeDataPoint } = await site( {
			verdict: { response: '\n\nunsafe\nS12' },
		} );
		expect( await outcome( ask( env ) ) ).toEqual( [ 422, 'picture_refused' ] );
		expect( drawings( run ) ).toHaveLength( 0 );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
		expect( await creditsFree( env, 100 ) ).toBe( true );
		expect( writeDataPoint.mock.calls[ 0 ][ 0 ].blobs ).toContain( 'content_refused' );
	} );

	it( 'stops a site for the day after 5 refused descriptions', async () => {
		const { env, run } = await site( { verdict: { response: 'unsafe\nS1' } } );
		for ( let i = 0; i < 5; i++ ) {
			expect( await outcome( ask( env ) ) ).toEqual( [ 422, 'picture_refused' ] );
		}
		expect( await outcome( ask( env ) ) ).toEqual( [ 403, 'picture_daily_limit' ] );
		expect( run ).toHaveBeenCalledTimes( 5 );
	} );

	it.each< [ string, Answer ] >( [
		[ 'more than one word', { response: 'safe, I think' } ],
		[ 'an object', { response: { safe: true } } ],
		[ 'nothing', {} ],
		[
			'an error that repeats the description',
			() => {
				throw new Error( `3030: ${ PROMPT }` );
			},
		],
	] )(
		'treats a safety check that answers with %s as failed, not as a refusal',
		async ( _name, verdict ) => {
			const { env, run } = await site( { verdict } );
			for ( let i = 0; i <= PICTURE_LIMITS.refusalsPerSite; i++ ) {
				expect( await outcome( ask( env ) ) ).toEqual( [
					503,
					'provider_unavailable',
				] );
			}
			expect( drawings( run ) ).toHaveLength( 0 );
			expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
		}
	);

	it.each< [ string, Answer ] >( [
		[ 'answers without a picture', {} ],
		[
			'fails',
			() => {
				throw new Error( `3040: ${ PROMPT }` );
			},
		],
	] )( 'charges nothing when the drawing %s', async ( _name, drawing ) => {
		const { env } = await site( { drawing } );
		expect( await outcome( ask( env ) ) ).toEqual( [ 503, 'provider_unavailable' ] );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
		expect( await creditsFree( env, 100 ) ).toBe( true );
	} );

	it.each( [
		[ 'check', { verdict: () => new Promise( () => {} ) }, 0 ],
		[ 'drawing', { drawing: () => new Promise( () => {} ) }, 1 ],
	] )(
		'gives up on a slow %s after 20 seconds and charges nothing',
		async ( _name, slow, drawingsStarted ) => {
			const { env, run } = await site( slow );
			vi.useFakeTimers( { toFake: [ 'setTimeout', 'clearTimeout' ] } );
			let settled = false;
			const reply = ask( env ).finally( () => {
				settled = true;
			} );
			await vi.waitFor( () =>
				expect( run ).toHaveBeenCalledTimes( drawingsStarted + 1 )
			);
			await vi.advanceTimersByTimeAsync( 19_000 );
			expect( settled ).toBe( false );
			await vi.advanceTimersByTimeAsync( 1_100 );
			expect( await outcome( reply ) ).toEqual( [ 503, 'provider_unavailable' ] );
			expect( run.mock.lastCall?.[ 2 ].signal.aborted ).toBe( true );
			vi.useRealTimers();
			expect( await creditsFree( env, 100 ) ).toBe( true );
		}
	);

	it( 'does not draw when the check answers after time is up', async () => {
		let answer: ( verdict: unknown ) => void = () => {};
		const { env, run } = await site( {
			verdict: () => new Promise( ( resolve ) => ( answer = resolve ) ),
		} );
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'clearTimeout' ] } );
		const reply = ask( env );
		await vi.waitFor( () => expect( run ).toHaveBeenCalled() );
		await vi.advanceTimersByTimeAsync( 20_100 );
		await reply;
		answer( { response: 'safe' } );
		await vi.advanceTimersByTimeAsync( 10 );
		expect( drawings( run ) ).toHaveLength( 0 );
	} );

	it( 'charges once when the caller has hung up', async () => {
		const { env } = await site();
		const charge = spyCounterCharge( env );
		const { promises, flushWaitUntil } = send(
			env,
			'/v1/images',
			JSON.stringify( { prompt: PROMPT, aspect_ratio: '1:1' } )
		);
		// Handed over before any of the work, so nothing depends on the caller.
		expect( promises ).toHaveLength( 1 );
		await flushWaitUntil();
		expect( charge ).toHaveBeenCalledTimes( 1 );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 2 );
	} );

	it( 'delivers the picture when only the charge fails', async () => {
		const { env, writeDataPoint } = await site();
		const charge = failCounterCharge( env );
		const res = await ask( env );
		expect( res.status ).toBe( 200 );
		expect( await res.json() ).toEqual( {
			image: PICTURE,
			model: DRAWING,
			credits_charged: 2,
		} );
		expect( charge ).toHaveBeenCalledTimes( 1 );
		expect( writeDataPoint.mock.calls[ 0 ][ 0 ].blobs ).toContain(
			'usage_write_failed'
		);
	} );

	it( 'refuses a site whose credits are used up, without using a place', async () => {
		const { env, run } = await site();
		await seedUsage( env, TOKEN, 100 );
		for ( let i = 0; i < 12; i++ ) {
			expect( await outcome( ask( env ) ) ).toEqual( [ 429, 'rate_limit_exceeded' ] );
		}
		expect( run ).not.toHaveBeenCalled();
		await seedUsage( env, TOKEN, 0 );
		expect( ( await ask( env ) ).status ).toBe( 200 );
	} );

	it( 'stops a Free site after 10 pictures a day, also when asked all at once', async () => {
		const { env, run } = await site();
		const statuses = await Promise.all(
			Array.from( { length: 20 }, async () => ( await ask( env ) ).status )
		);
		expect( statuses.filter( ( status ) => status === 200 ) ).toHaveLength( 10 );
		expect( await outcome( ask( env ) ) ).toEqual( [ 403, 'picture_daily_limit' ] );
		expect( drawings( run ) ).toHaveLength( 10 );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 20 );
		expect( await creditsFree( env, 80 ) ).toBe( true );
	} );

	it( 'draws nothing when the daily limits cannot be read', async () => {
		const { env, run } = await site( {
			overrides: {
				REGISTRATION_QUOTA: {
					idFromName: () => ( {} ),
					get: () => ( {
						takePicture: async () => {
							throw new Error( 'store down' );
						},
					} ),
				} as unknown as Env[ 'REGISTRATION_QUOTA' ],
			},
		} );
		expect( await outcome( ask( env ) ) ).toEqual( [ 503, 'provider_unavailable' ] );
		expect( run ).not.toHaveBeenCalled();
		expect( await creditsFree( env, 100 ) ).toBe( true );
	} );

	it( 'answers 500 and logs no detail when something unforeseen breaks', async () => {
		const { env } = await site( {
			overrides: {
				USAGE_COUNTER: {
					idFromName: () => {
						throw new Error( PROMPT );
					},
				} as unknown as Env[ 'USAGE_COUNTER' ],
			},
		} );
		expect( await outcome( ask( env ) ) ).toEqual( [ 500, 'internal_error' ] );
	} );

	it( 'writes no statistics for a site that opted out', async () => {
		const { env, writeDataPoint } = await site();
		const headers = { 'X-Plume-No-Stats': '1' };
		expect( ( await ask( env, {}, { headers } ) ).status ).toBe( 200 );
		expect( writeDataPoint ).not.toHaveBeenCalled();
	} );
} );

describe( 'whether pictures are on', () => {
	const DEV = { DEV_ENDPOINTS_ENABLED: 'true', DEV_ENDPOINTS_SITES: 'example.com' };

	it.each< [ string, Partial< Env >, unknown, boolean ] >( [
		[ 'on where the service draws them', {}, undefined, true ],
		[ 'off without PICTURES_ENABLED', { PICTURES_ENABLED: undefined }, undefined, false ],
		[ 'off by the switch', {}, { pictures: false }, false ],
		[ 'off by a mistyped switch', {}, { pictures: 'yes' }, false ],
		[ 'on for a listed site of the test service', DEV, undefined, true ],
		[
			'off for any other site there',
			{ ...DEV, DEV_ENDPOINTS_SITES: 'example.org' },
			undefined,
			false,
		],
	] )( 'is %s, in the config and at the route', async ( _name, overrides, models, on ) => {
		const { env, run } = await site( { overrides } );
		if ( models ) {
			await env.USAGE_KV.put( 'config:models', JSON.stringify( models ) );
		}
		const config = await send( env, '/v1/config' ).response;
		expect( await config.json() ).toMatchObject( {
			pictures: on,
			prices: { picture: 2 },
		} );
		expect( await outcome( ask( env ) ) ).toEqual(
			on ? [ 200, undefined ] : [ 403, 'pictures_off' ]
		);
		expect( run ).toHaveBeenCalledTimes( on ? 2 : 0 );
	} );

	it( 'says nothing about pictures to a plan without credits', async () => {
		const { env } = await site( { tier: 'pro_byok' } );
		const config = await send( env, '/v1/config' ).response;
		expect( await config.json() ).toMatchObject( { pictures: null } );
	} );
} );

describe( 'the picture feature', () => {
	it.each( [ '/v1/chat', '/v1/chat/background' ] )(
		'is not one %s accepts, which would sell Claude at the price of a picture',
		async ( path ) => {
			const { env } = await site( { tier: 'pro_managed' } );
			const body = JSON.stringify( {
				feature: 'picture',
				messages: [ { role: 'user', content: 'Hello' } ],
			} );
			expect( await outcome( send( env, path, body ).response ) ).toEqual( [
				400,
				'invalid_feature',
			] );
		}
	);

	it( 'keeps its own line in the usage breakdown', async () => {
		const { env } = await site();
		await ask( env );
		await counterFor( env, TOKEN ).charge( TOKEN, currentMonthKey(), 3, {
			feature: 'chat',
			isAction: true,
		} );
		const res = await send( env, '/v1/usage-breakdown' ).response;
		const { months } = ( await res.json() ) as {
			months: { features: Record< string, unknown > }[];
		};
		expect( months[ 0 ].features ).toMatchObject( {
			picture: { credits: 2 },
			chat: { credits: 3 },
		} );
	} );
} );

describe( 'the daily limits', () => {
	const DAY = Date.UTC( 2027, 0, 5, 12 ) / 1000;

	async function counts() {
		const { env } = await site();
		const store = quota( env );
		return {
			take: async ( who: string, pro = false, at = DAY ) => {
				const place = await store.takePicture( who, pro, at );
				return place.ok || place.reason;
			},
			refuse: async ( who: string, pro = false ) => {
				const place = await store.takePicture( who, pro, DAY );
				if ( place.ok ) {
					await store.pictureRefused( who, pro, place.day );
				}
				return place.ok || place.reason;
			},
		};
	}

	/** Take `total` places, spread over sites that stay under their own limit. */
	async function fill(
		take: ( who: string, pro: boolean ) => Promise< unknown >,
		total: number,
		pro: boolean
	) {
		for ( let i = 0; i < total; i++ ) {
			expect( await take( `${ pro ? 'pro' : 'free' }-${ i % 10 }`, pro ) ).toBe( true );
		}
	}

	it( 'gives a Pro site 30 pictures', async () => {
		const { take } = await counts();
		for ( let i = 0; i < 30; i++ ) {
			expect( await take( 'a', true ) ).toBe( true );
		}
		expect( await take( 'a', true ) ).toBe( 'picture_limit_site' );
		expect( await take( 'b', true ) ).toBe( true );
	} );

	it( 'keeps the last 20 of the 60 for Pro, and starts again the next day', async () => {
		const { take } = await counts();
		await fill( take, 40, false );
		expect( await take( 'another' ) ).toBe( 'picture_limit_all' );
		await fill( take, 20, true );
		expect( await take( 'another', true ) ).toBe( 'picture_limit_all' );
		expect( await take( 'another', false, DAY + 86_400 ) ).toBe( true );
	} );

	it( 'leaves Free its 40 when Pro has used 20', async () => {
		const { take } = await counts();
		await fill( take, 20, true );
		await fill( take, 40, false );
	} );

	it( 'gives a refused place back to the others, for the first 8 refusals of a day', async () => {
		const { take, refuse } = await counts();
		for ( let i = 0; i < 9; i++ ) {
			expect( await refuse( `refused-${ i }` ) ).toBe( true );
		}
		// Eight of the nine came back.
		await fill( take, 39, false );
		expect( await take( 'another' ) ).toBe( 'picture_limit_all' );
	} );

	it( 'stops a site after 5 refused descriptions, and no other site', async () => {
		const { take, refuse } = await counts();
		for ( let i = 0; i < 5; i++ ) {
			expect( await refuse( 'a', true ) ).toBe( true );
		}
		expect( await take( 'a', true ) ).toBe( 'picture_limit_site' );
		expect( await take( 'b', true ) ).toBe( true );
	} );
} );
