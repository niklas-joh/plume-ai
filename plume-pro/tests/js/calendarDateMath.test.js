/**
 * Unit tests for the Calendar date helpers.
 *
 * @see plume-pro/src/calendar/dateMath.js
 */
import { setSettings } from '@wordpress/date';
import {
	addDays,
	bucketByDay,
	buildMonthGrid,
	formatCivil,
	getStartOfWeek,
	gridRange,
	isAheadEnough,
	isMissed,
	isUndatedDraft,
	localToMs,
	nextWriteTime,
	rangePath,
	editedLabel,
	todayIso,
	trayPath,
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

// Shapes of `GET /wp/v2/posts?context=edit&_fields=id,status,date,date_gmt,modified`
// for the four kinds of post the tray must tell apart. For a draft that was never
// given a date core stores no GMT date, so `date` is null while `date_gmt` is
// shimmed from the local date. tests/Integration/Admin/CalendarRestTest.php
// checks these shapes against real WordPress.
const FIXTURES = {
	undatedNull: {
		id: 1,
		status: 'draft',
		date: null,
		date_gmt: '2026-12-14T10:15:00',
		modified: '2026-12-14T10:15:00',
	},
	undatedEqualsModified: {
		id: 2,
		status: 'draft',
		date: '2026-12-14T10:15:00',
		date_gmt: '2026-12-14T09:15:00',
		modified: '2026-12-14T10:15:00',
	},
	datedDraft: {
		id: 3,
		status: 'draft',
		date: '2026-12-24T09:00:00',
		date_gmt: '2026-12-24T08:00:00',
		modified: '2026-12-14T10:15:00',
	},
	pendingUndated: {
		id: 4,
		status: 'pending',
		date: null,
		date_gmt: '2026-12-13T08:00:00',
		modified: '2026-12-13T08:00:00',
	},
	scheduled: {
		id: 5,
		status: 'future',
		date: '2026-12-24T09:00:00',
		date_gmt: '2026-12-24T08:00:00',
		modified: '2026-12-14T10:15:00',
	},
	published: {
		id: 6,
		status: 'publish',
		date: '2026-12-10T09:00:00',
		date_gmt: '2026-12-10T08:00:00',
		modified: '2026-12-10T09:00:00',
	},
};

describe( 'isUndatedDraft', () => {
	it( 'is true for a draft whose date is null', () => {
		expect( isUndatedDraft( FIXTURES.undatedNull ) ).toBe( true );
	} );

	it( 'is true for a draft whose date equals its modified time', () => {
		expect( isUndatedDraft( FIXTURES.undatedEqualsModified ) ).toBe( true );
	} );

	it( 'allows two seconds between date and modified, because core reads the clock twice', () => {
		const base = { ...FIXTURES.undatedEqualsModified, modified: '2026-03-12T07:00:00' };
		expect( isUndatedDraft( { ...base, date: '2026-03-12T07:00:01' } ) ).toBe( true );
		expect( isUndatedDraft( { ...base, date: '2026-03-12T07:00:02' } ) ).toBe( true );
		expect( isUndatedDraft( { ...base, date: '2026-03-12T07:00:03' } ) ).toBe( false );
		expect( isUndatedDraft( { ...base, date: '2026-03-12T06:59:58' } ) ).toBe( true );
	} );

	it( 'is true for a pending post with no date', () => {
		expect( isUndatedDraft( FIXTURES.pendingUndated ) ).toBe( true );
	} );

	it( 'is false for a draft with a date of its own', () => {
		expect( isUndatedDraft( FIXTURES.datedDraft ) ).toBe( false );
	} );

	it( 'is false for scheduled and published posts, even when date equals modified', () => {
		expect( isUndatedDraft( FIXTURES.scheduled ) ).toBe( false );
		expect( isUndatedDraft( FIXTURES.published ) ).toBe( false );
		expect(
			isUndatedDraft( { ...FIXTURES.published, date: FIXTURES.published.modified } )
		).toBe( false );
	} );

	it( 'does not use date_gmt, which core fills in for every draft', () => {
		expect( FIXTURES.undatedNull.date_gmt ).not.toBeNull();
		expect( isUndatedDraft( FIXTURES.undatedNull ) ).toBe( true );
	} );
} );

describe( 'nextWriteTime', () => {
	// 15 December 2026 on the site clock; the stub site is UTC.
	const at = ( h, m ) => Date.UTC( 2026, 11, 15, h, m );
	const TODAY = '2026-12-15';

	it( 'offers 09:00 on a future day', () => {
		expect( nextWriteTime( '2026-12-16', TODAY, at( 22, 0 ) ) ).toBe( '09:00' );
	} );

	it( 'offers nothing on a past day', () => {
		expect( nextWriteTime( '2026-12-14', TODAY, at( 8, 0 ) ) ).toBe( '' );
	} );

	it( 'offers 09:00 today while it is at least ten minutes away', () => {
		expect( nextWriteTime( TODAY, TODAY, at( 8, 50 ) ) ).toBe( '09:00' );
		expect( nextWriteTime( TODAY, TODAY, at( 6, 12 ) ) ).toBe( '09:00' );
	} );

	it( 'offers the next quarter hour, at least ten minutes ahead, once 09:00 is close or past', () => {
		expect( nextWriteTime( TODAY, TODAY, at( 8, 51 ) ) ).toBe( '09:15' );
		expect( nextWriteTime( TODAY, TODAY, at( 9, 30 ) ) ).toBe( '09:45' );
		expect( nextWriteTime( TODAY, TODAY, at( 14, 5 ) ) ).toBe( '14:15' );
		expect( nextWriteTime( TODAY, TODAY, at( 14, 6 ) ) ).toBe( '14:30' );
	} );

	it( 'offers nothing today once the next quarter hour would be tomorrow', () => {
		expect( nextWriteTime( TODAY, TODAY, at( 23, 50 ) ) ).toBe( '' );
		expect( nextWriteTime( TODAY, TODAY, at( 23, 55 ) ) ).toBe( '' );
	} );

	it( 'reads the clock of the site, not of UTC', () => {
		setSettings( { timezone: { offset: 13 } } );
		// 20:00 UTC is 09:00 on the next day in a +13 site.
		const now = Date.UTC( 2026, 11, 14, 20, 30 );
		expect( nextWriteTime( '2026-12-15', '2026-12-15', now ) ).toBe( '09:45' );
	} );
} );

describe( 'editedLabel', () => {
	it( 'says today and yesterday, otherwise the date in the site format', () => {
		expect( editedLabel( '2026-12-15', '2026-12-15' ) ).toBe( 'edited today' );
		expect( editedLabel( '2026-12-14', '2026-12-15' ) ).toBe( 'edited yesterday' );
		expect( editedLabel( '2026-12-01', '2026-12-15' ) ).toBe( 'edited 1 December 2026' );
	} );
} );

describe( 'trayPath', () => {
	const query = ( path ) => new URLSearchParams( path.split( '?' )[ 1 ] );

	it( 'asks for drafts and pending posts, newest edit first, without a date filter', () => {
		const q = query( trayPath() );
		expect( q.get( 'status' ) ).toBe( 'draft,pending' );
		expect( q.get( 'orderby' ) ).toBe( 'modified' );
		expect( q.get( 'order' ) ).toBe( 'desc' );
		expect( q.get( 'per_page' ) ).toBe( '100' );
		expect( q.get( 'context' ) ).toBe( 'edit' );
		expect( q.has( 'after' ) ).toBe( false );
		expect( q.has( 'before' ) ).toBe( false );
		expect( q.has( 'author' ) ).toBe( false );
	} );

	it( 'limits to the user\'s own posts without edit_others_posts', () => {
		const q = query( trayPath( { canEditOthers: false, userId: 7, page: 3 } ) );
		expect( q.get( 'author' ) ).toBe( '7' );
		expect( q.get( 'page' ) ).toBe( '3' );
	} );
} );

describe( 'localToMs and isAheadEnough', () => {
	const NOW = Date.UTC( 2026, 2, 15, 12 );

	it.each( [
		[ 'UTC', 0, '2026-03-15T12:00:00', NOW ],
		[ 'UTC-12', -12, '2026-03-15T00:00:00', NOW ],
		[ 'UTC+5.75', 5.75, '2026-03-15T17:45:00', NOW ],
		[ 'UTC+14', 14, '2026-03-16T02:00:00', NOW ],
	] )( 'reads a local time in %s', ( _name, offset, local, expected ) => {
		setSettings( { timezone: { offset } } );
		expect( localToMs( local ) ).toBe( expected );
	} );

	it( 'needs the full lead time', () => {
		expect( isAheadEnough( '2026-03-15T12:05:00', NOW, 5 ) ).toBe( true );
		expect( isAheadEnough( '2026-03-15T12:04:59', NOW, 5 ) ).toBe( false );
	} );
} );
