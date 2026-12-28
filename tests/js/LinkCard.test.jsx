/**
 * The card that leads from a chat reply to a Plume screen.
 *
 * @see src/admin/components/Chat/LinkCard.jsx
 */
import React from 'react';
import { act } from 'react';
import LinkCard from '../../src/admin/components/Chat/LinkCard';
import MessageBubble from '../../src/admin/components/Chat/MessageBubble';
import mountRoot from './helpers/mountRoot';

const CARD = {
	title: 'Your old address is in 15 places.',
	from: '14 Mill Lane',
	to: '3 Station Road',
	button: 'See the changes',
	url: 'https://example.test/wp-admin/admin.php?page=plume-changes',
	note: 'About 5 credits',
};

let container;
let root;
mountRoot( ( view ) => ( { container, root } = view ) );

const render = ( card ) =>
	act( () => {
		root.render( <LinkCard card={ card } /> );
	} );

it( 'shows what is old and new, and one link to the screen', () => {
	render( CARD );

	expect( container.querySelector( 'del' ).textContent ).toBe( CARD.from );
	expect( container.textContent ).toContain( CARD.to );
	expect( container.textContent ).toContain( CARD.note );
	const links = container.querySelectorAll( 'a' );
	expect( links ).toHaveLength( 1 );
	expect( links[ 0 ].getAttribute( 'href' ) ).toBe( CARD.url );
	expect( links[ 0 ].textContent ).toBe( CARD.button );
} );

it( 'is only the button when there is nothing to compare', () => {
	render( { button: CARD.button, url: CARD.url } );

	expect( container.textContent ).toBe( CARD.button );
} );

it( 'reads the reply above the card as plain words, not Markdown', () => {
	const content = '[Sign in again](https://example.org/x)';
	act( () => {
		root.render(
			<MessageBubble
				message={ { role: 'assistant', content, link_card: CARD } }
			/>
		);
	} );

	expect( container.textContent ).toContain( content );
	expect( container.querySelectorAll( 'a' ) ).toHaveLength( 1 );
} );
