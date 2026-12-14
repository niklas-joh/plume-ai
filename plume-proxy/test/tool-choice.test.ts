/// <reference types="@cloudflare/workers-types" />

// Forced tool choice on the managed route (#1132, part B). The plugin may ask
// for `tool_choice: 'any'`; the Worker passes it upstream only when the switch
// is on (it is on by default; KV `force_tool_choice: false` is the kill switch)
// and the served model is on the allow-list.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker, {
	DEFAULT_TOOL_CHOICE_MODELS,
	sanitiseForceToolChoice,
	sanitiseToolChoiceModels,
	withToolChoice,
} from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { makeCfg } from './helpers/model-config';
import { makeCtx, readSse, sseResponse } from './helpers/stream';
import {
	FIXTURES,
	nativeJson,
	nativeSse,
	type FixtureProvider,
} from './fixtures/provider-usage';
import type { ProxyRequest, SiteRecord, ToolParam } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN = 'abc123'.padEnd( 64, '0' );

const TOOL: ToolParam = {
	name: 'plan_update',
	description: 'Stage an update',
	parameters: { type: 'object', properties: {} },
};

const SERVED_MODEL: Record< FixtureProvider, string > = {
	claude: 'claude-sonnet-4-6',
	openai: 'gpt-6-luna',
	gemini: 'gemini-3.1-flash-lite',
};

async function makeSiteEnv( kvConfig?: Record< string, unknown > ) {
	const env = makeEnv();
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier: 'free',
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	if ( kvConfig ) {
		await env.USAGE_KV.put( 'config:models', JSON.stringify( kvConfig ) );
	}
	return env;
}

function request( body: Record< string, unknown > ) {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( body ),
	} );
}

/**
 * Stub the upstream provider and capture the body the Worker sent it.
 *
 * @param {FixtureProvider} provider Provider the stub answers as.
 * @return {{ sent: () => Record<string, unknown> }} Accessor for the captured body.
 */
function stubUpstream( provider: FixtureProvider ) {
	let captured: Record< string, unknown > | null = null;
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( url: string, init: RequestInit ) => {
			captured = JSON.parse( init.body as string );
			const streaming =
				captured?.stream === true ||
				String( url ).includes( ':streamGenerateContent' );
			return streaming
				? sseResponse( nativeSse( provider, FIXTURES.plain ), {
						chunkBytes: 7,
						signal: init.signal,
				  } )
				: new Response(
						JSON.stringify( nativeJson( provider, FIXTURES.plain ) ),
						{ status: 200 }
				  );
		} )
	);
	return {
		sent: () => {
			expect( captured ).not.toBeNull();
			return captured as Record< string, unknown >;
		},
	};
}

/** Marks a request field the plugin leaves out altogether. */
const OMIT = Symbol( 'omit' );

interface SendOptions {
	provider?: FixtureProvider;
	/** Provider the stub answers as; defaults to `provider`. */
	servedBy?: FixtureProvider;
	stream?: boolean;
	kv?: Record< string, unknown >;
	tools?: ToolParam[] | typeof OMIT;
	toolChoice?: unknown;
}

async function send( {
	provider = 'claude',
	servedBy,
	stream = false,
	kv,
	tools = [ TOOL ],
	toolChoice = 'any',
}: SendOptions = {} ) {
	vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
	const env = await makeSiteEnv( kv );
	const upstream = stubUpstream( servedBy ?? provider );
	const payload: Record< string, unknown > = {
		messages: [ { role: 'user', content: 'Improve this post' } ],
		provider,
		feature: 'chat',
	};
	if ( tools !== OMIT ) {
		payload.tools = tools;
	}
	if ( toolChoice !== OMIT ) {
		payload.tool_choice = toolChoice;
	}
	if ( stream ) {
		payload.stream = true;
	}
	const { ctx, flushWaitUntil } = makeCtx();
	const res = await worker.fetch( request( payload ), env, ctx );
	expect( res.status ).toBe( 200 );
	if ( stream ) {
		await readSse( res );
	} else {
		await res.json();
	}
	await flushWaitUntil();
	return upstream.sent();
}

const ON = { force_tool_choice: true };
const OFF = { force_tool_choice: false };

