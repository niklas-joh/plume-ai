/**
 * Unit tests for ImagesWorkArea's out-of-credits handling.
 *
 * @see src/images/ImagesWorkArea.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';

// ImagesWorkArea reads plumeData once, when the module loads, so it is set before
// the module is required (an import would be hoisted above this assignment).
global.window.plumeData = {
	nonce: 'test-nonce',
	restUrl: 'http://example.test/wp-json/plume/v1',
	websiteUrl: 'https://wpaimind.com',
	settingsUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings',
};
const ImagesWorkArea = require( '../../src/images/ImagesWorkArea' ).default;

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

jest.mock( 'dompurify', () => ( {
	sanitize: ( html ) => html,
} ) );

const POST = {
	id: 5,
	type: 'post',
	title: { rendered: 'Test Post' },
	_links: { self: [ { href: 'http://example.test/wp-json/wp/v2/posts/5' } ] },
};

afterAll( () => {
	delete global.window.plumeData;
} );

describe( 'ImagesWorkArea — out-of-credits handling', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	it( 'renders OutOfCreditsNotice when generation fails with a rate_limit_exceeded error', async () => {
		apiFetch.mockRejectedValue( {
			code: 'rate_limit_exceeded',
			message: 'Monthly usage limit reached.',
		} );

		await act( async () => {
			root.render(
				<ImagesWorkArea
					post={ POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );

		const textarea = container.querySelector( '.plume-prompt-input' );
		const nativeTextareaSetter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			nativeTextareaSetter.call( textarea, 'A sunset over mountains' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		const generateButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( b ) => b.textContent.includes( 'Generate' ) );

		await act( async () => {
			generateButton.click();
		} );

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).not.toBeNull();
		expect( container.textContent ).toContain(
			'You’ve used all of this month’s credits.'
		);
		// Images used to be the one screen without the free own-key route.
		const ownKey = container.querySelector(
			'.plume-credit-actions__own-key'
		);
		expect( ownKey ).not.toBeNull();
		expect( ownKey.getAttribute( 'href' ) ).toBe(
			'https://example.test/wp-admin/admin.php?page=plume-settings'
		);
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
			expect.objectContaining( {
				prompt: 'A sunset over mountains',
				surface: 'admin_images',
			} )
		);
	} );

	it( 'renders the generic error message for a non-credits failure', async () => {
		apiFetch.mockRejectedValue( { message: 'Network error.' } );

		await act( async () => {
			root.render(
				<ImagesWorkArea
					post={ POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );

		const textarea = container.querySelector( '.plume-prompt-input' );
		const nativeTextareaSetter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			nativeTextareaSetter.call( textarea, 'A sunset over mountains' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		const generateButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( b ) => b.textContent.includes( 'Generate' ) );

		await act( async () => {
			generateButton.click();
		} );

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).toBeNull();
		expect( container.querySelector( '.plume-work-error' ).textContent ).toBe(
			'Network error.'
		);
	} );

	it( 'shows the server text sent in the `error` field', async () => {
		// The envelope /plume/v1/images/generate really sends on failure.
		apiFetch.mockRejectedValue( {
			error: 'All image generation requests failed.',
		} );

		await act( async () => {
			root.render(
				<ImagesWorkArea
					post={ POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );

		const textarea = container.querySelector( '.plume-prompt-input' );
		const nativeTextareaSetter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			nativeTextareaSetter.call( textarea, 'A sunset over mountains' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		const generateButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( b ) => b.textContent.includes( 'Generate' ) );

		await act( async () => {
			generateButton.click();
		} );

		expect( container.querySelector( '.plume-work-error' ).textContent ).toBe(
			'All image generation requests failed.'
		);
	} );
} );

describe( 'ImagesWorkArea — after "Set as featured image"', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { url } ) =>
			Promise.resolve(
				url.endsWith( '/images/generate' )
					? {
							images: [
								{
									attachment_id: 42,
									url: 'http://example.test/a.png',
								},
							],
					  }
					: {}
			)
		);
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	const setFeatured = async ( props ) => {
		await act( async () => {
			root.render( <ImagesWorkArea post={ POST } { ...props } /> );
		} );
		const textarea = container.querySelector( '.plume-prompt-input' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( textarea, 'A sunset over mountains' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		const buttonByText = ( text ) =>
			Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
				b.textContent.includes( text )
			);
		await act( async () => {
			buttonByText( 'Generate' ).click();
		} );
		await act( async () => {
			container.querySelector( '.plume-image-card' ).click();
		} );
		await act( async () => {
			buttonByText( 'Set as featured image' ).click();
		} );
	};

	it( 'posts to the self link, then calls onUpdate and onDone, not onClose', async () => {
		const calls = [];
		const onClose = jest.fn();
		await setFeatured( {
			onClose,
			onUpdate: () => calls.push( 'update' ),
			onDone: () => calls.push( 'done' ),
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				url: POST._links.self[ 0 ].href,
				data: { featured_media: 42 },
			} )
		);
		expect( calls ).toEqual( [ 'update', 'done' ] );
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'falls back to onClose without onDone', async () => {
		const onClose = jest.fn();
		await setFeatured( { onClose, onUpdate: jest.fn() } );

		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );
} );
