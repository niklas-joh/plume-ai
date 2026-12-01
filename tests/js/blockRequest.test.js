/**
 * Unit tests for the throwaway-conversation helper behind block rewrites.
 *
 * @see src/editor/inline/blockRequest.js
 */
import apiFetch from '@wordpress/api-fetch';
import {
	askAboutBlock,
	fixedPrompt,
	OUTPUT_RULE,
} from '../../src/editor/inline/blockRequest';

const callsTo = ( path, method ) =>
	apiFetch.mock.calls.filter(
		( [ args ] ) => args.path === path && args.method === method
	);

describe( 'askAboutBlock', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'never links the conversation or the message to a post', async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.endsWith( '/messages' ) ? { content: 'New' } : { id: 4 }
			)
		);

		await expect(
			askAboutBlock( { title: 'T', prompt: 'P' } )
		).resolves.toBe( 'New' );

		const [ [ create ] ] = callsTo( '/plume/v1/conversations', 'POST' );
		const [ [ message ] ] = callsTo(
			'/plume/v1/conversations/4/messages',
			'POST'
		);
		expect( create.data ).toEqual( { title: 'T' } );
		expect( create.data ).not.toHaveProperty( 'post_id' );
		expect( message.data ).toEqual( {
			content: 'P',
			surface: 'editor_block',
		} );
		expect( message.data ).not.toHaveProperty( 'context_post_id' );
	} );

	it( 'deletes the conversation on success and on failure', async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			path.endsWith( '/messages' )
				? Promise.reject( { message: 'Nope.' } )
				: Promise.resolve( { id: 4 } )
		);
		await expect(
			askAboutBlock( { title: 'T', prompt: 'P' } )
		).rejects.toEqual( { message: 'Nope.' } );
		expect( callsTo( '/plume/v1/conversations/4', 'DELETE' ).length ).toBe(
			1
		);
	} );

	it( 'throws when the reply is empty and still cleans up', async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve( path.endsWith( '/messages' ) ? {} : { id: 4 } )
		);
		await expect(
			askAboutBlock( { title: 'T', prompt: 'P' } )
		).rejects.toThrow( 'The AI returned no text' );
		expect( callsTo( '/plume/v1/conversations/4', 'DELETE' ).length ).toBe(
			1
		);
	} );

	it( 'does not delete anything when the conversation was never created', async () => {
		apiFetch.mockRejectedValue( { message: 'Down.' } );
		await expect(
			askAboutBlock( { title: 'T', prompt: 'P' } )
		).rejects.toEqual( { message: 'Down.' } );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'fixedPrompt', () => {
	it( 'ends with the output rule and a blank line', () => {
		expect( fixedPrompt( 'shorten' ) ).toBe(
			`Shorten the following content while preserving the key message. ${ OUTPUT_RULE }\n\n`
		);
	} );
} );
