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

it( 'goes round the changed line of a list, not the whole list', () => {
	place( 'list', 100 );
	const list = document.querySelector( '[data-id="list"]' );
	list.innerHTML = '<ul><li></li><li></li></ul>';
	list.querySelectorAll( 'li' ).forEach( ( row, index ) => {
		row.className = 'elementor-icon-list-item';
		row.getBoundingClientRect = () => ( {
			left: 40,
			top: 100 + index * 50,
			right: 240,
			bottom: 120 + index * 50,
			width: 200,
			height: 20,
		} );
	} );

	markElements( document, [ 'list:1' ] );

	expect( lines()[ 0 ].style.top ).toBe( '140px' );
	expect( lines()[ 0 ].style.height ).toBe( '40px' );
} );

it( 'goes just outside the whole of a new part, newer elements too', () => {
	place( 'a', 100 );
	document
		.querySelector( '[data-id="a"]' )
		.setAttribute( 'data-interaction-id', 'newer' );
	delete document.querySelector( '[data-interaction-id="newer"]' ).dataset.id;

	markElements( document, [ '+newer' ] );

	// 6 px outside its edge, where one round words is 10 px outside them.
	expect( lines()[ 0 ].style.top ).toBe( '94px' );
	expect( lines()[ 0 ].style.height ).toBe( '52px' );
} );
