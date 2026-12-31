/**
 * A change to a post beside the chat: nothing is saved until the person says so,
 * and not before they have been shown it.
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import ChangePane from '../../src/admin/components/Chat/ChangePane';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

// The frame as it is, with a note of what it was told to do with the page.
let mockKind;
jest.mock( '../../src/admin/components/Chat/DraftFrame', () => {
	const { createElement } = jest.requireActual( 'react' );
	const Frame = jest.requireActual(
		'../../src/admin/components/Chat/DraftFrame'
	).default;
	return {
		__esModule: true,
		default: ( props ) => {
			mockKind = props.kind;
			return createElement( Frame, props );
		},
	};
} );

const PLAN = {
	id: 'p1',
	plan_type: 'update',
	post_type: 'post',
	post_id: 9,
	changes: 'Five days notice.',
};

const PREVIEW = {
	draft_url: '',
	edit_url: 'https://example.test/edit/9',
	parts: 0,
	removed: 0,
	moved: 0,
	formatting: 0,
	addresses: false,
	post: { type: 'post', content: '<p>We need three days.</p>' },
	proposed: '<p>We need five days.</p>',
	changes: [],
	skipped: [],
};

describe( 'ChangePane', () => {
	let container;
	let root;
	let sent;
	let handlers;
	let preview;
	let answer;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		sent = [];
		preview = { ...PREVIEW };
		answer = () =>
			Promise.resolve( {
				post_id: 9,
				edit_url: 'https://example.test/edit/9',
				post_action: null,
			} );
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( options ) => {
			if ( options.path.includes( '/preview' ) ) {
				return Promise.resolve( preview );
			}
			sent.push( options );
			return answer();
		} );
		handlers = {
			onApplied: jest.fn(),
			onDiscarded: jest.fn(),
			onGone: jest.fn(),
		};
	} );

	const show = ( props = {} ) =>
		act( async () => {
			root.render(
				<ChangePane
					plan={ PLAN }
					isBusy={ false }
					isPhone={ false }
					{ ...handlers }
					{ ...props }
				/>
			);
		} );
	const button = ( name, within = container ) =>
		[ ...within.querySelectorAll( 'button, a' ) ].find(
			( el ) =>
				el.textContent === name ||
				el.getAttribute( 'aria-label' ) === name
		);
	const press = ( name, within ) =>
		act( async () => button( name, within ).click() );
	const list = () => container.querySelector( 'details' );
	const dialog = () => container.querySelector( '[role="dialog"]' );

	it( 'lists the change and applies it when asked', async () => {
		await show();

		expect( list().textContent ).toContain( '1 change' );
		expect( list().textContent ).toContain( 'five' );
		expect( sent ).toEqual( [] );

		await press( 'Apply update' );

		expect( sent ).toEqual( [
			{
				path: '/plume/v1/plans/p1/execute',
				method: 'POST',
			},
		] );
		expect( handlers.onApplied ).toHaveBeenCalledWith(
			expect.objectContaining( {
				changes: 'Five days notice.',
				postId: 9,
				planType: 'update',
			} )
		);
	} );

	it( 'opens the saved post in the editor in a new tab', async () => {
		await show();

		const link = button( 'Open in editor' );
		expect( link.getAttribute( 'href' ) ).toBe(
			'https://example.test/edit/9'
		);
		expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
		// Nothing to preview where the theme cannot show the change.
		expect( button( 'Preview' ) ).toBeUndefined();
	} );

	it( 'keeps Apply off until the changed post is on screen', async () => {
		preview = {
			...PREVIEW,
			draft_url: 'https://example.test/?plume_draft=p1',
		};
		await show();

		expect( button( 'Preview' ).getAttribute( 'href' ) ).toContain(
			'plume_draft=p1'
		);
		await press( 'Apply update' );
		expect( sent ).toEqual( [] );
	} );

	it( 'keeps the list closed only while the drawing can show everything', async () => {
		preview = {
			...PREVIEW,
			draft_url: 'https://example.test/?plume_draft=p1',
			post: { type: 'post', content: '<p>Order early.</p>' },
			proposed: '<p>Order early.</p><p>We deliver.</p>',
			parts: 1,
		};
		await show();
		expect( list().open ).toBe( false );

		preview = { ...preview, removed: 1 };
		await show( { plan: { ...PLAN, id: 'p2' } } );
		expect( list().open ).toBe( true );
		expect( list().querySelector( 'summary' ).textContent ).toContain(
			'words removed'
		);
	} );

	it( 'names a change to formatting alone, without counting no changes', async () => {
		preview = {
			...PREVIEW,
			proposed: '<p>We need three days.</p>',
			formatting: 1,
		};
		await show();

		const summary = list().querySelector( 'summary' ).textContent;
		expect( summary ).toBe( 'Formatting or settings changed' );
		expect( summary ).not.toContain( '0 changes' );
		expect( list().open ).toBe( true );
	} );

	it( 'unfolds folded sections before looking for what is new', async () => {
		preview = {
			...PREVIEW,
			draft_url: 'https://example.test/?plume_draft=p1',
			parts: 1,
		};
		await show();

		const doc = document.implementation.createHTMLDocument();
		doc.body.innerHTML =
			'<details name="faq"><summary>More</summary><p>New words.</p></details>' +
			'<details name="faq"><summary>Hours</summary></details>';
		mockKind.isGood( doc, { clientWidth: 800 } );

		doc.querySelectorAll( 'details' ).forEach( ( section ) => {
			expect( section.open ).toBe( true );
			expect( section.hasAttribute( 'name' ) ).toBe( false );
		} );
	} );

	it( 'asks before a change that puts the post live', async () => {
		preview = {
			...PREVIEW,
			changes: [
				{
					field: 'status',
					label: 'Status',
					current: 'Draft',
					value: 'Published',
					visibility: 'live',
				},
			],
		};
		await show();

		await press( 'Apply and publish' );
		expect( sent ).toEqual( [] );
		await press( 'Publish', dialog() );

		expect( sent ).toHaveLength( 1 );
	} );

	it( 'asks before discarding the change', async () => {
		answer = () => Promise.resolve( { deleted: true } );
		await show();

		await press( 'Discard' );
		await press( 'Keep change', dialog() );
		expect( sent ).toEqual( [] );

		await press( 'Discard' );
		await press( 'Discard', dialog() );

		expect( sent ).toEqual( [
			{ path: '/plume/v1/plans/p1', method: 'DELETE' },
		] );
		expect( handlers.onDiscarded ).toHaveBeenCalled();
	} );

	it( 'saves nothing while a reply is being written', async () => {
		await show( { isBusy: true } );

		await press( 'Apply update' );
		await press( 'Discard' );

		expect( sent ).toEqual( [] );
		expect( dialog() ).toBeNull();
	} );

	it( 'reads the post again when it changed meanwhile', async () => {
		answer = () =>
			Promise.reject( {
				code: 'plan_state_changed',
				message: 'The post changed.',
				data: { status: 409 },
			} );
		await show();
		const reads = () =>
			apiFetch.mock.calls.filter( ( [ { path } ] ) =>
				path.includes( '/preview' )
			).length;
		const before = reads();

		await press( 'Apply update' );

		expect( reads() ).toBeGreaterThan( before );
		expect( container.textContent ).toContain( 'The post changed.' );
		expect( handlers.onApplied ).not.toHaveBeenCalled();
	} );

	it( 'says once why a change can no longer be applied', async () => {
		await show();
		const gone = {
			code: 'plan_state_changed',
			message: 'The post changed.',
			data: { status: 409 },
		};
		apiFetch.mockImplementation( () => Promise.reject( gone ) );

		await press( 'Apply update' );

		expect(
			container.textContent.split( 'The post changed.' )
		).toHaveLength( 2 );
		expect( list() ).toBeNull();
	} );

	describe( 'the link to the editor', () => {
		const stale = () =>
			Promise.reject( {
				message: 'This post changed after the plan was made.',
				data: { status: 409 },
			} );
		let read;

		beforeEach( () => {
			window.sessionStorage.clear();
			window.history.replaceState( null, '', '/?chat=4' );
			read = () => Promise.resolve( preview );
			apiFetch.mockImplementation( ( options ) => {
				if ( options.path.includes( '/preview' ) ) {
					return read();
				}
				sent.push( options );
				return answer();
			} );
		} );

		afterEach( () => window.history.replaceState( null, '', '/' ) );

		const openEditor = async () => {
			const link = button( 'Open in editor' );
			// The new tab is the browser's business.
			link.addEventListener( 'click', ( e ) => e.preventDefault() );
			await act( async () => link.click() );
		};
		const comeBack = () =>
			act( async () => {
				window.dispatchEvent( new window.Event( 'focus' ) );
			} );
		const reads = () =>
			apiFetch.mock.calls.filter( ( [ options ] ) =>
				options.path.includes( '/preview' )
			).length;

		it( 'leaves the change and its chat for the editor', async () => {
			await show();
			await openEditor();

			expect(
				JSON.parse( window.sessionStorage.getItem( 'plume_ask_9' ) )
			).toEqual( {
				request: '',
				plan: 'p1',
				chat: 4,
			} );
			expect(
				button( 'Open in editor' ).getAttribute( 'rel' )
			).toBe( 'opener' );
		} );

		it( 'keeps a change that was not saved there, ready to apply', async () => {
			await show();
			await openEditor();
			await comeBack();

			expect( reads() ).toBe( 2 );
			expect( sent ).toEqual( [] );
			await press( 'Apply update' );
			expect( handlers.onApplied ).toHaveBeenCalled();
			expect( window.sessionStorage.getItem( 'plume_ask_9' ) ).toBeNull();
		} );

		it( 'keeps a later change that was never opened there', async () => {
			await show();
			await openEditor();
			read = stale;
			await show( { plan: { ...PLAN, id: 'p2' } } );
			await comeBack();

			expect( sent ).toEqual( [] );
		} );

		it( 'closes once the post has been saved there', async () => {
			await show();
			await openEditor();
			read = stale;
			await comeBack();

			expect( sent ).toEqual( [
				{ path: '/plume/v1/plans/p1', method: 'DELETE' },
			] );
			expect( handlers.onDiscarded ).toHaveBeenCalled();
			expect( window.sessionStorage.getItem( 'plume_ask_9' ) ).toBeNull();
		} );

		it( 'discards nothing for a person who never opened the editor', async () => {
			read = stale;
			await show();
			await comeBack();

			expect( reads() ).toBe( 1 );
			expect( sent ).toEqual( [] );
			expect( handlers.onDiscarded ).not.toHaveBeenCalled();
		} );
	} );
} );
