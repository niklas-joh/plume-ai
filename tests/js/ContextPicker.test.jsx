/**
 * Where focus goes when the post picker is closed with Escape.
 *
 * @see src/admin/components/Chat/ContextPicker.jsx
 */
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import Composer from '../../src/admin/components/Chat/Composer';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

// Stands for a starter row on the home, which opens the picker from outside.
function Screen() {
	const [ forced, setForced ] = useState( false );
	return (
		<>
			<button id="starter" onClick={ () => setForced( true ) }>
				Shorten a post
			</button>
			<Composer
				onSend={ jest.fn() }
				isLoading={ false }
				attachedPost={ null }
				onAttach={ jest.fn() }
				onDetach={ jest.fn() }
				forcePickerOpen={ forced }
				onPickerClose={ () => setForced( false ) }
			/>
		</>
	);
}

describe( 'ContextPicker — focus', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		act( () => root.render( <Screen /> ) );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		jest.useRealTimers();
		apiFetch.mockReset();
	} );

	const press = ( element ) =>
		act( () => {
			element.focus();
			element.click();
		} );

	const escape = () =>
		act( () => {
			document.activeElement.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true } )
			);
		} );

	const picker = () => container.querySelector( '.plume-context-picker' );

	it.each( [
		[ '"Add a post"', '.plume-composer__add' ],
		[ 'the starter that asked for a post', '#starter' ],
	] )( 'returns to %s after Escape', ( _, selector ) => {
		const opener = container.querySelector( selector );
		press( opener );
		expect( document.activeElement.className ).toBe(
			'plume-context-picker__input'
		);

		escape();

		expect( picker() ).toBeNull();
		expect( document.activeElement ).toBe( opener );
	} );

	it( 'returns to "Add a post" when the browser did not focus the opener', () => {
		const add = container.querySelector( '.plume-composer__add' );
		// Safari does not focus a button that is clicked: the focus is lost.
		act( () => {
			document.activeElement.blur();
			add.click();
		} );

		escape();

		expect( document.activeElement ).toBe( add );
	} );

	it( 'closes on Escape from a result too', async () => {
		jest.useFakeTimers();
		apiFetch.mockResolvedValue( [ { id: 5, title: 'Linen care' } ] );
		const add = container.querySelector( '.plume-composer__add' );
		press( add );
		const input = document.activeElement;
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( input, 'linen' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		act( () =>
			container.querySelector( '.plume-context-picker__item' ).focus()
		);

		escape();

		expect( picker() ).toBeNull();
		expect( document.activeElement ).toBe( add );
	} );
} );
