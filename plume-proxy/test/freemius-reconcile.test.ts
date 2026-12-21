/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { handleFreemiusWebhook } from '../src/freemius/webhook';
import { MAX_INSTALLS_PER_EVENT } from '../src/freemius/link';
import { makeEnv } from './helpers/kv-mock';
import { makeReconcileQueueMock } from './helpers/reconcile-queue-mock';
import { signBody } from './helpers/sign';
import type { Env, SiteRecord } from '../src/types';

const PRODUCT_ID = '47394';
const SECRET = 'sk_test_freemius_secret';
const API_TOKEN = 'fs-api-token-test';
const NOW = Date.parse( '2026-12-07T12:00:00Z' );
const SITE_URL = 'https://jane-private-site.example.net';
const TOKEN_A = 'a'.repeat( 64 );
const TOKEN_B = 'b'.repeat( 64 );

type Json = Record< string, unknown >;

/** What Freemius currently says, by id. A number is an HTTP status to answer with instead. */
interface FreemiusState {
	installs: Record< string, Json | number >;
	licences: Record< string, Json | number >;
}

function install( id: string, over: Json = {} ): Json {
	return { id, plugin_id: PRODUCT_ID, url: SITE_URL, license_id: '888', is_active: true, is_uninstalled: false, ...over };
}

function licence( id: string, over: Json = {} ): Json {
	return { id, plugin_id: PRODUCT_ID, plan_id: '83414', is_cancelled: false, environment: 0, expiration: '2027-06-01 00:00:00', ...over };
}

function workerEnv( over: Partial< Env > = {} ): Env {
	return makeEnv( {
		FREEMIUS_PRODUCT_ID: PRODUCT_ID,
		FREEMIUS_SECRET_KEY: SECRET,
		FREEMIUS_API_TOKEN: API_TOKEN,
		FREEMIUS_LINK_ENABLED: '1',
		FREEMIUS_MODE: 'link',
		...over,
	} );
}

/** Answers Freemius reads from `state`, accepts tier pushes to sites, and records every call. */
function stubNetwork( state: FreemiusState ): { urls: () => string[]; fetchMock: ReturnType< typeof vi.fn > } {
	const fetchMock = vi.fn().mockImplementation( async ( url: string ) => {
		const text = String( url );
		if ( text.includes( '/wp-json/plume/v1/tier-update' ) ) {
			return new Response( '{}', { status: 200 } );
		}
		const match = /\/(installs|licenses)\/(\d+)/.exec( text );
		if ( ! match ) {
			return new Response( '{}', { status: 404 } );
		}
		const spec = ( match[ 1 ] === 'installs' ? state.installs : state.licences )[ match[ 2 ] ];
		if ( spec === undefined ) {
			return new Response( '{}', { status: 404 } );
		}
		return typeof spec === 'number' ? new Response( '{}', { status: spec } ) : new Response( JSON.stringify( spec ), { status: 200 } );
	} );
	vi.stubGlobal( 'fetch', fetchMock );
	return { fetchMock, urls: () => fetchMock.mock.calls.map( ( c ) => String( c[ 0 ] ) ) };
}

async function seedSite( env: Env, token: string, extra: Partial< SiteRecord > = {} ): Promise< void > {
	const record: SiteRecord = { site_url: SITE_URL, tier: 'free', created_at: 1, tier_sync_secret: 's'.repeat( 32 ), ...extra };
	await env.USAGE_KV.put( `site:${ token }`, JSON.stringify( record ) );
}

async function readSite( env: Env, token: string ): Promise< SiteRecord > {
	return ( await env.USAGE_KV.get( `site:${ token }`, 'json' ) ) as SiteRecord;
}

