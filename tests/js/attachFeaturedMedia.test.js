/**
 * Unit tests for attachFeaturedMedia, which gives the Images list its thumbnails.
 *
 * @see src/images/attachFeaturedMedia.js
 */
import apiFetch from '@wordpress/api-fetch';
import attachFeaturedMedia from '../../src/images/attachFeaturedMedia';

const media = ( id ) => ( {
	id,
	source_url: `https://example.com/${ id }.jpg`,
	media_details: {},
} );

/** Answers each request with the media its `include` names. */
const answerIncluded = ( { path } ) =>
	Promise.resolve(
		new URLSearchParams( path.split( '?' )[ 1 ] )
			.get( 'include' )
			.split( ',' )
			.map( ( id ) => media( Number( id ) ) )
	);

describe( 'attachFeaturedMedia', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockImplementation( answerIncluded );
	} );

	it( 'makes no request when no post has an image', async () => {
		const posts = [ { id: 1, featured_media: 0 } ];

		await expect( attachFeaturedMedia( posts ) ).resolves.toEqual( posts );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'asks for each image once, with the whole of media_details', async () => {
		const posts = [
			{ id: 1, featured_media: 7 },
			{ id: 2, featured_media: 7 },
			{ id: 3, featured_media: 9 },
		];

		const result = await attachFeaturedMedia( posts );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		// `media_details.sizes` would return no media_details at all.
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/media?per_page=100&status=inherit,private&include=7,9&_fields=id,source_url,media_details',
		} );
		expect(
			result.map( ( p ) => p._embedded[ 'wp:featuredmedia' ][ 0 ].id )
		).toEqual( [ 7, 7, 9 ] );
	} );

	it( 'splits more than 100 images over several requests', async () => {
		const posts = Array.from( { length: 101 }, ( _, i ) => ( {
			id: i + 1,
			featured_media: 1000 + i,
		} ) );

		const result = await attachFeaturedMedia( posts );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( result.every( ( p ) => p._embedded ) ).toBe( true );
	} );

	it( 'keeps the other thumbnails when one request fails', async () => {
		apiFetch
			.mockImplementationOnce( () =>
				Promise.reject( new Error( 'offline' ) )
			)
			.mockImplementation( answerIncluded );
		const posts = Array.from( { length: 101 }, ( _, i ) => ( {
			id: i + 1,
			featured_media: 1000 + i,
		} ) );

		const result = await attachFeaturedMedia( posts );

		expect( result ).toHaveLength( 101 );
		expect( result[ 0 ] ).toBe( posts[ 0 ] );
		expect( result[ 100 ]._embedded ).toBeDefined();
	} );

	it( 'leaves a post untouched when its image is not returned', async () => {
		apiFetch.mockImplementation( () => Promise.resolve( [] ) );
		const posts = [ { id: 1, featured_media: 7 } ];

		const result = await attachFeaturedMedia( posts );

		expect( result[ 0 ] ).toBe( posts[ 0 ] );
	} );
} );
