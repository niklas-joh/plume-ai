/**
 * Unit tests for "Suggest posts for empty days" on the Calendar screen.
 *
 * @see src/calendar/SuggestPanel.jsx
 * @see src/calendar/useSuggestions.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import { setSettings } from '@wordpress/date';
import CalendarApp from '../../src/calendar/CalendarApp';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

const mockSpeak = jest.fn();
jest.mock( '@wordpress/a11y', () => ( { speak: ( ...a ) => mockSpeak( ...a ) } ), {
	virtual: true,
} );

jest.mock( '../../src/shared/OutOfCreditsNotice', () => ( {
	__esModule: true,
	default: ( { screen, websiteUrl, settingsUrl } ) => (
		<div
			data-testid="out-of-credits"
			data-screen={ screen }
			data-website={ websiteUrl }
			data-settings={ settingsUrl }
		/>
	),
} ) );

jest.mock( '@wordpress/components', () => {
	const R = require( 'react' );
	return {
		Spinner: () => R.createElement( 'span', { className: 'spinner' } ),
		Button: ( {
			children,
			onClick,
			label,
			disabled,
			className,
			href,
			target,
			rel,
			...rest
		} ) =>
			R.createElement(
				href ? 'a' : 'button',
				{
					onClick,
					'aria-label': label,
					disabled,
					className,
					href,
					target,
					rel,
					id: rest.id,
					'aria-describedby': rest[ 'aria-describedby' ],
				},
				children
			),
		Notice: ( { children, status } ) =>
			R.createElement(
				'div',
				{ role: 'alert', 'data-status': status },
				children
			),
		Dropdown: () => null,
		DateTimePicker: () => null,
	};
} );

jest.mock( '@wordpress/api-fetch' );

const NOW = Date.UTC( 2026, 2, 15, 12 );

const IDEAS = [
	{
		date: '2026-03-17',
		title: 'Five autumn soups & stews',
		category: 'Recipes',
		reason: 'Your last soup post drew the most readers.',
	},
	{
		date: '2026-03-19',
		title: 'A week of packed lunches',
		category: '',
		reason: '',
	},
];

const WRITE_URL = 'https://example.test/wp-admin/admin.php?page=plume-generator';

describe( 'Calendar suggestions', () => {
	let container;
	let root;
	let suggestCall;

	const mount = async () => {
		await act( async () => {
			root.render( <CalendarApp /> );
		} );
	};
	const click = async ( el ) => {
		await act( async () => {
			el.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		} );
	};
	const button = ( text ) =>
		[ ...container.querySelectorAll( 'button, a' ) ].find( ( b ) =>
			b.textContent.startsWith( text )
		);
	const ask = () => click( button( 'Suggest posts for empty days' ) );

	// The month range and the tray read posts; the suggestions route is a POST.
	const respond = ( reply ) =>
		apiFetch.mockImplementation( async ( { path, method } ) => {
			if ( path === '/plume/v1/calendar/suggestions' ) {
				suggestCall( { path, method } );
				return reply();
			}
			return { headers: { get: () => '1' }, json: async () => [] };
		} );

	beforeEach( () => {
		jest.spyOn( Date, 'now' ).mockReturnValue( NOW );
		mockSpeak.mockClear();
		suggestCall = jest.fn();
		window.plumeData = {
			adminUrl: 'https://example.test/wp-admin/',
			websiteUrl: 'https://plume.example',
			settingsUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings',
			calendar: {
				userId: 3,
				canEditOthers: true,
				writeUrl: WRITE_URL,
				suggest: { estimatedCredits: 3 },
			},
		};
		apiFetch.mockReset();
		respond( () => ( { suggestions: IDEAS } ) );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		delete window.plumeData;
		setSettings( {} );
		jest.restoreAllMocks();
	} );

	it( 'hides the button when the server offers no suggestions', async () => {
		window.plumeData.calendar.suggest = null;
		await mount();
		expect( button( 'Suggest posts for empty days' ) ).toBeUndefined();
	} );

	it( 'hides the button when there is no Generator link', async () => {
		delete window.plumeData.calendar.writeUrl;
		await mount();
		expect( button( 'Suggest posts for empty days' ) ).toBeUndefined();
	} );

	it( 'shows the likely credit cost beside the button', async () => {
		await mount();
		expect( container.textContent ).toContain(
			'Uses up to about 3 credits.'
		);
		expect(
			button( 'Suggest posts for empty days' ).getAttribute(
				'aria-describedby'
			)
		).toBe( 'plume-calendar-suggest-cost' );
	} );

	it( 'says it is free with the person\'s own key', async () => {
		window.plumeData.calendar.suggest = { estimatedCredits: 0 };
		await mount();
		expect( container.textContent ).toContain(
			'Free with your own API key.'
		);
	} );

	it( 'says no credits are used when a connected provider writes the ideas', async () => {
		window.plumeData.calendar.suggest = {
			estimatedCredits: 0,
			connected: true,
		};
		await mount();
		expect( container.textContent ).toContain(
			'Written through the AI provider connected in WordPress, so no credits.'
		);
		expect( container.textContent ).not.toContain(
			'Free with your own API key.'
		);
	} );

	it( 'asks nothing until the button is pressed', async () => {
		await mount();
		expect( suggestCall ).not.toHaveBeenCalled();
		expect( container.querySelector( '.plume-calendar__suggest' ) ).toBeNull();
	} );

	it( 'lists each idea with its day in the site date format', async () => {
		setSettings( { formats: { date: 'j F Y' } } );
		await mount();
		await ask();

		expect( suggestCall ).toHaveBeenCalledWith( {
			path: '/plume/v1/calendar/suggestions',
			method: 'POST',
		} );
		const panel = container.querySelector( '.plume-calendar__suggest' );
		expect( panel.querySelectorAll( 'li' ) ).toHaveLength( 2 );
		expect( panel.textContent ).toContain( '17 March 2026' );
		expect( panel.textContent ).toContain( 'Five autumn soups & stews' );
		expect( panel.textContent ).toContain( 'Recipes' );
		expect( panel.textContent ).toContain(
			'Your last soup post drew the most readers.'
		);
		expect( mockSpeak ).toHaveBeenCalledWith( '2 post ideas are ready.' );
	} );

	it( 'moves focus to the panel heading when ideas arrive', async () => {
		await mount();
		await ask();
		expect( document.activeElement ).toBe(
			container.querySelector( '.plume-calendar__suggest h2' )
		);
	} );

	it( 'opens "Write it" in a new tab with the day and topic set', async () => {
		await mount();
		await ask();
		const link = button( 'Write it' );

		expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
		expect( link.getAttribute( 'rel' ) ).toBe( 'noopener' );
		const url = new URL( link.getAttribute( 'href' ) );
		expect( url.searchParams.get( 'page' ) ).toBe( 'plume-generator' );
		expect( url.searchParams.get( 'schedule_at' ) ).toBe( '2026-03-17T09:00' );
		expect( url.searchParams.get( 'topic' ) ).toBe(
			'Five autumn soups & stews'
		);
	} );

	it( 'gives each link a name that includes the day and idea', async () => {
		await mount();
		await ask();
		expect( button( 'Write it' ).textContent ).toContain(
			'(opens in a new tab)'
		);
		expect( button( 'Write it' ).textContent ).toContain(
			'Five autumn soups & stews'
		);
	} );

	it( 'removes a skipped idea and keeps focus in the panel', async () => {
		await mount();
		await ask();
		await click( button( 'Skip' ) );

		const panel = container.querySelector( '.plume-calendar__suggest' );
		expect( panel.querySelectorAll( 'li' ) ).toHaveLength( 1 );
		expect( panel.textContent ).not.toContain( 'Five autumn soups' );
		expect( panel.textContent ).toContain( 'A week of packed lunches' );
		expect( document.activeElement ).toBe( panel.querySelector( 'h2' ) );
		expect( mockSpeak ).toHaveBeenCalledWith( 'Idea skipped.' );
		// Skipping never calls the server again.
		expect( suggestCall ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'says so when there is nothing to suggest', async () => {
		respond( () => ( { suggestions: [] } ) );
		await mount();
		await ask();
		expect( container.querySelector( '.plume-calendar__suggest' ).textContent )
			.toContain( 'Every day in the next two weeks already has a post' );
		expect( container.querySelectorAll( '.plume-calendar__suggest li' ) )
			.toHaveLength( 0 );
	} );

	it( 'ignores a second press while the first is running', async () => {
		let release;
		respond(
			() =>
				new Promise( ( resolve ) => {
					release = () => resolve( { suggestions: IDEAS } );
				} )
		);
		await mount();
		const btn = button( 'Suggest posts for empty days' );
		await click( btn );
		await click( btn );
		await click( btn );
		expect( suggestCall ).toHaveBeenCalledTimes( 1 );
		expect( btn.disabled ).toBe( true );

		await act( async () => release() );
		expect( container.querySelectorAll( '.plume-calendar__suggest li' ) )
			.toHaveLength( 2 );
		expect( button( 'Suggest posts for empty days' ).disabled ).toBe( false );
	} );

	it( 'shows the out-of-credits notice on a 429', async () => {
		respond( () => {
			throw { status: 429, code: 'rate_limit_exceeded' };
		} );
		await mount();
		await ask();
		const notice = container.querySelector( '[data-testid="out-of-credits"]' );
		expect( notice ).not.toBeNull();
		expect( notice.dataset.screen ).toBe( 'generator' );
		expect( notice.dataset.website ).toBe( 'https://plume.example' );
		expect( notice.dataset.settings ).toContain( 'plume-settings' );
	} );

	it( 'shows the server message for other errors, and lets the person try again', async () => {
		respond( () => {
			throw { message: 'The provider is busy.' };
		} );
		await mount();
		await ask();
		const alert = container.querySelector(
			'.plume-calendar__suggest [role="alert"]'
		);
		expect( alert.textContent ).toContain( 'The provider is busy.' );

		respond( () => ( { suggestions: IDEAS } ) );
		await ask();
		expect(
			container.querySelector( '.plume-calendar__suggest [role="alert"]' )
		).toBeNull();
		expect( container.querySelectorAll( '.plume-calendar__suggest li' ) )
			.toHaveLength( 2 );
	} );

	it( 'closes the panel', async () => {
		await mount();
		await ask();
		await click( button( 'Close' ) );
		expect( container.querySelector( '.plume-calendar__suggest' ) ).toBeNull();
		expect( document.activeElement ).toBe(
			button( 'Suggest posts for empty days' )
		);
	} );

	it( 'treats a malformed reply as no ideas', async () => {
		respond( () => ( { suggestions: 'nope' } ) );
		await mount();
		await ask();
		expect( container.querySelectorAll( '.plume-calendar__suggest li' ) )
			.toHaveLength( 0 );
	} );
} );
