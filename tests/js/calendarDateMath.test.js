/**
 * Unit tests for the Calendar date helpers.
 *
 * @see src/calendar/dateMath.js
 */
import { setSettings } from '@wordpress/date';
import {
	addDays,
	bucketByDay,
	buildMonthGrid,
	formatCivil,
	getStartOfWeek,
	gridRange,
	isMissed,
	rangePath,
	todayIso,
	weekdayHeaders,
} from '../../src/calendar/dateMath';

afterEach( () => {
	setSettings( {} );
	jest.restoreAllMocks();
} );

describe( 'buildMonthGrid', () => {
	it.each( [
		[ 'February 2026, Sunday start', 2026, 1, 0, 4 ],
		[ 'February 2026, Monday start', 2026, 1, 1, 5 ],
		[ 'March 2026, Monday start', 2026, 2, 1, 6 ],
		[ 'March 2026, Sunday start', 2026, 2, 0, 5 ],
		[ 'a 30-day month starting on the last column', 2025, 10, 0, 6 ],
		[ 'February 2027, Monday start', 2027, 1, 1, 4 ],
		[ 'leap February 2028, Sunday start', 2028, 1, 0, 5 ],
	] )( 'gives the right row count for %s', ( _, y, m, sow, rows ) => {
		expect( buildMonthGrid( y, m, sow ) ).toHaveLength( rows );
	} );

	it( 'always has 7 cells per row and flags adjacent-month days', () => {
		const weeks = buildMonthGrid( 2026, 2, 1 );
		weeks.forEach( ( week ) => expect( week ).toHaveLength( 7 ) );
		expect( weeks[ 0 ][ 0 ] ).toEqual( {
			iso: '2026-02-23',
			day: 23,
			inMonth: false,
		} );
		expect( weeks[ 0 ][ 6 ] ).toMatchObject( {
			iso: '2026-03-01',
			inMonth: true,
		} );
		expect( weeks[ 5 ][ 6 ] ).toMatchObject( {
			iso: '2026-04-05',
			inMonth: false,
		} );
	} );

	it( 'rolls December over into January', () => {
		const weeks = buildMonthGrid( 2026, 11, 0 );
		expect( gridRange( weeks ) ).toEqual( {
			first: '2026-11-29',
			last: '2027-01-02',
		} );
	} );

	it( 'starts the first row on the chosen weekday', () => {
		[ 0, 1, 6 ].forEach( ( sow ) => {
			const first = buildMonthGrid( 2026, 2, sow )[ 0 ][ 0 ].iso;
			expect( new Date( `${ first }T00:00:00Z` ).getUTCDay() ).toBe( sow );
		} );
	} );
} );

describe( 'start of week and names', () => {
	it( 'reads the WordPress setting', () => {
		setSettings( { l10n: { startOfWeek: 1 } } );
		expect( getStartOfWeek() ).toBe( 1 );
	} );

	it.each( [ [ undefined ], [ { startOfWeek: 'x' } ], [ { startOfWeek: 9 } ] ] )(
		'falls back to Sunday for %p',
		( l10n ) => {
			setSettings( { l10n } );
			expect( getStartOfWeek() ).toBe( 0 );
		}
	);

	it( 'rotates weekday headers and keeps the locale names', () => {
		setSettings( {
			l10n: { weekdays: [ 'sø', 'ma', 'ti', 'on', 'to', 'fr', 'lø' ] },
		} );
		const headers = weekdayHeaders( 1 );
		expect( headers.map( ( h ) => h.full ) ).toEqual( [
			'ma',
			'ti',
			'on',
			'to',
			'fr',
			'lø',
			'sø',
		] );
	} );

	it( 'does not throw without locale data', () => {
		setSettings( { l10n: undefined } );
		expect( weekdayHeaders( 0 ) ).toHaveLength( 7 );
	} );
} );

