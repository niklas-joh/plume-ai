// src/usageStore.ts

import type { Env } from './types';
import type { UsageCounter } from './usageCounter';

/**
 * An Env that has the Durable Object counter bound and switched on.
 *
 * @since NEXT_VERSION
 */
export type CounterEnv = Env & {
	USAGE_COUNTER: DurableObjectNamespace< UsageCounter >;
};

/**
 * Whether usage counting goes through the Durable Object counter (#1121).
 *
 * Needs the `USAGE_COUNTER` binding and `USAGE_BACKEND` not set to `kv`. The
 * `USAGE_BACKEND` var is the switch: production ships it as `kv` (the old KV
 * read-modify-write) and is flipped by editing `wrangler.toml`, so the binding
 * can be deployed and checked before it takes over. Test and local Envs with no
 * binding fall back to KV.
 *
 * @since NEXT_VERSION
 * @param {Env} env Worker environment.
 * @return {boolean} True when the counter should be used.
 */
export function usesCounter( env: Env ): env is CounterEnv {
	return env.USAGE_COUNTER !== undefined && env.USAGE_BACKEND !== 'kv';
}

/**
 * The counter object for one site. One object per site, so one site's calls
 * queue behind each other and no other site's.
 *
 * @since NEXT_VERSION
 * @param {CounterEnv} env       Worker environment with the binding.
 * @param {string}     siteToken Authenticated site token.
 * @return {DurableObjectStub<UsageCounter>} Stub to call the counter through.
 */
export function counterFor(
	env: CounterEnv,
	siteToken: string
): DurableObjectStub< UsageCounter > {
	return env.USAGE_COUNTER.get( env.USAGE_COUNTER.idFromName( siteToken ) );
}
