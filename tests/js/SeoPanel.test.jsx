/**
 * Unit tests for SeoPanel — Block Editor sidebar SEO checklist.
 *
 * @see src/editor/components/SeoPanel.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import SeoPanel from '../../src/editor/components/SeoPanel';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

const mockSelect = jest.fn();
jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( callback ) => callback( mockSelect ),
	} ),
	{ virtual: true }
);

function setEditorState( { title = '', content = '', excerpt = '' } ) {
	mockSelect.mockImplementation( () => ( {
		getEditedPostAttribute: ( attr ) =>
			( { title, content, excerpt } )[ attr ],
	} ) );
}

describe( 'SeoPanel', () => {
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

	it( 'renders the checklist regardless of isPaid/isPro state', async () => {
		window.plumeData = { isPaid: false };
		setEditorState( { title: 'A reasonably long post title here', content: 'word '.repeat( 350 ), excerpt: 'An excerpt.' } );

		await act( async () => {
			root.render( <SeoPanel /> );
		} );

		expect( container.querySelector( '.plume-seo-panel' ) ).not.toBeNull();
		expect(
			container.querySelector( '.plume-seo-panel--locked' )
		).toBeNull();
		delete window.plumeData;
	} );

	it( 'does not render the locked placeholder', async () => {
		window.plumeData = { isPaid: false };
		setEditorState( {} );

		await act( async () => {
			root.render( <SeoPanel /> );
		} );

		expect( container.textContent ).not.toContain(
			'SEO analysis requires Plume Pro.'
		);
		delete window.plumeData;
	} );

	it( 'computes the checklist score from editor content', async () => {
		setEditorState( { title: 'A reasonably long post title here', content: 'word '.repeat( 350 ), excerpt: 'An excerpt.' } );

		await act( async () => {
			root.render( <SeoPanel /> );
		} );

		expect( container.querySelector( '.plume-seo-panel__score' ).textContent ).toBe(
			'3/3'
		);
	} );

	it( 'counts the words in block markup, not the tags', async () => {
		// 299 words, each wrapped in a tag whose attributes hold more spaces.
		// If tag text were counted, the total would pass the 300 word check.
		const markup = Array( 299 ).fill( '<p class="a b c d">word</p>' ).join( ' ' );
		setEditorState( { title: '', content: markup, excerpt: '' } );

		await act( async () => {
			root.render( <SeoPanel /> );
		} );

		expect( container.querySelector( '.plume-seo-panel__score' ).textContent ).toBe(
			'0/3'
		);
	} );

	it( 'does not count broken or nested tags as words', async () => {
		// 299 real words, plus fragments that a single regular expression pass
		// leaves behind. Counting any of them would reach the 300 word check.
		const words = Array( 299 ).fill( 'word' ).join( ' ' );
		const markup = `<scr<b>ipt>${ words }</scr</b>ipt><<p>>`;
		setEditorState( { title: '', content: markup, excerpt: '' } );

		await act( async () => {
			root.render( <SeoPanel /> );
		} );

		expect( container.querySelector( '.plume-seo-panel__score' ).textContent ).toBe(
			'0/3'
		);
	} );
} );
