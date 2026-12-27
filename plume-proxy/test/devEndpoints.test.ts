/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi } from 'vitest';
import { createHmac } from 'crypto';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { readUsage, seedUsage } from './helpers/usage';
import { counterFor } from '../src/usageStore';
import type { SiteRecord } from '../src/types';

const TEST_TOKEN =
	'aaaa1111bbbb2222cccc3333dddd4444eeee5555ffff6666aaaa1111bbbb2222';
const TEST_SECRET =
	'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

/**
 * Dev-environment override: enables the /dev/* routes that are absent in production.
 *
 * @param {Partial<ReturnType<typeof makeEnv>>} overrides Optional binding overrides.
 * @return {Env} Env fixture with DEV_ENDPOINTS_ENABLED set.
 */
function makeDevEnv( overrides: Partial< ReturnType< typeof makeEnv > > = {} ) {
	return makeEnv( {
		DEV_ENDPOINTS_ENABLED: '1',
		DEV_ENDPOINTS_SITES: 'example.com',
		...overrides,
	} );
}

function makeCtx(): ExecutionContext {
	return {
		waitUntil: () => {},
		passThroughOnException: () => {},
		props: {},
	} as unknown as ExecutionContext;
}

async function seedSite(
	env: ReturnType< typeof makeEnv >,
	overrides: Partial< SiteRecord > = {}
): Promise< SiteRecord > {
	const record: SiteRecord = {
		site_url: 'https://wp.example.com',
		tier: 'free',
		created_at: Date.now(),
		tier_sync_secret: TEST_SECRET,
		...overrides,
	};
	await env.USAGE_KV.put( `site:${ TEST_TOKEN }`, JSON.stringify( record ) );
	return record;
}

/** Count one chat call, so the month holds a breakdown. */
async function chargeChat(
	env: ReturnType< typeof makeEnv >,
	raw: number
): Promise< void > {
	await counterFor( env, TEST_TOKEN ).charge(
		TEST_TOKEN,
		currentMonthKey(),
		raw,
		{ feature: 'chat', isAction: true }
	);
}

function signDevRequest(
	timestamp: number,
	body: string,
	secret = TEST_SECRET
): string {
	return createHmac( 'sha256', secret )
		.update( `${ timestamp }.${ body }` )
		.digest( 'hex' );
}

function makeDevRequest(
	pathname: string,
	body: string,
	opts: {
		signature?: string;
		timestamp?: number;
		authToken?: string;
		secret?: string;
	} = {}
): Request {
	const ts = opts.timestamp ?? Math.floor( Date.now() / 1000 );
	const sig =
		opts.signature ??
		signDevRequest( ts, body, opts.secret ?? TEST_SECRET );
	return new Request( `https://worker.example.com${ pathname }`, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/json',
			Authorization: `Bearer ${ opts.authToken ?? TEST_TOKEN }`,
			'X-Dev-Signature': sig,
			'X-Dev-Timestamp': String( ts ),
		},
		body,
	} );
}

// ── DEV_ENDPOINTS_ENABLED gate ────────────────────────────────────────────────

