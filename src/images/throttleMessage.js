import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Error code the server sends when a person, or the whole site, has used the hourly
 * allowance of images on the route that goes through WordPress's own AI provider.
 *
 * Deliberately not the credit code. `isOutOfCreditsError()` would send the person
 * to buy credits, and these images never touch Plume credits.
 */
export const IMAGES_THROTTLED_CODE = 'ai_client_images_throttled';

/**
 * The sentence to show for an hourly-limit rejection, or null for any other error.
 *
 * apiFetch rejects with the parsed REST body only, so the minutes left come from
 * `retry_after` (seconds) in the body, not from the Retry-After header.
 *
 * @param {{code?: string, retry_after?: number, scope?: string}|Error|null|undefined} error apiFetch rejection value;
 *                                                                                           `scope` is 'site' when
 *                                                                                           the site's limit refused.
 * @return {string|null} Translated sentence, or null when the error is not the hourly limit.
 *
 * @example
 * const text = getThrottleMessage( e );
 * if ( text ) { setError( text ); }
 */
export function getThrottleMessage( error ) {
	if ( error?.code !== IMAGES_THROTTLED_CODE ) {
		return null;
	}
	const seconds = Number( error.retry_after );
	const base =
		error.scope === 'site'
			? __(
					'This site has reached its hourly limit for AI images, which everyone who makes pictures here shares. This does not use your Plume credits.',
					'plume'
				)
			: __(
					'You have reached the hourly limit for AI images. This does not use your Plume credits.',
					'plume'
				);
	if ( ! Number.isFinite( seconds ) || seconds <= 0 ) {
		return base;
	}
	const minutes = Math.max( 1, Math.ceil( seconds / 60 ) );
	return `${ base } ${ sprintf(
		/* translators: %d: whole minutes until more images can be made. */
		_n(
			'You can make more images in about %d minute.',
			'You can make more images in about %d minutes.',
			minutes,
			'plume'
		),
		minutes
	) }`;
}
