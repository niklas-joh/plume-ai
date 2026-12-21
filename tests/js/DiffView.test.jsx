/**
 * Unit tests for the review drawer's diff body.
 *
 * @see src/admin/components/Chat/DiffView.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import DiffView from '../../src/admin/components/Chat/DiffView';
import { computeDiff } from '../../src/shared/diff/computeDiff';

jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

describe( 'DiffView', () => {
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
		delete window.__plumeRan;
	} );

	const render = ( before, after ) =>
		act( () => {
			root.render(
				<DiffView
					blocks={ computeDiff( before, after ) }
					comments={ [] }
					onAddComment={ () => {} }
					onSaveComment={ () => {} }
					onDeleteComment={ () => {} }
					onUnsavedChange={ () => {} }
					drawerState="reviewing"
				/>
			);
		} );

	const noteTexts = () =>
		Array.from( container.querySelectorAll( '.plume-diff-notes li' ) ).map(
			( li ) => li.textContent
		);

	it( 'shows the new version of the same words with a note under it', () => {
		render(
			'<p><a href="/a">Guide</a></p>',
			'<p><a href="/b">Guide</a></p>'
		);

		const row = container.querySelector( '[data-block-id]' );
		expect( row.className ).toBe( 'plume-diff-block__inline' );
		expect( row.getAttribute( 'aria-label' ) ).toBe( 'Changed text: Guide' );
		expect( row.querySelector( 'a' ).getAttribute( 'href' ) ).toBe( '/b' );
		expect( noteTexts() ).toEqual( [
			'Link changed: http://localhost/a to http://localhost/b',
		] );
	} );

	it( 'keeps notes outside the commentable element', () => {
		render( 'A bold claim', 'A **bold** claim' );

		const list = container.querySelector( '.plume-diff-notes' );
		expect( noteTexts() ).toEqual( [ 'Formatting changed' ] );
		expect( list.closest( '[data-block-id]' ) ).toBeNull();
		expect( list.closest( '[aria-hidden="true"]' ) ).toBeNull();
		expect( list.previousElementSibling.dataset.blockId ).toBeDefined();
	} );

	it( 'notes a changed line break and a removed image', () => {
		render(
			'<p>One<br>two</p>\n<figure><img src="/a.jpg" alt=""></figure>',
			'One two'
		);

		expect( noteTexts() ).toEqual( [
			'Line breaks changed',
			'Image removed: http://localhost/a.jpg',
		] );
	} );

	it( 'renders no list when there is nothing to note', () => {
		render( 'Same words', 'Same words' );

		expect( container.querySelector( '.plume-diff-notes' ) ).toBeNull();
	} );

	it( 'shows an address as text, never as markup', () => {
		render(
			'Go here',
			'<a href="http://[&lt;b&gt;x&lt;/b&gt;">Go</a> here'
		);

		const list = container.querySelector( '.plume-diff-notes' );
		expect( list.textContent ).toBe( 'Link added: http://[<b>x</b>' );
		expect( list.querySelector( 'b, a' ) ).toBeNull();
	} );

	it( 'removes event handlers from loose old text', () => {
		render(
			'Old words <img src="x" onerror="window.__plumeRan=1">',
			'Old words'
		);

		expect( container.querySelector( '[onerror]' ) ).toBeNull();
		expect( window.__plumeRan ).toBeUndefined();
	} );
} );
