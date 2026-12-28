/**
 * A change to an Elementor page: the card in chat and the page beside it.
 *
 * The frame is stood in for, as jsdom cannot draw a page.
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import ElementorCard from '../../src/admin/components/Chat/ElementorCard';
import ElementorPane from '../../src/admin/components/Chat/ElementorPane';
import usePageChange, {
	PageChangeContext,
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
function Both( { card } ) {
	const page = usePageChange( card );
	return (
		<PageChangeContext.Provider value={ { page } }>
			<ElementorCard
				card={ card }
				onPrompt={ ( words ) => prompted.push( words ) }
			/>
			{ 'waiting' === page.state.state && (
				<ElementorPane
					page={ page }
					isBusy={ false }
					isPhone={ false }
					onDone={ () => {} }
				/>
			) }
		</PageChangeContext.Provider>
	);
}

const show = ( card = CARD ) =>
	act( async () => {
		root.render( <Both card={ card } /> );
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

	expect( sent.pop()[ 0 ] ).toBe( 'put-back' );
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
	expect(
		container.querySelector( 'input[type="checkbox"]' ).disabled
	).toBe( true );
	expect( sent ).toEqual( [] );
} );
