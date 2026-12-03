// src/rateLimit.ts

/**
 * Ask a rate limiter; a missing or failing limiter lets the request through.
 *
 * Shared by `/v1/events` and the registration endpoints. Failing open is
 * deliberate: a limiter outage must not take the free tier offline.
 *
 * @since NEXT_VERSION
 * @param {RateLimit|undefined} limiter Binding.
 * @param {string}              key     Limiter key.
 * @return {Promise<boolean>} False only when the limiter says the key is over its limit.
 */
export async function allowed(
	limiter: RateLimit | undefined,
	key: string
): Promise< boolean > {
	if ( ! limiter ) {
		return true;
	}
	try {
		const { success } = await limiter.limit( { key } );
		return success !== false;
	} catch {
		return true;
	}
}