describe( 'dev endpoints env gate', () => {
	it( 'returns 404 when DEV_ENDPOINTS_ENABLED is not set', async () => {
		const env = makeEnv(); // intentionally omits DEV_ENDPOINTS_ENABLED
		const res = await worker.fetch(
			new Request( 'https://worker.example.com/dev/set-tier', {
				method: 'POST',
			} ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 404 );
	} );
} );

// ── authenticateDevRequest ────────────────────────────────────────────────────

describe( 'sites that may use the dev routes', () => {
	/**
	 * A correctly signed request from one site, under one list.
	 *
	 * @param {string|undefined} list    DEV_ENDPOINTS_SITES value.
	 * @param {string}           siteUrl Address in the site's record.
	 * @return {Promise<number>} Response status.
	 */
	async function statusFor(
		list: string | undefined,
		siteUrl: string
	): Promise< number > {
		const env = makeDevEnv( { DEV_ENDPOINTS_SITES: list } );
		await seedSite( env, { site_url: siteUrl } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/reset-usage', '{}' ),
			env,
			makeCtx()
		);
		return res.status;
	}

	it.each( [
		'https://example.com',
		'https://staging.blog.example.com/shop',
		'HTTPS://Blog.Example.COM',
		'https://example.com./',
		'http://localhost:8080',
	] )( 'accepts the listed site %s', async ( siteUrl ) => {
		expect(
			await statusFor( ' Example.com , localhost', siteUrl )
		).toBe( 200 );
	} );

	it.each( [
		[ 'example.com', 'https://example.org' ],
		[ 'example.com', 'https://evilexample.com' ],
		[ 'example.com', 'https://example.com.evil.test' ],
		[ 'example.com', 'https://evil.test/example.com' ],
		[ 'example.com,', 'https://evil.test.' ],
		[ 'example.com', 'not an address' ],
		[ '', 'https://example.com' ],
		[ undefined, 'https://example.com' ],
	] )( 'with the list %s refuses %s', async ( list, siteUrl ) => {
		expect( await statusFor( list, siteUrl ) ).toBe( 403 );
	} );

	it( 'leaves the plan of an unlisted site as it was', async () => {
		const env = makeDevEnv();
		await seedSite( env, { site_url: 'https://example.org' } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', '{"tier":"pro_managed"}' ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 403 );
		const stored = await env.USAGE_KV.get( `site:${ TEST_TOKEN }` );
		expect( JSON.parse( stored as string ).tier ).toBe( 'free' );
	} );
} );

describe( 'authenticateDevRequest', () => {
	it( 'returns 401 when Authorization header is missing', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { tier: 'pro_managed' } );
		const ts = Math.floor( Date.now() / 1000 );
		const req = new Request( 'https://worker.example.com/dev/set-tier', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-Dev-Signature': signDevRequest( ts, body ),
				'X-Dev-Timestamp': String( ts ),
			},
			body,
		} );
		const res = await worker.fetch( req, env, makeCtx() );
		expect( res.status ).toBe( 401 );
	} );

	it( 'accepts a signed request when the secret has its own key', async () => {
		const env = makeDevEnv();
		await seedSite( env, { tier_sync_secret: undefined } );
		await env.USAGE_KV.put( `tier_secret:${ TEST_TOKEN }`, TEST_SECRET );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', JSON.stringify( { tier: 'pro_managed' } ) ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 200 );
	} );

	it( 'returns 401 when the site has no secret at all', async () => {
		const env = makeDevEnv();
		await seedSite( env, { tier_sync_secret: undefined } );
		const body = JSON.stringify( { tier: 'pro_managed' } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 401 );
	} );

	it( 'returns 401 when X-Dev-Signature header is missing', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { tier: 'pro_managed' } );
		const ts = Math.floor( Date.now() / 1000 );
		const req = new Request( 'https://worker.example.com/dev/set-tier', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				Authorization: `Bearer ${ TEST_TOKEN }`,
				'X-Dev-Timestamp': String( ts ),
			},
			body,
		} );
		const res = await worker.fetch( req, env, makeCtx() );
		expect( res.status ).toBe( 401 );
	} );

	it( 'returns 401 for a malformed (odd-length) hex signature', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { tier: 'pro_managed' } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body, { signature: 'abc' } ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 401 );
	} );

	it( 'returns 401 when the HMAC does not match', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { tier: 'pro_managed' } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body, { secret: 'wrong-secret' } ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 401 );
	} );

	it( 'returns 401 when timestamp is too far in the past (>60 s)', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { tier: 'pro_managed' } );
		const oldTs = Math.floor( Date.now() / 1000 ) - 120;
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body, { timestamp: oldTs } ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 401 );
	} );

	it( 'returns 401 when timestamp is too far in the future (>60 s)', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { tier: 'pro_managed' } );
		const futureTs = Math.floor( Date.now() / 1000 ) + 120;
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body, { timestamp: futureTs } ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 401 );
	} );
} );

// ── handleDevSetTier ──────────────────────────────────────────────────────────

