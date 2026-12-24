/**
 * A tab left open does not save over a change made to the page from chat.
 *
 * @see src/editor/pageGuard.js
 */
import apiFetch from '@wordpress/api-fetch';
import { addFilter } from '@wordpress/hooks';
import watchPage from '../../src/editor/pageGuard';

const mockNotices = { last: null };
const mockOpen = { id: 7, type: 'page', listener: null };

jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );
jest.mock(
	'@wordpress/data',
	() => ( {
		select: () => ( {
			getCurrentPostId: () => mockOpen.id,
			getCurrentPostType: () => mockOpen.type,
		} ),
		dispatch: () => ( {
			createNotice: ( status, message, options ) => {
				mockNotices.last = { message, options };
			},
			removeNotice: () => {
				mockNotices.last = null;
			},
		} ),
		subscribe: ( listener ) => {
			mockOpen.listener = listener;
		},
	} ),
	{ virtual: true }
);

const newestIs = ( id ) =>
	apiFetch.mockResolvedValue( { copies: id ? [ { id } ] : [] } );

describe( 'watchPage', () => {
	let save;

	beforeAll( () => {
		watchPage( 7, 'none' );
		save = addFilter.mock.calls[ 0 ][ 2 ];
	} );

	beforeEach( () => apiFetch.mockReset() );

	it( 'lets the page be saved while nothing has changed it', async () => {
		newestIs( null );

		await expect( save( { title: 'Mine' } ) ).resolves.toEqual( {
			title: 'Mine',
		} );
	} );

	it( 'stops a save after a change from chat, until the person keeps their version', async () => {
		newestIs( 'copy1' );

		await expect( save( {} ) ).rejects.toThrow( 'changed from Plume' );
		expect( mockNotices.last.message ).toContain( 'changed from Plume' );

		mockNotices.last.options.actions
			.find( ( action ) => action.label === 'Keep my version' )
			.onClick();

		await expect( save( {} ) ).resolves.toEqual( {} );
	} );

	it( 'does not stop a save when the server cannot be asked', async () => {
		apiFetch.mockRejectedValue( new Error( 'offline' ) );

		await expect( save( {} ) ).resolves.toEqual( {} );
	} );

	it( 'reads a page opened later, and leaves an ordinary post alone', async () => {
		newestIs( null );

		Object.assign( mockOpen, { id: 8, type: 'post' } );
		mockOpen.listener();
		await expect( save( {} ) ).resolves.toEqual( {} );
		expect( apiFetch ).not.toHaveBeenCalled();

		Object.assign( mockOpen, { id: 9, type: 'page' } );
		mockOpen.listener();
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/pages/9/page-copies',
		} );
	} );
} );
