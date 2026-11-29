/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import { createHmac } from 'crypto';
import worker from '../src/index';
import {
	handleFreemiusWebhook,
	collectSandboxMarkers,
	looksLikeSandbox,
} from '../src/freemius/webhook';
import { verifyFreemiusSignature } from '../src/freemius/signature';
import { normaliseFreemiusId } from '../src/freemius/api';
import { makeEnv } from './helpers/kv-mock';
import { signBody } from './helpers/sign';
import type { Env } from '../src/types';

const SECRET = 'sk_test_freemius_secret';
const PRODUCT_ID = '21234';
const TOKEN = 'fs-api-token-test';
const URL_PATH = 'https://worker.example.com/webhooks/freemius';

// Personal data that must never reach a log line.
const PII = {
	email: 'jane.doe@example.org',
	first: 'Jane',
	last: 'Doe-Personal',
	ip: '203.0.113.77',
	url: 'https://jane-private-site.example.net',
	title: 'Jane Private Blog',
};

/**
 * A synthetic Freemius event in the documented resource shape (`id, type,
 * created, plugin_id, user_id, install_id, data, objects`). Replace with
 * captured sandbox payloads (personal data stripped) once the owner sends them.
 */
function makeEvent( overrides: Record< string, unknown > = {} ): Record< string, unknown > {
	return {
		id: '9876543',
		type: 'license.activated',
		created: '2026-11-29 10:00:00',
		plugin_id: 21234,
		user_id: '555',
		install_id: '777',
		data: { license_id: '888', plan_id: '4321' },
		objects: {
			user: {
				id: '555',
				email: PII.email,
				first: PII.first,
				last: PII.last,
				ip: PII.ip,
			},
			install: {
				id: '777',
				url: PII.url,
				title: PII.title,
				ip: PII.ip,
				license_id: '888',
			},
			license: { id: '888', plan_id: '4321', expiration: '2027-11-29 10:00:00' },
		},
		...overrides,
	};
}

function freemiusEnv( overrides: Partial< Env > = {} ): Env {
	return makeEnv( {
		FREEMIUS_PRODUCT_ID: PRODUCT_ID,
		FREEMIUS_SECRET_KEY: SECRET,
		FREEMIUS_API_TOKEN: TOKEN,
		...overrides,
	} );
}

function signedRequest(
	bodyText: string,
	signature: string | null = signBody( bodyText, SECRET ),
	method = 'POST'
): Request {
	const headers: Record< string, string > = { 'Content-Type': 'application/json' };
	if ( signature !== null ) {
		headers[ 'X-Signature' ] = signature;
	}
	return new Request( URL_PATH, {
		method,
		headers,
		body: method === 'GET' ? undefined : bodyText,
	} );
}

/** Stub fetch so every Freemius API read answers with an object full of PII. */
function stubFreemiusApi( status = 200 ): ReturnType< typeof vi.fn > {
	const fetchMock = vi.fn().mockImplementation( async ( url: string ) => {
		if ( status !== 200 ) {
			return new Response( JSON.stringify( { error: { message: PII.email } } ), { status } );
		}
		const body = String( url ).includes( '/installs/' )
			? { id: 777, plugin_id: 21234, license_id: 888, url: PII.url, title: PII.title, is_uninstalled: false }
			: { id: 888, plugin_id: 21234, plan_id: 4321, user_id: 555, quota: 1, expiration: '2027-11-29 10:00:00', is_cancelled: false };
		return new Response( JSON.stringify( body ), { status: 200 } );
	} );
	vi.stubGlobal( 'fetch', fetchMock );
	return fetchMock;
}

/** Capture everything written to the console as one string. */
function captureConsole(): { text: () => string; logs: () => unknown[][] } {
	const calls: unknown[][] = [];
	for ( const m of [ 'log', 'warn', 'error', 'info', 'debug' ] as const ) {
		vi.spyOn( console, m ).mockImplementation( ( ...args: unknown[] ) => {
			calls.push( args );
		} );
	}
	return {
		text: () => JSON.stringify( calls ),
		logs: () => calls,
	};
}

function spyKv( env: Env ) {
	return {
		put: vi.spyOn( env.USAGE_KV, 'put' ),
		del: vi.spyOn( env.USAGE_KV, 'delete' ),
	};
}

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

