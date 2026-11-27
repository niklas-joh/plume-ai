/**
 * Unit tests for the dashboard Start tiles.
 *
 * @see src/admin/dashboard/StartTiles.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import StartTiles from '../../src/admin/dashboard/StartTiles';

describe( 'StartTiles', () => {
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
		container.remove();
	} );

	const allUrls = {
		generator: '/wp-admin/admin.php?page=plume-generator',
		posts: '/wp-admin/edit.php',
		images: '/wp-admin/admin.php?page=plume-images',
		chat: '/wp-admin/admin.php?page=plume-chat',
	};

	const hrefs = () =>
		Array.from( container.querySelectorAll( 'a.plume-dash-tile' ) ).map(
			( a ) => a.getAttribute( 'href' )
		);

	it( 'renders a tile for every screen that has a URL', () => {
		act( () => {
			root.render( <StartTiles urls={ allUrls } /> );
		} );

		expect( hrefs() ).toEqual( [
			allUrls.generator,
			allUrls.posts,
			allUrls.images,
			allUrls.chat,
		] );
	} );

	it( 'omits the tile of a screen with no URL (module disabled)', () => {
		// DashboardPage leaves the key out; an empty value is treated the same.
		const urls = { ...allUrls, images: '' };

		act( () => {
			root.render( <StartTiles urls={ urls } /> );
		} );

		expect( hrefs() ).toEqual( [ urls.generator, urls.posts, urls.chat ] );
		expect( container.textContent ).not.toContain( 'Generate an image' );
	} );
} );
