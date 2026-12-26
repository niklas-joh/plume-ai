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
	DropdownMenu: () => null,
} ) );
jest.mock( '../../src/site-setup/SiteFrame', () => ( {
	__esModule: true,
	default: () => null,
	DESKTOP: 1280,
	PHONE: 390,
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
	page_estimate: { low: 5, high: 9 },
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
			record: { done: true, pages: [] },
		} )
	);

	await press( button( 'Put everything back' ) );

	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	expect( document.body.textContent ).toContain( 'nothing is deleted' );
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
