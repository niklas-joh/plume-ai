/**
 * Unit tests for ReviewDrawer's review of a new post.
 *
 * A plan for a new post opens in the side drawer so the whole post can be
 * read: the title and body as they will appear, the publish settings, and the
 * same Always allow and approval behaviour the plan card used to carry.
 *
 * @see src/admin/components/Chat/ReviewDrawer.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import ReviewDrawer from '../../src/admin/components/Chat/ReviewDrawer';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

const apiFetch = require( '@wordpress/api-fetch' );

const plan = {
	id: 'abc12345',
	plan_type: 'create',
	title: 'Widgets',
	outline: 'A short outline',
	content: '## Why widgets\n\nFull body of the post.',
	post_status: 'draft',
	post_type: 'post',
};

const result = {
	post_id: 7,
	edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
	status: 'draft',
};

describe( 'ReviewDrawer for a new post', () => {
	let container;
	let root;
	let onApply;
	let onClose;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( result );
		window.plumeData = { publishCaps: { post: true } };
		onApply = jest.fn();
		onClose = jest.fn();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		delete window.plumeData;
	} );

	const button = ( label ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( label )
		);

	async function renderDrawer( planProps = plan ) {
		await act( async () => {
			root.render(
				<ReviewDrawer
					plan={ planProps }
					convId={ 5 }
					selectedProvider="plume"
					selectedModel=""
					onApply={ onApply }
					onClose={ onClose }
					onMessagesRefresh={ () => {} }
				/>
			);
		} );
	}

	async function setValue( selector, value, proto = 'HTMLInputElement' ) {
		const field = container.querySelector( selector );
		const setter = Object.getOwnPropertyDescriptor(
			window[ proto ].prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( field, value );
			field.dispatchEvent(
				new Event(
					proto === 'HTMLSelectElement' ? 'change' : 'input',
					{ bubbles: true }
				)
			);
		} );
	}

	it( 'shows the whole post as it will read, without fetching an existing post', async () => {
		await renderDrawer();

		expect( container.textContent ).toContain( 'Review New Post' );
		expect( container.textContent ).toContain( 'Widgets' );
		expect( container.textContent ).toContain( 'A short outline' );
		expect( container.querySelector( '.plume-draft__content h2' ) )
			.not.toBeNull();
		expect( container.textContent ).toContain( 'Full body of the post.' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'creates the post with the title and body, and hands the result to the chat', async () => {
		await renderDrawer();
		await act( async () => {
			button( 'Create post' ).click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/plans/abc12345/execute',
				method: 'POST',
				data: expect.objectContaining( {
					title: 'Widgets',
					content: plan.content,
					status: 'draft',
				} ),
			} )
		);
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.always_allow ).toBeUndefined();
		expect( onApply ).toHaveBeenCalledWith(
			expect.objectContaining( {
				planType: 'create',
				postId: 7,
				postType: 'post',
				allowedAlways: false,
			} )
		);
	} );

	it( 'sends an edited title and body', async () => {
		await renderDrawer();
		await act( async () => {
			button( 'Edit' ).click();
		} );
		await setValue( '#plume-draft-title', 'Better widgets' );
		await setValue(
			'#plume-draft-content',
			'New body.',
			'HTMLTextAreaElement'
		);
		await act( async () => {
			button( 'Create post' ).click();
		} );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
			expect.objectContaining( {
				title: 'Better widgets',
				content: 'New body.',
			} )
		);
	} );

	describe( 'status options', () => {
		const statusOptions = () =>
			Array.from(
				container.querySelectorAll( '#plume-draft-status option' )
			).map( ( option ) => option.value );

		it( 'offers every status when the user may publish', async () => {
			await renderDrawer();
			expect( statusOptions() ).toEqual( [
				'draft',
				'publish',
				'future',
				'pending',
			] );
		} );

		it( 'hides publish and schedule when the user may not publish that post type', async () => {
			window.plumeData = { publishCaps: { post: false } };
			await renderDrawer();
			expect( statusOptions() ).toEqual( [ 'draft', 'pending' ] );
		} );

		it( 'resolves the capability against the plan post type', async () => {
			window.plumeData = { publishCaps: { post: true, page: false } };
			await renderDrawer( { ...plan, post_type: 'page' } );
			expect( statusOptions() ).toEqual( [ 'draft', 'pending' ] );
		} );

		it( 'offers publish when no capability data is localised', async () => {
			delete window.plumeData;
			await renderDrawer();
			expect( statusOptions() ).toContain( 'publish' );
		} );
	} );

	describe( 'scheduling', () => {
		it( 'blocks Create until a date is chosen, then sends status future with it', async () => {
			apiFetch.mockResolvedValue( { ...result, status: 'future' } );
			await renderDrawer();
			expect(
				container.querySelector( '#plume-draft-schedule' )
			).toBeNull();

			await setValue(
				'#plume-draft-status',
				'future',
				'HTMLSelectElement'
			);
			expect( button( 'Create post' ).disabled ).toBe( true );

			await setValue( '#plume-draft-schedule', '2026-12-24T09:30' );
			expect( button( 'Create post' ).disabled ).toBe( false );

			await act( async () => {
				button( 'Create post' ).click();
			} );
			expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
				expect.objectContaining( {
					status: 'future',
					post_date: '2026-12-24T09:30',
				} )
			);
			expect( onApply ).toHaveBeenCalledWith(
				expect.objectContaining( { scheduledFor: '2026-12-24T09:30' } )
			);
		} );
	} );

	describe( 'Always allow', () => {
		it( 'is not offered unless the server says the user may', async () => {
			await renderDrawer();
			expect( button( 'Always allow' ) ).toBeUndefined();
		} );

		it( 'approves with always_allow and reports the change once the server confirms it', async () => {
			apiFetch.mockResolvedValue( {
				...result,
				permissions: { create_post: 'allow' },
			} );
			await renderDrawer( { ...plan, can_always_allow: true } );
			await act( async () => {
				button( 'Always allow' ).click();
			} );

			expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
				expect.objectContaining( { always_allow: true } )
			);
			expect( onApply ).toHaveBeenCalledWith(
				expect.objectContaining( { allowedAlways: true } )
			);
		} );

		it( 'does not claim a change the server did not confirm', async () => {
			await renderDrawer( { ...plan, can_always_allow: true } );
			await act( async () => {
				button( 'Always allow' ).click();
			} );

			expect( onApply ).toHaveBeenCalledWith(
				expect.objectContaining( { allowedAlways: false } )
			);
		} );
	} );

	it( 'shows the error and stays open when the request fails', async () => {
		apiFetch.mockRejectedValue( { message: 'Network error' } );
		await renderDrawer();
		await act( async () => {
			button( 'Create post' ).click();
		} );

		expect( container.textContent ).toContain( 'Network error' );
		expect( onApply ).not.toHaveBeenCalled();
		expect( button( 'Create post' ).disabled ).toBe( false );
	} );

	it( 'cannot be cancelled while the post is being created', async () => {
		let finish;
		apiFetch.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					finish = () => resolve( result );
				} )
		);
		await renderDrawer();
		await act( async () => {
			button( 'Create post' ).click();
		} );

		expect( button( 'Cancel' ).disabled ).toBe( true );
		expect( button( 'Create post' ).disabled ).toBe( true );
		await act( async () => {
			finish();
		} );
		expect( onApply ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'asks before discarding the edits that were made by hand', async () => {
		const confirm = jest
			.spyOn( window, 'confirm' )
			.mockReturnValue( false );
		await renderDrawer();
		await act( async () => {
			button( 'Edit' ).click();
		} );
		await setValue( '#plume-draft-title', 'Better widgets' );
		await act( async () => {
			button( 'Cancel' ).click();
		} );

		expect( confirm ).toHaveBeenCalled();
		expect( onClose ).not.toHaveBeenCalled();
		confirm.mockRestore();
	} );

	it( 'sends the edited post along with a request for a revision', async () => {
		apiFetch.mockResolvedValue( {
			content: 'Revised.',
			pending_plan: { ...plan, id: 'rev12345', title: 'Revised widgets' },
		} );
		await renderDrawer();
		await act( async () => {
			button( 'Edit' ).click();
		} );
		await setValue( '#plume-draft-title', 'Better widgets' );
		await setValue(
			'#plume-feedback-0',
			'Make it shorter',
			'HTMLTextAreaElement'
		);
		await act( async () => {
			button( 'Request revision' ).click();
		} );

		const call = apiFetch.mock.calls.find( ( [ args ] ) =>
			args.path.endsWith( '/messages' )
		);
		expect( call[ 0 ].data.content ).toContain( 'Make it shorter' );
		expect( call[ 0 ].data.content ).toContain( '# Better widgets' );
		// The body is also appended so the assistant can see any edits.
		expect( call[ 0 ].data.content ).toContain( plan.content );
		// The revised draft replaces what was on screen.
		expect( container.textContent ).toContain( 'Revised widgets' );
		// Editing mode is reset — the read-only view is shown, not the input.
		expect( container.querySelector( '#plume-draft-title' ) ).toBeNull();
	} );

	it( 'does not call onClose while a revision request is in flight', async () => {
		let finish;
		apiFetch.mockImplementation( ( args ) => {
			if ( args.path.endsWith( '/messages' ) ) {
				return new Promise( ( resolve ) => {
					finish = () =>
						resolve( {
							content: 'Revised.',
							pending_plan: { ...plan, id: 'rev12345' },
						} );
				} );
			}
			return Promise.resolve( result );
		} );
		await renderDrawer();
		await setValue(
			'#plume-feedback-0',
			'Make it shorter',
			'HTMLTextAreaElement'
		);
		await act( async () => {
			button( 'Request revision' ).click();
		} );

		// Loading state: the close button is disabled and onClose must not fire.
		expect(
			container.querySelector( '.plume-review-drawer__close' ).disabled
		).toBe( true );
		expect( onClose ).not.toHaveBeenCalled();

		await act( async () => {
			finish();
		} );
	} );

	it( 'discards the plan on the server when it is cancelled', async () => {
		await renderDrawer();
		await act( async () => {
			button( 'Cancel' ).click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/plans/abc12345',
			method: 'DELETE',
		} );
		expect( onClose ).toHaveBeenCalled();
	} );
} );

describe( 'ReviewDrawer for an update', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { path } ) =>
			path.startsWith( '/wp/v2/posts/' )
				? Promise.resolve( { content: { raw: 'Old body.' } } )
				: Promise.resolve( {
						post_id: 9,
						edit_url: 'https://example.test/edit',
						permissions: { update_post: 'allow' },
					} )
		);
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	it( 'still compares with the live post, and can approve with Always allow', async () => {
		const onApply = jest.fn();
		await act( async () => {
			root.render(
				<ReviewDrawer
					plan={ {
						id: 'upd12345',
						plan_type: 'update',
						post_id: 9,
						changes: 'Tightened the intro.',
						new_content: 'New body.',
						can_always_allow: true,
					} }
					convId={ 5 }
					selectedProvider="plume"
					selectedModel=""
					onApply={ onApply }
					onClose={ () => {} }
					onMessagesRefresh={ () => {} }
				/>
			);
		} );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/posts/9?context=edit',
		} );
		expect( container.textContent ).toContain( 'Review Update' );

		const always = Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent.includes( 'Always allow' )
		);
		await act( async () => {
			always.click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/plans/upd12345/execute',
				data: { always_allow: true },
			} )
		);
		expect( onApply ).toHaveBeenCalledWith(
			expect.objectContaining( {
				planType: 'update',
				allowedAlways: true,
			} )
		);
	} );
} );
