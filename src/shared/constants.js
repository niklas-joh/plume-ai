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
