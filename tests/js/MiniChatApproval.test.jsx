/**
 * Unit tests for reviewing and approving the assistant's changes in the editor
 * sidebar chat.
 *
 * @see src/editor/components/MiniChat.jsx
 * @see src/admin/components/Chat/ReviewDrawer.jsx
 * @see src/admin/components/Chat/CommentThread.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import MiniChat from '../../src/editor/components/MiniChat';
import CommentThread from '../../src/admin/components/Chat/CommentThread';
import { leaveFor } from '../../src/editor/navigation';

const editor = require( '@wordpress/data' );

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock( '@wordpress/data', () => require( './helpers/editorData' ), {
	virtual: true,
} );
jest.mock( '../../src/editor/navigation', () => ( {
	leaveFor: jest.fn(),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

const createPlan = {
	id: 'aaa111',
	plan_type: 'create',
	title: 'Widgets',
	content: 'Body of the post.',
	post_type: 'post',
};

const updatePlan = {
	id: 'bbb222',
	plan_type: 'update',
	post_id: 12,
	changes: 'Tightens the intro.',
	new_content: '<p>Short intro.</p>',
};

const seoPlan = {
	id: 'ccc333',
	plan_type: 'seo',
	post_id: 12,
	post_type: 'post',
	post_title: 'Widgets',
	meta_title: 'Widgets guide',
};

const preview = {
	post: { type: 'post', content: '<p>A long intro.</p>' },
	changes: [],
	skipped: [],
};

/**
 * Routes mocked apiFetch calls the way the REST API would answer them.
 *
 * @param {Object}   options
 * @param {Array}    options.list     Rows for `GET /conversations?post_id=`.
 * @param {Object}   options.waiting  The plan `GET …/pending-plan` returns.
 * @param {Object}   options.reply    Body for `POST …/messages`.
 * @param {Function} options.execute  Answer for the execute request.
 */
function mockApi( {
	list = [],
	waiting = null,
	reply = { content: 'Done.' },
	execute = () =>
		Promise.resolve( { post_id: 12, edit_url: 'https://e.test' } ),
} = {} ) {
	apiFetch.mockImplementation( ( { path, method } ) => {
		if ( path.startsWith( '/plume/v1/conversations?post_id=' ) ) {
			return Promise.resolve( list );
		}
		if ( path.endsWith( '/pending-plan' ) ) {
			return Promise.resolve( { pending_plan: waiting } );
		}
		if ( path.endsWith( '/preview' ) || path.includes( '/preview?' ) ) {
			return Promise.resolve( preview );
		}
		if ( path.endsWith( '/execute' ) ) {
			return execute();
		}
		if ( method === 'DELETE' ) {
			return Promise.resolve( null );
		}
		if ( ! method ) {
			return Promise.resolve( [] );
		}
		if ( path === '/plume/v1/conversations' ) {
			return Promise.resolve( { id: 3 } );
		}
		return Promise.resolve( reply );
	} );
}

const requests = ( method, ending ) =>
	apiFetch.mock.calls.filter(
		( [ args ] ) => args.method === method && args.path.endsWith( ending )
	);