describe( 'verifyFreemiusSignature', () => {
	const bytes = new TextEncoder().encode( '{"type":"license.created"}' );
	const good = createHmac( 'sha256', SECRET ).update( bytes ).digest( 'hex' );

	it( 'accepts the hex HMAC-SHA256 of the raw bytes', async () => {
		expect( await verifyFreemiusSignature( bytes, good, SECRET ) ).toBe( true );
	} );

	it( 'accepts an upper-case hex signature', async () => {
		expect( await verifyFreemiusSignature( bytes, good.toUpperCase(), SECRET ) ).toBe( true );
	} );

	it( 'rejects a signature made with another secret', async () => {
		const other = createHmac( 'sha256', 'other' ).update( bytes ).digest( 'hex' );
		expect( await verifyFreemiusSignature( bytes, other, SECRET ) ).toBe( false );
	} );

	it( 'rejects an empty signature or an empty secret', async () => {
		expect( await verifyFreemiusSignature( bytes, '', SECRET ) ).toBe( false );
		expect( await verifyFreemiusSignature( bytes, good, '' ) ).toBe( false );
	} );

	it( 'rejects when one byte changed', async () => {
		const altered = new Uint8Array( bytes );
		altered[ 3 ] ^= 0x01;
		expect( await verifyFreemiusSignature( altered, good, SECRET ) ).toBe( false );
	} );

	it( 'verifies bytes that are not valid UTF-8 without decoding them', async () => {
		const raw = new Uint8Array( [ 0x7b, 0xff, 0xfe, 0x7d ] );
		const sig = createHmac( 'sha256', SECRET ).update( raw ).digest( 'hex' );
		expect( await verifyFreemiusSignature( raw, sig, SECRET ) ).toBe( true );
		// Decoding would turn both bytes into U+FFFD, which signs differently.
		const decoded = new TextEncoder().encode( new TextDecoder().decode( raw ) );
		expect( await verifyFreemiusSignature( decoded, sig, SECRET ) ).toBe( false );
	} );
} );

describe( 'normaliseFreemiusId', () => {
	it( 'accepts positive integers as numbers or digit strings', () => {
		expect( normaliseFreemiusId( 21234 ) ).toBe( '21234' );
		expect( normaliseFreemiusId( '21234' ) ).toBe( '21234' );
		expect( normaliseFreemiusId( ' 21234 ' ) ).toBe( '21234' );
	} );

	it.each( [ 0, -1, 1.5, '', '0', '012', '12a', '../1', null, undefined, {}, [ 1 ] ] )(
		'rejects %j',
		( value ) => {
			expect( normaliseFreemiusId( value ) ).toBeNull();
		}
	);
} );

