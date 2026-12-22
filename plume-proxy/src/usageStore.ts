// src/usageStore.ts

import type { Env } from './types';
import type { UsageCounter } from './usageCounter';

/**
 * The counter object for one site. One object per site, so one site's calls
 * queue behind each other and no other site's.
 *
 * @since NEXT_VERSION
 * @param {Env}    env       Worker environment.
 * @param {string} siteToken Authenticated site token.
 * @return {DurableObjectStub<UsageCounter>} Stub to call the counter through.
 */
export function counterFor(
	env: Env,
	siteToken: string
): DurableObjectStub< UsageCounter > {
	return env.USAGE_COUNTER.get( env.USAGE_COUNTER.idFromName( siteToken ) );
}
