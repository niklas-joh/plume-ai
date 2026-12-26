/**
 * The card chat shows for a change made in the page editor.
 *
 * @see src/admin/components/Chat/EditPageCard.jsx
 */
import React from 'react';
import { act } from 'react';
import EditPageCard from '../../src/admin/components/Chat/EditPageCard';
import mountRoot from './helpers/mountRoot';

const CARD = {
	id: 7,
	title: 'Visit us',
	request: 'We open at 10 now',
	edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
};

let container;
let root;
mountRoot( ( view ) => ( { container, root } = view ) );

const render = ( card ) =>
	act( () => {
		root.render( <EditPageCard card={ card } /> );
	} );

it( 'links to the page and leaves the request for the editor on the way', () => {
	window.sessionStorage.clear();
	// jsdom cannot go anywhere.
	container.addEventListener( 'click', ( e ) => e.preventDefault() );

	render( CARD );
	const link = container.querySelector( 'a' );
	expect( link.getAttribute( 'href' ) ).toBe( CARD.edit_url );
	expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).toBeNull();
	act( () => link.click() );

	expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).toBe(
		'We open at 10 now'
	);
} );

it( 'offers nothing once the page cannot be changed', () => {
	render( { ...CARD, edit_url: '' } );

	expect( container.querySelector( 'a, button' ) ).toBeNull();
	expect( container.textContent ).toContain( 'cannot be changed from here' );
} );
