/**
 * Unit tests for the assistant-message builders next to toAssistantMessage().
 *
 * @see src/admin/components/Chat/turnResult.js
 */
import fs from 'fs';
import path from 'path';
import {
	toAppliedPlanMessage,
	toErrorMessage,
} from '../../src/admin/components/Chat/turnResult';

describe( 'toAppliedPlanMessage', () => {
	it( 'builds the "changes applied" message with a post_updated action', () => {
		expect(
			toAppliedPlanMessage( {
				changes: 'Updated the intro.',
				editUrl: 'https://example.test/edit',
				postId: 7,
			} )
		).toEqual( {
			role: 'assistant',
			content: 'Updated the intro.',
			post_actions: [
				{
					action: 'post_updated',
					post_id: 7,
					post_type: 'post',
					edit_url: 'https://example.test/edit',
				},
			],
		} );
	} );

	it( 'falls back to empty strings for a missing summary or link', () => {
		const message = toAppliedPlanMessage( { postId: 3 } );

		expect( message.content ).toBe( '' );
		expect( message.post_actions[ 0 ].edit_url ).toBe( '' );
	} );
} );

describe( 'toErrorMessage', () => {
	it( 'builds an error bubble that is not an out-of-credits one by default', () => {
		const message = toErrorMessage( 'Nope' );

		expect( message ).toEqual( {
			role: 'assistant',
			content: 'Nope',
			isError: true,
			outOfCredits: false,
		} );
		expect( message ).not.toHaveProperty( 'retry' );
	} );

	it( 'keeps the retry request when given one', () => {
		const retry = { content: 'Hi', contextPostId: 4 };

		expect( toErrorMessage( 'Nope', { retry } ).retry ).toBe( retry );
	} );

	it( 'keeps an explicit null retry (not retryable)', () => {
		expect( toErrorMessage( 'Nope', { retry: null } ) ).toHaveProperty(
			'retry',
			null
		);
	} );

	it( 'flags an out-of-credits error', () => {
		expect(
			toErrorMessage( 'Out', { outOfCredits: true } ).outOfCredits
		).toBe( true );
	} );
} );

describe( 'single source of assistant messages', () => {
	function sourceFiles( dir ) {
		return fs.readdirSync( dir, { withFileTypes: true } ).flatMap( ( e ) => {
			const full = path.join( dir, e.name );
			if ( e.isDirectory() ) {
				return sourceFiles( full );
			}
			return /\.jsx?$/.test( e.name ) ? [ full ] : [];
		} );
	}

	it( 'builds a role: assistant object nowhere but turnResult.js', () => {
		const src = path.resolve( __dirname, '../../src' );
		const allowed = path.join( src, 'admin/components/Chat/turnResult.js' );
		const offenders = sourceFiles( src ).filter(
			( file ) =>
				file !== allowed &&
				/role:\s*['"]assistant['"]/.test(
					fs.readFileSync( file, 'utf8' )
				)
		);

		expect( offenders ).toEqual( [] );
	} );
} );
