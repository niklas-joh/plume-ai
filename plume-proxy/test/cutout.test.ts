/// <reference types="@cloudflare/workers-types" />

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import worker from '../src/index';
import { BLOCKLIST_KEY } from '../src/blocklist';
import { CUTOUT_MAX_BYTES } from '../src/cutout';
import { CUTOUT_LIMITS } from '../src/registrationQuota';
import type { Env, SiteTier } from '../src/types';
import { makeEnv } from './helpers/kv-mock';
import { makeCtx } from './helpers/stream';
import { readUsage } from './helpers/usage';

const TOKEN = 'cafe'.padEnd( 64, '0' );
const JPEG = new Uint8Array( [ 0xff, 0xd8, 0xff, 0xe0, 1, 2, 3 ] );
const PNG = new Uint8Array( [ 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 1 ] );
const WEBP = new TextEncoder().encode( 'RIFF\u0004\u0000\u0000\u0000WEBPVP8 ' );

interface Site {
	env: Env;
	/** Stand-in for the transformation: what `output()` answers. */
	output: ReturnType< typeof vi.fn >;
	transform: ReturnType< typeof vi.fn >;
	writeDataPoint: ReturnType< typeof vi.fn >;
}

const cut = async () => ( {
	response: () =>
		new Response( 'cut out', { headers: { 'Content-Type': 'text/html' } } ),
} );

const failing = ( code: number ) => async () => {
	throw Object.assign( new Error( 'no' ), { name: 'ImagesError', code } );
};

async function addSite(
	env: Env,
	token: string,
	tier: SiteTier = 'free',
	url = 'https://shop.example.com'
): Promise< void > {
	await env.USAGE_KV.put(
		`site:${ token }`,
		JSON.stringify( { site_url: url, tier, created_at: Date.now() } )
	);
}

/** A signed-in site on a service that removes backgrounds. */
async function site( {
	tier = 'free' as SiteTier,
	answer = cut as () => unknown,
	overrides = {} as Partial< Env >,
} = {} ): Promise< Site > {
	const output = vi.fn( answer );
	const transform = vi.fn( () => ( { output } ) );
	const writeDataPoint = vi.fn();
	const env = makeEnv( {
		IMAGES: { input: () => ( { transform } ) } as unknown as ImagesBinding,
		CUTOUTS_ENABLED: '1',
		PLUME_METRICS: { writeDataPoint } as unknown as AnalyticsEngineDataset,
		...overrides,
	} );
	await addSite( env, TOKEN, tier );
	return { env, output, transform, writeDataPoint };
}

async function send(
	env: Env,
	body: BodyInit = JPEG,
	{ token = TOKEN, headers = {} as Record< string, string > } = {}
): Promise< Response > {
	const { ctx, flushWaitUntil } = makeCtx();
	const response = await worker.fetch(
		new Request( 'https://proxy.example/v1/images/background', {
			method: 'POST',
			headers: { Authorization: `Bearer ${ token }`, ...headers },
			body,
			duplex: 'half',
		} as RequestInit ),
		env,
		ctx
	);
	await flushWaitUntil();
	return response;
}

const codeOf = async ( response: Response ) =>
	( ( await response.json() ) as { code: string } ).code;

