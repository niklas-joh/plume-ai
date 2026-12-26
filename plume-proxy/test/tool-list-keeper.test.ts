/// <reference types="@cloudflare/workers-types" />

// Keeping the chat tool list ready at Anthropic: which calls store it for an hour, what the
// keeper sends to renew it, and the limits on what that may use.

import { readFileSync } from 'node:fs';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import worker from '../src/index';
import {
	MAX_TRACKED,
	MAX_WRITES_PER_DAY,
	RENEW_FOR_MS,
	RETRY_MS,
	TOUCH_EVERY_MS,
	ToolListKeeper,
	UNUSED_MS,
} from '../src/toolListKeeper';
import { makeEnv } from './helpers/kv-mock';
import { makeSqlStorage } from './helpers/sql-storage';
import { makeCtx, sseResponse, sseText } from './helpers/stream';
import { FIXTURES, claudeJson, claudeSseMessages } from './fixtures/provider-usage';
import type { Env, SiteRecord, ToolParam } from '../src/types';

const TOKEN = 'abc123'.padEnd( 64, '0' );
const NOW = Date.UTC( 2026, 11, 10, 9, 0, 0 );

beforeEach( () => {
	vi.useFakeTimers( { now: NOW, toFake: [ 'Date' ] } );
	vi.spyOn( console, 'log' ).mockImplementation( () => undefined );
	vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
	vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
} );

afterEach( () => {
	vi.useRealTimers();
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

function tool( name: string, description = 'Do it' ): ToolParam {
	return { name, description, parameters: { type: 'object', properties: {} } };
}

interface ChatOptions {
	stream?: boolean;
	tools?: ToolParam[];
	model?: string;
	feature?: string;
	config?: string;
	seen?: ( touch: string ) => Promise< void >;
}

/** One chat call through the Worker. Returns what went upstream and what the keeper heard. */
async function chat( options: ChatOptions = {} ) {
	const { stream = true, tools = [ tool( 'plan_post' ) ], feature = 'chat' } = options;
	const touches: string[] = [];
	const env = makeEnv( {
		TOOL_LIST_KEEPER: {
			idFromName: ( name: string ) => name,
			get: () => ( {
				seen:
					options.seen ??
					( async ( touch: string ) => {
						touches.push( touch );
					} ),
			} ),
		} as unknown as Env[ 'TOOL_LIST_KEEPER' ],
	} );
	const record: SiteRecord = { site_url: 'https://example.com', tier: 'free', created_at: Date.now() };
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	if ( options.config !== undefined ) {
		await env.USAGE_KV.put( 'config:models', options.config );
	}
	let sent: Record< string, any > = {};
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( _url: string, init: RequestInit ) => {
			sent = JSON.parse( init.body as string );
			return sent.stream
				? sseResponse( sseText( claudeSseMessages( FIXTURES.plain ) ) )
				: new Response( JSON.stringify( claudeJson( FIXTURES.plain ) ), { status: 200 } );
		} )
	);
	const { ctx, flushWaitUntil } = makeCtx();
	const res = await worker.fetch(
		new Request( 'https://worker.example.com/v1/chat', {
			method: 'POST',
			headers: { Authorization: `Bearer ${ TOKEN }`, 'Content-Type': 'application/json' },
			body: JSON.stringify( {
				messages: [ { role: 'user', content: 'hi' } ],
				system: 'This site is about bread.',
				provider: 'claude',
				feature,
				tools,
				...( stream ? { stream: true } : {} ),
				...( options.model ? { model: options.model } : {} ),
			} ),
		} ),
		env,
		ctx
	);
	const text = await res.text();
	await flushWaitUntil();
	const marker = sent.tools?.[ sent.tools.length - 1 ]?.cache_control;
	return { status: res.status, text, sent, marker, touches };
}

