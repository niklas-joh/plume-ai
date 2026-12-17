/**
 * Unit tests for the weekly briefing card on the Activity screen.
 *
 * @see src/inbox/WeeklyBriefingPanel.jsx
 * @see src/inbox/useWeeklyBriefing.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import WeeklyBriefingPanel from '../../src/inbox/WeeklyBriefingPanel';

const mockSpeak = jest.fn();
jest.mock(
	'@wordpress/a11y',
	() => ( { speak: ( ...a ) => mockSpeak( ...a ) } ),
	{
		virtual: true,
	}
);

jest.mock( '@wordpress/components', () => {
	const R = require( 'react' );
	return {
		Button: ( { children, onClick, disabled } ) =>
			R.createElement( 'button', { onClick, disabled }, children ),
		Notice: ( { children, status } ) =>
			R.createElement(
				'div',
				{ role: 'alert', 'data-status': status },
				children
			),
		ToggleControl: ( { label, checked, disabled, onChange } ) =>
			R.createElement( 'input', {
				type: 'checkbox',
				role: 'switch',
				'aria-label': label,
				checked,
				disabled,
				onChange: ( e ) => onChange( e.target.checked ),
			} ),
	};
} );

jest.mock( '@wordpress/api-fetch' );

const state = ( extra = {} ) => ( {
	enabled: false,
	running: false,
	stopped: false,
	nextRunAt: '',
	route: 'own',
	offReason: '',
	...extra,
} );

describe( 'WeeklyBriefingPanel', () => {
	let container;
	let root;

	const mount = async ( initial ) => {
		await act( async () => {
			root.render( <WeeklyBriefingPanel initial={ initial } /> );
		} );
	};

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		apiFetch.mockReset();
		mockSpeak.mockReset();
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'shows nothing for someone who may not change the switch', async () => {
		await mount( null );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'is off by default, tells the owner what leaves the site and has no upgrade text', async () => {
		await mount( state() );
		expect( container.querySelector( '[role="switch"]' ).checked ).toBe(
			false
		);
		expect( container.textContent ).toContain(
			'sends your category names'
		);
		expect( container.textContent ).toContain(
			'billed to your own provider account'
		);
		expect( container.textContent.toLowerCase() ).not.toContain(
			'upgrade'
		);
		expect( container.textContent ).not.toMatch( /\bPro\b/ );
		expect(
			[ ...container.querySelectorAll( 'button' ) ].some( ( b ) =>
				b.textContent.includes( 'Run it now' )
			)
		).toBe( false );
	} );

	it( 'tells a managed site the included service writes it, with no figure and no old warning', async () => {
		await mount( state( { route: 'managed' } ) );
		const text = container.textContent;
		expect( text ).toContain( 'small monthly allowance for background work' );
		expect( text ).toContain( 'kept apart from your credits' );
		expect( text ).not.toContain( 'billed to your own provider account' );
		expect( text ).not.toContain( 'included credits are not used' );
		expect( text ).not.toMatch( /\d+ credits/ );
		expect( container.querySelector( '[data-status="info"]' ) ).toBeNull();
		expect( container.querySelector( '[role="switch"]' ).disabled ).toBe(
			false
		);
	} );

	it( 'keeps the own provider wording off the managed route', async () => {
		await mount( state( { route: 'own' } ) );
		expect( container.textContent ).toContain(
			'billed to your own provider account'
		);
		expect( container.textContent ).not.toContain( 'paid from a small monthly allowance' );
	} );

	it( 'shows why it was switched off', async () => {
		await mount(
			state( {
				offReason: 'The person who set it up can no longer publish.',
			} )
		);
		expect(
			container.querySelector( '[data-status="warning"]' ).textContent
		).toContain( 'can no longer publish' );
	} );

	it( 'switches on, shows the new state and announces it', async () => {
		apiFetch.mockResolvedValue(
			state( { enabled: true, nextRunAt: '2026-12-21T07:00:00' } )
		);
		await mount( state() );

		await act( async () => {
			container.querySelector( '[role="switch"]' ).click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/weekly-briefing',
			method: 'POST',
			data: { enabled: true },
		} );
		expect( container.querySelector( '[role="switch"]' ).checked ).toBe(
			true
		);
		expect( container.textContent ).toContain( 'Next briefing:' );
		expect( container.textContent ).toContain( 'Run it now' );
		expect( mockSpeak ).toHaveBeenCalledWith(
			'Weekly briefing switched on.',
			'polite'
		);
	} );

	it( 'shows the server sentence when the switch is refused and stays off', async () => {
		apiFetch.mockRejectedValue( {
			message: 'Add an AI key of your own first.',
		} );
		await mount( state() );

		await act( async () => {
			container.querySelector( '[role="switch"]' ).click();
		} );

		expect(
			container.querySelector( '[data-status="error"]' ).textContent
		).toBe( 'Add an AI key of your own first.' );
		expect( container.querySelector( '[role="switch"]' ).checked ).toBe(
			false
		);
		expect( mockSpeak ).not.toHaveBeenCalled();
	} );

	it( 'says when a briefing is being prepared and holds the button back', async () => {
		await mount( state( { enabled: true, running: true } ) );
		expect( container.textContent ).toContain(
			'A briefing is being prepared.'
		);
		const button = [ ...container.querySelectorAll( 'button' ) ].find(
			( b ) => b.textContent.includes( 'Run it now' )
		);
		expect( button.disabled ).toBe( true );
	} );

	it( 'explains a Stop and how to schedule again', async () => {
		await mount( state( { enabled: true, stopped: true } ) );
		expect( container.textContent ).toContain(
			'Stopped. Switch off and on to schedule again.'
		);
	} );

	it( 'runs it now once and says where to look', async () => {
		let release;
		apiFetch.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					release = () =>
						resolve( state( { enabled: true, running: true } ) );
				} )
		);
		await mount(
			state( { enabled: true, nextRunAt: '2026-12-21T07:00:00' } )
		);
		const button = () =>
			[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
				b.textContent.includes( 'Run it now' )
			);

		await act( async () => {
			button().click();
		} );
		await act( async () => {
			button().click();
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/weekly-briefing/run',
			method: 'POST',
			data: undefined,
		} );

		await act( async () => {
			release();
		} );
		expect( container.textContent ).toContain(
			'Started. It shows under Running now'
		);
		expect( container.textContent ).toContain(
			'A briefing is being prepared.'
		);
	} );
} );
