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
		preview = () =>
			Promise.resolve( {
				draft_url: '',
				parts: [],
				proposed: PLAN.content,
				changes: [],
				skipped: [],
			} );
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path === '/plume/v1/conversations/5/pending-plan' ) {
				return Promise.resolve( { pending_plan: PLAN } );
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
			container.querySelector( 'a[href="https://example.test/edit/9"]' )
		).not.toBeNull();
		expect( container.ownerDocument.activeElement ).toBe( composer() );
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
} );
