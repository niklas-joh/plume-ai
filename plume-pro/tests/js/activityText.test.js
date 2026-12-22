/**
 * Unit tests for the plain-text helpers of the Activity tabs.
 *
 * @see plume-pro/src/inbox/activityText.js
 */
import { setSettings } from '@wordpress/date';
import {
	creditsText,
	dateTimeText,
	runsOnText,
	stepText,
	usedText,
	waitingText,
} from '../../src/inbox/activityText';

describe( 'activityText', () => {
	afterEach( () => setSettings( {} ) );

	describe( 'dateTimeText', () => {
		it( 'joins the site date and time formats, not formats.datetime', () => {
			setSettings( {
				formats: { date: 'j F Y', time: 'H:i', datetime: 'IGNORED' },
			} );
			expect( dateTimeText( '2026-12-16T09:30:00Z' ) ).toBe(
				'16 December 2026 at 09:30'
			);
		} );

		it( 'uses the site time zone', () => {
			setSettings( { timezone: { offset: -8 } } );
			expect( dateTimeText( '2026-12-16T09:30:00Z' ) ).toBe(
				'16 December 2026 at 01:30'
			);
		} );

		it( 'returns nothing for no time', () => {
			expect( dateTimeText( '' ) ).toBe( '' );
		} );
	} );

	it( 'puts the weekday in front of the run time', () => {
		expect( runsOnText( '2026-12-16T09:30:00Z' ) ).toBe(
			'Runs on Wednesday 16 December 2026 at 09:30'
		);
	} );

	describe( 'stepText', () => {
		it( 'counts the step a running run is on', () => {
			expect( stepText( { status: 'running', steps: 2 } ) ).toBe(
				'Step 3'
			);
		} );

		it( 'says a queued run between steps is waiting for the next one', () => {
			expect( stepText( { status: 'queued', steps: 2 } ) ).toBe(
				'Waiting for step 3'
			);
		} );

		it( 'says a queued run with no step taken is waiting to start', () => {
			expect( stepText( { status: 'queued', steps: 0 } ) ).toBe(
				'Waiting to start'
			);
		} );
	} );

	describe( 'waitingText', () => {
		it( 'says the run waits for results and gives no figure', () => {
			expect( waitingText() ).toBe(
				'Waiting for results, usually under an hour and at most about a day'
			);
			expect( waitingText() ).not.toMatch( /\d|credit/i );
		} );
	} );

	describe( 'creditsText', () => {
		it( 'never shows a figure, because a run spends from the background allowance', () => {
			expect( creditsText( { spent: 7, budget: 20 } ) ).toBe(
				"Used Plume's background allowance"
			);
			expect( creditsText( { spent: 0, budget: 20 } ) ).toBe(
				'No credits used'
			);
			expect( creditsText( { spent: 3, budget: 0 } ) ).not.toMatch(
				/\d/
			);
		} );
	} );

	it( 'says what a finished run used, without a number', () => {
		expect( usedText( 0 ) ).toBe( 'No credits used' );
		expect( usedText( 1 ) ).toBe( "Used Plume's background allowance" );
		expect( usedText( 7 ) ).toBe( "Used Plume's background allowance" );
	} );
} );
