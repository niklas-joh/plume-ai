/**
 * Unit tests for the home's starters, the voice line and the relative date.
 *
 * @see src/admin/home/starters.js
 * @see src/admin/home/voiceLine.js
 * @see src/admin/home/relativeDate.js
 */
import { buildStarters } from '../../src/admin/home/starters';
import { voiceLine } from '../../src/admin/home/voiceLine';
import { relativeDate } from '../../src/admin/home/relativeDate';

jest.mock( 'lucide-react', () => new Proxy( {}, { get: () => () => null } ) );

const GAPS = {
	gaps: {
		seo_fields: {
			count: 2,
			firstPost: {
				id: 42,
				type: 'post',
				title: 'Spring ideas',
				editUrl: '/wp-admin/post.php?post=42&action=edit',
			},
		},
	},
};

const seoRow = ( lists ) =>
	lists
		.find( ( list ) => list.id === 'check' )
		.rows.find( ( row ) => row.id === 'seo' );

describe( 'buildStarters', () => {
	it( 'offers the page starters only where chat can make pages', () => {
		const rows = ( options ) =>
			buildStarters( null, options )[ 0 ].rows.map( ( row ) => row.id );

		expect( rows( { canMakePage: true } ) ).toEqual(
			expect.arrayContaining( [ 'page', 'change-page' ] )
		);
		expect( rows( {} ) ).not.toContain( 'page' );
		expect( rows( {} ) ).not.toContain( 'change-page' );
	} );

	it( 'has three lists of three starters, none naming images or pages', () => {
		const lists = buildStarters( null );

		expect( lists.map( ( list ) => list.id ) ).toEqual( [
			'write',
			'improve',
			'check',
		] );
		for ( const list of lists ) {
			expect( list.rows ).toHaveLength( 3 );
			for ( const row of list.rows ) {
				expect( row.label ).not.toMatch( /image|page/i );
				expect( row.text.trim() ).not.toBe( '' );
			}
		}
	} );

	it( 'asks for a post on everything but writing', () => {
		const [ write, ...others ] = buildStarters( null );

		expect( write.rows.some( ( row ) => row.needsPost ) ).toBe( false );
		for ( const list of others ) {
			expect( list.rows.every( ( row ) => row.needsPost ) ).toBe( true );
		}
	} );

	it( 'marks the two rows that write a whole post', () => {
		const [ write ] = buildStarters( null );

		expect( write.rows.map( ( row ) => [ row.id, row.starter ] ) ).toEqual(
			[
				[ 'topic', 'write_post' ],
				[ 'outline', undefined ],
				[ 'notes', 'write_post' ],
			]
		);
	} );

	it( 'adds an add-on’s rows to the end of their own list', () => {
		const lists = buildStarters( null, {
			added: [
				{ list: 'improve', label: 'We moved', text: 'We moved to ' },
				{ list: 'nowhere', label: 'Lost', text: 'Lost ' },
			],
		} );
		const improve = lists.find( ( list ) => list.id === 'improve' ).rows;

		expect( improve ).toHaveLength( 4 );
		expect( improve[ 3 ] ).toMatchObject( {
			label: 'We moved',
			text: 'We moved to ',
		} );
		expect( lists.flatMap( ( list ) => list.rows ) ).toHaveLength( 10 );
	} );

	it( 'offers neither when a post may not be drafted', () => {
		const [ write ] = buildStarters( null, { canDraft: false } );

		expect( write.rows.map( ( row ) => row.id ) ).toEqual( [ 'outline' ] );
	} );

	it( 'names the post that lacks SEO details and brings it along', () => {
		const row = seoRow( buildStarters( GAPS, { seoEnabled: true } ) );

		expect( row.label ).toBe( 'Write SEO details for “Spring ideas”' );
		expect( row.post ).toEqual( {
			id: 42,
			title: 'Spring ideas',
			edit_link: '/wp-admin/post.php?post=42&action=edit',
			type: 'post',
		} );
	} );

	it( 'stays general while SEO details are unavailable', () => {
		const row = seoRow( buildStarters( GAPS, { seoEnabled: false } ) );

		expect( row.label ).toBe( 'Write SEO details for a post' );
		expect( row.post ).toBeUndefined();
	} );
} );

describe( 'voiceLine', () => {
	it( 'names the saved voice and the site language', () => {
		expect(
			voiceLine( { saved: true, language: '', locale: 'en_GB' } )
		).toBe( 'Using your saved voice and British English.' );
	} );

	it( 'prefers the owner’s own words for the language', () => {
		expect(
			voiceLine( {
				saved: true,
				language: 'plain Swedish',
				locale: 'en_GB',
			} )
		).toBe( 'Using your saved voice and plain Swedish.' );
	} );

	it( 'says only the language without a saved voice', () => {
		expect(
			voiceLine( { saved: false, language: '', locale: 'en_GB' } )
		).toBe( 'Writing in British English.' );
	} );

	it( 'leaves the language out when it cannot be named', () => {
		expect( voiceLine( { saved: true, locale: '' } ) ).toBe(
			'Using your saved voice.'
		);
		expect( voiceLine( { saved: false, locale: '' } ) ).toBe( '' );
		expect( voiceLine( undefined ) ).toBe( '' );
	} );
} );

describe( 'relativeDate', () => {
	const now = new Date( '2026-12-10T12:00:00' ).getTime();
	const ago = ( value ) => relativeDate( value, now, 'en' );

	it( 'counts in the largest unit that fits', () => {
		expect( ago( '2026-12-10 01:00:00' ) ).toBe( 'today' );
		expect( ago( '2026-12-09 23:00:00' ) ).toBe( 'yesterday' );
		expect( ago( '2026-12-07 12:00:00' ) ).toBe( '3 days ago' );
		expect( ago( '2026-11-26 12:00:00' ) ).toBe( '2 weeks ago' );
		expect( ago( '2026-10-01 12:00:00' ) ).toBe( '2 months ago' );
	} );

	it( 'says nothing without a readable date', () => {
		expect( ago( undefined ) ).toBe( '' );
		expect( ago( 'soon' ) ).toBe( '' );
	} );
} );
