/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { comparableSite, licenceRefusal, parseFreemiusDate } from '../src/freemius/link';
import { makeEnv } from './helpers/kv-mock';
import type { Env, SiteRecord } from '../src/types';

const PRODUCT_ID = '47394';
const API_TOKEN = 'fs-api-token-test';
const TOKEN = 'a'.repeat( 64 );
const OTHER_TOKEN = 'b'.repeat( 64 );
const NOW = Date.parse( '2026-12-07T12:00:00Z' );
const PII_URL = 'https://jane-private-site.example.net';

type Json = Record< string, unknown >;

function linkEnv( overrides: Partial< Env > = {} ): Env {
	return makeEnv( {
		FREEMIUS_PRODUCT_ID: PRODUCT_ID,
		FREEMIUS_API_TOKEN: API_TOKEN,
		FREEMIUS_LINK_ENABLED: '1',
		...overrides,
	} );
}

async function seedSite( env: Env, token = TOKEN, extra: Partial< SiteRecord > = {} ): Promise< void > {
	const record: SiteRecord = { site_url: PII_URL, tier: 'free', created_at: 1, ...extra };
	await env.USAGE_KV.put( `site:${ token }`, JSON.stringify( record ) );
}

async function readSite( env: Env, token = TOKEN ): Promise< SiteRecord > {
	return ( await env.USAGE_KV.get( `site:${ token }`, 'json' ) ) as SiteRecord;
}

/** Freemius answers: the install and licence objects, or a status for a failure. */
function stubFreemius( install: Json | number = {}, licence: Json | number = {} ): ReturnType< typeof vi.fn > {
	const fetchMock = vi.fn().mockImplementation( async ( url: string ) => {
		const isInstall = String( url ).includes( '/installs/' );
		const spec = isInstall ? install : licence;
		if ( typeof spec === 'number' ) {
			return new Response( '{}', { status: spec } );
		}
		const body = isInstall
			? { id: '777', plugin_id: '47394', url: PII_URL, license_id: '888', is_active: true, is_uninstalled: false, ...spec }
			: { id: '888', plugin_id: '47394', plan_id: '1', is_cancelled: false, environment: 0, expiration: '2027-01-01 00:00:00', ...spec };
		return new Response( JSON.stringify( body ), { status: 200 } );
	} );
	vi.stubGlobal( 'fetch', fetchMock );
	return fetchMock;
}

function link( body: unknown = { install_id: '777' }, token: string | null = TOKEN, method = 'POST' ): Request {
	return new Request( 'https://worker.example.com/v1/licence/link', {
		method,
		headers: { 'Content-Type': 'application/json', ...( token ? { Authorization: `Bearer ${ token }` } : {} ) },
		body: method === 'GET' ? undefined : typeof body === 'string' ? body : JSON.stringify( body ),
	} );
}

async function call( env: Env, request: Request ): Promise< { status: number; json: Json; res: Response } > {
	const res = await worker.fetch( request, env, { waitUntil: vi.fn() } as unknown as ExecutionContext );
	return { status: res.status, json: ( await res.json() ) as Json, res };
}

