/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { BLOB, DOUBLE } from '../src/metrics';
import { isRegionRefusal, upstreamErrorType } from '../src/providers';
import { enableAllProviders, makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import type { Env } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'abcd'.padEnd( 64, '7' );
const USAGE_KEY = () => `usage:${ TOKEN }:${ currentMonthKey() }`;
const PROMPT_MARKER = 'PROMPT_MARKER_region_refusal';
const MESSAGE_MARKER = 'UPSTREAM_MESSAGE_MARKER';

/** The replies each provider is reported to send for an unsupported region. */
const REFUSALS = {
	claude403: {
		status: 403,
		body: {
			type: 'error',
			error: { type: 'permission_error', message: 'Request not allowed' },
		},
	},
	claudeMessage: {
		status: 400,
		body: {
			type: 'error',
			error: {
				type: 'invalid_request_error',
				message:
					'Access to Anthropic models is not allowed from unsupported countries, regions, or territories.',
			},
		},
	},
	openai: {
		status: 403,
		body: {
			error: {
				code: 'unsupported_country_region_territory',
				message: 'Country, region, or territory not supported',
				type: 'request_forbidden',
				param: null,
			},
		},
	},
	gemini: {
		status: 400,
		body: {
			error: {
				code: 400,
				status: 'FAILED_PRECONDITION',
				message: 'User location is not supported for the API use.',
			},
		},
	},
} as const;

describe( 'isRegionRefusal', () => {
	it.each( Object.entries( REFUSALS ) )( 'recognises %s', ( _name, r ) => {
		expect( isRegionRefusal( r.status, r.body ) ).toBe( true );
	} );

	it.each( [
		[ 'a Claude 401', 401, { error: { type: 'authentication_error' } } ],
		[ 'a Claude 429', 429, { error: { type: 'rate_limit_error' } } ],
		[ 'a Claude 529', 529, { error: { type: 'overloaded_error' } } ],
		[ 'a Claude 404', 404, { error: { type: 'not_found_error' } } ],
		[
			'an OpenAI 403 with another code',
			403,
			{ error: { code: 'insufficient_quota', message: 'quota' } },
		],
		[
			'a Gemini 400 about something else',
			400,
			{ error: { status: 'INVALID_ARGUMENT', message: 'bad field' } },
		],
		[
			'a Gemini FAILED_PRECONDITION about billing',
			400,
			{
				error: {
					status: 'FAILED_PRECONDITION',
					message: 'Billing must be enabled',
				},
			},
		],
		[ 'a body that is not JSON', 403, null ],
		[ 'a body that is a string', 403, 'forbidden' ],
		[ 'a body with a non-object error', 403, { error: 'Forbidden' } ],
		[
			'a permission_error that is not Anthropic-shaped',
			403,
			{ error: { type: 'permission_error', message: 'nope' } },
		],
		[
			'the Anthropic message on a 200-range or server status',
			500,
			REFUSALS.claudeMessage.body,
		],
		[
			'the Anthropic wording echoed in an OpenAI-shaped body',
			400,
			{
				error: {
					message: 'unsupported countries, regions or territories',
					type: 'invalid_request_error',
				},
			},
		],
		[
			'an Anthropic 403 that is not a permission error',
			403,
			{ type: 'error', error: { type: 'not_found_error', message: 'x' } },
		],
	] )( 'does not recognise %s', ( _name, status, body ) => {
		expect( isRegionRefusal( status, body ) ).toBe( false );
	} );
} );

describe( 'upstreamErrorType', () => {
	it( 'reads the provider type or code and nothing else', () => {
		expect( upstreamErrorType( REFUSALS.claude403.body ) ).toBe(
			'permission_error'
		);
		expect( upstreamErrorType( REFUSALS.openai.body ) ).toBe(
			'unsupported_country_region_territory'
		);
		expect( upstreamErrorType( REFUSALS.gemini.body ) ).toBe(
			'FAILED_PRECONDITION'
		);
	} );

	it( 'returns an empty string when there is nothing safe to keep', () => {
		expect( upstreamErrorType( null ) ).toBe( '' );
		expect( upstreamErrorType( 'text' ) ).toBe( '' );
		expect( upstreamErrorType( { error: 'text' } ) ).toBe( '' );
		expect( upstreamErrorType( { error: { type: 12 } } ) ).toBe( '' );
	} );

	it( 'drops a value that is not a plain identifier', () => {
		expect(
			upstreamErrorType( {
				error: { type: `has spaces and ${ PROMPT_MARKER }` },
			} )
		).toBe( '' );
		expect(
			upstreamErrorType( { error: { type: 'x'.repeat( 200 ) } } )
		).toBe( '' );
	} );
} );

interface SiteOptions {
	tier?: 'free' | 'pro_managed';
	points?: AnalyticsEngineDataPoint[];
}

async function makeSite( opts: SiteOptions = {} ): Promise< Env > {
	const env = makeEnv(
		opts.points
			? {
					PLUME_METRICS: {
						writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
							opts.points!.push( dp );
						},
					} as unknown as AnalyticsEngineDataset,
			  }
			: {}
	);
	await env.USAGE_KV.put(
		`site:${ TOKEN }`,
		JSON.stringify( {
			site_url: 'https://example.com',
			tier: opts.tier ?? 'pro_managed',
			created_at: Date.now(),
		} )
	);
	await enableAllProviders( env );
	return env;
}

