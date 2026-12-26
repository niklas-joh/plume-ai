/**
 * Unit tests for the assistant-message builders next to toAssistantMessage().
 *
 * @see src/admin/components/Chat/turnResult.js
 */
import fs from 'fs';
import path from 'path';
import {
	toAssistantMessage,
	toAppliedPlanMessage,
	toErrorMessage,
	toUserMessage,
} from '../../src/admin/components/Chat/turnResult';

describe( 'toAssistantMessage', () => {
	it( 'passes role and basic fields through', () => {
		const msg = toAssistantMessage( {
			content: 'Hello',
			model: 'claude-3',
			model_label: 'Claude 3',
			credits: 5,
		} );
		expect( msg.role ).toBe( 'assistant' );
		expect( msg.content ).toBe( 'Hello' );
		expect( msg.model ).toBe( 'claude-3' );
		expect( msg.model_label ).toBe( 'Claude 3' );
		expect( msg.credits ).toBe( 5 );
	} );

	it( 'keeps the mark of a reply that stopped short', () => {
		expect(
			toAssistantMessage( { content: '', unfinished: true } ).unfinished
		).toBe( true );
		expect( toAssistantMessage( { content: '' } ) ).not.toHaveProperty(
			'unfinished'
		);
	} );

	it( 'keeps the steps of the turn', () => {
		const steps = [
			{ tool: 'get_post_content', label: 'Reading “Hi”', ok: true },
		];
		expect( toAssistantMessage( { content: '', steps } ).steps ).toEqual(
			steps
		);
	} );

	it( 'defaults steps to [] when missing or not an array', () => {
		expect( toAssistantMessage( { content: '' } ).steps ).toEqual( [] );
		expect(
			toAssistantMessage( { content: '', steps: 'x' } ).steps
		).toEqual( [] );
	} );

	it( 'keeps a stored id only when it is a positive number', () => {
		expect( toAssistantMessage( { content: '', id: 12 } ).id ).toBe( 12 );
		expect(
			toAssistantMessage( { content: '', id: 0 } )
		).not.toHaveProperty( 'id' );
		expect( toAssistantMessage( { content: '' } ) ).not.toHaveProperty(
			'id'
		);
	} );

	it( 'gives every built message its own local key', () => {
		const a = toAssistantMessage( { content: '' } );
		const b = toAssistantMessage( { content: '' } );
		const user = toUserMessage( 'Hi' );
		expect( a.localKey ).toMatch( /^local-\d+$/ );
		expect(
			new Set( [ a.localKey, b.localKey, user.localKey ] ).size
		).toBe( 3 );
		expect( user ).toEqual( {
			role: 'user',
			content: 'Hi',
			localKey: user.localKey,
		} );
	} );

	it( 'defaults post_actions to [] when missing', () => {
		expect( toAssistantMessage( { content: '' } ).post_actions ).toEqual(
			[]
		);
	} );

	it( 'defaults post_actions to [] for a non-array value', () => {
		expect(
			toAssistantMessage( { content: '', post_actions: null } )
				.post_actions
		).toEqual( [] );
	} );

	it( 'defaults pending_plan to null when absent', () => {
		expect( toAssistantMessage( { content: '' } ).pending_plan ).toBeNull();
	} );
} );

describe( 'toAppliedPlanMessage', () => {
	it( 'keeps the post as the server described it', () => {
		const postAction = {
			action: 'post_updated',
			post_id: 7,
			needs: [ 'seo' ],
		};

		expect(
			toAppliedPlanMessage( { changes: '', postId: 7, postAction } )
				.post_actions
		).toEqual( [ postAction ] );
	} );

	it( 'builds the "changes applied" message with a post_updated action', () => {
		expect(
			toAppliedPlanMessage( {
				changes: 'Updated the intro.',
				editUrl: 'https://example.test/edit',
				postId: 7,
			} )
		).toEqual( {
			localKey: expect.stringMatching( /^local-\d+$/ ),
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

	it( 'builds the message for a new post with a post_created action of its type', () => {
		expect(
			toAppliedPlanMessage( {
				changes: 'A short outline',
				editUrl: 'https://example.test/edit',
				postId: 7,
				planType: 'create',
				postType: 'page',
			} )
		).toEqual( {
			localKey: expect.stringMatching( /^local-\d+$/ ),
			role: 'assistant',
			content: 'A short outline',
			post_actions: [
				{
					action: 'post_created',
					post_id: 7,
					post_type: 'page',
					edit_url: 'https://example.test/edit',
				},
			],
		} );
	} );

	it( 'keeps the post type of an updated page', () => {
		const message = toAppliedPlanMessage( {
			postId: 7,
			postType: 'page',
		} );

		expect( message.post_actions[ 0 ] ).toEqual(
			expect.objectContaining( {
				action: 'post_updated',
				post_type: 'page',
			} )
		);
	} );

	it( 'says when the post is scheduled and when the assistant may now act without asking', () => {
		const message = toAppliedPlanMessage( {
			changes: 'A short outline',
			postId: 7,
			planType: 'create',
			scheduledFor: '2026-12-24T09:30',
			allowedAlways: true,
		} );

		expect( message.content ).toContain( 'A short outline' );
		expect( message.content ).toContain(
			'Post scheduled for 2026-12-24 09:30.'
		);
		expect( message.content ).toContain(
			'without asking. You can change that in Settings.'
		);
	} );

	it( 'names the fields that were not saved, after the summary', () => {
		const message = toAppliedPlanMessage( {
			changes: 'Tightened the intro.',
			postId: 7,
			notSaved:
				'Not saved, because you are not allowed to edit them: subtitle.',
		} );

		expect( message.content ).toBe(
			'Tightened the intro.\n\nNot saved, because you are not allowed to edit them: subtitle.'
		);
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
			localKey: expect.stringMatching( /^local-\d+$/ ),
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
		return fs
			.readdirSync( dir, { withFileTypes: true } )
			.flatMap( ( e ) => {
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
