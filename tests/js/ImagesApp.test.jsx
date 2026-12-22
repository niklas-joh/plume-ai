/**
 * Unit tests for ImagesApp — the AI Images admin screen root component.
 *
 * @see src/images/ImagesApp.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import ImagesApp from '../../src/images/ImagesApp';
import attachFeaturedMedia from '../../src/images/attachFeaturedMedia';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

// Props of the last PostListTable render (`mock` prefix: allowed in jest.mock).
let mockListProps = null;
jest.mock( '../../src/shared/PostListTable', () => ( props ) => {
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

	beforeEach( () => {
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

	it( 'renders the page header unconditionally regardless of isPaid', async () => {
		await act( async () => {
			root.render( <ImagesApp /> );
		} );

		expect( container.querySelector( '.plume-page-header' ) ).not.toBeNull();
		expect( container.querySelector( '[data-testid="post-list-table"]' ) ).not.toBeNull();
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

	describe( 'missing image key notice', () => {
		const originalData = global.window.plumeData;

		afterEach( () => {
			global.window.plumeData = originalData;
		} );

		it( 'explains that images need an own key and links to Settings', async () => {
			global.window.plumeData = {
				imageProvider: { label: 'Gemini', hasKey: false },
				settingsUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings',
			};

			await act( async () => {
				root.render( <ImagesApp /> );
			} );

			const notice = container.querySelector( '[role="alert"]' );
			expect( notice ).not.toBeNull();
			expect( notice.textContent ).toContain( 'your own API key' );
			expect( notice.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
				'https://example.test/wp-admin/admin.php?page=plume-settings'
			);
		} );

		it( 'tells users without access to Settings to ask an administrator', async () => {
			global.window.plumeData = {
				imageProvider: { label: 'Gemini', hasKey: false },
				settingsUrl: '',
			};

			await act( async () => {
				root.render( <ImagesApp /> );
			} );

			const notice = container.querySelector( '[role="alert"]' );
			expect( notice.querySelector( 'a' ) ).toBeNull();
			expect( notice.textContent ).toContain( 'Ask a site administrator' );
		} );

		it( 'offers to set up a provider in Connectors when the server says to', async () => {
			global.window.plumeData = {
				imageProvider: {
					label: 'Gemini',
					hasKey: false,
					providerPrompt: {
						automatic: true,
						show: true,
						url: 'https://example.test/wp-admin/options-connectors.php',
					},
				},
				settingsUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings',
			};

			await act( async () => {
				root.render( <ImagesApp /> );
			} );

			const prompt = container.querySelector( '.plume-provider-prompt' );
			expect( prompt ).not.toBeNull();
			expect( prompt.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
				'https://example.test/wp-admin/options-connectors.php'
			);
			expect( prompt.textContent ).toContain( 'Automatic' );
			// Images are free on every plan, so the prompt never talks about Plume's.
			expect( prompt.textContent ).not.toMatch( /credit|plan|upgrade|subscribe/i );
		} );

		it( 'shows no provider prompt when the server does not ask for one', async () => {
			global.window.plumeData = {
				imageProvider: {
					label: 'Gemini',
					hasKey: false,
					providerPrompt: { automatic: false, show: false, url: '' },
				},
				settingsUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings',
			};

			await act( async () => {
				root.render( <ImagesApp /> );
			} );

			expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();
			expect( container.querySelector( '.plume-provider-prompt' ) ).toBeNull();
		} );

		it( 'shows no provider prompt when there is no key problem to solve', async () => {
			global.window.plumeData = {
				imageProvider: {
					label: 'Gemini',
					hasKey: true,
					providerPrompt: { automatic: true, show: true, url: 'https://example.test/c' },
				},
			};

			await act( async () => {
				root.render( <ImagesApp /> );
			} );

			expect( container.querySelector( '.plume-provider-prompt' ) ).toBeNull();
		} );

		it( 'shows no notice when the key is configured', async () => {
			global.window.plumeData = {
				imageProvider: { label: 'Gemini', hasKey: true },
			};

			await act( async () => {
				root.render( <ImagesApp /> );
			} );

			expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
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

		it( 'uses the new header description', async () => {
			await mount();

			expect(
				container.querySelector( '.plume-page-header__description' )
					.textContent
			).toBe( "Give every post a featured image in your site's own style." );
		} );

		it( 'lists cards, opening on No image, tabs in order All, No image, Has image', async () => {
			await mount();

			expect( mockListProps.layout ).toBe( 'cards' );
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
			expect( strip.querySelectorAll( 'input[type="radio"]' ) ).toHaveLength(
				8
			);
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
					alt.render( { plume_has_alt_brief: true, featured_media: 0 } )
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
			expect( afterApply.needsWork( { featured_media: 0 } ) ).toBe( true );
			expect( afterApply.needsWork( { featured_media: 9 } ) ).toBe( false );
		} );
	} );
} );