describe( 'which chat calls keep their tool list ready', () => {
	it( 'stores a streamed list for an hour and reports a touch with nothing from the site', async () => {
		const { marker, sent, touches } = await chat( { tools: [ tool( 'plan_post', 'first' ) ] } );
		expect( marker ).toEqual( { type: 'ephemeral', ttl: '1h' } );
		expect( touches ).toHaveLength( 1 );
		expect( JSON.parse( touches[ 0 ] ) ).toEqual( {
			model: sent.model,
			max_tokens: 0,
			messages: [ { role: 'user', content: 'hi' } ],
			tools: sent.tools,
			thinking: sent.thinking,
			...( sent.output_config ? { output_config: sent.output_config } : {} ),
		} );
		expect( touches[ 0 ] ).not.toContain( 'bread' );
	} );

	it( 'reports the same list once in ten minutes', async () => {
		const tools = [ tool( 'plan_post', 'second' ) ];
		expect( ( await chat( { tools } ) ).touches ).toHaveLength( 1 );
		expect( ( await chat( { tools } ) ).touches ).toHaveLength( 0 );
		vi.advanceTimersByTime( 10 * 60_000 );
		expect( ( await chat( { tools } ) ).touches ).toHaveLength( 1 );
	} );

	it.each< [ string, ChatOptions ] >( [
		[ 'a JSON call', { stream: false } ],
		[ 'a cheaper model', { model: 'claude-haiku-5-5' } ],
		[ 'a tool Plume does not have', { tools: [ tool( 'plan_post' ), tool( 'other_tool' ) ] } ],
		[ 'a very large list', { tools: [ tool( 'plan_post', 'x'.repeat( 17_000 ) ) ] } ],
		[ 'the switch off', { config: '{"keep_tools_ready":false}' } ],
		[ 'a switch that cannot be read', { config: '{not json' } ],
	] )( 'leaves five minutes and reports nothing for %s', async ( _label, options ) => {
		const { status, marker, touches } = await chat( options );
		expect( status ).toBe( 200 );
		expect( marker ).toEqual( { type: 'ephemeral' } );
		expect( touches ).toHaveLength( 0 );
	} );

	it( 'keeps nothing for a feature other than chat, even on the chat model', async () => {
		const { status, sent, marker, touches } = await chat( { feature: 'generator', tools: [ tool( 'plan_post', 'generator' ) ] } );
		expect( status ).toBe( 200 );
		expect( sent.model ).toBe( ( await chat( { tools: [ tool( 'plan_post', 'fourth' ) ] } ) ).sent.model );
		expect( marker?.ttl ).toBeUndefined();
		expect( touches ).toHaveLength( 0 );
	} );

	it( 'does not change the reply when the keeper fails', async () => {
		const seen = async () => {
			throw new Error( 'unavailable' );
		};
		const { status, text } = await chat( { tools: [ tool( 'plan_post', 'third' ) ], seen } );
		expect( status ).toBe( 200 );
		expect( text ).toContain( 'event: done' );
	} );
} );

/** The real keeper over in-memory SQLite, with its alarm held in a variable. */
function makeKeeper( env: Env = makeEnv() ) {
	let alarmAt: number | null = null;
	const storage = {
		sql: makeSqlStorage(),
		getAlarm: async () => alarmAt,
		setAlarm: async ( at: number ) => {
			alarmAt = at;
		},
	};
	const keeper = new ToolListKeeper( { storage } as unknown as DurableObjectState, env );
	return {
		keeper,
		env,
		saved: () => storage.sql.exec( 'SELECT touch FROM lists' ).toArray().map( ( row ) => row.touch ),
		alarmAt: () => alarmAt,
		/** Move the clock on to the alarm (never back) and fire it, as the runtime would. */
		async ring() {
			vi.setSystemTime( Math.max( Date.now(), alarmAt as number ) );
			alarmAt = null;
			await keeper.alarm();
		},
	};
}

/** Answer every touch with `status`, reading or writing `tokens`. Returns the bodies sent. */
function stubAnthropic( answer: () => { status?: number; read?: number; written?: number } = () => ( { read: 2800 } ) ) {
	const bodies: string[] = [];
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( _url: string, init: RequestInit ) => {
			bodies.push( init.body as string );
			const { status = 200, read = 0, written = 0 } = answer();
			return new Response(
				JSON.stringify( { usage: { input_tokens: 80, cache_read_input_tokens: read, cache_creation_input_tokens: written } } ),
				{ status }
			);
		} )
	);
	return bodies;
}

const list = ( word: string ) => JSON.stringify( { model: 'a-model', max_tokens: 0, tools: [ { name: word } ] } );

