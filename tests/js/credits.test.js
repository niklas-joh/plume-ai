/**
 * Unit tests for the shared out-of-credits detection helper.
 *
 * @see src/shared/credits.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { setSettings } from '@wordpress/date';
import {
	formatCreditsReset,
	getCreditStatus,
	isOutOfCreditsError,
	useCreditStatus,
} from '../../src/shared/credits';

describe( 'isOutOfCreditsError', () => {
	it( 'returns true when the error carries HTTP status 429', () => {
		expect( isOutOfCreditsError( { status: 429 } ) ).toBe( true );
	} );

	it( 'returns true when the error code is rate_limit_exceeded', () => {
		expect(
			isOutOfCreditsError( { code: 'rate_limit_exceeded' } )
		).toBe( true );
	} );

	it( 'returns true when both status and code are present', () => {
		expect(
			isOutOfCreditsError( { status: 429, code: 'rate_limit_exceeded' } )
		).toBe( true );
	} );

	it( 'does not count the limit of a provider connected in WordPress', () => {
		expect(
			isOutOfCreditsError( {
				status: 429,
				code: 'prompt_client_error',
			} )
		).toBe( false );
	} );

	it( 'returns false for an unrelated error', () => {
		expect(
			isOutOfCreditsError( { status: 500, code: 'internal_error' } )
		).toBe( false );
	} );

	it( 'returns false for null or undefined input', () => {
		expect( isOutOfCreditsError( null ) ).toBe( false );
		expect( isOutOfCreditsError( undefined ) ).toBe( false );
	} );

	it( 'returns false for a plain Error with neither field', () => {
		expect( isOutOfCreditsError( new Error( 'Generation failed.' ) ) ).toBe(
			false
		);
	} );
} );

describe( 'formatCreditsReset', () => {
	afterEach( () => {
		setSettings();
	} );

	it( 'names the day for a site on UTC', () => {
		expect( formatCreditsReset( '2026-12-01T00:00:00Z' ) ).toBe(
			'Credits reset on 1 December.'
		);
	} );

	// Parity fixture: UsageTrackerTest::test_format_reset_sentence_west_of_utc_adds_the_time
	// expects the same sentence for the same moment and timezone.
	it( 'adds the local time for a site west of UTC', () => {
		setSettings( {
			timezone: { offset: -8 },
			formats: { time: 'g:i a' },
		} );

		expect( formatCreditsReset( '2026-12-01T00:00:00Z' ) ).toBe(
			'Credits reset on 30 November at 4:00 pm.'
		);
	} );

	it( 'adds the local time for a site east of UTC', () => {
		setSettings( {
			timezone: { offset: 1 },
			formats: { time: 'g:i a' },
		} );

		expect( formatCreditsReset( '2026-12-01T00:00:00Z' ) ).toBe(
			'Credits reset on 1 December at 1:00 am.'
		);
	} );

	it( 'returns an empty string without a reset moment', () => {
		expect( formatCreditsReset( '' ) ).toBe( '' );
		expect( formatCreditsReset( undefined ) ).toBe( '' );
	} );
} );

describe( 'getCreditStatus', () => {
	afterEach( () => {
		delete window.plumeData;
	} );

	it( 'reads the localised status', () => {
		const status = {
			percent_used: 85,
			is_low: true,
			reset_at: '2026-12-01T00:00:00Z',
		};
		window.plumeData = { creditStatus: status };

		expect( getCreditStatus() ).toBe( status );
	} );

	it( 'returns null when nothing is localised', () => {
		expect( getCreditStatus() ).toBeNull();
		window.plumeData = { creditStatus: null };
		expect( getCreditStatus() ).toBeNull();
	} );
} );

describe( 'useCreditStatus', () => {
	const LOW = {
		percent_used: 85,
		is_low: true,
		reset_at: '2026-12-01T00:00:00Z',
	};
	let container;
	let root;
	let hook;

	function Probe( { initial } ) {
		hook = useCreditStatus( initial );
		return null;
	}

	beforeEach( () => {
		container = document.createElement( 'div' );
		root = createRoot( container );
		act( () => {
			root.render( <Probe initial={ LOW } /> );
		} );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
	} );

	it( 'starts from the initial status', () => {
		expect( hook.creditStatus ).toBe( LOW );
	} );

	it( 'ignores a response without credit_status', () => {
		act( () => {
			hook.updateFrom( { content: 'Hi' } );
		} );
		expect( hook.creditStatus ).toBe( LOW );

		act( () => {
			hook.updateFrom( undefined );
		} );
		expect( hook.creditStatus ).toBe( LOW );
	} );

	it( 'follows credit_status, including null', () => {
		const next = { ...LOW, percent_used: 90 };
		act( () => {
			hook.updateFrom( { credit_status: next } );
		} );
		expect( hook.creditStatus ).toBe( next );

		act( () => {
			hook.updateFrom( { credit_status: null } );
		} );
		expect( hook.creditStatus ).toBeNull();
	} );

	it( 'clears the status', () => {
		act( () => {
			hook.clear();
		} );
		expect( hook.creditStatus ).toBeNull();
	} );
} );
