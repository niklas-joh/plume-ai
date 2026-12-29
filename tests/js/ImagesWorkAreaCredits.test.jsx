/**
 * Unit tests for making pictures with Plume credits in ImagesWorkArea.
 *
 * @see src/images/ImagesWorkArea.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// ImagesWorkArea reads plumeData once, when the module loads, so it is set before
// the module is required (an import would be hoisted above this assignment).
global.window.plumeData = {
	settingsUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings',
	imageProvider: { ready: true, credits: 2 },
};
const ImagesWorkArea = require( '../../src/images/ImagesWorkArea' ).default;

const draft = ( letter ) => ( {
	images: [
		{
			draft_id: letter.repeat( 32 ),
			url: `http://example.test/${ letter }.jpg`,
		},
	],
} );

describe( 'ImagesWorkArea with Plume credits', () => {
	let container;
	let root;
	let answers;

	mountRoot( ( view ) => ( { container, root } = view ) );

	afterAll( () => {
		delete global.window.plumeData;
	} );

	beforeEach( async () => {
		answers = [];
		apiFetch.mockReset();
		apiFetch.mockImplementation(
			() =>
				new Promise( ( resolve, reject ) =>
					answers.push( { resolve, reject } )
				)
		);
		await act( async () => {
			root.render(
				<ImagesWorkArea
					post={ { id: 5, title: { rendered: 'Test Post' } } }
					onClose={ jest.fn() }
					onUpdate={ jest.fn() }
				/>
			);
		} );
	} );

	const generateButton = () =>
		[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
			b.textContent.startsWith( 'Generate' )
		);
	const change = ( field, value, prototype, event ) =>
		act( async () => {
			Object.getOwnPropertyDescriptor( prototype, 'value' ).set.call(
				field,
				value
			);
			field.dispatchEvent( new Event( event, { bubbles: true } ) );
		} );
	const generate = async () => {
		await change(
			container.querySelector( 'textarea' ),
			'A sunset over mountains',
			window.HTMLTextAreaElement.prototype,
			'input'
		);
		await act( async () => {
			generateButton().click();
		} );
	};
	const answer = ( number, how, value ) =>
		act( async () => {
			answers[ number ][ how ]( value );
		} );
	const pictures = () => container.querySelectorAll( 'input[type="radio"]' );

	it( 'names the price of the pictures asked for on the button', async () => {
		expect( generateButton().textContent ).toBe( 'Generate (4 credits)' );

		const count = [ ...container.querySelectorAll( 'select' ) ].find(
			( select ) => '2' === select.value
		);
		await change(
			count,
			'3',
			window.HTMLSelectElement.prototype,
			'change'
		);

		expect( generateButton().textContent ).toBe( 'Generate (6 credits)' );
	} );

	it( 'asks for the next picture once the last one is made, at the price shown', async () => {
		await generate();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
			expect.objectContaining( { count: 1, credits: 2 } )
		);

		await answer( 0, 'resolve', draft( 'a' ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( pictures() ).toHaveLength( 1 );

		await answer( 1, 'resolve', draft( 'b' ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( pictures() ).toHaveLength( 2 );
	} );

	it( 'asks for no more pictures after a failure, and says why', async () => {
		await generate();
		await answer( 0, 'reject', {
			code: 'picture_daily_limit',
			error: 'This site has made all its pictures for today.',
		} );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect(
			container.querySelector( '[data-status="error"]' ).textContent
		).toBe( 'This site has made all its pictures for today.' );
	} );

	it( 'keeps the pictures made before a failure, and says in one notice what is missing and why', async () => {
		await generate();
		await answer( 0, 'resolve', draft( 'a' ) );
		await answer( 1, 'reject', { error: 'Please try again.' } );

		expect( pictures() ).toHaveLength( 1 );
		expect(
			container.querySelector( '[data-status="warning"]' ).textContent
		).toContain( '1 of 2 images failed to generate. Please try again.' );
		expect( container.querySelector( '[data-status="error"]' ) ).toBeNull();
	} );

	it( 'shows the picture that was made and one credits notice when the credits end half way', async () => {
		await generate();
		await answer( 0, 'resolve', draft( 'a' ) );
		await answer( 1, 'reject', { code: 'rate_limit_exceeded' } );

		expect( pictures() ).toHaveLength( 1 );
		expect(
			container.querySelector( '[data-status="warning"]' ).textContent
		).toContain( '1 of 2 images failed to generate.' );
		expect(
			container.querySelectorAll( '.plume-credit-actions__own-key' )
		).toHaveLength( 1 );
		expect( container.querySelector( '[data-status="error"]' ) ).toBeNull();
	} );

	it( 'asks to check the credits when the site itself gave no answer', async () => {
		await generate();
		await answer( 0, 'reject', {
			code: 'invalid_json',
			message: 'The response is not a valid JSON response.',
		} );

		expect(
			container.querySelector( '[data-status="error"]' ).textContent
		).toBe(
			'The picture did not arrive. Check your credits before you try again.'
		);
	} );

	it( 'does not offer another picture AI when the credits ran out on writing the prompt', async () => {
		await act( async () => {
			[ ...container.querySelectorAll( 'button' ) ]
				.find( ( b ) => 'Write from post' === b.textContent )
				.click();
		} );
		await answer( 0, 'reject', { code: 'rate_limit_exceeded' } );

		expect(
			container.querySelector( '.plume-credit-actions__own-key' )
				.textContent
		).not.toBe( 'Use another picture AI' );
	} );

	it( 'offers another picture AI when the credits have run out', async () => {
		await generate();
		await answer( 0, 'reject', { code: 'rate_limit_exceeded' } );

		expect(
			container.querySelector( '.plume-credit-actions__own-key' )
				.textContent
		).toBe( 'Use another picture AI' );
	} );
} );
