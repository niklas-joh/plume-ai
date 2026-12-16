/**
 * Unit tests for the plain-text helpers of the Activity tabs.
 *
 * @see src/inbox/activityText.js
 */
import { setSettings } from '@wordpress/date';
import {
	creditsText,
	dateTimeText,
	limitText,
	runsOnText,
	stepText,
	usedText,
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

	describe( 'limitText', () => {
		it( 'says up to N credits, singular and plural', () => {
			expect( limitText( 1 ) ).toBe( 'Credit limit: 1' );
			expect( limitText( 20 ) ).toBe( 'Credit limit: 20' );
		} );

		it( 'says a limit of zero spends no credits, never "your own key"', () => {
			expect( limitText( 0 ) ).toBe( 'Credit limit: 0' );
		} );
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

	describe( 'creditsText', () => {
		it( 'shows credits spent against the limit', () => {
			expect( creditsText( { spent: 7, budget: 20 } ) ).toBe(
				'7 of 20 credits'
			);
			expect( creditsText( { spent: 0, budget: 1 } ) ).toBe(
				'0 of 1 credit'
			);
		} );

		it( 'shows what a run with a limit of zero has used', () => {
			expect( creditsText( { spent: 0, budget: 0 } ) ).toBe(
				'No credits used'
			);
			expect( creditsText( { spent: 3, budget: 0 } ) ).toBe(
				'3 credits used'
			);
		} );
	} );

	it( 'says what a finished run used', () => {
		expect( usedText( 0 ) ).toBe( 'No credits used' );
		expect( usedText( 1 ) ).toBe( '1 credit used' );
		expect( usedText( 7 ) ).toBe( '7 credits used' );
	} );
} );
