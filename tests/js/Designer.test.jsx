/**
 * Unit tests for the design button and the designer it opens.
 *
 * @see src/admin/components/Design/DesignerModal.jsx
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import DesignButton from '../../src/admin/components/Design/DesignButton';
import DesignerModal from '../../src/admin/components/Design/DesignerModal';
import mountRoot from './helpers/mountRoot';

const PREVIEWS = {
	clear: '/?plume_sample=clear',
	editorial: '/?plume_sample=editorial',
	bold: '/?plume_sample=bold',
};
const CHOICE = { design: 'editorial', swatch: '#123456', previews: PREVIEWS };

describe( 'DesignButton', () => {
	let container;
	let root;
	mountRoot( ( view ) => ( { container, root } = view ) );

	afterEach( () => delete window.matchMedia );

	const render = () =>
		act( () => {
			root.render(
				<DesignButton design="bold" swatch="#123456" onClick={ () => {} } />
			);
		} );

	it( 'names the design in use and says that it can be changed', () => {
		render();

		const button = container.querySelector( 'button' );
		expect( button.getAttribute( 'aria-label' ) ).toBe(
			'Design: Bold. Change design'
		);
		expect( button.textContent ).toBe( 'Design:Bold' );
	} );

	it( 'shows the name alone on a phone', () => {
		window.matchMedia = () => ( {
			matches: true,
			addEventListener: () => {},
			removeEventListener: () => {},
		} );

		render();

		expect( container.querySelector( 'button' ).textContent ).toBe( 'Bold' );
	} );
} );

describe( 'DesignerModal', () => {
	let container;
	let root;
	const onUsed = jest.fn();
	const onClose = jest.fn();
	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		onUsed.mockReset();
		onClose.mockReset();
	} );

	const render = ( props = {} ) =>
		act( async () => {
			root.render(
				<DesignerModal
					onUsed={ onUsed }
					onClose={ onClose }
					{ ...props }
				/>
			);
		} );

	const radios = () => [ ...container.querySelectorAll( '[type="radio"]' ) ];
	const checked = () => radios().find( ( radio ) => radio.checked )?.value;
	const button = ( label ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( found ) => label === found.textContent
		);
	const press = ( label ) => act( async () => button( label ).click() );

	it( 'opens on the design in use and keeps nothing until it is used', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE ).mockResolvedValueOnce( {} );
		await render();
		expect( checked() ).toBe( 'editorial' );
		expect( container.textContent ).toContain( 'uses no credits' );

		await act( async () => radios()[ 2 ].click() );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		await press( 'Use this design' );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/plume/v1/design-choice',
			method: 'POST',
			data: { design: 'bold' },
		} );
		expect( onUsed ).toHaveBeenCalledWith( 'bold', '#123456' );
		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'selects a design when its picture is pressed', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		await render( { selected: 'clear' } );
		expect( checked() ).toBe( 'clear' );

		await act( async () =>
			container.querySelectorAll( '.plume-designer__item' )[ 2 ].click()
		);

		expect( checked() ).toBe( 'bold' );
	} );

	it( 'previews the picked design in a frame that runs no script', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		// jsdom measures everything as nothing, and a frame waits to be measured.
		const width = jest
			.spyOn( window.HTMLElement.prototype, 'clientWidth', 'get' )
			.mockReturnValue( 600 );
		await render();

		const large = () =>
			container.querySelector( '.plume-designer__preview iframe' );
		// A wide frame says so, for themes that pick their header by device.
		expect( large().getAttribute( 'src' ) ).toBe(
			`${ PREVIEWS.editorial }&plume_wide=1`
		);
		expect( large().getAttribute( 'sandbox' ) ).toBe( 'allow-same-origin' );

		await act( async () => radios()[ 0 ].click() );

		expect( large().getAttribute( 'src' ) ).toBe(
			`${ PREVIEWS.clear }&plume_wide=1`
		);
		width.mockRestore();
	} );

	it( 'drops a sample that is not one, and promises nothing for a saved draft', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		const width = jest
			.spyOn( window.HTMLElement.prototype, 'clientWidth', 'get' )
			.mockReturnValue( 600 );
		await render( { changesDraft: true } );

		// jsdom's frame holds an empty page, so what loads in it is not the sample.
		await act( async () =>
			container
				.querySelectorAll( 'iframe' )
				.forEach( ( frame ) => frame.dispatchEvent( new Event( 'load' ) ) )
		);

		expect( container.querySelector( 'iframe' ) ).toBeNull();
		expect( container.textContent ).toContain(
			'This design could not be previewed.'
		);
		expect( container.textContent ).not.toContain( 'before you save it' );
		width.mockRestore();
	} );

	it( 'gives up on a sample only once it has been on screen', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		const seen = [];
		window.IntersectionObserver = class {
			constructor( callback ) {
				seen.push( () => callback( [ { isIntersecting: true } ] ) );
			}
			observe() {}
			disconnect() {}
		};
		jest.useFakeTimers();
		await render();
		const failed = () =>
			container.textContent.includes( 'could not be previewed' );

		await act( async () => jest.advanceTimersByTime( 60000 ) );
		expect( failed() ).toBe( false );

		await act( async () => seen.forEach( ( show ) => show() ) );
		await act( async () => jest.advanceTimersByTime( 20000 ) );
		expect( failed() ).toBe( true );

		jest.useRealTimers();
		delete window.IntersectionObserver;
	} );

	it( 'gives the names alone where previews cannot be drawn', async () => {
		apiFetch.mockResolvedValueOnce( { ...CHOICE, previews: {} } );
		await render();

		expect( radios() ).toHaveLength( 3 );
		expect( container.querySelector( 'iframe' ) ).toBeNull();
		expect( container.textContent ).toContain(
			'Previews are not available on this site.'
		);
		expect( container.textContent ).not.toContain( 'Shown in your theme' );
	} );

	it( 'says why the designs could not be read and tries again', async () => {
		apiFetch
			.mockRejectedValueOnce( { message: 'Something broke.' } )
			.mockResolvedValueOnce( CHOICE );
		await render();
		expect( container.textContent ).toContain( 'Something broke.' );
		expect(
			button( 'Use this design' ).getAttribute( 'aria-disabled' )
		).toBe( 'true' );

		await press( 'Try again' );

		expect( checked() ).toBe( 'editorial' );
	} );

	it( 'stays open and says why when the choice is not kept', async () => {
		apiFetch
			.mockResolvedValueOnce( CHOICE )
			.mockRejectedValueOnce( { message: 'Not saved.' } );
		await render();

		await press( 'Use this design' );

		expect( container.textContent ).toContain( 'Not saved.' );
		expect( onUsed ).not.toHaveBeenCalled();
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'keeps nothing when cancelled', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		await render();

		await press( 'Cancel' );

		expect( onClose ).toHaveBeenCalled();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );
} );
