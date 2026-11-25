/**
 * Unit tests for the next-step URL helpers.
 *
 * @see src/shared/flowLinks.js
 */
import {
	buildFlowUrl,
	buildEditUrl,
	getPostIdFromLocation,
	toPostId,
	FLOW_SCREENS,
} from '../../src/shared/flowLinks';

const SEO_URL = 'https://example.test/wp-admin/admin.php?page=plume-seo';
const IMAGES_URL = 'https://example.test/wp-admin/admin.php?page=plume-images';

describe( 'flowLinks', () => {
	afterEach( () => {
		delete window.plumeData;
	} );

	describe( 'toPostId', () => {
		it.each( [
			[ 12, 12 ],
			[ '12', 12 ],
			[ 0, 0 ],
			[ -1, 0 ],
			[ 1.5, 0 ],
			[ 'abc', 0 ],
			[ '12abc', 0 ],
			[ NaN, 0 ],
			[ undefined, 0 ],
			[ null, 0 ],
		] )( 'maps %p to %p', ( input, expected ) => {
			expect( toPostId( input ) ).toBe( expected );
		} );
	} );

	describe( 'buildFlowUrl', () => {
		beforeEach( () => {
			window.plumeData = {
				flowUrls: { seo: SEO_URL, images: IMAGES_URL },
			};
		} );

		it( 'adds the post id to the screen URL', () => {
			expect( buildFlowUrl( FLOW_SCREENS.SEO, 12 ) ).toBe(
				`${ SEO_URL }&post=12`
			);
			expect( buildFlowUrl( FLOW_SCREENS.IMAGES, '12' ) ).toBe(
				`${ IMAGES_URL }&post=12`
			);
		} );

		it( 'replaces an existing post arg instead of duplicating it', () => {
			window.plumeData.flowUrls.seo = `${ SEO_URL }&post=3`;
			const url = buildFlowUrl( FLOW_SCREENS.SEO, 12 );
			expect( url ).toBe( `${ SEO_URL }&post=12` );
			expect( url.match( /post=/g ) ).toHaveLength( 1 );
		} );

		it.each( [ 0, -1, 1.5, 'abc', '12abc', NaN, undefined ] )(
			'returns null for the invalid id %p',
			( id ) => {
				expect( buildFlowUrl( FLOW_SCREENS.SEO, id ) ).toBeNull();
			}
		);

		it( 'returns null for an unknown screen or an empty URL', () => {
			expect( buildFlowUrl( 'chat', 12 ) ).toBeNull();
			window.plumeData.flowUrls.seo = '';
			expect( buildFlowUrl( FLOW_SCREENS.SEO, 12 ) ).toBeNull();
		} );

		it( 'returns null for a post type the lists do not show', () => {
			expect(
				buildFlowUrl( FLOW_SCREENS.SEO, 12, { postType: 'product' } )
			).toBeNull();
			expect(
				buildFlowUrl( FLOW_SCREENS.SEO, 12, { postType: 'page' } )
			).toBe( `${ SEO_URL }&post=12` );
		} );

		it( 'reads plumeData at call time', () => {
			expect( buildFlowUrl( FLOW_SCREENS.SEO, 1 ) ).toBe(
				`${ SEO_URL }&post=1`
			);
			window.plumeData = { flowUrls: { seo: IMAGES_URL } };
			expect( buildFlowUrl( FLOW_SCREENS.SEO, 1 ) ).toBe(
				`${ IMAGES_URL }&post=1`
			);
			delete window.plumeData;
			expect( buildFlowUrl( FLOW_SCREENS.SEO, 1 ) ).toBeNull();
		} );
	} );

	describe( 'buildFlowUrl with a flowUrls option', () => {
		it( 'uses the passed map over window.plumeData', () => {
			window.plumeData = { flowUrls: { seo: IMAGES_URL } };
			expect(
				buildFlowUrl( FLOW_SCREENS.SEO, 4, {
					flowUrls: { seo: SEO_URL },
				} )
			).toBe( `${ SEO_URL }&post=4` );
		} );

		it( 'works without window.plumeData', () => {
			expect(
				buildFlowUrl( FLOW_SCREENS.IMAGES, 4, {
					flowUrls: { images: IMAGES_URL },
					postType: 'post',
				} )
			).toBe( `${ IMAGES_URL }&post=4` );
		} );

		it( 'does not fall back to plumeData for a screen the map lacks', () => {
			window.plumeData = { flowUrls: { seo: SEO_URL } };
			expect(
				buildFlowUrl( FLOW_SCREENS.SEO, 4, { flowUrls: { seo: '' } } )
			).toBeNull();
		} );
	} );

	describe( 'buildEditUrl', () => {
		it( 'builds the editor URL from adminUrl', () => {
			window.plumeData = { adminUrl: 'https://example.test/wp-admin/' };
			expect( buildEditUrl( 5 ) ).toBe(
				'https://example.test/wp-admin/post.php?post=5&action=edit'
			);
		} );

		it( 'falls back to /wp-admin/ when adminUrl is absent', () => {
			expect( buildEditUrl( 5 ) ).toBe(
				'/wp-admin/post.php?post=5&action=edit'
			);
		} );

		it( 'returns null for an invalid id', () => {
			expect( buildEditUrl( 0 ) ).toBeNull();
			expect( buildEditUrl( '5x' ) ).toBeNull();
		} );
	} );

	describe( 'getPostIdFromLocation', () => {
		it.each( [
			[ '?page=plume-seo&post=42', 42 ],
			[ '?page=plume-seo&post=abc', 0 ],
			[ '?page=plume-seo&post=-3', 0 ],
			[ '?page=plume-seo&post=12abc', 0 ],
			[ '?page=plume-seo', 0 ],
		] )( 'reads %p as %p', ( search, expected ) => {
			expect( getPostIdFromLocation( search ) ).toBe( expected );
		} );

		it( 'reads window.location.search by default', () => {
			window.history.replaceState(
				{},
				'',
				'/wp-admin/admin.php?page=plume-seo&post=7'
			);
			expect( getPostIdFromLocation() ).toBe( 7 );
			window.history.replaceState( {}, '', '/' );
		} );
	} );
} );
