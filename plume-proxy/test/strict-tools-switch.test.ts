/// <reference types="@cloudflare/workers-types" />

// Strict tool definitions on the managed Claude route, end to end through the
// Worker: on by default, KV `strict_tools: false` is the kill switch, and an
// unreadable `config:models` entry fails closed.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { makeCtx } from './helpers/stream';
import { FIXTURES, claudeJson } from './fixtures/provider-usage';
import type { SiteRecord, ToolParam } from '../src/types';

afterEach( () => {
	vi.useRealTimers();
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'abc123'.padEnd( 64, '0' );

const TOOL: ToolParam = {
	name: 'plan_post',
	description: 'Stage a post',
	parameters: {
		type: 'object',
		properties: {
			title: { type: 'string' },
			count: { type: 'integer', minimum: 1, maximum: 20 },
		},
		required: [ 'title' ],
	},
};

async function sentTool( rawConfig?: string, clientStrict?: boolean, env = makeEnv() ) {
	vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier: 'free',
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	if ( rawConfig !== undefined ) {
		await env.USAGE_KV.put( 'config:models', rawConfig );
	}
	let captured: Record< string, unknown > | null = null;
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( _url: string, init: RequestInit ) => {
			captured = JSON.parse( init.body as string );
			return new Response(
				JSON.stringify( claudeJson( FIXTURES.plain ) ),
				{ status: 200 }
			);
		} )
	);
	const res = await worker.fetch(
		new Request( 'https://worker.example.com/v1/chat', {
			method: 'POST',
			headers: {
				Authorization: `Bearer ${ TOKEN }`,
				'Content-Type': 'application/json',
			},
			body: JSON.stringify( {
				messages: [ { role: 'user', content: 'Write a post' } ],
				provider: 'claude',
				feature: 'chat',
				tools: [
					clientStrict === undefined
						? TOOL
						: { ...TOOL, strict: clientStrict },
				],
			} ),
		} ),
		env,
		makeCtx().ctx
	);
	expect( res.status ).toBe( 200 );
	await res.json();
	return (
		( captured as unknown as { tools: Array< Record< string, any > > } )
			.tools[ 0 ]
	);
}

describe( 'strict_tools switch through the Worker', () => {
	it( 'is on by default, with the schema closed and the range keywords stripped', async () => {
		const tool = await sentTool();
		expect( tool.strict ).toBe( true );
		expect( tool.input_schema.additionalProperties ).toBe( false );
		expect( tool.input_schema.properties.count ).toEqual( { type: 'integer' } );
	} );

	it( 'stays on with an empty config entry and with strict_tools: true', async () => {
		expect( ( await sentTool( '{}' ) ).strict ).toBe( true );
		expect( ( await sentTool( '{"strict_tools":true}' ) ).strict ).toBe( true );
	} );

	it.each( [ false, 'false', 'true', 0, 1, null ] )(
		'only an absent key or exactly true leaves it on: %j turns it off',
		async ( value ) => {
			const tool = await sentTool( JSON.stringify( { strict_tools: value } ) );
			expect( tool ).not.toHaveProperty( 'strict' );
			expect( tool.input_schema.properties.count.maximum ).toBe( 20 );
		}
	);

	it.each( [ '{not json', 'null', '"x"' ] )(
		'a KV entry that cannot be read fails closed: %s',
		async ( raw ) => {
			expect( await sentTool( raw ) ).not.toHaveProperty( 'strict' );
		}
	);

	it( 'applies the kill switch 30 seconds after it is set', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		const env = makeEnv();
		expect( ( await sentTool( '{}', undefined, env ) ).strict ).toBe( true );
		const off = '{"strict_tools":false}';
		expect( ( await sentTool( off, undefined, env ) ).strict ).toBe( true );
		vi.advanceTimersByTime( 30_000 );
		expect( await sentTool( off, undefined, env ) ).not.toHaveProperty( 'strict' );
	} );

	it( 'does not keep a broken entry: a repaired one counts at once', async () => {
		const env = makeEnv();
		expect( await sentTool( '{not json', undefined, env ) ).not.toHaveProperty( 'strict' );
		expect( ( await sentTool( '{}', undefined, env ) ).strict ).toBe( true );
	} );

	it( 'a client cannot switch it off for itself by accident or on by force', async () => {
		expect( ( await sentTool( undefined, false ) ).strict ).toBe( true );
		expect(
			await sentTool( '{"strict_tools":false}', true )
		).not.toHaveProperty( 'strict' );
	} );
} );
