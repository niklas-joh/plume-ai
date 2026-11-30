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
import { createRoot } from 'react-dom/client';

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
	'@wordpress/edit-post',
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

jest.mock( '../../src/editor/components/MiniChat', () => {
	const { useEffect } = jest.requireActual( 'react' );
	return function StubMiniChat( { postId } ) {
		useEffect( () => {
			mockEditor.miniChatMounts.push( postId );
		}, [] ); // eslint-disable-line react-hooks/exhaustive-deps -- counts mounts only.
		return <div className="stub-mini-chat" />;
	};
} );
jest.mock( '../../src/editor/components/BlockActions', () => () => (
	<div className="stub-block-actions" />
) );
jest.mock( '../../src/editor/components/SeoPanel', () => () => (
	<div className="stub-seo-panel" />
) );

require( '../../src/editor/components/EditorSidebar' );

describe( 'EditorSidebar', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		const Sidebar = mockPlugin.render;
		act( () => {
			root.render( <Sidebar /> );
		} );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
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
		[ 'stub-mini-chat', 'stub-block-actions', 'stub-seo-panel' ].forEach(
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

	it( 'gives each post a fresh chat', () => {
		const Sidebar = mockPlugin.render;
		mockEditor.postId = 2;
		act( () => {
			root.render( <Sidebar /> );
		} );

		expect( mockEditor.miniChatMounts ).toEqual( [ 1, 2 ] );
	} );
} );
