/**
 * Unit tests for MessageList's waiting state.
 *
 * @see src/admin/components/Chat/MessageList.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { recordUpgradeClick } from '../../src/shared/telemetry';
import MessageList from '../../src/admin/components/Chat/MessageList';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock( '../../src/shared/telemetry', () => ( {
	...jest.requireActual( '../../src/shared/telemetry' ),
	recordUpgradeClick: jest.fn(),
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

describe( 'MessageList, the line about changing a detail everywhere', () => {
	let container;
	let root;

	const LINE = 'Is the old one on other pages too?';
	const changed = ( id, over = {} ) => ( {
		id,
		role: 'assistant',
		content: `Changed ${ id }.`,
		post_actions: [
			{
				action: 'post_updated',
				post_id: id,
				title: `Page ${ id }`,
				edit_url: '#',
				pro_hint: 'admin.php?page=plume-settings#plume-plan',
			},
		],
		...over,
	} );

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {} );
		recordUpgradeClick.mockReset();
	} );

	const show = ( messages ) =>
		act( () => {
			root.render(
				<MessageList messages={ messages } isLoading={ false } />
			);
		} );

	const lines = () => container.querySelectorAll( '.plume-pro-hint' );

	it( 'shows it on the newest reply that swapped a detail, and only there', () => {
		show( [
			changed( 1 ),
			changed( 2 ),
			{ id: 3, role: 'assistant', content: 'Anything else?' },
		] );

		expect( lines() ).toHaveLength( 1 );
		expect( lines()[ 0 ].textContent ).toContain( LINE );
		expect(
			lines()[ 0 ].closest( '.plume-bubble' ).textContent
		).toContain( 'Changed 2.' );
	} );

	it( 'shows it under a change still to be applied', () => {
		show( [
			{
				id: 1,
				role: 'assistant',
				content: 'Here is the change.',
				edit_card: {
					id: 7,
					title: 'Contact',
					request: 'New number',
					edit_url: '#',
					pro_hint: 'admin.php?page=plume-settings#plume-plan',
				},
			},
		] );

		expect( lines() ).toHaveLength( 1 );
	} );

	it( 'says nothing while a page card has its own line in the chat', () => {
		show( [
			{
				id: 1,
				role: 'assistant',
				content: 'Your page.',
				page_card: { id: 'abc', title: 'Contact us', sections: 3 },
			},
			changed( 2 ),
		] );

		expect( container.textContent ).not.toContain( LINE );
	} );

	it( 'records the click, and stays closed once closed', async () => {
		show( [ changed( 1 ), changed( 2 ) ] );

		act( () => lines()[ 0 ].querySelector( 'a' ).click() );
		expect( recordUpgradeClick ).toHaveBeenCalledWith(
			'chat_contact',
			'chat'
		);

		await act( async () =>
			container.querySelector( '[aria-label="Close"]' ).click()
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/chat/contact-hint',
			method: 'POST',
		} );

		// An older reply still carries the link it was given before the close.
		show( [ changed( 1 ) ] );
		expect( container.textContent ).not.toContain( LINE );
	} );
} );