describe( 'POST /webhooks/freemius: request checks', () => {
	it( 'is routed by the Worker entry point', async () => {
		stubFreemiusApi();
		captureConsole();
		const body = JSON.stringify( makeEvent() );
		const res = await worker.fetch(
			signedRequest( body ),
			freemiusEnv(),
			{} as ExecutionContext
		);
		expect( res.status ).toBe( 200 );
		expect( await res.json() ).toEqual( { ok: true, mode: 'shadow' } );
	} );

	it( 'answers 405 for GET', async () => {
		const res = await handleFreemiusWebhook( signedRequest( '', null, 'GET' ), freemiusEnv() );
		expect( res.status ).toBe( 405 );
	} );

	it( 'answers 401 when X-Signature is missing', async () => {
		captureConsole();
		const fetchMock = stubFreemiusApi();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent() ), null ),
			freemiusEnv()
		);
		expect( res.status ).toBe( 401 );
		expect( await res.json() ).toEqual( { error: 'missing_signature' } );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'answers 401 for a signature made with the wrong secret', async () => {
		captureConsole();
		const fetchMock = stubFreemiusApi();
		const body = JSON.stringify( makeEvent() );
		const res = await handleFreemiusWebhook(
			signedRequest( body, signBody( body, 'wrong-secret' ) ),
			freemiusEnv()
		);
		expect( res.status ).toBe( 401 );
		expect( await res.json() ).toEqual( { error: 'invalid_signature' } );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'answers 401 when the body was tampered with after signing', async () => {
		captureConsole();
		const fetchMock = stubFreemiusApi();
		const body = JSON.stringify( makeEvent() );
		const sig = signBody( body, SECRET );
		const tampered = body.replace( '"888"', '"889"' );
		expect( tampered ).not.toBe( body );
		const res = await handleFreemiusWebhook( signedRequest( tampered, sig ), freemiusEnv() );
		expect( res.status ).toBe( 401 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'checks the signature before parsing: invalid JSON with a bad signature is 401', async () => {
		captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( 'not json', 'ab'.repeat( 32 ) ),
			freemiusEnv()
		);
		expect( res.status ).toBe( 401 );
	} );

	it( 'answers 400 for a validly signed body that is not JSON', async () => {
		captureConsole();
		const res = await handleFreemiusWebhook( signedRequest( 'not json' ), freemiusEnv() );
		expect( res.status ).toBe( 400 );
		expect( await res.json() ).toEqual( { error: 'invalid_payload' } );
	} );

	it( 'answers 400 for a signed event without a type', async () => {
		captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent( { type: undefined } ) ) ),
			freemiusEnv()
		);
		expect( res.status ).toBe( 400 );
	} );

	it( 'answers 403 for a validly signed event from another product', async () => {
		captureConsole();
		const fetchMock = stubFreemiusApi();
		const env = freemiusEnv();
		const kv = spyKv( env );
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent( { plugin_id: 99999 } ) ) ),
			env
		);
		expect( res.status ).toBe( 403 );
		expect( await res.json() ).toEqual( { error: 'product_mismatch' } );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( kv.put ).not.toHaveBeenCalled();
	} );

	it( 'answers 403 when plugin_id is missing', async () => {
		captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent( { plugin_id: undefined } ) ) ),
			freemiusEnv()
		);
		expect( res.status ).toBe( 403 );
	} );

	it( 'accepts plugin_id as a number or a string (String() normalisation)', async () => {
		stubFreemiusApi();
		captureConsole();
		for ( const pluginId of [ 21234, '21234' ] ) {
			const res = await handleFreemiusWebhook(
				signedRequest( JSON.stringify( makeEvent( { plugin_id: pluginId } ) ) ),
				freemiusEnv()
			);
			expect( res.status ).toBe( 200 );
		}
	} );

	it( 'answers 413 for a body over 512 KB', async () => {
		captureConsole();
		const body = JSON.stringify( makeEvent( { pad: 'x'.repeat( 524_288 ) } ) );
		const res = await handleFreemiusWebhook( signedRequest( body ), freemiusEnv() );
		expect( res.status ).toBe( 413 );
	} );

	it( 'accepts a body of exactly 512 KB', async () => {
		stubFreemiusApi();
		captureConsole();
		const base = JSON.stringify( makeEvent( { pad: '' } ) );
		const body = base.replace( '"pad":""', `"pad":"${ 'x'.repeat( 524_288 - base.length ) }"` );
		expect( new TextEncoder().encode( body ).length ).toBe( 524_288 );
		const res = await handleFreemiusWebhook( signedRequest( body ), freemiusEnv() );
		expect( res.status ).toBe( 200 );
		const over = handleFreemiusWebhook( signedRequest( body + ' ' ), freemiusEnv() );
		expect( ( await over ).status ).toBe( 413 );
	} );

	it( 'answers 503 when the product id or secret is not configured', async () => {
		captureConsole();
		const body = JSON.stringify( makeEvent() );
		for ( const env of [
			freemiusEnv( { FREEMIUS_PRODUCT_ID: undefined } ),
			freemiusEnv( { FREEMIUS_SECRET_KEY: undefined } ),
		] ) {
			const res = await handleFreemiusWebhook( signedRequest( body ), env );
			expect( res.status ).toBe( 503 );
			expect( await res.json() ).toEqual( { error: 'not_configured' } );
		}
	} );
} );

describe( 'POST /webhooks/freemius: mode', () => {
	it( 'defaults to shadow when FREEMIUS_MODE is absent', async () => {
		stubFreemiusApi();
		captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent() ) ),
			freemiusEnv( { FREEMIUS_MODE: undefined } )
		);
		expect( res.status ).toBe( 200 );
		expect( await res.json() ).toEqual( { ok: true, mode: 'shadow' } );
	} );

	it.each( [ 'live', 'LIVE', 'off', 'shadow2' ] )(
		'rejects FREEMIUS_MODE=%s with 503 and does nothing',
		async ( mode ) => {
			captureConsole();
			const fetchMock = stubFreemiusApi();
			const env = freemiusEnv( { FREEMIUS_MODE: mode } );
			const kv = spyKv( env );
			const res = await handleFreemiusWebhook(
				signedRequest( JSON.stringify( makeEvent() ) ),
				env
			);
			expect( res.status ).toBe( 503 );
			expect( await res.json() ).toEqual( { error: 'mode_unsupported' } );
			expect( fetchMock ).not.toHaveBeenCalled();
			expect( kv.put ).not.toHaveBeenCalled();
		}
	);
} );

