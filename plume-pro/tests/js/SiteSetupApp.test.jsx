/**
 * Unit tests for the screen that sets up a new site. The frames are left out:
 * jsdom lays nothing out, so they are tried in a real browser.
 *
 * @see plume-pro/src/site-setup/SiteSetupApp.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import SiteSetupApp from '../../src/site-setup/SiteSetupApp';
import { POLL_MS } from '../../src/site-setup/useSetup';
import mountRoot from '../../../tests/js/helpers/mountRoot';

const mockSpeak = jest.fn();
jest.mock(
	'@wordpress/a11y',
	() => ( { speak: ( ...a ) => mockSpeak( ...a ) } ),
	{
		virtual: true,
	}
);
jest.mock( '@wordpress/api-fetch', () => jest.fn() );
// The shared stub has no menu button.
jest.mock( '@wordpress/components', () => ( {
	...jest.requireActual( '@wordpress/components' ),
	DropdownMenu: ( { controls } ) =>
		controls.map( ( control ) => (
			<button key={ control.title } onClick={ control.onClick }>
				{ control.title }
			</button>
		) ),
} ) );
jest.mock( '../../src/site-setup/SiteFrame', () => ( {
	__esModule: true,
	default: () => null,
	DESKTOP: 1280,
	PHONE: 390,
	useWidth: () => 0,
} ) );
jest.mock( '../../src/site-setup/PageThumb', () => () => null );

const page = ( name, title, more = {} ) => ( {
	name,
	title,
	purpose: '',
	wanted: true,
	state: 'planned',
	credits: 0,
	path: '',
	edited: false,
	to_check: [],
	links: [],
	contacts: [],
	hash: '',
	frame_url: '',
	open_url: '',
	edit_url: '',
	...more,
} );

const setup = ( more = {} ) => ( {
	step: 'business',
	version: 1,
	mine: true,
	owner_name: '',
	sentence: '',
	planning: false,
	note: '',
	questions: [],
	answers: {},
	design: 'clear',
	designs: [ { id: 'clear', name: 'Clear', preview: '' } ],
	pages: [],
	writing: [],
	asked: [],
	uses_credits: true,
	credits_left: 100,
	spent: 0,
	estimate: { low: 2, high: 2 },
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

const questions = [
	{
		id: 'prices',
		ask: 'Would you like prices on the site?',
		type: 'choice',
		choices: [ { id: 'no', label: 'No prices' } ],
	},
	{ id: 'story', ask: 'How did it start?', type: 'box', example: '' },
];

const written = setup( {
	step: 'check',
	version: 4,
	sentence: 'We sell plants.',
	pages: [
		page( 'p1', 'Home', {
			state: 'written',
			hash: 'abc',
			to_check: [
				{ label: 'Add your email address', text: '[email address]' },
			],
		} ),
	],
} );

let container;
let root;
mountRoot( ( view ) => ( { container, root } = view ) );

afterEach( () => {
	jest.useRealTimers();
	apiFetch.mockReset();
	mockSpeak.mockReset();
} );

const flush = () => act( async () => {} );

async function open( ...states ) {
	states.forEach( ( state ) => apiFetch.mockResolvedValueOnce( state ) );
	await act( async () => {
		root.render( <SiteSetupApp chatUrl="/chat" footerUrl="" /> );
	} );
	await flush();
}

const heading = () => container.querySelector( 'h1' ).textContent;
const button = ( text ) =>
	[ ...document.querySelectorAll( 'button, a' ) ].find(
		( el ) => el.textContent.trim() === text
	);
const press = async ( element ) => {
	await act( async () => element.click() );
	await flush();
};
const sent = () => apiFetch.mock.calls.map( ( [ args ] ) => args );

test( 'a tapped choice is sent with the version and the next question takes focus', async () => {
	const asking = setup( {
		sentence: 'We sell plants.',
		questions,
		pages: [ page( 'p1', 'Home' ) ],
	} );
	await open( asking );
	apiFetch.mockResolvedValueOnce( {
		...asking,
		version: 2,
		answers: { prices: 'no' },
	} );

	await press( button( 'No prices' ) );

	expect( sent()[ 1 ] ).toMatchObject( {
		path: '/plume-pro/v1/site-setup/answers',
		data: { version: 1, answers: { prices: 'no' } },
	} );
	expect( heading() ).toBe( 'How did it start?' );
	expect( document.activeElement.textContent ).toBe( 'How did it start?' );
} );

test( 'a request that is out of date shows the newer state and says why', async () => {
	const asking = setup( {
		sentence: 'We sell plants.',
		questions,
		pages: [ page( 'p1', 'Home' ) ],
	} );
	await open( asking );
	apiFetch.mockRejectedValueOnce( {
		code: 'plume_setup_stale',
		message: 'This was changed elsewhere.',
		data: {
			status: 409,
			state: { ...asking, version: 3, spent: 7 },
		},
	} );

	await press( button( 'No prices' ) );

	expect( container.textContent ).toContain( 'This was changed elsewhere.' );
	apiFetch.mockResolvedValueOnce( { ...asking, version: 4 } );
	await press( button( 'No prices' ) );
	expect( sent()[ 2 ].data.version ).toBe( 3 );
} );

test( 'a write that is lost is never sent again, and the state is asked for until it is done', async () => {
	jest.useFakeTimers();
	const pages = setup( {
		step: 'pages',
		sentence: 'We sell plants.',
		pages: [ page( 'p1', 'Home' ) ],
		asked: [ 'p1' ],
	} );
	const busy = {
		...pages,
		writing: [ 'p1' ],
		pages: [ page( 'p1', 'Home', { state: 'writing' } ) ],
	};
	apiFetch.mockResolvedValueOnce( pages );
	apiFetch.mockRejectedValueOnce( { code: 'fetch_error' } );
	apiFetch.mockResolvedValueOnce( busy );
	apiFetch.mockResolvedValueOnce( {
		...pages,
		pages: [ page( 'p1', 'Home', { state: 'written' } ) ],
	} );
	apiFetch.mockResolvedValue( pages );
	await act( async () => {
		root.render( <SiteSetupApp chatUrl="/chat" footerUrl="" /> );
	} );
	await flush();

	expect( container.textContent ).toContain( 'Writing…' );
	await act( async () => jest.advanceTimersByTime( POLL_MS ) );
	await flush();

	expect( mockSpeak ).toHaveBeenCalledWith( 'Home is ready.' );
	expect(
		sent().filter( ( call ) => call.path.endsWith( '/pages/p1' ) )
	).toHaveLength( 1 );
} );

test( 'a page that failed is written again only when the person asks', async () => {
	const failed = setup( {
		step: 'pages',
		version: 2,
		sentence: 'We sell plants.',
		pages: [ page( 'p1', 'Home', { state: 'failed' } ) ],
		asked: [ 'p1' ],
	} );
	await open( failed );
	expect( apiFetch ).toHaveBeenCalledTimes( 1 );

	apiFetch.mockResolvedValueOnce( { ...failed, version: 3 } );
	apiFetch.mockResolvedValueOnce( { ...failed, version: 3 } );
	await press( button( 'Write 1 page' ) );
	await flush();

	expect(
		sent().map( ( call ) => call.path.split( 'site-setup' )[ 1 ] )
	).toEqual( [ '', '/choices', '/pages/p1' ] );
} );

test( 'the site is published only once the gaps are ticked, with the drafts that were seen', async () => {
	await open( written );
	await press( button( 'Get ready to publish' ) );

	expect( heading() ).toBe( 'What changes when you publish' );
	const publish = button( 'Publish my site' );
	expect( publish.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
	await press( publish );
	expect( apiFetch ).toHaveBeenCalledTimes( 1 );

	await press( container.querySelector( 'input[type="checkbox"]' ) );
	apiFetch.mockResolvedValueOnce( written );
	await press( button( 'Publish my site' ) );

	expect( sent()[ 1 ] ).toMatchObject( {
		path: '/plume-pro/v1/site-setup/publish',
		data: { version: 4, hashes: { p1: 'abc' }, gaps_seen: true },
	} );
} );

test( 'putting everything back asks once first', async () => {
	await open(
		setup( {
			step: 'live',
			sentence: 'We sell plants.',
			pages: [ page( 'p1', 'Home', { state: 'written' } ) ],
			record: {
				done: true,
				pages: [],
				front: true,
				menu: false,
				sample: true,
			},
		} )
	);

	await press( button( 'Put everything back' ) );

	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	expect( document.body.textContent ).toContain(
		'Your new pages become drafts. Your front page goes back to how it was. Sample Page comes back.'
	);
} );

test( 'the published site is left for the chat, and can be hidden from it', async () => {
	await open(
		setup( {
			step: 'live',
			record: { done: true, pages: [] },
		} )
	);

	expect( button( 'Back to chat' ) ).toBeDefined();
	apiFetch.mockRejectedValueOnce( { message: 'No.' } );
	await press( button( 'Hide this from chat' ) );
	expect( sent()[ 1 ].path ).toBe( '/plume-pro/v1/site-setup/hide' );
} );

const gap = { label: 'Add your email address', text: '[email address]' };
const twoPages = {
	...written,
	pages: [
		page( 'p1', 'Home', {
			state: 'written',
			hash: 'a',
			frame_url: '/?frame=1',
			path: '/home/',
			to_check: [ gap ],
			edit_url: '/edit/1',
			links: [ { words: 'Services', url: '/services/' } ],
		} ),
		page( 'p2', 'Services', {
			state: 'written',
			hash: 'b',
			frame_url: '/?frame=2',
			path: '/services/',
			to_check: [ gap ],
			edit_url: '/edit/2',
			links: [
				{ words: 'Home', url: '/plume-page-p1/' },
				{ words: 'Our map', url: 'https://example.net/map' },
			],
			contacts: [ { words: 'Ring us', url: 'tel:0123' } ],
		} ),
	],
};

test( 'a detail that several pages miss has one row, with the editor beside the page shown', async () => {
	await open( twoPages );

	const rows = container.querySelectorAll( '.plume-setup-rows li' );
	expect( rows ).toHaveLength( 1 );
	const opens = () =>
		[ ...rows[ 0 ].querySelectorAll( '[href]' ) ].map( ( a ) =>
			a.getAttribute( 'href' )
		);
	expect( opens() ).toEqual( [ '/edit/1' ] );

	await press( button( 'Services' ) );
	expect( opens() ).toEqual( [ '/edit/2' ] );
} );

test( 'before publishing only the links that leave the new pages are listed', async () => {
	await open( twoPages );
	await press( button( 'Get ready to publish' ) );

	const links = container.querySelector( '.plume-setup-links' ).textContent;
	expect( links ).toContain( 'https://example.net/map' );
	expect( links ).toContain( '0123' );
	expect( links ).not.toContain( '/services/' );
	expect( links ).not.toContain( 'plume-page-' );
} );

test( 'before publishing each address is listed once, with the pages it is on', async () => {
	const mail = { words: 'Write to us', url: 'mailto:hello@example.net' };
	await open( {
		...twoPages,
		pages: [
			{ ...twoPages.pages[ 0 ], contacts: [ mail ], links: [] },
			{
				...twoPages.pages[ 1 ],
				contacts: [ mail, { words: 'Write to us', url: 'tel:0123' } ],
				links: [],
			},
		],
	} );
	await press( button( 'Get ready to publish' ) );

	const rows = [
		...container.querySelector( '.plume-setup-links' ).children,
	].map( ( row ) => [ ...row.children ].map( ( part ) => part.textContent ) );
	expect( rows ).toEqual( [
		[ 'hello@example.net', 'Home, Services' ],
		[ '0123', 'Services' ],
	] );
} );

test( 'the check is offered beside unwritten pages only once writing has stopped', async () => {
	const fresh = setup( {
		step: 'pages',
		sentence: 'We sell plants.',
		pages: [
			page( 'p1', 'Home', { state: 'written' } ),
			page( 'p2', 'Services' ),
		],
	} );
	await open( fresh );
	expect( button( 'Check my pages' ) ).toBeUndefined();
	expect( container.textContent ).toContain( 'About 2 credits.' );

	apiFetch.mockResolvedValueOnce( {
		...fresh,
		asked: [ 'p2' ],
		pages: [ fresh.pages[ 0 ], page( 'p2', 'Services' ) ],
	} );
	apiFetch.mockResolvedValueOnce( {
		...fresh,
		version: 2,
		asked: [ 'p2' ],
		pages: [
			fresh.pages[ 0 ],
			page( 'p2', 'Services', { state: 'failed' } ),
		],
	} );
	await press( button( 'Write 1 page' ) );
	await flush();

	expect( button( 'Check my pages' ) ).toBeDefined();
	expect( container.textContent ).toContain(
		'Services could not be written. Try again.'
	);
} );

test( 'a written page is marked by its tick, not by a line of text', async () => {
	await open(
		setup( {
			step: 'pages',
			sentence: 'x',
			pages: [ page( 'p1', 'Home', { state: 'written' } ) ],
		} )
	);

	expect(
		container.querySelector( '[aria-label="Written"]' )
	).not.toBeNull();
	expect( container.querySelector( 'small' ) ).toBeNull();
} );

test( 'a page is not asked for again while another is being written', async () => {
	const failed = page( 'p1', 'Home', { state: 'failed' } );
	const state = setup( {
		step: 'pages',
		sentence: 'x',
		asked: [ 'p1', 'p2' ],
		pages: [ failed, page( 'p2', 'Services' ) ],
	} );
	apiFetch.mockResolvedValueOnce( state );
	apiFetch.mockReturnValueOnce( new Promise( () => {} ) );
	await open();
	await flush();

	expect( button( 'Try again' ).getAttribute( 'aria-disabled' ) ).toBe(
		'true'
	);
} );

test( 'a page the scheduled action writes is polled for until it shows how it ended', async () => {
	jest.useFakeTimers();
	const busy = setup( {
		step: 'pages',
		sentence: 'x',
		asked: [ 'p1' ],
		writing: [ 'p1' ],
		pages: [ page( 'p1', 'Home', { state: 'writing' } ) ],
	} );
	await open( busy );
	expect( heading() ).toBe( 'Writing your pages' );
	apiFetch.mockResolvedValueOnce( {
		...busy,
		asked: [],
		writing: [],
		pages: [ page( 'p1', 'Home', { state: 'failed' } ) ],
	} );

	await act( async () => jest.advanceTimersByTime( POLL_MS ) );
	await flush();

	expect( heading() ).toBe( 'Your pages' );
	expect( button( 'Try again' ) ).toBeDefined();
	expect( sent().every( ( call ) => ! call.method ) ).toBe( true );
} );

test( 'a write the server turns away does not leave the pages showing as being written', async () => {
	jest.useFakeTimers();
	const state = setup( {
		step: 'pages',
		sentence: 'x',
		asked: [ 'p1' ],
		pages: [ page( 'p1', 'Home' ) ],
	} );
	apiFetch.mockResolvedValueOnce( state );
	apiFetch.mockRejectedValueOnce( {
		code: 'plume_setup_busy',
		message: 'Still busy.',
		data: { status: 409, state },
	} );
	await open();
	await flush();
	expect( heading() ).toBe( 'Your pages' );

	// Still asked for, so what the server does with it later is shown.
	apiFetch.mockResolvedValue( {
		...state,
		pages: [ page( 'p1', 'Home', { state: 'written' } ) ],
	} );
	await act( async () => jest.advanceTimersByTime( POLL_MS ) );
	await flush();

	expect( labelled( 'Written' ) ).not.toBeNull();
	expect(
		sent().filter( ( call ) => call.path.endsWith( '/pages/p1' ) )
	).toHaveLength( 1 );
} );

test.each( [
	[ 'the first sentence', setup(), 'Tell me about your business' ],
	[
		'somebody else’s set-up',
		setup( { mine: false, owner_name: 'Robin' } ),
		'Robin is setting up this site.',
	],
	[
		'a site that cannot be set up',
		setup( {
			refusal: { code: 'not_empty', message: 'Only empty sites.' },
		} ),
		'Only empty sites.',
	],
	[
		'a homepage that is written',
		setup( {
			step: 'design',
			sentence: 'x',
			pages: [ page( 'p1', 'Home', { state: 'written' } ) ],
		} ),
		'Which design suits you?',
	],
	[ 'the drafts', written, 'Walk through your site' ],
] )( 'opens at %s', async ( _what, state, expected ) => {
	await open( state );

	expect( heading() ).toBe( expected );
} );

const labelled = ( label ) =>
	document.querySelector( `[aria-label="${ label }"]` );
const pagesStep = ( more = {} ) =>
	setup( {
		step: 'pages',
		sentence: 'x',
		pages: [
			page( 'p1', 'Home', { state: 'written' } ),
			page( 'p2', 'About', { state: 'written' } ),
		],
		...more,
	} );

test( 'a written page other than the homepage can be left out', async () => {
	const state = pagesStep();
	await open( state );
	const boxes = container.querySelectorAll( 'input[type="checkbox"]' );
	expect( boxes ).toHaveLength( 1 );

	apiFetch.mockResolvedValueOnce( state );
	await press( boxes[ 0 ] );

	expect( sent()[ 1 ].data ).toEqual( { version: 1, pages: { p2: false } } );
} );

test( 'each button that writes has its estimate beside it', async () => {
	await open( pagesStep() );

	expect( labelled( 'Write About again' ) ).not.toBeNull();
	expect( container.textContent ).toContain( 'About 4 to 8 credits a page.' );
} );

test( 'a row button names its page', async () => {
	await open(
		pagesStep( {
			pages: [
				page( 'p1', 'Home', { state: 'failed' } ),
				page( 'p2', 'About', {
					state: 'written',
					edited: true,
					edit_url: '/edit/2',
				} ),
			],
		} )
	);

	expect( labelled( 'Try again: Home' ) ).not.toBeNull();
	expect( labelled( 'Open page: About' ) ).not.toBeNull();
} );

test( 'nothing is offered to write while writing is not possible', async () => {
	await open(
		pagesStep( {
			asked: [ 'p2' ],
			pages: [
				page( 'p1', 'Home', { state: 'written' } ),
				page( 'p2', 'About' ),
			],
			can: { write: false, restart: true },
			refusal: {
				code: 'writes_off',
				message: 'Switched off.',
				url: '/s',
			},
		} )
	);

	expect( heading() ).toBe( 'Your pages' );
	expect( button( 'Write 1 page' ) ).toBeUndefined();
	expect( button( 'Check my pages' ) ).toBeDefined();
	expect( button( 'Put it right' ) ).toBeDefined();
	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
} );

test( 'why publishing went back to the check is shown there', async () => {
	await open( written );
	await press( button( 'Get ready to publish' ) );
	await press( container.querySelector( 'input[type="checkbox"]' ) );
	const stale = { ...written, drafts_stale: true };
	apiFetch.mockRejectedValueOnce( {
		code: 'plume_setup_redraw',
		message: 'Look at them again.',
		data: { status: 409, state: stale },
	} );
	apiFetch.mockResolvedValueOnce( { ...written, version: 5 } );
	await press( button( 'Publish my site' ) );
	await flush();

	expect( heading() ).toBe( 'Walk through your site' );
	expect( container.textContent ).toContain( 'Look at them again.' );
} );

test( 'a redraw that is refused is not tried again by itself', async () => {
	const stale = { ...written, drafts_stale: true };
	apiFetch.mockResolvedValueOnce( stale );
	apiFetch.mockResolvedValue( {
		...stale,
		version: 5,
		refusal: { code: 'locked', message: 'Somebody has it open.', url: '' },
	} );
	await open();
	await flush();

	expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	expect( container.textContent ).toContain( 'Somebody has it open.' );
	expect( button( 'Draw my pages' ) ).toBeDefined();
} );

test( 'a half published set-up with nothing live can be put back and carried on', async () => {
	const half = {
		...written,
		record: { done: false, pages: [] },
	};
	await open( half );
	await press( button( 'Get ready to publish' ) );
	expect( button( 'Start again' ) ).toBeDefined();
	await press( button( 'Put everything back' ) );
	apiFetch.mockResolvedValueOnce( { ...written, version: 6, left: [] } );
	await press(
		[ ...document.querySelectorAll( 'button' ) ]
			.filter( ( el ) => el.textContent === 'Put everything back' )
			.pop()
	);

	expect( heading() ).toBe( 'Walk through your site' );
} );

test( 'what stayed is still said when the set-up goes on after putting back', async () => {
	await open( { ...written, record: { done: false, pages: [] } } );
	await press( button( 'Get ready to publish' ) );
	await press( button( 'Put everything back' ) );
	apiFetch.mockResolvedValueOnce( {
		...written,
		version: 6,
		left: [ { title: 'About', reason: 'It stays published.', url: '' } ],
	} );
	await press(
		[ ...document.querySelectorAll( 'button' ) ]
			.filter( ( el ) => el.textContent === 'Put everything back' )
			.pop()
	);

	expect( heading() ).toBe( 'Walk through your site' );
	expect( container.textContent ).toContain( 'About: It stays published.' );
} );

test( 'pages that stayed published after putting back are listed with why', async () => {
	await open(
		setup( {
			step: 'live',
			sentence: 'x',
			record: { done: true, pages: [] },
		} )
	);
	await press( button( 'Put everything back' ) );
	apiFetch.mockResolvedValueOnce(
		setup( {
			left: [
				{ title: 'About', reason: 'You changed it.', url: '/edit' },
			],
		} )
	);
	await press(
		[ ...document.querySelectorAll( 'button' ) ]
			.filter( ( el ) => el.textContent === 'Put everything back' )
			.pop()
	);

	expect( heading() ).toBe( 'Everything else is back as it was' );
	expect( container.textContent ).toContain( 'You changed it.' );
	expect( container.textContent ).toContain(
		'New pages not listed here are drafts again.'
	);
} );

test( 'another person sees a finished site as live', async () => {
	await open(
		setup( {
			mine: false,
			owner_name: 'Robin',
			step: 'live',
			record: { done: true, pages: [] },
		} )
	);

	expect( heading() ).toBe( 'Your site is live' );
	expect( button( 'View my site' ) ).toBeDefined();
	expect( button( 'Put everything back' ) ).toBeDefined();
} );

test( 'after putting back, the drafts that are left are linked and no preview stays', async () => {
	await open(
		setup( {
			step: 'live',
			sentence: 'x',
			record: { done: true, pages: [], sample: true },
		} )
	);
	await press( button( 'Put everything back' ) );
	apiFetch.mockResolvedValueOnce(
		setup( { drafts_url: '/drafts', left: [] } )
	);
	await press(
		[ ...document.querySelectorAll( 'button' ) ]
			.filter( ( el ) => el.textContent === 'Put everything back' )
			.pop()
	);

	expect( heading() ).toBe( 'Your site is back as it was' );
	expect( button( 'See your drafts' ).getAttribute( 'href' ) ).toBe(
		'/drafts'
	);
	expect( container.querySelector( '.plume-setup__stage' ) ).toBeNull();
} );

test( 'a mistyped address on a draft does not break the screen', async () => {
	await open( {
		...written,
		pages: [
			{
				...written.pages[ 0 ],
				to_check: [],
				links: [ { words: 'Broken', url: 'http://' } ],
			},
		],
	} );
	await press( button( 'Get ready to publish' ) );

	expect(
		container.querySelector( '.plume-setup-links' ).textContent
	).toContain( 'http://' );
} );

const half = ( record = {}, more = {} ) => ( {
	...written,
	record: {
		done: false,
		undoing: false,
		current: true,
		pages: [ { title: 'Home', live: true, url: '/', edit_url: '/edit/1' } ],
		...record,
	},
	...more,
} );

test( 'a publishing that did not finish opens on what is live, with the way back', async () => {
	await open( half() );

	expect( heading() ).toBe( 'What changes when you publish' );
	expect( container.textContent ).toContain( 'Publishing did not finish.' );
	expect( container.textContent ).toContain( 'Already live' );
	expect( button( 'Put everything back' ) ).toBeDefined();
	expect( button( 'Back' ) ).toBeUndefined();
} );

test( 'while another request publishes, the screen waits and moves on by itself', async () => {
	jest.useFakeTimers();
	apiFetch.mockResolvedValueOnce( half( {}, { publishing: true } ) );
	apiFetch.mockResolvedValue(
		half( { done: true }, { step: 'live', publishing: false } )
	);
	await open();

	expect( button( 'Publishing…' ) ).toBeDefined();
	expect( button( 'Put everything back' ) ).toBeUndefined();
	await act( async () => jest.advanceTimersByTime( POLL_MS ) );
	await flush();

	expect( heading() ).toBe( 'Your site is live' );
} );

test( 'a server’s error page is said in plain words, and what changed is asked for', async () => {
	await open( written );
	await press( button( 'Get ready to publish' ) );
	await press( container.querySelector( 'input[type="checkbox"]' ) );
	apiFetch.mockRejectedValueOnce( {
		code: 'internal_server_error',
		message:
			'<p>There has been a critical error on this website.</p><p><a href="https://wordpress.org/">Learn more</a></p>',
		data: { status: 500 },
	} );
	apiFetch.mockResolvedValueOnce( half() );
	await press( button( 'Publish my site' ) );

	expect( container.textContent ).toContain(
		'Something went wrong on your site. Please try again.'
	);
	expect( container.textContent ).not.toContain( '<p>' );
	expect( container.textContent ).toContain( 'Already live' );
} );

test( 'an answer with nothing in it is an error, not a blank screen', async () => {
	await open( written );
	apiFetch.mockResolvedValueOnce( null );
	apiFetch.mockResolvedValueOnce( written );
	await press( button( 'Change the design' ) );
	await press( button( 'Use Clear' ) );

	expect( container.textContent ).toContain(
		'Your site sent back nothing. Please try again.'
	);
} );

test( 'a tab left behind takes the set-up that replaced its own', async () => {
	const asking = setup( {
		id: 'old',
		version: 9,
		sentence: 'We sell plants.',
		questions,
		pages: [ page( 'p1', 'Home' ) ],
	} );
	await open( asking );
	apiFetch.mockRejectedValueOnce( {
		code: 'plume_setup_none',
		message: 'There is no set-up under way.',
		data: { status: 404, state: setup( { id: '', version: 0 } ) },
	} );

	await press( button( 'No prices' ) );

	expect( heading() ).toBe( 'Tell me about your business' );
} );

test( 'Skip and Back take focus to the question they lead to', async () => {
	await open(
		setup( {
			sentence: 'We sell plants.',
			questions,
			pages: [ page( 'p1', 'Home' ) ],
		} )
	);

	await press( button( 'Skip' ) );
	expect( document.activeElement.textContent ).toBe( 'How did it start?' );

	await press( button( 'Back' ) );
	expect( document.activeElement.textContent ).toBe(
		'Would you like prices on the site?'
	);
} );

test.each( [
	[ 'never began to be put back', false, 'Publishing did not finish' ],
	[ 'is half put back', true, 'Not everything is back yet' ],
] )( 'a site that %s says so', async ( _what, undoing, expected ) => {
	await open(
		half(
			{ undoing, current: false, pages: [] },
			{ step: 'business', sentence: '', pages: [] }
		)
	);

	expect( heading() ).toBe( expected );
} );

test( 'what is still published after putting back is listed on coming back', async () => {
	await open( half( { undoing: true } ) );

	expect( heading() ).toBe( 'Not everything is back yet' );
	expect( container.textContent ).toContain( 'Still published' );
} );

test( 'whatever was left is listed with its reason on coming back', async () => {
	await open(
		half( {
			undoing: true,
			left: [
				{
					title: 'Front page',
					reason: 'The menu could not be saved.',
					url: '',
				},
			],
		} )
	);

	expect( container.textContent ).toContain( 'Front page' );
	expect( container.textContent ).toContain( 'The menu could not be saved.' );
	expect( container.textContent ).not.toContain( 'Still published' );
} );

test( 'putting back can move the drafts to the bin, and leaves one way to chat', async () => {
	await open(
		setup( {
			step: 'live',
			sentence: 'x',
			record: { done: true, pages: [] },
		} )
	);
	await press( button( 'Put everything back' ) );
	await press( document.querySelector( '[role="dialog"] input' ) );
	apiFetch.mockResolvedValueOnce(
		setup( { left: [], trashed: [ 'Home' ], kept: [] } )
	);
	await press(
		[ ...document.querySelectorAll( 'button' ) ]
			.filter( ( el ) => el.textContent === 'Put everything back' )
			.pop()
	);

	expect( sent()[ 1 ].data ).toMatchObject( { trash: true } );
	expect( container.textContent ).toContain(
		'Your new pages are in the bin.'
	);
	expect(
		[ ...container.querySelectorAll( 'a, button' ) ].filter(
			( el ) => el.textContent === 'Back to chat'
		)
	).toHaveLength( 1 );
} );

test( 'an interrupted page says so, and a total leaves out the price of one page', async () => {
	await open(
		setup( {
			step: 'pages',
			sentence: 'x',
			pages: [
				page( 'p1', 'Home', {
					state: 'failed',
					note: 'This was interrupted and may still have used credits.',
				} ),
				page( 'p2', 'About', { state: 'written' } ),
			],
		} )
	);

	expect( container.textContent ).toContain(
		'This was interrupted and may still have used credits.'
	);
	expect( container.textContent ).toContain( 'About 2 credits.' );
	expect( container.textContent ).not.toContain( 'credits a page' );
} );
