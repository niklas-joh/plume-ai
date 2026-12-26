/**
 * @see src/admin/components/Chat/useDrawerResize.js
 */
import { act } from 'react';
import useDrawerResize from '../../src/admin/components/Chat/useDrawerResize';
import mountRoot from './helpers/mountRoot';

global.IS_REACT_ACT_ENVIRONMENT = true;

function Drawer() {
	const { drawerWidth, handleResizeKeyDown } = useDrawerResize();
	return (
		<button type="button" onKeyDown={ handleResizeKeyDown }>
			{ drawerWidth }
		</button>
	);
}

describe( 'useDrawerResize', () => {
	let container;
	let root;
	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => window.localStorage.clear() );
	afterEach( () => jest.restoreAllMocks() );

	function press( key ) {
		act( () => {
			container
				.querySelector( 'button' )
				.dispatchEvent(
					new KeyboardEvent( 'keydown', { key, bubbles: true } )
				);
		} );
		return Number( container.textContent );
	}

	it.each( [
		[ 'left to right', false, 'ArrowLeft' ],
		[ 'right to left', true, 'ArrowRight' ],
	] )(
		'widens with the arrow that points away from the drawer, %s',
		( name, rtl, key ) => {
			jest.spyOn(
				require( '@wordpress/i18n' ),
				'isRTL'
			).mockReturnValue( rtl );
			act( () => root.render( <Drawer /> ) );
			const before = Number( container.textContent );

			expect( press( key ) ).toBe( before + 20 );
		}
	);
} );
