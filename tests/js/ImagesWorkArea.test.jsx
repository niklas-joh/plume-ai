/**
 * Unit tests for ImagesWorkArea's out-of-credits handling.
 *
 * @see src/images/ImagesWorkArea.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import mountRoot from './helpers/mountRoot';

// ImagesWorkArea reads plumeData once, when the module loads, so it is set before
// the module is required (an import would be hoisted above this assignment).
global.window.plumeData = {
	nonce: 'test-nonce',
	restUrl: 'http://example.test/wp-json/plume/v1',
	websiteUrl: 'https://wpaimind.com',
	settingsUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings',
};
const ImagesWorkArea = require( '../../src/images/ImagesWorkArea' ).default;
const { ImageLookContext } = require( '../../src/images/lookContext' );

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

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	const errorText = () =>
		container.querySelector( '[data-status="error"]' ).textContent;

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

		const textarea = container.querySelector( 'textarea' );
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

		const textarea = container.querySelector( 'textarea' );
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
		expect( errorText() ).toBe( 'Network error.' );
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

		const textarea = container.querySelector( 'textarea' );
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

		expect( errorText() ).toBe( 'All image generation requests failed.' );
	} );

	/** Types a prompt and presses Generate, as the person would. */
	const generate = async () => {
		await act( async () => {
			root.render(
				<ImagesWorkArea
					post={ POST }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );
		const textarea = container.querySelector( 'textarea' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( textarea, 'A sunset over mountains' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		const button = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( b ) => b.textContent.includes( 'Generate' ) );
		await act( async () => {
			button.click();
		} );
	};

	it( 'shows the minutes left for the hourly image limit, not the out-of-credits notice', async () => {
		// Exactly the body the server sends: apiFetch rejects with the body only, so
		// there is no top-level `status` for isOutOfCreditsError() to read.
		apiFetch.mockRejectedValue( {
			error: 'You have reached your hourly limit for AI images. Please try again later.',
			message:
				'You have reached your hourly limit for AI images. Please try again later.',
			code: 'ai_client_images_throttled',
			retry_after: 1380,
		} );

		await generate();

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).toBeNull();
		expect( errorText() ).toBe(
			'You have reached the hourly limit for AI images. This does not use your Plume credits. You can make more images in about 23 minutes.'
		);
	} );

	it( 'shows the server note about the image shape beside the images', async () => {
		apiFetch.mockResolvedValue( {
			images: [
				{
					draft_id: 'a'.repeat( 32 ),
					url: 'http://example.test/a.png',
				},
			],
			notice: 'The AI provider connected in WordPress chooses its own image shape, so this image may not be 16:9.',
		} );

		await generate();

		expect(
			container.querySelector( '[data-status="info"]' ).textContent
		).toBe(
			'The AI provider connected in WordPress chooses its own image shape, so this image may not be 16:9.'
		);
	} );
} );

const DRAFT_A = 'a'.repeat( 32 );
const DRAFT_B = 'b'.repeat( 32 );

