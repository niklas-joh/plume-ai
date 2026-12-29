/**
 * A change to an Elementor page: the card in chat and the page beside it.
 *
 * The frame is stood in for, as jsdom cannot draw a page.
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import ElementorCard from '../../src/admin/components/Chat/ElementorCard';
import ElementorPane from '../../src/admin/components/Chat/ElementorPane';
import usePageChanges, {
	PageChangeContext,
	waitingChange,
} from '../../src/admin/components/Chat/usePageChange';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock(
	'../../src/admin/components/Chat/DraftFrame',
	() =>
		( { src, changed, onDrawn, onFail, kind } ) => {
			// The pane's own marking, on an empty page.
			const page = global.document.implementation.createHTMLDocument();
			kind.mark( page, changed );
			return (
				<div
					data-testid="frame"
					data-src={ src }
					data-marked={ changed }
					data-page={ page.documentElement.className }
				>
					<button onClick={ () => onDrawn( src ) }>drawn</button>
					<button onClick={ () => onFail( src ) }>failed</button>
				</div>
			);
		}
);

const state = {
	state: 'waiting',
	draft: false,
	may_save: true,
	edit_url: 'https://example.test/edit',
	view_url: 'https://example.test/shop/',
	before_url: 'https://example.test/shop/',
};

const CARD = {
	id: 7,
	title: 'Home',
	request: 'Say what we do',
	edit_url: '',
	change: 'c1',
	elementor: state,
	preview: {
		answer: '',
		removed: [],
		lines: [
			{ part: 'aa', label: 'Main heading', after: 'Flowers', opens: '' },
			{
				part: 'bb',
				label: 'Button',
				after: 'See weddings',
				opens: 'Weddings',
			},
		],
	},
};

let container;
let root;
let sent;
let prompted;
mountRoot( ( view ) => ( { container, root } = view ) );

beforeEach( () => {
	sent = [];
	prompted = [];
	apiFetch.mockReset();
	apiFetch.mockImplementation( ( { path, data } ) => {
		const action = path.split( '/' ).pop();
		sent.push( [ action, data ] );
		return Promise.resolve(
			{
				show: { url: 'https://example.test/?preview=true' },
				publish: { ...state, state: 'published' },
				discard: { ...state, state: 'gone' },
				'put-back': { state: 'restored' },
				leave: { state: 'left' },
			}[ action ]
		);
	} );
} );

// As ChatApp puts them together.
function Both( { card, isBusy = false, onDone = () => {}, onState } ) {
	const of = usePageChanges();
	const known = of( card );
	// Told when the pane's answer changes the state, which takes the pane away.
	const page = onState
		? {
				...known,
				done: ( answer ) => {
					onState();
					known.done( answer );
				},
			}
		: known;
	return (
		<PageChangeContext.Provider value={ { of, beside: card } }>
			<ElementorCard
				card={ card }
				onPrompt={ ( words ) => prompted.push( words ) }
			/>
			{ 'waiting' === page.state.state && (
				<ElementorPane
					page={ page }
					isBusy={ isBusy }
					isPhone={ false }
					onDone={ onDone }
				/>
			) }
		</PageChangeContext.Provider>
	);
}

const show = ( card = CARD, isBusy = false ) =>
	act( async () => {
		root.render( <Both card={ card } isBusy={ isBusy } /> );
	} );

const button = ( name ) =>
	[ ...container.querySelectorAll( 'button, a' ) ].find(
		( el ) => el.textContent === name
	);

const click = ( el ) =>
	act( async () => {
		el.click();
	} );

const frame = () => container.querySelector( '[data-testid="frame"]' );

it( 'publishes only a page that has been drawn', async () => {
	await show();

	expect( sent ).toEqual( [ [ 'show', { change: 'c1', off: [] } ] ] );
	expect( frame().dataset.marked ).toBe( 'aa,bb' );
	expect( button( 'Publish' ).getAttribute( 'aria-disabled' ) ).toBe(
		'true'
	);

	await click( button( 'drawn' ) );
	await click( button( 'Publish' ) );

	expect( sent.pop() ).toEqual( [ 'publish', { change: 'c1', off: [] } ] );
	expect( container.textContent ).toContain( '“Home” is live.' );
	expect( button( 'View page' ).getAttribute( 'href' ) ).toBe(
		state.view_url
	);

	await click( button( 'Put back' ) );

	expect( sent.pop() ).toEqual( [ 'put-back', { change: 'c1' } ] );
	expect( container.textContent ).toContain( 'back to how it was' );
} );

it( 'shows and publishes without a line that is unticked', async () => {
	await show();
	await click( container.querySelectorAll( 'input[type="checkbox"]' )[ 1 ] );

	expect( sent.pop() ).toEqual( [ 'show', { change: 'c1', off: [ 1 ] } ] );
	expect( frame().dataset.marked ).toBe( 'aa' );

	await click( button( 'drawn' ) );
	await click( button( 'Publish' ) );

	expect( sent.pop() ).toEqual( [ 'publish', { change: 'c1', off: [ 1 ] } ] );
} );

it( 'compares with the page as it is, unmarked', async () => {
	await show();
	await click( button( 'Before' ) );

	expect( frame().dataset.src ).toBe( state.before_url );
	// The same parts, to open at the same place, with their lines hidden.
	expect( frame().dataset.marked ).toBe( 'aa,bb' );
	expect( frame().dataset.page ).toBe( 'plume-page-before' );
} );

it( 'offers Elementor, not Publish, for a page it cannot draw', async () => {
	await show();
	await click( button( 'failed' ) );

	expect( button( 'Publish' ) ).toBeUndefined();
	expect( button( 'Edit in Elementor' ).getAttribute( 'href' ) ).toBe(
		state.edit_url
	);
} );

it( 'keeps Publish after one that did not go through, once drawn again', async () => {
	await show();
	await click( button( 'drawn' ) );
	const answer = apiFetch.getMockImplementation();
	apiFetch.mockImplementation( ( options ) =>
		options.path.endsWith( '/publish' )
			? Promise.reject( new Error( 'Still busy.' ) )
			: answer( options )
	);
	sent = [];
	await click( button( 'Publish' ) );

	expect( container.textContent ).toContain( 'Still busy.' );
	expect( sent.pop() ).toEqual( [ 'show', { change: 'c1', off: [] } ] );
	expect( button( 'Publish' ) ).toBeDefined();
} );

// The message box takes the focus from this, so it must run while the pane is still there.
it( 'says it is finished before Publish takes the pane away', async () => {
	const order = [];
	await act( async () => {
		root.render(
			<Both
				card={ CARD }
				onDone={ () => order.push( 'finished' ) }
				onState={ () => order.push( 'taken away' ) }
			/>
		);
	} );
	await click( button( 'drawn' ) );
	await click( button( 'Publish' ) );

	expect( order ).toEqual( [ 'finished', 'taken away' ] );
} );

it( 'offers no publishing to a person who may not', async () => {
	await show( { ...CARD, elementor: { ...state, may_save: false } } );

	expect( button( 'Publish' ) ).toBeUndefined();
} );

it( 'leaves older unsaved work only when told to, then asks again', async () => {
	await show( {
		...CARD,
		change: undefined,
		preview: undefined,
		elementor: { ...state, state: 'stale', copy: 12, hash: 'abc' },
	} );
	expect( sent ).toEqual( [] );

	await click( button( 'Leave them behind' ) );

	expect( sent ).toEqual( [ [ 'leave', { copy: 12, hash: 'abc' } ] ] );
	expect( prompted ).toEqual( [ 'Say what we do' ] );
} );

it( 'leads to Plume from the editor, where the page cannot be shown', async () => {
	await act( async () => {
		root.render( <ElementorCard card={ CARD } chatId={ 4 } /> );
	} );

	expect( button( 'Open Plume to see it' ).getAttribute( 'href' ) ).toBe(
		'admin.php?page=plume&chat=4'
	);
	expect( container.querySelector( 'input[type="checkbox"]' ).disabled ).toBe(
		true
	);
	expect( sent ).toEqual( [] );
} );

const publishOff = () => button( 'Publish' ).getAttribute( 'aria-disabled' );

it( 'keeps Publish ready on Before only for ticks that have been seen', async () => {
	await show();
	await click( button( 'drawn' ) );
	await click( button( 'Before' ) );
	await click( button( 'drawn' ) );
	expect( publishOff() ).not.toBe( 'true' );

	await click( container.querySelectorAll( 'input[type="checkbox"]' )[ 1 ] );

	// The change in what is ticked is shown, and has to be drawn first.
	expect( button( 'New' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
	expect( publishOff() ).toBe( 'true' );
} );

it( 'writes the copy again after a reply, which may have taken it away', async () => {
	await show();
	await click( button( 'drawn' ) );
	await show( CARD, true );
	expect( publishOff() ).toBe( 'true' );

	await show( CARD, false );

	expect( sent.map( ( [ action ] ) => action ) ).toEqual( [
		'show',
		'show',
	] );
} );

it( 'answers a question with the answer alone', async () => {
	await show( {
		...CARD,
		preview: { answer: 'Your hours are on it.', removed: [], lines: [] },
	} );

	expect( container.textContent ).toContain( 'Your hours are on it.' );
	expect( container.querySelector( 'input[type="checkbox"]' ) ).toBeNull();
} );

it( 'shows beside the chat the newest change that can still be published', () => {
	const card = ( id, change, lines = 1, now = 'waiting' ) => ( {
		edit_card: {
			id,
			change,
			elementor: { state: now },
			preview: { lines: Array( lines ).fill( {} ) },
		},
	} );
	const of = ( edit ) => ( { card: edit, state: edit.elementor } );
	const beside = ( ...messages ) =>
		waitingChange( messages, of )?.card.change ?? null;

	// A question asked about a page leaves the change before it in place.
	expect( beside( card( 1, 'a' ), card( 1, 'b', 0 ) ) ).toBe( 'a' );
	// Publishing moves that page on, but not another one.
	const published = card( 1, 'c', 1, 'published' );
	expect( beside( card( 1, 'a' ), published ) ).toBeNull();
	expect( beside( card( 2, 'd' ), card( 1, 'a' ), published ) ).toBe( 'd' );
	// A change that took back what waited leaves nothing of it to show.
	const dropped = card( 1, 'e', 0 );
	dropped.edit_card.preview.replaces = true;
	expect( beside( card( 1, 'a' ), dropped ) ).toBeNull();
	expect( beside( card( 2, 'd' ), card( 1, 'a' ), dropped ) ).toBe( 'd' );
} );
