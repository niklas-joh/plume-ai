/**
 * Unit tests for WordChange, the word by word comparison of two plain text values.
 *
 * @see src/shared/diff/WordChange.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import WordChange from '../../src/shared/diff/WordChange';

describe( 'WordChange', () => {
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

	function render( before, after ) {
		act( () => {
			root.render( <WordChange before={ before } after={ after } /> );
		} );
	}

	const texts = ( selector ) =>
		Array.from( container.querySelectorAll( selector ) ).map(
			( node ) => node.textContent
		);
	const removed = () => texts( 'del.plume-diff-del' );
	const added = () => texts( 'ins.plume-diff-ins' );
	const shown = () =>
		container.querySelector( '.plume-diff-block__inline' ).textContent;

	it( 'marks the words that changed, grouping neighbours', () => {
		render(
			'We sell fine blue widgets to everyone in town',
			'We sell sturdy green widgets to everyone in the town'
		);

		expect( removed() ).toEqual( [ 'fine blue' ] );
		expect( added() ).toEqual( [ 'sturdy green', 'the' ] );
		expect( shown() ).toBe(
			'We sell fine blue sturdy green widgets to everyone in the town'
		);
	} );

	it( 'shows the whole old and new text for a rewrite', () => {
		render( 'Cheap widgets here', 'A guide to choosing the right tool' );

		expect( removed() ).toEqual( [ 'Cheap widgets here' ] );
		expect( added() ).toEqual( [ 'A guide to choosing the right tool' ] );
	} );

	it( 'shows both in full when only the spacing differs', () => {
		render( 'Two  spaced\nwords', 'Two spaced words' );

		expect( removed() ).toEqual( [ 'Two  spaced\nwords' ] );
		expect( added() ).toEqual( [ 'Two spaced words' ] );
	} );

	it( 'shows both in full when a value has line breaks, so they stay visible', () => {
		render(
			'First line of the address\nSecond line',
			'First line of the address\nThird line'
		);

		expect( removed() ).toEqual( [
			'First line of the address\nSecond line',
		] );
		expect( added() ).toEqual( [
			'First line of the address\nThird line',
		] );
	} );

	it( 'shows a change of case as a change', () => {
		render(
			'Read the guide to our widgets today',
			'Read the Guide to our widgets today'
		);

		expect( removed() ).toEqual( [ 'guide' ] );
		expect( added() ).toEqual( [ 'Guide' ] );
	} );

	it( 'shows both in full, without comparing, when the values are very long', () => {
		const words = Array.from( { length: 501 }, ( _, i ) => `word${ i }` );
		const before = words.join( ' ' );
		const after = [ ...words.slice( 0, -1 ), 'end' ].join( ' ' );

		render( before, after );

		expect( removed() ).toEqual( [ before ] );
		expect( added() ).toEqual( [ after ] );
	} );

	it( 'renders markup in a value as text', () => {
		render(
			'Keep <b>this</b> line as it is now',
			'Keep <img src=x onerror=1> line as it is now'
		);

		expect( container.querySelector( 'img, b' ) ).toBeNull();
		expect( removed() ).toEqual( [ '<b>this</b>' ] );
		expect( added() ).toEqual( [ '<img src=x onerror=1>' ] );
	} );
} );
