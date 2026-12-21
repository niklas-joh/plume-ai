/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { handleFreemiusWebhook } from '../src/freemius/webhook';
import { MAX_INDEXED_INSTALLS, MAX_INSTALLS_PER_EVENT } from '../src/freemius/link';
import {
	ALARM_BATCH,
	FAST_ATTEMPTS,
	MAX_QUEUED_PER_LICENCE,
	MAX_ROW_AGE_MS,
	NEXT_BATCH_MS,
	PARKED_RETRY_MS,
} from '../src/freemius/reconcileQueue';
import { makeEnv } from './helpers/kv-mock';
import { makeReconcileQueueMock, type ReconcileQueueMock } from './helpers/reconcile-queue-mock';
import { signBody } from './helpers/sign';
import type { Env, SiteRecord } from '../src/types';

const PRODUCT_ID = '47394';
const SECRET = 'sk_test_freemius_secret';
const NOW = Date.parse( '2026-12-07T12:00:00Z' );
const LICENCE = '888';
const QUEUE = LICENCE;

type Json = Record< string, unknown >;

interface World {
	env: Env;
	queue: ReconcileQueueMock;
	/** What Freemius says, by id. A number is an HTTP status to answer with. */
	installs: Record< string, Json | number >;
	licences: Record< string, Json | number >;
	tokens: string[];
	pushes: string[];
	/** Make every tier push answer this status. */
	pushStatus: { value: number };
	fetchMock: ReturnType< typeof vi.fn >;
}

const token = ( n: number ): string => n.toString( 16 ).padStart( 64, '0' );
const installId = ( n: number ): string => String( 1000 + n );
const siteUrl = ( n: number ): string => `https://site-${ n }.example.net`;

function installJson( id: string, url: string ): Json {
	return { id, plugin_id: PRODUCT_ID, url, license_id: LICENCE, is_active: true, is_uninstalled: false };
}

function licenceJson( over: Json = {} ): Json {
	return { id: LICENCE, plugin_id: PRODUCT_ID, plan_id: '83414', is_cancelled: false, environment: 0, expiration: '2027-06-01 00:00:00', ...over };
}

function event( type: string, over: Json = {} ): Json {
	return {
		id: '9876543',
		type,
		plugin_id: Number( PRODUCT_ID ),
		data: { license_id: LICENCE },
		objects: { license: { id: LICENCE, environment: 0 } },
		...over,
	};
}

async function send( world: World, body: Json, sign = true ): Promise< { status: number; json: Json } > {
	const text = JSON.stringify( body );
	const waits: Array< Promise< unknown > > = [];
	const res = await handleFreemiusWebhook(
		new Request( 'https://worker.example.com/webhooks/freemius', {
			method: 'POST',
			headers: { 'X-Signature': signBody( text, sign ? SECRET : 'wrong' ) },
			body: text,
		} ),
		world.env,
		{ waitUntil: ( p: Promise< unknown > ) => waits.push( p ) } as unknown as ExecutionContext
	);
	await Promise.all( waits );
	return { status: res.status, json: ( await res.json() ) as Json };
}

async function readSite( world: World, n: number ): Promise< SiteRecord > {
	return ( await world.env.USAGE_KV.get( `site:${ world.tokens[ n ] }`, 'json' ) ) as SiteRecord;
}

async function tiers( world: World ): Promise< string[] > {
	return Promise.all( world.tokens.map( async ( _t, n ) => ( await readSite( world, n ) ).tier ) );
}