/** A site links an install through the real route, so the claim and licence index are the real ones. */
async function linkSite( env: Env, token: string, installId: string ): Promise< Response > {
	return worker.fetch(
		new Request( 'https://worker.example.com/v1/licence/link', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${ token }` },
			body: JSON.stringify( { install_id: installId } ),
		} ),
		env,
		{ waitUntil: vi.fn() } as unknown as ExecutionContext
	);
}

function event( type: string, over: Json = {} ): Json {
	return {
		id: '9876543',
		type,
		plugin_id: Number( PRODUCT_ID ),
		install_id: '777',
		data: { license_id: '888' },
		objects: { license: { id: '888', environment: 0 } },
		...over,
	};
}

/** Send a signed event, and let the tier pushes it queued finish. */
async function send( env: Env, body: Json ): Promise< { status: number; json: Json; pushes: number } > {
	const text = JSON.stringify( body );
	const waits: Array< Promise< unknown > > = [];
	const res = await handleFreemiusWebhook(
		new Request( 'https://worker.example.com/webhooks/freemius', {
			method: 'POST',
			headers: { 'X-Signature': signBody( text, SECRET ) },
			body: text,
		} ),
		env,
		{ waitUntil: ( p: Promise< unknown > ) => waits.push( p ) } as unknown as ExecutionContext
	);
	await Promise.all( waits );
	return { status: res.status, json: ( await res.json() ) as Json, pushes: waits.length };
}

afterEach( () => {
	vi.useRealTimers();
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

/** One free site with a valid licence, linked through the route and raised to pro_managed. */
async function linkedSite( state: FreemiusState, token = TOKEN_A, installId = '777', over: Partial< Env > = {} ): Promise< Env > {
	vi.useFakeTimers( { now: NOW, toFake: [ 'Date' ] } );
	const env = workerEnv( over );
	state.installs[ installId ] = install( installId );
	state.licences[ '888' ] = licence( '888' );
	await seedSite( env, token );
	stubNetwork( state );
	const res = await linkSite( env, token, installId );
	expect( ( await res.json() ) as Json ).toEqual( { linked: true, tier: 'pro_managed' } );
	return env;
}

describe( 'licence index', () => {
	it( 'is written when a site claims an install, and not again by the daily check', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		expect( await env.USAGE_KV.get( 'freemius:license:888', 'json' ) ).toEqual( [ '777' ] );

		const put = vi.spyOn( env.USAGE_KV, 'put' );
		vi.setSystemTime( NOW + 61_000 );
		await linkSite( env, TOKEN_A, '777' );
		expect( put ).not.toHaveBeenCalled();
	} );

	it( 'lists every install of a licence', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.installs[ '778' ] = install( '778', { url: 'https://second.example.org' } );
		await seedSite( env, TOKEN_B, { site_url: 'https://second.example.org' } );
		await linkSite( env, TOKEN_B, '778' );
		expect( await env.USAGE_KV.get( 'freemius:license:888', 'json' ) ).toEqual( [ '777', '778' ] );
	} );
} );

describe( 'webhook in link mode: lowering', () => {
	it( 'lowers a raised site when its licence has expired, and tells the site', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.licences[ '888' ] = licence( '888', { expiration: '2026-12-01 00:00:00' } );

		const { status, json, pushes } = await send( env, event( 'license.expired' ) );

		expect( status ).toBe( 200 );
		expect( json ).toMatchObject( { ok: true, mode: 'link', lowered: 1, raised: 0 } );
		expect( pushes ).toBe( 1 );
		const site = await readSite( env, TOKEN_A );
		expect( site.tier ).toBe( 'free' );
		expect( site.freemius ).toMatchObject( { install_id: '777', linked: false, raised: false } );
		const push = ( vi.mocked( fetch ).mock.calls as unknown[][] ).find( ( c ) => String( c[ 0 ] ).includes( 'tier-update' ) );
		expect( String( push?.[ 0 ] ) ).toBe( `${ SITE_URL }/wp-json/plume/v1/tier-update` );
		expect( JSON.parse( String( ( push?.[ 1 ] as RequestInit ).body ) ) ).toEqual( { tier: 'free' } );
	} );

	describe( 'a secret held under its own key', () => {
		/** A linked site whose record has no secret, with its licence then expired. */
		async function expiredSite( storedSecret: string | null ): Promise< Env > {
			const state: FreemiusState = { installs: {}, licences: {} };
			const env = await linkedSite( state );
			const { tier_sync_secret: _dropped, ...record } = await readSite( env, TOKEN_A );
			await env.USAGE_KV.put( `site:${ TOKEN_A }`, JSON.stringify( record ) );
			if ( storedSecret !== null ) {
				await env.USAGE_KV.put( `tier_secret:${ TOKEN_A }`, storedSecret );
			}
			state.licences[ '888' ] = licence( '888', { expiration: '2026-12-01 00:00:00' } );
			return env;
		}

		it( 'tells the site', async () => {
			const env = await expiredSite( 'k'.repeat( 32 ) );
			const { pushes } = await send( env, event( 'license.expired' ) );
			expect( pushes ).toBe( 1 );
			expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
		} );

		it( 'does not read the secret when the tier is unchanged', async () => {
			const env = await expiredSite( 'k'.repeat( 32 ) );
			await send( env, event( 'license.expired' ) );
			const get = vi.spyOn( env.USAGE_KV, 'get' );
			const { pushes } = await send( env, event( 'license.expired' ) );
			expect( pushes ).toBe( 0 );
			expect( get.mock.calls.map( ( c ) => String( c[ 0 ] ) ) ).not.toContain( `tier_secret:${ TOKEN_A }` );
		} );

		it( 'lowers the site without a push when there is no secret', async () => {
			const env = await expiredSite( null );
			const { json, pushes } = await send( env, event( 'license.expired' ) );
			expect( json ).toMatchObject( { lowered: 1 } );
			expect( pushes ).toBe( 0 );
		} );

		it( 'leaves the record unwritten when the secret cannot be read, so a retry finishes', async () => {
			const env = await expiredSite( 'k'.repeat( 32 ) );
			const kv = env.USAGE_KV;
			const realGet = kv.get.bind( kv ) as ( ...args: unknown[] ) => Promise< unknown >;
			const get = vi.spyOn( kv, 'get' ).mockImplementation( ( async ( key: string, ...rest: unknown[] ) => {
				if ( key === `tier_secret:${ TOKEN_A }` ) {
					throw new Error( 'KV unavailable' );
				}
				return realGet( key, ...rest );
			} ) as never );
			vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
			vi.spyOn( console, 'error' ).mockImplementation( () => undefined );

			const first = await send( env, event( 'license.expired' ) );
			expect( first.status ).toBe( 502 );
			expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'pro_managed' );

			get.mockRestore();
			const retry = await send( env, event( 'license.expired' ) );
			expect( retry.pushes ).toBe( 1 );
			expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
		} );
	} );

	it.each( [
		[ 'cancelled', { is_cancelled: true } ],
		[ 'moved to another product', { plugin_id: '1' } ],
	] )( 'lowers a site whose licence is %s', async ( _name, over ) => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.licences[ '888' ] = licence( '888', over );
		await send( env, event( 'license.cancelled' ) );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
	} );

	it( 'lowers a site on an install event that names no licence', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.installs[ '777' ] = install( '777', { is_uninstalled: true } );
		const body = event( 'install.uninstalled', { data: undefined, objects: { install: { id: '777' } } } );

		const { json } = await send( env, body );

		expect( json ).toMatchObject( { lowered: 1 } );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
	} );

	it( 'lowers a site whose install Freemius no longer has', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		delete state.installs[ '777' ];
		await send( env, event( 'install.uninstalled' ) );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
	} );

	it( 'lowers a site whose install now points at another address', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.installs[ '777' ] = install( '777', { url: 'https://someone-else.example.org' } );
		await send( env, event( 'install.url.updated' ) );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
	} );

	it( 'finds every install of a licence from a licence event, and reads the licence once', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.installs[ '778' ] = install( '778', { url: 'https://second.example.org' } );
		await seedSite( env, TOKEN_B, { site_url: 'https://second.example.org' } );
		await linkSite( env, TOKEN_B, '778' );
		state.licences[ '888' ] = licence( '888', { is_cancelled: true } );
		const net = stubNetwork( state );

		const body = event( 'license.cancelled', { install_id: undefined, objects: { license: { id: '888' } } } );
		const { json, pushes } = await send( env, body );

		expect( json ).toMatchObject( { lowered: 2 } );
		expect( pushes ).toBe( 2 );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
		expect( ( await readSite( env, TOKEN_B ) ).tier ).toBe( 'free' );
		expect( net.urls().filter( ( u ) => u.includes( '/licenses/888' ) ) ).toHaveLength( 1 );
	} );
} );

describe( 'webhook in link mode: raising', () => {
	it( 'raises a lapsed site again when the licence is renewed', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.licences[ '888' ] = licence( '888', { expiration: '2026-12-01 00:00:00' } );
		await send( env, event( 'license.expired' ) );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );

		state.licences[ '888' ] = licence( '888', { expiration: '2027-12-01 00:00:00' } );
		const { json, pushes } = await send( env, event( 'license.extended' ) );

		expect( json ).toMatchObject( { raised: 1 } );
		expect( pushes ).toBe( 1 );
		const site = await readSite( env, TOKEN_A );
		expect( site.tier ).toBe( 'pro_managed' );
		expect( site.freemius ).toMatchObject( { linked: true, raised: true } );
	} );

	it( 'never gives the allowance to a site that has not linked through the route', async () => {
		const state: FreemiusState = { installs: { '779': install( '779' ) }, licences: { '888': licence( '888' ) } };
		const env = workerEnv();
		await seedSite( env, TOKEN_B );
		stubNetwork( state );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const { json } = await send( env, event( 'license.created', { install_id: '779' } ) );

		expect( json ).toMatchObject( { no_site: 1, raised: 0 } );
		expect( put ).not.toHaveBeenCalled();
		expect( ( await readSite( env, TOKEN_B ) ).tier ).toBe( 'free' );
	} );

	it( 'does not raise a site that holds a stale claim for another install', async () => {
		const state: FreemiusState = { installs: { '779': install( '779' ) }, licences: { '888': licence( '888' ) } };
		const env = workerEnv();
		await seedSite( env, TOKEN_B, { freemius: { install_id: '700', license_id: '888', linked: false, raised: false, checked_at: 1 } } );
		await env.USAGE_KV.put( 'freemius:install:779', TOKEN_B );
		stubNetwork( state );

		const { json } = await send( env, event( 'license.created', { install_id: '779' } ) );

		expect( json ).toMatchObject( { no_site: 1 } );
		expect( ( await readSite( env, TOKEN_B ) ).tier ).toBe( 'free' );
	} );
} );

describe( 'webhook in link mode: what it leaves alone', () => {
	it.each( [
		[ 'a bring-your-own-key plan', { tier: 'pro_byok' as const } ],
	] )( 'never lowers a site with %s', async ( _name, extra ) => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		const site = await readSite( env, TOKEN_A );
		// `raised` stays true: only the tier must stop the lowering.
		await env.USAGE_KV.put( `site:${ TOKEN_A }`, JSON.stringify( { ...site, ...extra } ) );
		state.licences[ '888' ] = licence( '888', { is_cancelled: true } );

		const { json, pushes } = await send( env, event( 'license.cancelled' ) );

		expect( json ).toMatchObject( { lowered: 0 } );
		expect( pushes ).toBe( 0 );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( ( extra as Partial< SiteRecord > ).tier ?? 'pro_managed' );
	} );

	it( 'writes nothing and pushes nothing when the answer has not changed', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const { json, pushes } = await send( env, event( 'payment.created' ) );

		expect( json ).toMatchObject( { unchanged: 1, raised: 0, lowered: 0 } );
		expect( pushes ).toBe( 0 );
		expect( put ).not.toHaveBeenCalled();
	} );

	it( 'does nothing without the link switch, and says so', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
		state.licences[ '888' ] = licence( '888', { is_cancelled: true } );
		const off = workerEnv( { FREEMIUS_LINK_ENABLED: undefined } );
		off.USAGE_KV = env.USAGE_KV;
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const { json } = await send( off, event( 'license.cancelled' ) );

		expect( json ).toEqual( { ok: true, mode: 'link' } );
		expect( put ).not.toHaveBeenCalled();
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'pro_managed' );
		expect( JSON.stringify( warn.mock.calls ) ).toContain( 'link_not_enabled' );
	} );

	it( 'still ignores sandbox events on a Worker that does not accept them', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		const body = event( 'license.cancelled', { objects: { license: { id: '888', environment: 1 } } } );

		const { json } = await send( env, body );

		expect( json ).toEqual( { ok: true, ignored: 'sandbox' } );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'pro_managed' );
	} );
} );

describe( 'webhook in link mode: failures', () => {
	it.each( [ 500, 429 ] )( 'answers 502 so Freemius retries, and lowers nobody, when Freemius answers %i', async ( status ) => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.licences[ '888' ] = status;
		stubNetwork( state );

		const { status: code, json } = await send( env, event( 'license.cancelled' ) );

		expect( code ).toBe( 502 );
		expect( json ).toEqual( { error: 'freemius_unavailable' } );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'pro_managed' );
	} );

	it( 'does not lower a site when the licence expiry cannot be read, and does not ask for a retry', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.licences[ '888' ] = licence( '888', { expiration: 'next Tuesday' } );

		const { status, json } = await send( env, event( 'license.updated' ) );

		// 200, not 502: a retry would fail the same way and only hammer Freemius.
		expect( status ).toBe( 200 );
		expect( json ).toMatchObject( { unreadable: 1, lowered: 0 } );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'pro_managed' );
	} );

	it( 'checks the other installs before it answers 502 for one that failed', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.installs[ '778' ] = install( '778', { url: 'https://second.example.org' } );
		await seedSite( env, TOKEN_B, { site_url: 'https://second.example.org' } );
		await linkSite( env, TOKEN_B, '778' );
		state.installs[ '777' ] = 503;
		state.licences[ '888' ] = licence( '888', { is_cancelled: true } );
		stubNetwork( state );

		const body = event( 'license.cancelled', { install_id: undefined, objects: { license: { id: '888' } } } );
		const { status } = await send( env, body );

		expect( status ).toBe( 502 );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'pro_managed' );
		expect( ( await readSite( env, TOKEN_B ) ).tier ).toBe( 'free' );
	} );

	it( 'keeps a lifetime licence on Pro, but lowers it when it is cancelled or refunded', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.licences[ '888' ] = licence( '888', { expiration: null } );
		await send( env, event( 'license.updated' ) );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'pro_managed' );

		state.licences[ '888' ] = licence( '888', { expiration: null, is_cancelled: true } );
		await send( env, event( 'payment.refund' ) );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
	} );

	it( 'carries on with the other installs when storage fails for one, and asks for a retry', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.installs[ '778' ] = install( '778', { url: 'https://second.example.org' } );
		await seedSite( env, TOKEN_B, { site_url: 'https://second.example.org' } );
		await linkSite( env, TOKEN_B, '778' );
		state.licences[ '888' ] = licence( '888', { is_cancelled: true } );
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		const realPut = env.USAGE_KV.put.bind( env.USAGE_KV );
		vi.spyOn( env.USAGE_KV, 'put' ).mockImplementation( async ( key, value, options ) => {
			if ( key === `site:${ TOKEN_B }` ) {
				throw new Error( 'KV put() limit exceeded for the day' );
			}
			return realPut( key, value, options );
		} );

		const body = event( 'license.cancelled', { install_id: undefined, objects: { license: { id: '888' } } } );
		const { status } = await send( env, body );

		expect( status ).toBe( 502 );
		expect( ( await readSite( env, TOKEN_A ) ).tier ).toBe( 'free' );
		expect( ( await readSite( env, TOKEN_B ) ).tier ).toBe( 'pro_managed' );
	} );

	it( 'checks the newest installs first when a licence has more than the cap', async () => {
		const state: FreemiusState = { installs: {}, licences: { '888': licence( '888' ) } };
		const env = workerEnv();
		const ids = Array.from( { length: MAX_INSTALLS_PER_EVENT + 3 }, ( _v, i ) => String( 900 + i ) );
		await env.USAGE_KV.put( 'freemius:license:888', JSON.stringify( ids ) );
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		stubNetwork( state );

		const body = event( 'license.updated', { install_id: undefined, objects: { license: { id: '888' } } } );
		await send( env, body );

		const asked = get.mock.calls.map( ( c ) => String( c[ 0 ] ) ).filter( ( k ) => k.startsWith( 'freemius:install:' ) );
		expect( asked[ 0 ] ).toBe( `freemius:install:${ ids[ ids.length - 1 ] }` );
		expect( asked ).not.toContain( 'freemius:install:900' );
	} );

	it( 'skips a site record it cannot parse, answers 200 and logs the error name only', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		await env.USAGE_KV.put( `site:${ TOKEN_A }`, '{not json' );
		state.licences[ '888' ] = licence( '888', { is_cancelled: true } );
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );

		const { status, json } = await send( env, event( 'license.cancelled' ) );

		// 200, not 502: a retry would fail the same way for as long as the record stays bad.
		expect( status ).toBe( 200 );
		expect( json ).toMatchObject( { no_site: 1, failed: 0 } );
		expect( JSON.stringify( warn.mock.calls ) ).toContain( 'site_record_unreadable' );
		expect( JSON.stringify( warn.mock.calls ) ).not.toContain( 'not json' );
	} );

	it( 'answers 502 so Freemius retries when storage fails reading a site record', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.licences[ '888' ] = licence( '888', { is_cancelled: true } );
		const realGet = env.USAGE_KV.get.bind( env.USAGE_KV ) as ( ...a: unknown[] ) => Promise< unknown >;
		vi.spyOn( env.USAGE_KV, 'get' ).mockImplementation( ( async ( ...args: unknown[] ) => {
			if ( String( args[ 0 ] ) === `site:${ TOKEN_A }` ) {
				throw new Error( 'KV GET failed: 429' );
			}
			return realGet( ...args );
		} ) as never );
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );

		const { status, json } = await send( env, event( 'license.cancelled' ) );

		expect( status ).toBe( 502 );
		expect( json ).toEqual( { error: 'freemius_unavailable' } );
	} );

	it( 'does not raise a site again when its install moved to another registration during the check', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		const site = await readSite( env, TOKEN_A );
		const lowered = { ...site, tier: 'free' as const, freemius: { ...site.freemius!, linked: false, raised: false } };
		await env.USAGE_KV.put( `site:${ TOKEN_A }`, JSON.stringify( lowered ) );
		const inner = fetch;
		// The claim moves while the Worker is still reading from Freemius.
		vi.stubGlobal( 'fetch', async ( ...args: Parameters< typeof fetch > ) => {
			await env.USAGE_KV.put( 'freemius:install:777', TOKEN_B );
			return inner( ...args );
		} );

		const { json, pushes } = await send( env, event( 'license.updated' ) );

		expect( json ).toMatchObject( { raised: 0, no_site: 1 } );
		expect( pushes ).toBe( 0 );
		expect( await readSite( env, TOKEN_A ) ).toEqual( lowered );
	} );

	it( 'rechecks at most a fixed number of installs per event', async () => {
		const state: FreemiusState = { installs: {}, licences: { '888': licence( '888' ) } };
		const env = workerEnv();
		const ids = Array.from( { length: MAX_INSTALLS_PER_EVENT + 3 }, ( _v, i ) => String( 900 + i ) );
		await env.USAGE_KV.put( 'freemius:license:888', JSON.stringify( ids ) );
		const net = stubNetwork( state );
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );

		const body = event( 'license.updated', { install_id: undefined, objects: { license: { id: '888' } } } );
		await send( env, body );

		// No install here has a holder, so nothing is read from Freemius, but the cap still applies.
		// The test env has no LICENCE_RECONCILE binding, so the rest are cut and warned about.
		expect( net.fetchMock ).not.toHaveBeenCalled();
		expect( JSON.stringify( log.mock.calls ) ).toContain( `"installs":${ MAX_INSTALLS_PER_EVENT }` );
		expect( JSON.stringify( log.mock.calls ) ).toContain( '"truncated":true' );
		expect( JSON.stringify( warn.mock.calls ) ).toContain( 'installs_truncated' );
	} );

	it( 'hands the installs past the inline batch to the licence queue, newest first', async () => {
		const state: FreemiusState = { installs: {}, licences: { '888': licence( '888' ) } };
		const queue = makeReconcileQueueMock();
		const env = workerEnv( { LICENCE_RECONCILE: queue.namespace } );
		queue.setEnv( env );
		const ids = Array.from( { length: MAX_INSTALLS_PER_EVENT + 3 }, ( _v, i ) => String( 900 + i ) );
		await env.USAGE_KV.put( 'freemius:license:888', JSON.stringify( ids ) );
		stubNetwork( state );
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );

		const body = event( 'license.updated', { install_id: undefined, objects: { license: { id: '888' } } } );
		const { status, json } = await send( env, body );

		expect( status ).toBe( 200 );
		expect( json ).toMatchObject( { queued: 3 } );
		expect( queue.enqueueCalls ).toEqual( [ { name: '888', ids: [ '902', '901', '900' ] } ] );
		expect( JSON.stringify( log.mock.calls ) ).toContain( `"installs":${ MAX_INSTALLS_PER_EVENT }` );
		expect( JSON.stringify( log.mock.calls ) ).toContain( '"truncated":false' );
		expect( JSON.stringify( log.mock.calls ) ).toContain( 'installs_queued' );
		expect( JSON.stringify( warn.mock.calls ) ).not.toContain( 'installs_truncated' );
	} );

	it( 'logs no personal data', async () => {
		const state: FreemiusState = { installs: {}, licences: {} };
		const env = await linkedSite( state );
		state.licences[ '888' ] = licence( '888', { is_cancelled: true } );
		const calls: unknown[][] = [];
		for ( const m of [ 'log', 'warn', 'error' ] as const ) {
			vi.spyOn( console, m ).mockImplementation( ( ...args: unknown[] ) => {
				calls.push( args );
			} );
		}

		await send( env, event( 'license.cancelled' ) );

		const text = JSON.stringify( calls );
		expect( text ).not.toContain( 'jane-private-site' );
		expect( text ).not.toContain( TOKEN_A );
		expect( text ).toContain( 'link_reconciled' );
	} );
} );
