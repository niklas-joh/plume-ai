/**
 * Reads a Plume REST response as a stream of server-sent events.
 *
 * The request goes through apiFetch (nonce and root URL middleware) with
 * `Accept: text/event-stream`. Every outcome becomes the same event flow:
 * - an event stream yields its events, up to and including `done`;
 * - a JSON 2xx reply (buffering plugin, streaming switched off) yields one `done`
 *   with the body, exactly as the JSON path would have returned it;
 * - a non-2xx reply, or a mid-stream `error` event, is thrown in the shape
 *   apiFetch throws, so the existing error handling works unchanged;
 * - a stream that ends, or whose connection drops, without `done` or `error`
 *   yields `{ type: 'lost' }`.
 *
 * See docs/superpowers/specs/2026-11-22-streaming-design.md §4 and §8.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const NONCE_EXPIRED_CODE = 'rest_cookie_invalid_nonce';

/**
 * Incremental SSE parser: feed text, get complete frames back.
 *
 * Handles CRLF and LF line ends, multi-line `data`, and ignores comments
 * (`: ping`, padding) and lines it does not understand.
 *
 * @return {{push: function(string): Array<{event: string, data: string, id: ?string}>}} Parser.
 */
export function createSseParser() {
	let buffer = '';
	let event = '';
	let data = [];
	let id = null;

	function line( text, frames ) {
		if ( text === '' ) {
			if ( data.length > 0 ) {
				frames.push( {
					event: event || 'message',
					data: data.join( '\n' ),
					id,
				} );
			}
			event = '';
			data = [];
			id = null;
			return;
		}
		if ( text.startsWith( ':' ) ) {
			return;
		}
		const colon = text.indexOf( ':' );
		const field = colon === -1 ? text : text.slice( 0, colon );
		let value = colon === -1 ? '' : text.slice( colon + 1 );
		if ( value.startsWith( ' ' ) ) {
			value = value.slice( 1 );
		}
		if ( field === 'event' ) {
			event = value;
		} else if ( field === 'data' ) {
			data.push( value );
		} else if ( field === 'id' ) {
			id = value;
		}
	}

	return {
		push( chunk ) {
			buffer += chunk;
			const frames = [];
			let at = buffer.search( /\r\n|\r|\n/ );
			while ( at !== -1 ) {
				// A lone CR at the very end may be the first half of a CRLF.
				if ( buffer[ at ] === '\r' && at === buffer.length - 1 ) {
					break;
				}
				const width =
					buffer[ at ] === '\r' && buffer[ at + 1 ] === '\n' ? 2 : 1;
				line( buffer.slice( 0, at ), frames );
				buffer = buffer.slice( at + width );
				at = buffer.search( /\r\n|\r|\n/ );
			}
			return frames;
		},
	};
}

/**
 * Whether a thrown value is a fetch Response (apiFetch throws one with `parse: false`).
 *
 * @param {unknown} value Thrown value.
 * @return {boolean} True for a Response.
 */
function isResponse( value ) {
	return (
		!! value &&
		typeof value === 'object' &&
		typeof value.json === 'function' &&
		typeof value.status === 'number'
	);
}

/**
 * Parse an error Response the way apiFetch does with `parse: true`.
 *
 * @param {Response} response Non-2xx response.
 * @return {Promise<Object>} The error body.
 */
async function toRestError( response ) {
	try {
		return await response.json();
	} catch {
		return {
			code: 'invalid_json',
			message: __(
				'The response is not a valid JSON response.',
				'plume'
			),
		};
	}
}

/**
 * Map a stream `error` event to apiFetch's error shape.
 *
 * @param {Object} data `error` payload: `code, message, http_status, retry_after?`.
 * @return {Object} `{ code, message, data: { status, retry_after? } }`.
 */
function toStreamError( data ) {
	return {
		code: data?.code,
		message: data?.message,
		data: {
			status: data?.http_status,
			...( data?.retry_after !== undefined && {
				retry_after: data.retry_after,
			} ),
		},
	};
}