describe( '/dev/set-tier', () => {
	it( 'returns 200 and updates the tier for a valid request', async () => {
		const env = makeDevEnv();
		await seedSite( env, { tier: 'free' } );
		const body = JSON.stringify( { tier: 'pro_managed' } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 200 );
		const json = ( await res.json() ) as { ok: boolean; tier: string };
		expect( json.ok ).toBe( true );
		expect( json.tier ).toBe( 'pro_managed' );

		const stored = await env.USAGE_KV.get< SiteRecord >(
			`site:${ TEST_TOKEN }`,
			'json'
		);
		expect( stored?.tier ).toBe( 'pro_managed' );
	} );

	it( 'returns 400 for an invalid tier string', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { tier: 'super_premium' } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 400 );
	} );

	it( 'returns 400 when tier is "trial" (removed tier rejected by /dev/set-tier validation)', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { tier: 'trial' } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 400 );
	} );

	it( 'returns 400 for invalid JSON body', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = 'not-json';
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-tier', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 400 );
	} );

	it( 'returns 405 for a non-POST request', async () => {
		const env = makeDevEnv();
		const res = await worker.fetch(
			new Request( 'https://worker.example.com/dev/set-tier', {
				method: 'GET',
			} ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 405 );
	} );

	it( 'accepts all valid SiteTier values', async () => {
		const tiers = [ 'free', 'pro_managed', 'pro_byok' ] as const;
		for ( const tier of tiers ) {
			const env = makeDevEnv();
			await seedSite( env );
			const body = JSON.stringify( { tier } );
			const res = await worker.fetch(
				makeDevRequest( '/dev/set-tier', body ),
				env,
				makeCtx()
			);
			expect( res.status, `tier=${ tier }` ).toBe( 200 );
		}
	} );
} );

// ── handleDevResetUsage ───────────────────────────────────────────────────────

describe( '/dev/reset-usage', () => {
	it( 'returns 200 and zeroes the counter', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		await seedUsage( env, TEST_TOKEN, 95 );

		const body = '{}';
		const res = await worker.fetch(
			makeDevRequest( '/dev/reset-usage', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 200 );
		const json = ( await res.json() ) as { ok: boolean; usage: number };
		expect( json.ok ).toBe( true );
		expect( json.usage ).toBe( 0 );

		expect( ( await readUsage( env, TEST_TOKEN ) ).total ).toBe( 0 );
	} );

	it( "clears this month's breakdown too", async () => {
		const env = makeDevEnv();
		await seedSite( env );
		await chargeChat( env, 42.5 );

		const res = await worker.fetch(
			makeDevRequest( '/dev/reset-usage', '{}' ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 200 );
		expect( await readUsage( env, TEST_TOKEN ) ).toEqual( {
			total: 0,
			breakdown: null,
		} );
	} );
} );

// ── handleDevSetUsage ─────────────────────────────────────────────────────────

describe( '/dev/set-usage', () => {
	it( 'returns 200 and persists the usage value', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { usage: 80 } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-usage', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 200 );
		const json = ( await res.json() ) as { ok: boolean; usage: number };
		expect( json.ok ).toBe( true );
		expect( json.usage ).toBe( 80 );
		expect( ( await readUsage( env, TEST_TOKEN ) ).total ).toBe( 80 );
	} );

	it( "clears this month's breakdown, reading only what the dev auth needs", async () => {
		const env = makeDevEnv();
		await seedSite( env );
		await chargeChat( env, 12 );
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		const getWithMetadata = vi.spyOn( env.USAGE_KV, 'getWithMetadata' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const res = await worker.fetch(
			makeDevRequest( '/dev/set-usage', JSON.stringify( { usage: 80 } ) ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 200 );
		// Only `site:` and `config:blocklist`.
		expect( get ).toHaveBeenCalledTimes( 2 );
		expect( getWithMetadata ).not.toHaveBeenCalled();
		expect( put ).not.toHaveBeenCalled();
		expect( await readUsage( env, TEST_TOKEN ) ).toEqual( {
			total: 80,
			breakdown: null,
		} );
	} );

	it( 'returns 400 for a negative usage value', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { usage: -1 } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-usage', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 400 );
	} );

	it( 'returns 400 when usage is not a number', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const body = JSON.stringify( { usage: 'lots' } );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-usage', body ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 400 );
	} );

	it( 'returns 400 for invalid JSON body', async () => {
		const env = makeDevEnv();
		await seedSite( env );
		const res = await worker.fetch(
			makeDevRequest( '/dev/set-usage', 'bad-json' ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 400 );
	} );
} );
