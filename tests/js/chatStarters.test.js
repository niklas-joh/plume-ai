/**
 * Unit tests for the launch-screen starter builder.
 *
 * @see src/admin/components/Chat/chatStarters.js
 */
// actions.js imports icons from lucide-react (ESM); stub them as in the other Chat tests.
jest.mock( 'lucide-react', () => new Proxy( {}, { get: () => () => null } ) );

import { buildLaunchSuggestions } from '../../src/admin/components/Chat/chatStarters';
import { SEO_FIELDS_STARTER } from '../../src/admin/components/Chat/actions';

const BASE = [
	{
		id: 'write-post',
		label: 'Write a post',
		prompt: 'p0',
		requiresPost: false,
	},
	{ id: 'summarise', label: 'Summarise', prompt: 'p1', requiresPost: true },
	{
		id: 'readability',
		label: 'Readability',
		prompt: 'p2',
		requiresPost: true,
	},
];

const gaps = ( seo = {} ) => ( {
	gaps: {
		seo_fields: {
			count: 2,
			screen: 'seo',
			firstPost: {
				id: 7,
				type: 'post',
				title: 'Spring ideas',
				editUrl:
					'http://example.test/wp-admin/post.php?post=7&action=edit',
			},
			...seo,
		},
	},
} );

const ON = { seoEnabled: true, hasAttachedPost: false };

describe( 'buildLaunchSuggestions', () => {
	it( 'replaces the first post-requiring chip with the gap chip', () => {
		const result = buildLaunchSuggestions( BASE, gaps(), ON );

		expect( result ).toHaveLength( 3 );
		expect( result[ 0 ] ).toBe( BASE[ 0 ] );
		expect( result[ 2 ] ).toBe( BASE[ 2 ] );
		expect( result[ 1 ] ).toEqual( {
			id: 'gap-seo',
			label: 'Write SEO fields for “Spring ideas”',
			prompt: SEO_FIELDS_STARTER,
			requiresPost: true,
			post: {
				id: 7,
				title: 'Spring ideas',
				edit_link:
					'http://example.test/wp-admin/post.php?post=7&action=edit',
				type: 'post',
			},
		} );
	} );

	it.each( [
		[ 'no data', null ],
		[ 'no seo gap', { gaps: {} } ],
		[ 'a zero count', gaps( { count: 0 } ) ],
		[ 'no first post', gaps( { firstPost: null } ) ],
		[
			'an empty title',
			gaps( {
				firstPost: { id: 7, type: 'post', title: '', editUrl: '' },
			} ),
		],
	] )( 'returns the base chips for %s', ( _name, data ) => {
		expect( buildLaunchSuggestions( BASE, data, ON ) ).toBe( BASE );
	} );

	it( 'returns the base chips when SEO is disabled', () => {
		expect(
			buildLaunchSuggestions( BASE, gaps(), { ...ON, seoEnabled: false } )
		).toBe( BASE );
	} );

	it( 'returns the base chips when a post is already attached', () => {
		expect(
			buildLaunchSuggestions( BASE, gaps(), {
				...ON,
				hasAttachedPost: true,
			} )
		).toBe( BASE );
	} );

	it( 'returns the base chips when none requires a post', () => {
		const base = [ BASE[ 0 ] ];
		expect( buildLaunchSuggestions( base, gaps(), ON ) ).toBe( base );
	} );
} );
