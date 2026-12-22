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
		apiFetch.mockResolvedValue( { updated: [ 'meta_title' ], skipped: {} } );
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

describe( 'SeoWorkArea: server reply after Apply all', () => {
	let container;
	let root;

	const SEEDED_POST = {
		...POST,
		plume_seo_status: {
			meta_title: { status: 'filled', value: 'Old title' },
			og_description: { status: 'empty', value: '' },
			excerpt: { status: 'filled', value: 'Old excerpt' },
			alt_text: { status: 'empty', value: '' },
		},
	};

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

	const findButton = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( text )
		);

	const render = async ( props ) => {
		await act( async () => {
			root.render(
				<SeoWorkArea
					post={ SEEDED_POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
					{ ...props }
				/>
			);
		} );
	};

	const clickApply = async () => {
		await act( async () => {
			findButton( 'Apply all' ).click();
		} );
	};

	it( 'keeps the previous status of fields the server did not update', async () => {
		apiFetch.mockResolvedValue( {
			updated: [ 'meta_title' ],
			skipped: {},
		} );
		const onUpdate = jest.fn();
		await render( { onUpdate } );
		// An edit the server did not save must not show as saved.
		const excerpt = container.querySelector( '#seo-excerpt' );
		act( () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set.call( excerpt, 'Edited excerpt' );
			excerpt.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await clickApply();

		expect( onUpdate ).toHaveBeenCalledWith( {
			id: POST.id,
			plume_seo_status: {
				meta_title: { status: 'filled', value: 'Old title' },
				og_description: { status: 'empty', value: '' },
				excerpt: { status: 'filled', value: 'Old excerpt' },
				alt_text: { status: 'empty', value: '' },
			},
		} );
	} );

	it( 'marks only the fields in `updated` as filled with the sent value', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				meta_title: 'New title',
				og_description: 'New description',
				excerpt: 'New excerpt',
				alt_text: 'A heron in water',
				alt_text_source: 'image',
				has_featured_image: true,
			} )
			.mockResolvedValueOnce( {
				updated: [ 'meta_title', 'og_description' ],
				skipped: { alt_text: 'cannot_edit_image' },
			} );
		const onUpdate = jest.fn();
		await render( { onUpdate } );
		await act( async () => {
			findButton( 'Generate SEO' ).click();
		} );
		await act( async () => {
			findButton( 'Yes, replace' ).click();
		} );
		await clickApply();

		const status = onUpdate.mock.calls[ 0 ][ 0 ].plume_seo_status;
		expect( status.meta_title ).toEqual( {
			status: 'filled',
			value: 'New title',
		} );
		expect( status.og_description ).toEqual( {
			status: 'filled',
			value: 'New description',
		} );
		expect( status.excerpt ).toEqual( {
			status: 'filled',
			value: 'Old excerpt',
		} );
		expect( status.alt_text ).toEqual( { status: 'empty', value: '' } );
	} );

	it( 'sends the generated alt text in the request body', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				meta_title: 'New title',
				og_description: '',
				excerpt: '',
				alt_text: 'A heron in water',
			} )
			.mockResolvedValueOnce( { updated: [ 'alt_text' ], skipped: {} } );
		await render();
		await act( async () => {
			findButton( 'Generate SEO' ).click();
		} );
		await act( async () => {
			findButton( 'Yes, replace' ).click();
		} );
		await clickApply();

		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.alt_text ).toBe(
			'A heron in water'
		);
	} );

	it( 'shows why the alt text was not saved and keeps the work area open', async () => {
		apiFetch.mockResolvedValue( {
			updated: [ 'meta_title' ],
			skipped: { alt_text: 'cannot_edit_image' },
		} );
		const onUpdate = jest.fn();
		const onDone = jest.fn();
		const onClose = jest.fn();
		await render( { onUpdate, onDone, onClose } );
		await clickApply();

		expect( onUpdate ).toHaveBeenCalledTimes( 1 );
		expect( onDone ).not.toHaveBeenCalled();
		expect( onClose ).not.toHaveBeenCalled();
		expect(
			container.querySelector( '.plume-work-warning' ).textContent
		).toBe(
			'Alt text not saved: you do not have permission to edit this image.'
		);
	} );

	it.each( [
		[
			'image_missing',
			'Alt text not saved: the featured image could not be found.',
		],
		[
			'save_failed',
			'Alt text not saved: WordPress did not keep the change. Another plugin may be changing it.',
		],
		[ 'something_new', 'Alt text not saved.' ],
	] )( 'shows the message for the %s reason', async ( code, message ) => {
		apiFetch.mockResolvedValue( {
			updated: [],
			skipped: { alt_text: code },
		} );
		await render();
		await clickApply();

		expect(
			container.querySelector( '.plume-work-warning' ).textContent
		).toBe( message );
	} );

	it.each( [
		[
			'meta_title',
			'Meta title not saved: you do not have permission to edit this field.',
		],
		[
			'og_description',
			'OG description not saved: you do not have permission to edit this field.',
		],
	] )( 'says that %s was refused', async ( field, message ) => {
		apiFetch.mockResolvedValue( {
			updated: [],
			skipped: { [ field ]: 'cannot_edit_field' },
		} );
		const onDone = jest.fn();
		await render( { onDone } );
		await clickApply();

		expect( onDone ).not.toHaveBeenCalled();
		expect(
			container.querySelector( '.plume-work-warning' ).textContent
		).toBe( message );
	} );

	it( 'shows a plain message for a reason code this screen does not know', async () => {
		apiFetch.mockResolvedValue( {
			updated: [ 'meta_title' ],
			skipped: { alt_text: 'future_code' },
		} );
		const onDone = jest.fn();
		await render( { onDone } );
		await clickApply();

		expect( onDone ).not.toHaveBeenCalled();
		expect(
			container.querySelector( '.plume-work-warning' ).textContent
		).toBe( 'Alt text not saved.' );
	} );

	it( 'keeps the live region in the page before Apply so it is announced', async () => {
		apiFetch.mockResolvedValue( {
			updated: [],
			skipped: { alt_text: 'image_missing' },
		} );
		await render();

		const region = container.querySelector( '.plume-work-warning' );
		expect( region ).not.toBeNull();
		expect( region.getAttribute( 'role' ) ).toBe( 'status' );
		expect( region.getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( region.textContent ).toBe( '' );

		await clickApply();

		expect( container.querySelector( '.plume-work-warning' ) ).toBe( region );
		expect( region.textContent ).not.toBe( '' );
	} );

	it( 'treats an empty `skipped` array (old reply shape) as nothing skipped', async () => {
		apiFetch.mockResolvedValue( { updated: [ 'meta_title' ], skipped: [] } );
		const onDone = jest.fn();
		await render( { onDone } );
		await clickApply();

		expect( onDone ).toHaveBeenCalledTimes( 1 );
		expect(
			container.querySelector( '.plume-work-warning' ).textContent
		).toBe( '' );
	} );
} );

