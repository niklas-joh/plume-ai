import { describe, expect, it } from 'vitest';
import { addDays, resolveRange } from '../../analytics/dates.mjs';

const today = new Date( '2026-11-21T03:41:00Z' );
const earliest = '2026-01-01';

describe( 'resolveRange', () => {
	it( 'defaults to the last 3 complete days ending yesterday', () => {
		const r = resolveRange( { today, earliest } );
		expect( r.days ).toEqual( [ '2026-11-18', '2026-11-19', '2026-11-20' ] );
		expect( r.start ).toBe( '2026-11-18' );
		expect( r.end ).toBe( '2026-11-20' );
		expect( r.notices ).toEqual( [] );
	} );

	it( 'copies 90 days on the first run, clamped to Analytics Engine retention', () => {
		const r = resolveRange( { today, earliest, firstRun: true } );
		expect( r.days ).toHaveLength( 90 );
		expect( r.days[ 0 ] ).toBe( '2026-08-23' );
		expect( r.days[ 89 ] ).toBe( '2026-11-20' );
		// 90 days ending yesterday start exactly at today - 90: no clamp, but the oldest day is flagged.
		expect( r.notices ).toHaveLength( 1 );
		expect( r.notices[ 0 ] ).toMatch( /partly expired/ );
	} );

	it( 'returns days in ascending order', () => {
		const r = resolveRange( { today, earliest, daysInput: '10' } );
		expect( [ ...r.days ].sort() ).toEqual( r.days );
		expect( r.days ).toHaveLength( 10 );
	} );

	it( 'accepts an explicit end and number of days', () => {
		const r = resolveRange( { today, earliest, endInput: '2026-11-10', daysInput: '1' } );
		expect( r.days ).toEqual( [ '2026-11-10' ] );
	} );

	it( 'explicit days win over the first-run default', () => {
		expect( resolveRange( { today, earliest, firstRun: true, daysInput: '2' } ).days ).toHaveLength( 2 );
	} );

	it( 'rejects today and future end dates', () => {
		expect( () => resolveRange( { today, earliest, endInput: '2026-11-21' } ) ).toThrow( /before today/ );
		expect( () => resolveRange( { today, earliest, endInput: '2027-01-01' } ) ).toThrow( /before today/ );
	} );

	it.each( [ '2026-13-01', '20261120', '2026-02-30', '2026-1-01', 'abc' ] )( 'rejects the end date %s', ( v ) => {
		expect( () => resolveRange( { today, earliest, endInput: v } ) ).toThrow();
	} );

	it.each( [ '0', '91', '1.5', 'abc', '-3', '3 ' ] )( 'rejects days = %s', ( v ) => {
		expect( () => resolveRange( { today, earliest, daysInput: v } ) ).toThrow( /1 to 90/ );
	} );

	it( 'requires and validates the earliest date', () => {
		expect( () => resolveRange( { today } ) ).toThrow( /required/ );
		expect( () => resolveRange( { today, earliest: '' } ) ).toThrow( /required/ );
		expect( () => resolveRange( { today, earliest: '2026-02-30' } ) ).toThrow( /real calendar date/ );
	} );

	it( 'clamps at the earliest date with a notice', () => {
		const r = resolveRange( { today, earliest: '2026-11-19', firstRun: true } );
		expect( r.days ).toEqual( [ '2026-11-19', '2026-11-20' ] );
		expect( r.notices.join( ' ' ) ).toMatch( /earliest date 2026-11-19/ );
	} );

	it( 'clamps at today - 90 days with a notice that the oldest day may be partly expired', () => {
		const r = resolveRange( { today, earliest, endInput: '2026-09-01', daysInput: '20' } );
		expect( r.days[ 0 ] ).toBe( '2026-08-23' );
		expect( r.notices.join( ' ' ) ).toMatch( /retention/ );
		expect( r.notices.join( ' ' ) ).toMatch( /partly expired/ );
	} );

	it( 'throws when an explicit end is before a bound', () => {
		expect( () => resolveRange( { today, earliest: '2026-11-15', endInput: '2026-11-10' } ) ).toThrow( /earliest/ );
		expect( () => resolveRange( { today, earliest, endInput: '2026-08-01' } ) ).toThrow( /retention/ );
	} );

	it( 'copies nothing (with a notice) when yesterday is before the earliest date', () => {
		const r = resolveRange( { today, earliest: '2026-11-27' } );
		expect( r.days ).toEqual( [] );
		expect( r.start ).toBeNull();
		expect( r.notices[ 0 ] ).toMatch( /Nothing to copy/ );
	} );

	it( 'handles month and year boundaries', () => {
		expect( addDays( '2026-12-31', 1 ) ).toBe( '2027-01-01' );
		expect( addDays( '2028-03-01', -1 ) ).toBe( '2028-02-29' );
	} );
} );
