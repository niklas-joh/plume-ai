/**
 * Unit tests for the shared content-gaps client.
 *
 * @see src/shared/contentGaps.js
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import {
	CONTENT_GAP_KEYS,
	fetchContentGaps,
	getContentGapsState,
	mapContentGapItems,
	normaliseContentGaps,
	resetContentGapsCache,
	useContentGaps,
} from '../../src/shared/contentGaps';

const SEO_URL = 'https://example.test/wp-admin/admin.php?page=plume-seo';
const IMAGES_URL = 'https://example.test/wp-admin/admin.php?page=plume-images';
const FLOW_URLS = { seo: SEO_URL, images: IMAGES_URL };

/**
 * Raw response in the server's shape.
 *
 * @param {Object} overrides Top-level overrides.
 * @return {Object} Response body.
 */
function rawResponse( overrides = {} ) {
	return {
		scope: 'site',
		post_types: [ 'post', 'page' ],
		total: 20,
		gaps: {
			seo_fields: {
				count: 14,
				screen: 'seo',
				first_post: {
					id: 12,
					type: 'post',
					title: 'Hello world',
					edit_url: 'https://example.test/wp-admin/post.php?post=12',
				},
			},
			meta_description: { count: 10, screen: 'seo', first_post: null },
			seo_title: { count: 4, screen: 'seo', first_post: null },
			featured_image: {
				count: 1,
				screen: 'images',
				first_post: { id: 7, type: 'page', title: 'About', edit_url: '' },
			},
		},
		computed_at: '2026-11-25T10:00:00+00:00',
		...overrides,
	};
}

