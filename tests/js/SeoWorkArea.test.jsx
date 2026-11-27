/**
 * Unit tests for SeoWorkArea's out-of-credits handling.
 *
 * @see src/seo/SeoWorkArea.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import SeoWorkArea from '../../src/seo/SeoWorkArea';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

jest.mock( 'dompurify', () => ( {
	sanitize: ( html ) => html,
} ) );

const POST = {
	id: 7,
	title: { rendered: 'Test Post' },
	plume_seo_status: null,
};

beforeAll( () => {
	global.window.plumeData = {
		nonce: 'test-nonce',
		restUrl: 'http://example.test/wp-json/plume/v1',
		websiteUrl: 'https://wpaimind.com',
	};
} );

afterAll( () => {
	delete global.window.plumeData;
} );

describe( 'SeoWorkArea — out-of-credits handling', () => {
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
		// The envelope /plume/v1/seo/generate sends when credits run out.
		apiFetch.mockRejectedValue( {
			error: 'Monthly usage limit reached.',
			message: 'Monthly usage limit reached.',
			code: 'rate_limit_exceeded',
		} );

		await act( async () => {
			root.render(
				<SeoWorkArea
					post={ POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );

		const generateButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( b ) => b.textContent.includes( 'Generate SEO' ) );

		await act( async () => {
			generateButton.click();
		} );

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).not.toBeNull();
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			post_id: POST.id,
			surface: 'admin_seo',
		} );
	} );

	it( 'renders the generic error message for a non-credits failure', async () => {
		apiFetch.mockRejectedValue( { message: 'Network error.' } );

		await act( async () => {
			root.render(
				<SeoWorkArea
					post={ POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );

		const generateButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( b ) => b.textContent.includes( 'Generate SEO' ) );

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
		// The envelope /plume/v1/seo/generate really sends on failure.
		apiFetch.mockRejectedValue( { error: 'Post not found.' } );

		await act( async () => {
			root.render(
				<SeoWorkArea
					post={ POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );

		const generateButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( b ) => b.textContent.includes( 'Generate SEO' ) );

		await act( async () => {
			generateButton.click();
		} );

		expect( container.querySelector( '.plume-work-error' ).textContent ).toBe(
			'Post not found.'
		);
	} );
} );

describe( 'SeoWorkArea — after "Apply all"', () => {
	let container;
	let root;

	// An existing meta title enables "Apply all" without generating first.
	const SEEDED_POST = {
		...POST,
		plume_seo_status: {
			meta_title: { status: 'filled', value: 'A title' },
		},
	};

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {} );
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

	const applyAll = async ( props ) => {
		await act( async () => {
			root.render( <SeoWorkArea post={ SEEDED_POST } { ...props } /> );
		} );
		const button = Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent.includes( 'Apply all' )
		);
		await act( async () => {
			button.click();
		} );
	};

	it( 'calls onUpdate and then onDone, not onClose', async () => {
		const calls = [];
		const onClose = jest.fn();
		await applyAll( {
			onClose,
			onUpdate: () => calls.push( 'update' ),
			onDone: () => calls.push( 'done' ),
		} );

		expect( calls ).toEqual( [ 'update', 'done' ] );
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'falls back to onClose without onDone', async () => {
		const onClose = jest.fn();
		await applyAll( { onClose, onUpdate: jest.fn() } );

		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'SeoWorkArea — fields readable on a phone', () => {
	let container;
	let root;

	const LONG_TITLE = 'x'.repeat( 61 );
	const SEEDED_POST = {
		...POST,
		plume_seo_status: {
			meta_title: { status: 'filled', value: LONG_TITLE },
			og_description: { status: 'filled', value: 'Short' },
		},
	};

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		act( () => {
			root.render(
				<SeoWorkArea
					post={ SEEDED_POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	// React tracks a field's value, so a plain assignment would be ignored.
	const typeInto = ( el, value ) => {
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		act( () => {
			setter.call( el, value );
			el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
	};

	it( 'renders every field as a wrapping textarea', () => {
		for ( const id of [
			'seo-meta-title',
			'seo-og-desc',
			'seo-excerpt',
			'seo-alt-text',
		] ) {
			expect( container.querySelector( `#${ id }` ).tagName ).toBe(
				'TEXTAREA'
			);
		}
	} );

	it( 'keeps single-line fields on one line', () => {
		const title = container.querySelector( '#seo-meta-title' );
		typeInto( title, 'Line one\nline two\r\nthree' );
		expect( title.value ).toBe( 'Line one line two three' );

		const enter = new KeyboardEvent( 'keydown', {
			key: 'Enter',
			bubbles: true,
			cancelable: true,
		} );
		act( () => {
			title.dispatchEvent( enter );
		} );
		expect( enter.defaultPrevented ).toBe( true );
	} );

	it( 'still allows line breaks in the excerpt', () => {
		const excerpt = container.querySelector( '#seo-excerpt' );
		typeInto( excerpt, 'One\nTwo' );
		expect( excerpt.value ).toBe( 'One\nTwo' );
	} );

	it( 'flags a count past the recommended length', () => {
		const counts = container.querySelectorAll( '.plume-char-count' );
		expect( counts[ 0 ].textContent ).toBe( '61 / 60' );
		expect( counts[ 0 ].classList.contains( 'is-over' ) ).toBe( true );
		expect( counts[ 1 ].classList.contains( 'is-over' ) ).toBe( false );
	} );
} );
