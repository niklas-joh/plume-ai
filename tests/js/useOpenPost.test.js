/**
 * Unit tests for the editor's guard around the post that is open: what it locks,
 * when it refuses to apply and what it does with a reply that changed the post.
 *
 * @see src/editor/hooks/useOpenPost.js
 */
jest.mock( '@wordpress/data', () => require( './helpers/editorData' ), {
	virtual: true,
} );
jest.mock( '../../src/editor/navigation', () => ( {
	leaveFor: jest.fn(),
} ) );

const updatePlan = { id: 'p1', plan_type: 'update', post_id: 12 };

const changed = {
	post_actions: [
		{ action: 'post_updated', post_id: 12, edit_url: 'https://e.test/12' },
	],
};

// Each approval locks under its own numbered name.
const applyLock = expect.stringMatching( /^plume-apply-\d+$/ );

describe( 'useOpenPost', () => {
	let editor;
	let apiFetch;
	let leaveFor;
	let guard;

	beforeEach( () => {
		// The guard keeps an "outcome unknown" flag for the life of the page.
		jest.resetModules();
		editor = require( '@wordpress/data' );
		editor.reset();
		apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockReset();
		leaveFor = require( '../../src/editor/navigation' ).leaveFor;
		leaveFor.mockReset();
		guard = require( '../../src/editor/hooks/useOpenPost' );
	} );

	const locks = () => [
		[ ...editor.state.savingLocks ],
		[ ...editor.state.autosavingLocks ],
	];
	const notice = ( id ) => editor.state.notices.get( id );
	const press = ( id, label ) =>
		notice( id )
			.actions.find( ( action ) => action.label === label )
			.onClick();

	it( 'locks saving and autosaving before the request, then leaves once', async () => {
		let atRequest;
		apiFetch.mockImplementation( () => {
			atRequest = locks();
			return Promise.resolve( { edit_url: 'https://e.test/12' } );
		} );

		await guard.execute( updatePlan, {} );

		expect( atRequest ).toEqual( [ [ applyLock ], [ applyLock ] ] );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/plans/p1/execute',
			method: 'POST',
		} );
		expect( leaveFor.mock.calls ).toEqual( [ [ 'https://e.test/12' ] ] );
		expect( locks() ).toEqual( [ [ applyLock ], [ applyLock ] ] );
		// Shown if the person chooses to stay on the page.
		press( 'plume-apply', 'Reload' );
		expect( leaveFor ).toHaveBeenLastCalledWith( 'https://e.test/12' );
	} );

	it.each( [
		[ 'saving', { saving: true } ],
		[ 'unsaved edits', { dirty: true } ],
		[ 'a new post with words', { status: 'auto-draft', saveable: true } ],
	] )( 'sends nothing with %s', async ( label, changes ) => {
		editor.setState( changes );

		await expect( guard.execute( updatePlan, {} ) ).rejects.toThrow(
			'You have changes that are not saved yet.'
		);
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( locks() ).toEqual( [ [], [] ] );
	} );

	it.each( [
		[
			'the server names a field it left out',
			{ not_saved: 'Not saved: price.' },
		],
		[
			'an SEO field was left out',
			{ updated: [ 'excerpt' ], skipped: { meta_title: 'x' } },
		],
	] )(
		'keeps the page when %s, so the person can read it',
		async ( label, answer ) => {
			apiFetch.mockResolvedValue( {
				edit_url: 'https://e.test/12',
				...answer,
			} );

			await guard.execute( updatePlan, {} );

			expect( leaveFor ).not.toHaveBeenCalled();
			expect( locks() ).toEqual( [ [ applyLock ], [ applyLock ] ] );
			expect( notice( 'plume-apply' ).content ).toContain(
				answer.not_saved ?? 'Plume updated this post.'
			);
			press( 'plume-apply', 'Reload' );
			expect( leaveFor ).toHaveBeenCalledWith( 'https://e.test/12' );
		}
	);

	it( 'stays locked when a write did not read back as sent', async () => {
		apiFetch.mockResolvedValue( {
			updated: [],
			skipped: { alt_text: 'save_failed' },
		} );

		await guard.execute( updatePlan, {} );

		expect( locks() ).toEqual( [ [ applyLock ], [ applyLock ] ] );
		expect( leaveFor ).not.toHaveBeenCalled();
	} );

	it( 'unlocks and stays when nothing at all was saved', async () => {
		const answer = {
			updated: [],
			skipped: { meta_title: 'cannot_edit_field' },
		};
		apiFetch.mockResolvedValue( answer );

		await expect( guard.execute( updatePlan, {} ) ).resolves.toEqual(
			answer
		);

		expect( leaveFor ).not.toHaveBeenCalled();
		expect( locks() ).toEqual( [ [], [] ] );
		expect( notice( 'plume-apply' ) ).toBeUndefined();
	} );

	it( 'applies to a blank new post as a draft', async () => {
		editor.setState( { status: 'auto-draft', dirty: true } );
		apiFetch.mockResolvedValue( {} );

		await guard.execute( updatePlan, {} );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			status: 'draft',
		} );
	} );

	it( 'keeps the status a plan sets for a blank new post', async () => {
		editor.setState( { status: 'auto-draft' } );
		apiFetch.mockResolvedValue( {} );

		await guard.execute( { ...updatePlan, post_status: 'pending' }, {} );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toBeUndefined();
	} );

	it( 'unlocks after a refusal and passes the error on', async () => {
		const refusal = { message: 'Changed', data: { status: 409 } };
		apiFetch.mockRejectedValue( refusal );

		await expect( guard.execute( updatePlan, {} ) ).rejects.toBe( refusal );

		expect( locks() ).toEqual( [ [], [] ] );
		expect( leaveFor ).not.toHaveBeenCalled();
	} );

	it( 'keeps the lock of one approval when another is refused', async () => {
		let finish;
		apiFetch.mockImplementationOnce(
			() => new Promise( ( resolve ) => ( finish = resolve ) )
		);
		apiFetch.mockRejectedValueOnce( { data: { status: 409 } } );

		const first = guard.execute( updatePlan, {} );
		const held = [ ...editor.state.savingLocks ];
		await expect( guard.execute( updatePlan, {} ) ).rejects.toBeTruthy();

		expect( [ ...editor.state.savingLocks ] ).toEqual( held );
		expect( [ ...editor.state.autosavingLocks ] ).toEqual( held );
		finish( {} );
		await first;
		expect( [ ...editor.state.savingLocks ] ).toEqual( held );
	} );

	// Preview reaches the save without asking the locks, so the save asks.
	const trySave = () => {
		const { applyFilters } = require( '@wordpress/hooks' );
		return applyFilters( 'editor.preSavePost', { id: 12 } );
	};

	it( 'refuses a save that gets past the lock, until a refusal frees it', async () => {
		let refuse;
		apiFetch.mockImplementation(
			() => new Promise( ( resolve, reject ) => ( refuse = reject ) )
		);
		expect( trySave() ).toEqual( { id: 12 } );

		const request = guard.execute( updatePlan, {} );
		expect( trySave ).toThrow( 'Plume is applying a change.' );
		refuse( { data: { status: 409 } } );
		await expect( request ).rejects.toBeTruthy();

		expect( trySave() ).toEqual( { id: 12 } );
	} );

	it( 'keeps refusing saves until the person keeps their version', () => {
		guard.noteReply( changed );
		expect( trySave ).toThrow( 'Plume updated this post.' );

		press( 'plume-stale', 'Keep my version' );

		expect( trySave() ).toEqual( { id: 12 } );
	} );

	it( 'refuses saves after an unconfirmed change', async () => {
		apiFetch.mockRejectedValue( { code: 'fetch_error' } );
		await expect( guard.execute( updatePlan, {} ) ).rejects.toThrow();

		expect( trySave ).toThrow( 'We could not confirm the change.' );
	} );

	it( 'leaves the reload to the person when there are meta boxes', async () => {
		editor.setState( { metaBoxes: true } );
		apiFetch.mockResolvedValue( { edit_url: 'https://e.test/12' } );

		await guard.execute( updatePlan, {} );

		expect( trySave ).toThrow( 'Plume updated this post.' );
		expect( leaveFor ).not.toHaveBeenCalled();
		expect( locks() ).toEqual( [ [ applyLock ], [ applyLock ] ] );
		press( 'plume-apply', 'Reload' );
		expect( leaveFor ).toHaveBeenCalledWith( 'https://e.test/12' );
	} );

	it.each( [
		[ 'a network error', { code: 'fetch_error' } ],
		[ 'a server error', { data: { status: 500 } } ],
		[ 'an unreadable answer', { code: 'invalid_json' } ],
	] )(
		'stays locked after %s and sends nothing again',
		async ( label, failure ) => {
			apiFetch.mockRejectedValue( failure );

			await expect( guard.execute( updatePlan, {} ) ).rejects.toThrow(
				'We could not confirm the change.'
			);
			await expect( guard.execute( updatePlan, {} ) ).rejects.toThrow(
				'We could not confirm the change.'
			);
			await expect(
				guard.execute( { ...updatePlan, post_id: 99 }, {} )
			).rejects.toThrow( 'We could not confirm the change.' );

			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
			expect( locks() ).toEqual( [ [ applyLock ], [ applyLock ] ] );
			expect( notice( 'plume-apply' ).isDismissible ).toBe( false );
			press( 'plume-apply', 'Reload' );
			expect( leaveFor ).toHaveBeenCalledWith( undefined );
		}
	);

	it( 'leaves the open post alone for a plan for another or a new post', async () => {
		editor.setState( { dirty: true } );
		apiFetch.mockResolvedValue( { edit_url: 'https://e.test/99' } );

		await guard.execute( { ...updatePlan, post_id: 99 }, {} );
		await guard.execute(
			{ id: 'p2', plan_type: 'create' },
			{ title: 'T' }
		);
		apiFetch.mockRejectedValue( { code: 'fetch_error' } );
		await expect(
			guard.execute( { id: 'p3', plan_type: 'create' }, {} )
		).rejects.toEqual( { code: 'fetch_error' } );

		expect( editor.state.log ).toEqual( [] );
		expect( leaveFor ).not.toHaveBeenCalled();
		expect( editor.state.notices.size ).toBe( 0 );
	} );

	describe( 'a reply that updated the open post', () => {
		it.each( [ 'post_updated', 'seo_applied' ] )(
			'locks saving and autosaving for %s',
			( action ) => {
				guard.noteReply( {
					post_actions: [ { action, post_id: '12' } ],
				} );

				expect( locks() ).toEqual( [
					[ 'plume-stale' ],
					[ 'plume-stale' ],
				] );
				expect( notice( 'plume-stale' ).content ).toContain(
					'Plume updated this post.'
				);
			}
		);

		it.each( [
			[ 'another post', [ { action: 'post_updated', post_id: 99 } ] ],
			[ 'a new post', [ { action: 'post_created', post_id: 12 } ] ],
			[ 'no action', undefined ],
		] )( 'does nothing for %s', ( label, actions ) => {
			guard.noteReply( { post_actions: actions } );

			expect( editor.state.log ).toEqual( [] );
		} );

		it( 'reloads the changed post', () => {
			guard.noteReply( changed );

			press( 'plume-stale', 'Reload' );

			expect( leaveFor ).toHaveBeenCalledWith( 'https://e.test/12' );
		} );

		it( 'lets the person keep their version', () => {
			guard.noteReply( changed );

			press( 'plume-stale', 'Keep my version' );

			expect( locks() ).toEqual( [ [], [] ] );
			expect( editor.state.notices.size ).toBe( 0 );
		} );

		it( 'is not released by the unlock after a refusal', async () => {
			guard.noteReply( changed );
			apiFetch.mockRejectedValue( { data: { status: 409 } } );

			await expect(
				guard.execute( updatePlan, {} )
			).rejects.toBeTruthy();

			expect( locks() ).toEqual( [
				[ 'plume-stale' ],
				[ 'plume-stale' ],
			] );
		} );

		it( 'cannot be released while a change is unconfirmed', async () => {
			guard.noteReply( changed );
			apiFetch.mockRejectedValue( { code: 'fetch_error' } );
			await expect( guard.execute( updatePlan, {} ) ).rejects.toThrow();

			press( 'plume-stale', 'Keep my version' );

			expect( [ ...editor.state.savingLocks ].sort() ).toEqual( [
				applyLock,
				'plume-stale',
			] );
		} );
	} );
} );
