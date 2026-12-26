/**
 * Unit tests for the editor sidebar shell: the Plume logo as its icon and the
 * wrapper the scoped design tokens hang on.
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
const mockEditor = { postId: 1, miniChatMounts: [] };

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

jest.mock( '@wordpress/components', () => ( {
	Button: ( { href, children } ) => <a href={ href }>{ children }</a>,
} ), { virtual: true } );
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
jest.mock( '../../src/editor/components/MiniChat', () => {
	const { useEffect } = jest.requireActual( 'react' );
	return function StubMiniChat( { postId } ) {
		useEffect( () => {
			mockEditor.miniChatMounts.push( postId );
		}, [] ); // eslint-disable-line react-hooks/exhaustive-deps -- counts mounts only.
		return <div className="stub-mini-chat" />;
	};
} );
jest.mock( '../../src/editor/components/SeoPanel', () => () => (
	<div className="stub-seo-panel" />
) );

require( '../../src/editor/components/EditorSidebar' );

describe( 'EditorSidebar', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		const Sidebar = mockPlugin.render;
		act( () => {
			root.render( <Sidebar /> );
		} );
	} );

	afterEach( () => {
		mockEditor.postId = 1;
		mockEditor.miniChatMounts = [];
	} );

	it( 'registers the plugin', () => {
		expect( mockPlugin.name ).toBe( 'plume' );
		expect( typeof mockPlugin.render ).toBe( 'function' );
	} );

	it.each( [ 'sidebar-icon', 'more-menu-icon' ] )(
		'uses the mono Plume logo as the %s',
		( testId ) => {
			const slot = container.querySelector( `[data-testid="${ testId }"]` );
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
		expect(
			container
				.querySelector( '[data-testid="sidebar"]' )
				.getAttribute( 'aria-label' )
		).toBe( 'Plume AI' );
		expect(
			container.querySelector( '[data-testid="more-menu"]' ).textContent
		).toContain( 'Plume AI' );
	} );

	it( 'wraps every panel in .plume-editor-sidebar, where the tokens are scoped', () => {
		const wrapper = container.querySelector(
			'[data-testid="sidebar"] > .plume-editor-sidebar'
		);
		expect( wrapper ).not.toBeNull();
		[ 'stub-mini-chat', 'stub-seo-panel' ].forEach(
			( cls ) => {
				expect( wrapper.querySelector( `.${ cls }` ) ).not.toBeNull();
			}
		);
	} );

	it( 'renders no h1 of its own (the editor owns the page heading)', () => {
		expect( container.querySelector( 'h1' ) ).toBeNull();
	} );

	it( 'shows no plan slug or model id', () => {
		const text = container.textContent;
		[ 'pro_managed', 'pro_byok', 'gpt-', 'claude-', 'gemini-' ].forEach(
			( needle ) => {
				expect( text ).not.toContain( needle );
			}
		);
	} );

	it.each( [
		[ 'a page that may be changed', 1, true ],
		[ 'another post opened since', 2, false ],
	] )(
		'shows the change box in place of chat only on %s',
		( _, postId, hasBox ) => {
			window.plumeData = { pageEdit: { postId: 1, chatUrl: '/chat' } };
			mockEditor.postId = postId;
			const Sidebar = mockPlugin.render;
			act( () => {
				root.render( <Sidebar /> );
			} );

			expect( !! container.querySelector( '.stub-change-box' ) ).toBe(
				hasBox
			);
			expect( !! container.querySelector( '.stub-mini-chat' ) ).toBe(
				! hasBox
			);
			expect( !! container.querySelector( 'a[href="/chat"]' ) ).toBe(
				hasBox
			);
			delete window.plumeData;
		}
	);

	it( 'shows the check of a page Plume made under the box', () => {
		window.plumeData = { pageEdit: { postId: 1 }, pageCheck: {} };
		const Sidebar = mockPlugin.render;
		act( () => {
			root.render( <Sidebar /> );
		} );

		expect( container.querySelector( '.stub-page-check' ) ).not.toBeNull();
		delete window.plumeData;
	} );

	it.each( [
		[ 'on the page it was read for', 1, true ],
		[ 'on another post opened since', 2, false ],
	] )( 'offers the design %s', ( _, postId, shown ) => {
		window.plumeData = { pageDesign: { postId: 1, kept: true } };
		mockEditor.postId = postId;
		const Sidebar = mockPlugin.render;
		act( () => {
			root.render( <Sidebar /> );
		} );

		expect( !! container.querySelector( '.stub-design-panel' ) ).toBe(
			shown
		);
		delete window.plumeData;
	} );

	it( 'gives each post a fresh chat', () => {
		const Sidebar = mockPlugin.render;
		mockEditor.postId = 2;
		act( () => {
			root.render( <Sidebar /> );
		} );

		expect( mockEditor.miniChatMounts ).toEqual( [ 1, 2 ] );
	} );
} );
