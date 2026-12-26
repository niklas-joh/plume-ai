/// <reference types="@cloudflare/workers-types" />

// The Worker never forces a tool call. Newer Claude models answer a forced tool
// choice with a 400, and nothing in Plume depends on one, so the plugin does not
// ask. An older plugin that still sends `tool_choice: 'any'`, and a leftover
// `force_tool_choice` or `tool_choice_models` entry in KV, must change nothing
// upstream.

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { makeCtx, readSse, sseResponse, sseText } from './helpers/stream';
import {
	FIXTURES,
	claudeJson,
	claudeSseMessages,
} from './fixtures/provider-usage';
import type { SiteRecord, ToolParam } from '../src/types';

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
 * Stub Claude and capture the body the Worker sent it.
 *
 * @return {{ sent: () => Record<string, unknown> }} Accessor for the captured body.
 */
function stubUpstream() {
	let captured: Record< string, unknown > | null = null;
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( _url: string, init: RequestInit ) => {
			captured = JSON.parse( init.body as string );
			return captured?.stream === true
				? sseResponse( sseText( claudeSseMessages( FIXTURES.plain ) ), {
						chunkBytes: 7,
						signal: init.signal,
				  } )
				: new Response(
						JSON.stringify( claudeJson( FIXTURES.plain ) ),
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
	stream?: boolean;
	kv?: Record< string, unknown >;
	tools?: ToolParam[] | typeof OMIT;
	toolChoice?: unknown;
}

async function send( {
	stream = false,
	kv,
	tools = [ TOOL ],
	toolChoice = 'any',
}: SendOptions = {} ) {
	vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
	const env = await makeSiteEnv( kv );
	const upstream = stubUpstream();
	const payload: Record< string, unknown > = {
		messages: [ { role: 'user', content: 'Improve this post' } ],
		provider: 'claude',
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

const LEFTOVER_KV = {
	force_tool_choice: true,
	tool_choice_models: [ 'claude-sonnet-4-6', 'claude-haiku-4-5-20251001' ],
};

describe( 'tool calls are never forced upstream', () => {
	describe.each( [ false, true ] )( 'stream: %s', ( stream ) => {
		it( 'an older plugin asking for tool_choice any, with the old KV switches on, sends no forcing field', async () => {
			const sent = await send( { stream, kv: LEFTOVER_KV } );
			expect( sent ).not.toHaveProperty( 'tool_choice' );
			// The tools themselves still go through.
			expect( sent ).toHaveProperty( 'tools' );
		} );

		it( 'Claude: no forcing field by default, with no KV config at all', async () => {
			const sent = await send( { stream } );
			expect( sent ).not.toHaveProperty( 'tool_choice' );
		} );

		it( 'Claude: a request that does not ask sends no forcing field either', async () => {
			const sent = await send( { stream, toolChoice: OMIT } );
			expect( sent ).not.toHaveProperty( 'tool_choice' );
		} );

	} );
} );
