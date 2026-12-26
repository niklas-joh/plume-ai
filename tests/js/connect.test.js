/**
 * Unit tests for connectPlume().
 *
 * @see src/admin/home/connect.js
 */
import apiFetch from '@wordpress/api-fetch';
import { connectPlume } from '../../src/admin/home/connect';

jest.mock( '@wordpress/api-fetch' );

afterEach( () => jest.resetAllMocks() );

describe( 'connectPlume', () => {
	it( 'returns ready:true when the server reports status "ready"', async () => {
		apiFetch.mockResolvedValue( { status: 'ready', message: 'Connected.' } );
		const result = await connectPlume();
		expect( result.ready ).toBe( true );
	} );

	it( 'passes the server message through when present', async () => {
		apiFetch.mockResolvedValue( { status: 'ready', message: 'All good.' } );
		const { message } = await connectPlume();
		expect( message ).toBe( 'All good.' );
	} );

	it( 'returns ready:false for a non-ready status', async () => {
		apiFetch.mockResolvedValue( { status: 'pending', message: 'Site not verified.' } );
		const result = await connectPlume();
		expect( result.ready ).toBe( false );
		expect( result.message ).toBe( 'Site not verified.' );
	} );

	it( 'returns ready:false and a fallback message when apiFetch throws', async () => {
		apiFetch.mockRejectedValue( new Error( 'network error' ) );
		const result = await connectPlume();
		expect( result.ready ).toBe( false );
		expect( result.message ).toBe( 'Could not connect just now.' );
	} );

	it( 'returns ready:false and a fallback message when the result is null', async () => {
		apiFetch.mockResolvedValue( null );
		const result = await connectPlume();
		expect( result.ready ).toBe( false );
		expect( result.message ).toBe( 'Could not connect just now.' );
	} );

	it( 'includes share_usage in the request when shareUsage is provided', async () => {
		apiFetch.mockResolvedValue( { status: 'ready' } );
		await connectPlume( true );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { data: expect.objectContaining( { share_usage: true } ) } )
		);
	} );

	it( 'omits share_usage when shareUsage is not provided', async () => {
		apiFetch.mockResolvedValue( { status: 'ready' } );
		await connectPlume();
		const callData = apiFetch.mock.calls[ 0 ][ 0 ].data;
		expect( callData ).not.toHaveProperty( 'share_usage' );
	} );

	it( 'sends the route it is given', async () => {
		apiFetch.mockResolvedValue( { status: 'refused', message: 'No.' } );
		const result = await connectPlume( undefined, 'connected' );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			route: 'connected',
		} );
		expect( result ).toEqual( {
			ready: false,
			status: 'refused',
			message: 'No.',
		} );
	} );

	it( 'says nothing for a success without a message', async () => {
		apiFetch.mockResolvedValue( { status: 'ready', message: '' } );
		expect( ( await connectPlume() ).message ).toBe( '' );
	} );

	it( 'uses the managed route by default', async () => {
		apiFetch.mockResolvedValue( { status: 'ready' } );
		await connectPlume();
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/connection',
				method: 'POST',
				data: expect.objectContaining( { route: 'managed' } ),
			} )
		);
	} );
} );
