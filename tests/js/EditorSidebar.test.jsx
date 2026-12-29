/**
 * Unit tests for what Plume puts in the post's and page's own settings.
 *
 * The panels are stubbed so this suite does not depend on their behaviour.
 *
 * @see src/editor/components/EditorSidebar.jsx
 */
import React from 'react';
import { act } from 'react';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const mockPlugin = { render: null };
const mockEditor = { postId: 1 };

jest.mock(
	'@wordpress/plugins',
	() => ( {
		registerPlugin: ( name, settings ) => {
			mockPlugin.name = name;
			mockPlugin.render = settings.render;
		},
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/editor',
	() => ( {
		PluginDocumentSettingPanel: ( { title, children } ) => (
			<section aria-label={ title }>{ children }</section>
		),
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( callback ) =>
			callback( () => ( { getCurrentPostId: () => mockEditor.postId } ) ),
	} ),
	{ virtual: true }
);

jest.mock( '../../src/editor/page/EarlierVersion', () => () => (
	<div className="stub-earlier" />
) );
jest.mock( '../../src/editor/components/SeoPanel', () => () => (
	<div className="stub-seo-panel" />
) );

require( '../../src/editor/components/EditorSidebar' );

describe( 'EditorSidebar', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	function render( plumeData = {}, postId = 1 ) {
		window.plumeData = plumeData;
		mockEditor.postId = postId;
		const Plume = mockPlugin.render;
		act( () => {
			root.render( <Plume /> );
		} );
	}

	afterEach( () => {
		delete window.plumeData;
	} );

	it( 'registers the plugin', () => {
		expect( mockPlugin.name ).toBe( 'plume' );
		expect( typeof mockPlugin.render ).toBe( 'function' );
	} );

	it( 'keeps SEO in the post settings', () => {
		render();

		expect(
			container.querySelector(
				'[aria-label="SEO"] .stub-seo-panel'
			)
		).not.toBeNull();
	} );

	it.each( [
		[ 'on a page that may be changed', { postId: 1 }, 1, true ],
		[ 'on another page opened since', { postId: 1 }, 2, false ],
		[ 'where a page cannot be changed', undefined, 1, false ],
	] )(
		'offers the earlier version only %s',
		( _, pageEdit, postId, shown ) => {
			render( { pageEdit }, postId );

			expect( !! container.querySelector( '.stub-earlier' ) ).toBe(
				shown
			);
		}
	);
} );