/** `count` sites linked through the real route, so claims and the licence index are the real ones. */
async function makeWorld( count: number, withQueue = true, options: { secretUnderOwnKey?: boolean } = {} ): Promise< World > {
	vi.useFakeTimers( { now: NOW, toFake: [ 'Date' ] } );
	const queue = makeReconcileQueueMock();
	const env = makeEnv( {
		FREEMIUS_PRODUCT_ID: PRODUCT_ID,
		FREEMIUS_SECRET_KEY: SECRET,
		FREEMIUS_API_TOKEN: 'fs-api-token-test',
		FREEMIUS_LINK_ENABLED: '1',
		FREEMIUS_MODE: 'link',
		...( withQueue ? { LICENCE_RECONCILE: queue.namespace } : {} ),
	} );
	queue.setEnv( env );
	const world: World = {
		env,
		queue,
		installs: {},
		licences: { [ LICENCE ]: licenceJson() },
		tokens: [],
		pushes: [],
		pushStatus: { value: 200 },
		fetchMock: vi.fn(),
	};
	world.fetchMock.mockImplementation( async ( url: string ) => {
		const text = String( url );
		if ( text.includes( '/wp-json/plume/v1/tier-update' ) ) {
			world.pushes.push( text );
			return new Response( '{}', { status: world.pushStatus.value } );
		}
		const match = /\/(installs|licenses)\/(\d+)/.exec( text );
		const spec = match ? ( match[ 1 ] === 'installs' ? world.installs : world.licences )[ match[ 2 ] ] : undefined;
		if ( spec === undefined ) {
			return new Response( '{}', { status: 404 } );
		}
		return typeof spec === 'number' ? new Response( '{}', { status: spec } ) : new Response( JSON.stringify( spec ), { status: 200 } );
	} );
	vi.stubGlobal( 'fetch', world.fetchMock );

	for ( let n = 0; n < count; n++ ) {
		world.tokens.push( token( n ) );
		world.installs[ installId( n ) ] = installJson( installId( n ), siteUrl( n ) );
		const record: SiteRecord = { site_url: siteUrl( n ), tier: 'free', created_at: 1 };
		if ( options.secretUnderOwnKey ) {
			await env.USAGE_KV.put( `tier_secret:${ token( n ) }`, 's'.repeat( 32 ) );
		} else {
			record.tier_sync_secret = 's'.repeat( 32 );
		}
		await env.USAGE_KV.put( `site:${ token( n ) }`, JSON.stringify( record ) );
		const res = await worker.fetch(
			new Request( 'https://worker.example.com/v1/licence/link', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${ token( n ) }` },
				body: JSON.stringify( { install_id: installId( n ) } ),
			} ),
			env,
			{ waitUntil: vi.fn() } as unknown as ExecutionContext
		);
		expect( ( await res.json() ) as Json ).toEqual( { linked: true, tier: 'pro_managed' } );
	}
	world.pushes.length = 0;
	world.fetchMock.mockClear();
	return world;
}

/** Fire alarms (moving the clock to each) until none is set. Returns how many ran. */
async function drain( world: World, limit = 200 ): Promise< number > {
	let runs = 0;
	while ( world.queue.alarmAt( QUEUE ) !== null && runs < limit ) {
		vi.setSystemTime( Math.max( Date.now(), world.queue.alarmAt( QUEUE ) as number ) );
		await world.queue.runAlarm( QUEUE );
		runs++;
	}
	return runs;
}

/** KV calls plus fetch calls: what Cloudflare counts as subrequests. */
function countSubrequests( world: World ): () => number {
	let kv = 0;
	for ( const method of [ 'get', 'put', 'delete', 'getWithMetadata', 'list' ] as const ) {
		const original = ( world.env.USAGE_KV[ method ] as ( ...a: unknown[] ) => unknown ).bind( world.env.USAGE_KV );
		vi.spyOn( world.env.USAGE_KV, method as 'get' ).mockImplementation( ( ( ...args: unknown[] ) => {
			kv++;
			return original( ...args );
		} ) as never );
	}
	const before = world.fetchMock.mock.calls.length;
	return () => kv + ( world.fetchMock.mock.calls.length - before );
}

const cancelAll = ( world: World ): Json => {
	world.licences[ LICENCE ] = licenceJson( { is_cancelled: true } );
	return event( 'license.cancelled' );
};

afterEach( () => {
	vi.useRealTimers();
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

describe( 'licence reconcile queue', () => {
	it( 'lowers all 20 sites of a cancelled licence: 3 inline, 17 through the queue', async () => {
		const world = await makeWorld( 20 );
		const { status, json } = await send( world, cancelAll( world ) );

		expect( status ).toBe( 200 );
		expect( json ).toMatchObject( { lowered: MAX_INSTALLS_PER_EVENT, queued: 17 } );
		expect( world.queue.alarmAt( QUEUE ) ).toBe( NOW + NEXT_BATCH_MS );

		const runs = await drain( world );

		expect( runs ).toBeLessThanOrEqual( 6 );
		expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'free' ] ) );
		expect( world.pushes ).toHaveLength( 20 );
		expect( await world.queue.pendingCount( QUEUE ) ).toBe( 0 );
		expect( world.queue.alarmAt( QUEUE ) ).toBeNull();
	} );

	it( 'raises all 20 sites again when the licence is reinstated', async () => {
		const world = await makeWorld( 20 );
		await send( world, cancelAll( world ) );
		await drain( world );
		world.pushes.length = 0;

		world.licences[ LICENCE ] = licenceJson();
		await send( world, event( 'license.updated' ) );
		await drain( world );

		expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'pro_managed' ] ) );
		expect( world.pushes ).toHaveLength( 20 );
	} );

	it.each( [
		[ 'in the site record', false ],
		[ 'under its own key', true ],
	] )( 'stays within 45 subrequests per invocation in the worst case, secret %s', async ( _name, secretUnderOwnKey ) => {
		const world = await makeWorld( 20, true, { secretUnderOwnKey } );
		// Every push fails with a 500 (3 attempts each); the backoff waits are skipped.
		world.pushStatus.value = 500;
		vi.stubGlobal( 'setTimeout', ( fn: () => void ) => {
			fn();
			return 0;
		} );
		const used = countSubrequests( world );

		await send( world, cancelAll( world ) );
		const inline = used();
		expect( inline ).toBeLessThanOrEqual( 45 );

		let previous = inline;
		let worstAlarm = 0;
		while ( world.queue.alarmAt( QUEUE ) !== null ) {
			vi.setSystemTime( Math.max( Date.now(), world.queue.alarmAt( QUEUE ) as number ) );
			await world.queue.runAlarm( QUEUE );
			worstAlarm = Math.max( worstAlarm, used() - previous );
			previous = used();
		}
		expect( worstAlarm ).toBeGreaterThan( 0 );
		expect( worstAlarm ).toBeLessThanOrEqual( 45 );
		expect( await tiers( world ) ).not.toContain( 'pro_managed' );
		// Every site is told, three attempts each.
		expect( new Set( world.pushes ).size ).toBe( 20 );
	} );

	describe( 'failures', () => {
		it( 'inline: a Freemius failure answers 502, the id is not queued, and the retried event finishes it', async () => {
			const world = await makeWorld( 6 );
			const body = cancelAll( world );
			// Newest first, so the second inline install is number 4.
			world.installs[ installId( 4 ) ] = 500;
			vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );

			const first = await send( world, body );
			expect( first.status ).toBe( 502 );
			expect( await world.queue.object( QUEUE ).pendingCount() ).toBe( 3 );
			expect( world.queue.enqueueCalls[ 0 ].ids ).not.toContain( installId( 4 ) );
			expect( ( await readSite( world, 4 ) ).tier ).toBe( 'pro_managed' );

			world.installs[ installId( 4 ) ] = installJson( installId( 4 ), siteUrl( 4 ) );
			const retry = await send( world, body );
			expect( retry.status ).toBe( 200 );
			await drain( world );
			expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'free' ] ) );
		} );

		it( 'queue: a failing row keeps attempts, backs off 60 s and finishes once Freemius recovers', async () => {
			const world = await makeWorld( 9 );
			vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
			world.installs[ installId( 0 ) ] = 500;
			await send( world, cancelAll( world ) );

			vi.setSystemTime( NOW + NEXT_BATCH_MS );
			await world.queue.runAlarm( QUEUE );
			await world.queue.runAlarm( QUEUE );
			await world.queue.runAlarm( QUEUE );

			const failing = await world.queue.object( QUEUE ).pendingCount();
			expect( failing ).toBe( 1 );
			expect( world.queue.alarmAt( QUEUE ) ).toBe( NOW + NEXT_BATCH_MS + 60_000 );

			world.installs[ installId( 0 ) ] = installJson( installId( 0 ), siteUrl( 0 ) );
			vi.setSystemTime( NOW + NEXT_BATCH_MS + 60_000 );
			await world.queue.runAlarm( QUEUE );

			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 0 );
			expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'free' ] ) );
		} );

		it( 'parks a row that keeps failing, never deletes it before 7 days, then gives up with one error log', async () => {
			const world = await makeWorld( 6 );
			vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
			const error = vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
			world.installs[ installId( 0 ) ] = 500;
			await send( world, cancelAll( world ) );

			// Four quick failures, then the fifth parks the row at six hours.
			for ( let i = 0; i < FAST_ATTEMPTS; i++ ) {
				vi.setSystemTime( Math.max( Date.now(), world.queue.alarmAt( QUEUE ) as number ) );
				await world.queue.runAlarm( QUEUE );
			}
			const parkedAt = world.queue.alarmAt( QUEUE ) as number;
			expect( parkedAt - Date.now() ).toBe( PARKED_RETRY_MS );
			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 1 );
			expect( error ).not.toHaveBeenCalled();
			expect( ( await readSite( world, 0 ) ).tier ).toBe( 'pro_managed' );
			expect( ( await readSite( world, 1 ) ).tier ).toBe( 'free' );

			await drain( world );

			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 0 );
			expect( world.queue.alarmAt( QUEUE ) ).toBeNull();
			expect( Date.now() - NOW ).toBeGreaterThanOrEqual( MAX_ROW_AGE_MS );
			const gaveUp = error.mock.calls.filter( ( c ) => JSON.stringify( c ).includes( 'gave_up' ) );
			expect( gaveUp ).toHaveLength( 1 );
		} );

		it( 'makes a parked row due again when a new event arrives', async () => {
			const world = await makeWorld( 6 );
			vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
			world.installs[ installId( 0 ) ] = 500;
			await send( world, cancelAll( world ) );
			for ( let i = 0; i < FAST_ATTEMPTS; i++ ) {
				vi.setSystemTime( Math.max( Date.now(), world.queue.alarmAt( QUEUE ) as number ) );
				await world.queue.runAlarm( QUEUE );
			}
			expect( ( world.queue.alarmAt( QUEUE ) as number ) - Date.now() ).toBe( PARKED_RETRY_MS );

			// Freemius recovers and sends another event for the licence.
			world.installs[ installId( 0 ) ] = installJson( installId( 0 ), siteUrl( 0 ) );
			await send( world, cancelAll( world ) );

			expect( ( world.queue.alarmAt( QUEUE ) as number ) - Date.now() ).toBeLessThanOrEqual( NEXT_BATCH_MS );
			// The very next alarm handles it, not one six hours later.
			vi.setSystemTime( world.queue.alarmAt( QUEUE ) as number );
			await world.queue.runAlarm( QUEUE );
			expect( ( await readSite( world, 0 ) ).tier ).toBe( 'free' );
			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 0 );
		} );

		it( 'catches a KV write limit inside an alarm batch and retries the row', async () => {
			const world = await makeWorld( 6 );
			vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
			vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
			await send( world, cancelAll( world ) );
			const realPut = world.env.USAGE_KV.put.bind( world.env.USAGE_KV );
			const put = vi.spyOn( world.env.USAGE_KV, 'put' ).mockImplementation( ( async ( ...args: Parameters< KVNamespace[ 'put' ] > ) => {
				throw new Error( 'KV put() limit exceeded for the day' );
			} ) as never );

			vi.setSystemTime( NOW + NEXT_BATCH_MS );
			await expect( world.queue.runAlarm( QUEUE ) ).resolves.toBeUndefined();
			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 3 );
			expect( world.queue.alarmAt( QUEUE ) ).not.toBeNull();

			put.mockImplementation( realPut as never );
			await drain( world );
			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 0 );
			expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'free' ] ) );
		} );

		it( 'does not let one failing install starve the others', async () => {
			const world = await makeWorld( 20 );
			vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
			// The oldest install, so it is in the queue.
			world.installs[ installId( 0 ) ] = 500;
			await send( world, cancelAll( world ) );

			let runs = 0;
			while ( runs < 7 && world.queue.alarmAt( QUEUE ) !== null ) {
				vi.setSystemTime( Math.max( Date.now(), world.queue.alarmAt( QUEUE ) as number ) );
				await world.queue.runAlarm( QUEUE );
				runs++;
			}

			const lowered = ( await tiers( world ) ).filter( ( t ) => t === 'free' ).length;
			expect( lowered ).toBe( 19 );
			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 1 );
		} );

		it( 'drops a row whose licence date is unreadable, without retrying or lowering anything', async () => {
			const world = await makeWorld( 6 );
			world.licences[ LICENCE ] = licenceJson( { expiration: 'not a date' } );
			vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
			const { status } = await send( world, event( 'license.updated' ) );
			expect( status ).toBe( 200 );

			await drain( world );

			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 0 );
			expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'pro_managed' ] ) );
			expect( world.pushes ).toHaveLength( 0 );
		} );
	} );

	describe( 'repeated and overlapping events', () => {
		it( 'queues an install once however many times the event arrives, and pushes each site once', async () => {
			const world = await makeWorld( 20 );
			const body = cancelAll( world );
			await send( world, body );
			await send( world, body );
			await send( world, body );

			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 17 );
			await drain( world );

			expect( world.pushes ).toHaveLength( 20 );
			expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'free' ] ) );
		} );

		it( 'follows what Freemius says when each row is processed (cancel, then reinstate)', async () => {
			const world = await makeWorld( 10 );
			await send( world, cancelAll( world ) );
			world.licences[ LICENCE ] = licenceJson();
			await send( world, event( 'license.updated' ) );
			await drain( world );

			expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'pro_managed' ] ) );
		} );

		it( 'brings a distant alarm forward but never pushes an earlier one later', async () => {
			const world = await makeWorld( 6 );
			const stub = world.queue.namespace.get( world.queue.namespace.idFromName( QUEUE ) );
			const far = NOW + 600_000;
			await world.queue.object( QUEUE ).ctx.storage.setAlarm( far );

			await stub.enqueue( [ '2001' ], NOW );
			expect( world.queue.alarmAt( QUEUE ) ).toBe( NOW + NEXT_BATCH_MS );

			await stub.enqueue( [ '2002' ], NOW + 1 );
			expect( world.queue.alarmAt( QUEUE ) ).toBe( NOW + NEXT_BATCH_MS );
		} );

		it( 'ends in one correct state with one push when an install is handled inline and from the queue', async () => {
			const world = await makeWorld( 4 );
			await world.queue.namespace.get( world.queue.namespace.idFromName( QUEUE ) ).enqueue( [ installId( 3 ) ], NOW );
			await send( world, cancelAll( world ) );
			await drain( world );

			expect( world.pushes ).toHaveLength( 4 );
			expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'free' ] ) );
		} );
	} );

	describe( 'limits', () => {
		it( 'keeps the newest 50 installs in the licence index, in order, and drops the oldest on the next link', async () => {
			const world = await makeWorld( 55 );
			const index = async () => ( await world.env.USAGE_KV.get( `freemius:license:${ LICENCE }`, 'json' ) ) as string[];

			let ids = await index();
			expect( ids ).toHaveLength( MAX_INDEXED_INSTALLS );
			expect( ids ).toEqual( Array.from( { length: 50 }, ( _v, i ) => installId( i + 5 ) ) );

			world.installs[ '5000' ] = installJson( '5000', 'https://extra.example.net' );
			const t = token( 99 );
			await world.env.USAGE_KV.put( `site:${ t }`, JSON.stringify( { site_url: 'https://extra.example.net', tier: 'free', created_at: 1, tier_sync_secret: 's'.repeat( 32 ) } ) );
			await worker.fetch(
				new Request( 'https://worker.example.com/v1/licence/link', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${ t }` },
					body: JSON.stringify( { install_id: '5000' } ),
				} ),
				world.env,
				{ waitUntil: vi.fn() } as unknown as ExecutionContext
			);

			ids = await index();
			expect( ids ).toHaveLength( MAX_INDEXED_INSTALLS );
			expect( ids[ 0 ] ).toBe( installId( 6 ) );
			expect( ids[ ids.length - 1 ] ).toBe( '5000' );
			expect( ids ).toContain( installId( 54 ) );
		} );

		it( 'stores at most the per-licence ceiling and drops invalid ids', async () => {
			const world = await makeWorld( 0 );
			const stub = world.queue.namespace.get( world.queue.namespace.idFromName( QUEUE ) );
			const ids = [ 'abc', '', '0', ...Array.from( { length: 80 }, ( _v, i ) => String( 3000 + i ) ) ];

			const result = await stub.enqueue( ids, NOW );

			expect( MAX_QUEUED_PER_LICENCE ).toBe( 50 );
			expect( result ).toEqual( { queued: 50, pending: 50 } );
			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 50 );
		} );
	} );

	describe( 'without the queue, or without a reason to use it', () => {
		it( 'cuts to the inline batch and warns when the binding is absent', async () => {
			const world = await makeWorld( 10, false );
			const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );

			const { status, json } = await send( world, cancelAll( world ) );

			expect( status ).toBe( 200 );
			expect( json ).toMatchObject( { lowered: MAX_INSTALLS_PER_EVENT, queued: 0 } );
			expect( JSON.stringify( warn.mock.calls ) ).toContain( 'installs_truncated' );
			expect( world.queue.enqueueCalls ).toHaveLength( 0 );
		} );

		it( 'runs the inline batch, answers 502 and lets the retry queue the rest when enqueue throws', async () => {
			const world = await makeWorld( 8 );
			const body = cancelAll( world );
			vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
			world.queue.failNextEnqueue();

			const first = await send( world, body );
			expect( first.status ).toBe( 502 );
			expect( world.pushes ).toHaveLength( 3 );
			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 0 );

			const retry = await send( world, body );
			expect( retry.status ).toBe( 200 );
			expect( await world.queue.pendingCount( QUEUE ) ).toBe( 5 );
			await drain( world );
			expect( world.pushes ).toHaveLength( 8 );
			expect( new Set( await tiers( world ) ) ).toEqual( new Set( [ 'free' ] ) );
		} );

		it( 'never reaches the queue for a bad signature or a licence with no index', async () => {
			const world = await makeWorld( 6 );
			const bad = await send( world, cancelAll( world ), false );
			expect( bad.status ).toBe( 401 );

			const none = await send( world, event( 'license.updated', { data: { license_id: '999' }, objects: { license: { id: '999' } } } ) );
			expect( none.status ).toBe( 200 );
			expect( world.queue.enqueueCalls ).toHaveLength( 0 );
		} );

		it( 'never touches the queue for an install-only event', async () => {
			const world = await makeWorld( 6 );
			const { status } = await send( world, event( 'install.uninstalled', { install_id: installId( 5 ), data: {}, objects: { install: { id: installId( 5 ) } } } ) );

			expect( status ).toBe( 200 );
			expect( world.queue.enqueueCalls ).toHaveLength( 0 );
		} );
	} );

	it( 'logs only ids, outcomes and counts from the queue', async () => {
		const world = await makeWorld( 8 );
		const calls: unknown[][] = [];
		for ( const m of [ 'log', 'warn', 'error' ] as const ) {
			vi.spyOn( console, m ).mockImplementation( ( ...args: unknown[] ) => {
				calls.push( args );
			} );
		}
		world.installs[ installId( 0 ) ] = 500;
		await send( world, cancelAll( world ) );
		await drain( world, 8 );

		const queueLines = JSON.stringify( calls.filter( ( c ) => c[ 0 ] === 'freemius_reconcile_queue' ) );
		expect( queueLines ).toContain( 'batch' );
		expect( queueLines ).not.toContain( 'example.net' );
		expect( queueLines ).not.toContain( token( 1 ) );
		expect( queueLines ).not.toContain( 'tier_sync' );
		expect( ALARM_BATCH ).toBe( 3 );
	} );
} );