describe( 'forced tool choice upstream', () => {
	describe.each( [ false, true ] )( 'stream: %s', ( stream ) => {
		it( 'Claude: sent as { type: any } when the switch is on', async () => {
			const sent = await send( { stream, kv: ON } );
			expect( sent.tool_choice ).toEqual( { type: 'any' } );
		} );

		it( 'Claude: sent by default, with no KV config at all (nothing to switch on)', async () => {
			const sent = await send( { stream } );
			expect( sent.tool_choice ).toEqual( { type: 'any' } );
		} );

		it( 'Claude: sent by default when KV config exists but does not mention the switch', async () => {
			const sent = await send( { stream, kv: { enabled_providers: [ 'claude' ] } } );
			expect( sent.tool_choice ).toEqual( { type: 'any' } );
		} );

		it( 'is never sent when the switch is off, even if the plugin asks', async () => {
			for ( const provider of [ 'claude', 'openai', 'gemini' ] as const ) {
				const sent = await send( {
					provider,
					stream,
					kv: {
						...OFF,
						enabled_providers: [ 'claude', 'openai', 'gemini' ],
						tool_choice_models: [ SERVED_MODEL[ provider ] ],
					},
				} );
				expect( sent ).not.toHaveProperty( 'tool_choice' );
				expect( sent ).not.toHaveProperty( 'toolConfig' );
			}
		} );

		it( 'OpenAI: required, for a model on the allow-list', async () => {
			const sent = await send( {
				provider: 'openai',
				stream,
				kv: {
					...ON,
					enabled_providers: [ 'claude', 'openai' ],
					tool_choice_models: [ SERVED_MODEL.openai ],
				},
			} );
			expect( sent.tool_choice ).toBe( 'required' );
		} );

		it( 'Gemini: mode ANY, for a model on the allow-list', async () => {
			const sent = await send( {
				provider: 'gemini',
				stream,
				kv: {
					...ON,
					enabled_providers: [ 'claude', 'gemini' ],
					tool_choice_models: [ SERVED_MODEL.gemini ],
				},
			} );
			expect( sent.toolConfig ).toEqual( {
				functionCallingConfig: { mode: 'ANY' },
			} );
		} );

		it( 'OpenAI and Gemini stay off while they are not on the allow-list (default list is Claude only)', async () => {
			for ( const provider of [ 'openai', 'gemini' ] as const ) {
				const sent = await send( {
					provider,
					stream,
					kv: {
						...ON,
						enabled_providers: [ 'claude', 'openai', 'gemini' ],
					},
				} );
				expect( sent ).not.toHaveProperty( 'tool_choice' );
				expect( sent ).not.toHaveProperty( 'toolConfig' );
			}
		} );

		it( 'a substituted route (OpenAI disabled, served by Claude) follows the same rule', async () => {
			const off = await send( {
				provider: 'openai',
				servedBy: 'claude',
				stream,
				kv: OFF,
			} );
			expect( off ).not.toHaveProperty( 'tool_choice' );

			const on = await send( {
				provider: 'openai',
				servedBy: 'claude',
				stream,
				kv: ON,
			} );
			expect( on.tool_choice ).toEqual( { type: 'any' } );
		} );

		it( 'is not sent without tools', async () => {
			const sent = await send( { stream, kv: ON, tools: OMIT } );
			expect( sent ).not.toHaveProperty( 'tool_choice' );
			const empty = await send( { stream, kv: ON, tools: [] } );
			expect( empty ).not.toHaveProperty( 'tool_choice' );
		} );

		it.each( [ 'auto', 'tool', 'required', true, 1, { type: 'any' }, null ] )(
			'only exactly "any" counts: %j is dropped',
			async ( value ) => {
				const sent = await send( { stream, kv: ON, toolChoice: value } );
				expect( sent ).not.toHaveProperty( 'tool_choice' );
			}
		);

		it( 'is not sent when the plugin does not ask', async () => {
			const sent = await send( {
				stream,
				kv: ON,
				toolChoice: OMIT,
			} );
			expect( sent ).not.toHaveProperty( 'tool_choice' );
		} );
	} );

	it.each( [ false, 'false', 'true', 0, 1, 'yes', null, {} ] )(
		'only an absent key or exactly true leaves it on: %j turns it off',
		async ( value ) => {
			const sent = await send( { kv: { force_tool_choice: value } } );
			expect( sent ).not.toHaveProperty( 'tool_choice' );
		}
	);

	it.each( [ '{not json', '{"force_tool_choice": false,}', 'null', '"x"' ] )(
		'a KV entry that cannot be read fails closed and turns it off: %s',
		async ( raw ) => {
			vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
			const env = await makeSiteEnv();
			await env.USAGE_KV.put( 'config:models', raw );
			const upstream = stubUpstream( 'claude' );
			const res = await worker.fetch(
				request( {
					messages: [ { role: 'user', content: 'Improve this post' } ],
					provider: 'claude',
					feature: 'chat',
					tools: [ TOOL ],
					tool_choice: 'any',
				} ),
				env,
				makeCtx().ctx
			);
			expect( res.status ).toBe( 200 );
			expect( upstream.sent() ).not.toHaveProperty( 'tool_choice' );
		}
	);

	it( 'a model that is not on the KV allow-list gets no forced choice', async () => {
		const sent = await send( {
			kv: { ...ON, tool_choice_models: [ 'claude-haiku-4-5-20251001' ] },
		} );
		expect( sent ).not.toHaveProperty( 'tool_choice' );
	} );

	it( 'a KV allow-list of the wrong type falls back to the compiled default', async () => {
		const sent = await send( {
			kv: { ...ON, tool_choice_models: 'claude-sonnet-4-6' },
		} );
		expect( sent.tool_choice ).toEqual( { type: 'any' } );
	} );
} );

