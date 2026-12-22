import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Store how the site connects, for the first card, Settings and the "Try again"
 * on the home. Never rejects.
 *
 * @param {boolean} [shareUsage] The answer about usage statistics; left out when
 *                               the question was not shown.
 * @param {string}  [route]      'managed' (Plume credits) or 'connected' (the
 *                               AI provider set up in WordPress).
 * @return {Promise<{ready: boolean, status: string, message: string}>} Whether
 *                               it is ready, the server's status ('' when there
 *                               was no answer), and what to tell the person.
 *
 * @example
 * const { ready, message } = await connectPlume();
 */
export async function connectPlume( shareUsage, route = 'managed' ) {
	const data = { route };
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

	const ready = 'ready' === result?.status;
	// The server sends a message for a failure that will not pass, and with a
	// success that the person should read.
	const fallback = ready ? '' : __( 'Could not connect just now.', 'plume' );

	return {
		ready,
		status: result?.status ?? '',
		message: result?.message || fallback,
	};
}
