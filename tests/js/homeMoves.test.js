/**
 * Unit tests for the home screen rules.
 *
 * @see src/admin/dashboard/homeMoves.js
 */
import {
	MAX_MOVES,
	buildMoves,
	buildSteps,
	costOf,
	favouriteRows,
	normalisePrefs,
} from '../../src/admin/dashboard/homeMoves';

const NOW = 1_800_000_000;
const DAY = 86400;

const action = ( id, step = 'generic' ) => ( {
	id,
	step,
	title: `Title of ${ id }`,
	url: `https://example.test/wp-admin/admin.php?page=${ id }`,
} );
const ACTIONS = [
	action( 'write-post', 'generator' ),
	action( 'plan-calendar' ),
	action( 'fill-seo-fields', 'seo' ),
	action( 'create-image', 'images' ),
];
const gaps = ( seo = 0, images = 0, total = 10 ) => ( {
	total,
	gaps: { seo_fields: { count: seo }, featured_image: { count: images } },
} );
const signals = ( over = {} ) => ( {
	meter: 'managed',
	voiceSet: true,
	voiceUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings&tab=voice',
	posts: { publish: 5, draft: 0, future: 0, daysSincePublished: 2 },
	averages: {},
	creditsLeft: null,
	...over,
} );
const moves = ( over = {} ) =>
	buildMoves( {
		signals: signals(),
		gaps: gaps(),
		actions: ACTIONS,
		prefs: normalisePrefs( {} ),
		settingsUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings',
		now: NOW,
		...over,
	} );
const ids = ( list ) => list.map( ( m ) => m.id );

describe( 'normalisePrefs', () => {
	it( 'gives the full shape for nothing, junk and PHP empty maps', () => {
		const empty = {
			pinned: [],
			uses: {},
			dismissed: {},
			setupHidden: false,
			proDismissed: false,
		};
		expect( normalisePrefs( undefined ) ).toEqual( empty );
		expect( normalisePrefs( 'x' ) ).toEqual( empty );
		expect( normalisePrefs( { uses: [], dismissed: [], pinned: {} } ) ).toEqual( empty );
	} );

	it( 'keeps real values and drops bad counts', () => {
		expect(
			normalisePrefs( {
				pinned: [ 'a', 3 ],
				uses: { a: '4', b: 0, c: 'x' },
				setupHidden: true,
			} )
		).toMatchObject( { pinned: [ 'a' ], uses: { a: 4 }, setupHidden: true } );
	} );
} );

describe( 'costOf', () => {
	it( 'is free with no credit feature', () => {
		expect( costOf( signals(), null ) ).toEqual( { kind: 'free' } );
	} );

	it( 'is the own key when the site is not metered', () => {
		expect( costOf( signals( { meter: 'own' } ), { feature: 'seo', units: 3 } ) ).toEqual( { kind: 'own' } );
	} );

	it( 'names the connected provider for writing a post, with no credit figures', () => {
		const connected = signals( { connected: true, averages: { generator: 4 } } );
		expect( costOf( connected, { feature: 'generator', units: 1 } ) ).toEqual( { kind: 'connected' } );
	} );

	it( 'keeps SEO fields and images metered on a connected site, because they can still use credits', () => {
		const connected = signals( { connected: true, averages: { seo: 2.5, images: null } } );
		expect( costOf( connected, { feature: 'seo', units: 3 } ) ).toEqual( { kind: 'estimate', credits: 8 } );
		expect( costOf( connected, { feature: 'images', units: 3 } ) ).toEqual( { kind: 'unknown' } );
	} );

	it( 'multiplies a measured average and rounds up', () => {
		expect(
			costOf( signals( { averages: { seo: 2.5 } } ), { feature: 'seo', units: 3 } )
		).toEqual( { kind: 'estimate', credits: 8 } );
	} );

	it( 'shows no number without a measurement', () => {
		expect( costOf( signals( { averages: { seo: null } } ), { feature: 'seo', units: 3 } ) ).toEqual( { kind: 'unknown' } );
		expect( costOf( signals(), { feature: 'images', units: 3 } ) ).toEqual( { kind: 'unknown' } );
	} );
} );

