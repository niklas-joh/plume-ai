/**
 * The card an AI app draws under a suggested post.
 *
 * @see src/card/Card.jsx
 */
import React, { act } from 'react';
import Card from '../../src/card/Card';
import { callTool, request } from '../../src/card/bridge';
import { setOutsideAddress } from '../../src/shared/diff/siteAddress';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock( '../../src/card/bridge', () => ( {
	callTool: jest.fn(),
	request: jest.fn( () => Promise.resolve( {} ) ),
} ) );

const WAITING = {
	status: 'waiting',
	code: 'one-try',
	site: 'Corner Bakery',
	home: 'https://shop.test/',
	review_url: 'https://shop.test/wp-admin/admin.php?page=plume&chat=12',
	title: 'Autumn menu',
	post_status: 'draft',
	saves_as: 'draft',
	is_new: true,
	before: '',
	after: 'Soup is [back](https://shop.test/menu).',
	changes: [],
	skipped: [],
};

describe( 'Card', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );
	afterEach( () => {
		setOutsideAddress( '' );
		jest.clearAllMocks();
	} );

	const render = () =>
		act( async () => {
			root.render( <Card suggestion={ 12 } version="a1b2" /> );
		} );
	const button = ( name ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( one ) => one.textContent === name
		);
	const press = ( name ) =>
		act( async () => {
			button( name ).click();
		} );

	it( 'approves with the code it was given, and tells the app the press was the person’s', async () => {
		callTool.mockResolvedValueOnce( WAITING ).mockResolvedValueOnce( {
			status: 'approved',
			post_status: 'draft',
			url: 'https://shop.test/wp-admin/post.php?post=5&action=edit',
		} );
		await render();
		expect( container.textContent ).toContain( 'Corner Bakery' );
		expect( container.textContent ).toContain( 'Soup is back.' );

		await press( 'Save draft' );

		expect( callTool ).toHaveBeenLastCalledWith( 'plume-card-decide', {
			suggestion: 12,
			version: 'a1b2',
			code: 'one-try',
			decision: 'approve',
		} );
		expect( request ).toHaveBeenCalledWith( 'ui/update-model-context', {
			content: [
				{
					type: 'text',
					text: "The person pressed the button on Plume's card for suggestion 12 and approved it.",
				},
			],
		} );
		expect( container.textContent ).toContain( 'Draft saved' );
		await press( 'Open draft' );
		expect( request ).toHaveBeenLastCalledWith( 'ui/open-link', {
			url: 'https://shop.test/wp-admin/post.php?post=5&action=edit',
		} );
	} );

	it( 'says why a press was refused and asks for a fresh code', async () => {
		callTool
			.mockResolvedValueOnce( WAITING )
			.mockResolvedValueOnce( {
				status: 'refused',
				message: 'The post has changed.',
			} )
			.mockResolvedValueOnce( { ...WAITING, code: 'second' } );
		await render();

		await press( 'Save draft' );

		expect( container.textContent ).toContain( 'The post has changed.' );
		expect( request ).not.toHaveBeenCalled();
		expect( button( 'Save draft' ).disabled ).toBe( false );
	} );

	it( 'offers only Plume’s own review to an app that may not approve', async () => {
		callTool.mockResolvedValueOnce( {
			status: 'review',
			site: 'Corner Bakery',
			review_url: WAITING.review_url,
		} );
		await render();

		expect( container.querySelectorAll( 'button' ) ).toHaveLength( 1 );
		await press( 'Review in Plume' );
		expect( request ).toHaveBeenCalledWith( 'ui/open-link', {
			url: WAITING.review_url,
		} );
	} );

	it( 'shows the text to an app that may not approve, with no button to press it through', async () => {
		callTool.mockResolvedValueOnce( {
			...WAITING,
			status: 'review',
			code: undefined,
			saves_as: undefined,
		} );
		await render();

		expect( container.textContent ).toContain( 'Autumn menu' );
		expect( container.textContent ).toContain( 'Soup is back.' );
		expect(
			[ ...container.querySelectorAll( 'button' ) ].map(
				( one ) => one.textContent
			)
		).toEqual( [ 'Review in Plume' ] );
	} );

	it( 'says where to turn approving on, and looks again when it comes back into view', async () => {
		let state = 'visible';
		Object.defineProperty( document, 'visibilityState', {
			configurable: true,
			get: () => state,
		} );
		callTool
			.mockResolvedValueOnce( {
				...WAITING,
				status: 'review',
				code: undefined,
				approve_in: 'Claude Desktop',
			} )
			.mockResolvedValueOnce( WAITING );
		await render();
		expect( container.textContent ).toContain(
			'Turn on “Approve in Claude Desktop” under Plume AI, Settings, Features.'
		);

		for ( const next of [ 'hidden', 'visible' ] ) {
			state = next;
			await act( async () => {
				document.dispatchEvent( new Event( 'visibilitychange' ) );
			} );
		}

		expect( button( 'Save draft' ) ).toBeDefined();
		expect( container.textContent ).not.toContain( 'Turn on' );
		delete document.visibilityState;
	} );

	it( 'keeps what it shows when looking again fails', async () => {
		let state = 'visible';
		Object.defineProperty( document, 'visibilityState', {
			configurable: true,
			get: () => state,
		} );
		callTool
			.mockResolvedValueOnce( {
				...WAITING,
				status: 'review',
				code: undefined,
				approve_in: 'Claude Desktop',
			} )
			.mockRejectedValueOnce( new Error( 'busy' ) );
		await render();

		for ( const next of [ 'hidden', 'visible' ] ) {
			state = next;
			await act( async () => {
				document.dispatchEvent( new Event( 'visibilitychange' ) );
			} );
		}

		expect( callTool ).toHaveBeenCalledTimes( 2 );
		expect( container.textContent ).toContain( 'Soup is back.' );
		expect( container.textContent ).toContain( 'Turn on' );
		delete document.visibilityState;
	} );

	it( 'shows links in the text without following them', async () => {
		callTool.mockResolvedValueOnce( WAITING );
		await render();
		const link = container.querySelector( '.plume-card__body a' );
		const click = new MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );

		await act( async () => {
			link.dispatchEvent( click );
		} );

		expect( click.defaultPrevented ).toBe( true );
	} );

	it( 'asks again when it comes back into view, and shows what was done meanwhile', async () => {
		let state = 'visible';
		Object.defineProperty( document, 'visibilityState', {
			configurable: true,
			get: () => state,
		} );
		callTool.mockResolvedValueOnce( WAITING ).mockResolvedValueOnce( {
			status: 'approved',
			post_status: 'draft',
			url: 'https://shop.test/wp-admin/post.php?post=5&action=edit',
		} );
		await render();

		for ( const next of [ 'hidden', 'visible' ] ) {
			state = next;
			await act( async () => {
				document.dispatchEvent( new Event( 'visibilitychange' ) );
			} );
		}

		expect( callTool ).toHaveBeenLastCalledWith(
			'plume-check-suggestion',
			{ suggestion: 12, version: 'a1b2' }
		);
		expect( container.textContent ).toContain( 'Draft saved' );
		expect( button( 'Save draft' ) ).toBeUndefined();
		delete document.visibilityState;
	} );

	it( 'folds away once a newer version has replaced this one', async () => {
		callTool.mockResolvedValueOnce( {
			status: 'replaced',
			site: 'Corner Bakery',
		} );
		await render();

		expect( container.textContent ).toContain( 'Replaced' );
		expect( container.querySelector( 'button' ) ).toBeNull();
	} );
} );
