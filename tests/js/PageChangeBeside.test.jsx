/**
 * A change to a page made with blocks: the card in chat and the page beside it.
 *
 * The frame is stood in for, as jsdom cannot draw a page.
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import EditPageCard from '../../src/admin/components/Chat/EditPageCard';
import PageChangePane from '../../src/admin/components/Chat/PageChangePane';
import usePageChanges, {
	PageChangeContext,
	waitingChange,
} from '../../src/admin/components/Chat/usePageChange';
import { resetContentGapsCache } from '../../src/shared/contentGaps';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock(
	'../../src/admin/components/Chat/DraftFrame',
	() =>
		( { src, onDrawn, onFail } ) => (
			<div data-testid="frame" data-src={ src }>
				<button onClick={ () => onDrawn( src ) }>drawn</button>
				<button onClick={ () => onFail( src ) }>failed</button>
			</div>
		)
);

const CARD = {
	id: 7,
	title: 'Cakes',
	request: 'A week of notice',
	edit_url: 'https://example.test/edit',
	change: 'c1',
	preview: {
		answer: 'Done.',
		changes: [
			{ op: 'text', before: 'Two days', after: 'One week', label: 'Text' },
		],
		addresses: { added: [], removed: [] },
		replaces: false,
	},
	page_view: { url: 'https://example.test/?plume_page_change=c1', parts: 1 },
};

const APPLIED = {
	state: 'applied',
	draft: false,
	view_url: 'https://example.test/cakes/',
	edit_url: 'https://example.test/edit',
	to_check: [ { label: 'Phone number', text: 'Add your number' } ],
};

let container;
let root;
let sent;
mountRoot( ( view ) => ( { container, root } = view ) );

beforeEach( () => {
	sent = [];
	apiFetch.mockReset();
	apiFetch.mockImplementation( ( { path, data } ) => {
		const action = path.split( '/' ).pop();
		sent.push( [ path, data ] );
		return Promise.resolve(
			'save' === action ? APPLIED : { state: 'discarded' }
		);
	} );
} );

// As ChatApp puts them together.
function Both( { card } ) {
	const of = usePageChanges();
	const page = of( card );
	const waiting = 'waiting' === page.state.state;
	return (
		<PageChangeContext.Provider
			value={ { of, beside: waiting ? card : null } }
		>
			<EditPageCard card={ card } />
			{ waiting && (
				<PageChangePane
					page={ page }
					isBusy={ false }
					isPhone={ false }
					onDone={ () => {} }
				/>
			) }
		</PageChangeContext.Provider>
	);
}

const show = () =>
	act( async () => {
		root.render( <Both card={ CARD } /> );
	} );

// Dialogs are drawn outside the container.
const button = ( name, within = document.body ) =>
	[ ...within.querySelectorAll( 'button, a' ) ].find(
		( el ) => el.textContent === name
	);

const click = ( el ) =>
	act( async () => {
		el.click();
	} );

const off = ( el ) => el.getAttribute( 'aria-disabled' ) === 'true';

it( 'names the page and says what was done while the change is beside it', async () => {
	await show();

	const card = container.querySelector( '.plume-page-card' );
	expect( card.textContent ).toBe( 'CakesDone.' );
	expect( container.textContent ).toContain( '1 change' );
	expect( button( 'Preview' ).getAttribute( 'href' ) ).toBe(
		CARD.page_view.url
	);
} );

it( 'applies only a page that has been drawn, and says where it is', async () => {
	await show();
	expect( off( button( 'Apply update' ) ) ).toBe( true );

	await click( button( 'drawn' ) );
	await click( button( 'Apply update' ) );

	expect( sent ).toEqual( [
		[ '/plume/v1/page-changes/7/save', { change: 'c1' } ],
	] );
	expect( container.textContent ).toContain( 'Page updated' );
	expect( container.textContent ).toContain( 'Add your number' );
	expect( button( 'View page' ).getAttribute( 'href' ) ).toBe(
		APPLIED.view_url
	);
} );

it( 'lists a change the theme cannot draw, and lets it be applied', async () => {
	await show();
	await click( button( 'failed' ) );

	expect( container.querySelector( '[data-testid="frame"]' ) ).toBeNull();
	expect( button( 'Preview' ) ).toBeUndefined();
	expect( container.textContent ).toContain( 'One week' );
	expect( off( button( 'Apply update' ) ) ).toBe( false );
} );

it( 'discards only once confirmed', async () => {
	await show();
	await click( button( 'Discard' ) );
	expect( sent ).toEqual( [] );

	const dialog = document.querySelector( '[role="dialog"]' );
	await click( button( 'Discard', dialog ) );

	expect( sent ).toEqual( [
		[ '/plume/v1/page-changes/7/discard', { change: 'c1' } ],
	] );
	expect( container.textContent ).toContain( 'Discarded' );
	expect( button( 'Apply update' ) ).toBeUndefined();
} );

it( 'keeps the change and says why when it could not be applied', async () => {
	apiFetch.mockImplementation( () =>
		Promise.reject( new Error( 'The page has moved on.' ) )
	);
	await show();
	await click( button( 'drawn' ) );
	await click( button( 'Apply update' ) );

	expect( container.textContent ).toContain( 'The page has moved on.' );
	expect( off( button( 'Apply update' ) ) ).toBe( false );
} );

describe( 'back on the chat from the editor', () => {
	let cards;
	let read;

	const reply = ( id, card ) => ( {
		id,
		role: 'assistant',
		content: 'Here is the change for that page.',
		edit_card: card,
	} );

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState(
			{},
			'',
			'/wp-admin/admin.php?page=plume&chat=5'
		);
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		window.plumeData = { defaultProvider: 'claude' };
		cards = [ reply( 2, CARD ) ];
		read = () => Promise.resolve( cards );
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path === '/plume/v1/conversations/5/messages' ) {
				return read();
			}
			if ( path.endsWith( '/save' ) ) {
				return Promise.resolve( APPLIED );
			}
			return Promise.resolve( [] );
		} );
	} );

	afterEach( () => delete window.plumeData );

	const open = () =>
		act( async () => {
			root.render( <ChatApp /> );
		} );
	const comeBack = () =>
		act( async () => {
			window.dispatchEvent( new window.Event( 'focus' ) );
		} );
	const pane = () => button( 'Apply update' );
	// What the server says once the change is no longer kept.
	const taken = () => {
		const { change, page_view: view, ...card } = CARD;
		cards = [ reply( 2, card ) ];
	};

	it( 'closes a change that was applied elsewhere', async () => {
		await open();
		expect( pane() ).toBeDefined();

		taken();
		await comeBack();

		expect( pane() ).toBeUndefined();
		expect( container.textContent ).toContain( 'Open the page' );
	} );

	it( 'leaves a change applied here saying so', async () => {
		cards = [
			reply( 1, { ...CARD, id: 8, title: 'Shop', change: 'c0' } ),
			reply( 2, CARD ),
		];
		await open();
		await click( button( 'drawn' ) );
		await click( button( 'Apply update' ) );

		taken();
		await comeBack();

		expect( container.textContent ).toContain( 'Page updated' );
	} );

	it( 'changes nothing when the chat cannot be read', async () => {
		await open();

		read = () => Promise.reject( new Error( 'Offline' ) );
		await comeBack();

		expect( pane() ).toBeDefined();
		expect( container.textContent ).not.toContain( 'Offline' );
	} );
} );

describe( 'which change is shown', () => {
	const of = ( card ) => ( { card, state: { state: 'waiting' } } );
	const reply = ( card ) => ( { edit_card: card } );
	const older = { ...CARD, change: 'c0' };

	it( 'is the newest that still waits', () => {
		expect(
			waitingChange( [ reply( older ), reply( CARD ) ], of ).card
		).toBe( CARD );
	} );

	it( 'is not one a newer reply took the place of', () => {
		const dropped = {
			id: 7,
			change: 'c2',
			preview: { changes: [], replaces: true },
		};

		expect(
			waitingChange( [ reply( CARD ), reply( dropped ) ], of )
		).toBeNull();
	} );

	it( 'is not one from before the page was saved', () => {
		const applied = ( card ) => ( {
			card,
			state: { state: card === CARD ? 'applied' : 'waiting' },
		} );

		expect(
			waitingChange( [ reply( older ), reply( CARD ) ], applied )
		).toBeNull();
	} );
} );