describe( 'buildMoves', () => {
	it( 'offers nothing for a healthy site', () => {
		expect( moves() ).toEqual( [] );
	} );

	it( 'ranks by priority, highest first', () => {
		const list = moves( {
			signals: signals( {
				voiceSet: false,
				posts: { publish: 5, draft: 2, future: 0, daysSincePublished: 30 },
			} ),
			gaps: gaps( 14, 6 ),
		} );
		expect( ids( list ) ).toEqual( [
			'set-voice',
			'fix-seo',
			'schedule-drafts',
			'add-images',
			'write-again',
		] );
	} );

	it( 'offers the first post to an empty site, above everything', () => {
		const list = moves( {
			signals: signals( { voiceSet: false, posts: { publish: 0, draft: 0, future: 0, daysSincePublished: null } } ),
			gaps: gaps( 0, 0, 0 ),
		} );
		expect( ids( list ) ).toEqual( [ 'first-post', 'set-voice' ] );
	} );

	it( 'never offers more than five', () => {
		expect( MAX_MOVES ).toBe( 5 );
		expect(
			moves( {
				signals: signals( { voiceSet: false, posts: { publish: 0, draft: 4, future: 0, daysSincePublished: 40 } } ),
				gaps: gaps( 3, 3 ),
			} ).length
		).toBeLessThanOrEqual( 5 );
	} );

	it( 'needs the action to be visible, so a module that is off removes its move', () => {
		const list = moves( {
			gaps: gaps( 14, 6 ),
			actions: ACTIONS.filter( ( a ) => a.id !== 'fill-seo-fields' ),
		} );
		expect( ids( list ) ).toEqual( [ 'add-images' ] );
	} );

	it( 'offers the voice only when the person can open Settings', () => {
		expect(
			ids( moves( { signals: signals( { voiceSet: false, voiceUrl: '' } ) } ) )
		).toEqual( [] );
	} );

	it( 'leaves out counts that are not known yet', () => {
		expect( moves( { gaps: null } ) ).toEqual( [] );
	} );

	it( 'hides a move for fourteen days after Not now, then brings it back', () => {
		const prefs = normalisePrefs( { dismissed: { 'fix-seo': NOW - 13 * DAY } } );
		expect( ids( moves( { gaps: gaps( 4 ), prefs } ) ) ).toEqual( [] );
		const old = normalisePrefs( { dismissed: { 'fix-seo': NOW - 15 * DAY } } );
		expect( ids( moves( { gaps: gaps( 4 ), prefs: old } ) ) ).toEqual( [ 'fix-seo' ] );
	} );

	it( 'does not suggest writing again within two weeks', () => {
		const fresh = signals( { posts: { publish: 5, draft: 0, future: 0, daysSincePublished: 14 } } );
		expect( ids( moves( { signals: fresh } ) ) ).toEqual( [] );
	} );

	it( 'carries the destination, step and cost of the action it starts', () => {
		const [ move ] = moves( {
			signals: signals( { averages: { seo: 3 } } ),
			gaps: gaps( 14 ),
		} );
		expect( move ).toMatchObject( {
			id: 'fix-seo',
			url: ACTIONS[ 2 ].url,
			step: 'seo',
			actionId: 'fill-seo-fields',
			cost: { kind: 'estimate', credits: 42 },
			short: null,
			title: 'Fix the 14 posts with no search listing',
		} );
	} );

	it( 'offers the own key when the estimate is more than the credits left', () => {
		const [ move ] = moves( {
			signals: signals( { averages: { seo: 3 }, creditsLeft: 10 } ),
			gaps: gaps( 14 ),
		} );
		expect( move ).toMatchObject( {
			button: 'Add my own key',
			url: 'https://example.test/wp-admin/admin.php?page=plume-settings',
			step: 'settings',
			actionId: null,
			short: { needs: 42, left: 10 },
		} );
	} );

	it( 'keeps the action when the credits left are enough, or not known', () => {
		const enough = moves( { signals: signals( { averages: { seo: 3 }, creditsLeft: 50 } ), gaps: gaps( 14 ) } );
		expect( enough[ 0 ].short ).toBeNull();
		const unknown = moves( { signals: signals( { averages: { seo: 3 }, creditsLeft: null } ), gaps: gaps( 14 ) } );
		expect( unknown[ 0 ].short ).toBeNull();
	} );

	it( 'never mentions Pro in any move', () => {
		const list = moves( {
			signals: signals( { voiceSet: false, posts: { publish: 5, draft: 2, future: 0, daysSincePublished: 30 } } ),
			gaps: gaps( 14, 6 ),
		} );
		expect( JSON.stringify( list ) ).not.toMatch( /pro\b/i );
	} );
} );

