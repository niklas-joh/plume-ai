/**
 * The Chat and Draft tabs of a phone.
 */
import React, { act } from 'react';
import DraftTabs, {
	TAB_IDS,
	useDraftTabs,
} from '../../src/admin/components/Chat/DraftTabs';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

function Tabs( { planId } ) {
	const { tab, unseen, select } = useDraftTabs( planId, true );
	return <DraftTabs tab={ tab } unseen={ unseen } onSelect={ select } />;
}

describe( 'the tabs beside a new post draft', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	const show = ( planId ) =>
		act( async () => root.render( <Tabs planId={ planId } /> ) );
	const tab = ( name ) =>
		container.querySelector( `#${ TAB_IDS[ name ].tab }` );
	const isOpen = ( name ) =>
		tab( name ).getAttribute( 'aria-selected' ) === 'true';
	const press = ( element ) => act( async () => element.click() );

	it( 'opens the first draft and moves to its tab', async () => {
		await show( null );
		await show( 'p1' );

		expect( isOpen( 'draft' ) ).toBe( true );
		expect( container.ownerDocument.activeElement ).toBe( tab( 'draft' ) );
	} );

	it( 'leaves the person in the chat for a later version, and marks the Draft tab', async () => {
		await show( 'p1' );
		await press( tab( 'chat' ) );

		await show( 'p2' );

		expect( isOpen( 'chat' ) ).toBe( true );
		expect( tab( 'draft' ).textContent ).toBe( 'Draft, new version' );

		await press( tab( 'draft' ) );
		expect( tab( 'draft' ).textContent ).toBe( 'Draft' );
	} );

	it( 'is moved through with the arrow keys', async () => {
		await show( 'p1' );

		await act( async () => {
			tab( 'draft' ).dispatchEvent(
				new KeyboardEvent( 'keydown', {
					key: 'ArrowLeft',
					bubbles: true,
				} )
			);
		} );

		expect( isOpen( 'chat' ) ).toBe( true );
		expect( container.ownerDocument.activeElement ).toBe( tab( 'chat' ) );
	} );
} );
