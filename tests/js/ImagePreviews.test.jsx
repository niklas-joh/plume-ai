/**
 * Unit tests for ImagePreviews: the social share card and the theme crops.
 *
 * @see src/images/ImagePreviews.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import ImagePreviews from '../../src/images/ImagePreviews';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const POST = {
	link: 'https://blog.example.org/p/',
	title: { rendered: 'Writer&#8217;s guide' },
};

const SIZES = [
	{
		name: 'post-thumbnail',
		width: 1200,
		height: 675,
		position: [ 'center', 'center' ],
	},
	{
		name: 'thumbnail',
		width: 150,
		height: 150,
		position: [ 'left', 'top' ],
	},
];

describe( 'ImagePreviews', () => {
	let container;
	let root;

	const mount = async ( props ) => {
		await act( async () => {
			root.render(
				<ImagePreviews
					imageUrl="http://example.test/a.png"
					post={ POST }
					sizes={ SIZES }
					{ ...props }
				/>
			);
		} );
	};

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

	it( 'renders nothing without a selected image', async () => {
		await mount( { imageUrl: '' } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'shows the social card at 1.91:1 with the domain and title', async () => {
		await mount();

		const card = container.querySelector( '.plume-preview-social' );
		expect( card.textContent ).toContain( 'blog.example.org' );
		expect( card.textContent ).toContain( 'Writer’s guide' );
		expect(
			card.querySelector( '.plume-preview-social__box' ).style.aspectRatio
		).toBe( '1.91 / 1' );
		expect( card.querySelector( 'img' ).getAttribute( 'alt' ) ).toBe( '' );
	} );

	it( 'leaves the domain out when the post has no valid link', async () => {
		await mount( { post: { ...POST, link: 'not a url' } } );

		expect(
			container.querySelector( '.plume-preview-social__domain' ).textContent
		).toBe( '' );
	} );

	it( 'shows each registered crop with its name, size and crop position', async () => {
		await mount();

		const crops = container.querySelectorAll( '.plume-preview-crop' );
		expect( crops ).toHaveLength( 2 );
		expect( crops[ 0 ].querySelector( 'figcaption' ).textContent ).toBe(
			'post-thumbnail · 1200 × 675'
		);
		expect( crops[ 1 ].querySelector( 'figcaption' ).textContent ).toBe(
			'thumbnail · 150 × 150'
		);
		expect( crops[ 0 ].style.aspectRatio ).toBe( '1200 / 675' );
		expect( crops[ 1 ].querySelector( 'img' ).style.objectPosition ).toBe(
			'left top'
		);
	} );

	it( 'skips the crop section when the site has no cropped sizes', async () => {
		await mount( { sizes: [] } );

		expect( container.querySelector( '.plume-preview-social' ) ).not.toBeNull();
		expect( container.querySelector( '.plume-preview-crop' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'How your theme crops it' );
	} );

	it( 'shows no prices', async () => {
		await mount();
		expect( container.textContent ).not.toMatch( /[$€£]|\bprice\b|\bcost\b/i );
	} );
} );
