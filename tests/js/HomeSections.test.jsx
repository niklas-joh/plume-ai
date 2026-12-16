/**
 * Unit tests for the action led home sections: ask box, Get set up, Next moves,
 * Jump back in, the Pro box and the preferences they save.
 *
 * @see src/admin/dashboard/ActionLedHome.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import AskBox from '../../src/admin/dashboard/AskBox';
import SetupSteps from '../../src/admin/dashboard/SetupSteps';
import NextMoves from '../../src/admin/dashboard/NextMoves';
import Favourites from '../../src/admin/dashboard/Favourites';
import HomeProBox from '../../src/admin/dashboard/HomeProBox';
import ActionLedHome from '../../src/admin/dashboard/ActionLedHome';
import { resetContentGapsCache } from '../../src/shared/contentGaps';

jest.mock( 'lucide-react', () =>
	jest.requireActual(
		'../../node_modules/lucide-react/dist/cjs/lucide-react.js'
	)
);

const BASE = 'https://example.test/wp-admin/';
const CHAT = `${ BASE }admin.php?page=plume-chat`;

describe( 'home sections', () => {
	let container;
	let root;
	const mount = async ( element ) => {
		await act( async () => {
			root.render( element );
		} );
	};

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {} );
		resetContentGapsCache();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		// jsdom cannot navigate; the handlers still run.
		container.addEventListener( 'click', ( event ) => event.preventDefault() );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	describe( 'AskBox', () => {
		let assign;
		beforeEach( () => {
			assign = jest.fn();
		} );

		it( 'renders nothing without chat access or a safe link', async () => {
			await mount( <AskBox canAsk={ false } chatUrl={ CHAT } navigate={ assign } /> );
			expect( container.innerHTML ).toBe( '' );
			await mount( <AskBox canAsk chatUrl="//evil.test" /> );
			expect( container.innerHTML ).toBe( '' );
			await mount( <AskBox canAsk chatUrl={ '/\t/evil.test' } /> );
			expect( container.innerHTML ).toBe( '' );
		} );

		it( 'opens Chat with the text in the address, encoded and capped', async () => {
			await mount( <AskBox canAsk chatUrl={ CHAT } navigate={ assign } /> );
			const input = container.querySelector( 'input' );
			await act( async () => {
				const setter = Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' ).set;
				setter.call( input, '  Plan <b>next</b> week & more  ' );
				input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			} );
			await act( async () => {
				container.querySelector( 'form' ).dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
			} );
			expect( assign ).toHaveBeenCalledWith(
				`${ CHAT }&plume_prompt=${ encodeURIComponent( 'Plan <b>next</b> week & more' ) }`
			);
			expect( input.maxLength ).toBe( 500 );
		} );

		it( 'opens plain Chat for an empty box, and a starter only fills the box', async () => {
			await mount( <AskBox canAsk chatUrl={ CHAT } navigate={ assign } /> );
			await act( async () => {
				container.querySelector( 'form' ).dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
			} );
			expect( assign ).toHaveBeenCalledWith( CHAT );
			assign.mockClear();

			await act( async () => {
				container.querySelectorAll( '.plume-home-ask__starter' )[ 2 ].click();
			} );
			expect( container.querySelector( 'input' ).value ).toBe( 'Plan my posts for next week' );
			expect( assign ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'SetupSteps', () => {
		const steps = [
			{ id: 'a', label: 'Teach it your voice', done: true, url: `${ BASE }a`, step: 'settings' },
			{ id: 'b', label: 'Schedule a post', done: false, url: `${ BASE }b`, step: 'generic', actionId: 'plan-calendar' },
		];

		it( 'shows progress, links only the undone steps and can be hidden', async () => {
			const onHide = jest.fn();
			const onOpen = jest.fn();
			await mount( <SetupSteps steps={ steps } hidden={ false } onHide={ onHide } onOpen={ onOpen } /> );
			expect( container.textContent ).toContain( '1 of 2 done' );
			const links = container.querySelectorAll( 'a' );
			expect( links ).toHaveLength( 1 );
			expect( links[ 0 ].textContent ).toBe( 'Schedule a post' );
			act( () => links[ 0 ].click() );
			expect( onOpen ).toHaveBeenCalledWith( steps[ 1 ] );
			act( () => container.querySelector( '.plume-home-setup__hide' ).click() );
			expect( onHide ).toHaveBeenCalled();
		} );

		it( 'disappears when hidden, when nothing is listed and when every step is done', async () => {
			await mount( <SetupSteps steps={ steps } hidden onHide={ jest.fn() } onOpen={ jest.fn() } /> );
			expect( container.innerHTML ).toBe( '' );
			await mount( <SetupSteps steps={ [] } hidden={ false } onHide={ jest.fn() } onOpen={ jest.fn() } /> );
			expect( container.innerHTML ).toBe( '' );
			await mount( <SetupSteps steps={ [ steps[ 0 ] ] } hidden={ false } onHide={ jest.fn() } onOpen={ jest.fn() } /> );
			expect( container.innerHTML ).toBe( '' );
		} );
	} );

	describe( 'NextMoves', () => {
		const move = ( over = {} ) => ( {
			id: 'fix-seo',
			title: 'Fix the 14 posts with no search listing',
			body: 'They show a default title.',
			button: 'Fix them',
			url: `${ BASE }admin.php?page=plume-seo`,
			step: 'seo',
			actionId: 'fill-seo-fields',
			cost: { kind: 'estimate', credits: 56 },
			short: null,
			...over,
		} );

		it( 'shows the cost chip in words', async () => {
			const cases = [
				[ { kind: 'estimate', credits: 1400 }, 'about 1,400 credits' ],
				[ { kind: 'unknown' }, 'uses credits' ],
				[ { kind: 'own' }, 'your own key' ],
				[ { kind: 'connected' }, 'your connected provider' ],
				[ { kind: 'free' }, 'no credits' ],
			];
			for ( const [ cost, text ] of cases ) {
				// eslint-disable-next-line no-await-in-loop
				await mount( <NextMoves moves={ [ move( { cost } ) ] } settled resetAt="" onOpen={ jest.fn() } onDismiss={ jest.fn() } /> );
				expect( container.querySelector( '.plume-home-move__chip' ).textContent ).toBe( text );
			}
		} );

		it( 'opens the move and hides it with Not now', async () => {
			const onOpen = jest.fn();
			const onDismiss = jest.fn();
			const m = move();
			await mount( <NextMoves moves={ [ m ] } settled resetAt="" onOpen={ onOpen } onDismiss={ onDismiss } /> );
			act( () => container.querySelector( 'a.plume-dash-btn' ).click() );
			expect( onOpen ).toHaveBeenCalledWith( m );
			const dismiss = container.querySelector( '.plume-home-move__dismiss' );
			expect( dismiss.getAttribute( 'aria-label' ) ).toBe( `Not now: ${ m.title }` );
			act( () => dismiss.click() );
			expect( onDismiss ).toHaveBeenCalledWith( m );
		} );

		it( 'says what a short card needs and has', async () => {
			await mount(
				<NextMoves
					moves={ [ move( { short: { needs: 40, left: 12 } } ) ] }
					settled
					resetAt="2026-12-31T00:00:00Z"
					onOpen={ jest.fn() }
					onDismiss={ jest.fn() }
				/>
			);
			expect( container.querySelector( '.plume-home-move__warn' ).textContent ).toContain( 'Needs about 40 credits. You have 12 left.' );
		} );

		it( 'skips an unsafe link, stays quiet while loading and says all clear once known', async () => {
			await mount( <NextMoves moves={ [ move( { url: '//evil.test' } ) ] } settled={ false } resetAt="" onOpen={ jest.fn() } onDismiss={ jest.fn() } /> );
			expect( container.innerHTML ).toBe( '' );
			await mount( <NextMoves moves={ [] } settled resetAt="" onOpen={ jest.fn() } onDismiss={ jest.fn() } /> );
			expect( container.textContent ).toContain( 'all caught up' );
		} );
	} );

	describe( 'Favourites', () => {
		const row = ( id, note ) => ( { action: { id, title: `T ${ id }`, url: `${ BASE }${ id }`, step: 'generic' }, note } );

		it( 'says our picks are not popularity, and claims nothing about other sites', async () => {
			await mount( <Favourites kind="starting" rows={ [ row( 'a', 'our pick' ) ] } onOpen={ jest.fn() } /> );
			expect( container.querySelector( 'h2' ).textContent ).toBe( 'Starting points' );
			expect( container.textContent ).toContain( 'our picks, not what is popular' );
			expect( container.textContent ).not.toMatch( /other sites|popular with/i );
		} );

		it( 'lists favourites with their notes and reports an open', async () => {
			const onOpen = jest.fn();
			await mount( <Favourites kind="favourites" rows={ [ row( 'a', 'pinned' ), row( 'b', 'used 3 times' ) ] } onOpen={ onOpen } /> );
			expect( container.querySelector( 'h2' ).textContent ).toBe( 'Your favourites' );
			expect( container.querySelector( '.plume-home-fav__hint' ) ).toBeNull();
			act( () => container.querySelectorAll( 'a' )[ 1 ].click() );
			expect( onOpen.mock.calls[ 0 ][ 0 ].id ).toBe( 'b' );
		} );
	} );

	describe( 'HomeProBox', () => {
		it( 'shows static information with the shared wording and can be dismissed', async () => {
			const onDismiss = jest.fn();
			await mount( <HomeProBox proBox={ { upgradeUrl: `${ BASE }admin.php?page=plume-upgrade` } } dismissed={ false } onDismiss={ onDismiss } /> );
			expect( container.querySelector( 'h2' ).textContent ).toBe( 'More with Plume Pro' );
			expect( container.textContent ).toContain( 'A larger monthly allowance and larger models on the Plume managed service.' );
			act( () => container.querySelector( 'button' ).click() );
			expect( onDismiss ).toHaveBeenCalled();
		} );

		it( 'renders nothing for a paid site, a dismissed box or an unsafe link', async () => {
			await mount( <HomeProBox proBox={ null } dismissed={ false } onDismiss={ jest.fn() } /> );
			expect( container.innerHTML ).toBe( '' );
			await mount( <HomeProBox proBox={ { upgradeUrl: `${ BASE }x` } } dismissed onDismiss={ jest.fn() } /> );
			expect( container.innerHTML ).toBe( '' );
			await mount( <HomeProBox proBox={ { upgradeUrl: 'javascript:alert(1)' } } dismissed={ false } onDismiss={ jest.fn() } /> );
			expect( container.innerHTML ).toBe( '' );
		} );
	} );

	describe( 'ActionLedHome preferences', () => {
		const actions = [
			{ id: 'write-post', category: 'content', title: 'Write a new post', description: 'd', url: `${ BASE }gen`, icon: 'pen-line', step: 'generator' },
		];
		const home = {
			signals: { meter: 'own', voiceSet: true, voiceUrl: '', posts: { publish: 3, draft: 0, future: 0, daysSincePublished: 1 }, proBox: null },
			prefs: {},
		};
		const saved = () =>
			apiFetch.mock.calls
				.filter( ( [ options ] ) => options.path === '/wp/v2/users/me' )
				.map( ( [ options ] ) => options.data.meta.plume_home_prefs );

		beforeEach( () => {
			apiFetch.mockImplementation( ( options ) =>
				options.path === '/plume/v1/content-gaps'
					? Promise.resolve( { scope: 'site', total: 3, gaps: {} } )
					: Promise.resolve( {} )
			);
		} );

		it( 'counts an open and saves it through the users route', async () => {
			await mount(
				<ActionLedHome
					home={ home }
					homeActions={ { categories: [ { id: 'content', title: 'Content', description: 'c' } ], actions } }
					urls={ {} }
				/>
			);
			act( () => container.querySelector( '.plume-home-action' ).click() );
			expect( saved().at( -1 ).uses ).toEqual( { 'write-post': 1 } );
			expect( apiFetch.mock.calls.find( ( [ o ] ) => o.path === '/wp/v2/users/me' )[ 0 ] ).toMatchObject( { method: 'POST', keepalive: true } );
		} );

		it( 'pins and unpins from the directory', async () => {
			await mount(
				<ActionLedHome
					home={ home }
					homeActions={ { categories: [ { id: 'content', title: 'Content', description: 'c' } ], actions } }
					urls={ {} }
				/>
			);
			const pin = () => container.querySelector( '.plume-home-pin' );
			expect( pin().getAttribute( 'aria-pressed' ) ).toBe( 'false' );
			act( () => pin().click() );
			expect( pin().getAttribute( 'aria-pressed' ) ).toBe( 'true' );
			expect( saved().at( -1 ).pinned ).toEqual( [ 'write-post' ] );
			// The pinned action now leads Jump back in.
			expect( container.querySelector( '.plume-home-fav__note' ).textContent ).toBe( 'pinned' );
			act( () => pin().click() );
			expect( saved().at( -1 ).pinned ).toEqual( [] );
		} );

		it( 'keeps working when a save fails', async () => {
			apiFetch.mockImplementation( ( options ) =>
				options.path === '/wp/v2/users/me' ? Promise.reject( new Error( 'no' ) ) : Promise.resolve( { scope: 'site', total: 1, gaps: {} } )
			);
			await mount(
				<ActionLedHome
					home={ home }
					homeActions={ { categories: [ { id: 'content', title: 'Content', description: 'c' } ], actions } }
					urls={ {} }
				/>
			);
			await act( async () => container.querySelector( '.plume-home-pin' ).click() );
			expect( container.querySelector( '.plume-home-pin' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		} );

		it( 'hides the Pro box and remembers it', async () => {
			await mount(
				<ActionLedHome
					home={ { ...home, signals: { ...home.signals, proBox: { upgradeUrl: `${ BASE }up` } } } }
					homeActions={ { categories: [], actions } }
					urls={ {} }
				/>
			);
			act( () => container.querySelector( '.plume-home-pro__dismiss' ).click() );
			expect( container.querySelector( '.plume-home-pro' ) ).toBeNull();
			expect( saved().at( -1 ).proDismissed ).toBe( true );
		} );

		it( 'hides a next move for later', async () => {
			apiFetch.mockImplementation( ( options ) =>
				options.path === '/plume/v1/content-gaps'
					? Promise.resolve( { scope: 'site', total: 3, gaps: {} } )
					: Promise.resolve( {} )
			);
			await mount(
				<ActionLedHome
					home={ { ...home, signals: { ...home.signals, voiceSet: false, voiceUrl: `${ BASE }voice` } } }
					homeActions={ { categories: [], actions } }
					urls={ {} }
				/>
			);
			expect( container.querySelector( '.plume-home-move__heading' ).textContent ).toBe( 'Teach Plume how you write' );
			act( () => container.querySelector( '.plume-home-move__dismiss' ).click() );
			expect( container.querySelector( '.plume-home-move__heading' ) ).toBeNull();
			expect( Object.keys( saved().at( -1 ).dismissed ) ).toEqual( [ 'set-voice' ] );
		} );
	} );
} );
