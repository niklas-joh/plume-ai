/**
 * Unit tests for the past-chats dialog.
 *
 * @see src/admin/home/HistoryModal.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import HistoryModal from '../../src/admin/home/HistoryModal';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

describe( 'HistoryModal', () => {
	let container;
	let root;
	const handlers = {};

	beforeEach( () => {
		handlers.onSelect = jest.fn();
		handlers.onDelete = jest.fn();
		handlers.onClose = jest.fn();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	const render = ( conversations ) =>
		act( () => {
			root.render(
				<HistoryModal
					conversations={ conversations }
					activeId={ null }
					{ ...handlers }
				/>
			);
		} );

	const click = ( selector ) =>
		act( () => {
			container.querySelector( selector ).click();
		} );

	it( 'lists chats under a title, and opens or closes on request', () => {
		render( [ { id: 3, title: 'Spring ideas' } ] );

		expect(
			container
				.querySelector( '[role="dialog"]' )
				.getAttribute( 'aria-label' )
		).toBe( 'History' );

		click( '.plume-conv-item__body' );
		expect( handlers.onSelect ).toHaveBeenCalledWith( 3 );

		click( '[aria-label="Close"]' );
		expect( handlers.onClose ).toHaveBeenCalled();
	} );

	it( 'deletes only after a confirmation', () => {
		render( [ { id: 3, title: 'Spring ideas' } ] );

		click( '[aria-label="Delete conversation: Spring ideas"]' );
		expect( handlers.onDelete ).not.toHaveBeenCalled();

		click( '[aria-label="Confirm delete conversation: Spring ideas"]' );
		expect( handlers.onDelete ).toHaveBeenCalledWith( 3 );
	} );

	it( 'says when there are none', () => {
		render( [] );

		expect( container.textContent ).toContain( 'No conversations yet.' );
	} );
} );