function chatRequest(
	provider: string,
	extra: Record< string, unknown > = {},
	cf?: Record< string, unknown >
): Request {
	const req = new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( {
			messages: [ { role: 'user', content: PROMPT_MARKER } ],
			provider,
			feature: 'chat',
			...extra,
		} ),
	} );
	if ( cf ) {
		Object.defineProperty( req, 'cf', { value: cf } );
	}
	return req;
}

function stubUpstream( status: number, body: unknown ) {
	vi.stubGlobal(
		'fetch',
		vi.fn( async () => new Response( JSON.stringify( body ), { status } ) )
	);
}

function makeCtx() {
	const pending: Promise< unknown >[] = [];
	const ctx = {
		waitUntil: ( p: Promise< unknown > ) => {
			pending.push( p );
		},
		passThroughOnException: () => undefined,
	} as unknown as ExecutionContext;
	return { ctx, flush: () => Promise.all( pending ) };
}

describe( 'chat answers region_unsupported for a provider region refusal', () => {
	it.each( [
		[ 'claude', REFUSALS.claude403 ],
		[ 'claude', REFUSALS.claudeMessage ],
		[ 'openai', REFUSALS.openai ],
		[ 'gemini', REFUSALS.gemini ],
	] )( '%s refusal becomes 403 region_unsupported', async ( provider, r ) => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		stubUpstream( r.status, r.body );
		const env = await makeSite();

		const res = await worker.fetch( chatRequest( provider ), env );

		expect( res.status ).toBe( 403 );
		const json = ( await res.json() ) as Record< string, unknown >;
		expect( json.code ).toBe( 'region_unsupported' );
		expect( typeof json.error ).toBe( 'string' );
		// Nothing is billed for a refused call.
		expect( await env.USAGE_KV.get( USAGE_KEY() ) ).toBeNull();
	} );

	it( 'a streamed request is refused with the same JSON before anything is committed', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		stubUpstream( REFUSALS.openai.status, REFUSALS.openai.body );
		const env = await makeSite();
		const { ctx, flush } = makeCtx();

		const res = await worker.fetch(
			chatRequest( 'openai', { stream: true } ),
			env,
			ctx
		);
		await flush();

		expect( res.status ).toBe( 403 );
		expect( res.headers.get( 'Content-Type' ) ).toBe( 'application/json' );
		expect( ( ( await res.json() ) as { code: string } ).code ).toBe(
			'region_unsupported'
		);
		expect( await env.USAGE_KV.get( USAGE_KEY() ) ).toBeNull();
	} );

	it.each( [
		[ 'a Claude 401', 'claude', 401, { error: { type: 'authentication_error' } } ],
		[ 'a Claude 529', 'claude', 529, { error: { type: 'overloaded_error' } } ],
		[
			'an OpenAI 403 for another reason',
			'openai',
			403,
			{ error: { code: 'insufficient_quota' } },
		],
		[
			'a Gemini 400 for another reason',
			'gemini',
			400,
			{ error: { status: 'INVALID_ARGUMENT', message: 'bad' } },
		],
	] )( '%s stays a 503 provider_unavailable', async ( _n, provider, status, body ) => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		stubUpstream( status, body );
		const env = await makeSite();

		const res = await worker.fetch( chatRequest( provider ), env );

		expect( res.status ).toBe( 503 );
		expect( ( ( await res.json() ) as { code: string } ).code ).toBe(
			'provider_unavailable'
		);
	} );

	it( 'never logs or returns the provider message or the prompt', async () => {
		const errorSpy = vi
			.spyOn( console, 'error' )
			.mockImplementation( () => undefined );
		stubUpstream( 403, {
			error: {
				type: 'permission_error',
				message: `${ MESSAGE_MARKER } ${ PROMPT_MARKER }`,
			},
		} );
		const env = await makeSite();

		const res = await worker.fetch( chatRequest( 'claude' ), env );
		const text = await res.text();

		expect( text ).not.toContain( MESSAGE_MARKER );
		expect( text ).not.toContain( PROMPT_MARKER );
		const logged = JSON.stringify( errorSpy.mock.calls );
		expect( logged ).not.toContain( MESSAGE_MARKER );
		expect( logged ).not.toContain( PROMPT_MARKER );
	} );
} );