describe( 'buildSteps', () => {
	it( 'ticks each step from site state', () => {
		const steps = buildSteps( {
			signals: signals( {
				voiceSet: true,
				posts: { publish: 1, draft: 0, future: 1, daysSincePublished: 1 },
			} ),
			gaps: gaps( 0, 3 ),
			actions: ACTIONS,
		} );
		expect( steps.map( ( s ) => [ s.id, s.done ] ) ).toEqual( [
			[ 'first-post', true ],
			[ 'set-voice', true ],
			[ 'seo-listings', true ],
			[ 'add-images', false ],
			[ 'schedule-post', true ],
		] );
	} );

	it( 'does not tick a gap step on a site with no posts', () => {
		const steps = buildSteps( { signals: signals(), gaps: gaps( 0, 0, 0 ), actions: ACTIONS } );
		expect( steps.find( ( s ) => s.id === 'seo-listings' ).done ).toBe( false );
	} );

	it( 'leaves out steps it cannot observe or the person cannot do', () => {
		const steps = buildSteps( {
			signals: signals( { voiceUrl: '' } ),
			gaps: null,
			actions: ACTIONS.filter( ( a ) => a.id !== 'plan-calendar' ),
		} );
		expect( steps.map( ( s ) => s.id ) ).toEqual( [ 'first-post' ] );
	} );
} );

describe( 'favouriteRows', () => {
	it( 'offers our picks, labelled as such, before anything is used', () => {
		const { kind, rows } = favouriteRows( { actions: ACTIONS, prefs: normalisePrefs( {} ) } );
		expect( kind ).toBe( 'starting' );
		expect( rows.map( ( r ) => [ r.action.id, r.note ] ) ).toEqual( [
			[ 'write-post', 'our pick' ],
			[ 'fill-seo-fields', 'our pick' ],
			[ 'create-image', 'our pick' ],
		] );
	} );

	it( 'puts pinned first, then most used, and counts every use', () => {
		const { kind, rows } = favouriteRows( {
			actions: ACTIONS,
			prefs: normalisePrefs( {
				pinned: [ 'create-image' ],
				uses: { 'fill-seo-fields': 18, 'write-post': 2, 'create-image': 40, 'gone-action': 99 },
			} ),
		} );
		expect( kind ).toBe( 'favourites' );
		expect( rows.map( ( r ) => [ r.action.id, r.note ] ) ).toEqual( [
			[ 'create-image', 'pinned' ],
			[ 'fill-seo-fields', 'used 18 times' ],
			[ 'write-post', 'used 2 times' ],
		] );
	} );

	it( 'drops a pinned action that is no longer visible', () => {
		const { kind } = favouriteRows( { actions: ACTIONS, prefs: normalisePrefs( { pinned: [ 'gone' ] } ) } );
		expect( kind ).toBe( 'starting' );
	} );
} );
