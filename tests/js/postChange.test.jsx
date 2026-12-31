/**
 * A change to the open post or page asked for in the chat: which part it is
 * limited to, what is sent, and what shows under the message and over it.
 *
 * @see src/editor/chat/postChange.jsx
 */
import React from 'react';
import { act } from 'react';
import {
	applyHere,
	changePost,
	PostChangeCard,
	PostChangeMarks,
	usePickedPart,
} from '../../src/editor/chat/postChange';
import ChangeList from '../../src/shared/ChangeList';
import mountRoot from './helpers/mountRoot';

let mockEditor;
let mockChange;
const mockActions = {
	refuse: jest.fn(),
	ask: jest.fn(),
	cancel: jest.fn(),
	applyKept: jest.fn(),
};
const mockNotices = { createNotice: jest.fn(), removeNotice: jest.fn() };
const mockUndo = jest.fn();

jest.mock( '@wordpress/element', () => jest.requireActual( 'react' ) );
jest.mock(
	'@wordpress/blocks',
	() => ( {
		serialize: ( blocks ) => blocks.map( ( b ) => b.markup ).join( '' ),
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/data',
	() => {
		const select = ( name ) =>
			( {
				'core/editor': {
					getCurrentPostId: () => mockEditor.postId,
					getCurrentPostType: () => mockEditor.type,
					getEditedPostContent: () => mockEditor.content,
					isEditedPostDirty: () => true,
				},
				'core/block-editor': {
					getSelectedBlockClientId: () => mockEditor.selected,
					getBlockSelectionStart: () =>
						mockEditor.start ?? mockEditor.selected,
					getBlockParents: ( id ) => mockEditor.parents[ id ] ?? [],
					getBlock: ( id ) =>
						mockEditor.blocks.find( ( b ) => b.clientId === id ),
					getBlocks: () => mockEditor.blocks,
					getBlocksByName: () => [],
				},
				'core/blocks': {
					getBlockType: () => ( { title: 'Cover' } ),
				},
				'plume/page-changes': mockChange && {
					getState: () => mockChange,
				},
			} )[ name ];
		const dispatch = ( name ) =>
			( {
				'core/editor': { undo: mockUndo },
				'core/notices': mockNotices,
				'plume/page-changes': mockActions,
			} )[ name ];
		return {
			select,
			dispatch,
			useSelect: ( read ) => read( select ),
			useDispatch: dispatch,
		};
	},
	{ virtual: true }
);
jest.mock( '../../src/editor/page/store', () => ( {
	STORE_NAME: 'plume/page-changes',
	registerStore: jest.fn(),
} ) );
jest.mock( '../../src/editor/page/ChangeResult', () => ( { result } ) => (
	<p>{ result.answer }</p>
) );

const block = ( clientId, markup ) => ( {
	clientId,
	markup,
	name: 'core/group',
	attributes: {},
	innerBlocks: [],
} );
const asked = {
	postId: 12,
	request: 'Shorten it',
	blockId: 'b',
	history: [],
	tag: 'run-1',
};

let root;
let container;
mountRoot( ( view ) => ( { root, container } = view ) );

beforeEach( () => {
	window.plumeData = { changesPost: true };
	mockEditor = {
		postId: 12,
		type: 'post',
		content: 'after',
		selected: null,
		parents: {},
		blocks: [
			block( 'a', '<p>One</p>' ),
			block( 'b', '<p>Two <strong>words</strong>\n here</p>' ),
			block( 'c', '<!-- wp:block {"ref":1} /-->' ),
		],
	};
	mockChange = {
		controller: null,
		result: null,
		spent: 0,
		tag: 'run-1',
		creditStatus: null,
	};
	jest.clearAllMocks();
} );

describe( 'changePost', () => {
	it( 'limits the change to the part that was picked', async () => {
		mockChange.result = { credits: 3 };

		const onCost = jest.fn();
		mockActions.ask.mockImplementationOnce( () => {
			mockChange.creditStatus = { is_low: true };
		} );

		await changePost( { ...asked, onCost } );

		expect( mockActions.ask ).toHaveBeenCalledWith( 12, 1, {
			request: 'Shorten it',
			history: [],
			tag: 'run-1',
		} );
		expect( onCost ).toHaveBeenCalledWith( {
			credits: 3,
			credit_status: { is_low: true },
		} );
	} );

	it( 'passes on no older figure where the answer says nothing of credits', async () => {
		const onCost = jest.fn();
		mockChange.creditStatus = { is_low: false };

		await changePost( { ...asked, onCost } );

		expect( onCost ).toHaveBeenCalledWith( { credits: 0 } );
	} );

	it( 'takes the whole post where nothing was picked', async () => {
		await changePost( { ...asked, blockId: null } );

		expect( mockActions.ask.mock.calls[ 0 ][ 1 ] ).toBeNull();
	} );

	it( 'never widens to the whole post when the picked part has gone', async () => {
		await changePost( { ...asked, blockId: 'gone' } );

		expect( mockActions.ask ).not.toHaveBeenCalled();
		expect( mockActions.refuse ).toHaveBeenCalledWith(
			'run-1',
			expect.stringContaining( 'nothing was changed' )
		);
	} );

	it( 'asks for fewer words, sending nothing, over the length a change takes', async () => {
		await changePost( { ...asked, request: 'x'.repeat( 2001 ) } );

		expect( mockActions.ask ).not.toHaveBeenCalled();
		expect( mockActions.refuse ).toHaveBeenCalledWith(
			'run-1',
			expect.stringContaining( 'fewer words' )
		);
	} );

	it( 'leaves another post alone', async () => {
		mockEditor.postId = 13;

		await changePost( asked );

		expect( mockActions.ask ).not.toHaveBeenCalled();
	} );
} );

describe( 'applyHere', () => {
	const applied = ( outcome ) =>
		mockActions.applyKept.mockImplementationOnce( () => {
			Object.assign( mockChange, { tag: 'kept', ...outcome } );
		} );

	it( 'says so when the kept change went in', async () => {
		applied( { result: { after: '<p>New</p>' } } );

		await expect( applyHere( 12, 'kept-1' ) ).resolves.toBe( true );
		expect( mockActions.applyKept ).toHaveBeenCalledWith( 12, 'kept-1' );
	} );

	it.each( [
		[ 'was refused for unsaved work', { error: 'Not saved.' } ],
		[ 'was stopped', { cancelled: true, result: null } ],
		[
			'could not be put in the page',
			{ error: 'Moved.', result: { after: null } },
		],
	] )( 'does not when the change %s', async ( _, outcome ) => {
		applied( outcome );

		await expect( applyHere( 12, 'kept-1' ) ).resolves.toBe( false );
	} );

	it( 'leaves a change already running alone', async () => {
		Object.assign( mockChange, {
			controller: {},
			result: { after: '<p>Old</p>' },
		} );

		await expect( applyHere( 12, 'kept-1' ) ).resolves.toBe( false );
		expect( mockActions.applyKept ).not.toHaveBeenCalled();
	} );
} );

describe( 'the picked part', () => {
	let picked;
	const Probe = () => {
		picked = usePickedPart();
		return null;
	};
	const render = async () => {
		await act( async () => root.render( <Probe /> ) );
	};

	it( 'is the top block around the selection, in plain words', async () => {
		mockEditor.selected = 'inside';
		mockEditor.parents = { inside: [ 'b' ] };

		await render();

		expect( picked ).toMatchObject( { id: 'b', words: 'Two words here' } );
	} );

	it( 'is not offered for a block with no words of its own', async () => {
		mockEditor.selected = 'c';

		await render();

		expect( picked ).toBeNull();
	} );

	it( 'is the section where the selection starts on a page, by its name', async () => {
		mockEditor.type = 'page';
		mockEditor.blocks[ 1 ].innerBlocks = [
			{
				name: 'core/heading',
				attributes: { content: 'What we make' },
				innerBlocks: [],
			},
		];
		// Several blocks picked: only where the selection starts is known.
		mockEditor.selected = null;
		mockEditor.start = 'inside';
		mockEditor.parents = { inside: [ 'b' ] };

		await render();

		expect( picked ).toMatchObject( {
			id: 'b',
			label: 'Section: What we make',
			words: 'Two words here',
		} );
	} );

	it( 'is offered on a page for a section with no words of its own', async () => {
		mockEditor.type = 'page';
		mockEditor.selected = 'c';

		await render();

		expect( picked ).toMatchObject( {
			id: 'c',
			label: 'Section: Cover',
			words: 'Section: Cover',
		} );
	} );

	it( 'is not offered on a template', async () => {
		mockEditor.type = 'wp_template';
		mockEditor.selected = 'b';

		await render();

		expect( picked ).toBeNull();
	} );

	it( 'is not offered where a change is not made in the post', async () => {
		window.plumeData = { changesPost: false };
		mockEditor.selected = 'b';

		await render();

		expect( picked ).toBeNull();
	} );

	it( 'is not offered while the selection names a replaced block', async () => {
		mockEditor.selected = 'replaced';

		await render();

		expect( picked ).toBeNull();
	} );

	it( 'stays removed until something else is selected', async () => {
		mockEditor.selected = 'b';
		await render();

		await act( async () => picked.remove() );
		expect( picked ).toBeNull();

		mockEditor.selected = 'a';
		await render();
		expect( picked.id ).toBe( 'a' );

		mockEditor.selected = 'b';
		await render();
		expect( picked.id ).toBe( 'b' );
	} );
} );

describe( 'under the message that asked', () => {
	const show = async ( run = 'run-1', isNewest = true ) => {
		await act( async () =>
			root.render(
				<PostChangeCard card={ { run } } isNewest={ isNewest } />
			)
		);
	};
	const button = ( label ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( el ) => el.textContent === label
		);

	it( 'can be stopped while the change is worked out', async () => {
		mockChange.controller = {};

		await show();
		await act( async () => button( 'Stop' ).click() );

		expect( container.textContent ).toContain( 'Changing your post' );
		expect( mockActions.cancel ).toHaveBeenCalled();
	} );

	it( 'offers another try when nothing was changed, and counts its cost', async () => {
		const onCost = jest.fn();
		await changePost( { ...asked, onCost } );
		mockActions.ask.mockClear();
		onCost.mockClear();
		mockChange.error = 'The post moved on.';

		await show();
		await act( async () => button( 'Try again' ).click() );

		expect( mockActions.ask ).toHaveBeenCalledTimes( 1 );
		expect( onCost ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'tries again with the part it was sent with, whatever is picked now', async () => {
		mockEditor.type = 'page';
		await changePost( asked );
		mockActions.ask.mockClear();
		mockEditor.selected = 'a';
		mockChange.error = 'The page moved on.';

		await show();
		await act( async () => button( 'Try again' ).click() );

		expect( mockActions.ask.mock.calls[ 0 ][ 1 ] ).toBe( 1 );
	} );

	it( 'never tries the whole page again when the part it was sent with has gone', async () => {
		mockEditor.type = 'page';
		await changePost( asked );
		mockActions.ask.mockClear();
		mockEditor.blocks = [ block( 'a', '<p>One</p>' ) ];
		mockChange.error = 'The page moved on.';

		await show();
		await act( async () => button( 'Try again' ).click() );

		expect( mockActions.ask ).not.toHaveBeenCalled();
		expect( mockActions.refuse ).toHaveBeenCalled();
	} );

	it( 'takes the section picked since, on a page where none was', async () => {
		mockEditor.type = 'page';
		await changePost( { ...asked, blockId: null } );
		mockActions.ask.mockClear();
		mockEditor.selected = 'a';
		mockChange.error = 'Select a section.';

		await show();
		await act( async () => button( 'Try again' ).click() );

		expect( mockActions.ask.mock.calls[ 0 ][ 1 ] ).toBe( 0 );
	} );

	it( 'offers none once something else has been sent', async () => {
		mockChange.error = 'The post moved on.';

		await show( 'run-1', false );

		expect( container.textContent ).toContain( 'The post moved on.' );
		expect( button( 'Try again' ) ).toBeUndefined();
	} );

	it( 'offers none when asking again could not help', async () => {
		mockChange.error = 'The part has gone.';
		mockChange.isFinal = true;

		await show();

		expect( button( 'Try again' ) ).toBeUndefined();
	} );

	it( 'offers none when the credits ran out', async () => {
		mockChange.error = 'No credits left.';
		mockChange.outOfCredits = true;

		await show();

		expect( container.textContent ).toContain( 'No credits left.' );
		expect( button( 'Try again' ) ).toBeUndefined();
	} );

	it( 'shows nothing under an earlier message', async () => {
		mockChange.result = { answer: 'Shortened.' };

		await show( 'run-0' );
		expect( container.textContent ).toBe( '' );

		await show();
		expect( container.textContent ).toBe( 'Shortened.' );
	} );
} );

describe( 'over the post on a phone', () => {
	beforeEach( () => {
		window.matchMedia = jest.fn( () => ( {
			matches: true,
			addEventListener: jest.fn(),
			removeEventListener: jest.fn(),
		} ) );
	} );

	const render = async () => {
		await act( async () => root.render( <PostChangeMarks /> ) );
	};

	it( 'says what changed, with Undo, until the post moves on', async () => {
		mockChange.result = {
			after: 'after',
			written: [],
			changes: [ {} ],
		};

		await render();

		expect( mockNotices.createNotice ).toHaveBeenCalledWith(
			'success',
			'Changed 1 thing in your post.',
			expect.objectContaining( { id: 'plume-post-changed' } )
		);

		mockNotices.removeNotice.mockClear();
		mockEditor.content = 'typed since';
		await render();

		expect( mockNotices.removeNotice ).toHaveBeenCalledWith(
			'plume-post-changed'
		);
	} );

	it( 'does not fail on a canvas that has no body yet', async () => {
		const iframe = document.createElement( 'iframe' );
		iframe.name = 'editor-canvas';
		document.body.appendChild( iframe );
		iframe.contentDocument.body.remove();
		// As a browser does when there is nothing to watch.
		iframe.contentWindow.ResizeObserver = class {
			observe( element ) {
				if ( ! element ) {
					throw new TypeError( 'parameter 1 is not of type Element' );
				}
			}
			disconnect() {}
		};
		mockChange.result = { after: 'after', written: [], changes: [ {} ] };

		await render();

		expect( mockNotices.createNotice ).toHaveBeenCalled();
		await act( async () => root.render( null ) );
		iframe.remove();
	} );

	it( 'counts what a change kept by Plume’s screen wrote, which lists none', async () => {
		mockChange.result = {
			after: 'after',
			written: [ 'a' ],
			titled: true,
			changes: [],
		};

		await render();

		expect( mockNotices.createNotice.mock.calls[ 0 ][ 1 ] ).toBe(
			'Changed 2 things in your post.'
		);
	} );

	it( 'says to press Save for a page', async () => {
		mockEditor.type = 'page';
		mockChange.result = { after: 'after', written: [], changes: [ {} ] };

		await render();

		expect( mockNotices.createNotice ).toHaveBeenCalledWith(
			'success',
			'Changed 1 thing. Press Save to make it live.',
			expect.anything()
		);
	} );

	it( 'says why nothing changed, with a way into the chat', async () => {
		mockChange.error = 'The part has gone.';

		await render();

		expect( mockNotices.createNotice ).toHaveBeenCalledWith(
			'warning',
			'The part has gone.',
			expect.objectContaining( { id: 'plume-post-changed' } )
		);
	} );
} );

describe( 'the list of changes', () => {
	it( 'names new writing by what it was put beside', async () => {
		await act( async () =>
			root.render(
				<ChangeList
					changes={ [
						{
							op: 'add_text',
							side: 'before',
							target_words: 'Opening hours',
							after: 'We open at 9.',
						},
					] }
					addresses={ { added: [], removed: [] } }
				/>
			)
		);

		expect( container.textContent ).toContain(
			'New writing above “Opening hours”'
		);
		expect( container.textContent ).not.toContain( 'Before:' );
	} );
} );
