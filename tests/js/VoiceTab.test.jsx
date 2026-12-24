/**
 * Unit tests for VoiceTab. How its text is drafted and saved is in SettingsApp.test.jsx.
 *
 * @see src/admin/settings/VoiceTab.jsx
 */
import React from 'react';
import { act } from 'react';
import VoiceTab from '../../src/admin/settings/VoiceTab';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

describe( 'VoiceTab', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	const render = ( voice, dirty = false ) =>
		act( async () => {
			root.render(
				<VoiceTab
					values={ { site_voice: voice } }
					setDraft={ jest.fn() }
					disabled={ false }
					saveBar={ {
						dirty,
						saving: false,
						failed: false,
						onSave: jest.fn(),
					} }
				/>
			);
		} );

	const save = () =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent === 'Save changes'
		);

	it( 'labels the box and counts the characters as its help', async () => {
		await render( 'Warm.' );

		const box = container.querySelector( 'textarea' );
		expect( box.labels[ 0 ].textContent ).toBe( 'Your site’s voice' );
		expect(
			document.getElementById( box.getAttribute( 'aria-describedby' ) )
				.textContent
		).toBe( '5 / 2000 characters' );
	} );

	it( 'offers no save while nothing has changed', async () => {
		await render( 'Warm.' );

		expect( save().getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( container.textContent ).not.toContain(
			'You have unsaved changes.'
		);
	} );

	it( 'allows 2,000 characters exactly', async () => {
		await render( 'a'.repeat( 2000 ), true );

		expect( save().hasAttribute( 'aria-disabled' ) ).toBe( false );
	} );
} );
