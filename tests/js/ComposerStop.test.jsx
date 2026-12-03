/**
 * Composer while a streamed reply runs: Send becomes Stop.
 *
 * @see src/admin/components/Chat/Composer.jsx
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import Composer from '../../src/admin/components/Chat/Composer';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);
jest.mock( '../../src/admin/components/Chat/ContextPicker', () => () => null );
// The shared stub drops `label`; keep it as the accessible name here.
jest.mock( '@wordpress/components', () => {
	const React = require( 'react' );
	return {
		Button: ( { children, onClick, disabled, className, label } ) =>
			React.createElement(
				'button',
				{ onClick, disabled, className, 'aria-label': label },
				children
			),
	};
} );

describe( 'Composer — Stop', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	function render( props ) {
		return act( async () => {
			root.render(
				<Composer
					onSend={ jest.fn() }
					isLoading
					attachedPost={ null }
					onAttach={ jest.fn() }
					onDetach={ jest.fn() }
					{ ...props }
				/>
			);
		} );
	}

	it( 'shows a focusable Stop button labelled "Stop generating"', async () => {
		const onStop = jest.fn();
		await render( { isRunning: true, onStop } );
		const stop = container.querySelector( '.plume-composer__stop' );
		expect( stop.getAttribute( 'aria-label' ) ).toBe( 'Stop generating' );
		expect( stop.disabled ).toBe( false );
		expect( container.querySelector( '[aria-label="Send (Enter)"]' ) ).toBeNull();
		await act( async () => stop.click() );
		expect( onStop ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'Enter does not send while a reply runs', async () => {
		const onSend = jest.fn();
		await render( { isRunning: true, isLoading: false, onSend } );
		const textarea = container.querySelector( '.plume-composer__input' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( textarea, 'Next question' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			textarea.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
			);
		} );
		expect( onSend ).not.toHaveBeenCalled();
	} );

	it( 'returns focus to the message box when the run ends', async () => {
		await render( { isRunning: true } );
		const stop = container.querySelector( '.plume-composer__stop' );
		stop.focus();
		await render( { isRunning: false, isLoading: false } );
		expect( document.activeElement ).toBe(
			container.querySelector( '.plume-composer__input' )
		);
		expect(
			container.querySelector( '[aria-label="Send (Enter)"]' )
		).not.toBeNull();
	} );
} );
