import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Choose Plume credits and connect the site, for the first card and the "Try
 * again" on the home. Never rejects.
 *
 * @param {boolean} [shareUsage] The answer about usage statistics; left out when
 *                               the question was not shown.
 * @return {Promise<{ready: boolean, message: string}>} Whether the site is
 *                                                      connected, and why not.
 *
 * @example
 * const { ready, message } = await connectPlume();
 */
export async function connectPlume( shareUsage ) {
	const data = { route: 'managed' };
	if ( undefined !== shareUsage ) {
		data.share_usage = shareUsage;
	}

	let result;
	try {
		result = await apiFetch( {
			path: '/plume/v1/connection',
			method: 'POST',
			data,
		} );
	} catch {
		result = null;
	}

	return {
		ready: 'ready' === result?.status,
		// The server sends a message only for a failure that will not pass.
		message:
			result?.message || __( 'Could not connect just now.', 'plume' ),
	};
}
