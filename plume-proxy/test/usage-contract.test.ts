/// <reference types="@cloudflare/workers-types" />

// Writes and guards test/contract/credit-replies.json: the credit fields of the
// replies the plugin reads its monthly count from. A PHPUnit test feeds the same
// file to the plugin. Regenerate it with `npm run contract`.

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { makeCtx } from './helpers/stream';
import { seedUsage } from './helpers/usage';
import type { Env } from '../src/types';

const TOKEN = 'ab1e'.padEnd( 64, '0' );

beforeEach( () => {
	// A fixed month, long past, so the file never changes with the calendar.
	vi.useFakeTimers( { toFake: [ 'Date' ] } );
	vi.setSystemTime( new Date( '2020-03-15T12:00:00Z' ) );
	vi.stubGlobal(
		'fetch',
		vi.fn().mockImplementation(
			async () =>
				new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'Hi' } ],
						usage: { input_tokens: 600, output_tokens: 0 },
					} ),
					{ status: 200 }
				)
		)
	);
} );

afterEach( () => {
	vi.unstubAllGlobals();
	vi.useRealTimers();
} );

async function envWithUsed( used: number ): Promise< Env > {
	const env = makeEnv();
	await env.USAGE_KV.put(
		`site:${ TOKEN }`,
		JSON.stringify( {
			site_url: 'https://example.com',
			tier: 'free',
			created_at: Date.now(),
		} )
	);
	await seedUsage( env, TOKEN, used );
	return env;
}

async function call(
	env: Env,
	path: string,
	body?: Record< string, unknown >
): Promise< { status: number; body: Record< string, unknown > } > {
	const res = await worker.fetch(
		new Request( `https://worker.example.com${ path }`, {
			method: body ? 'POST' : 'GET',
			headers: {
				Authorization: `Bearer ${ TOKEN }`,
				'Content-Type': 'application/json',
			},
			body: body ? JSON.stringify( body ) : undefined,
		} ),
		env,
		makeCtx().ctx
	);
	return { status: res.status, body: await res.json() };
}

const CHAT = {
	messages: [ { role: 'user', content: 'Hello' } ],
	provider: 'claude',
	feature: 'chat',
};

describe( 'credit replies contract', () => {
	it( 'matches the file the plugin is tested against', async () => {
		const reply = await call( await envWithUsed( 40 ), '/v1/chat', CHAT );
		const refused = await call( await envWithUsed( 100 ), '/v1/chat', CHAT );
		const breakdown = await call(
			await envWithUsed( 40 ),
			'/v1/usage-breakdown'
		);
		expect( [ reply.status, refused.status, breakdown.status ] ).toEqual( [
			200, 429, 200,
		] );

		const { credits_charged, credits_used, credits_month } = reply.body;
		const replies = {
			month: '2020-03',
			chat: { credits_charged, credits_used, credits_month },
			limit_reached: refused.body,
			breakdown: breakdown.body,
		};

		await expect(
			JSON.stringify( replies, null, '\t' ) + '\n'
		).toMatchFileSnapshot( './contract/credit-replies.json' );
	} );
} );