describe( 'SeoWorkArea: note when the alt text is not from the image', () => {
	let container;
	let root;

	const NOTE =
		'Suggested from the post, not the image. Check it matches the picture.';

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

	const generate = async ( reply ) => {
		apiFetch.mockResolvedValue( {
			meta_title: 'Title',
			og_description: 'Description',
			excerpt: 'Excerpt',
			alt_text: 'A guess from the post',
			...reply,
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
		await act( async () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( b ) => b.textContent.includes( 'Generate SEO' ) )
				.click();
		} );
	};

	const hint = () => container.querySelector( '.plume-field-hint' );

	it( 'shows the note for a featured image when the alt text came from the post', async () => {
		await generate( {
			alt_text_source: 'post',
			has_featured_image: true,
		} );

		expect( hint().textContent ).toBe( NOTE );
		expect(
			container
				.querySelector( '#seo-alt-text' )
				.getAttribute( 'aria-describedby' )
		).toBe( hint().id );
		expect( hint().id ).toBe( 'seo-alt-text-hint' );
	} );

	it( 'hides the note when the alt text came from the image', async () => {
		await generate( {
			alt_text_source: 'image',
			has_featured_image: true,
		} );

		expect( hint() ).toBeNull();
	} );

	it( 'hides the note when the post has no featured image', async () => {
		await generate( {
			alt_text_source: 'post',
			has_featured_image: false,
		} );

		expect( hint() ).toBeNull();
	} );

	it( 'hides the note once the user rewrites the alt text', async () => {
		await generate( {
			alt_text_source: 'post',
			has_featured_image: true,
		} );
		const alt = container.querySelector( '#seo-alt-text' );
		act( () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set.call( alt, 'A heron I photographed' );
			alt.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		expect( hint() ).toBeNull();
		expect( alt.hasAttribute( 'aria-describedby' ) ).toBe( false );
	} );

	it( 'gives the other fields no aria-describedby', async () => {
		await generate( {
			alt_text_source: 'post',
			has_featured_image: true,
		} );

		for ( const id of [ 'seo-meta-title', 'seo-og-desc', 'seo-excerpt' ] ) {
			expect(
				container
					.querySelector( `#${ id }` )
					.hasAttribute( 'aria-describedby' )
			).toBe( false );
		}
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

describe( 'SeoWorkArea: Before / After preview', () => {
	let container;
	let root;

	// Saved on the site before any generation. og_description and alt_text are
	// empty on purpose: an empty original gets no Before row.
	const SAVED = {
		meta_title: { status: 'filled', value: 'Old title' },
		og_description: { status: 'missing', value: '' },
		excerpt: { status: 'filled', value: 'Old excerpt' },
		alt_text: { status: 'missing', value: '' },
	};
	const SEEDED = { ...POST, plume_seo_status: SAVED };

	const GENERATED = {
		meta_title: 'New title',
		og_description: 'New description',
		excerpt: 'New excerpt',
		alt_text: 'New alt text',
		alt_text_source: 'image',
		has_featured_image: true,
	};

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

	const findButton = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( text )
		);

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

	const render = async ( post = SEEDED, props = {} ) => {
		await act( async () => {
			root.render(
				<SeoWorkArea
					post={ post }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
					{ ...props }
				/>
			);
		} );
	};

	// A seeded post already has values, so Generate asks to replace them first.
	const generate = async () => {
		await act( async () => {
			findButton( 'Generate SEO' ).click();
		} );
		const yes = findButton( 'Yes, replace' );
		if ( yes ) {
			await act( async () => {
				yes.click();
			} );
		}
	};

	const before = ( id ) =>
		container.querySelector( `#${ id }` )
			.closest( '.plume-field' )
			.querySelector( '.plume-field-before' );
	const afterTag = ( id ) =>
		container.querySelector( `#${ id }` )
			.closest( '.plume-field' )
			.querySelector( '.plume-field-tag--after' );

	it( 'shows the saved value as Before above the new suggestion', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();

		const row = before( 'seo-meta-title' );
		const textarea = container.querySelector( '#seo-meta-title' );
		expect( row.textContent ).toContain( 'Old title' );
		expect( textarea.value ).toBe( 'New title' );
		// eslint-disable-next-line no-bitwise
		expect(
			row.compareDocumentPosition( textarea ) &
				Node.DOCUMENT_POSITION_FOLLOWING
		).toBeTruthy();
		expect( row.textContent ).toContain( 'Before' );
		expect( afterTag( 'seo-meta-title' ).textContent ).toBe( 'After' );
		expect( before( 'seo-excerpt' ).textContent ).toContain( 'Old excerpt' );
	} );

	it( 'shows no Before row or After tag for a field that was empty', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();

		for ( const id of [ 'seo-og-desc', 'seo-alt-text' ] ) {
			expect( before( id ) ).toBeNull();
			expect( afterTag( id ) ).toBeNull();
		}
	} );

	it( 'shows no Before row before anything is generated', async () => {
		await render();

		expect( container.querySelector( '.plume-field-before' ) ).toBeNull();
		expect( container.querySelector( '.plume-field-tag' ) ).toBeNull();
		expect( container.querySelector( '#seo-meta-title' ).value ).toBe(
			'Old title'
		);
	} );

	it( 'shows no Before row after a failed generation', async () => {
		apiFetch.mockRejectedValue( { message: 'Network error.' } );
		await render();
		await generate();

		expect( container.querySelector( '.plume-work-error' ) ).not.toBeNull();
		expect( container.querySelector( '.plume-field-before' ) ).toBeNull();
	} );

	it( 'hides the Before row when the suggestion matches the saved value', async () => {
		apiFetch.mockResolvedValue( { ...GENERATED, meta_title: 'Old title' } );
		await render();
		await generate();

		expect( before( 'seo-meta-title' ) ).toBeNull();
		expect( afterTag( 'seo-meta-title' ) ).toBeNull();
		expect( before( 'seo-excerpt' ) ).not.toBeNull();
	} );

	it( 'keeps the saved value as Before when the user edited the field first', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		typeInto( container.querySelector( '#seo-meta-title' ), 'My own edit' );
		await generate();

		expect( before( 'seo-meta-title' ).textContent ).toContain( 'Old title' );
		expect( before( 'seo-meta-title' ).textContent ).not.toContain(
			'My own edit'
		);
	} );

	it( 'keeps the saved value as Before when generating twice', async () => {
		apiFetch.mockResolvedValueOnce( GENERATED );
		apiFetch.mockResolvedValueOnce( {
			...GENERATED,
			meta_title: 'Second title',
		} );
		await render();
		await generate();
		await generate();

		expect( container.querySelector( '#seo-meta-title' ).value ).toBe(
			'Second title'
		);
		expect( before( 'seo-meta-title' ).textContent ).toContain( 'Old title' );
		expect( before( 'seo-meta-title' ).textContent ).not.toContain(
			'New title'
		);
	} );

	it( 'does not change the Before text when the After text is edited', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();
		typeInto( container.querySelector( '#seo-meta-title' ), 'Edited after' );

		expect( before( 'seo-meta-title' ).textContent ).toContain( 'Old title' );
		expect( before( 'seo-meta-title' ).textContent ).not.toContain(
			'Edited after'
		);
	} );

	it( 'hides the Before row when the user edits After to match the saved value', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();

		// Deliberate: matches the same condition as Apply saving — the Before / After
		// comparison is against the saved value, not the original generation.
		typeInto( container.querySelector( '#seo-meta-title' ), 'Old title' );

		expect( before( 'seo-meta-title' ) ).toBeNull();
	} );

	it( 'shows a saved value that contains markup as plain text', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render( {
			...POST,
			plume_seo_status: {
				...SAVED,
				meta_title: { status: 'filled', value: '<b>x</b> & more' },
			},
		} );
		await generate();

		const row = before( 'seo-meta-title' );
		expect( row.querySelector( 'b' ) ).toBeNull();
		expect( row.textContent ).toContain( '<b>x</b> & more' );
	} );

	it( 'adds the Before text to the description of the field, ahead of the alt text note', async () => {
		apiFetch.mockResolvedValue( {
			...GENERATED,
			alt_text_source: 'post',
		} );
		await render( {
			...POST,
			plume_seo_status: {
				...SAVED,
				alt_text: { status: 'filled', value: 'Old alt text' },
			},
		} );
		await generate();

		const title = container.querySelector( '#seo-meta-title' );
		expect( title.getAttribute( 'aria-describedby' ) ).toBe(
			'seo-meta-title-before'
		);
		expect(
			container.querySelector( '#seo-meta-title-before' ).textContent
		).toContain( 'Old title' );
		expect(
			container
				.querySelector( '#seo-alt-text' )
				.getAttribute( 'aria-describedby' )
		).toBe( 'seo-alt-text-before seo-alt-text-hint' );
		// A field with no Before row and no hint has no description at all.
		expect(
			container
				.querySelector( '#seo-og-desc' )
				.hasAttribute( 'aria-describedby' )
		).toBe( false );
	} );

	it( 'keeps the field label as its name, without the Before text', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();

		const label = container.querySelector( 'label[for="seo-meta-title"]' );
		expect( label.textContent ).not.toContain( 'Before' );
		expect( label.textContent ).not.toContain( 'After' );
	} );

	it( 'starts a different post without a preview', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();
		expect( before( 'seo-meta-title' ) ).not.toBeNull();

		await render( { ...SEEDED, id: 8 } );

		expect( container.querySelector( '.plume-field-before' ) ).toBeNull();
	} );

	it( 'drops the Before row for a saved field while the work area stays open', async () => {
		apiFetch.mockResolvedValueOnce( GENERATED );
		apiFetch.mockResolvedValueOnce( {
			updated: [ 'meta_title' ],
			skipped: { alt_text: 'cannot_edit_image' },
		} );
		const onClose = jest.fn();

		// Merges patches into the post like PostListTable's handlePostUpdate.
		const Host = () => {
			const [ post, setPost ] = React.useState( SEEDED );
			return (
				<SeoWorkArea
					post={ post }
					onClose={ onClose }
					onUpdate={ ( patch ) =>
						setPost( ( p ) => ( { ...p, ...patch } ) )
					}
				/>
			);
		};
		await act( async () => {
			root.render( <Host /> );
		} );
		await generate();
		expect( before( 'seo-meta-title' ) ).not.toBeNull();

		await act( async () => {
			findButton( 'Apply all' ).click();
		} );

		expect( before( 'seo-meta-title' ) ).toBeNull();
		// The excerpt was not reported as saved, so it keeps its Before row.
		expect( before( 'seo-excerpt' ) ).not.toBeNull();
		expect( container.querySelector( '.plume-work-area' ) ).not.toBeNull();
		expect( onClose ).not.toHaveBeenCalled();
	} );
} );
