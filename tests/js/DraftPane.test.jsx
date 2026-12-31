/**
 * The new post draft beside the chat: nothing is saved until the person says so.
 *
 * The draft is shown as plain writing here, as jsdom cannot draw a theme.
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import DraftPane from '../../src/admin/components/Chat/DraftPane';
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

const PREVIEW = {
	draft_url: '',
	parts: [ 'Basil, mint and chives.' ],
	proposed: 'Basil, mint and chives.',
	changes: [],
	skipped: [],
	links: [],
	pictures: [],
};

describe( 'DraftPane', () => {
	let container;
	let root;
	let sent;
	let handlers;
	let answer;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		window.plumeData = { draftPublish: '1' };
		sent = [];
		answer = () =>
			Promise.resolve( {
				post_id: 9,
				edit_url: 'https://example.test/edit/9',
				status: 'draft',
				post_action: null,
			} );
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( options ) => {
			if ( options.path.includes( '/preview' ) ) {
				return Promise.resolve( PREVIEW );
			}
			sent.push( options );
			return answer();
		} );
		handlers = {
			onSaved: jest.fn(),
			onDiscarded: jest.fn(),
			onGone: jest.fn(),
			navigate: jest.fn(),
		};
	} );

	afterEach( () => delete window.plumeData );

	const show = ( plan = PLAN, props = {} ) =>
		act( async () => {
			root.render(
				<DraftPane
					plan={ plan }
					isBusy={ false }
					isPhone={ false }
					{ ...handlers }
					{ ...props }
				/>
			);
		} );

	const button = ( name ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( el ) =>
				el.textContent === name ||
				el.getAttribute( 'aria-label' ) === name
		);
	const press = ( name ) => act( async () => button( name ).click() );
	const dialog = () => container.querySelector( '[role="dialog"]' );

	it( 'shows the draft and saves nothing by itself', async () => {
		await show();

		const view = container.querySelector( '[aria-label="Draft preview"]' );
		expect( view.textContent ).toContain( 'Spring herbs' );
		expect( view.textContent ).toContain( 'Basil, mint and chives.' );
		expect( sent ).toEqual( [] );
	} );

	it( 'saves a draft and says what was saved', async () => {
		await show();

		await press( 'Save as draft' );

		expect( sent ).toEqual( [
			{
				path: '/plume/v1/plans/p1/execute',
				method: 'POST',
				data: { status: 'draft' },
			},
		] );
		expect( handlers.onSaved ).toHaveBeenCalledWith(
			expect.objectContaining( {
				changes: 'Basil and mint.',
				postId: 9,
				editUrl: 'https://example.test/edit/9',
				scheduledFor: '',
			} )
		);
	} );

	it( 'asks before publishing', async () => {
		await show( { ...PLAN, post_status: 'publish' } );

		await press( 'Publish' );
		expect( dialog().textContent ).toContain( 'Publish this post now?' );
		expect( sent ).toEqual( [] );

		await act( async () =>
			[ ...dialog().querySelectorAll( 'button' ) ]
				.find( ( el ) => el.textContent === 'Publish' )
				.click()
		);
		expect( sent[ 0 ].data ).toEqual( { status: 'publish' } );
	} );

	it( 'schedules for the day chosen in the picker', async () => {
		await show();

		await press( 'More ways to save' );
		await press( 'Schedule' );
		expect( dialog().textContent ).toContain( 'Schedule post' );
		await act( async () =>
			[ ...dialog().querySelectorAll( 'button' ) ]
				.find( ( el ) => el.textContent === 'Schedule' )
				.click()
		);

		expect( sent[ 0 ].data.status ).toBe( 'future' );
		expect( sent[ 0 ].data.post_date ).toMatch(
			/^\d{4}-\d\d-\d\dT09:00:00$/
		);
	} );

	it( 'opens the saved draft in the editor', async () => {
		await show();

		await press( 'Edit in WordPress' );

		expect( sent[ 0 ].data ).toEqual( { status: 'draft' } );
		expect( handlers.navigate ).toHaveBeenCalledWith(
			'https://example.test/edit/9?plume_chat=1'
		);
		expect( handlers.onSaved ).not.toHaveBeenCalled();
	} );

	it( 'asks before throwing a draft away', async () => {
		answer = () => Promise.resolve( { deleted: true } );
		await show();

		await press( 'Discard' );
		await press( 'Keep draft' );
		expect( sent ).toEqual( [] );

		await press( 'Discard' );
		await act( async () =>
			[ ...dialog().querySelectorAll( 'button' ) ]
				.find( ( el ) => el.textContent === 'Discard' )
				.click()
		);

		expect( sent ).toEqual( [
			{ path: '/plume/v1/plans/p1', method: 'DELETE' },
		] );
		expect( handlers.onDiscarded ).toHaveBeenCalled();
	} );

	it( 'saves nothing while a reply is being written', async () => {
		await show( PLAN, { isBusy: true } );

		await press( 'Save as draft' );
		await press( 'Discard' );

		expect( sent ).toEqual( [] );
		expect( dialog() ).toBeNull();
	} );

	it( 'keeps the draft and shows why when saving is refused', async () => {
		answer = () =>
			Promise.reject( {
				message: 'You cannot publish posts.',
				data: { status: 403 },
			} );
		await show();

		await press( 'Save as draft' );

		expect( container.textContent ).toContain(
			'You cannot publish posts.'
		);
		expect( handlers.onSaved ).not.toHaveBeenCalled();
		expect(
			button( 'Save as draft' ).getAttribute( 'aria-disabled' )
		).toBe( null );
	} );

	it( 'frees the buttons for a newer version that arrives mid-save', async () => {
		let refuse;
		answer = () =>
			new Promise( ( resolve, reject ) => {
				refuse = reject;
			} );
		await show();
		await press( 'Save as draft' );

		await show( { ...PLAN, id: 'p2' } );
		await act( async () =>
			refuse( { message: 'Refused.', data: { status: 403 } } )
		);

		expect(
			button( 'Save as draft' ).getAttribute( 'aria-disabled' )
		).toBe( null );
		expect( container.textContent ).not.toContain( 'Refused.' );
	} );

	it( 'says when the draft is no longer kept', async () => {
		apiFetch.mockImplementation( () =>
			Promise.reject( { message: 'Not found.', data: { status: 404 } } )
		);

		await show();

		expect( handlers.onGone ).toHaveBeenCalled();
	} );

	it( 'names the addresses a post would link to, as text only', async () => {
		apiFetch.mockImplementation( () =>
			Promise.resolve( {
				...PREVIEW,
				links: [ { text: 'here', url: 'https://example.com/a' } ],
				pictures: [
					{ url: 'https://example.com/p.jpg', alt: 'A field' },
				],
			} )
		);

		await show();

		const extras = container.querySelector( 'details' );
		expect( extras.querySelector( 'summary' ).textContent ).toContain(
			'1 link'
		);
		expect( extras.textContent ).toContain( 'https://example.com/a' );
		expect( extras.textContent ).toContain( 'https://example.com/p.jpg' );
		expect( extras.querySelectorAll( 'a, img' ) ).toHaveLength( 0 );
	} );
} );
