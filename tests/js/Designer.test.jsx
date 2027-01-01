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
import { chosen, design, designChoice } from './helpers/designChoice';

const PREVIEWS = {
	clear: '/?plume_sample=clear',
	magazine: '/?plume_sample=magazine',
	mosaic: '/?plume_sample=mosaic',
};
const CHOICE = designChoice( { design: 'magazine', previews: PREVIEWS } );
const MINE = design( 'd0123456789', {
	name: 'Nursery',
	saved: true,
	style: 'mosaic',
	corners: 'square',
} );
// What someone who may keep designs is told, with one design already kept.
const KEEPER = {
	...CHOICE,
	canSave: true,
	colours: [ { slug: 'accent-2', name: 'Plum', hex: '#503aa8' } ],
	designs: [ MINE, ...CHOICE.designs ],
};

describe( 'DesignButton', () => {
	let container;
	let root;
	mountRoot( ( view ) => ( { container, root } = view ) );

	const render = () =>
		act( () => {
			root.render(
				<DesignButton name="Mosaic" swatch="#123456" onClick={ () => {} } />
			);
		} );

	it( 'names the design in use and says that it can be changed', () => {
		render();

		const button = container.querySelector( 'button' );
		expect( button.getAttribute( 'aria-label' ) ).toBe(
			'Design: Mosaic. Change design'
		);
		expect( button.textContent ).toBe( 'Design:Mosaic' );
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
		apiFetch
			.mockResolvedValueOnce( CHOICE )
			.mockResolvedValueOnce( chosen( 'mosaic' ) );
		await render();
		expect( checked() ).toBe( 'magazine' );
		expect( container.textContent ).toContain( 'uses no credits' );

		await act( async () => radios()[ 2 ].click() );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		await press( 'Use this design' );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/plume/v1/design-choice',
			method: 'POST',
			data: { design: 'mosaic' },
		} );
		expect( onUsed ).toHaveBeenCalledWith(
			'mosaic',
			{ name: 'Mosaic', swatch: '#111' }
		);
		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'shows what a style looks like when the AI designs it, not only the ready-made one', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		await render( {
			designForMe: {
				uses_credits: true,
				examples: { magazine: '/design-magazine.webp' },
			},
			onDesign: () => {},
		} );
		expect( container.querySelector( 'img[src$=".webp"]' ) ).toBeNull();

		await press( 'Designed for you: example' );

		const image = container.querySelector( 'img[src$=".webp"]' );
		expect( image.getAttribute( 'src' ) ).toBe( '/design-magazine.webp' );
		expect( image.alt ).toBe(
			'An example page designed in the Magazine style'
		);

		// A style there is no example of shows the ready-made one, with nothing to switch.
		await act( async () => radios()[ 1 ].click() );
		expect( button( 'Designed for you: example' ) ).toBeUndefined();
		expect( container.querySelector( 'img[src$=".webp"]' ) ).toBeNull();
	} );

	const LOOKS = [
		{ feel: 'theme', name: 'My theme', picture: '/theme.webp' },
		{ feel: 'playful', name: 'Playful', picture: '/playful.webp' },
	];
	const radio = ( value ) =>
		container.querySelector( `[type="radio"][value="${ value }"]` );

	it( 'offers the looks with the AI’s design, and a look brings its own colours and fonts', async () => {
		const onDesign = jest.fn();
		apiFetch.mockResolvedValueOnce( CHOICE );
		// jsdom measures everything as nothing, and a frame waits to be measured.
		const width = jest
			.spyOn( window.HTMLElement.prototype, 'clientWidth', 'get' )
			.mockReturnValue( 600 );
		await render( {
			designForMe: {
				examples: { magazine: '/design-magazine.webp' },
				feels: LOOKS,
				fonts: true,
			},
			onDesign,
		} );
		expect( radio( 'playful' ) ).toBeNull();

		await press( 'Designed for you: example' );
		expect( radio( 'theme' ).checked ).toBe( true );
		expect( radio( 'playful' ).parentElement.textContent ).toBe(
			'Playful'
		);

		await act( async () => radio( 'playful' ).click() );
		// The example is the sample page, drawn in the look's colours and fonts.
		expect(
			container
				.querySelector( '.plume-designer__preview iframe:last-of-type' )
				.getAttribute( 'src' )
		).toBe( '/?plume_sample=magazine&plume_feel=playful&plume_wide=1' );
		// There is nothing ready-made in that look, so it cannot be used as it is.
		expect( button( 'Use this design' ) ).toBeUndefined();
		await press( 'Design it for me' );

		expect( onDesign ).toHaveBeenCalledWith(
			'magazine',
			{ colours: false, fonts: false, header: true },
			'playful'
		);

		// Back at the ready-made one, where no look is shown, none is asked for.
		await press( 'Ready-made' );
		expect( button( 'Use this design' ) ).toBeDefined();
		await press( 'Design it for me' );

		expect( onDesign ).toHaveBeenLastCalledWith(
			'magazine',
			{ colours: true, fonts: true, header: true },
			'theme'
		);
		width.mockRestore();
	} );

	it( 'marks the look that suits the business, and picks none of them', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		await render( {
			selected: 'surprise',
			designForMe: {
				feels: [
					LOOKS[ 0 ],
					{ feel: 'painted', name: 'Painted', picture: '/p.webp' },
					LOOKS[ 1 ],
				],
				suggested: 'playful',
			},
		} );

		expect( radio( 'playful' ).parentElement.textContent ).toBe(
			'PlayfulSuggested'
		);
		expect( radio( 'theme' ).parentElement.textContent ).toBe( 'My theme' );
		expect( radio( 'theme' ).checked ).toBe( true );
		// It comes straight after the theme's own, where a narrow screen shows it.
		expect(
			Array.from(
				container.querySelectorAll( '.plume-designer__feels input' ),
				( input ) => input.value
			)
		).toEqual( [ 'theme', 'playful', 'painted' ] );
	} );

	it( 'keeps the theme’s fonts for a look where none can be added', async () => {
		const onDesign = jest.fn();
		apiFetch.mockResolvedValueOnce( CHOICE );
		await render( {
			selected: 'surprise',
			designForMe: { feels: LOOKS, fonts: false },
			onDesign,
		} );

		await act( async () => radio( 'playful' ).click() );
		await press( 'Design it for me' );

		expect( onDesign ).toHaveBeenCalledWith(
			'surprise',
			{ colours: false, fonts: true, header: true },
			'playful'
		);
	} );

	it( 'changes an open page without changing the design for new pages', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		const apply = jest.fn().mockResolvedValue();
		await render( { selected: 'clear', page: { apply } } );

		await act( async () => radios()[ 2 ].click() );
		await press( 'Change to Mosaic' );

		expect( apply ).toHaveBeenCalledWith( 'mosaic' );
		// Only the list of designs was asked for: nothing was kept.
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( onUsed ).not.toHaveBeenCalled();
		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'stays open and says why when the page could not be changed', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		const apply = jest
			.fn()
			.mockRejectedValue( new Error( 'The page was edited.' ) );
		await render( { selected: 'clear', page: { apply } } );

		await press( 'Change to Clear' );

		expect( container.textContent ).toContain( 'The page was edited.' );
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'selects a design when its picture is pressed', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		await render( { selected: 'clear' } );
		expect( checked() ).toBe( 'clear' );

		await act( async () =>
			container.querySelectorAll( '.plume-designer__item' )[ 2 ].click()
		);

		expect( checked() ).toBe( 'mosaic' );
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
			`${ PREVIEWS.magazine }&plume_wide=1`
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

		expect( radios() ).toHaveLength( CHOICE.designs.length );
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

		expect( checked() ).toBe( 'magazine' );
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

	// The radios of the adjustments, by what is written beside them.
	const option = ( label ) =>
		[ ...container.querySelectorAll( '.plume-adjust__group label' ) ].find(
			( found ) => label === found.textContent
		);
	const adjust = ( label ) =>
		act( async () => option( label ).querySelector( 'input' ).click() );
	const pick = ( id ) =>
		act( async () =>
			container.querySelector( `[type="radio"][value="${ id }"]` ).click()
		);
	// Opens the adjustments where they take the designs' place, as in jsdom.
	const openAdjustments = () => press( 'Adjust colour, corners and more' );
	const typeName = ( value ) =>
		act( async () => {
			const input = container.querySelector( 'input[type="text"]' );
			Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set.call( input, value );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
	const sent = () => apiFetch.mock.calls.at( -1 )[ 0 ];

	it( 'offers no adjustments to someone who cannot keep designs', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		await render();

		expect( button( 'Adjust colour, corners and more' ) ).toBeUndefined();
		expect( container.textContent ).not.toContain( 'Your designs' );
	} );

	it( 'previews an adjustment without saving it', async () => {
		apiFetch.mockResolvedValueOnce( KEEPER );
		const width = jest
			.spyOn( window.HTMLElement.prototype, 'clientWidth', 'get' )
			.mockReturnValue( 600 );
		await render( { selected: 'mosaic' } );
		await openAdjustments();

		await adjust( 'Round' );
		await adjust( 'Plum' );
		await adjust( 'Roomy' );

		expect(
			[ ...container.querySelectorAll( '.plume-designer__preview iframe' ) ]
				.at( -1 )
				.getAttribute( 'src' )
		).toBe(
			`${ PREVIEWS.mosaic }&plume_colour=accent-2&plume_corners=round&plume_spacing=roomy&plume_wide=1`
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		width.mockRestore();
	} );

	it( 'saves an adjusted design under a free name and uses it', async () => {
		const made = design( 'dabcdefghij', {
			name: 'My Mosaic',
			saved: true,
			style: 'mosaic',
			corners: 'round',
		} );
		apiFetch
			.mockResolvedValueOnce( KEEPER )
			.mockResolvedValueOnce( {
				id: made.id,
				designs: [ MINE, made, ...CHOICE.designs ],
			} )
			.mockResolvedValueOnce( {
				design: made.id,
				name: 'My Mosaic',
				swatch: '#111',
			} );
		await render( { selected: 'mosaic' } );
		await openAdjustments();
		await adjust( 'Round' );
		// Choosing what the look already does is no adjustment.
		await adjust( 'Large' );
		await adjust( 'Regular' );

		await press( 'Save and use' );

		expect( apiFetch.mock.calls[ 1 ][ 0 ] ).toEqual( {
			path: '/plume/v1/page-designs',
			method: 'POST',
			data: {
				name: 'My Mosaic',
				style: 'mosaic',
				colour: '',
				corners: 'round',
				spacing: '',
				headings: '',
			},
		} );
		expect( sent().data ).toEqual( { design: made.id } );
		expect( onUsed ).toHaveBeenCalledWith(
			made.id,
			{ name: 'My Mosaic', swatch: '#111' }
		);
	} );

	it( 'does not use a design that could not be saved', async () => {
		apiFetch
			.mockResolvedValueOnce( KEEPER )
			.mockRejectedValueOnce( { message: 'That name is taken.' } );
		await render( { selected: 'mosaic' } );
		await openAdjustments();
		await adjust( 'Round' );
		await typeName( 'Nursery' );

		await press( 'Save and use' );

		expect( container.textContent ).toContain( 'That name is taken.' );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'changes a saved design, or keeps it and saves a copy', async () => {
		apiFetch.mockResolvedValueOnce( KEEPER ).mockResolvedValue( {
			id: MINE.id,
			designs: KEEPER.designs,
		} );
		await render( { selected: MINE.id } );
		await openAdjustments();
		await adjust( 'Soft' );

		await press( 'Save changes' );
		expect( sent().path ).toBe( `/plume/v1/page-designs/${ MINE.id }` );
		expect( sent().data.corners ).toBe( 'soft' );

		await press( 'Save as a new design' );
		expect( sent().path ).toBe( '/plume/v1/page-designs' );
		expect( sent().data.name ).toBe( 'Nursery 2' );
	} );

	it( 'asks before deleting a saved design', async () => {
		const onChanged = jest.fn();
		apiFetch
			.mockResolvedValueOnce( { ...KEEPER, design: MINE.id } )
			.mockResolvedValueOnce( { id: MINE.id, designs: CHOICE.designs } );
		await render( { onChanged } );
		await openAdjustments();

		await press( 'Delete' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		await press( 'Delete design' );

		expect( sent() ).toEqual( {
			path: `/plume/v1/page-designs/${ MINE.id }`,
			method: 'DELETE',
		} );
		// The design it was based on takes its place, and the opener is told
		// what its own design is now.
		expect( container.textContent ).toContain( 'Adjust Mosaic' );
		expect( onChanged ).toHaveBeenCalledWith( 'clear', {
			name: 'Clear',
			swatch: '#111',
		} );
	} );

	it( 'falls back to the person’s design where the one asked for has gone', async () => {
		apiFetch.mockResolvedValueOnce( CHOICE );
		await render( { selected: 'dgone000000' } );

		expect( checked() ).toBe( 'magazine' );
	} );
} );
