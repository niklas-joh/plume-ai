/**
 * Unit tests for the page check beside a page Plume made.
 *
 * @see src/editor/page/PagePanel.jsx
 */
import React from 'react';
import { act } from 'react';
import PagePanel from '../../src/editor/page/PagePanel';
import mountRoot from './helpers/mountRoot';

let mockContent = '';
let mockWide = true;
let mockArea = 'edit-post/document';
const mockActions = {
	createNotice: jest.fn(),
	removeNotice: jest.fn(),
	openGeneralSidebar: jest.fn(),
};

jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( selector ) =>
			selector( () => ( {
				getEditedPostContent: () => mockContent,
				getActiveComplementaryArea: () => mockArea,
			} ) ),
		useDispatch: () => mockActions,
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/compose',
	() => ( { useViewportMatch: () => mockWide } ),
	{
		virtual: true,
	}
);
jest.mock(
	'@wordpress/editor',
	() => ( {
		PluginSidebar: ( { children } ) => <div>{ children }</div>,
		PluginDocumentSettingPanel: ( { children } ) => (
			<section>{ children }</section>
		),
		PluginPrePublishPanel: ( { children } ) => <aside>{ children }</aside>,
	} ),
	{ virtual: true }
);

const CHECK = {
	details: [
		{ label: 'Opening hours', text: '[opening hours]' },
		{ label: 'Street', text: 'Your street & town' },
	],
	links: [
		{ words: 'Book', url: 'https://example.test/book/', found: false },
		{ words: 'Us', url: 'https://example.org/', found: null },
	],
	leftOut: [],
	chatUrl: '/chat',
	binUrl: '',
};

describe( 'PagePanel', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		jest.clearAllMocks();
		mockWide = true;
		mockArea = 'edit-post/document';
		mockContent =
			'<!-- wp:paragraph --><p>Open [opening hours]</p><!-- /wp:paragraph -->' +
			'<p>Your <strong>street</strong> &amp; town</p>';
	} );

	const render = () =>
		act( () => {
			root.render( <PagePanel check={ CHECK } /> );
		} );

	const sidebar = () => container.querySelector( 'div' ).textContent;

	it( 'lists only the details still on the page', () => {
		render();
		expect( sidebar() ).toContain( 'Opening hours' );
		expect( sidebar() ).toContain( 'Street' );

		mockContent = '<p>Open 9 to 5</p><p>Your street &amp; town</p>';
		render();

		expect( sidebar() ).not.toContain( 'Opening hours' );
		expect( sidebar() ).toContain( 'Street' );
	} );

	it( 'flags a link on this site that leads nowhere', () => {
		render();

		expect( sidebar().match( /Not found on this site/g ) ).toHaveLength(
			1
		);
	} );

	it( 'opens nothing by itself on a page not opened from a Plume card', () => {
		const check = { opened: false, details: CHECK.details };
		act( () => {
			root.render( <PagePanel check={ check } canChange /> );
		} );
		mockWide = false;
		act( () => {
			root.render( <PagePanel check={ check } canChange /> );
		} );

		// The details sit in the page's settings instead, while any are left.
		expect( container.querySelector( 'section' ).textContent ).toContain(
			'Opening hours'
		);
		expect( container.querySelector( 'div > h3' ) ).toBeNull();
		expect( mockActions.openGeneralSidebar ).not.toHaveBeenCalled();
		expect( mockActions.createNotice ).not.toHaveBeenCalled();

		mockContent = '<p>All done</p>';
		act( () => {
			root.render( <PagePanel check={ check } canChange /> );
		} );
		expect( container.querySelector( 'section' ) ).toBeNull();
	} );

	it( 'waits for the editor to show its own sidebar first', () => {
		mockArea = undefined;
		render();
		expect( mockActions.openGeneralSidebar ).not.toHaveBeenCalled();

		mockArea = 'edit-post/document';
		render();
		expect( mockActions.openGeneralSidebar ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'opens beside the page where there is room', () => {
		render();

		expect( mockActions.openGeneralSidebar ).toHaveBeenCalledTimes( 1 );
		expect( mockActions.createNotice ).not.toHaveBeenCalled();
	} );

	it( 'says on a phone how many details are left, without covering the page', () => {
		mockWide = false;
		render();

		expect( mockActions.openGeneralSidebar ).not.toHaveBeenCalled();
		expect( mockActions.createNotice.mock.calls[ 0 ][ 1 ] ).toBe(
			'2 details to fill in before you publish.'
		);
	} );

	it( 'points to the chat once the details are filled in on a page that may be changed', () => {
		mockWide = false;
		mockContent = '<p>All done</p>';
		const asked = jest.fn( ( event ) => event.preventDefault() );
		window.addEventListener( 'plume:open-chat', asked );
		act( () => {
			root.render( <PagePanel check={ CHECK } canChange /> );
		} );

		const [ , , options ] = mockActions.createNotice.mock.calls[ 0 ];
		expect( options.actions[ 0 ].label ).toBe(
			'Ask Plume to change this page'
		);
		options.actions[ 0 ].onClick();
		window.removeEventListener( 'plume:open-chat', asked );

		expect( asked ).toHaveBeenCalled();
	} );
} );
