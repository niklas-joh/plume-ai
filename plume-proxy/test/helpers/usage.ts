/// <reference types="@cloudflare/workers-types" />

/**
 * Read, seed and break a site's usage in the Durable Object counter that
 * `makeEnv()` binds.
 */

import { vi } from 'vitest';
import type { Env } from '../../src/types';
import type { UsageMetadata } from '../../src/usageBreakdown';
import { counterFor } from '../../src/usageStore';
import { currentMonthKey } from './month';

/**
 * What the counter holds for a site and month.
 *
 * @since NEXT_VERSION
 * @param {Env}    env   Test Env.
 * @param {string} token Site token.
 * @param {string} month Month key in `YYYY-MM` form.
 * @return {Promise<{total: number, breakdown: UsageMetadata|null}>} Raw total and breakdown.
 */
export async function readUsage(
	env: Env,
	token: string,
	month = currentMonthKey()
): Promise< { total: number; breakdown: UsageMetadata | null } > {
	const [ { total, breakdown } ] = await counterFor( env, token ).months(
		token,
		[ month ]
	);
	return { total, breakdown };
}

/**
 * Set a site's total for a month, with no breakdown.
 *
 * @since NEXT_VERSION
 * @param {Env}    env   Test Env.
 * @param {string} token Site token.
 * @param {number} total Raw running total.
 * @param {string} month Month key in `YYYY-MM` form.
 * @return {Promise<void>}
 */
export async function seedUsage(
	env: Env,
	token: string,
	total: number,
	month = currentMonthKey()
): Promise< void > {
	await counterFor( env, token ).setTotal( month, total );
}

/**
 * Watch `charge()` on the counter. Calls go through unless `impl` replaces them.
 *
 * @since NEXT_VERSION
 * @param {Env}      env    Test Env.
 * @param {Function} [impl] What `charge()` does instead.
 * @return {ReturnType<typeof vi.fn>} The watched `charge`, to count calls.
 */
export function spyCounterCharge(
	env: Env,
	impl?: ( ...args: unknown[] ) => Promise< unknown >
) {
	const charge = vi.fn< ( ...args: unknown[] ) => Promise< unknown > >();
	const ns = env.USAGE_COUNTER;
	const real = ns.get.bind( ns );
	vi.spyOn( ns, 'get' ).mockImplementation( ( id ) => {
		const stub = real( id ) as unknown as Record<
			string,
			( ...args: unknown[] ) => Promise< unknown >
		>;
		charge.mockImplementation( impl ?? ( ( ...args ) => stub.charge( ...args ) ) );
		return new Proxy( stub, {
			get: ( target, prop: string ) =>
				prop === 'charge' ? charge : target[ prop ],
		} ) as never;
	} );
	return charge;
}

/**
 * Make every `charge()` on the counter reject. Reads still work.
 *
 * @since NEXT_VERSION
 * @param {Env}   env   Test Env.
 * @param {Error} error What `charge()` rejects with.
 * @return {ReturnType<typeof vi.fn>} The failing `charge`, to count attempts.
 */
export function failCounterCharge(
	env: Env,
	error: Error = new Error( 'counter down' )
) {
	return spyCounterCharge( env, async () => {
		throw error;
	} );
}
