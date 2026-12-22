/**
 * Unit tests for the starter and date a "Write a post" link puts in the address.
 *
 * @see src/admin/components/Chat/starterFromUrl.js
 */
import { consumeStarterFromUrl } from '../../src/admin/components/Chat/starterFromUrl';

const PAGE = '/wp-admin/admin.php?page=plume';

const visit = ( query ) =>
	window.history.replaceState( {}, '', `${ PAGE }${ query }` );

describe( 'consumeStarterFromUrl', () => {
	it( 'takes the starter and date once, and drops a prompt that came with them', () => {
		visit(
			'&plume_starter=write_post&schedule_at=2026-12-24T09%3A00&plume_prompt=Buy+now'
		);

		expect( consumeStarterFromUrl( true ) ).toEqual( {
			date: '2026-12-24T09:00',
		} );
		expect( window.location.search ).toBe( '?page=plume' );
		expect( consumeStarterFromUrl( true ) ).toBeNull();
	} );

	it( 'keeps the starter and leaves a bad date out', () => {
		visit( '&plume_starter=write_post&schedule_at=2026-02-30T09%3A00' );

		expect( consumeStarterFromUrl( true ) ).toEqual( { date: '' } );
	} );

	it.each( [
		[ 'an unknown starter', 'delete_all', true ],
		[ 'someone who may not have a post drafted', 'write_post', false ],
	] )(
		'refuses %s and leaves the prompt to be read',
		( _, asked, canDraft ) => {
			visit( `&plume_starter=${ asked }&plume_prompt=Hello` );

			expect( consumeStarterFromUrl( canDraft ) ).toBeNull();
			expect( window.location.search ).toBe(
				'?page=plume&plume_prompt=Hello'
			);
		}
	);
} );
