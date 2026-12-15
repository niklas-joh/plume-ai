/**
 * Unit tests for the "Browse everything" directory.
 *
 * @see src/admin/dashboard/HomeCategories.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import HomeCategories from '../../src/admin/dashboard/HomeCategories';

// The package's "browser" export condition points at an ES module that Jest
// cannot parse, so load its CommonJS build. This keeps a wrong icon name failing.
jest.mock( 'lucide-react', () =>
	jest.requireActual(
		'../../node_modules/lucide-react/dist/cjs/lucide-react.js'
	)
);

const BASE = 'https://example.test/wp-admin/';
const CATEGORIES = [
	{ id: 'content', title: 'Content', description: 'Write and improve.' },
	{ id: 'images', title: 'Images', description: 'Create pictures.' },
];
const ACTIONS = [
	[ 'write-post', 'content', 'pen-line', 'generator' ],
	[ 'review-seo', 'content', 'list-checks', 'seo_list' ],
	[ 'create-image', 'images', 'image-plus', 'images' ],
].map( ( [ id, category, icon, step ] ) => ( {
	id,
	category,
	icon,
	step,
	title: `Title of ${ id }`,
	description: `Description of ${ id }.`,
	url: `${ BASE }admin.php?page=${ id }&filter=missing`,
} ) );
const FIRST = ACTIONS[ 0 ];

describe( 'HomeCategories', () => {
	let container;
	let root;

	const render = ( props = { categories: CATEGORIES, actions: ACTIONS } ) =>
		act( () => root.render( <HomeCategories { ...props } /> ) );
	const links = () => container.querySelectorAll( 'a.plume-home-action' );
	const only = ( action ) => ( {
		categories: CATEGORIES,
		actions: [ { ...FIRST, ...action } ],
	} );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'groups links by category under one landmark', () => {
		render();
		const heading = container.querySelector( 'h2' );
		expect( heading.textContent ).toBe( 'Browse everything' );
		expect( container.querySelectorAll( 'section' ) ).toHaveLength( 1 );
		expect(
			container
				.querySelector( 'section' )
				.getAttribute( 'aria-labelledby' )
		).toBe( heading.id );
		expect(
			[ ...container.querySelectorAll( 'h3' ) ].map(
				( h ) => h.textContent
			)
		).toEqual( [ 'Content', 'Images' ] );
		expect(
			[ ...container.querySelectorAll( '.plume-home-cat__desc' ) ].map(
				( p ) => p.textContent
			)
		).toEqual( [ 'Write and improve.', 'Create pictures.' ] );
		expect( container.querySelectorAll( 'ul > li > a' ) ).toHaveLength( 3 );
	} );

	it( 'names a link by its title and describes it by its description', () => {
		render();
		const text = ( id ) => document.getElementById( id ).textContent;
		links().forEach( ( link, index ) => {
			expect( text( link.getAttribute( 'aria-labelledby' ) ) ).toBe(
				ACTIONS[ index ].title
			);
			expect( text( link.getAttribute( 'aria-describedby' ) ) ).toBe(
				ACTIONS[ index ].description
			);
		} );
		render( only( { description: '' } ) );
		expect( links()[ 0 ].hasAttribute( 'aria-describedby' ) ).toBe( false );
	} );

	it.each( [
		[ 'no props', {} ],
		[ 'no actions', { categories: CATEGORIES } ],
		[
			'an action in an unlisted category',
			{ categories: [ CATEGORIES[ 1 ] ], actions: [ FIRST ] },
		],
	] )( 'renders nothing for %s', ( _label, props ) => {
		render( props );
		expect( container.innerHTML ).toBe( '' );
	} );

	it.each( [
		[ 'an https URL', `${ BASE }admin.php?page=x&filter=missing`, true ],
		[ 'an http URL', 'http://example.test/x', true ],
		[ 'a root relative path', '/wp-admin/edit.php', true ],
		[ 'a protocol relative URL', '//evil.example', false ],
		[ 'a backslash form', '/\\evil.example', false ],
		[ 'a tab form', '/\t/evil.example', false ],
		[ 'a newline form', '/\n/evil.example', false ],
		[ 'a script URL', 'javascript:alert(1)', false ],
		[ 'a data URL', 'data:text/html,x', false ],
		[ 'a bare path', 'admin.php?page=x', false ],
		[ 'an empty string URL', '', false ],
		[ 'a missing URL', undefined, false ],
	] )( 'handles %s', ( _label, url, kept ) => {
		render( only( { url } ) );
		expect( links() ).toHaveLength( kept ? 1 : 0 );
		// A category left with no link is not drawn either.
		expect( container.querySelectorAll( 'h3' ) ).toHaveLength(
			kept ? 1 : 0
		);
	} );

	it.each( [
		[ 'pen-line', 'pen-line' ],
		[ 'refresh-cw', 'refresh-cw' ],
		[ 'search', 'search' ],
		[ 'list-checks', 'list-checks' ],
		[ 'image-plus', 'image-plus' ],
		[ 'constructor', 'sparkles' ],
	] )( 'draws the %s icon as %s', ( icon, drawn ) => {
		render( only( { icon } ) );
		expect(
			links()[ 0 ]
				.querySelector( '.plume-home-action__icon svg' )
				.getAttribute( 'class' )
		).toContain( `lucide-${ drawn }` );
	} );

	it( 'draws an icon and a chevron, with a fallback for an unknown icon key', () => {
		render( only( { icon: 'constructor' } ) );
		const link = links()[ 0 ];
		expect(
			link.querySelector( '.plume-home-action__icon svg' )
		).not.toBeNull();
		expect(
			link.querySelector( 'svg.plume-home-action__go' )
		).not.toBeNull();
	} );

	it.each( [
		[ 'generator', 'generator' ],
		[ 'open_editor', 'open_editor' ],
		[ 'seo', 'seo' ],
		[ 'seo_list', 'seo_list' ],
		[ 'images', 'images' ],
		[ 'chat', 'chat' ],
		[ 'settings', 'settings' ],
		[ 'dashboard', 'dashboard' ],
		[ 'generic', 'generic' ],
		[ 'made_up', 'generic' ],
	] )( 'records a click with step %s as %s', ( step, expected ) => {
		render( only( { step } ) );
		const stop = ( event ) => event.preventDefault();
		document.addEventListener( 'click', stop );
		act( () => links()[ 0 ].click() );
		document.removeEventListener( 'click', stop );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
			path: '/plume/v1/telemetry/event',
			method: 'POST',
			data: {
				event: 'next_step_click',
				props: {
					surface: 'admin_dashboard',
					step: expected,
					trigger: 'briefing',
				},
			},
		} );
	} );

	describe( 'pins and opens', () => {
		it( 'shows no pin button unless the screen can save one', () => {
			render( { categories: CATEGORIES, actions: ACTIONS } );
			expect( container.querySelector( '.plume-home-pin' ) ).toBeNull();
		} );

		it( 'reports the pin and the open for the action it belongs to', () => {
			const onTogglePin = jest.fn();
			const onOpen = jest.fn();
			render( { categories: CATEGORIES, actions: ACTIONS, pinned: [ 'review-seo' ], onTogglePin, onOpen } );
			const pins = container.querySelectorAll( '.plume-home-pin' );
			expect( pins ).toHaveLength( 3 );
			expect( [ ...pins ].map( ( pin ) => pin.getAttribute( 'aria-pressed' ) ) ).toEqual( [ 'false', 'true', 'false' ] );
			expect( pins[ 1 ].getAttribute( 'aria-label' ) ).toBe( 'Unpin Title of review-seo' );
			expect( pins[ 0 ].getAttribute( 'aria-label' ) ).toBe( 'Pin Title of write-post' );
			act( () => pins[ 0 ].click() );
			expect( onTogglePin ).toHaveBeenCalledWith( 'write-post' );
			links()[ 2 ].addEventListener( 'click', ( event ) => event.preventDefault() );
			act( () => links()[ 2 ].click() );
			expect( onOpen ).toHaveBeenCalledWith( ACTIONS[ 2 ] );
		} );

		it( 'keeps the pin button outside the link, so a link is not a button', () => {
			render( { categories: CATEGORIES, actions: ACTIONS, pinned: [], onTogglePin: jest.fn() } );
			expect( container.querySelectorAll( 'a button' ) ).toHaveLength( 0 );
		} );
	} );
} );
