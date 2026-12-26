/**
 * The question asked before something is replaced or removed.
 *
 * @see src/shared/ConfirmModal.jsx
 */
import React from 'react';
import { act } from 'react';
import ConfirmModal from '../../src/shared/ConfirmModal';
import mountRoot from './helpers/mountRoot';

describe( 'ConfirmModal', () => {
	let container;
	let root;
	let onConfirm;
	let onCancel;

	mountRoot( ( view ) => ( { container, root } = view ) );

	const render = ( props ) =>
		act( () => {
			root.render(
				<ConfirmModal
					title="Replace it?"
					confirmLabel="Replace"
					onConfirm={ onConfirm }
					onCancel={ onCancel }
					{ ...props }
				>
					The old text goes.
				</ConfirmModal>
			);
		} );
	const click = ( name ) =>
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find(
					( b ) =>
						( b.getAttribute( 'aria-label' ) ?? b.textContent ) ===
						name
				)
				.click();
		} );

	beforeEach( () => {
		onConfirm = jest.fn();
		onCancel = jest.fn();
		render();
	} );

	it( 'is a dialog named by the question, saying what happens', () => {
		const dialog = container.querySelector( '[role="dialog"]' );
		expect( dialog.getAttribute( 'aria-label' ) ).toBe( 'Replace it?' );
		expect( dialog.textContent ).toContain( 'The old text goes.' );
	} );

	it( 'goes on only from the confirm button', () => {
		click( 'Replace' );

		expect( onConfirm ).toHaveBeenCalledTimes( 1 );
		expect( onCancel ).not.toHaveBeenCalled();
	} );

	it.each( [ 'Cancel', 'Close' ] )( 'backs out on %s', ( name ) => {
		click( name );

		expect( onCancel ).toHaveBeenCalledTimes( 1 );
		expect( onConfirm ).not.toHaveBeenCalled();
	} );
} );
