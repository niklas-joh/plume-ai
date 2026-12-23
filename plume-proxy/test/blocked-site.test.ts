/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { BLOCKLIST_KEY } from '../src/blocklist';
import { makeEnv } from './helpers/kv-mock';
import type { SiteRecord } from '../src/types';

afterEach( () => {
	vi.useRealTimers();
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const TOKEN =
	'cafebabe1234567890abcdef1234567890abcdef1234567890abcdef12345678';

async function blockedEnv() {
	const env = makeEnv();
	const record: SiteRecord = {
		site_url: 'https://shop.secret-archive.ru/blog',
		tier: 'free',
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	await env.USAGE_KV.put(
		BLOCKLIST_KEY,
		JSON.stringify( { domains: [ 'secret-archive.ru' ] } )
	);
	return env;
}

function chat() {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
			feature: 'chat',
		} ),
	} );
}

function config() {
	return new Request( 'https://worker.example.com/v1/config', {
		method: 'GET',
		headers: { Authorization: `Bearer ${ TOKEN }` },
	} );
}

describe( 'a blocked site with a live token', () => {
	it( 'gets 401 from /v1/chat and no provider is called', async () => {
		const env = await blockedEnv();
		const fetchMock = vi.fn();
		vi.stubGlobal( 'fetch', fetchMock );
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );

		const res = await worker.fetch( chat(), env );

		expect( res.status ).toBe( 401 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'gets 401 from /v1/config', async () => {
		const env = await blockedEnv();
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const res = await worker.fetch( config(), env );
		expect( res.status ).toBe( 401 );
	} );

	it( 'is served again 30 seconds after the entry is removed, with its record intact', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		const env = await blockedEnv();
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		expect( ( await worker.fetch( config(), env ) ).status ).toBe( 401 );

		await env.USAGE_KV.delete( BLOCKLIST_KEY );

		vi.advanceTimersByTime( 29_000 );
		expect( ( await worker.fetch( config(), env ) ).status ).toBe( 401 );
		vi.advanceTimersByTime( 1_000 );
		expect( ( await worker.fetch( config(), env ) ).status ).toBe( 200 );
	} );
} );