describe( 'POST /webhooks/freemius: shadow behaviour', () => {
	it.each( [
		'license.created',
		'license.cancelled',
		'payment.refund',
		'subscription.cancelled',
		'install.uninstalled',
	] )( '%s writes nothing to KV and pushes no tier update', async ( type ) => {
		const fetchMock = stubFreemiusApi();
		captureConsole();
		const env = freemiusEnv();
		await env.USAGE_KV.put(
			'site:tok',
			JSON.stringify( { site_url: 'https://a.example', tier: 'free', created_at: 1 } )
		);
		const kv = spyKv( env );
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent( { type } ) ) ),
			env
		);
		expect( res.status ).toBe( 200 );
		expect( kv.put ).not.toHaveBeenCalled();
		expect( kv.del ).not.toHaveBeenCalled();
		// The only outbound calls are the two Freemius API reads, never a tier push.
		for ( const [ url ] of fetchMock.mock.calls ) {
			expect( String( url ) ).toMatch( /^https:\/\/api\.freemius\.com\/v1\// );
		}
		expect(
			JSON.parse( ( await env.USAGE_KV.get( 'site:tok' ) ) as string ).tier
		).toBe( 'free' );
	} );

	it( 'answers 200 for an unknown event type without calling the API', async () => {
		const fetchMock = stubFreemiusApi();
		const out = captureConsole();
		const env = freemiusEnv();
		const kv = spyKv( env );
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent( { type: 'review.created' } ) ) ),
			env
		);
		expect( res.status ).toBe( 200 );
		expect( await res.json() ).toEqual( { ok: true, ignored: 'unknown_type' } );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( kv.put ).not.toHaveBeenCalled();
		expect( out.text() ).toContain( 'review.created' );
	} );

	it( 'answers 200 in shadow mode even when the Freemius API fails', async () => {
		stubFreemiusApi( 401 );
		const out = captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent() ) ),
			freemiusEnv()
		);
		expect( res.status ).toBe( 200 );
		const entry = out.logs().find( ( c ) => c[ 0 ] === 'freemius_webhook' )?.[ 1 ] as {
			api: { license: { ok: boolean; status: number } };
		};
		expect( entry.api.license ).toEqual( { ok: false, status: 401, error: 'http_error' } );
		expect( out.text() ).not.toContain( PII.email );
	} );
} );