/**
 * The raw response to a stream request.
 *
 * @param {Object} request apiFetch options with `parse: false`.
 * @return {Promise<Response>} The response. A refusal throws in the shape apiFetch throws.
 */
async function openStream( request ) {
	try {
		return await apiFetch( request );
	} catch ( error ) {
		throw isResponse( error ) ? await toRestError( error ) : error;
	}
}

/**
 * Fetches a fresh REST nonce, for a tab left open until the old one expired.
 * apiFetch only does this for requests it parses itself: with `parse: false` it
 * never sees the error code.
 *
 * @return {Promise<boolean>} Whether a new nonce was set.
 */
async function renewNonce() {
	const { nonceEndpoint, nonceMiddleware } = apiFetch;
	if ( ! nonceEndpoint || ! nonceMiddleware ) {
		return false;
	}
	try {
		const reply = await window.fetch( nonceEndpoint );
		if ( ! reply.ok ) {
			return false;
		}
		nonceMiddleware.nonce = await reply.text();
		return true;
	} catch {
		return false;
	}
}

/**
 * POST to a Plume route and read the reply as server-sent events.
 *
 * @param {Object}      options
 * @param {string}      options.path   REST path, for example `/plume/v1/conversations/3/messages`.
 * @param {Object}      options.data   JSON body.
 * @param {AbortSignal} [options.signal] Aborts the request; the iterator then throws an AbortError.
 * @yield {{type: string, data: Object, id: ?string}} One event; the last is `done` or `lost`.
 *
 * @example
 * for await ( const event of readEventStream( { path, data, signal } ) ) {
 * 	if ( event.type === 'done' ) {
 * 		return event.data;
 * 	}
 * }
 */
export async function* readEventStream( { path, data, signal } ) {
	const request = {
		path,
		method: 'POST',
		data,
		parse: false,
		signal,
		headers: { Accept: 'text/event-stream' },
	};
	let response;
	try {
		response = await openStream( request );
	} catch ( error ) {
		// Refused before the route ran, so sending it again is safe.
		if ( error?.code !== NONCE_EXPIRED_CODE || ! ( await renewNonce() ) ) {
			throw error;
		}
		response = await openStream( request );
	}

	const type = response.headers?.get?.( 'content-type' ) ?? '';
	if ( ! type.includes( 'text/event-stream' ) || ! response.body ) {
		let body;
		try {
			body = await response.json();
		} catch {
			throw {
				code: 'invalid_json',
				message: __(
					'The response is not a valid JSON response.',
					'plume'
				),
			};
		}
		yield { type: 'done', data: body, id: null };
		return;
	}

	const reader = response.body.getReader();
	const decoder = new TextDecoder( 'utf-8' );
	const parser = createSseParser();

	function toEvent( frame ) {
		try {
			return {
				type: frame.event,
				data: JSON.parse( frame.data ),
				id: frame.id,
			};
		} catch {
			return null; // Stray output (a PHP notice, a plugin echo) is skipped.
		}
	}

	try {
		while ( true ) {
			let chunk;
			try {
				chunk = await reader.read();
			} catch ( error ) {
				if ( signal?.aborted || error?.name === 'AbortError' ) {
					throw error;
				}
				// The network went away mid reply. The server carries on, so
				// this is a lost reply and not a failed one.
				break;
			}
			const { value, done } = chunk;
			const text = done
				? decoder.decode() + '\n\n'
				: decoder.decode( value, { stream: true } );
			for ( const frame of parser.push( text ) ) {
				const event = toEvent( frame );
				if ( ! event ) {
					continue;
				}
				if ( event.type === 'error' ) {
					throw toStreamError( event.data );
				}
				yield event;
				if ( event.type === 'done' ) {
					return;
				}
			}
			if ( done ) {
				break;
			}
		}
		yield { type: 'lost', data: null, id: null };
	} finally {
		reader.releaseLock?.();
	}
}
