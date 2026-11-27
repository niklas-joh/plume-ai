import { __ } from '@wordpress/i18n';

/**
 * Default marketing site URL.
 *
 * Mirrors the PHP `PLUME_WEBSITE_URL` constant and is used as the fallback for
 * `window.plumeData.websiteUrl` across admin components, so the literal only
 * lives in one place.
 *
 * @type {string}
 */
export const DEFAULT_WEBSITE_URL = 'https://wpaimind.com';

/**
 * Message shown when this month's credits are exhausted.
 *
 * Shared by the Usage screen and the Dashboard usage widget so the copy lives
 * in one place. The PHP widget carries its own `__()` copy of the same text,
 * which the JS/PHP split makes unavoidable.
 *
 * @type {string}
 */
export const ALL_CREDITS_USED_MESSAGE = __(
	'You’ve used all of this month’s credits.',
	'plume'
);

/**
 * REST route for the monthly usage stats and per-feature breakdown.
 *
 * Defined once so the path is not duplicated across the callers that fetch it.
 *
 * @type {string}
 */
export const USAGE_ROUTE = '/plume/v1/usage';

/**
 * Tier slug for sites on their own API key (bring-your-own-key).
 *
 * Such sites have no managed credits, so no usage breakdown is rendered. Shared
 * so the slug is compared against in one place rather than redefined per screen.
 *
 * @type {string}
 */
export const BYOK_TIER = 'pro_byok';