describe( 'analytics for a refused call', () => {
	it( 'records the outcome, the provider error type and the country', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		stubUpstream( REFUSALS.openai.status, REFUSALS.openai.body );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points } );

		await worker.fetch( chatRequest( 'openai', {}, { country: 'IR' } ), env );

		expect( points ).toHaveLength( 1 );
		const blobs = ( points[ 0 ].blobs ?? [] ) as string[];
		const doubles = ( points[ 0 ].doubles ?? [] ) as number[];
		expect( blobs[ BLOB.OUTCOME ] ).toBe( 'region_unsupported' );
		expect( blobs[ BLOB.ERROR_CODE ] ).toBe( 'region_unsupported' );
		expect( blobs[ BLOB.UPSTREAM_ERROR_TYPE ] ).toBe(
			'unsupported_country_region_territory'
		);
		expect( blobs[ BLOB.COUNTRY ] ).toBe( 'IR' );
		expect( doubles[ DOUBLE.HTTP_STATUS ] ).toBe( 403 );
		expect( JSON.stringify( points[ 0 ] ) ).not.toContain( MESSAGE_MARKER );
	} );

	it( 'records the provider error type for any failed upstream call', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		stubUpstream( 529, { error: { type: 'overloaded_error' } } );
		const points: AnalyticsEngineDataPoint[] = [];
		const env = await makeSite( { points } );

		await worker.fetch( chatRequest( 'claude' ), env );

		const blobs = ( points[ 0 ].blobs ?? [] ) as string[];
		expect( blobs[ BLOB.OUTCOME ] ).toBe( 'upstream_error' );
		expect( blobs[ BLOB.ERROR_CODE ] ).toBe( 'upstream_529' );
		expect( blobs[ BLOB.UPSTREAM_ERROR_TYPE ] ).toBe( 'overloaded_error' );
	} );

	it( 'keeps the country to two capital letters and leaves it empty otherwise', async () => {
		stubUpstream( 200, {
			content: [ { type: 'text', text: 'Hi' } ],
			usage: { input_tokens: 1, output_tokens: 1 },
		} );
		for ( const [ cf, expected ] of [
			[ { country: 'de' }, '' ],
			[ { country: 'DEU' }, '' ],
			[ { country: 'XX' }, 'XX' ],
			[ { country: 42 }, '' ],
			[ undefined, '' ],
		] as const ) {
			const points: AnalyticsEngineDataPoint[] = [];
			const env = await makeSite( { points } );
			await worker.fetch( chatRequest( 'claude', {}, cf ), env );
			const blobs = ( points[ 0 ].blobs ?? [] ) as string[];
			expect( blobs[ BLOB.COUNTRY ] ).toBe( expected );
		}
	} );
} );

describe( 'analytics for a registration attempt', () => {
	it( 'records the country of the calling server and nothing else about where it is', async () => {
		const { handleRegistration } = await import( '../src/registration' );
		const points: AnalyticsEngineDataPoint[] = [];
		const secret = 'x'.repeat( 40 );
		const env = makeEnv( {
			REGISTRATION_CHALLENGE_SECRET: secret,
			PLUME_METRICS: {
				writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
					points.push( dp );
				},
			} as unknown as AnalyticsEngineDataset,
		} );
		const req = new Request( 'https://worker.example.com/register', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( {
				site_url: 'https://example.com',
				challenge_token: 'not-a-valid-token',
			} ),
		} );
		Object.defineProperty( req, 'cf', { value: { country: 'RU' } } );

		await handleRegistration( req, env );

		// A bad challenge is the first outcome that is recorded.
		expect( points ).toHaveLength( 1 );
		const blobs = ( points[ 0 ].blobs ?? [] ) as string[];
		expect( blobs[ BLOB.OUTCOME ] ).toBe( 'bad_challenge' );
		expect( blobs[ BLOB.COUNTRY ] ).toBe( 'RU' );
		expect( JSON.stringify( points[ 0 ] ) ).not.toContain( 'example.com' );
	} );
} );
