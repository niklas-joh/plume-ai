/**
 * Test doubles for streamed REST responses (readEventStream and its callers).
 *
 * jsdom has no fetch streams, so the Response is a minimal object with the
 * parts readEventStream reads: `status`, `headers.get()`, `json()` and
 * `body.getReader()`.
 */
const { TextDecoder: NodeTextDecoder, TextEncoder } = require( 'util' );

if ( typeof global.TextDecoder === 'undefined' ) {
	global.TextDecoder = NodeTextDecoder;
}

/**
 * One SSE frame as the server writes it.
 *
 * @param {string} event Event name.
 * @param {Object} data  Payload.
 * @param {number} id    Frame id.
 * @return {string} Frame text.
 */
function frame( event, data, id = 1 ) {
	return `id: ${ id }\nevent: ${ event }\ndata: ${ JSON.stringify(
		data
	) }\n\n`;
}

/**
 * A streamed response delivering `chunks` one read at a time.
 *
 * @param {Array<string|Uint8Array>} chunks           Body pieces.
 * @param {Object}                   [options]
 * @param {boolean}                  [options.hold]   Never end after the last chunk (until aborted).
 * @param {AbortSignal}              [options.signal] Rejects a pending read with an AbortError.
 * @param {Array<Function>}          [options.gates]  Per-chunk promise factories awaited before each read resolves; a rejection fails that read.
 * @return {Object} Response-like object.
 */
function sseResponse( chunks, { hold = false, signal, gates = [] } = {} ) {
	const encoder = new TextEncoder();
	let index = 0;
	return {
		status: 200,
		headers: { get: () => 'text/event-stream; charset=utf-8' },
		json: async () => {
			throw new Error( 'not JSON' );
		},
		body: {
			getReader() {
				return {
					read() {
						return new Promise( ( resolve, reject ) => {
							const abortError = () => {
								const error = new Error( 'Aborted' );
								error.name = 'AbortError';
								return error;
							};
							if ( signal?.aborted ) {
								reject( abortError() );
								return;
							}
							signal?.addEventListener( 'abort', () =>
								reject( abortError() )
							);
							const gate = gates[ index ];
							Promise.resolve( gate ? gate() : null ).then( () => {
								if ( index < chunks.length ) {
									const chunk = chunks[ index++ ];
									resolve( {
										done: false,
										value:
											typeof chunk === 'string'
												? encoder.encode( chunk )
												: chunk,
									} );
								} else if ( ! hold ) {
									resolve( { done: true, value: undefined } );
								}
							}, reject );
						} );
					},
					releaseLock() {},
				};
			},
		},
	};
}

/**
 * A JSON response (the server ignored the stream request, or an error).
 *
 * @param {number} status HTTP status.
 * @param {Object} body   JSON body.
 * @return {Object} Response-like object.
 */
function jsonResponse( status, body ) {
	return {
		status,
		headers: { get: () => 'application/json; charset=UTF-8' },
		json: async () => body,
		body: null,
	};
}

module.exports = { frame, sseResponse, jsonResponse, TextEncoder };
