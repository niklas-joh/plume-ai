/**
 * Unit tests for the shared paged list reader.
 *
 * @see src/shared/fetchAllPages.js
 */
import apiFetch from '@wordpress/api-fetch';
import fetchAllPages from '../../src/shared/fetchAllPages';

const response = ( items, totalPages ) => ( {
	json: () => Promise.resolve( items ),
	headers: { get: () => totalPages },
} );

/** Answer page `n` with one item, `n`, out of `totalPages` pages. */
const serve = ( totalPages ) =>
	apiFetch.mockImplementation( ( { path } ) => {
		const page = Number( path.split( '=' )[ 1 ] );
		return Promise.resolve( response( [ page ], String( totalPages ) ) );
	} );

const path = ( page ) => `/wp/v2/posts?page=${ page }`;

describe( 'fetchAllPages', () => {
	beforeEach( () => apiFetch.mockReset() );

	it( 'reads every page, in order, when no limit is given', async () => {
		serve( 12 );

		const result = await fetchAllPages( path );

		expect( result.items ).toEqual( [
			1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12,
		] );
		expect( result.totalPages ).toBe( 12 );
	} );

	it( 'stops at the limit and still says how many pages there are', async () => {
		serve( 9 );

		const result = await fetchAllPages( path, { maxPages: 3 } );

		expect( result ).toEqual( { items: [ 1, 2, 3 ], totalPages: 9 } );
		expect( apiFetch ).toHaveBeenCalledTimes( 3 );
	} );

	it( "rejects with the server's error body when any page is refused", async () => {
		const body = { code: 'rest_forbidden', message: 'Not allowed.' };
		apiFetch
			.mockResolvedValueOnce( response( [ 1 ], '2' ) )
			.mockRejectedValueOnce( { json: () => Promise.resolve( body ) } );

		await expect( fetchAllPages( path ) ).rejects.toEqual( body );
	} );

	it( 'rejects with what it was given when there is no body to read', async () => {
		const offline = { code: 'fetch_error', message: 'You are offline.' };
		apiFetch.mockRejectedValueOnce( offline );

		await expect( fetchAllPages( path ) ).rejects.toBe( offline );

		const broken = { json: () => Promise.reject( new SyntaxError() ) };
		apiFetch.mockRejectedValueOnce( broken );

		await expect( fetchAllPages( path ) ).rejects.toBe( broken );
	} );
} );
