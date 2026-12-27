/**
 * Unit tests for the set-up of a site that already has pages. The frames are
 * stubs that say which address they were given: jsdom lays nothing out.
 *
 * @see plume-pro/src/site-setup/SiteSetupApp.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import SiteSetupApp from '../../src/site-setup/SiteSetupApp';
import mountRoot from '../../../tests/js/helpers/mountRoot';

jest.mock( '@wordpress/a11y', () => ( { speak: () => {} } ), {
	virtual: true,
} );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );
// The shared stub has no menu button, shows no words under a tick and lets
// every button submit.
jest.mock( '@wordpress/components', () => {
	const ReactStub = jest.requireActual( 'react' );
	const stubs = jest.requireActual( '@wordpress/components' );
	return {
		...stubs,
		// As the real one, a button does not submit unless it says so.
		Button: ( { type = 'button', ...props } ) =>
			ReactStub.createElement( stubs.Button, { type, ...props } ),
		DropdownMenu: () => null,
		CheckboxControl: ( { label, help, checked, onChange } ) =>
			ReactStub.createElement(
				'label',
				null,
				ReactStub.createElement( 'input', {
					type: 'checkbox',
					'aria-label': label,
					checked: !! checked,
					onChange: ( e ) => onChange( e.target.checked ),
				} ),
				label,
				help ? ReactStub.createElement( 'small', null, help ) : null
			),
	};
} );
jest.mock( '../../src/site-setup/SiteFrame', () => ( {
	__esModule: true,
	default: ( { url } ) => <span data-frame={ url } />,
	DESKTOP: 1280,
	PHONE: 390,
	useWidth: () => 0,
} ) );
jest.mock( '../../src/site-setup/PageThumb', () => ( { url } ) => (
	<span data-thumb={ url } />
) );

const page = ( name, title, more = {} ) => ( {
	name,
	title,
	purpose: '',
	wanted: true,
	state: 'planned',
	note: '',
	path: '',
	mode: 'replace',
	loses: [],
	links_left: [],
	figures: [],
	problem: '',
	cost: { low: 6, high: 10 },
	takes_posts: false,
	edited: false,
	to_check: [],
	live: false,
	hash: '',
	frame_url: `/new-${ name }`,
	today_url: `/today-${ name }`,
	open_url: '',
	edit_url: '',
	links: [],
	contacts: [],
	...more,
} );

const written = ( name, title, more = {} ) =>
	page( name, title, { state: 'written', hash: `h-${ name }`, ...more } );

const setup = ( more = {} ) => ( {
	id: 'one',
	kind: 'existing',
	step: 'business',
	version: 1,
	mine: true,
	owner_name: '',
	sentence: 'You run a bakery in Ely.',
	planning: false,
	note: '',
	read: true,
	understood: true,
	found: [],
	lead: 'p1',
	others: {},
	site: null,
	language: '',
	questions: [],
	answers: {},
	design: 'clear',
	designs: [ { id: 'clear', name: 'Clear', preview: '/preview' } ],
	pages: [],
	writing: [],
	asked: [],
	uses_credits: true,
	credits_left: 100,
	spent: 0,
	estimate: { low: 6, high: 10 },
	page_estimate: { low: 4, high: 8 },
	sample_page: { offer: false, ticked: false },
	front: null,
	menu: null,
	record: null,
	previews: {},
	frame_same_origin: true,
	drafts_stale: false,
	footer_examples: false,
	can: {
		write: true,
		publish: true,
		front: true,
		menu: true,
		undo: true,
		restart: true,
	},
	refusal: null,
	view_url: '/',
	...more,
} );

// A site with pages before anything was read.
const fresh = ( more = {} ) =>
	setup( {
		id: '',
		sentence: '',
		read: false,
		understood: false,
		lead: '',
		site: {
			pages: [
				'Home',
				'Services',
				'About',
				'Team',
				'Prices',
				'News',
				'Contact',
			].map( ( title ) => ( { title, url: `/${ title }` } ) ),
			home_note: '',
			can_read: true,
			estimate: { low: 4, high: 8 },
			plan_estimate: { low: 2, high: 2 },
		},
		estimate: { low: 4, high: 8 },
		...more,
	} );

let container;
let root;
mountRoot( ( view ) => ( { container, root } = view ) );

afterEach( () => apiFetch.mockReset() );

const flush = () => act( async () => {} );

async function open( state ) {
	apiFetch.mockResolvedValueOnce( state );
	await act( async () => {
		root.render( <SiteSetupApp chatUrl="/chat" footerUrl="" /> );
	} );
	await flush();
}

const heading = () => container.querySelector( 'h1' ).textContent;
const button = ( text ) =>
	[ ...container.querySelectorAll( 'button, a' ) ].find(
		( el ) =>
			el.textContent.trim() === text ||
			el.getAttribute( 'aria-label' ) === text
	);
const press = async ( element ) => {
	await act( async () => element.click() );
	await flush();
};
const sent = () => apiFetch.mock.calls.map( ( [ args ] ) => args );
const frames = () =>
	[ ...container.querySelectorAll( '[data-frame]' ) ].map( ( el ) =>
		el.getAttribute( 'data-frame' )
	);

test( 'a site with pages is asked about before it is read, with the price and where the words go', async () => {
	await open( fresh() );

	expect( heading() ).toBe( 'Shall I read your site first?' );
	expect( container.textContent ).toContain( 'and 2 more' );
	expect( container.textContent ).not.toContain( 'Contact' );
	expect( container.textContent ).toContain(
		'The words on these pages go to the AI you chose.'
	);
	expect( container.textContent ).toContain( 'About 4 to 8 credits.' );
	expect( frames() ).toEqual( [ '/' ] );

	apiFetch.mockResolvedValueOnce(
		fresh( {
			id: 'one',
			refusal: {
				code: 'no_answer',
				message:
					'I could not make sense of your pages. Tell me in a sentence instead.',
				url: '',
			},
		} )
	);
	await press( button( 'Read my site' ) );

	expect( sent()[ 1 ] ).toMatchObject( {
		path: '/plume-pro/v1/site-setup/read',
		method: 'POST',
	} );
	expect( heading() ).toBe( 'Tell me about your business' );
	expect( document.activeElement ).toBe( container.querySelector( 'h1' ) );
	expect( container.textContent ).toContain( 'About 2 credits.' );
} );

test( 'a refused reading keeps the screen and both ways on', async () => {
	await open(
		fresh( {
			id: 'one',
			refusal: {
				code: 'out_of_credits',
				message: 'No credits.',
				url: '',
			},
		} )
	);

	expect( heading() ).toBe( 'Shall I read your site first?' );
	expect( container.textContent ).toContain( 'No credits.' );
	expect( button( 'Read my site' ) ).toBeTruthy();
	expect( button( 'I’d rather tell you' ) ).toBeTruthy();
} );

test( 'what was understood is sent back with the contact details as one answer', async () => {
	const understood = setup( {
		understood: false,
		found: [
			{
				id: 'offer',
				label: 'What you offer',
				value: 'bread',
				from: { title: 'About', url: '/about' },
			},
			{
				id: 'phone',
				label: 'Phone',
				value: '01353',
				from: { title: 'Contact', url: '/contact' },
			},
			{ id: 'email', label: 'Email', value: '', from: null },
		],
		pages: [ page( 'p1', 'Home' ) ],
	} );
	await open( understood );
	expect( heading() ).toBe( 'Here is what I understood' );
	expect(
		container.querySelector(
			'textarea[aria-label="What you offer, from About"]'
		).value
	).toBe( 'bread' );

	await press( button( 'Contact' ) );
	expect( frames() ).toEqual( [ '/contact' ] );

	apiFetch.mockResolvedValueOnce(
		setup( { step: 'design', pages: [ page( 'p1', 'Home' ) ] } )
	);
	apiFetch.mockReturnValueOnce( new Promise( () => {} ) );
	await press( button( 'That’s right' ) );

	expect( sent()[ 1 ].data ).toEqual( {
		version: 1,
		sentence: 'You run a bakery in Ely.',
		answers: { offer: 'bread', reach: { phone: '01353', email: '' } },
	} );
	// With no question left, the leading page is written at once.
	expect( sent()[ 2 ].path ).toBe( '/plume-pro/v1/site-setup/pages/p1' );
} );

test( 'the last question of the sentence way says where the homepage words go', async () => {
	await open(
		setup( {
			read: false,
			understood: false,
			questions: [
				{ id: 'story', ask: 'How did it start?', type: 'box' },
			],
			pages: [ page( 'p1', 'Welcome' ) ],
		} )
	);

	expect( container.textContent ).toContain(
		'The words on Welcome go to the AI you chose.'
	);
	expect( container.textContent ).toContain( 'About 6 to 10 credits.' );
	// Their own site stands beside the question, never an example of another.
	expect( frames() ).toEqual( [ '/' ] );
} );

test( 'New and Today switch the large picture between the two pages', async () => {
	await open(
		setup( {
			step: 'design',
			pages: [ written( 'p1', 'Home', { path: '/' } ) ],
		} )
	);
	expect( frames() ).toEqual( [ '/preview' ] );
	expect(
		container.querySelector( '[role="group"]' ).getAttribute( 'aria-label' )
	).toBe( 'Version' );
	expect( button( 'New' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );

	await press( button( 'Today' ) );

	expect( button( 'Today' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
	expect( frames() ).toEqual( [ '/today-p1' ] );
} );

test( 'each row says what becomes of the page, and a page that stays shows today', async () => {
	await open(
		setup( {
			step: 'pages',
			others: {
				count: 54,
				builder: { name: 'Elementor', title: 'Team', count: 4 },
				home_note: '',
			},
			pages: [
				written( 'p1', 'Home' ),
				page( 'p2', 'Services', {
					wanted: false,
					loses: [ 'map', 'video' ],
				} ),
				page( 'p3', 'About', { wanted: false } ),
				page( 'p4', 'Our bread', {
					mode: 'new',
					purpose: 'What we bake.',
					today_url: '',
				} ),
			],
		} )
	);

	const row = ( name ) =>
		container.querySelector( `input[aria-label="${ name }"]` )
			.parentElement;
	expect( row( 'Home' ).querySelector( 'small' ) ).toBeNull();
	expect(
		[ ...row( 'Services' ).querySelectorAll( 'small > span' ) ].map(
			( line ) => line.textContent
		)
	).toEqual( [
		'Stays as it is',
		'Has a map and a video that a new version would not have',
	] );
	expect( row( 'Our bread' ).textContent ).toContain( 'What we bake.' );
	expect( container.textContent ).toContain(
		'Team and 3 more are made with Elementor and stay as they are.'
	);
	expect( container.textContent ).toContain(
		'50 other pages stay as they are.'
	);
	const thumbs = [ ...container.querySelectorAll( '[data-thumb]' ) ].map(
		( el ) => el.getAttribute( 'data-thumb' )
	);
	expect( thumbs ).toEqual( [ '/new-p1', '/today-p2', '/today-p3' ] );
} );

test( 'the leading page can be written again without its tick, and no other can', async () => {
	await open(
		setup( {
			step: 'pages',
			pages: [
				written( 'p1', 'Home', { wanted: false, loses: [ 'video' ] } ),
				written( 'p2', 'Services', { wanted: false } ),
			],
		} )
	);

	expect( button( 'Write Services again' ) ).toBeUndefined();
	apiFetch.mockResolvedValueOnce( setup( { step: 'pages' } ) );
	await press( button( 'Write Home again' ) );
	expect( sent().pop().path ).toContain( '/pages/p1' );
} );

test( 'a missing detail is typed on the check, and holds publishing until then', async () => {
	const missing = setup( {
		step: 'check',
		pages: [
			written( 'p1', 'Services', {
				to_check: [ { label: 'Phone number', text: '[phone number]' } ],
				hash: 'undrawn-one',
			} ),
		],
	} );
	await open( missing );

	expect( container.textContent ).toContain(
		'Fill in Phone number, or leave Services as it is.'
	);
	// It is drawn when the detail is saved, so there is nothing to draw yet.
	expect( button( 'Draw my pages' ) ).toBeUndefined();
	expect(
		button( 'Get ready to publish' ).getAttribute( 'aria-disabled' )
	).toBe( 'true' );

	const box = container.querySelector( 'input[aria-label="Phone number"]' );
	box.focus();
	await act( async () => {
		Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set.call( box, '01353 1' );
		box.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
	} );
	apiFetch.mockResolvedValueOnce( {
		...missing,
		version: 2,
		pages: [ written( 'p1', 'Services' ) ],
	} );
	await press( button( 'Save' ) );

	expect( sent()[ 1 ] ).toMatchObject( {
		path: '/plume-pro/v1/site-setup/pages/p1/details',
		data: { version: 1, details: { 'Phone number': '01353 1' } },
	} );
	expect(
		button( 'Get ready to publish' ).getAttribute( 'aria-disabled' )
	).toBeNull();
	// The box is gone, and the keyboard is not left nowhere.
	expect( document.activeElement ).toBe( container.querySelector( 'h1' ) );
} );

test( 'a page changed since it was written is written again or left, never published', async () => {
	const changed = setup( {
		step: 'check',
		pages: [ written( 'p1', 'Services', { edited: true } ) ],
	} );
	await open( changed );

	expect( container.textContent ).toContain(
		'Services has changed since Plume wrote it.'
	);
	expect(
		button( 'Get ready to publish' ).getAttribute( 'aria-disabled' )
	).toBe( 'true' );

	apiFetch.mockResolvedValueOnce( changed );
	await press( button( 'Write Services again' ) );

	expect( sent()[ 1 ].data ).toEqual( { again: true, hash: 'h-p1' } );

	apiFetch.mockResolvedValueOnce( changed );
	await press( button( 'Leave as it is: Services' ) );

	expect( sent()[ 2 ].data ).toEqual( {
		version: 1,
		pages: { p1: false },
	} );
} );

test( 'what changes is said page by page before publishing', async () => {
	await open(
		setup( {
			step: 'check',
			language: 'English',
			menu: {
				status: 'adds',
				reason: '',
				url: '',
				ticked: true,
			},
			pages: [
				written( 'p1', 'Services', {
					loses: [ 'map', 'video' ],
					links_left: [
						'Price list',
						'Gardens',
						'Shed',
						'Gate',
						'Pond',
					],
					figures: [ '45' ],
				} ),
			],
		} )
	);
	await press( button( 'Get ready to publish' ) );

	const said = container.textContent;
	expect( said ).toContain( 'New version, same address' );
	expect( said ).toContain( 'Will no longer have a map and a video' );
	expect( said ).toContain(
		'No longer links to Price list, Gardens, Shed and 2 more'
	);
	expect( said ).toContain( '45 on Services' );
	expect( said ).toContain( 'Only your English pages change.' );
	expect( said ).toContain( 'You can put everything back afterwards.' );
	// A new version keeps its place, so there is nothing to add to the menu.
	expect( said ).not.toContain( 'Add the new pages to your menu' );
} );

test( 'a new version that misses a detail at publishing goes back to its box', async () => {
	const ready = setup( {
		step: 'check',
		pages: [ written( 'p1', 'Services' ) ],
	} );
	await open( ready );
	await press( button( 'Get ready to publish' ) );
	apiFetch.mockRejectedValueOnce( {
		code: 'plume_setup_gaps',
		message: 'Some new versions still miss details.',
		data: { status: 409, names: [ 'Services' ], state: ready },
	} );

	await press( button( 'Publish my site' ) );

	expect( heading() ).toBe( 'Walk through your site' );
	expect( container.textContent ).toContain(
		'Some new versions still miss details.'
	);
} );

test( 'putting back says only what applies to pages that were written again', async () => {
	await open(
		setup( {
			step: 'live',
			record: {
				done: true,
				current: true,
				front: false,
				menu: false,
				sample: false,
				pages: [
					{
						mode: 'replace',
						title: 'Services',
						live: true,
						url: '/services',
						edit_url: '',
					},
				],
				left: [],
			},
		} )
	);
	await press( button( 'Put everything back' ) );

	const dialog = document.querySelector( '[role="dialog"]' );
	expect( dialog.textContent ).toContain(
		'Your pages go back to how they were.'
	);
	expect( dialog.textContent ).not.toContain( 'become drafts' );
	expect( dialog.querySelector( 'input' ) ).toBeNull();
} );

test( 'a site whose pages may none be written again offers chat', async () => {
	await open(
		setup( {
			kind: 'none',
			id: '',
			sentence: '',
			read: false,
			understood: false,
			refusal: {
				code: 'none',
				message: 'Your pages are made with Elementor.',
				url: '/chat',
			},
		} )
	);

	expect( heading() ).toBe( 'Your pages are made with Elementor.' );
	expect( button( 'Open chat' ).getAttribute( 'href' ) ).toBe( '/chat' );
} );

// Answers when the test says so.
const later = () => {
	let answer;
	let fail;
	apiFetch.mockReturnValueOnce(
		new Promise( ( resolve, reject ) => {
			answer = resolve;
			fail = reject;
		} )
	);
	return {
		answer: async ( value ) => {
			await act( async () => answer( value ) );
			await flush();
		},
		fail: async ( error ) => {
			await act( async () => fail( error ) );
			await flush();
		},
	};
};
const box = ( name ) =>
	container.querySelector( `input[aria-label="${ name }"]` );
const ticking = ( ...wanted ) =>
	setup( {
		step: 'pages',
		pages: [ 'Home', 'Services', 'About' ].map( ( title, index ) =>
			page( `p${ index + 1 }`, title, {
				wanted: wanted[ index ] ?? false,
			} )
		),
	} );

test( 'a tick shows at once, and later ones wait their turn to be saved', async () => {
	await open( ticking() );
	const first = later();

	await press( box( 'Home' ) );
	await press( box( 'Services' ) );
	await press( box( 'About' ) );

	expect( box( 'Services' ).checked ).toBe( true );
	expect( button( 'Write 3 pages' ) ).toBeDefined();
	expect( sent() ).toHaveLength( 2 );

	const second = later();
	await first.answer( { ...ticking( true ), version: 2 } );

	expect( sent()[ 2 ].data ).toEqual( {
		version: 2,
		pages: { p2: true, p3: true },
	} );

	apiFetch.mockResolvedValue( { ...ticking( true, true, true ), version: 4 } );
	await press( button( 'Write 3 pages' ) );

	// Writing waits for the last save, and then names the set-up as it is.
	expect( sent() ).toHaveLength( 3 );

	await second.answer( { ...ticking( true, true, true ), version: 3 } );

	expect( sent()[ 3 ].data ).toEqual( { version: 3, asked: true } );
} );

test( 'a tick that cannot be saved is taken back, and nothing that waited is sent', async () => {
	await open( ticking( true ) );
	const save = later();

	await press( box( 'Services' ) );
	await press( button( 'Write 2 pages' ) );
	const leaving = new window.MouseEvent( 'click', {
		bubbles: true,
		cancelable: true,
	} );
	await act( async () => button( 'Save and leave' ).dispatchEvent( leaving ) );

	expect( leaving.defaultPrevented ).toBe( true );

	await save.fail( {
		code: 'plume_setup_stale',
		message: 'This was changed in another tab.',
		data: { status: 409, state: { ...ticking( true ), version: 2 } },
	} );

	expect( box( 'Services' ).checked ).toBe( false );
	expect( container.textContent ).toContain(
		'This was changed in another tab.'
	);
	expect( sent() ).toHaveLength( 2 );
} );

test( 'a button that stays busy says that the person can carry on later', async () => {
	jest.useFakeTimers();
	try {
		apiFetch.mockResolvedValue(
			setup( {
				step: 'check',
				publishing: true,
				pages: [ written( 'p1', 'Services' ) ],
			} )
		);
		await act( async () => {
			root.render( <SiteSetupApp chatUrl="/chat" footerUrl="" /> );
		} );
		await press( button( 'Get ready to publish' ) );

		expect( container.textContent ).not.toContain( 'If this stays' );

		await act( async () => jest.advanceTimersByTime( 20000 ) );

		expect( container.textContent ).toContain(
			'If this stays, you can carry on from here in a few minutes.'
		);
	} finally {
		jest.useRealTimers();
	}
} );

test( 'a page that can no longer be written over sends publishing back to the check', async () => {
	const ready = setup( {
		step: 'check',
		pages: [ written( 'p1', 'Services', { loses: [ 'links' ] } ) ],
	} );
	await open( ready );
	await press( button( 'Get ready to publish' ) );
	// Each lost link has a row of its own.
	expect( container.textContent ).not.toContain( 'Will no longer have' );
	apiFetch.mockResolvedValueOnce( {
		...ready,
		refusal: {
			code: 'page_builder',
			message: 'Services: made with Elementor.',
			url: '',
		},
		pages: [
			written( 'p1', 'Services', { problem: 'Made with Elementor.' } ),
		],
	} );

	await press( button( 'Publish my site' ) );

	expect( heading() ).toBe( 'Walk through your site' );
	expect( button( 'Leave as it is: Services' ) ).toBeDefined();
} );

test( 'only somebody else is told that an administrator can set the front page', async () => {
	const publish = async ( forAdmin ) => {
		await open(
			setup( {
				step: 'check',
				front: {
					offer: false,
					ticked: false,
					warning: '',
					for_admin: forAdmin,
				},
				can: { write: true, publish: true, front: false },
				pages: [ written( 'p1', 'Services' ) ],
			} )
		);
		await press( button( 'Get ready to publish' ) );
		return container.textContent;
	};

	expect( await publish( true ) ).toContain(
		'An administrator can make Home your front page.'
	);
	await act( async () => root.render( null ) );
	expect( await publish( false ) ).not.toContain( 'An administrator can' );
} );

test( 'a found phone number is read from the left in every language', async () => {
	await open(
		setup( {
			understood: false,
			found: [
				{ id: 'phone', label: 'Phone', value: '01632 1', from: null },
			],
			pages: [ page( 'p1', 'Home' ) ],
		} )
	);

	expect( box( 'Phone' ).getAttribute( 'dir' ) ).toBe( 'ltr' );
} );
