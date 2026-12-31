/**
 * Where a waiting new post is shown on the chat screen, and what is left in the
 * chat once it is saved or gone.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const PLAN = {
	id: 'p1',
	plan_type: 'create',
	post_type: 'post',
	post_status: 'draft',
	title: 'Spring herbs',
	outline: 'Basil and mint.',
	content: 'Basil, mint and chives.',
};

describe( 'ChatApp with a new post waiting', () => {
	let container;
	let root;
	let preview;
	let pending;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState(
			{},
			'',
			'/wp-admin/admin.php?page=plume&chat=5'
		);
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		window.plumeData = { defaultProvider: 'claude', draftView: '1' };
		pending = PLAN;
		preview = () =>
			Promise.resolve( {
				draft_url: '',
				parts: [],
				post: { type: 'post', content: '' },
				proposed: PLAN.content,
				changes: [],
				skipped: [],
			} );
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path === '/plume/v1/conversations/5/pending-plan' ) {
				return Promise.resolve( { pending_plan: pending } );
			}
			if ( path === '/plume/v1/conversations/5/messages' ) {
				return Promise.resolve( [
					{ role: 'user', content: 'Write about herbs' },
					{ role: 'assistant', content: 'Here is a draft.' },
				] );
			}
			if ( path.includes( '/preview' ) ) {
				return preview();
			}
			if ( path.endsWith( '/execute' ) ) {
				return Promise.resolve( {
					post_id: 9,
					edit_url: 'https://example.test/edit/9',
					status: 'draft',
				} );
			}
			return Promise.resolve( [] );
		} );
	} );

	afterEach( () => delete window.plumeData );

	const mount = () =>
		act( async () => {
			root.render( <ChatApp /> );
		} );
	const pane = () => container.querySelector( '.plume-draft-pane' );
	const drawer = () => container.querySelector( '.plume-review-drawer' );
	const composer = () => container.querySelector( '.plume-composer__input' );

	it( 'shows the draft beside the chat, not in the review drawer', async () => {
		await mount();

		expect( pane() ).not.toBeNull();
		expect( drawer() ).toBeNull();
		expect( container.querySelector( '.plume-plan-card' ) ).toBeNull();
		expect( composer() ).not.toBeNull();
	} );

	it( 'shows the last message once the draft moves the chat aside', async () => {
		// As in a browser where the move cuts the smooth scroll short.
		window.HTMLElement.prototype.scrollTo = jest.fn();
		const height = jest
			.spyOn( window.HTMLElement.prototype, 'scrollHeight', 'get' )
			.mockReturnValue( 500 );

		await mount();

		expect( container.querySelector( '.plume-messages' ).scrollTop ).toBe(
			500
		);
		height.mockRestore();
		delete window.HTMLElement.prototype.scrollTo;
	} );

	it( 'keeps the review drawer while the view is switched off', async () => {
		window.plumeData.draftView = '';

		await mount();

		expect( drawer() ).not.toBeNull();
		expect( pane() ).toBeNull();
	} );

	it( 'closes the draft once saved, says so in the chat and returns to the message box', async () => {
		await mount();

		await act( async () =>
			[ ...pane().querySelectorAll( 'button' ) ]
				.find( ( el ) => el.textContent === 'Save as draft' )
				.click()
		);

		expect( pane() ).toBeNull();
		expect( container.textContent ).toContain( 'Basil and mint.' );
		expect(
			container.querySelector(
				'a[href="https://example.test/edit/9?plume_chat=1&plume_conversation=5"]'
			)
		).not.toBeNull();
		expect( container.ownerDocument.activeElement ).toBe( composer() );
	} );

	it( 'shows the newer version when another app replaced the open one', async () => {
		await mount();
		pending = { ...PLAN, id: 'p2', title: 'Summer herbs' };
		const answer = apiFetch.getMockImplementation();
		apiFetch.mockImplementation( ( request ) =>
			request.path.endsWith( '/plans/p1/execute' )
				? Promise.reject( {
						message: 'Not found.',
						data: { status: 404 },
					} )
				: answer( request )
		);

		await act( async () =>
			[ ...pane().querySelectorAll( 'button' ) ]
				.find( ( el ) => el.textContent === 'Save as draft' )
				.click()
		);

		expect( pane() ).not.toBeNull();
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: expect.stringContaining( '/plans/p2/preview' ),
			} )
		);
		expect( container.textContent ).toContain(
			'This was changed in the meantime. Check the new version.'
		);

		await act( async () =>
			[ ...pane().querySelectorAll( 'button' ) ]
				.find( ( el ) => el.textContent === 'Save as draft' )
				.click()
		);

		expect( pane() ).toBeNull();
		expect( container.textContent ).not.toContain(
			'This was changed in the meantime.'
		);
	} );

	it( 'says when the draft is no longer kept', async () => {
		preview = () =>
			Promise.reject( { message: 'Not found.', data: { status: 404 } } );

		await mount();

		expect( pane() ).toBeNull();
		expect( container.textContent ).toContain(
			'This draft is no longer available.'
		);
	} );

	it( 'shows a change to a post beside the chat, not over it', async () => {
		pending = { ...PLAN, id: 'p2', plan_type: 'update', post_id: 9 };

		await mount();

		expect( pane().textContent ).toContain( 'Apply update' );
		expect( drawer() ).toBeNull();
		expect( composer() ).not.toBeNull();
	} );

	it( 'puts any other review beside the chat, and leaves the typing where it was', async () => {
		pending = {
			...PLAN,
			id: 'p3',
			plan_type: 'update',
			post_type: 'page',
			post_id: 9,
		};

		await mount();

		expect(
			drawer().closest( '.plume-chat__draft' ).textContent
		).toContain( 'Review Update' );
		expect( container.ownerDocument.activeElement ).not.toBe(
			drawer().querySelector( '.plume-review-drawer__close' )
		);
	} );

	it( 'asks before a message that could replace a note typed in the review', async () => {
		window.plumeData.draftView = '';
		const confirm = jest
			.spyOn( window, 'confirm' )
			.mockReturnValue( false );
		await mount();
		const type = ( box, words ) =>
			act( async () => {
				Object.getOwnPropertyDescriptor(
					window.HTMLTextAreaElement.prototype,
					'value'
				).set.call( box, words );
				box.dispatchEvent(
					new window.Event( 'input', { bubbles: true } )
				);
			} );
		await type( drawer().querySelector( 'textarea' ), 'Warmer, please.' );
		await type( composer(), 'And another thing' );

		await act( async () =>
			composer().dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'Enter',
					bubbles: true,
				} )
			)
		);

		expect( confirm ).toHaveBeenCalled();
		// The words stay in the box.
		expect( composer().value ).toBe( 'And another thing' );
		confirm.mockRestore();
	} );
} );
