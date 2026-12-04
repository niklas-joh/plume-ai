/**
 * MessageList during a streamed run.
 *
 * @see src/admin/components/Chat/MessageList.jsx
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import MessageList from '../../src/admin/components/Chat/MessageList';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

describe( 'MessageList — streaming', () => {
	let container;
	let root;

	beforeEach( () => {
		jest.useFakeTimers();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		jest.useRealTimers();
	} );

	const render = ( props ) =>
		act( () => {
			root.render(
				<MessageList
					messages={ [ { role: 'user', content: 'Hi' } ] }
					isLoading
					{ ...props }
				/>
			);
		} );
	const status = () => container.querySelectorAll( '[role="status"]' );

	it( 'keeps one polite status region and puts the step label in it', () => {
		render( { stepLabel: 'Reading your post…' } );
		expect( status() ).toHaveLength( 1 );
		expect( status()[ 0 ].getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( status()[ 0 ].textContent ).toBe( 'Reading your post…' );
		// The step label replaces the timed text: no stage change after 8 s.
		act( () => jest.advanceTimersByTime( 9000 ) );
		expect( status()[ 0 ].textContent ).toBe( 'Reading your post…' );
	} );

	it( 'keeps the timed waiting text until run.open', () => {
		render( { stepLabel: null } );
		expect( status()[ 0 ].textContent ).toBe( 'Thinking…' );
		act( () => jest.advanceTimersByTime( 8000 ) );
		expect( status()[ 0 ].textContent ).toBe( 'Still working on it…' );
	} );

	it( 'renders streamed text in a busy bubble that is not a live region', () => {
		render( { stepLabel: '', streamingText: '**Bold** start' } );
		const bubble = container.querySelector( '.plume-bubble--streaming' );
		expect( bubble.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( bubble.hasAttribute( 'role' ) ).toBe( false );
		expect( bubble.hasAttribute( 'aria-live' ) ).toBe( false );
		expect( bubble.querySelector( 'strong' ).textContent ).toBe( 'Bold' );
		expect( container.querySelector( '.plume-spinner' ) ).toBeNull();
		expect( status() ).toHaveLength( 1 );
	} );

	it( 'says the announcement once the run has ended', () => {
		render( { isLoading: false, announcement: 'Reply ready' } );
		expect( status()[ 0 ].textContent ).toBe( 'Reply ready' );
		expect( container.querySelector( '.plume-bubble--streaming' ) ).toBeNull();
	} );

	it( 'shows the stream note under the conversation', () => {
		render( {
			isLoading: false,
			streamNote: { kind: 'stopped', text: 'Stopped' },
		} );
		expect(
			container.querySelector( '.plume-stream-note--stopped' ).textContent
		).toBe( 'Stopped' );
	} );
} );
