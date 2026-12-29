/**
 * Unit tests for Plume's place in the editor outside the chat column: SEO and
 * design in the post's settings, and the sidebar of a page that may be changed
 * by asking.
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
			<section data-testid="post-settings" aria-label={ title }>
				{ children }
			</section>
		),
		PluginSidebar: ( { icon, title, children } ) => (
			<section data-testid="sidebar" aria-label={ title }>
				<span data-testid="sidebar-icon">{ icon }</span>
				{ children }
			</section>
		),
		PluginSidebarMoreMenuItem: ( { icon, children } ) => (
			<div data-testid="more-menu">
				<span data-testid="more-menu-icon">{ icon }</span>
				{ children }
			</div>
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

jest.mock(
	'@wordpress/components',
	() => ( {
		Button: ( { href, children } ) => <a href={ href }>{ children }</a>,
	} ),
	{ virtual: true }
);
jest.mock( '../../src/editor/page/ChangeBox', () => () => (
	<div className="stub-change-box" />
) );
jest.mock( '../../src/editor/page/useChangeDesign', () => () => ( {} ) );
jest.mock( '../../src/editor/page/DesignPanel', () => () => (
	<div className="stub-design-panel" />
) );
jest.mock( '../../src/editor/page/PagePanel', () => ( {
	PageCheck: () => <div className="stub-page-check" />,
	PageDetails: () => null,
} ) );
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

	const settings = ( title ) =>
		container.querySelector(
			`[data-testid="post-settings"][aria-label="${ title }"]`
		);
	const sidebar = () => container.querySelector( '[data-testid="sidebar"]' );

	// A page chat made that may be changed by asking.
	const changeable = { pageEdit: { postId: 1, chatUrl: '/chat' } };

	afterEach( () => {
		delete window.plumeData;
	} );

	it( 'registers the plugin', () => {
		expect( mockPlugin.name ).toBe( 'plume' );
		expect( typeof mockPlugin.render ).toBe( 'function' );
	} );

	it( 'keeps SEO in the post settings, with no sidebar of its own', () => {
		render();

		expect(
			settings( 'SEO' ).querySelector( '.stub-seo-panel' )
		).not.toBeNull();
		expect( sidebar() ).toBeNull();
		expect(
			container.querySelector( '[data-testid="more-menu"]' )
		).toBeNull();
	} );

	it.each( [ 'sidebar-icon', 'more-menu-icon' ] )(
		'uses the mono Plume logo as the %s',
		( testId ) => {
			render( changeable );
			const slot = container.querySelector(
				`[data-testid="${ testId }"]`
			);
			const svg = slot.querySelector( 'svg' );
			expect( svg ).not.toBeNull();
			expect( svg.classList.contains( 'plume-logo' ) ).toBe( true );
			expect(
				svg.classList.contains( 'plume-editor-sidebar__icon' )
			).toBe( true );
			expect( svg.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
			expect( svg.getAttribute( 'fill' ) ).toBe( 'currentColor' );
			expect( svg.querySelectorAll( 'path' ) ).toHaveLength( 1 );
			expect( svg.querySelector( 'linearGradient' ) ).toBeNull();
		}
	);

	it( 'keeps the "Plume AI" title on the sidebar and its menu entry', () => {
		render( changeable );

		expect( sidebar().getAttribute( 'aria-label' ) ).toBe( 'Plume AI' );
		expect(
			container.querySelector( '[data-testid="more-menu"]' ).textContent
		).toContain( 'Plume AI' );
	} );

	it( 'wraps the panels in .plume-editor-sidebar and adds no h1 or plan and model names', () => {
		render( changeable );

		const wrapper = container.querySelector(
			'[data-testid="sidebar"] > .plume-editor-sidebar'
		);
		expect( wrapper.querySelector( '.stub-change-box' ) ).not.toBeNull();
		expect( container.querySelector( 'h1' ) ).toBeNull();
		[ 'pro_managed', 'pro_byok', 'gpt-', 'claude-', 'gemini-' ].forEach(
			( needle ) => {
				expect( container.textContent ).not.toContain( needle );
			}
		);
	} );

	it.each( [
		[ 'a page that may be changed', 1, true ],
		[ 'another post opened since', 2, false ],
	] )( 'shows the change box only on %s', ( _, postId, hasBox ) => {
		render( changeable, postId );

		expect( !! container.querySelector( '.stub-change-box' ) ).toBe(
			hasBox
		);
		expect( !! container.querySelector( 'a[href="/chat"]' ) ).toBe(
			hasBox
		);
	} );

	it( 'shows the check of a page Plume made under the box', () => {
		render( { ...changeable, pageCheck: {} } );

		expect( container.querySelector( '.stub-page-check' ) ).not.toBeNull();
	} );

	it.each( [
		[ 'on the page it was read for', 1, true ],
		[ 'on another post opened since', 2, false ],
	] )( 'offers the design in the post settings %s', ( _, postId, shown ) => {
		render( { pageDesign: { postId: 1, kept: true } }, postId );

		expect( !! settings( 'Design' ) ).toBe( shown );
	} );

	it( 'keeps the design beside the change box where there is one', () => {
		render( { ...changeable, pageDesign: { postId: 1 } } );

		expect(
			sidebar().querySelector( '.stub-design-panel' )
		).not.toBeNull();
		expect( settings( 'Design' ) ).toBeNull();
	} );
} );