describe( 'contentGaps', () => {
	beforeEach( () => {
		resetContentGapsCache();
		apiFetch.mockReset();
	} );

	describe( 'fetchContentGaps', () => {
		it( 'requests the route by path and normalises the result', async () => {
			apiFetch.mockResolvedValue( rawResponse() );
			const gaps = await fetchContentGaps();
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/plume/v1/content-gaps',
			} );
			expect( gaps.gaps.seo_fields.firstPost.editUrl ).toContain(
				'post=12'
			);
		} );

		it( 'shares one request between concurrent and later calls', async () => {
			apiFetch.mockResolvedValue( rawResponse() );
			const first = fetchContentGaps();
			const second = fetchContentGaps();
			expect( first ).toBe( second );
			await first;
			await fetchContentGaps();
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'refetches with force', async () => {
			apiFetch.mockResolvedValue( rawResponse() );
			await fetchContentGaps();
			await fetchContentGaps( { force: true } );
			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'evicts a rejected request so the next call retries', async () => {
			const error = { code: 'rest_forbidden', message: 'No' };
			apiFetch.mockRejectedValueOnce( error );
			await expect( fetchContentGaps() ).rejects.toBe( error );

			apiFetch.mockResolvedValue( rawResponse() );
			await expect( fetchContentGaps() ).resolves.not.toBeNull();
			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'resolves to null when apiFetch returns nothing usable', async () => {
			apiFetch.mockReturnValue( undefined );
			await expect( fetchContentGaps() ).resolves.toBeNull();
		} );
	} );

	describe( 'normaliseContentGaps', () => {
		it.each( [ null, undefined, 'x', 3, [], {}, { gaps: 'x' } ] )(
			'returns null for %p',
			( raw ) => {
				expect( normaliseContentGaps( raw ) ).toBeNull();
			}
		);

		it( 'keeps a well-formed response', () => {
			expect( normaliseContentGaps( rawResponse() ) ).toEqual( {
				scope: 'site',
				total: 20,
				computedAt: '2026-11-25T10:00:00+00:00',
				gaps: {
					seo_fields: {
						count: 14,
						screen: 'seo',
						firstPost: {
							id: 12,
							type: 'post',
							title: 'Hello world',
							editUrl:
								'https://example.test/wp-admin/post.php?post=12',
						},
					},
					meta_description: {
						count: 10,
						screen: 'seo',
						firstPost: null,
					},
					seo_title: { count: 4, screen: 'seo', firstPost: null },
					featured_image: {
						count: 1,
						screen: 'images',
						firstPost: {
							id: 7,
							type: 'page',
							title: 'About',
							editUrl: '',
						},
					},
				},
			} );
		} );

		it( 'coerces counts and fills missing keys', () => {
			const gaps = normaliseContentGaps( {
				scope: 'own',
				total: '5',
				gaps: {
					seo_fields: { count: -3 },
					featured_image: { count: '2' },
					seo_title: { count: 'many' },
				},
			} );
			expect( gaps.scope ).toBe( 'own' );
			expect( gaps.total ).toBe( 5 );
			expect( gaps.computedAt ).toBe( '' );
			expect( gaps.gaps.seo_fields.count ).toBe( 0 );
			expect( gaps.gaps.featured_image.count ).toBe( 2 );
			expect( gaps.gaps.seo_title.count ).toBe( 0 );
			expect( gaps.gaps.meta_description ).toEqual( {
				count: 0,
				screen: 'seo',
				firstPost: null,
			} );
			expect( gaps.gaps.featured_image.screen ).toBe( 'images' );
		} );

		it.each( [ 0, -1, 1.5, 'abc', null ] )(
			'drops a first post with the id %p',
			( id ) => {
				const raw = rawResponse();
				raw.gaps.seo_fields.first_post.id = id;
				expect(
					normaliseContentGaps( raw ).gaps.seo_fields.firstPost
				).toBeNull();
			}
		);

		it( 'treats an unknown scope as site', () => {
			expect(
				normaliseContentGaps( rawResponse( { scope: 'all' } ) ).scope
			).toBe( 'site' );
		} );
	} );

	describe( 'mapContentGapItems', () => {
		it( 'maps the display keys in order with deep links', () => {
			const items = mapContentGapItems(
				normaliseContentGaps( rawResponse() ),
				FLOW_URLS
			);
			expect( items.map( ( item ) => item.key ) ).toEqual(
				CONTENT_GAP_KEYS
			);
			expect( items[ 0 ] ).toEqual( {
				key: 'seo_fields',
				count: 14,
				screen: 'seo',
				label: '14 posts need SEO fields',
				actionLabel:
					'Start writing SEO fields, beginning with “Hello world”',
				href: `${ SEO_URL }&post=12`,
				postId: 12,
			} );
			expect( items[ 1 ] ).toMatchObject( {
				label: '1 post has no featured image',
				actionLabel:
					'Start adding featured images, beginning with “About”',
				href: `${ IMAGES_URL }&post=7`,
				postId: 7,
			} );
		} );

		it( 'follows the keys option', () => {
			const items = mapContentGapItems(
				normaliseContentGaps( rawResponse() ),
				FLOW_URLS,
				{ keys: [ 'featured_image', 'seo_fields' ] }
			);
			expect( items.map( ( item ) => item.key ) ).toEqual( [
				'featured_image',
				'seo_fields',
			] );
		} );

		it( 'drops zero counts and keys without copy', () => {
			const raw = rawResponse();
			raw.gaps.featured_image.count = 0;
			const items = mapContentGapItems(
				normaliseContentGaps( raw ),
				FLOW_URLS,
				{ keys: [ 'seo_fields', 'featured_image', 'seo_title' ] }
			);
			expect( items.map( ( item ) => item.key ) ).toEqual( [
				'seo_fields',
			] );
		} );

		it( 'links to the plain screen when there is no first post', () => {
			const raw = rawResponse();
			raw.gaps.seo_fields.first_post = null;
			const [ item ] = mapContentGapItems(
				normaliseContentGaps( raw ),
				FLOW_URLS,
				{ keys: [ 'seo_fields' ] }
			);
			expect( item.href ).toBe( SEO_URL );
			expect( item.postId ).toBeNull();
			expect( item.actionLabel ).toBe( 'Start writing SEO fields' );
		} );

		it( 'links to the plain screen for a type the lists do not show', () => {
			const raw = rawResponse();
			raw.gaps.seo_fields.first_post.type = 'product';
			const [ item ] = mapContentGapItems(
				normaliseContentGaps( raw ),
				FLOW_URLS,
				{ keys: [ 'seo_fields' ] }
			);
			expect( item.href ).toBe( SEO_URL );
			expect( item.postId ).toBeNull();
		} );

		it( 'drops an item whose screen is unavailable', () => {
			const items = mapContentGapItems(
				normaliseContentGaps( rawResponse() ),
				{ seo: '', images: IMAGES_URL }
			);
			expect( items.map( ( item ) => item.key ) ).toEqual( [
				'featured_image',
			] );
		} );

		it( 'ignores window.plumeData when flowUrls is passed', () => {
			window.plumeData = { flowUrls: { seo: 'https://other.test/' } };
			const [ item ] = mapContentGapItems(
				normaliseContentGaps( rawResponse() ),
				FLOW_URLS,
				{ keys: [ 'seo_fields' ] }
			);
			expect( item.href ).toBe( `${ SEO_URL }&post=12` );
			delete window.plumeData;
		} );

		it( 'pluralises the labels', () => {
			const raw = rawResponse();
			raw.gaps.seo_fields.count = 1;
			raw.gaps.featured_image.count = 2;
			const items = mapContentGapItems(
				normaliseContentGaps( raw ),
				FLOW_URLS
			);
			expect( items[ 0 ].label ).toBe( '1 post needs SEO fields' );
			expect( items[ 1 ].label ).toBe( '2 posts have no featured image' );
		} );

		it( 'returns [] for null gaps or missing flowUrls', () => {
			expect( mapContentGapItems( null, FLOW_URLS ) ).toEqual( [] );
			expect(
				mapContentGapItems(
					normaliseContentGaps( rawResponse() ),
					undefined
				)
			).toEqual( [] );
		} );
	} );

	describe( 'getContentGapsState', () => {
		it( 'returns null without data', () => {
			expect( getContentGapsState( null ) ).toBeNull();
		} );

		it( 'reports no posts', () => {
			expect(
				getContentGapsState(
					normaliseContentGaps( rawResponse( { total: 0 } ) )
				)
			).toBe( 'no_posts' );
		} );

		it( 'reports gaps, scoped to the keys', () => {
			const raw = rawResponse();
			raw.gaps.seo_fields.count = 0;
			const gaps = normaliseContentGaps( raw );
			expect( getContentGapsState( gaps ) ).toBe( 'has_gaps' );
			expect(
				getContentGapsState( gaps, { keys: [ 'seo_fields' ] } )
			).toBe( 'all_clear' );
		} );

		it( 'reports all clear', () => {
			const raw = rawResponse();
			Object.values( raw.gaps ).forEach( ( gap ) => {
				gap.count = 0;
			} );
			expect( getContentGapsState( normaliseContentGaps( raw ) ) ).toBe(
				'all_clear'
			);
		} );
	} );

	describe( 'useContentGaps', () => {
		let container;
		let root;
		let latest;

		function Probe() {
			latest = useContentGaps();
			return null;
		}

		beforeEach( () => {
			latest = null;
			container = document.createElement( 'div' );
			document.body.appendChild( container );
			root = createRoot( container );
		} );

		afterEach( () => {
			act( () => root.unmount() );
			document.body.removeChild( container );
		} );

		it( 'goes from loading to ready', async () => {
			apiFetch.mockResolvedValue( rawResponse() );
			act( () => root.render( <Probe /> ) );
			expect( latest.status ).toBe( 'loading' );
			await act( async () => {} );
			expect( latest.status ).toBe( 'ready' );
			expect( latest.data.total ).toBe( 20 );
			expect( latest.error ).toBeNull();
		} );

		it( 'goes from loading to error, and retry recovers', async () => {
			const error = { code: 'rest_forbidden', message: 'No' };
			apiFetch.mockRejectedValueOnce( error );
			await act( async () => root.render( <Probe /> ) );
			expect( latest.status ).toBe( 'error' );
			expect( latest.error ).toBe( error );

			apiFetch.mockResolvedValue( rawResponse() );
			act( () => latest.retry() );
			expect( latest.status ).toBe( 'loading' );
			await act( async () => {} );
			expect( latest.status ).toBe( 'ready' );
			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'treats an unusable response as an error', async () => {
			apiFetch.mockResolvedValue( { nope: true } );
			await act( async () => root.render( <Probe /> ) );
			expect( latest.status ).toBe( 'error' );
			expect( latest.error.code ).toBe( 'plume_invalid_content_gaps' );
		} );

		it( 'ignores a result that arrives after unmount', async () => {
			let resolve;
			apiFetch.mockReturnValue(
				new Promise( ( r ) => {
					resolve = r;
				} )
			);
			const spy = jest.spyOn( console, 'error' ).mockImplementation();
			act( () => root.render( <Probe /> ) );
			const before = latest;
			act( () => root.unmount() );
			await act( async () => resolve( rawResponse() ) );
			expect( latest ).toBe( before );
			expect( spy ).not.toHaveBeenCalled();
			spy.mockRestore();
			// afterEach unmounts again; give it a fresh root.
			root = createRoot( container );
		} );
	} );
} );