describe( 'sanitiseForceToolChoice', () => {
	it( 'is on when the key is absent or exactly true', () => {
		expect( sanitiseForceToolChoice( undefined ) ).toBe( true );
		expect( sanitiseForceToolChoice( true ) ).toBe( true );
	} );

	it( 'is off for false and for anything that is not a boolean', () => {
		for ( const value of [ false, 'false', 'true', 0, 1, null, {}, [] ] ) {
			expect( sanitiseForceToolChoice( value ) ).toBe( false );
		}
	} );
} );

describe( 'sanitiseToolChoiceModels', () => {
	it( 'gives the compiled default for anything but an array', () => {
		for ( const value of [ undefined, null, 'x', 1, {} ] ) {
			expect( sanitiseToolChoiceModels( value ) ).toEqual( [
				...DEFAULT_TOOL_CHOICE_MODELS,
			] );
		}
	} );

	it( 'keeps only non-empty strings of an array, and an empty array allows nothing', () => {
		expect( sanitiseToolChoiceModels( [ 'a', '', 3, null, 'b' ] ) ).toEqual( [
			'a',
			'b',
		] );
		expect( sanitiseToolChoiceModels( [] ) ).toEqual( [] );
	} );

	it( 'compiled default is the two Claude models own-key sites already force', () => {
		expect( [ ...DEFAULT_TOOL_CHOICE_MODELS ] ).toEqual( [
			'claude-haiku-4-5-20251001',
			'claude-sonnet-4-6',
		] );
	} );
} );

describe( 'withToolChoice', () => {
	const base: ProxyRequest = {
		messages: [ { role: 'user', content: 'Hi' } ],
		feature: 'chat',
		tools: [ TOOL ],
		tool_choice: 'any',
	};
	const on = makeCfg();
	const off = { ...makeCfg(), forceToolChoice: false };

	it( 'keeps the field only when every condition holds', () => {
		expect( withToolChoice( base, on, 'claude-sonnet-4-6' ).tool_choice ).toBe(
			'any'
		);
		expect( withToolChoice( base, off, 'claude-sonnet-4-6' ) ).not.toHaveProperty(
			'tool_choice'
		);
		expect( withToolChoice( base, on, 'gpt-6-luna' ) ).not.toHaveProperty(
			'tool_choice'
		);
		expect(
			withToolChoice( { ...base, tools: [] }, on, 'claude-sonnet-4-6' )
		).not.toHaveProperty( 'tool_choice' );
	} );

	it( 'does not change the request it was given', () => {
		const copy = JSON.parse( JSON.stringify( base ) );
		withToolChoice( base, off, 'claude-sonnet-4-6' );
		withToolChoice( base, on, 'claude-sonnet-4-6' );
		expect( base ).toEqual( copy );
	} );
} );
