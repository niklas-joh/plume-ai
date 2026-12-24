/**
 * Unit tests for the home's notice that own keys are ending.
 *
 * @see src/admin/home/OwnKeyNotice.jsx
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import OwnKeyNotice from '../../src/admin/home/OwnKeyNotice';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	Notice: ( { children, onRemove } ) => (
		<div role="status">
			{ children }
			<button onClick={ onRemove }>Dismiss</button>
		</div>
	),
} ) );

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const NOTICE = { kind: 'claude', message: 'Keys are ending.', choose: true };
const SETTINGS = 'https://example.test/wp-admin/admin.php?page=plume-settings';

describe( 'OwnKeyNotice', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( null );
	} );

	function render( notice ) {
		act( () => {
			root.render(
				<OwnKeyNotice notice={ notice } settingsUrl={ SETTINGS } />
			);
		} );
	}

	it( 'shows the notice with the way to Settings, and nothing without one', () => {
		render( null );
		expect( container.textContent ).toBe( '' );

		render( NOTICE );
		expect( container.textContent ).toContain( 'Keys are ending.' );
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			SETTINGS
		);
	} );

	it( 'stays away once dismissed, and shows again when the site changes', async () => {
		render( NOTICE );

		await act( async () => {
			container.querySelector( 'button' ).click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/connection/notice',
			method: 'POST',
			data: { kind: 'claude' },
		} );
		expect( container.textContent ).toBe( '' );

		render( { ...NOTICE, kind: 'claude-pro' } );
		expect( container.textContent ).toContain( 'Keys are ending.' );
	} );
} );
