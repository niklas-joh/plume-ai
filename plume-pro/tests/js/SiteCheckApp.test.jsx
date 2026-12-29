/**
 * Unit tests for the Site check screen. The page preview is a stub: jsdom lays nothing out.
 *
 * @see plume-pro/src/site-check/SiteCheckApp.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import SiteCheckApp from '../../src/site-check/SiteCheckApp';
import { writeAllLabel } from '../../src/site-check/choices';
import mountRoot from '../../../tests/js/helpers/mountRoot';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/components', () => {
	const ReactStub = jest.requireActual( 'react' );
	const stubs = jest.requireActual( '@wordpress/components' );
	return {
		...stubs,
		Button: ( { type = 'button', ...props } ) =>
			ReactStub.createElement( stubs.Button, { type, ...props } ),
		VisuallyHidden: ( { children } ) =>
			ReactStub.createElement( 'span', null, children ),
		CheckboxControl: ( { 'aria-label': label, checked, onChange } ) =>
			ReactStub.createElement( 'input', {
				type: 'checkbox',
				'aria-label': label,
				checked: !! checked,
				onChange: ( e ) => onChange( e.target.checked ),
			} ),
	};
} );
jest.mock( '../../src/site-check/Previews', () => ( {
	LinkPreview: () => <span />,
	SearchPreview: () => <span />,
} ) );

const link = ( key, title, words, more = {} ) => ( {
	key,
	address: `https://example.com/${ key }`,
	why: '404',
	title,
	note: '',
	url: `https://example.com/page-${ key }`,
	edit: '',
	old: false,
	before: 'See our ',
	words,
	after: '.',
	fix: 'full',
	certain: null,
	binned: '',
	...more,
} );

const page = ( id, title ) => ( {
	id,
	title,
	url: `https://example.com/${ id }`,
	edit: '',
	front: false,
	draft: '',
	excerpt: '',
	readable: true,
} );

const ready = ( more = {} ) => ( {
	status: 'ready',
	progress: [],
	blocked: null,
	readOnly: null,
	changed: { items: [], back: false, more: false },
	chat: '/chat',
	site: 'Bakery',
	checked: 100,
	links: [
		link( 'a', 'Home', 'find us', {
			certain: {
				address: 'https://example.com/find/',
				title: 'Find us',
			},
		} ),
		link( 'b', 'Our cakes', 'wedding cakes' ),
	],
	pages: [ page( 7, 'About' ), page( 8, 'Contact' ) ],
	footer: false,
	counts: { pages: 6, posts: 45, links: 56 },
	unchecked: [],
	capped: false,
	outside: true,
	hidden: '',
	unprinted: '',
	printed: true,
	write: true,
	connected: true,
	credits: 1,
	settingsUrl: '',
	...more,
} );

let container;
let root;
mountRoot( ( view ) => ( { container, root } = view ) );

beforeEach( () => {
	apiFetch.mockReset();
} );

const flush = () => act( async () => {} );

async function show( view ) {
	apiFetch.mockResolvedValueOnce( view );
	await act( async () => root.render( <SiteCheckApp /> ) );
	await flush();
}

const button = ( text ) =>
	[ ...container.querySelectorAll( 'button' ) ].find(
		( one ) => one.textContent === text
	);

const press = async ( element ) => {
	await act( async () => element.click() );
	await flush();
};

const posts = () =>
	apiFetch.mock.calls
		.map( ( [ options ] ) => options )
		.filter( ( options ) => 'POST' === options.method );

describe( 'SiteCheckApp', () => {
	it( 'ticks only a certain fix, and saves nothing that was not chosen', async () => {
		await show( ready() );

		expect( container.querySelector( 'h1' ).textContent ).toBe(
			'4 things to put right'
		);
		expect(
			container.querySelectorAll( 'input[type="checkbox"]' )
		).toHaveLength( 1 );
		apiFetch.mockResolvedValueOnce( ready() );
		await press( button( 'Save 1 change' ) );

		expect( posts()[ 0 ] ).toMatchObject( {
			path: '/plume-pro/v1/site-check/save',
			data: {
				choices: {
					a: {
						choice: 'new',
						address: 'https://example.com/find/',
					},
				},
				descriptions: {},
			},
		} );
	} );

	it( 'writes a description into its field, then offers the rest with their cost', async () => {
		await show( ready() );
		expect( container.textContent ).toContain( '1 credit' );
		expect( button( 'Write the other 1' ) ).toBeUndefined();

		apiFetch.mockResolvedValueOnce( { text: 'Bread since 1962.' } );
		await press(
			container.querySelector( '[aria-label="Write it: About"]' )
		);

		expect( container.querySelector( 'textarea' ).value ).toBe(
			'Bread since 1962.'
		);
		expect( button( 'Write the other 1' ) ).toBeDefined();
		expect( button( 'Save 2 changes' ) ).toBeDefined();
	} );

	it( 'fills in an excerpt only when a page is opened, and ticks nothing by itself', async () => {
		await show(
			ready( {
				pages: [ { ...page( 7, 'About' ), excerpt: 'Our story.' } ],
			} )
		);
		const write = container.querySelector(
			'[aria-label="Write it: About"]'
		);

		// Focus alone, as when tabbing past, changes nothing and leaves the button where it is.
		await act( async () => write.focus() );
		expect( write.isConnected ).toBe( true );
		expect( container.querySelector( 'textarea' ) ).toBeNull();

		await press( button( 'About' ) );

		expect( container.querySelector( 'textarea' ).value ).toBe(
			'Our story.'
		);
		expect( button( 'Save 1 change' ) ).toBeDefined();
		expect(
			container.querySelector(
				'[aria-label="Save the description for About"]'
			).checked
		).toBe( false );
	} );

	it( 'stops writing the rest at the first one that fails', async () => {
		await show(
			ready( {
				links: [],
				pages: [
					page( 7, 'About' ),
					page( 8, 'Contact' ),
					page( 9, 'Visit' ),
				],
			} )
		);
		apiFetch.mockResolvedValueOnce( { text: 'Bread since 1962.' } );
		await press(
			container.querySelector( '[aria-label="Write it: About"]' )
		);

		apiFetch.mockRejectedValueOnce( { message: 'No credits left.' } );
		await press( button( 'Write the other 2' ) );

		expect( posts() ).toHaveLength( 2 );
		expect( container.textContent ).toContain( 'No credits left.' );
		expect( container.textContent ).toContain(
			'Stopped after writing 0 pages'
		);
	} );

	it( 'skips a page that got a description meanwhile and writes the rest', async () => {
		await show(
			ready( {
				links: [],
				pages: [
					page( 7, 'About' ),
					page( 8, 'Contact' ),
					page( 9, 'Visit' ),
				],
			} )
		);
		apiFetch.mockResolvedValueOnce( { text: 'Bread since 1962.' } );
		await press(
			container.querySelector( '[aria-label="Write it: About"]' )
		);

		apiFetch
			.mockRejectedValueOnce( {
				code: 'changed',
				message: 'This page has a description now.',
			} )
			.mockResolvedValueOnce( { text: 'Find us by the church.' } );
		await press( button( 'Write the other 2' ) );

		expect( posts().map( ( one ) => one.data.id ) ).toEqual( [ 7, 8, 9 ] );
		expect( container.textContent ).not.toContain( 'Stopped after' );
	} );

	it( 'pays for nothing more once the screen is gone', async () => {
		await show(
			ready( {
				links: [],
				pages: [
					page( 7, 'About' ),
					page( 8, 'Contact' ),
					page( 9, 'Visit' ),
				],
			} )
		);
		apiFetch.mockResolvedValueOnce( { text: 'Bread since 1962.' } );
		await press(
			container.querySelector( '[aria-label="Write it: About"]' )
		);

		let answer;
		apiFetch.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				answer = resolve;
			} )
		);
		await press( button( 'Write the other 2' ) );
		await act( async () => root.render( null ) );
		await act( async () => answer( { text: 'Find us by the church.' } ) );
		await flush();

		expect( posts() ).toHaveLength( 2 );
	} );

	it( 'says why nothing can be saved, and saves and writes nothing', async () => {
		await show(
			ready( {
				readOnly: {
					code: 'writes_off',
					message: 'Changing posts and pages is switched off.',
					url: '/settings',
				},
			} )
		);

		expect( container.textContent ).toContain(
			'Changing posts and pages is switched off.'
		);
		expect( button( 'Save 1 change' ).disabled ).toBe( true );
		expect(
			container.querySelector( '[aria-label="Write it: About"]' )
		).toBeNull();
		expect( button( 'Check again' ) ).toBeDefined();
	} );

	it( 'leaves alone a page typed by hand while the others are written', async () => {
		await show(
			ready( {
				links: [],
				pages: [
					page( 7, 'About' ),
					page( 8, 'Contact' ),
					page( 9, 'Visit' ),
				],
			} )
		);
		apiFetch.mockResolvedValueOnce( { text: 'Bread since 1962.' } );
		await press(
			container.querySelector( '[aria-label="Write it: About"]' )
		);
		let answer;
		apiFetch.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				answer = resolve;
			} )
		);
		await press( button( 'Write the other 2' ) );

		await press( button( 'Visit' ) );
		const field = [ ...container.querySelectorAll( 'textarea' ) ].pop();
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set.call( field, 'By the river.' );
			field.dispatchEvent(
				new window.Event( 'input', { bubbles: true } )
			);
		} );
		await act( async () => answer( { text: 'Find us by the church.' } ) );
		await flush();

		expect( posts().map( ( one ) => one.data.id ) ).toEqual( [ 7, 8 ] );
	} );

	it( 'says what it did not look at, list or show', async () => {
		await show(
			ready( {
				capped: true,
				unlisted: true,
				unchecked: [ { url: 'https://example.com/shut', title: '' } ],
				changed: {
					items: [],
					back: true,
					more: false,
					footer: true,
				},
			} )
		);

		expect( container.textContent ).toContain(
			'part of the site was not looked at'
		);
		expect( container.textContent ).toContain(
			'There are more than are listed here.'
		);
		expect( container.textContent ).toContain(
			'The footer needs an administrator.'
		);
	} );

	it( 'says how many it writes when there are more than one press holds', () => {
		expect( writeAllLabel( 34 ) ).toBe( 'Write 20 of the 34' );
	} );

	it( 'shows what was put right with the way back', async () => {
		await show(
			ready( {
				links: [],
				pages: [],
				changed: {
					items: [
						{
							title: 'Home',
							url: '/',
							what: 'link',
							count: 1,
							status: 'done',
							reason: '',
							current: true,
						},
						{
							title: 'Home',
							url: '/',
							what: 'description',
							count: 1,
							status: 'done',
							reason: '',
							current: true,
						},
					],
					back: true,
					more: false,
				},
			} )
		);

		expect( container.querySelector( 'h1' ).textContent ).toBe(
			'2 put right'
		);
		expect( container.textContent ).toContain(
			'Link and description put right'
		);
		expect( button( 'Put everything back' ) ).toBeDefined();
	} );

	it( 'starts the first check by itself', async () => {
		apiFetch.mockResolvedValueOnce( {
			status: 'none',
			blocked: null,
			changed: { items: [], back: false, more: false },
			chat: '/chat',
		} );
		apiFetch.mockResolvedValueOnce( {
			status: 'running',
			progress: { stage: 'links', done: 34, total: 56 },
			blocked: null,
			changed: { items: [], back: false, more: false },
			chat: '/chat',
		} );
		await act( async () => root.render( <SiteCheckApp /> ) );
		await flush();

		expect( posts()[ 0 ].path ).toBe( '/plume-pro/v1/site-check/start' );
		expect( container.textContent ).toContain( '34 of 56 links' );
	} );

	it( 'gives only an administrator the two switches, and saves what is pressed', async () => {
		await show( ready( { switches: { monthly: true, email: false } } ) );
		const [ monthly, email ] = [ 'Every month', 'Email me' ].map(
			( label ) => container.querySelector( `[aria-label="${ label }"]` )
		);
		expect( [ monthly.checked, email.checked ] ).toEqual( [ true, false ] );

		apiFetch.mockResolvedValueOnce(
			ready( { switches: { monthly: true, email: true } } )
		);
		await press( email );

		expect( posts() ).toEqual( [
			{
				path: '/plume-pro/v1/site-check/settings',
				method: 'POST',
				data: { email: true },
			},
		] );
	} );

	it( 'shows no switches to somebody who is not an administrator', async () => {
		await show( ready() );

		expect( container.textContent ).not.toContain( 'Every month' );
	} );
} );