describe( 'the keeper', () => {
	it( 'renews a list 50 minutes after first hearing of it, then every 50 minutes', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		expect( k.alarmAt() ).toBe( NOW + TOUCH_EVERY_MS );
		await k.ring();
		expect( bodies ).toEqual( [ list( 'one' ) ] );
		expect( k.alarmAt() ).toBe( NOW + 2 * TOUCH_EVERY_MS );
	} );

	it( 'stops renewing three hours after the last chat', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		while ( k.alarmAt() !== null ) {
			await k.ring();
		}
		expect( bodies ).toHaveLength( 3 );
		expect( Date.now() ).toBeLessThan( NOW + RENEW_FOR_MS + TOUCH_EVERY_MS );
	} );

	it( 'does not store again a list whose hour has already passed', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		vi.advanceTimersByTime( 61 * 60_000 );
		await k.ring();
		expect( bodies ).toHaveLength( 0 );
		expect( k.alarmAt() ).toBeNull();
	} );

	it( 'forgets a list no chat has used for three days', async () => {
		stubAnthropic();
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		vi.advanceTimersByTime( UNUSED_MS );
		await k.keeper.seen( list( 'two' ) );
		await k.ring();
		expect( k.saved() ).toEqual( [ list( 'two' ) ] );
	} );

	it( 'renews the list in use, not a quiet one that was heard more often', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		for ( const word of [ 'one', 'one', 'two', 'two' ] ) {
			await k.keeper.seen( list( word ) );
		}
		vi.advanceTimersByTime( 4 * 60 * 60_000 );
		await k.keeper.seen( list( 'three' ) );
		await k.ring();
		await k.ring();
		expect( bodies ).toEqual( [ list( 'three' ) ] );
	} );

	it( 'sends no touch while chats keep using the list', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		vi.advanceTimersByTime( 30 * 60_000 );
		await k.keeper.seen( list( 'one' ) );
		await k.ring();
		expect( bodies ).toHaveLength( 0 );
		expect( k.alarmAt() ).toBe( NOW + 30 * 60_000 + TOUCH_EVERY_MS );
	} );

	it( 'keeps touching a list heard often when newer ones are heard once', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		for ( const word of [ 'one', 'one', 'one', 'two', 'three' ] ) {
			await k.keeper.seen( list( word ) );
			vi.advanceTimersByTime( 1_000 );
		}
		await k.ring();
		await k.ring();
		expect( new Set( bodies ) ).toEqual( new Set( [ list( 'one' ), list( 'three' ) ] ) );
	} );

	it( 'lets a newly released list earn its place when many others are remembered', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		const older = Array.from( { length: MAX_TRACKED }, ( _, i ) => `old-${ i }` );
		for ( const word of [ ...older, ...older, 'new', 'new' ] ) {
			await k.keeper.seen( list( word ) );
			vi.advanceTimersByTime( 1_000 );
		}
		await k.ring();
		await k.ring();
		expect( bodies ).toContain( list( 'new' ) );
		expect( new Set( bodies ).size ).toBe( 2 );
	} );

	it( 'touches two lists at most, the most recent when heard equally often', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		for ( const word of [ 'one', 'two', 'three' ] ) {
			await k.keeper.seen( list( word ) );
			vi.advanceTimersByTime( 1_000 );
		}
		await k.ring();
		await k.ring();
		expect( new Set( bodies ) ).toEqual( new Set( [ list( 'two' ), list( 'three' ) ] ) );
	} );

	it( 'stops touching for the day after three touches that stored the list again', async () => {
		const bodies = stubAnthropic( () => ( { written: 2800 } ) );
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		for ( let i = 0; i <= MAX_WRITES_PER_DAY; i++ ) {
			await k.ring();
			await k.keeper.seen( list( 'one' ) );
		}
		expect( bodies ).toHaveLength( MAX_WRITES_PER_DAY );
		expect( k.alarmAt() ).toBe( Date.UTC( 2026, 11, 11 ) );
		vi.setSystemTime( Date.UTC( 2026, 11, 11 ) );
		await k.keeper.seen( list( 'one' ) );
		await k.ring();
		await k.ring();
		expect( bodies ).toHaveLength( MAX_WRITES_PER_DAY + 1 );
	} );

	it( 'stops touching for the month once the budget is used', async () => {
		// 2,000,000 tokens read is 100,000 units, over half the budget.
		const bodies = stubAnthropic( () => ( { read: 2_000_000 } ) );
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		await k.ring();
		await k.ring();
		await k.ring();
		expect( bodies ).toHaveLength( 2 );
		vi.setSystemTime( Date.UTC( 2027, 0, 1 ) );
		await k.keeper.seen( list( 'two' ) );
		await k.ring(); // The alarm still set from December: the new list is not due yet.
		await k.ring();
		expect( bodies[ 2 ] ).toBe( list( 'two' ) );
	} );

	it.each( [ 429, 500, 529, 401 ] )( 'tries again after five minutes when the touch gets a %i', async ( status ) => {
		stubAnthropic( () => ( { status } ) );
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		await k.ring();
		expect( k.alarmAt() ).toBe( NOW + TOUCH_EVERY_MS + RETRY_MS );
	} );

	it( 'drops a list Anthropic refuses', async () => {
		const bodies = stubAnthropic( () => ( { status: 400 } ) );
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		await k.ring();
		expect( bodies ).toHaveLength( 1 );
		expect( k.alarmAt() ).toBeNull();
	} );

	it( 'sends nothing once the switch is off', async () => {
		const bodies = stubAnthropic();
		const k = makeKeeper();
		await k.keeper.seen( list( 'one' ) );
		await k.env.USAGE_KV.put( 'config:models', '{"keep_tools_ready":false}' );
		await k.ring();
		expect( bodies ).toHaveLength( 0 );
		expect( k.alarmAt() ).toBeNull();
	} );
} );

describe( 'the keeper is declared for deployment', () => {
	it( 'has its binding and migration in both environments', () => {
		const toml = readFileSync( new URL( '../wrangler.toml', import.meta.url ), 'utf8' );
		for ( const scope of [ '', 'env\\.dev\\.' ] ) {
			expect( toml ).toMatch(
				new RegExp( `\\[\\[${ scope }durable_objects\\.bindings\\]\\]\\s+name = "TOOL_LIST_KEEPER"\\s+class_name = "ToolListKeeper"` )
			);
			expect( toml ).toMatch(
				new RegExp( `\\[\\[${ scope }migrations\\]\\]\\s+tag = "v4"\\s+new_sqlite_classes = \\["ToolListKeeper"\\]` )
			);
		}
	} );
} );
