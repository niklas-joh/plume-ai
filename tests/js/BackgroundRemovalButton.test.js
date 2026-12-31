/**
 * The "Remove background" button in a picture's details.
 *
 * @see src/background/index.js
 */
import apiFetch from '@wordpress/api-fetch';
import '../../src/background';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const settle = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

/**
 * The button as PHP draws it.
 *
 * @param {number} connect 1 where the click connects the site first.
 */
const draw = ( connect = 0 ) => {
	document.body.innerHTML = `<div><button type="button" class="plume-remove-background" data-id="12" data-connect="${ connect }">Remove background</button><p class="plume-remove-background__status"></p></div>`;
	return {
		button: document.querySelector( 'button' ),
		status: document.querySelector( 'p' ),
	};
};

const window_ = ( mode, { id = 'library', multiple = false } = {} ) => {
	const library = { add: jest.fn() };
	const selection = { add: jest.fn(), reset: jest.fn(), multiple };
	const attachment = { fetch: jest.fn( () => Promise.resolve() ) };
	window.wp = {
		media: {
			attachment: jest.fn( () => attachment ),
			frame: {
				options: { mode },
				state: () => ( {
					id,
					get: ( key ) => ( { library, selection } )[ key ],
				} ),
			},
		},
	};
	return { library, selection, attachment };
};

afterEach( () => {
	delete window.wp;
	apiFetch.mockReset();
} );

it( 'asks once, then links to the new picture and selects it in the media window', async () => {
	const { library, selection, attachment } = window_();
	apiFetch.mockResolvedValue( { id: 34, url: 'https://site.test/edit/34' } );
	const { button, status } = draw();

	button.click();
	button.click();
	await settle();

	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toEqual( {
		path: '/plume/v1/images/background',
		method: 'POST',
		data: { attachment_id: 12, connect: false },
	} );
	expect( status.querySelector( 'a' ).href ).toBe( 'https://site.test/edit/34' );
	expect( library.add ).toHaveBeenCalledWith( attachment, { at: 0 } );
	expect( selection.reset ).toHaveBeenCalledWith( [ attachment ] );
} );

it( 'leaves the selection alone in the Media Library grid', async () => {
	const { library, selection } = window_( [ 'grid', 'edit' ] );
	apiFetch.mockResolvedValue( { id: 34, url: 'https://site.test/edit/34' } );

	draw().button.click();
	await settle();

	expect( library.add ).toHaveBeenCalled();
	expect( selection.reset ).not.toHaveBeenCalled();
} );

it( 'keeps what is already picked where several can be', async () => {
	const { selection, attachment } = window_( undefined, {
		multiple: 'add',
	} );
	apiFetch.mockResolvedValue( { id: 34, url: 'https://site.test/edit/34' } );

	draw().button.click();
	await settle();

	expect( selection.add ).toHaveBeenCalledWith( attachment );
	expect( selection.reset ).not.toHaveBeenCalled();
} );

it( 'does not put the new picture into a gallery being edited', async () => {
	const { library, selection } = window_( undefined, {
		id: 'gallery-edit',
	} );
	apiFetch.mockResolvedValue( { id: 34, url: 'https://site.test/edit/34' } );

	draw().button.click();
	await settle();

	expect( library.add ).not.toHaveBeenCalled();
	expect( selection.reset ).not.toHaveBeenCalled();
} );

it( 'says why it failed and can be tried again', async () => {
	apiFetch.mockRejectedValue( { message: 'Try again tomorrow.' } );
	const { button, status } = draw( 1 );

	button.click();
	await settle();

	expect( apiFetch.mock.calls[ 0 ][ 0 ].data.connect ).toBe( true );
	expect( status.textContent ).toBe( 'Try again tomorrow.' );
	expect( button.disabled ).toBe( false );
} );