afterEach( () => {
	vi.useRealTimers();
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

describe( 'POST /v1/licence/link: switches and input', () => {
	it( 'answers 503 and calls Freemius never while the flag is off', async () => {
		const env = linkEnv( { FREEMIUS_LINK_ENABLED: undefined } );
		await seedSite( env );
		const fetchMock = stubFreemius();
		expect( ( await call( env, link() ) ).status ).toBe( 503 );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( ( await readSite( env ) ).tier ).toBe( 'free' );
	} );

	it.each( [
		[ 'no API token', { FREEMIUS_API_TOKEN: undefined } ],
		[ 'no product id', { FREEMIUS_PRODUCT_ID: undefined } ],
	] )( 'answers 503 with %s', async ( _name, overrides ) => {
		const env = linkEnv( overrides as Partial< Env > );
		await seedSite( env );
		expect( ( await call( env, link() ) ).status ).toBe( 503 );
	} );

	it( 'answers 405 to GET and 401 without a known site token', async () => {
		const env = linkEnv();
		await seedSite( env );
		expect( ( await call( env, link( {}, TOKEN, 'GET' ) ) ).status ).toBe( 405 );
		expect( ( await call( env, link( { install_id: '777' }, null ) ) ).status ).toBe( 401 );
		expect( ( await call( env, link( { install_id: '777' }, 'c'.repeat( 64 ) ) ) ).status ).toBe( 401 );
	} );

	it.each( [
		[ 'missing id', {} ],
		[ 'text id', { install_id: '../licenses/1' } ],
		[ 'zero id', { install_id: 0 } ],
		[ 'array body', [ 1 ] ],
		[ 'not JSON', 'nope' ],
		[ 'oversized body', { install_id: '777', pad: 'x'.repeat( 2000 ) } ],
	] )( 'answers 400 for %s, before any Freemius call', async ( _name, body ) => {
		const env = linkEnv();
		await seedSite( env );
		const fetchMock = stubFreemius();
		expect( ( await call( env, link( body ) ) ).status ).toBe( 400 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );
} );

describe( 'POST /v1/licence/link: linking', () => {
	it( 'raises a free site to pro_managed and records the link', async () => {
		vi.useFakeTimers( { now: NOW } );
		const env = linkEnv();
		await seedSite( env );
		const fetchMock = stubFreemius();

		const { status, json } = await call( env, link( { install_id: '777', license_id: '888' } ) );

		expect( status ).toBe( 200 );
		expect( json ).toEqual( { linked: true, tier: 'pro_managed' } );
		const site = await readSite( env );
		expect( site.tier ).toBe( 'pro_managed' );
		expect( site.freemius ).toEqual( { install_id: '777', license_id: '888', linked: true, raised: true, checked_at: NOW } );
		expect( await env.USAGE_KV.get( 'freemius:install:777' ) ).toBe( TOKEN );

		// The install read asks for named fields only, so its secret key never arrives.
		const installUrl = String( fetchMock.mock.calls[ 0 ][ 0 ] );
		expect( installUrl ).toContain( '/products/47394/installs/777.json?fields=' );
		expect( installUrl ).not.toContain( 'secret_key' );
		expect( ( fetchMock.mock.calls[ 0 ][ 1 ] as RequestInit ).headers ).toMatchObject( { Authorization: `Bearer ${ API_TOKEN }` } );
	} );

	it( 'treats a licence with no expiry as lifetime', async () => {
		const env = linkEnv();
		await seedSite( env );
		stubFreemius( {}, { expiration: null } );
		expect( ( await call( env, link() ) ).json.linked ).toBe( true );
	} );

	it( 'matches sites ignoring scheme, www, case, port and a trailing slash', async () => {
		const env = linkEnv();
		await seedSite( env, TOKEN, { site_url: 'https://Example.org/Blog/' } );
		stubFreemius( { url: 'http://www.example.org/Blog' } );
		expect( ( await call( env, link() ) ).json.linked ).toBe( true );
	} );

	it.each( [
		[ 'a different port', 'https://example.org:8443/Blog' ],
		[ 'a path that differs in case', 'https://example.org/blog' ],
	] )( 'refuses an install at %s', async ( _name, url ) => {
		const env = linkEnv();
		await seedSite( env, TOKEN, { site_url: 'https://example.org/Blog' } );
		stubFreemius( { url } );
		expect( ( await call( env, link() ) ).status ).toBe( 403 );
	} );

	it( 'does not let one site on a shared host claim the install of another', async () => {
		const env = linkEnv();
		await seedSite( env, TOKEN, { site_url: 'https://agency.example/client-b' } );
		stubFreemius( { url: 'https://agency.example/client-a' } );
		expect( ( await call( env, link() ) ).status ).toBe( 403 );
		stubFreemius( { url: 'https://agency.example' } );
		expect( ( await call( env, link() ) ).status ).toBe( 403 );
		expect( ( await readSite( env ) ).tier ).toBe( 'free' );
	} );

	it( 'refuses an install on another host, and writes nothing', async () => {
		const env = linkEnv();
		await seedSite( env );
		stubFreemius( { url: 'https://someone-elses-site.example.com' } );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const { status, json } = await call( env, link() );

		expect( status ).toBe( 403 );
		expect( json.error ).toBe( 'site_mismatch' );
		expect( put.mock.calls ).toEqual( [] );
		expect( ( await readSite( env ) ).tier ).toBe( 'free' );
	} );

	it.each( [
		[ 'no URL', { url: null } ],
		[ 'another product', { plugin_id: '999' } ],
	] )( 'refuses an install with %s', async ( _name, install ) => {
		const env = linkEnv();
		await seedSite( env );
		stubFreemius( install );
		expect( ( await call( env, link() ) ).status ).toBe( 403 );
	} );

	it( 'answers 409 when the plugin names a different licence from Freemius', async () => {
		const env = linkEnv();
		await seedSite( env );
		stubFreemius();
		const { status, json } = await call( env, link( { install_id: '777', license_id: '999' } ) );
		expect( status ).toBe( 409 );
		expect( json.error ).toBe( 'licence_mismatch' );
		expect( ( await readSite( env ) ).tier ).toBe( 'free' );
	} );

	it.each( [
		[ 'an inactive install', { is_active: false }, {}, 'install_inactive' ],
		[ 'an uninstalled install', { is_uninstalled: true }, {}, 'install_inactive' ],
		[ 'an install with no licence', { license_id: null }, {}, 'no_licence' ],
		[ 'an expired licence', {}, { expiration: '2026-12-01 00:00:00' }, 'licence_expired' ],
		[ 'a cancelled licence', {}, { is_cancelled: true }, 'licence_cancelled' ],
		[ 'a sandbox licence', {}, { environment: 1 }, 'licence_sandbox' ],
		[ 'a licence that does not say it is production', {}, { environment: undefined }, 'licence_environment_unknown' ],
		[ 'a licence Freemius does not have', {}, 404, 'licence_not_found' ],
		[ 'another product\'s licence', {}, { plugin_id: '999' }, 'licence_other_product' ],
	] )( 'does not link %s, and says why', async ( _name, install, licence, reason ) => {
		vi.useFakeTimers( { now: NOW } );
		const env = linkEnv();
		await seedSite( env );
		stubFreemius( install, licence );

		const { status, json } = await call( env, link() );

		expect( status ).toBe( 200 );
		expect( json ).toEqual( { linked: false, tier: 'free', reason } );
		const site = await readSite( env );
		expect( site.tier ).toBe( 'free' );
		expect( site.freemius?.linked ).toBe( false );
		expect( await env.USAGE_KV.get( 'freemius:install:777' ) ).toBeNull();
	} );

	it( 'accepts a sandbox licence on the dev Worker only', async () => {
		const env = linkEnv( { FREEMIUS_ACCEPT_SANDBOX: '1' } );
		await seedSite( env );
		stubFreemius( {}, { environment: 1 } );
		expect( ( await call( env, link() ) ).json.linked ).toBe( true );
	} );

	it( 'answers 502 and writes nothing when Freemius is down or the token is refused', async () => {
		for ( const failing of [ [ 500, {} ], [ 401, {} ], [ {}, 503 ] ] as const ) {
			const env = linkEnv();
			await seedSite( env );
			stubFreemius( failing[ 0 ], failing[ 1 ] );
			const put = vi.spyOn( env.USAGE_KV, 'put' );
			expect( ( await call( env, link() ) ).status ).toBe( 502 );
			expect( put.mock.calls ).toEqual( [] );
		}
	} );

	it( 'answers an install Freemius does not have like one on another site, so ids cannot be probed', async () => {
		const env = linkEnv();
		await seedSite( env );
		stubFreemius( 404 );
		const { status, json } = await call( env, link() );
		expect( status ).toBe( 403 );
		expect( json.error ).toBe( 'site_mismatch' );
	} );

	it( 'does not lower a site, or grant one, when the licence expiry cannot be read', async () => {
		const env = linkEnv();
		await seedSite( env );
		stubFreemius( {}, { expiration: 'next year' } );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const { status, json } = await call( env, link() );
		expect( status ).toBe( 502 );
		expect( json.error ).toBe( 'licence_unreadable' );
		expect( put.mock.calls ).toEqual( [] );
		expect( ( await readSite( env ) ).tier ).toBe( 'free' );
	} );

	it( 'asks the limiter before any Freemius call and answers 429 when it says no', async () => {
		const limit = vi.fn().mockResolvedValue( { success: false } );
		const env = linkEnv( { LICENCE_LINK_LIMITER: { limit } as unknown as RateLimit } );
		await seedSite( env );
		const fetchMock = stubFreemius();
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const { status, res } = await call( env, link( { install_id: '778' } ) );

		expect( status ).toBe( 429 );
		expect( res.headers.get( 'Retry-After' ) ).toBe( '60' );
		expect( limit ).toHaveBeenCalledWith( { key: TOKEN } );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( put.mock.calls ).toEqual( [] );
	} );

	it( 'carries on when the limiter allows, fails, or is not bound', async () => {
		for ( const limiter of [
			{ limit: vi.fn().mockResolvedValue( { success: true } ) },
			{ limit: vi.fn().mockRejectedValue( new Error( 'down' ) ) },
			undefined,
		] ) {
			const env = linkEnv( { LICENCE_LINK_LIMITER: limiter as unknown as RateLimit } );
			await seedSite( env );
			stubFreemius();
			expect( ( await call( env, link() ) ).status ).toBe( 200 );
		}
	} );

	it( 'writes an unchanged answer once a month, not on every check', async () => {
		vi.useFakeTimers( { now: NOW } );
		const env = linkEnv();
		await seedSite( env );
		stubFreemius();
		await call( env, link() );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		vi.setSystemTime( NOW + 86_400_000 );
		expect( ( await call( env, link() ) ).json ).toEqual( { linked: true, tier: 'pro_managed' } );
		expect( put.mock.calls ).toEqual( [] );

		vi.setSystemTime( Date.parse( '2027-01-02T00:00:00Z' ) );
		stubFreemius( {}, { expiration: null } );
		await call( env, link() );
		expect( put.mock.calls.map( ( c ) => c[ 0 ] ) ).toEqual( [ `site:${ TOKEN }` ] );
		expect( ( await readSite( env ) ).freemius?.checked_at ).toBe( Date.parse( '2027-01-02T00:00:00Z' ) );
	} );
} );

describe( 'POST /v1/licence/link: tiers it must not touch, and lowering', () => {
	it.each( [
		[ 'pro_byok', {} ],
		[ 'pro_managed', { ls_licence_key: 'LS-KEY' } ],
	] )( 'leaves a %s site as it is', async ( tier, extra ) => {
		const env = linkEnv();
		await seedSite( env, TOKEN, { tier: tier as SiteRecord[ 'tier' ], ...extra } );
		stubFreemius();
		expect( ( await call( env, link() ) ).json.tier ).toBe( tier );
		expect( ( await readSite( env ) ).tier ).toBe( tier );
		expect( await env.USAGE_KV.get( 'freemius:install:777' ) ).toBeNull();
	} );

	it( 'lowers a site this check raised once its licence has expired', async () => {
		vi.useFakeTimers( { now: NOW } );
		const env = linkEnv();
		await seedSite( env, TOKEN, {
			tier: 'pro_managed',
			freemius: { install_id: '777', license_id: '888', linked: true, raised: true, checked_at: NOW - 86_400_000 },
		} );
		stubFreemius( {}, { expiration: '2026-12-01 00:00:00' } );

		expect( ( await call( env, link() ) ).json ).toEqual( { linked: false, tier: 'free', reason: 'licence_expired' } );
		expect( ( await readSite( env ) ).tier ).toBe( 'free' );
	} );

	it( 'never lowers a site with a LemonSqueezy licence, or one this check did not raise', async () => {
		vi.useFakeTimers( { now: NOW } );
		const flagged = { install_id: '777', license_id: '888', linked: true, raised: true, checked_at: 1 };
		for ( const extra of [ { ls_licence_key: 'LS-KEY', freemius: flagged }, {} ] ) {
			const env = linkEnv();
			await seedSite( env, TOKEN, { tier: 'pro_managed', ...extra } );
			stubFreemius( {}, { is_cancelled: true } );
			await call( env, link() );
			expect( ( await readSite( env ) ).tier ).toBe( 'pro_managed' );
		}
	} );

	it( 'does not lower a site that was already Pro before the licence link, even after a good check', async () => {
		const env = linkEnv();
		await seedSite( env, TOKEN, { tier: 'pro_managed' } );
		stubFreemius();
		await call( env, link() );
		expect( ( await readSite( env ) ).freemius ).toMatchObject( { linked: true, raised: false } );

		stubFreemius( {}, { is_cancelled: true } );
		await call( env, link() );
		expect( ( await readSite( env ) ).tier ).toBe( 'pro_managed' );
	} );

	it( 'keeps a LemonSqueezy upgrade that lands while Freemius is being read', async () => {
		const env = linkEnv();
		await seedSite( env );
		const original = stubFreemius();
		vi.stubGlobal( 'fetch', vi.fn().mockImplementation( async ( ...args: unknown[] ) => {
			if ( String( args[ 0 ] ).includes( '/installs/' ) ) {
				await seedSite( env, TOKEN, { tier: 'pro_byok', ls_licence_key: 'LS-KEY' } );
			}
			return original( ...args );
		} ) );

		await call( env, link() );

		const site = await readSite( env );
		expect( site.tier ).toBe( 'pro_byok' );
		expect( site.ls_licence_key ).toBe( 'LS-KEY' );
	} );

	it( 'refuses a second live registration of the same site, so credits are not issued twice', async () => {
		vi.useFakeTimers( { now: NOW } );
		const env = linkEnv();
		await seedSite( env, TOKEN, { site_url: 'http://example.org' } );
		await seedSite( env, OTHER_TOKEN, { site_url: 'https://www.example.org' } );
		stubFreemius( { url: 'https://example.org' } );

		expect( ( await call( env, link( { install_id: '777' }, TOKEN ) ) ).json.tier ).toBe( 'pro_managed' );
		const second = await call( env, link( { install_id: '777' }, OTHER_TOKEN ) );

		expect( second.status ).toBe( 409 );
		expect( second.json.error ).toBe( 'install_held' );
		expect( ( await readSite( env, OTHER_TOKEN ) ).tier ).toBe( 'free' );
		expect( ( await readSite( env, TOKEN ) ).tier ).toBe( 'pro_managed' );
		expect( await env.USAGE_KV.get( 'freemius:install:777' ) ).toBe( TOKEN );
	} );

	it( 'moves the install to a new registration once the old one has gone quiet for a month', async () => {
		vi.useFakeTimers( { now: NOW } );
		const env = linkEnv();
		await seedSite( env, TOKEN, { site_url: 'http://example.org' } );
		await seedSite( env, OTHER_TOKEN, { site_url: 'https://example.org' } );
		stubFreemius( { url: 'https://example.org' }, { expiration: null } );
		await call( env, link( { install_id: '777' }, TOKEN ) );

		vi.setSystemTime( Date.parse( '2027-01-02T00:00:00Z' ) );
		const second = await call( env, link( { install_id: '777' }, OTHER_TOKEN ) );

		expect( second.json.tier ).toBe( 'pro_managed' );
		expect( ( await readSite( env, TOKEN ) ).tier ).toBe( 'free' );
		expect( ( await readSite( env, TOKEN ) ).freemius ).toMatchObject( { linked: false, raised: false } );
		expect( await env.USAGE_KV.get( 'freemius:install:777' ) ).toBe( OTHER_TOKEN );
	} );

	it( 'transfers the install when the recorded holder no longer names this install (stale claim)', async () => {
		vi.useFakeTimers( { now: NOW } );
		const env = linkEnv();
		await seedSite( env, TOKEN, { site_url: 'https://example.org' } );
		// Holder's site record names a different install — the claim is stale.
		await seedSite( env, OTHER_TOKEN, {
			tier: 'pro_managed',
			freemius: { install_id: '999', license_id: '888', linked: true, raised: true, checked_at: NOW },
		} );
		await env.USAGE_KV.put( 'freemius:install:777', OTHER_TOKEN );
		stubFreemius( { url: 'https://example.org' }, { expiration: null } );

		const { json } = await call( env, link( { install_id: '777' }, TOKEN ) );

		expect( json.tier ).toBe( 'pro_managed' );
		expect( await env.USAGE_KV.get( 'freemius:install:777' ) ).toBe( TOKEN );
		// The stale holder is not lowered because its install_id did not match.
		expect( ( await readSite( env, OTHER_TOKEN ) ).tier ).toBe( 'pro_managed' );
	} );

	it( 'moves the install at once when the site that held it is no longer at its address', async () => {
		vi.useFakeTimers( { now: NOW } );
		const env = linkEnv();
		await seedSite( env, TOKEN, { site_url: 'https://old-domain.example' } );
		await seedSite( env, OTHER_TOKEN, { site_url: 'https://new-domain.example' } );
		stubFreemius( { url: 'https://old-domain.example' } );
		await call( env, link( { install_id: '777' }, TOKEN ) );

		stubFreemius( { url: 'https://new-domain.example' } );
		expect( ( await call( env, link( { install_id: '777' }, OTHER_TOKEN ) ) ).json.tier ).toBe( 'pro_managed' );
		expect( ( await readSite( env, TOKEN ) ).tier ).toBe( 'free' );
	} );
} );

describe( 'POST /v1/licence/link: logging', () => {
	it( 'logs outcome codes only, never a site URL, id or token', async () => {
		const calls: unknown[][] = [];
		for ( const m of [ 'log', 'warn', 'error', 'info' ] as const ) {
			vi.spyOn( console, m ).mockImplementation( ( ...a: unknown[] ) => {
				calls.push( a );
			} );
		}
		const env = linkEnv();
		await seedSite( env );
		stubFreemius( { url: 'https://other.example.com' } );
		await call( env, link() );
		stubFreemius();
		await call( env, link( { install_id: '778' } ) );
		const text = JSON.stringify( calls );
		expect( text ).toContain( 'freemius_link' );
		for ( const secret of [ 'jane-private-site', TOKEN, API_TOKEN, '777', '778', '888' ] ) {
			expect( text ).not.toContain( secret );
		}
	} );
} );

describe( 'helpers', () => {
	it( 'reads Freemius date-times as UTC and rejects anything else', () => {
		expect( parseFreemiusDate( '2026-12-07 12:00:00' ) ).toBe( NOW );
		expect( parseFreemiusDate( '2026-12-07T12:00:00Z' ) ).toBe( NOW );
		expect( parseFreemiusDate( '2026-12-07T13:00:00+01:00' ) ).toBe( NOW );
		for ( const bad of [ '', 'soon', '2026-12-07', '2026-13-45 99:99:99' ] ) {
			expect( parseFreemiusDate( bad ) ).toBeNull();
		}
	} );

	it( 'compares sites by host, non-default port and path, ignoring scheme, host case, trailing dot, www and trailing slash', () => {
		expect( comparableSite( 'https://WWW.Example.org.:8443/A/b/' ) ).toBe( 'example.org:8443/A/b' );
		expect( comparableSite( 'https://example.org:443/A' ) ).toBe( 'example.org/A' );
		expect( comparableSite( 'http://example.org' ) ).toBe( 'example.org' );
		for ( const bad of [ null, 5, '', 'not a url' ] ) {
			expect( comparableSite( bad ) ).toBeNull();
		}
	} );

	it( 'accepts a licence that expires in the future and refuses one expiring now', () => {
		const env = linkEnv();
		const licence = { plugin_id: 47394, environment: 0, expiration: '2026-12-07 12:00:01' };
		expect( licenceRefusal( licence, PRODUCT_ID, env, NOW ) ).toBeNull();
		expect( licenceRefusal( { ...licence, expiration: '2026-12-07 12:00:00' }, PRODUCT_ID, env, NOW ) ).toBe( 'licence_expired' );
		expect( licenceRefusal( { ...licence, expiration: 'soon' }, PRODUCT_ID, env, NOW ) ).toBe( 'licence_expiry_unreadable' );
	} );
} );