describe( 'dates', () => {
	it( 'adds days across month ends', () => {
		expect( addDays( '2026-02-28', 1 ) ).toBe( '2026-03-01' );
		expect( addDays( '2026-01-01', -1 ) ).toBe( '2025-12-31' );
	} );

	it( 'formats a civil date without shifting the day', () => {
		setSettings( { timezone: { offset: 13 } } );
		expect( formatCivil( '2026-03-05', 'j F Y' ) ).toBe( '5 March 2026' );
		setSettings( { timezone: { offset: -11 } } );
		expect( formatCivil( '2026-03-05', 'j F Y' ) ).toBe( '5 March 2026' );
	} );

	it( 'formats a site-local time as written', () => {
		expect( formatCivil( '2026-03-05T23:30:00', 'H:i' ) ).toBe( '23:30' );
	} );

	it( 'gives today in the site zone, not the browser zone', () => {
		jest.spyOn( Date, 'now' ).mockReturnValue( Date.UTC( 2026, 2, 15, 23, 0 ) );
		setSettings( { timezone: { offset: 13 } } );
		expect( todayIso() ).toBe( '2026-03-16' );
	} );
} );

describe( 'isMissed', () => {
	const now = Date.UTC( 2026, 2, 15, 12 );
	const post = ( status, gmt ) => ( { status, date_gmt: gmt } );

	it( 'is true for a scheduled post whose time has gone, boundary included', () => {
		expect( isMissed( post( 'future', '2026-03-15T11:59:59' ), now ) ).toBe( true );
		expect( isMissed( post( 'future', '2026-03-15T12:00:00' ), now ) ).toBe( true );
	} );

	it( 'is false for a future time and for other statuses', () => {
		expect( isMissed( post( 'future', '2026-03-15T12:00:01' ), now ) ).toBe( false );
		expect( isMissed( post( 'publish', '2026-03-01T09:00:00' ), now ) ).toBe( false );
		expect( isMissed( post( 'draft', '2026-03-01T09:00:00' ), now ) ).toBe( false );
	} );
} );

describe( 'bucketByDay', () => {
	it( 'uses the site-local date, ordered by time within a day', () => {
		const days = bucketByDay( [
			{ id: 2, date: '2026-03-05T23:30:00', date_gmt: '2026-03-05T10:30:00' },
			{ id: 1, date: '2026-03-05T08:00:00', date_gmt: '2026-03-04T19:00:00' },
			{ id: 3, date: '2026-03-06T00:10:00', date_gmt: '2026-03-05T11:10:00' },
		] );
		expect( [ ...days.keys() ] ).toEqual( [ '2026-03-05', '2026-03-06' ] );
		expect( days.get( '2026-03-05' ).map( ( p ) => p.id ) ).toEqual( [ 1, 2 ] );
	} );
} );

describe( 'rangePath', () => {
	const query = ( path ) => new URL( path, 'https://x.test' ).searchParams;

	it( 'asks core for every status with suffix-free, padded bounds', () => {
		const q = query( rangePath( '2026-02-23', '2026-04-05' ) );
		expect( q.get( 'after' ) ).toBe( '2026-02-22T00:00:00' );
		expect( q.get( 'before' ) ).toBe( '2026-04-06T23:59:59' );
		expect( q.get( 'status' ) ).toBe( 'publish,future,draft,pending,private' );
		expect( q.get( 'context' ) ).toBe( 'edit' );
		expect( q.get( 'per_page' ) ).toBe( '100' );
		expect( q.get( 'orderby' ) ).toBe( 'date' );
		expect( q.has( 'author' ) ).toBe( false );
	} );

	it( 'limits to the user\'s own posts without edit_others_posts', () => {
		const q = query(
			rangePath( '2026-03-01', '2026-03-31', {
				canEditOthers: false,
				userId: 7,
				page: 2,
			} )
		);
		expect( q.get( 'author' ) ).toBe( '7' );
		expect( q.get( 'page' ) ).toBe( '2' );
	} );
} );

describe( 'the real @wordpress/date contract formatCivil relies on', () => {
	it( 'prints the clock reading unchanged with a +00:00 offset, whatever the site zone', () => {
		const actual = jest.requireActual( '@wordpress/date' );
		const before = actual.getSettings();
		actual.setSettings( {
			...before,
			timezone: { ...before.timezone, offset: 10, string: 'Australia/Sydney' },
		} );
		try {
			expect(
				actual.dateI18n( 'Y-m-d H:i', new Date( Date.UTC( 2026, 2, 29, 23, 30 ) ), '+00:00' )
			).toBe( '2026-03-29 23:30' );
		} finally {
			actual.setSettings( before );
		}
	} );
} );