describe( 'approving a change from the editor chat', () => {
	let container;
	let root;

	beforeAll( () => {
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	beforeEach( () => {
		apiFetch.mockReset();
		leaveFor.mockReset();
		editor.reset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		container.remove();
		delete window.plumeData;
		jest.restoreAllMocks();
	} );

	const input = () =>
		container.querySelector( '.plume-editor-mini-chat__input' );
	const button = ( label ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) =>
				b.textContent.trim() === label ||
				b.getAttribute( 'aria-label' ) === label
		);
	const modal = () => container.querySelector( '[role="dialog"]' );
	const announced = () =>
		container.querySelector( 'p.screen-reader-text[role="status"]' )
			.textContent;

	const click = async ( element ) => {
		await act( async () => {
			element.click();
		} );
	};

	const type = async ( selector, value, proto = 'HTMLInputElement' ) => {
		const field = container.querySelector( selector );
		const setter = Object.getOwnPropertyDescriptor(
			window[ proto ].prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( field, value );
			field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
	};

	const escape = async ( element ) => {
		await act( async () => {
			element.dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'Escape',
					bubbles: true,
					cancelable: true,
				} )
			);
		} );
	};

	async function mount( postId = 12 ) {
		editor.setState( { postId } );
		await act( async () => {
			root.render( <MiniChat postId={ postId } /> );
		} );
	}

	async function ask( reply ) {
		await type( '.plume-editor-mini-chat__input', 'Please change it' );
		await click( button( 'Send' ) );
		return reply;
	}

	/**
	 * Mounts with a waiting plan, the way a reload brings it back.
	 *
	 * @param {Object} waiting Pending plan.
	 * @param {Object} options Other options for mockApi().
	 */
	async function mountWaiting( waiting, options = {} ) {
		mockApi( { list: [ { id: 9 } ], waiting, ...options } );
		await mount();
	}

	it( 'shows and announces a card for a plan in a reply, without opening it', async () => {
		mockApi( {
			reply: { content: 'Ready.', pending_plan: updatePlan },
		} );
		await mount();
		expect( announced() ).toBe( '' );

		await ask();

		expect( container.textContent ).toContain(
			'An update is ready to review'
		);
		expect( announced() ).toBe( 'An update is ready to review' );
		expect( modal() ).toBeNull();

		await click( button( 'Review' ) );

		expect( modal().textContent ).toContain( 'Review Update' );
		expect( modal().className ).toContain( 'plume-editor-sidebar' );
		expect( modal().className ).toContain( 'plume-review-modal' );
		expect( modal().querySelector( '[role="complementary"]' ) ).toBeNull();
		expect( modal().querySelector( '[role="separator"]' ) ).toBeNull();
		expect( button( 'Close drawer' ) ).toBeUndefined();
	} );

	it( 'brings the card back for a waiting plan after a reload', async () => {
		await mountWaiting( createPlan );

		expect( container.textContent ).toContain(
			'A new post is ready to review'
		);
	} );

	it( 'shows no card when the plan has expired', async () => {
		await mountWaiting( null );

		expect( container.textContent ).not.toContain( 'ready to review' );
		expect( button( 'Review' ) ).toBeUndefined();
	} );

	it( 'ignores a failure to load the waiting plan', async () => {
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/pending-plan' ) ) {
				return Promise.reject( { message: 'Down' } );
			}
			if ( path.includes( '?post_id=' ) ) {
				return Promise.resolve( [ { id: 9 } ] );
			}
			return Promise.resolve( [
				{ role: 'assistant', content: 'Earlier reply.' },
			] );
		} );

		await mount();

		expect( container.textContent ).toContain( 'Earlier reply.' );
		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
	} );

	it( 'holds the review back until the post is saved', async () => {
		await mountWaiting( updatePlan );
		await act( async () => {
			editor.setState( { dirty: true } );
		} );

		expect( button( 'Review' ).disabled ).toBe( true );
		expect( container.textContent ).toContain(
			'You have changes that are not saved yet. Save the post first'
		);
		expect( container.textContent ).toContain(
			'Plume reads the last saved version of this post.'
		);

		await act( async () => {
			editor.setState( { dirty: false } );
		} );

		expect( button( 'Review' ).disabled ).toBe( false );
		expect( container.textContent ).not.toContain( 'not saved yet' );
		expect( container.textContent ).not.toContain( 'last saved version' );
	} );

	it( 'sends nothing when the post turns unsaved before the click', async () => {
		await mountWaiting( updatePlan );
		await click( button( 'Review' ) );
		editor.state.dirty = true;

		await click( button( 'Apply update' ) );

		expect( requests( 'POST', '/execute' ) ).toHaveLength( 0 );
		expect(
			modal().querySelector( '[role="alert"]' ).textContent
		).toContain( 'You have changes that are not saved yet.' );
	} );

	it( 'applies an update to the open post and reloads it', async () => {
		await mountWaiting( updatePlan );
		await click( button( 'Review' ) );

		await click( button( 'Apply update' ) );

		expect( requests( 'POST', '/execute' ) ).toHaveLength( 1 );
		expect( [ ...editor.state.savingLocks ] ).toEqual( [
			expect.stringMatching( /^plume-apply-\d+$/ ),
		] );
		expect( leaveFor.mock.calls ).toEqual( [ [ 'https://e.test' ] ] );
		expect( modal() ).toBeNull();
		expect( container.textContent ).not.toContain( 'ready to review' );
		expect( container.textContent ).not.toContain( 'Open in editor' );
	} );

	it( 'offers the new post after creating it, leaving the open post alone', async () => {
		editor.setState( { dirty: true } );
		await mountWaiting( createPlan, {
			execute: () =>
				Promise.resolve( {
					post_id: 99,
					edit_url: 'https://e.test/99',
					status: 'draft',
				} ),
		} );
		await click( button( 'Review' ) );

		await click( button( 'Create post' ) );

		expect( editor.state.log ).toEqual( [] );
		expect( leaveFor ).not.toHaveBeenCalled();
		const link = Array.from( container.querySelectorAll( 'a' ) ).find(
			( a ) => a.textContent.startsWith( 'Open in editor' )
		);
		expect( link.getAttribute( 'href' ) ).toBe( 'https://e.test/99' );
		expect( document.activeElement ).toBe( input() );
	} );

	it( 'offers only the statuses the person may use for a new post', async () => {
		window.plumeData = { publishCaps: { post: false } };
		await mountWaiting( createPlan );
		await click( button( 'Review' ) );

		const options = Array.from(
			modal().querySelectorAll( '#plume-draft-status option' )
		).map( ( option ) => option.value );

		expect( options ).toEqual( [ 'draft', 'pending' ] );
	} );

	it( 'holds the SEO card back until the post is saved', async () => {
		await mountWaiting( seoPlan );
		await act( async () => {
			editor.setState( { dirty: true } );
		} );

		expect( button( 'Apply SEO details' ).disabled ).toBe( true );
		expect( container.textContent ).toContain( 'not saved yet' );
	} );

	it( 'applies SEO details for the open post through the same guard', async () => {
		await mountWaiting( seoPlan );

		await click( button( 'Apply SEO details' ) );

		expect( [ ...editor.state.savingLocks ] ).toEqual( [
			expect.stringMatching( /^plume-apply-\d+$/ ),
		] );
		expect( leaveFor ).toHaveBeenCalledTimes( 1 );
		expect( requests( 'POST', '/execute' )[ 0 ][ 0 ].data ).toEqual(
			expect.objectContaining( { meta_title: 'Widgets guide' } )
		);
	} );

	it( 'discards SEO details that are dismissed', async () => {
		await mountWaiting( seoPlan );

		await click( button( 'Dismiss plan' ) );

		expect( requests( 'DELETE', '/plans/ccc333' ) ).toHaveLength( 1 );
		expect( container.textContent ).not.toContain( 'Proposed SEO details' );
	} );

	it( 'locks saving when a reply says the open post was updated', async () => {
		mockApi( {
			reply: {
				content: 'Updated.',
				post_actions: [
					{
						action: 'post_updated',
						post_id: 12,
						edit_url: 'https://e.test/12',
					},
				],
			},
		} );
		await mount();

		await ask();

		expect( [ ...editor.state.savingLocks ] ).toEqual( [ 'plume-stale' ] );
		expect( [ ...editor.state.autosavingLocks ] ).toEqual( [
			'plume-stale',
		] );
		const { actions } = editor.state.notices.get( 'plume-stale' );
		expect( actions.map( ( action ) => action.label ) ).toEqual( [
			'Reload',
			'Keep my version',
		] );
	} );

	it( 'keeps the plan when the review is closed with Escape', async () => {
		await mountWaiting( updatePlan );
		await click( button( 'Review' ) );

		await escape( modal() );

		expect( modal() ).toBeNull();
		expect( requests( 'DELETE', '/plans/bbb222' ) ).toHaveLength( 0 );
		expect( button( 'Review' ) ).toBeDefined();
		expect( document.activeElement ).toBe( button( 'Review' ) );
	} );

	it( 'asks before closing a review with feedback in it', async () => {
		const confirm = jest
			.spyOn( window, 'confirm' )
			.mockReturnValueOnce( false )
			.mockReturnValue( true );
		await mountWaiting( updatePlan );
		await click( button( 'Review' ) );
		await type(
			'.plume-review-drawer__feedback textarea',
			'Shorter',
			'HTMLTextAreaElement'
		);

		await escape( modal() );
		expect( modal() ).not.toBeNull();

		await click( button( 'Close' ) );

		expect( confirm ).toHaveBeenCalledTimes( 2 );
		expect( modal() ).toBeNull();
		expect( button( 'Review' ) ).toBeDefined();
		expect( requests( 'DELETE', '/plans/bbb222' ) ).toHaveLength( 0 );
	} );

	it( 'discards the plan on Cancel and returns to the message box', async () => {
		await mountWaiting( updatePlan );
		await click( button( 'Review' ) );

		await click( button( 'Cancel' ) );

		expect( requests( 'DELETE', '/plans/bbb222' ) ).toHaveLength( 1 );
		expect( modal() ).toBeNull();
		expect( container.textContent ).not.toContain( 'ready to review' );
		expect( document.activeElement ).toBe( input() );
	} );

	it( 'neither closes nor discards while the change is being applied', async () => {
		await mountWaiting( updatePlan, {
			execute: () => new Promise( () => {} ),
		} );
		await click( button( 'Review' ) );
		await click( button( 'Apply update' ) );

		await escape( modal() );
		await click( button( 'Cancel' ) );

		expect( modal() ).not.toBeNull();
		expect( requests( 'DELETE', '/plans/bbb222' ) ).toHaveLength( 0 );
	} );

	it( 'reports a revision reply and shows the revised plan when reopened', async () => {
		const revised = {
			...updatePlan,
			id: 'ddd444',
			changes: 'Even shorter.',
		};
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( path.includes( '?post_id=' ) ) {
				return Promise.resolve( [ { id: 9 } ] );
			}
			if ( path.endsWith( '/pending-plan' ) ) {
				return Promise.resolve( { pending_plan: updatePlan } );
			}
			if ( path.endsWith( '/preview' ) ) {
				return Promise.resolve( preview );
			}
			if ( method === 'POST' && path.endsWith( '/messages' ) ) {
				return Promise.resolve( {
					content: 'Revised.',
					pending_plan: revised,
				} );
			}
			return Promise.resolve( [] );
		} );
		await mount();
		await click( button( 'Review' ) );
		await type(
			'.plume-review-drawer__feedback textarea',
			'Shorter',
			'HTMLTextAreaElement'
		);

		await click( button( 'Request revision' ) );

		expect( requests( 'POST', '/messages' )[ 0 ][ 0 ].data.surface ).toBe(
			'editor_chat'
		);
		expect( modal().textContent ).toContain( 'AI response' );

		await escape( modal() );
		await click( button( 'Review' ) );

		expect( modal().textContent ).toContain( 'Even shorter.' );
	} );

	it( 'shortens a stored revision request', async () => {
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.includes( '?post_id=' ) ) {
				return Promise.resolve( [ { id: 9 } ] );
			}
			if ( path.endsWith( '/pending-plan' ) ) {
				return Promise.resolve( { pending_plan: null } );
			}
			return Promise.resolve( [
				{
					role: 'user',
					content:
						'Please revise your proposed changes.\n\nOverall: Shorter\n\nMy current version of the post, with my own edits:\n\n# Widgets\n\nA very long body.',
				},
			] );
		} );

		await mount();

		const bubble = container.querySelector(
			'.plume-editor-mini-chat__bubble--user'
		);
		expect( bubble.textContent ).toContain( 'Revision requested' );
		expect( bubble.textContent ).toContain( 'Shorter' );
		expect( bubble.textContent ).not.toContain( 'A very long body.' );
		expect( bubble.textContent ).not.toContain( 'Please revise' );
	} );

	it( 'keeps every paragraph of a stored revision request', async () => {
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.includes( '?post_id=' ) ) {
				return Promise.resolve( [ { id: 9 } ] );
			}
			if ( path.endsWith( '/pending-plan' ) ) {
				return Promise.resolve( { pending_plan: null } );
			}
			return Promise.resolve( [
				{
					role: 'user',
					content:
						'Please revise your proposed changes.\n\nOverall: Shorter\n\nAnd warmer.',
				},
			] );
		} );

		await mount();

		const bubble = container.querySelector(
			'.plume-editor-mini-chat__bubble--user'
		);
		expect( bubble.textContent ).toContain( 'And warmer.' );
	} );

	it.each( [
		[ 'an update', updatePlan ],
		[ 'SEO details', seoPlan ],
	] )( 'says when %s is for another post', async ( label, plan ) => {
		await mountWaiting( { ...plan, post_id: 99 } );

		expect( container.textContent ).toContain(
			'This change is for another post (ID 99)'
		);
	} );

	it( 'says nothing of the kind for the open post', async () => {
		await mountWaiting( updatePlan );

		expect( container.textContent ).not.toContain( 'another post' );
	} );

	it( 'asks before closing a review with a changed status', async () => {
		const confirm = jest
			.spyOn( window, 'confirm' )
			.mockReturnValue( false );
		await mountWaiting( createPlan );
		await click( button( 'Review' ) );
		const status = modal().querySelector( '#plume-draft-status' );
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLSelectElement.prototype,
				'value'
			).set.call( status, 'pending' );
			status.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );

		await escape( modal() );

		expect( confirm ).toHaveBeenCalled();
		expect( modal() ).not.toBeNull();
	} );

	// Last: an unconfirmed change holds for the rest of the page's life.
	it( 'does not send a second time after an unconfirmed change', async () => {
		await mountWaiting( updatePlan, {
			execute: () => Promise.reject( { data: { status: 500 } } ),
		} );
		await click( button( 'Review' ) );

		await click( button( 'Apply update' ) );
		await click( button( 'Apply update' ) );

		expect( requests( 'POST', '/execute' ) ).toHaveLength( 1 );
		expect( [ ...editor.state.savingLocks ] ).toEqual( [
			expect.stringMatching( /^plume-apply-\d+$/ ),
		] );
		expect( modal().textContent ).toContain(
			'We could not confirm the change. Reload before you save or preview.'
		);
	} );
} );

describe( 'CommentThread inside the review', () => {
	it( 'keeps Escape to itself', async () => {
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		await act( async () => {
			root.render(
				<CommentThread
					diffBlockId="b1"
					comments={ [] }
					onSave={ () => {} }
					onDelete={ () => {} }
					onUnsavedChange={ () => {} }
					pendingAnchor="intro"
				/>
			);
		} );
		const event = new window.KeyboardEvent( 'keydown', {
			key: 'Escape',
			bubbles: true,
			cancelable: true,
		} );

		await act( async () => {
			container.querySelector( 'textarea' ).dispatchEvent( event );
		} );

		expect( event.defaultPrevented ).toBe( true );
		act( () => root.unmount() );
		container.remove();
	} );
} );
