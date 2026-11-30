/**
 * Unit tests for the onboarding first-result picker.
 *
 * Uses the real content-gaps helpers, so a change to their API fails here.
 *
 * @see src/admin/dashboard/firstResultState.js
 */
import { normaliseContentGaps } from '../../src/shared/contentGaps';
import {
	FIRST_RESULT_KEYS,
	pickFirstResult,
} from '../../src/admin/dashboard/firstResultState';

const SEO_URL = 'https://example.test/wp-admin/admin.php?page=plume-seo';
const FLOW_URLS = {
	seo: SEO_URL,
	images: 'https://example.test/wp-admin/admin.php?page=plume-images',
};

/**
 * Normalised gaps built from a raw response in the server's shape.
 *
 * @param {Object} [options]
 * @param {number} [options.total]     Posts counted.
 * @param {number} [options.seo]       Posts missing SEO fields.
 * @param {?Object} [options.firstPost] Raw first_post for seo_fields.
 * @param {number} [options.images]    Posts missing a featured image.
 * @return {Object} normaliseContentGaps() output.
 */
function gaps( {
	total = 20,
	seo = 14,
	firstPost = { id: 12, type: 'post', title: 'Spring menu' },
	images = 0,
} = {} ) {
	return normaliseContentGaps( {
		scope: 'site',
		total,
		gaps: {
			seo_fields: { count: seo, screen: 'seo', first_post: firstPost },
			featured_image: {
				count: images,
				screen: 'images',
				first_post: images
					? { id: 30, type: 'post', title: 'No image' }
					: null,
			},
		},
	} );
}

const ready = ( data ) => ( { status: 'ready', data } );
const pick = ( hook, context = {} ) =>
	pickFirstResult( hook, {
		connection: 'plugin',
		creditStatus: null,
		flowUrls: FLOW_URLS,
		...context,
	} );

describe( 'pickFirstResult', () => {
	it( 'only looks at SEO fields', () => {
		expect( FIRST_RESULT_KEYS ).toEqual( [ 'seo_fields' ] );
	} );

	it( 'reports loading while the request runs', () => {
		expect( pick( { status: 'loading', data: null } ).kind ).toBe(
			'loading'
		);
	} );

	it( 'picks the first post missing SEO fields, with a deep link', () => {
		const result = pick( ready( gaps() ) );
		expect( result.kind ).toBe( 'seo' );
		expect( result.count ).toBe( 14 );
		expect( result.postId ).toBe( 12 );
		expect( result.title ).toBe( 'Spring menu' );
		const url = new URL( result.href );
		expect( url.searchParams.get( 'page' ) ).toBe( 'plume-seo' );
		expect( url.searchParams.get( 'post' ) ).toBe( '12' );
	} );

	it( 'never offers a list link when no post can be opened', () => {
		const result = pick( ready( gaps( { firstPost: null } ) ) );
		expect( result.kind ).toBe( 'no_gaps' );
		expect( result.allClear ).toBe( false );
		expect( result.href ).toBeUndefined();
	} );

	it( 'falls back when the SEO screen URL is unavailable', () => {
		const result = pick( ready( gaps() ), {
			flowUrls: { seo: '', images: FLOW_URLS.images },
		} );
		expect( result.kind ).toBe( 'no_gaps' );
		expect( result.allClear ).toBe( false );
	} );

	it( 'ignores image gaps (SEO only)', () => {
		const result = pick( ready( gaps( { seo: 0, images: 5 } ) ) );
		expect( result.kind ).toBe( 'no_gaps' );
		expect( result.allClear ).toBe( true );
		expect( result.total ).toBe( 20 );
	} );

	it( 'reports no posts when the site has none', () => {
		expect(
			pick( ready( gaps( { total: 0, seo: 0, firstPost: null } ) ) ).kind
		).toBe( 'no_posts' );
	} );

	it( 'reports all clear when every count is 0', () => {
		const result = pick( ready( gaps( { seo: 0, firstPost: null } ) ) );
		expect( result.kind ).toBe( 'no_gaps' );
		expect( result.allClear ).toBe( true );
	} );

	it.each( [
		[ 'an error', { status: 'error', data: null } ],
		[ 'a ready status without data', { status: 'ready', data: null } ],
		[ 'no hook state', undefined ],
	] )( 'is unavailable for %s', ( _label, hook ) => {
		expect( pick( hook ).kind ).toBe( 'unavailable' );
	} );

	it.each( [
		[ 'plugin', { percent_used: 100 }, true ],
		[ 'plugin', { percent_used: 140 }, true ],
		[ 'plugin', { percent_used: 99 }, false ],
		[ 'plugin', null, false ],
		[ 'own_key', { percent_used: 100 }, false ],
	] )(
		'sets outOfCredits for %s with %j to %s',
		( connection, creditStatus, expected ) => {
			const result = pick( ready( gaps() ), {
				connection,
				creditStatus,
			} );
			expect( result.outOfCredits ).toBe( expected );
		}
	);

	it( 'sets outOfCredits on the fallback states too', () => {
		const result = pick(
			{ status: 'error', data: null },
			{ creditStatus: { percent_used: 100 } }
		);
		expect( result.outOfCredits ).toBe( true );
	} );
} );
