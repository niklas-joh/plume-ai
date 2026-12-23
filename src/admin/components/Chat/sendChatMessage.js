import apiFetch from '@wordpress/api-fetch';

// Site registration completing async (scheduled on the failed request's `shutdown`) usually
// finishes within a couple of seconds — one silent retry avoids surfacing a raw error for it.
const REGISTRATION_RETRY_DELAY_MS = 3000;

/**
 * Posts a chat message, silently retrying once if the site's registration
 * with the AI proxy is still completing in the background rather than
 * surfacing a raw error immediately.
 *
 * Streams the reply when asked to; both modes resolve to the same outcome, and
 * every check before the run starts fails the same way.
 *
 * @param {Object}   request
 * @param {string}   request.path        Messages route of the conversation.
 * @param {Object}   request.data        Request body.
 * @param {boolean}  request.stream      Whether to ask for a streamed reply.
 * @param {Function} request.startStream `start` of useStreamingRun().
 * @param {Set}      request.retryCodes  Error codes worth one retry.
 * @param {number}   [attempt]           Internal retry counter; callers should omit this.
 * @return {Promise<Object>} `{ status: 'done', body }`, or for a stream also
 *                           `{ status: 'lost', userMessageId }` or `{ status: 'aborted' }`.
 */
export default async function sendChatMessage( request, attempt = 0 ) {
	const { path, data, stream, startStream, retryCodes } = request;
	try {
		if ( stream ) {
			return await startStream( { path, data } );
		}
		const body = await apiFetch( { path, method: 'POST', data } );
		return { status: 'done', body };
	} catch ( err ) {
		if ( 0 === attempt && retryCodes.has( err?.code ) ) {
			await new Promise( ( resolve ) =>
				setTimeout( resolve, REGISTRATION_RETRY_DELAY_MS )
			);
			return sendChatMessage( request, attempt + 1 );
		}
		throw err;
	}
}