describe( 'ImagesWorkArea — drafts and "Set as featured image"', () => {
	let container;
	let root;
	let nextDraft;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		nextDraft = [ DRAFT_A, DRAFT_B ];
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/images/generate' ) ) {
				const id = nextDraft.shift();
				return Promise.resolve( {
					images: [
						{
							draft_id: id,
							url: `http://example.test/${ id }.png`,
						},
					],
				} );
			}
			if ( path.endsWith( '/images/apply' ) ) {
				return Promise.resolve( {
					attachment_id: 42,
					url: 'http://example.test/lake.png',
					thumbnail_url: 'http://example.test/lake-150.png',
					alt_text: 'A calm lake',
				} );
			}
			if ( path.endsWith( '/images/prompt' ) ) {
				return Promise.resolve( {
					prompt: 'A cabin by a lake at sunrise.',
					alt_text: 'Cabin by a lake',
				} );
			}
			return Promise.resolve( {} );
		} );
	} );

	const buttonByText = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( text )
		);
	const choices = () => container.querySelectorAll( 'input[type="radio"]' );
	const callsTo = ( path ) =>
		apiFetch.mock.calls
			.map( ( [ arg ] ) => arg )
			.filter( ( arg ) => arg.path.endsWith( path ) );

	const render = async ( props, post = POST ) => {
		await act( async () => {
			root.render( <ImagesWorkArea post={ post } { ...props } /> );
		} );
	};

	const generate = async () => {
		const textarea = container.querySelector( 'textarea' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( textarea, 'A sunset over mountains' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await act( async () => {
			buttonByText( 'Generate' ).click();
		} );
	};

	it( 'generates each image in its own parallel request sharing one turn_id', async () => {
		await render( { onClose: jest.fn(), onUpdate: jest.fn() } );
		await generate();

		const calls = callsTo( '/images/generate' );
		expect( calls ).toHaveLength( 2 );
		expect( calls[ 0 ].data ).toEqual(
			expect.objectContaining( {
				count: 1,
				post_id: 5,
				prompt: 'A sunset over mountains',
			} )
		);
		expect( calls[ 0 ].data.turn_id ).toBe( calls[ 1 ].data.turn_id );
		expect( choices() ).toHaveLength( 2 );
	} );

	it( 'offers each draft as a named choice, with its full size link outside it', async () => {
		await render( { onClose: jest.fn(), onUpdate: jest.fn() } );
		await generate();

		const labels = Array.from( choices() ).map( ( radio ) =>
			radio
				.closest( 'label' )
				.querySelector( 'img' )
				.getAttribute( 'alt' )
		);
		expect( labels ).toEqual( [ 'Image 1', 'Image 2' ] );
		expect(
			buttonByText( 'Set as featured image' ).getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );

		const link = container.querySelector( `a[href$="${ DRAFT_B }.png"]` );
		expect( link.textContent ).toBe( 'View full size' );
		expect( link.closest( 'label' ) ).toBeNull();
		await act( async () => {
			link.click();
		} );
		expect(
			Array.from( choices() ).some( ( radio ) => radio.checked )
		).toBe( false );
	} );

	it( 'keeps one primary button: Generate, then "Set as featured image"', async () => {
		await render( { onClose: jest.fn(), onUpdate: jest.fn() } );
		const primaries = () =>
			Array.from(
				container.querySelectorAll( '[data-variant="primary"]' )
			).map( ( button ) => button.textContent );

		expect( primaries() ).toEqual( [ 'Generate' ] );
		await generate();
		expect( primaries() ).toEqual( [ 'Set as featured image' ] );
	} );

	it( 'shows one tile for each image on its way', async () => {
		apiFetch.mockImplementation( () => new Promise( () => {} ) );
		await render( { onClose: jest.fn(), onUpdate: jest.fn() } );
		await generate();

		const tiles = container.querySelectorAll( '.plume-image-pending' );
		expect( Array.from( tiles ).map( ( t ) => t.textContent ) ).toEqual( [
			'Generating image…',
			'Generating image…',
		] );
	} );

	it( 'says why when part of a batch meets the hourly limit', async () => {
		let refused = false;
		apiFetch.mockImplementation( () => {
			if ( ! refused ) {
				refused = true;
				return Promise.reject( {
					code: 'ai_client_images_throttled',
					scope: 'site',
					retry_after: 120,
				} );
			}
			return Promise.resolve( {
				images: [
					{ draft_id: DRAFT_B, url: 'http://example.test/b.png' },
				],
			} );
		} );
		await render( { onClose: jest.fn(), onUpdate: jest.fn() } );
		await generate();

		const text = container.querySelector(
			'[data-status="warning"]'
		).textContent;
		expect( text ).toContain( '1 of 2 images failed to generate.' );
		expect( text ).toContain( 'This site has reached its hourly limit' );
		expect( text ).toContain( 'in about 2 minutes.' );
	} );

	it( 'warns when one image fails, and the warning can be dismissed', async () => {
		let failed = false;
		apiFetch.mockImplementation( () => {
			if ( ! failed ) {
				failed = true;
				return Promise.reject( { message: 'No.' } );
			}
			return Promise.resolve( {
				images: [
					{ draft_id: DRAFT_B, url: 'http://example.test/b.png' },
				],
			} );
		} );
		await render( { onClose: jest.fn(), onUpdate: jest.fn() } );
		await generate();

		const warning = () =>
			container.querySelector( '[data-status="warning"]' );
		expect( warning().textContent ).toBe(
			'1 of 2 images failed to generate.'
		);
		expect( choices() ).toHaveLength( 1 );

		await act( async () => {
			warning().querySelector( 'button[aria-label="Close"]' ).click();
		} );
		expect( warning() ).toBeNull();
	} );

	it( '"Write from post" fills the prompt and the alt text', async () => {
		await render( { onClose: jest.fn(), onUpdate: jest.fn() } );

		await act( async () => {
			buttonByText( 'Write from post' ).click();
		} );

		expect( callsTo( '/images/prompt' )[ 0 ].data ).toEqual(
			expect.objectContaining( { post_id: 5, source: 'post' } )
		);
		expect( container.querySelector( 'textarea' ).value ).toBe(
			'A cabin by a lake at sunrise.'
		);
		expect( buttonByText( 'Use alt text' ) ).toBeUndefined();
	} );

	it( 'offers "Use alt text" when the post has an alt brief', async () => {
		await render(
			{ onClose: jest.fn(), onUpdate: jest.fn() },
			{ ...POST, plume_has_alt_brief: true }
		);

		await act( async () => {
			buttonByText( 'Use alt text' ).click();
		} );

		expect( callsTo( '/images/prompt' )[ 0 ].data.source ).toBe( 'alt' );
	} );

	it( 'applies the chosen draft with its alt text and discards the other one', async () => {
		const calls = [];
		const onClose = jest.fn();
		await render( {
			onClose,
			onUpdate: ( patch ) =>
				calls.push( [ 'update', patch.featured_media ] ),
			onDone: () => calls.push( 'done' ),
		} );
		await generate();
		await act( async () => {
			choices()[ 0 ].click();
		} );
		const alt = container.querySelector( 'input[aria-label="Alt text"]' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( alt, 'A calm lake' );
			alt.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await act( async () => {
			buttonByText( 'Set as featured image' ).click();
		} );

		expect( callsTo( '/images/apply' )[ 0 ].data ).toEqual( {
			post_id: 5,
			draft_id: DRAFT_A,
			alt_text: 'A calm lake',
			discard: [ DRAFT_B ],
		} );
		expect( calls ).toEqual( [ [ 'update', 42 ], 'done' ] );
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'falls back to onClose without onDone', async () => {
		const onClose = jest.fn();
		await render( { onClose, onUpdate: jest.fn() } );
		await generate();
		await act( async () => {
			choices()[ 0 ].click();
		} );
		await act( async () => {
			buttonByText( 'Set as featured image' ).click();
		} );

		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'Discard deletes all drafts and closes', async () => {
		const onClose = jest.fn();
		await render( { onClose, onUpdate: jest.fn() } );
		await generate();

		await act( async () => {
			buttonByText( 'Discard' ).click();
		} );

		expect(
			callsTo( '/images/discard' )[ 0 ].data.draft_ids.sort()
		).toEqual( [ DRAFT_A, DRAFT_B ] );
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );
} );

const LOOK_PRESETS = [
	{ slug: 'editorial', label: 'Editorial illustration' },
	{ slug: 'photo', label: 'Photo' },
];

describe( 'ImagesWorkArea studio layout', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/images/generate' ) ) {
				return Promise.resolve( {
					images: [
						{
							draft_id: 'c'.repeat( 32 ),
							url: 'http://example.test/c.png',
						},
					],
				} );
			}
			return Promise.resolve( {} );
		} );
	} );

	afterEach( () => {
		delete window.plumeData.promptMaxLength;
	} );

	const render = async ( preset = 'editorial' ) => {
		await act( async () => {
			root.render(
				<ImageLookContext.Provider
					value={ {
						look: { preset, use_palette: true },
						presets: LOOK_PRESETS,
					} }
				>
					<ImagesWorkArea
						post={ POST }
						onClose={ jest.fn() }
						onUpdate={ jest.fn() }
					/>
				</ImageLookContext.Provider>
			);
		} );
	};

	const type = async ( text ) => {
		const textarea = container.querySelector( 'textarea' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( textarea, text );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
	};

	const buttonByText = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( text )
		);

	it( 'names the Look in use', async () => {
		await render();
		expect( container.textContent ).toContain(
			'Look: Editorial illustration'
		);
	} );

	it( 'says Look: None when no Look is set', async () => {
		await render( '' );
		expect( container.textContent ).toContain( 'Look: None' );
	} );

	it( 'labels the prompt box', async () => {
		await render();
		const textarea = container.querySelector( 'textarea' );
		const label = container.querySelector(
			`label[for="${ textarea.id }"]`
		);
		expect( label.textContent ).toBe( 'What should the image show?' );
	} );

	const generateCalls = () =>
		apiFetch.mock.calls
			.map( ( [ arg ] ) => arg )
			.filter( ( arg ) => arg.path.endsWith( '/images/generate' ) );

	const pick = async ( label, value ) => {
		const select = container.querySelector(
			`select[aria-label="${ label }"]`
		);
		await act( async () => {
			select.value = value;
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	};

	it( 'asks for two 16:9 images unless told otherwise', async () => {
		await render();
		await type( 'A sunset over mountains' );
		await act( async () => {
			buttonByText( 'Generate' ).click();
		} );

		expect( generateCalls().map( ( c ) => c.data.aspect_ratio ) ).toEqual( [
			'16:9',
			'16:9',
		] );
	} );

	it( 'asks for the shape and number chosen', async () => {
		await render();
		await pick( 'Number of images', '3' );
		await pick( 'Shape', '1:1' );
		await type( 'A sunset over mountains' );
		await act( async () => {
			buttonByText( 'Generate' ).click();
		} );

		expect( generateCalls().map( ( c ) => c.data.aspect_ratio ) ).toEqual( [
			'1:1',
			'1:1',
			'1:1',
		] );
	} );

	it( 'explains that nothing is saved until an image is chosen', async () => {
		await render();
		expect( container.textContent ).toContain(
			'Nothing is added to your media library until you choose an image.'
		);
	} );

	it( 'no longer carries the Edit post link', async () => {
		await render();
		expect( container.textContent ).not.toContain( 'Edit post' );
	} );

	it( 'caps the prompt at plumeData.promptMaxLength', async () => {
		window.plumeData.promptMaxLength = 3400;
		await render();
		expect( container.querySelector( 'textarea' ).maxLength ).toBe( 3400 );
	} );

	it( 'leaves the prompt uncapped when the server sends no limit', async () => {
		await render();
		expect( container.querySelector( 'textarea' ).maxLength ).toBe( -1 );
	} );

	it( 'shows no prices', async () => {
		await render();
		expect( container.textContent ).not.toMatch(
			/[$€£]|\bprice\b|\bcost\b/i
		);
	} );

	it( 'previews the selected draft', async () => {
		window.plumeData.imageSizes = [
			{
				name: 'thumbnail',
				width: 150,
				height: 150,
				position: [ 'center', 'center' ],
			},
		];
		let drafts = [ 'c', 'd' ];
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/images/generate' ) ) {
				const id = drafts.shift();
				return Promise.resolve( {
					images: [
						{
							draft_id: id.repeat( 32 ),
							url: `http://example.test/${ id }.png`,
						},
					],
				} );
			}
			return Promise.resolve( {} );
		} );
		await render();
		expect( container.querySelector( '.plume-image-previews' ) ).toBeNull();

		await type( 'A sunset over mountains' );
		await act( async () => {
			buttonByText( 'Generate' ).click();
		} );
		await act( async () => {
			container.querySelectorAll( 'input[type="radio"]' )[ 1 ].click();
		} );

		const imgs = container.querySelectorAll( '.plume-image-previews img' );
		expect( imgs.length ).toBeGreaterThan( 0 );
		imgs.forEach( ( img ) => {
			expect( img.getAttribute( 'src' ) ).toMatch( /d\.png$/ );
		} );
		expect(
			container.querySelectorAll( '.plume-preview-crop' )
		).toHaveLength( 1 );
		drafts = [];
		delete window.plumeData.imageSizes;
	} );
} );
