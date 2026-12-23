/**
 * Unit tests for MessageList's waiting state.
 *
 * @see src/admin/components/Chat/MessageList.jsx
 */
import React from 'react';
import { act } from 'react';
import MessageList from '../../src/admin/components/Chat/MessageList';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

describe( 'MessageList — waiting for a reply', () => {
	let container;
	let root;

	beforeAll( () => {
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	const status = () => container.querySelector( '[role="status"]' );

	it( 'keeps one status region mounted, empty while idle', () => {
		act( () => {
			root.render( <MessageList messages={ [] } isLoading={ false } /> );
		} );

		// Screen readers only announce changes to a live region that already
		// exists, so it must be there before the first message is sent.
		expect( status() ).not.toBeNull();
		expect( status().getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( status().textContent ).toBe( '' );
	} );

	it( 'says what is happening, and more as the wait gets longer', () => {
		act( () => {
			root.render( <MessageList messages={ [] } isLoading={ true } /> );
		} );
		expect( status().textContent ).toBe( 'Thinking…' );

		act( () => {
			jest.advanceTimersByTime( 8000 );
		} );
		expect( status().textContent ).toBe( 'Still working on it…' );

		act( () => {
			jest.advanceTimersByTime( 17000 );
		} );
		expect( status().textContent ).toContain( 'up to a minute' );
	} );

	it( 'starts from the first message again for the next reply', () => {
		act( () => {
			root.render( <MessageList messages={ [] } isLoading={ true } /> );
		} );
		act( () => {
			jest.advanceTimersByTime( 30000 );
		} );
		act( () => {
			root.render( <MessageList messages={ [] } isLoading={ false } /> );
		} );
		expect( status().textContent ).toBe( '' );

		act( () => {
			root.render( <MessageList messages={ [] } isLoading={ true } /> );
		} );
		expect( status().textContent ).toBe( 'Thinking…' );
	} );
} );

describe( 'MessageList — scrolling to the newest message', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	it( 'scrolls only the list, never its ancestors', () => {
		const scrollIntoView = jest.fn();
		window.HTMLElement.prototype.scrollIntoView = scrollIntoView;
		// jsdom has no layout, so give the list a height to scroll to.
		const heightSpy = jest
			.spyOn( window.HTMLElement.prototype, 'scrollHeight', 'get' )
			.mockReturnValue( 500 );

		act( () => {
			root.render(
				<MessageList
					messages={ [ { role: 'user', content: 'Hi' } ] }
					isLoading={ false }
				/>
			);
		} );

		// scrollIntoView would also scroll the shell's clipped wrappers, which
		// on iOS left blank space under the conversation.
		expect( scrollIntoView ).not.toHaveBeenCalled();
		expect(
			container.querySelector( '.plume-messages' ).scrollTop
		).toBe( 500 );

		heightSpy.mockRestore();
	} );
} );
