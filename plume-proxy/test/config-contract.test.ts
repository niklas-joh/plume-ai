/// <reference types="@cloudflare/workers-types" />

// Writes and guards includes/Tiers/worker-config.json, the answer the plugin
// ships with. Regenerate it with `npm run contract`.

import { describe, it, expect } from 'vitest';
import worker from '../src/index';
import {
	BATCH_CREDIT_FACTOR,
	FLAT_FEATURE_CREDITS,
	PICTURE_CREDITS,
	rawCreditsFor,
} from '../src/credits';
import { makeEnv } from './helpers/kv-mock';
import type { SiteTier } from '../src/types';

const TOKEN = 'c0de'.padEnd( 64, '0' );

/** The real handler's answer for a plan, with nothing overridden in KV. */
async function config( tier: SiteTier ): Promise< Record< string, unknown > > {
	const env = makeEnv();
	await env.USAGE_KV.put(
		`site:${ TOKEN }`,
		JSON.stringify( {
			site_url: 'https://example.com',
			tier,
			created_at: Date.now(),
		} )
	);
	const res = await worker.fetch(
		new Request( 'https://worker.example.com/v1/config', {
			headers: { Authorization: `Bearer ${ TOKEN }` },
		} ),
		env,
		{ waitUntil: () => {} } as unknown as ExecutionContext
	);
	expect( res.status ).toBe( 200 );
	return res.json();
}

describe( 'GET /v1/config contract', () => {
	it( 'matches the file the plugin ships with', async () => {
		const answers = {
			free: await config( 'free' ),
			pro_managed: await config( 'pro_managed' ),
			pro_byok: await config( 'pro_byok' ),
		};

		await expect(
			JSON.stringify( answers, null, '\t' ) + '\n'
		).toMatchFileSnapshot( '../../includes/Tiers/worker-config.json' );
	} );

	it( 'sends the prices that are charged', async () => {
		const { prices } = ( await config( 'free' ) ) as {
			prices: Record< string, number >;
		};
		const usage = { input_tokens: 5000, output_tokens: 1000 };
		const charged = ( feature: keyof typeof FLAT_FEATURE_CREDITS ) =>
			rawCreditsFor( feature, usage, 'any', 'claude', {}, false );

		expect( prices ).toEqual( {
			generator: charged( 'generator' ),
			generator_batch: Math.ceil( charged( 'generator' ) * BATCH_CREDIT_FACTOR ),
			seo: charged( 'seo' ),
			images: charged( 'images' ),
			picture: PICTURE_CREDITS,
		} );
	} );
} );