describe( 'POST /webhooks/freemius: Freemius API reads', () => {
	it( 'reads the install and the licence once each with the Bearer token', async () => {
		const fetchMock = stubFreemiusApi();
		captureConsole();
		await handleFreemiusWebhook( signedRequest( JSON.stringify( makeEvent() ) ), freemiusEnv() );
		const urls = fetchMock.mock.calls.map( ( c ) => String( c[ 0 ] ) ).sort();
		expect( urls ).toEqual( [
			`https://api.freemius.com/v1/products/${ PRODUCT_ID }/installs/777.json`,
			`https://api.freemius.com/v1/products/${ PRODUCT_ID }/licenses/888.json`,
		] );
		for ( const [ , init ] of fetchMock.mock.calls ) {
			expect( ( init as RequestInit ).headers ).toMatchObject( {
				Authorization: `Bearer ${ TOKEN }`,
			} );
		}
	} );

	it( 'logs only the key names of the API results', async () => {
		stubFreemiusApi();
		const out = captureConsole();
		await handleFreemiusWebhook( signedRequest( JSON.stringify( makeEvent() ) ), freemiusEnv() );
		const entry = out.logs().find( ( c ) => c[ 0 ] === 'freemius_webhook' )?.[ 1 ] as {
			api: { install: { keys: string[] }; license: { keys: string[] } };
		};
		expect( entry.api.install.keys ).toEqual( [
			'id',
			'is_uninstalled',
			'license_id',
			'plugin_id',
			'title',
			'url',
		] );
		expect( entry.api.license.keys ).toContain( 'expiration' );
		// Values from the API (the expiry date) are never logged.
		expect( out.text() ).not.toContain( '2027-11-29' );
	} );

	it( 'finds the licence id in objects.license when data has none', async () => {
		const fetchMock = stubFreemiusApi();
		const out = captureConsole();
		const event = makeEvent( { data: {} } );
		await handleFreemiusWebhook( signedRequest( JSON.stringify( event ) ), freemiusEnv() );
		expect( fetchMock.mock.calls.map( ( c ) => String( c[ 0 ] ) ) ).toContain(
			`https://api.freemius.com/v1/products/${ PRODUCT_ID }/licenses/888.json`
		);
		const entry = out.logs().find( ( c ) => c[ 0 ] === 'freemius_webhook' )?.[ 1 ] as {
			license_id_source: string;
		};
		expect( entry.license_id_source ).toBe( 'objects.license.id' );
	} );

	it( 'skips a read when the event carries no usable id', async () => {
		const fetchMock = stubFreemiusApi();
		captureConsole();
		const event = makeEvent( { install_id: '../users/1', data: {}, objects: {} } );
		const res = await handleFreemiusWebhook( signedRequest( JSON.stringify( event ) ), freemiusEnv() );
		expect( res.status ).toBe( 200 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'retries once on a 5xx', async () => {
		const fetchMock = stubFreemiusApi( 502 );
		captureConsole();
		const event = makeEvent( { install_id: undefined, objects: { license: { id: '888' } } } );
		await handleFreemiusWebhook( signedRequest( JSON.stringify( event ) ), freemiusEnv() );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'does not retry a 4xx', async () => {
		const fetchMock = stubFreemiusApi( 404 );
		captureConsole();
		const event = makeEvent( { install_id: undefined, objects: { license: { id: '888' } } } );
		await handleFreemiusWebhook( signedRequest( JSON.stringify( event ) ), freemiusEnv() );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'records not_configured when the API token is missing', async () => {
		const fetchMock = stubFreemiusApi();
		const out = captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( makeEvent() ) ),
			freemiusEnv( { FREEMIUS_API_TOKEN: undefined } )
		);
		expect( res.status ).toBe( 200 );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( out.text() ).toContain( 'not_configured' );
	} );
} );

describe( 'POST /webhooks/freemius: log redaction', () => {
	it( 'logs type, ids and key names, never personal data', async () => {
		stubFreemiusApi();
		const out = captureConsole();
		await handleFreemiusWebhook( signedRequest( JSON.stringify( makeEvent() ) ), freemiusEnv() );
		const text = out.text();
		for ( const value of Object.values( PII ) ) {
			expect( text ).not.toContain( value );
		}
		expect( text ).not.toContain( SECRET );
		expect( text ).not.toContain( TOKEN );
		const entry = out.logs().find( ( c ) => c[ 0 ] === 'freemius_webhook' )?.[ 1 ] as Record<
			string,
			unknown
		>;
		expect( entry ).toMatchObject( {
			mode: 'shadow',
			event_id: '9876543',
			type: 'license.activated',
			handled: true,
			plugin_id: PRODUCT_ID,
			install_id: '777',
			license_id: '888',
			license_id_source: 'data.license_id',
			plan_id: '4321',
			outcome: 'shadow_logged',
		} );
		expect( ( entry.objects as Record< string, string[] > ).user ).toEqual( [
			'email',
			'first',
			'id',
			'ip',
			'last',
		] );
		expect( entry ).not.toHaveProperty( 'user_id' );
	} );

	it( 'drops key names that are not plain identifiers', async () => {
		stubFreemiusApi();
		const out = captureConsole();
		const event = makeEvent( { data: { [ PII.email ]: 1, 'has space': 2, ok_key: 3 } } );
		await handleFreemiusWebhook( signedRequest( JSON.stringify( event ) ), freemiusEnv() );
		const entry = out.logs().find( ( c ) => c[ 0 ] === 'freemius_webhook' )?.[ 1 ] as {
			data_keys: string[];
		};
		expect( entry.data_keys ).toEqual( [ 'ok_key' ] );
		expect( out.text() ).not.toContain( PII.email );
	} );

	it( 'does not log anything from the body of a rejected request', async () => {
		const out = captureConsole();
		const body = JSON.stringify( makeEvent() );
		await handleFreemiusWebhook( signedRequest( body, signBody( body, 'nope' ) ), freemiusEnv() );
		const text = out.text();
		expect( text ).toContain( 'invalid_signature' );
		for ( const value of Object.values( PII ) ) {
			expect( text ).not.toContain( value );
		}
		expect( text ).not.toContain( 'license.activated' );
	} );
} );

describe( 'POST /webhooks/freemius: sandbox', () => {
	const sandboxEvent = () =>
		// is_live is a guessed (undocumented) marker, kept as shadow-mode evidence.
		makeEvent( {
			objects: {
				install: { id: '777', is_live: false },
				license: { id: '888', plan_id: '4321' },
			},
		} );

	it( 'collects candidate markers and recognises is_live=false', () => {
		const markers = collectSandboxMarkers( sandboxEvent() );
		expect( markers ).toEqual( { 'objects.install.is_live': false } );
		expect( looksLikeSandbox( markers ) ).toBe( true );
		expect( looksLikeSandbox( { 'objects.install.is_live': true } ) ).toBe( false );
		expect( looksLikeSandbox( { 'event.environment': 1 } ) ).toBe( true );
		expect( looksLikeSandbox( { 'event.environment': 0 } ) ).toBe( false );
		expect( looksLikeSandbox( { 'data.is_sandbox': true } ) ).toBe( true );
		expect( looksLikeSandbox( {} ) ).toBe( false );
	} );

	// The documented marker: environment 0 = production, 1 = sandbox, on License objects.
	const licenceEnvEvent = ( environment: number ) =>
		makeEvent( {
			objects: {
				install: { id: '777' },
				license: { id: '888', plan_id: '4321', environment },
			},
		} );

	it( 'ignores objects.license.environment=1 on production', async () => {
		const fetchMock = stubFreemiusApi();
		const out = captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( licenceEnvEvent( 1 ) ) ),
			freemiusEnv()
		);
		expect( res.status ).toBe( 200 );
		expect( await res.json() ).toEqual( { ok: true, ignored: 'sandbox' } );
		expect( fetchMock ).not.toHaveBeenCalled();
		const entry = out.logs().find( ( c ) => c[ 0 ] === 'freemius_webhook' )?.[ 1 ] as {
			sandbox_markers: Record< string, unknown >;
		};
		expect( entry.sandbox_markers ).toEqual( { 'objects.license.environment': 1 } );
	} );

	it( 'processes objects.license.environment=1 on the dev Worker', async () => {
		const fetchMock = stubFreemiusApi();
		captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( licenceEnvEvent( 1 ) ) ),
			freemiusEnv( { FREEMIUS_ACCEPT_SANDBOX: '1' } )
		);
		expect( await res.json() ).toEqual( { ok: true, mode: 'shadow' } );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'processes objects.license.environment=0 on production', async () => {
		const fetchMock = stubFreemiusApi();
		const out = captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( licenceEnvEvent( 0 ) ) ),
			freemiusEnv()
		);
		expect( await res.json() ).toEqual( { ok: true, mode: 'shadow' } );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		const entry = out.logs().find( ( c ) => c[ 0 ] === 'freemius_webhook' )?.[ 1 ] as {
			sandbox: boolean;
		};
		expect( entry.sandbox ).toBe( false );
	} );

	it( 'handles install.plan.changed and install.plan.downgraded', async () => {
		captureConsole();
		for ( const type of [ 'install.plan.changed', 'install.plan.downgraded' ] ) {
			const fetchMock = stubFreemiusApi();
			const res = await handleFreemiusWebhook(
				signedRequest( JSON.stringify( makeEvent( { type } ) ) ),
				freemiusEnv()
			);
			expect( await res.json() ).toEqual( { ok: true, mode: 'shadow' } );
			expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		}
	} );

	it( 'ignores a sandbox event on production (no FREEMIUS_ACCEPT_SANDBOX)', async () => {
		const fetchMock = stubFreemiusApi();
		const out = captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( sandboxEvent() ) ),
			freemiusEnv()
		);
		expect( res.status ).toBe( 200 );
		expect( await res.json() ).toEqual( { ok: true, ignored: 'sandbox' } );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( out.text() ).toContain( 'sandbox_ignored' );
	} );

	it( 'processes a sandbox event on the dev Worker (FREEMIUS_ACCEPT_SANDBOX=1)', async () => {
		const fetchMock = stubFreemiusApi();
		const out = captureConsole();
		const res = await handleFreemiusWebhook(
			signedRequest( JSON.stringify( sandboxEvent() ) ),
			freemiusEnv( { FREEMIUS_ACCEPT_SANDBOX: '1' } )
		);
		expect( res.status ).toBe( 200 );
		expect( await res.json() ).toEqual( { ok: true, mode: 'shadow' } );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		const entry = out.logs().find( ( c ) => c[ 0 ] === 'freemius_webhook' )?.[ 1 ] as {
			sandbox: boolean;
			sandbox_markers: Record< string, unknown >;
		};
		expect( entry.sandbox ).toBe( true );
		expect( entry.sandbox_markers ).toEqual( { 'objects.install.is_live': false } );
	} );
} );
