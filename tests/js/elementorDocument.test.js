/**
 * The line round what changed on a framed Elementor page.
 *
 * @see src/admin/components/Chat/elementorDocument.js
 */
import { markElements } from '../../src/admin/components/Chat/elementorDocument';

// jsdom lays nothing out, so each element is given its place.
function place( id, top ) {
	const element = document.createElement( 'div' );
	element.dataset.id = id;
	element.getBoundingClientRect = () => ( {
		left: 40,
		top,
		right: 340,
		bottom: top + 40,
		width: 300,
		height: 40,
	} );
	document.body.appendChild( element );
}

const lines = () => document.querySelectorAll( '.plume-draft-outline' );

beforeEach( () => {
	document.body.innerHTML = '';
	lines().forEach( ( line ) => line.remove() );
} );

it( 'draws one orange line round neighbours and another further down', () => {
	place( 'a', 100 );
	place( 'b', 160 );
	place( 'c', 600 );

	markElements( document, [ 'c', 'a', 'b' ] );

	expect( lines() ).toHaveLength( 2 );
	expect( lines()[ 0 ].style.top ).toBe( '90px' );
	expect( lines()[ 0 ].style.height ).toBe( '120px' );
	expect( lines()[ 0 ].style.borderColor ).toBe( 'rgb(217, 85, 43)' );
	expect( lines()[ 0 ].getAttribute( 'aria-hidden' ) ).toBe( 'true' );
} );

it( 'draws nothing where nothing changed', () => {
	place( 'a', 100 );

	markElements( document, [ 'gone' ] );

	expect( lines() ).toHaveLength( 0 );
} );
