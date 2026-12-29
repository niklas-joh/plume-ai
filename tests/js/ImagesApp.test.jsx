/**
 * Unit tests for ImagesApp — the AI Images admin screen root component.
 *
 * @see src/images/ImagesApp.jsx
 */
import React from 'react';
import { act } from 'react';
import ImagesApp from '../../src/images/ImagesApp';
import attachFeaturedMedia from '../../src/images/attachFeaturedMedia';
import mountRoot from './helpers/mountRoot';

// Props of the last PostList render (`mock` prefix: allowed in jest.mock).
let mockListProps = null;
jest.mock( '../../src/shared/PostList', () => ( props ) => {
	mockListProps = props;
	return <div data-testid="post-list-table" />;
} );

beforeAll( () => {
	global.window.plumeData = {
		isPaid: false,
		websiteUrl: 'https://wpaimind.com',
	};
} );

afterAll( () => {
	delete global.window.plumeData;
} );

describe( 'ImagesApp', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	it( 'renders the page header unconditionally regardless of isPaid', async () => {
		await act( async () => {
			root.render( <ImagesApp /> );
		} );

		expect(
			container.querySelector( '.plume-page-header' )
		).not.toBeNull();
		expect(
			container.querySelector( '[data-testid="post-list-table"]' )
		).not.toBeNull();
	} );

	it( 'asks the list for the image fields and fetches thumbnails itself', async () => {
		await act( async () => {
			root.render( <ImagesApp /> );
		} );

		expect( mockListProps.fields ).toEqual( [
			'featured_media',
			'plume_has_alt_brief',
		] );
		expect( mockListProps.preparePosts ).toBe( attachFeaturedMedia );
	} );

	it( 'renders one h1 with the screen name', async () => {
		await act( async () => {
			root.render( <ImagesApp /> );
		} );

		const headings = container.querySelectorAll( 'h1' );
		expect( headings ).toHaveLength( 1 );
		expect( headings[ 0 ].textContent ).toBe( 'Images' );
	} );

	it( 'does not render a PRO badge in the header', async () => {
		await act( async () => {
			root.render( <ImagesApp /> );
		} );

		expect( container.querySelector( '.plume-pro-badge' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'PRO' );
	} );

	it( 'does not render the locked plume-pro-gate placeholder', async () => {
		await act( async () => {
			root.render( <ImagesApp /> );
		} );

		expect( container.querySelector( '.plume-pro-gate' ) ).toBeNull();
	} );

	describe( 'the chosen image AI', () => {
		const originalData = global.window.plumeData;
		const SETTINGS_URL =
			'https://example.test/wp-admin/admin.php?page=plume-settings';
		const GEMINI = {
			label: 'Google Gemini',
			ready: false,
			viaWordPress: false,
			recommended: true,
			others: [],
		};

		afterEach( () => {
			global.window.plumeData = originalData;
		} );

		async function renderWith( imageProvider, settingsUrl = SETTINGS_URL ) {
			global.window.plumeData = { imageProvider, settingsUrl };
			await act( async () => {
				root.render( <ImagesApp /> );
			} );
		}

		const warning = () => container.querySelector( '[role="alert"]' );

		it( 'explains that images need an own key and links to Settings', async () => {
			await renderWith( GEMINI );

			expect( warning().textContent ).toContain(
				'is not set up for pictures yet'
			);
			expect(
				warning().querySelector( 'a' ).getAttribute( 'href' )
			).toBe( SETTINGS_URL );
		} );

		it( 'tells users without access to Settings to ask an administrator', async () => {
			await renderWith( GEMINI, '' );

			expect( warning().querySelector( 'a' ) ).toBeNull();
			expect( warning().textContent ).toContain(
				'Ask a site administrator'
			);
		} );

		it( 'asks for a choice and names the connected AIs that could make pictures', async () => {
			await renderWith( {
				...GEMINI,
				label: '',
				recommended: false,
				others: [ 'OpenRouter', 'Mistral' ],
			} );

			expect( warning().textContent ).toContain(
				'No AI is chosen for pictures yet. We recommend Google Gemini.'
			);
			expect( warning().textContent ).toContain( 'OpenRouter, Mistral' );
		} );

		it( 'offers Plume credits beside Google Gemini where they make pictures', async () => {
			await renderWith( {
				...GEMINI,
				label: '',
				recommended: false,
				plumeOffered: true,
			} );

			expect( warning().textContent ).toContain(
				'No AI is chosen for pictures yet. Choose Plume credits or Google Gemini.'
			);
		} );

		it( 'says a connection that cannot make pictures is the problem', async () => {
			await renderWith( {
				...GEMINI,
				label: 'OpenRouter',
				viaWordPress: true,
				recommended: false,
			} );

			expect( warning().textContent ).toContain(
				'OpenRouter cannot make pictures through WordPress right now.'
			);
			expect( warning().textContent ).not.toContain( 'API key' );
		} );

		it( 'warns that another AI may not follow the style or shape', async () => {
			await renderWith( {
				...GEMINI,
				label: 'OpenAI',
				ready: true,
				recommended: false,
			} );

			expect( container.textContent ).toContain(
				'Pictures are made with OpenAI. Other AIs may not give you the style or picture shape you choose.'
			);
		} );

		it( 'says why Plume credits make no pictures on this site', async () => {
			await renderWith( {
				label: 'Plume credits (FLUX)',
				ready: false,
				viaWordPress: false,
				recommended: false,
				others: [],
				off: 'Choose another AI for pictures.',
			} );

			expect( warning().textContent ).toContain(
				'Choose another AI for pictures.'
			);
			expect( warning().textContent ).not.toContain( 'API key' );
		} );

		it( 'says nothing when Google Gemini is ready', async () => {
			await renderWith( { ...GEMINI, ready: true } );

			expect( warning() ).toBeNull();
			expect( container.textContent ).not.toContain(
				'We recommend Google Gemini'
			);
		} );

		it( 'offers to set up a provider in Connectors when the server says to', async () => {
			await renderWith( {
				...GEMINI,
				providerPrompt: {
					show: true,
					url: 'https://example.test/wp-admin/options-connectors.php',
				},
			} );

			const prompt = container.querySelector( '.plume-provider-prompt' );
			expect( prompt.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
				'https://example.test/wp-admin/options-connectors.php'
			);
			expect( prompt.textContent ).toContain(
				'chosen as the Image Provider'
			);
			// Images are free on every plan, so the prompt never talks about Plume's.
			expect( prompt.textContent ).not.toMatch(
				/credit|plan|upgrade|subscribe/i
			);
		} );

		it( 'shows no provider prompt when the server does not ask for one', async () => {
			await renderWith( {
				...GEMINI,
				providerPrompt: { show: false, url: '' },
			} );

			expect( warning() ).not.toBeNull();
			expect(
				container.querySelector( '.plume-provider-prompt' )
			).toBeNull();
		} );
	} );

	describe( 'studio layout', () => {
		const originalData = global.window.plumeData;
		const PRESETS = [
			'photo',
			'editorial',
			'flat-vector',
			'isometric-3d',
			'watercolour',
			'risograph',
			'line-art',
			'duotone',
		].map( ( slug ) => ( { slug, label: slug } ) );

		beforeEach( () => {
			global.window.plumeData = {
				imageProvider: { label: 'OpenAI', hasKey: true },
				imageLook: {
					look: { preset: 'watercolour', use_palette: true },
					presets: PRESETS,
					palette: [ { name: 'Navy', hex: '#1e3a5f' } ],
					canChange: true,
				},
			};
		} );

		afterEach( () => {
			global.window.plumeData = originalData;
		} );

		const mount = async () => {
			await act( async () => {
				root.render( <ImagesApp /> );
			} );
		};

		it( 'opens on No image, with filters in order All, No image, Has image', async () => {
			await mount();

			expect( mockListProps.initialTab ).toBe( 'no-image' );
			expect( mockListProps.tabs.map( ( t ) => t.id ) ).toEqual( [
				'all',
				'no-image',
				'has-image',
			] );
		} );

		it( 'renders the Look strip from plumeData.imageLook', async () => {
			await mount();

			const strip = container.querySelector( '.plume-look-strip' );
			expect( strip ).not.toBeNull();
			// The eight Looks and "No Look".
			expect(
				strip.querySelectorAll( 'input[type="radio"]' )
			).toHaveLength( 9 );
			expect(
				container.querySelector( 'input[value="watercolour"]' ).checked
			).toBe( true );
		} );

		it( 'leaves the Look strip out when the server sent no Look', async () => {
			global.window.plumeData = { imageProvider: { hasKey: true } };
			await mount();

			expect( container.querySelector( '.plume-look-strip' ) ).toBeNull();
		} );

		it( 'puts the thumbnail in the card thumb slot and the alt text note with the meta', async () => {
			await mount();

			const [ image, alt ] = mockListProps.columns;
			expect( image.slot ).toBe( 'thumb' );
			expect( alt.slot ).toBe( 'meta' );
		} );

		it( 'marks posts with alt text ready', async () => {
			await mount();

			const alt = mockListProps.columns[ 1 ];
			expect(
				alt.render( { plume_has_alt_brief: false, featured_media: 0 } )
			).toBeNull();
			expect(
				alt.render( { plume_has_alt_brief: true, featured_media: 9 } )
			).toBeNull();

			await act( async () => {
				root.render(
					alt.render( {
						plume_has_alt_brief: true,
						featured_media: 0,
					} )
				);
			} );
			expect( container.textContent ).toBe( 'Alt text ready' );
		} );

		it( 'shows no prices', async () => {
			await mount();

			expect( container.textContent ).not.toMatch(
				/[$€£]|\bprice\b|\bcost\b/i
			);
		} );
	} );

	describe( 'deep link and next steps', () => {
		afterEach( () => {
			window.history.replaceState( {}, '', '/' );
		} );

		it( 'opens the post named in the URL', async () => {
			window.history.replaceState(
				{},
				'',
				'/wp-admin/admin.php?page=plume-images&post=2'
			);
			await act( async () => {
				root.render( <ImagesApp /> );
			} );

			expect( mockListProps.initialPostId ).toBe( 2 );
		} );

		it( 'offers the next post without an image and the SEO screen', async () => {
			await act( async () => {
				root.render( <ImagesApp /> );
			} );

			const { afterApply } = mockListProps;
			expect( afterApply.message ).toBe( 'Featured image set.' );
			expect( afterApply.related ).toEqual( {
				screen: 'seo',
				label: 'Write SEO fields',
			} );
			expect( afterApply.needsWork( { featured_media: 0 } ) ).toBe(
				true
			);
			expect( afterApply.needsWork( { featured_media: 9 } ) ).toBe(
				false
			);
		} );
	} );
} );
