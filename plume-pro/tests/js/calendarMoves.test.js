/**
 * Unit tests for the pure move rules of the Calendar screen.
 *
 * @see plume-pro/src/calendar/moves.js
 */
import { setSettings } from '@wordpress/date';
import {
	buildPatch,
	canDropOn,
	canMovePosts,
	isMovable,
	targetDateTime,
	undoPatch,
	undoRecord,
	undoTooLate,
} from '../../src/calendar/moves';

const NOW = Date.UTC( 2026, 2, 15, 12 ); // 15 March 2026, 12:00 UTC.
const LEAD = 5;

const scheduled = {
	id: 1,
	status: 'future',
	date: '2026-03-20T10:30:00',
	modified: '2026-03-01T08:00:00',
};
const dated = { ...scheduled, status: 'draft' };
const undated = {
	id: 2,
	status: 'draft',
	date: '2026-03-12T07:00:00',
	modified: '2026-03-12T07:00:01',
};

afterEach( () => setSettings( {} ) );

describe( 'canMovePosts', () => {
	it( 'needs the server flag and a finite lead time', () => {
		expect( canMovePosts( { canMove: true, minLeadMinutes: 5 } ) ).toBe( true );
		expect( canMovePosts( { canMove: false, minLeadMinutes: 5 } ) ).toBe( false );
		expect( canMovePosts( { canMove: true } ) ).toBe( false );
		expect( canMovePosts( { canMove: true, minLeadMinutes: '5' } ) ).toBe( false );
		expect( canMovePosts( { canMove: true, minLeadMinutes: NaN } ) ).toBe( false );
		expect( canMovePosts( undefined ) ).toBe( false );
	} );
} );

describe( 'isMovable', () => {
	it.each( [
		[ 'future', true ],
		[ 'draft', true ],
		[ 'publish', false ],
		[ 'pending', false ],
		[ 'private', false ],
	] )( '%s is %s', ( status, expected ) => {
		expect( isMovable( { status } ) ).toBe( expected );
	} );
} );

describe( 'targetDateTime', () => {
	it( 'keeps the time of a dated post', () => {
		expect( targetDateTime( scheduled, '2026-04-02' ) ).toBe( '2026-04-02T10:30:00' );
		expect( targetDateTime( dated, '2026-04-02' ) ).toBe( '2026-04-02T10:30:00' );
	} );

	it( 'gives an undated draft 09:00', () => {
		expect( targetDateTime( undated, '2026-04-02' ) ).toBe( '2026-04-02T09:00:00' );
	} );
} );

describe( 'canDropOn', () => {
	it( 'allows a scheduled post on a later day', () => {
		expect( canDropOn( scheduled, '2026-03-22', NOW, LEAD ) ).toBe( true );
	} );

	it( 'refuses a scheduled post on a past day', () => {
		expect( canDropOn( scheduled, '2026-03-10', NOW, LEAD ) ).toBe( false );
	} );

	it( 'refuses today when the post time has already passed, allows it when ahead', () => {
		expect( canDropOn( { ...scheduled, date: '2026-03-20T11:00:00' }, '2026-03-15', NOW, LEAD ) ).toBe( false );
		expect( canDropOn( { ...scheduled, date: '2026-03-20T12:04:00' }, '2026-03-15', NOW, LEAD ) ).toBe( false );
		expect( canDropOn( { ...scheduled, date: '2026-03-20T12:06:00' }, '2026-03-15', NOW, LEAD ) ).toBe( true );
	} );

	it( 'does nothing when dropped on its own day', () => {
		expect( canDropOn( scheduled, '2026-03-20', NOW, LEAD ) ).toBe( false );
		expect( canDropOn( dated, '2026-03-20', NOW, LEAD ) ).toBe( false );
	} );

	it( 'lets a draft go on any day, including past ones, because it only gets a date', () => {
		expect( canDropOn( dated, '2026-03-01', NOW, LEAD ) ).toBe( true );
		expect( canDropOn( undated, '2026-03-12', NOW, LEAD ) ).toBe( true );
	} );

	it( 'never moves a published post', () => {
		expect( canDropOn( { ...scheduled, status: 'publish' }, '2026-03-22', NOW, LEAD ) ).toBe( false );
	} );

	it( 'judges the lead time on the site clock in a far zone', () => {
		setSettings( { timezone: { offset: 5.75 } } );
		// 12:00 UTC is 17:45 in Kathmandu.
		expect( canDropOn( { ...scheduled, date: '2026-03-20T17:49:00' }, '2026-03-15', NOW, LEAD ) ).toBe( false );
		expect( canDropOn( { ...scheduled, date: '2026-03-20T17:51:00' }, '2026-03-15', NOW, LEAD ) ).toBe( true );
	} );
} );

describe( 'buildPatch', () => {
	const local = '2026-03-25T11:30:00';

	it.each( [
		[ 'reschedule', { date: local } ],
		[ 'saveDate', { date: local } ],
		[ 'schedule', { status: 'future', date: local } ],
		[ 'toDraft', { status: 'draft' } ],
		[ 'publishNow', { status: 'publish', date: null } ],
	] )( '%s', ( action, expected ) => {
		expect( buildPatch( action, local ) ).toEqual( expected );
	} );

	it( 'rejects an unknown action', () => {
		expect( () => buildPatch( 'delete', local ) ).toThrow();
	} );
} );

describe( 'undo', () => {
	it( 'restores a moved scheduled post to its old date only', () => {
		const record = undoRecord( scheduled, { ...scheduled, date: '2026-03-25T10:30:00', modified: 'm2' } );
		expect( undoPatch( record ) ).toEqual( { date: '2026-03-20T10:30:00' } );
		expect( record.modifiedAfter ).toBe( 'm2' );
	} );

	it( 'restores the status when it changed', () => {
		const record = undoRecord( scheduled, { ...scheduled, status: 'draft', modified: 'm2' } );
		expect( undoPatch( record ) ).toEqual( { date: '2026-03-20T10:30:00', status: 'future' } );
	} );

	it( 'clears the date of an undated draft', () => {
		const record = undoRecord( undated, { ...undated, date: '2026-03-27T09:00:00', modified: 'm2' } );
		expect( undoPatch( record ) ).toEqual( { date: null } );
	} );

	it( 'is too late when the old scheduled time has passed', () => {
		const record = undoRecord( { ...scheduled, date: '2026-03-15T12:03:00' }, { ...scheduled, modified: 'm2' } );
		expect( undoTooLate( record, NOW, LEAD ) ).toBe( true );
		expect( undoTooLate( undoRecord( scheduled, { ...scheduled, modified: 'm2' } ), NOW, LEAD ) ).toBe( false );
	} );

	it( 'is never too late for a draft', () => {
		const record = undoRecord( dated, { ...dated, modified: 'm2' } );
		expect( undoTooLate( record, NOW, LEAD ) ).toBe( false );
	} );
} );