describe( 'POST /v1/images/background', () => {
	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( new Date( '2027-03-10T12:00:00Z' ) );
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
	} );

	it.each( [
		[ 'a JPEG', JPEG ],
		[ 'a PNG', PNG ],
		[ 'a WebP', WEBP ],
	] )( 'answers %s with a WebP whose background is taken away', async ( _name, photo ) => {
		const { env, transform, output } = await site();

		const response = await send( env, photo );

		expect( response.status ).toBe( 200 );
		expect( response.headers.get( 'Content-Type' ) ).toBe( 'image/webp' );
		expect( await response.text() ).toBe( 'cut out' );
		expect( transform ).toHaveBeenCalledWith( { segment: 'foreground' } );
		expect( output ).toHaveBeenCalledWith( { format: 'image/webp', quality: 90 } );
	} );

	it.each( [ 'free', 'pro_managed', 'pro_byok' ] as SiteTier[] )(
		'serves a %s site and charges it no credits',
		async ( tier ) => {
			const { env } = await site( { tier } );

			expect( ( await send( env ) ).status ).toBe( 200 );
			expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
		}
	);

	it( 'refuses a caller that is not signed in', async () => {
		const { env, output } = await site();

		expect( ( await send( env, JPEG, { token: 'f'.repeat( 64 ) } ) ).status ).toBe( 401 );
		expect( output ).not.toHaveBeenCalled();
	} );

	it( 'refuses a blocked site', async () => {
		const { env, output } = await site();
		await env.USAGE_KV.put(
			BLOCKLIST_KEY,
			JSON.stringify( { domains: [ 'shop.example.com' ] } )
		);

		expect( ( await send( env ) ).status ).toBe( 401 );
		expect( output ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'the service setting is off', { overrides: { CUTOUTS_ENABLED: undefined } }, undefined ],
		[ 'the kill switch is off', {}, '{"cutouts":false}' ],
		[ 'the model config cannot be read', {}, '{"cutouts":' ],
	] )( 'refuses while %s', async ( _name, options, config ) => {
		const { env, output } = await site( options );
		if ( config ) {
			await env.USAGE_KV.put( 'config:models', config );
		}

		const response = await send( env );

		expect( response.status ).toBe( 403 );
		expect( await codeOf( response ) ).toBe( 'cutouts_off' );
		expect( output ).not.toHaveBeenCalled();
	} );

	it( 'on the test service, serves only the sites listed for it', async () => {
		const { env, output } = await site( {
			overrides: {
				DEV_ENDPOINTS_ENABLED: '1',
				DEV_ENDPOINTS_SITES: 'ours.example',
			},
		} );

		expect( ( await send( env ) ).status ).toBe( 403 );
		expect( output ).not.toHaveBeenCalled();
	} );

	it( 'refuses a file that is not a photo', async () => {
		const { env, output } = await site();

		const response = await send( env, '<svg xmlns="http://www.w3.org/2000/svg"/>' );

		expect( response.status ).toBe( 400 );
		expect( await codeOf( response ) ).toBe( 'invalid_cutout_request' );
		expect( output ).not.toHaveBeenCalled();
	} );

	it( 'refuses a photo over the limit, sent without its length too', async () => {
		const { env, output } = await site();
		const big = new Uint8Array( CUTOUT_MAX_BYTES + 1 );
		big.set( JPEG );
		const chunked = new ReadableStream( {
			start( controller ) {
				controller.enqueue( big.slice( 0, 100 ) );
				controller.enqueue( big.slice( 100 ) );
				controller.close();
			},
		} );

		expect( ( await send( env, big ) ).status ).toBe( 413 );
		expect( ( await send( env, chunked ) ).status ).toBe( 413 );
		expect( output ).not.toHaveBeenCalled();
	} );

	it( 'stops a site at its limit for the month, and starts again in the next', async () => {
		const { env, output } = await site();
		for ( let n = 0; n < CUTOUT_LIMITS.siteMonth; n++ ) {
			expect( ( await send( env ) ).status ).toBe( 200 );
		}

		const refused = await send( env );

		expect( refused.status ).toBe( 403 );
		expect( await codeOf( refused ) ).toBe( 'cutout_limit_site' );
		expect( output ).toHaveBeenCalledTimes( CUTOUT_LIMITS.siteMonth );
		vi.setSystemTime( new Date( '2027-04-01T00:00:00Z' ) );
		expect( ( await send( env ) ).status ).toBe( 200 );
	} );

	it( 'stops all sites at the daily and then the monthly limit', async () => {
		const { env } = await site();
		let sites = 0;
		const another = async () => {
			const token = `${ ++sites }`.padStart( 64, 'a' );
			await addSite( env, token );
			return send( env, JPEG, { token } );
		};
		for ( let n = 0; n < CUTOUT_LIMITS.allDay; n++ ) {
			expect( ( await another() ).status ).toBe( 200 );
		}
		expect( await codeOf( await another() ) ).toBe( 'cutout_limit_day' );

		// Fill the month, a day at a time.
		const days = CUTOUT_LIMITS.allMonth / CUTOUT_LIMITS.allDay;
		for ( let day = 1; day < days; day++ ) {
			vi.setSystemTime( new Date( Date.UTC( 2027, 2, 1 + ( ( day + 9 ) % 31 ), 12 ) ) );
			const quota = env.REGISTRATION_QUOTA!;
			const counter = quota.get( quota.idFromName( 'cutouts' ) );
			const left = Math.min( CUTOUT_LIMITS.allDay, CUTOUT_LIMITS.allMonth - day * CUTOUT_LIMITS.allDay );
			for ( let n = 0; n < left; n++ ) {
				await counter.takeCutout( `filler-${ day }-${ n }`, Math.floor( Date.now() / 1000 ) );
			}
		}
		vi.setSystemTime( new Date( '2027-03-31T12:00:00Z' ) );
		expect( await codeOf( await another() ) ).toBe( 'cutout_limit_month' );
	} );

	it( 'lets only a few failing requests sent side by side reach the AI', async () => {
		const { env, output } = await site( { answer: failing( 9500 ) } );

		const responses = await Promise.all(
			Array.from( { length: CUTOUT_LIMITS.unfinishedPerSite + 4 }, () => send( env ) )
		);

		expect( output ).toHaveBeenCalledTimes( CUTOUT_LIMITS.unfinishedPerSite );
		expect( responses.filter( ( r ) => r.status === 502 ) ).toHaveLength(
			CUTOUT_LIMITS.unfinishedPerSite
		);
		expect( await codeOf( await send( env ) ) ).toBe( 'cutout_paused' );
		vi.setSystemTime( new Date( '2027-03-11T00:00:00Z' ) );
		expect( ( await send( env ) ).status ).toBe( 502 );
	} );

	it( 'counts failed attempts in the limits for all sites', async () => {
		const { env } = await site( { answer: failing( 9500 ) } );
		const quota = env.REGISTRATION_QUOTA!;
		const counter = quota.get( quota.idFromName( 'cutouts' ) );
		for ( let n = 1; n < CUTOUT_LIMITS.allDay; n++ ) {
			await counter.takeCutout( `filler-${ n }`, Math.floor( Date.now() / 1000 ) );
		}

		expect( ( await send( env ) ).status ).toBe( 502 );
		expect( await codeOf( await send( env ) ) ).toBe( 'cutout_limit_day' );
	} );

	it( 'gives a failed attempt its place in the month back', async () => {
		const { env, output } = await site();
		output.mockImplementationOnce( failing( 9500 ) );

		const failed = await send( env );

		expect( await codeOf( failed ) ).toBe( 'cutout_failed' );
		for ( let n = 0; n < CUTOUT_LIMITS.siteMonth; n++ ) {
			expect( ( await send( env ) ).status ).toBe( 200 );
		}
	} );

	it( "says none are left this month when Cloudflare's allowance is used", async () => {
		const { env } = await site( { answer: failing( 9422 ) } );

		const response = await send( env );

		expect( response.status ).toBe( 403 );
		expect( await codeOf( response ) ).toBe( 'cutout_limit_month' );
	} );

	it.each( [
		[ 'there is nowhere to count', { REGISTRATION_QUOTA: undefined } ],
		[ 'the Images binding is missing', { IMAGES: undefined } ],
	] )( 'makes no call when %s', async ( _name, overrides ) => {
		const { env, output } = await site( { overrides } );

		expect( ( await send( env ) ).status ).toBe( 503 );
		expect( output ).not.toHaveBeenCalled();
	} );

	it( 'records one row, and none for a site that opted out', async () => {
		const { env, writeDataPoint } = await site();

		await send( env );
		await send( env, JPEG, { headers: { 'X-Plume-No-Stats': '1' } } );

		expect( writeDataPoint ).toHaveBeenCalledTimes( 1 );
		expect( writeDataPoint.mock.calls[ 0 ][ 0 ].blobs ).toContain( 'cutout' );
	} );
} );
