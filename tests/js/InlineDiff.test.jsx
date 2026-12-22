/**
 * Unit tests for the shared, read-only InlineDiff view.
 *
 * @see src/shared/diff/InlineDiff.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import InlineDiff from '../../src/shared/diff/InlineDiff';

describe( 'InlineDiff', () => {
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
		delete window.__plumeXss;
	} );

	const render = ( props ) =>
		act( () => {
			root.render( <InlineDiff { ...props } /> );
		} );

	const rows = ( modifier ) =>
		container.querySelectorAll( `.plume-inline-diff__row--${ modifier }` );

	it( 'renders a labelled group wrapper', () => {
		render( { before: 'A', after: 'A' } );

		const wrapper = container.querySelector( '.plume-inline-diff' );
		expect( wrapper.getAttribute( 'role' ) ).toBe( 'group' );
		expect( wrapper.getAttribute( 'aria-label' ) ).toBe(
			'Proposed change'
		);
	} );

	it( 'shows a word-level edit with before/after text for screen readers', () => {
		render( {
			before: '<p>The quick brown fox</p>',
			after: 'The quick red fox',
		} );

		const changed = rows( 'changed' );
		expect( changed ).toHaveLength( 1 );

		const row = changed[ 0 ];
		expect( row.querySelector( 'del.plume-diff-del' ).textContent ).toBe(
			'brown'
		);
		expect( row.querySelector( 'ins.plume-diff-ins' ).textContent ).toBe(
			'red'
		);

		const srText = row.querySelector( '.screen-reader-text' ).textContent;
		expect( srText ).toContain( 'Before: The quick brown fox' );
		expect( srText ).toContain( 'After: The quick red fox' );

		const visual = row.querySelector( '[aria-hidden="true"]' );
		expect( visual ).not.toBeNull();
		expect( visual.querySelector( 'del' ) ).not.toBeNull();
	} );

	it( 'shows a wholly replaced paragraph as removed then added rows', () => {
		render( {
			before: 'Alpha beta gamma',
			after: 'Completely different words here',
		} );

		expect( rows( 'changed' ) ).toHaveLength( 0 );
		expect( rows( 'removed' ) ).toHaveLength( 1 );
		expect( rows( 'added' ) ).toHaveLength( 1 );
		expect( rows( 'removed' )[ 0 ].textContent ).toContain(
			'Alpha beta gamma'
		);
		expect(
			rows( 'removed' )[ 0 ].querySelector( '.screen-reader-text' )
				.textContent
		).toBe( 'Removed:' );
		expect(
			rows( 'added' )[ 0 ].querySelector( '.screen-reader-text' )
				.textContent
		).toBe( 'Added:' );
	} );

	it( 'shows a pure addition after its unchanged context', () => {
		render( { before: 'A', after: 'A\n\nB' } );

		const unchanged = rows( 'unchanged' );
		const added = rows( 'added' );
		expect( unchanged ).toHaveLength( 1 );
		expect( unchanged[ 0 ].textContent ).toBe( 'A' );
		expect( added ).toHaveLength( 1 );
		expect( added[ 0 ].textContent ).toContain( 'B' );
	} );

	it( 'renders only unchanged rows when nothing changed', () => {
		render( { before: 'Same\n\nText', after: 'Same\n\nText' } );

		expect( rows( 'unchanged' ).length ).toBeGreaterThan( 0 );
		expect(
			container.querySelectorAll(
				'.plume-inline-diff__row:not(.plume-inline-diff__row--unchanged)'
			)
		).toHaveLength( 0 );
		expect( container.querySelector( 'del, ins' ) ).toBeNull();
	} );

	it( 'sanitises proposed HTML before rendering it', () => {
		render( {
			before: 'Hi',
			after: 'Hi <img src=x onerror="window.__plumeXss=1">',
		} );

		expect( container.querySelector( 'img[onerror]' ) ).toBeNull();
		expect( window.__plumeXss ).toBeUndefined();
	} );

	it( 'renders an empty group for empty inputs', () => {
		expect( () => render( { before: '', after: '' } ) ).not.toThrow();

		const wrapper = container.querySelector( '.plume-inline-diff' );
		expect( wrapper ).not.toBeNull();
		expect(
			wrapper.querySelectorAll( '.plume-inline-diff__row' )
		).toHaveLength( 0 );
	} );

	const noteTexts = () =>
		Array.from( container.querySelectorAll( '.plume-diff-notes li' ) ).map(
			( li ) => li.textContent
		);

	it( 'shows the new version with a note when only a link changed', () => {
		render( {
			before: '<p><a href="/a">Guide</a></p>',
			after: '<p><a href="/b">Guide</a></p>',
		} );

		const [ row ] = rows( 'changed' );
		expect( row.querySelector( '.screen-reader-text' ).textContent ).toBe(
			'Changed:'
		);
		expect( row.querySelector( 'a' ).getAttribute( 'href' ) ).toBe( '/b' );
		expect( row.querySelector( '[aria-hidden]' ) ).toBeNull();
		expect( noteTexts() ).toEqual( [
			'Link changed: http://localhost/a to http://localhost/b',
		] );
	} );

	it( 'keeps notes outside anything hidden from assistive technology', () => {
		render( {
			before: '<p>Please read the <a href="/a">guide</a> today</p>',
			after: '<p>Please read the <a href="/b">guide</a> tonight</p>',
		} );

		const list = container.querySelector( '.plume-diff-notes' );
		expect( list ).not.toBeNull();
		expect( list.closest( '[aria-hidden="true"]' ) ).toBeNull();
	} );

	it( 'keeps the note of a removed image outside the struck content', () => {
		render( {
			before: '<figure><img src="/a.jpg" alt=""></figure>',
			after: '',
		} );

		const [ row ] = rows( 'removed' );
		const list = row.querySelector( '.plume-diff-notes' );
		expect( list.parentElement ).toBe( row );
		expect( noteTexts() ).toEqual( [
			'Image removed: http://localhost/a.jpg',
		] );
	} );

	it( 'names an image description change, with empty for a blank one', () => {
		render( {
			before: '<p><img src="/a.jpg" alt=""></p>',
			after: '<p><img src="/a.jpg" alt="A cat"></p>',
		} );

		expect( noteTexts() ).toEqual( [
			'Image description changed: “empty” to “A cat”',
		] );
	} );

	it( 'shows an address as text, never as markup', () => {
		render( {
			before: 'Go here',
			after: '<a href="http://[&lt;b&gt;x&lt;/b&gt;">Go</a> here',
		} );

		const list = container.querySelector( '.plume-diff-notes' );
		expect( list.textContent ).toBe( 'Link added: http://[<b>x</b>' );
		expect( list.querySelector( 'b, a' ) ).toBeNull();
	} );

	it( 'strips direction controls and summarises embedded images', () => {
		render( {
			before: '<p><img src="/a.jpg" alt=""></p>',
			after: '<p><img src="data:image/png;base64,AAAA" alt=""></p>',
		} );
		expect( noteTexts() ).toEqual( [
			'Image changed: http://localhost/a.jpg to embedded image',
		] );

		render( {
			before: '<p><img src="/a.jpg" alt="x"></p>',
			after: '<p><img src="/a.jpg" alt="\u202Eyz"></p>',
		} );
		expect( noteTexts() ).toEqual( [
			'Image description changed: “x” to “yz”',
		] );
	} );

	it( 'removes event handlers from loose old text', () => {
		render( {
			before: 'Old words <img src="x" onerror="window.__plumeRan=1">',
			after: 'Old words',
		} );

		expect( container.querySelector( '[onerror]' ) ).toBeNull();
		expect( window.__plumeRan ).toBeUndefined();
	} );
} );
