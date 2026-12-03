/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect } from 'vitest';
import { allowed } from '../src/rateLimit';

function limiter( result: () => Promise< { success: boolean } > ): RateLimit {
	return { limit: result } as unknown as RateLimit;
}

describe( 'allowed', () => {
	it( 'allows when the binding is absent', async () => {
		expect( await allowed( undefined, 'k' ) ).toBe( true );
	} );

	it( 'allows when the limiter says success', async () => {
		expect( await allowed( limiter( async () => ( { success: true } ) ), 'k' ) ).toBe(
			true
		);
	} );

	it( 'refuses only when the limiter says the key is over its limit', async () => {
		expect( await allowed( limiter( async () => ( { success: false } ) ), 'k' ) ).toBe(
			false
		);
	} );

	it( 'passes the key through', async () => {
		const keys: string[] = [];
		await allowed(
			{
				limit: async ( { key }: { key: string } ) => {
					keys.push( key );
					return { success: true };
				},
			} as unknown as RateLimit,
			'register:203.0.113.9'
		);
		expect( keys ).toEqual( [ 'register:203.0.113.9' ] );
	} );

	it( 'allows when the limiter throws', async () => {
		expect(
			await allowed(
				limiter( async () => {
					throw new Error( 'down' );
				} ),
				'k'
			)
		).toBe( true );
	} );
} );
