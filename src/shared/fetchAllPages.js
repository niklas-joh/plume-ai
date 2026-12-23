import apiFetch from '@wordpress/api-fetch';

/**
 * Read every page of a WordPress REST collection.
 *
 * Page 1 says how many pages exist and the rest are fetched together. Core's own
 * `per_page=-1` is not used, as it returns all items in one uncapped response and
 * reports no `X-WP-TotalPages` header, so a cap cannot be applied and the page
 * count is unavailable.
 *
 * @param {Function} pathForPage        Returns the REST path for a page number, from 1.
 * @param {Object}   [options]
 * @param {number}   [options.maxPages] Most pages to read; every page when left out.
 * @return {Promise<{items: Object[], totalPages: number}>} The items in page order, and how
 *         many pages the server has, which can be more than were read.
 * @throws {Object} The server's error body, so its message can be shown.
 *
 * @example
 * const { items, totalPages } = await fetchAllPages(
 *     ( page ) => `/wp/v2/posts?per_page=100&page=${ page }`,
 *     { maxPages: 5 }
 * );
 */
export default async function fetchAllPages(
	pathForPage,
	{ maxPages = Infinity } = {}
) {
	const request = ( page ) =>
		apiFetch( { path: pathForPage( page ), parse: false } );

	try {
		const head = await request( 1 );
		const totalPages = Number( head.headers.get( 'X-WP-TotalPages' ) ) || 1;
		const rest = await Promise.all(
			Array.from(
				{ length: Math.min( totalPages, maxPages ) - 1 },
				( _, i ) => request( i + 2 ).then( ( r ) => r.json() )
			)
		);
		return {
			items: [ ...( await head.json() ), ...rest.flat() ],
			totalPages,
		};
	} catch ( thrown ) {
		// With `parse: false` apiFetch rejects with the raw response.
		throw 'function' === typeof thrown?.json
			? await thrown.json().catch( () => thrown )
			: thrown;
	}
}
