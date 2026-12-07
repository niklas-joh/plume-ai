// src/http.ts

/**
 * Small shared HTTP helpers for the Worker.
 *
 * Lives in its own module so every handler can build a JSON response without
 * each file carrying its own copy, and without importing the larger modules
 * (index imports usageBreakdown, so a direct import there would cycle).
 *
 * @since NEXT_VERSION
 */

/**
 * Build a JSON `Response` with the standard `Content-Type` header.
 *
 * @since NEXT_VERSION
 * @param {unknown}                  data         Value serialised as the response body.
 * @param {number}                   status       HTTP status code.
 * @param {Record<string, string>}   extraHeaders Additional headers merged after `Content-Type`.
 * @return {Response} JSON response.
 */
export function jsonResponse( data: unknown, status = 200, extraHeaders: Record< string, string > = {} ): Response {
	return new Response( JSON.stringify( data ), {
		status,
		headers: { 'Content-Type': 'application/json', ...extraHeaders },
	} );
}
