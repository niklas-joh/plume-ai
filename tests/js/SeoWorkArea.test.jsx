/**
 * Unit tests for SeoWorkArea's out-of-credits handling.
 *
 * @see src/seo/SeoWorkArea.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import SeoWorkArea from '../../src/seo/SeoWorkArea';
import mountRoot from './helpers/mountRoot';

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

// The textarea a visible label names.
const field = ( label ) =>
	document.getElementById(
		Array.from( document.querySelectorAll( 'label' ) ).find(
			( l ) => l.textContent === label
		).htmlFor
	);

// What a screen reader reads after the field's name.
const description = ( label ) => {
	const id = field( label ).getAttribute( 'aria-describedby' );
	return id ? document.getElementById( id ).textContent : '';
};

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

describe( 'SeoWorkArea — out-of-credits handling', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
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
		expect( container.querySelector( '[data-status="error"]' ).textContent ).toBe(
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

		expect( container.querySelector( '[data-status="error"]' ).textContent ).toBe(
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

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { updated: [ 'meta_title' ], skipped: {} } );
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

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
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
		typeInto( field( 'Excerpt' ), 'Edited excerpt' );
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
			findButton( 'Write new' ).click();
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
			findButton( 'Write new' ).click();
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
			container.querySelector( '.plume-seo-not-saved' ).textContent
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
			container.querySelector( '.plume-seo-not-saved' ).textContent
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
			container.querySelector( '.plume-seo-not-saved' ).textContent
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
			container.querySelector( '.plume-seo-not-saved' ).textContent
		).toBe( 'Alt text not saved.' );
	} );

	it( 'keeps the live region in the page before Apply so it is announced', async () => {
		apiFetch.mockResolvedValue( {
			updated: [],
			skipped: { alt_text: 'image_missing' },
		} );
		await render();

		const region = container.querySelector( '.plume-seo-not-saved' );
		expect( region ).not.toBeNull();
		expect( region.getAttribute( 'role' ) ).toBe( 'status' );
		expect( region.getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( region.textContent ).toBe( '' );

		await clickApply();

		expect( container.querySelector( '.plume-seo-not-saved' ) ).toBe( region );
		expect( region.textContent ).not.toBe( '' );
	} );

	it( 'treats an empty `skipped` array (old reply shape) as nothing skipped', async () => {
		apiFetch.mockResolvedValue( { updated: [ 'meta_title' ], skipped: [] } );
		const onDone = jest.fn();
		await render( { onDone } );
		await clickApply();

		expect( onDone ).toHaveBeenCalledTimes( 1 );
		expect(
			container.querySelector( '.plume-seo-not-saved' ).textContent
		).toBe( '' );
	} );
} );

describe( 'SeoWorkArea: note when the alt text is not from the image', () => {
	let container;
	let root;

	const NOTE =
		'Suggested from the post, not the image. Check it matches the picture.';

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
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
		expect( description( 'Featured image alt text' ) ).toContain( NOTE );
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
		typeInto( field( 'Featured image alt text' ), 'A heron I photographed' );

		expect( hint() ).toBeNull();
		expect( description( 'Featured image alt text' ) ).toBe( '' );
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

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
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

	it( 'renders every field as a wrapping textarea', () => {
		for ( const label of [
			'Meta title',
			'OG description',
			'Excerpt',
			'Featured image alt text',
		] ) {
			expect( field( label ).tagName ).toBe( 'TEXTAREA' );
		}
	} );

	it( 'keeps single-line fields on one line', () => {
		const title = field( 'Meta title' );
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
		typeInto( field( 'Excerpt' ), 'One\nTwo' );
		expect( field( 'Excerpt' ).value ).toBe( 'One\nTwo' );
	} );

	it( 'says how long a field is, in words', () => {
		expect( description( 'OG description' ) ).toBe(
			'5 of 160 characters'
		);
		expect( description( 'Meta title' ) ).toBe(
			'61 characters. Search engines may cut it after 60.'
		);
		expect( description( 'Excerpt' ) ).toBe( '' );
	} );
} );

describe( 'SeoWorkArea: what is on the site, beside a new suggestion', () => {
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

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	const findButton = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( text )
		);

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
		const yes = findButton( 'Write new' );
		if ( yes ) {
			await act( async () => {
				yes.click();
			} );
		}
	};

	const before = ( label ) =>
		field( label ).parentElement.querySelector( '.plume-field-before' );

	it( 'shows the saved value under the new suggestion', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();

		expect( field( 'Meta title' ).value ).toBe( 'New title' );
		expect( before( 'Meta title' ).textContent ).toBe(
			'On your site now: Old title'
		);
		expect( before( 'Excerpt' ).textContent ).toContain( 'Old excerpt' );
	} );

	it( 'shows no saved value for a field that was empty', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();

		expect( before( 'OG description' ) ).toBeNull();
		expect( before( 'Featured image alt text' ) ).toBeNull();
	} );

	it( 'shows no Before row before anything is generated', async () => {
		await render();

		expect( container.querySelector( '.plume-field-before' ) ).toBeNull();
		expect( field( 'Meta title' ).value ).toBe(
			'Old title'
		);
	} );

	it( 'shows no Before row after a failed generation', async () => {
		apiFetch.mockRejectedValue( { message: 'Network error.' } );
		await render();
		await generate();

		expect( container.querySelector( '[data-status="error"]' ) ).not.toBeNull();
		expect( container.querySelector( '.plume-field-before' ) ).toBeNull();
	} );

	it( 'hides the Before row when the suggestion matches the saved value', async () => {
		apiFetch.mockResolvedValue( { ...GENERATED, meta_title: 'Old title' } );
		await render();
		await generate();

		expect( before( 'Meta title' ) ).toBeNull();
		expect( before( 'Excerpt' ) ).not.toBeNull();
	} );

	it( 'keeps the saved value as Before when the user edited the field first', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		typeInto( field( 'Meta title' ), 'My own edit' );
		await generate();

		expect( before( 'Meta title' ).textContent ).toContain( 'Old title' );
		expect( before( 'Meta title' ).textContent ).not.toContain(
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

		expect( field( 'Meta title' ).value ).toBe(
			'Second title'
		);
		expect( before( 'Meta title' ).textContent ).toContain( 'Old title' );
		expect( before( 'Meta title' ).textContent ).not.toContain(
			'New title'
		);
	} );

	it( 'does not change the Before text when the After text is edited', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();
		typeInto( field( 'Meta title' ), 'Edited after' );

		expect( before( 'Meta title' ).textContent ).toContain( 'Old title' );
		expect( before( 'Meta title' ).textContent ).not.toContain(
			'Edited after'
		);
	} );

	it( 'hides the Before row when the user edits After to match the saved value', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();

		// Deliberate: matches the same condition as Apply saving — the Before / After
		// comparison is against the saved value, not the original generation.
		typeInto( field( 'Meta title' ), 'Old title' );

		expect( before( 'Meta title' ) ).toBeNull();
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

		const row = before( 'Meta title' );
		expect( row.querySelector( 'b' ) ).toBeNull();
		expect( row.textContent ).toContain( '<b>x</b> & more' );
	} );

	it( 'reads the note and the saved value with the field', async () => {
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

		expect( description( 'Meta title' ) ).toContain(
			'On your site now: Old title'
		);
		const alt = description( 'Featured image alt text' );
		expect( alt ).toContain( 'On your site now: Old alt text' );
		expect( alt ).toContain( 'Suggested from the post' );
	} );

	it( 'starts a different post without a preview', async () => {
		apiFetch.mockResolvedValue( GENERATED );
		await render();
		await generate();
		expect( before( 'Meta title' ) ).not.toBeNull();

		// The list gives each post its own work area.
		await act( async () => {
			root.render(
				<SeoWorkArea
					key={ 8 }
					post={ { ...SEEDED, id: 8 } }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );

		expect( container.querySelector( '.plume-field-before' ) ).toBeNull();
	} );

	it( 'drops the Before row for a saved field while the work area stays open', async () => {
		apiFetch.mockResolvedValueOnce( GENERATED );
		apiFetch.mockResolvedValueOnce( {
			updated: [ 'meta_title' ],
			skipped: { alt_text: 'cannot_edit_image' },
		} );
		const onClose = jest.fn();

		// Merges patches into the post like the list's handlePostUpdate.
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
		expect( before( 'Meta title' ) ).not.toBeNull();

		await act( async () => {
			findButton( 'Apply all' ).click();
		} );

		expect( before( 'Meta title' ) ).toBeNull();
		// The excerpt was not reported as saved, so it keeps its Before row.
		expect( before( 'Excerpt' ) ).not.toBeNull();
		expect( container.querySelector( '.plume-work-area' ) ).not.toBeNull();
		expect( onClose ).not.toHaveBeenCalled();
	} );
} );

describe( 'SeoWorkArea: asking before writing over what is there', () => {
	let container;
	let root;

	const SEEDED = {
		...POST,
		plume_seo_status: {
			meta_title: { status: 'filled', value: 'Old title' },
		},
	};

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { meta_title: 'New title' } );
	} );

	const button = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent === text
		);
	const dialog = () => container.querySelector( '[role="dialog"]' );
	const click = ( text ) =>
		act( async () => {
			button( text ).click();
		} );
	const render = ( post ) =>
		act( async () => {
			root.render(
				<SeoWorkArea
					post={ post }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );

	it( 'asks once when values are saved, and sends nothing until "Write new"', async () => {
		await render( SEEDED );
		await click( 'Generate SEO' );

		expect( dialog().getAttribute( 'aria-label' ) ).toBe(
			'Write new suggestions?'
		);
		expect( apiFetch ).not.toHaveBeenCalled();

		await click( 'Write new' );

		expect( dialog() ).toBeNull();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( field( 'Meta title' ).value ).toBe( 'New title' );
	} );

	it( 'sends nothing on Cancel and keeps the fields', async () => {
		await render( SEEDED );
		await click( 'Generate SEO' );
		await click( 'Cancel' );

		expect( dialog() ).toBeNull();
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( field( 'Meta title' ).value ).toBe( 'Old title' );
	} );

	it( 'generates straight away when nothing is saved', async () => {
		await render( POST );
		await click( 'Generate SEO' );

		expect( dialog() ).toBeNull();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'leads with Generate until there is something to apply', async () => {
		const variant = ( text ) =>
			button( text ).getAttribute( 'data-variant' );
		await render( POST );

		expect( variant( 'Generate SEO' ) ).toBe( 'primary' );
		expect( variant( 'Apply all' ) ).toBe( 'secondary' );
		expect( button( 'Apply all' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);

		await click( 'Generate SEO' );

		expect( variant( 'Generate SEO' ) ).toBe( 'secondary' );
		expect( variant( 'Apply all' ) ).toBe( 'primary' );
		expect( button( 'Apply all' ).hasAttribute( 'aria-disabled' ) ).toBe(
			false
		);
	} );
} );
