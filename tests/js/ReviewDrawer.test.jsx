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
import CommentThread from '../../src/admin/components/Chat/CommentThread';

jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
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

// What the server says the post would be once saved.
const saved = {
	post: null,
	proposed: '<h2>Why widgets</h2><p>Full body of the post.</p>',
	changes: [],
	skipped: [],
};

// Answer the preview with `saved` and everything else with `respond`.
const serve = ( respond ) =>
	apiFetch.mockImplementation( ( args ) =>
		args.path.includes( '/preview' )
			? Promise.resolve( saved )
			: respond( args )
	);

// The first request that was not the preview.
const sent = () =>
	apiFetch.mock.calls
		.map( ( [ args ] ) => args )
		.find( ( args ) => ! args.path.includes( '/preview' ) );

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
		serve( () => Promise.resolve( result ) );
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

	async function renderDrawer( planProps = plan, startDate = undefined ) {
		await act( async () => {
			root.render(
				<ReviewDrawer
					plan={ planProps }
					startDate={ startDate }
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
				new Event( proto === 'HTMLSelectElement' ? 'change' : 'input', {
					bubbles: true,
				} )
			);
		} );
	}

	it( 'shows the whole post as it will read', async () => {
		await renderDrawer();

		expect( container.textContent ).toContain( 'Review New Post' );
		expect( container.textContent ).toContain( 'Widgets' );
		expect( container.textContent ).toContain( 'A short outline' );
		expect(
			container.querySelector( '.plume-draft__content h2' )
		).not.toBeNull();
		expect( container.textContent ).toContain( 'Full body of the post.' );
		// There is no older text to compare a new post with.
		expect( container.textContent ).not.toContain( 'Length:' );
	} );

	it( 'names each picture and player where it would be, as the view draws none', async () => {
		apiFetch.mockResolvedValue( {
			...saved,
			proposed:
				'<figure><img src="https://elsewhere.example/a.png" alt="A van"></figure><video poster="https://elsewhere.example/c.jpg"><source src="https://elsewhere.example/b.mp4"></video>',
		} );
		await renderDrawer();

		const body = container.querySelector( '.plume-draft__content' );
		expect( body.textContent ).toContain(
			'[Picture: A van, https://elsewhere.example/a.png]'
		);
		expect( body.textContent ).toContain(
			'[Video or audio: https://elsewhere.example/b.mp4, https://elsewhere.example/c.jpg]'
		);
		expect( body.querySelector( 'img, video' ) ).toBeNull();
	} );

	it( 'reads the post as the server would save it, also once it is edited', async () => {
		const link = 'https://example.test/offer';
		const answered = ( text ) => ( {
			...saved,
			proposed: `<!-- wp:paragraph -->\n<p>${ text } <a href="${ link }">offer</a></p>\n<!-- /wp:paragraph -->`,
		} );
		let finish;
		apiFetch.mockImplementation( ( { method } ) =>
			method === 'POST'
				? new Promise( ( resolve ) => {
						finish = () => resolve( answered( 'Edited' ) );
					} )
				: Promise.resolve( answered( 'Saved' ) )
		);
		const draft = `<template><a href="${ link }">offer</a></template>`;
		await renderDrawer( { ...plan, content: draft } );
		const body = () => container.querySelector( '.plume-draft__content' );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/plans/abc12345/preview?status=draft',
		} );
		expect( body().querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			link
		);
		expect( body().textContent ).toContain( 'Saved offer' );

		await act( async () => {
			button( 'Edit' ).click();
		} );
		await setValue(
			'#plume-draft-content',
			`${ draft } typo`,
			'HTMLTextAreaElement'
		);
		await act( async () => {
			button( 'Done editing' ).click();
		} );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/plume/v1/plans/abc12345/preview',
			method: 'POST',
			data: { status: 'draft', content: `${ draft } typo` },
		} );
		// Nothing is created before the edited post has been shown as it will be saved.
		expect( button( 'Create post' ).disabled ).toBe( true );
		await act( async () => {
			finish();
		} );
		expect( body().textContent ).toContain( 'Edited offer' );
		expect( button( 'Create post' ).disabled ).toBe( false );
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
		expect( sent().data.always_allow ).toBeUndefined();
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

		expect( sent().data ).toEqual(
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
			serve( () => Promise.resolve( { ...result, status: 'future' } ) );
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
			expect( sent().data ).toEqual(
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
			serve( () =>
				Promise.resolve( {
					...result,
					permissions: { create_post: 'allow' },
				} )
			);
			await renderDrawer( { ...plan, can_always_allow: true } );
			await act( async () => {
				button( 'Always allow' ).click();
			} );

			expect( sent().data ).toEqual(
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
		serve( () => Promise.reject( { message: 'Network error' } ) );
		await renderDrawer();
		await act( async () => {
			button( 'Create post' ).click();
		} );

		expect( container.textContent ).toContain( 'Network error' );
		expect( onApply ).not.toHaveBeenCalled();
		expect( button( 'Create post' ).disabled ).toBe( false );
	} );

	describe( 'in a modal, as beside a post', () => {
		let onHide;
		let confirm;

		beforeEach( () => {
			onHide = jest.fn();
			confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( false );
		} );
		afterEach( () => confirm.mockRestore() );

		const dialog = () => document.querySelector( '[role="dialog"]' );
		const escape = () =>
			act( async () => {
				dialog().dispatchEvent(
					new window.KeyboardEvent( 'keydown', {
						key: 'Escape',
						bubbles: true,
						cancelable: true,
					} )
				);
			} );
		const renderModal = () =>
			act( async () => {
				root.render(
					<ReviewDrawer
						plan={ plan }
						convId={ 5 }
						selectedProvider="plume"
						selectedModel=""
						onApply={ onApply }
						onClose={ onClose }
						onMessagesRefresh={ () => {} }
						isModal
						onHide={ onHide }
					/>
				);
			} );
		const change = ( selector, value, proto, type ) =>
			act( async () => {
				const field = dialog().querySelector( selector );
				Object.getOwnPropertyDescriptor(
					window[ proto ].prototype,
					'value'
				).set.call( field, value );
				field.dispatchEvent( new Event( type, { bubbles: true } ) );
			} );

		it( 'closes on Escape when nothing was typed or changed', async () => {
			await renderModal();
			await escape();

			expect( confirm ).not.toHaveBeenCalled();
			expect( onHide ).toHaveBeenCalled();
		} );

		it.each( [
			[
				'feedback typed',
				'.plume-review-drawer__feedback textarea',
				'Shorter',
				'HTMLTextAreaElement',
				'input',
			],
			[
				'the status changed',
				'#plume-draft-status',
				'pending',
				'HTMLSelectElement',
				'change',
			],
		] )(
			'asks before closing with %s',
			async ( what, selector, value, proto, type ) => {
				await renderModal();
				await change( selector, value, proto, type );
				await escape();

				expect( confirm ).toHaveBeenCalled();
				expect( onHide ).not.toHaveBeenCalled();
			}
		);

		it( 'does not close while the post is being created', async () => {
			serve( () => new Promise( () => {} ) );
			await renderModal();
			await act( async () => {
				Array.from( dialog().querySelectorAll( 'button' ) )
					.find( ( b ) => b.textContent.includes( 'Create post' ) )
					.click();
			} );
			await escape();

			expect( onHide ).not.toHaveBeenCalled();
			expect( onClose ).not.toHaveBeenCalled();
		} );
	} );

	it( 'cannot be cancelled while the post is being created', async () => {
		let finish;
		serve(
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

	const schedule = () => [
		container.querySelector( '#plume-draft-status' ).value,
		container.querySelector( '#plume-draft-schedule' )?.value,
	];

	it( 'starts out scheduled for the date it was given, also after a revision', async () => {
		serve( () =>
			Promise.resolve( {
				content: 'Revised.',
				pending_plan: {
					...plan,
					id: 'rev12345',
					title: 'Revised widgets',
				},
			} )
		);
		await renderDrawer( plan, '2026-12-24T09:00' );
		expect( schedule() ).toEqual( [ 'future', '2026-12-24T09:00' ] );

		await setValue(
			'#plume-feedback-0',
			'Make it shorter',
			'HTMLTextAreaElement'
		);
		await act( async () => {
			button( 'Request revision' ).click();
		} );

		// Without edits of their own, the server adds the draft it holds.
		const sent = apiFetch.mock.calls.find( ( [ args ] ) =>
			args.path.endsWith( '/messages' )
		)[ 0 ].data;
		expect( sent ).not.toHaveProperty( 'has_own_draft' );

		expect( container.textContent ).toContain( 'Revised widgets' );
		expect( schedule() ).toEqual( [ 'future', '2026-12-24T09:00' ] );
	} );

	it( 'ignores a given date for a person who may not publish', async () => {
		window.plumeData = { publishCaps: { post: false } };
		await renderDrawer( plan, '2026-12-24T09:00' );

		expect( schedule() ).toEqual( [ 'draft', undefined ] );
	} );

	it( 'sends the edited post along with a request for a revision', async () => {
		serve( () =>
			Promise.resolve( {
				content: 'Revised.',
				pending_plan: {
					...plan,
					id: 'rev12345',
					title: 'Revised widgets',
				},
			} )
		);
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
		expect( call[ 0 ].data.has_own_draft ).toBe( true );
		// The revised draft replaces what was on screen.
		expect( container.textContent ).toContain( 'Revised widgets' );
		// Editing mode is reset — the read-only view is shown, not the input.
		expect( container.querySelector( '#plume-draft-title' ) ).toBeNull();
	} );

	it( 'does not call onClose while a revision request is in flight', async () => {
		let finish;
		serve( ( args ) => {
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

	describe( 'extra fields saved with the post', () => {
		const metaPlan = {
			...plan,
			meta_fields: { rank_math_title: 'Widgets for all' },
		};
		const answer = {
			post: null,
			proposed: '<p>Full body of the post.</p>',
			changes: [
				{
					field: 'meta',
					key: 'rank_math_title',
					label: 'SEO title (Rank Math)',
					current: '',
					proposed: 'Widgets for all',
					visibility: '',
				},
			],
			skipped: [],
		};

		it( 'asks for them as a draft, shows them, and keeps Create off until then', async () => {
			let finish;
			apiFetch.mockImplementation(
				() =>
					new Promise( ( resolve ) => {
						finish = () => resolve( answer );
					} )
			);
			await renderDrawer( {
				...metaPlan,
				post_status: 'publish',
				can_always_allow: true,
			} );

			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/plume/v1/plans/abc12345/preview?status=draft',
			} );
			// The draft itself is on screen while the extra fields load.
			expect( container.textContent ).toContain(
				'Full body of the post.'
			);
			expect( button( 'Create post' ).disabled ).toBe( true );
			expect( button( 'Always allow' ).disabled ).toBe( true );

			await act( async () => {
				finish();
			} );

			expect( container.textContent ).toContain(
				'Also saved with this post'
			);
			expect( container.textContent ).toContain(
				'SEO title (Rank Math)'
			);
			expect( container.textContent ).toContain( 'Widgets for all' );
			// A new post has no current version to compare with.
			expect(
				container.querySelector( '.plume-plan-changes__value' )
					.textContent
			).toBe( 'Widgets for all' );
			expect( button( 'Create post' ).disabled ).toBe( false );
		} );

		it( 'keeps Create off when they cannot be loaded, with the draft still readable', async () => {
			apiFetch.mockRejectedValue( {} );
			await renderDrawer( metaPlan );

			expect( container.textContent ).toContain(
				'Full body of the post.'
			);
			expect(
				container.querySelector( '[role="alert"]' ).textContent
			).toContain( 'could not be loaded' );
			expect( button( 'Try again' ) ).toBeDefined();
			expect( button( 'Create post' ).disabled ).toBe( true );
		} );

		it( 'shows them while editing too', async () => {
			apiFetch.mockResolvedValue( answer );
			await renderDrawer( metaPlan );
			await act( async () => {
				button( 'Edit' ).click();
			} );

			expect(
				container.querySelector( '#plume-draft-title' )
			).not.toBeNull();
			expect( container.textContent ).toContain(
				'SEO title (Rank Math)'
			);
		} );

		it( 'says which fields will not be saved, even when none will', async () => {
			apiFetch.mockResolvedValue( {
				post: null,
				changes: [],
				skipped: [ { key: '_sku', label: 'SKU', reason: 'site' } ],
			} );
			await renderDrawer( metaPlan );

			expect( container.textContent ).toContain( 'will not change' );
			expect( container.textContent ).toContain( 'SKU' );
			expect( container.textContent ).not.toContain(
				'Also saved with this post'
			);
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
	let onApply;

	const update = {
		id: 'upd12345',
		plan_type: 'update',
		post_id: 9,
		changes: 'Tightened the intro.',
		new_content: 'New body.',
		can_always_allow: true,
	};

	const paragraph = ( text ) =>
		`<!-- wp:paragraph --><p>${ text }</p><!-- /wp:paragraph -->`;

	const change = ( overrides ) => ( {
		field: 'meta',
		key: 'subtitle',
		label: '',
		current: 'Old',
		proposed: 'New',
		visibility: '',
		...overrides,
	} );

	const previewOf = ( overrides = {} ) => ( {
		post: {
			type: 'page',
			content: paragraph( 'Previous wording entirely.' ),
		},
		proposed: '<p>New body.</p>',
		changes: [],
		skipped: [],
		...overrides,
	} );

	const applied = {
		post_id: 9,
		edit_url: 'https://example.test/edit',
		permissions: { update_post: 'allow' },
	};

	// Answer previews with `preview` and everything else as an applied change.
	const serve = ( preview ) =>
		apiFetch.mockImplementation( ( { path } ) =>
			path.includes( '/preview' )
				? Promise.resolve( preview )
				: Promise.resolve( applied )
		);

	const deferred = () => {
		let resolve;
		let reject;
		const promise = new Promise( ( yes, no ) => {
			resolve = yes;
			reject = no;
		} );
		return { promise, resolve, reject };
	};

	beforeEach( () => {
		apiFetch.mockReset();
		serve( previewOf() );
		onApply = jest.fn();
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
	const subtitle = () =>
		container.querySelector( '.plume-review-drawer__subtitle' ).textContent;
	const rows = () =>
		Array.from(
			container.querySelectorAll( '.plume-plan-changes__row' )
		).map( ( row ) => row.textContent );
	const executeCalls = () =>
		apiFetch.mock.calls.filter( ( [ args ] ) =>
			args.path.endsWith( '/execute' )
		);

	async function renderDrawer( planProps = update ) {
		await act( async () => {
			root.render(
				<ReviewDrawer
					plan={ planProps }
					convId={ 5 }
					selectedProvider="plume"
					selectedModel=""
					onApply={ onApply }
					onClose={ () => {} }
					onMessagesRefresh={ () => {} }
				/>
			);
		} );
	}

	async function click( label ) {
		await act( async () => {
			button( label ).click();
		} );
	}

	async function requestRevision() {
		const field = container.querySelector(
			'textarea[id^="plume-feedback"]'
		);
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( field, 'Shorter' );
			field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await click( 'Request revision' );
	}

	it( 'compares with the content of the post the server names, whatever its type', async () => {
		await renderDrawer();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/plans/upd12345/preview',
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( container.textContent ).toContain( 'Review Update' );
		expect( container.textContent ).toContain(
			'Previous wording entirely.'
		);
		expect( container.textContent ).toContain( 'New body.' );
		expect( subtitle() ).toContain( '1 change' );
	} );

	it( 'says how long the post is now and how long the saved text will be', async () => {
		serve(
			previewOf( {
				post: {
					type: 'post',
					content: `${ paragraph(
						'One two three.'
					) }<!-- wp:list --><ul><li>four</li><li>five</li></ul><!-- /wp:list -->`,
				},
				proposed: paragraph( 'Two <strong>words</strong>' ),
			} )
		);
		await renderDrawer();

		expect( container.textContent ).toContain(
			'Length: 5 words now, 2 words after this change.'
		);
	} );

	it( 'does not count the lines naming blocks the review cannot show', async () => {
		serve(
			previewOf( {
				proposed: `${ paragraph(
					'Short.'
				) }<!-- wp:latest-posts --><p class="plume-unseen">[Latest Posts block]</p><!-- /wp:latest-posts -->`,
			} )
		);
		await renderDrawer();

		expect( container.textContent ).toContain( '[Latest Posts block]' );
		expect( container.textContent ).toContain(
			'1 word after this change.'
		);
	} );

	it( 'counts a single word as one word', async () => {
		serve( previewOf( { proposed: paragraph( 'Short.' ) } ) );
		await renderDrawer();

		expect( container.textContent ).toContain(
			'Length: 3 words now, 1 word after this change.'
		);
	} );

	it( 'counts characters where the site language counts characters', async () => {
		window.plumeData = { wordCountType: 'characters_excluding_spaces' };
		serve(
			previewOf( {
				post: { type: 'post', content: paragraph( '日本語の文章' ) },
				proposed: paragraph( '短い' ),
			} )
		);
		await renderDrawer();

		expect( container.textContent ).toContain(
			'Length: 6 characters now, 2 characters after this change.'
		);
	} );

	it( 'compares with the text as the server would save it', async () => {
		serve(
			previewOf( {
				proposed: paragraph(
					'<a href="https://example.test/offer">Saved offer</a>'
				),
			} )
		);
		await renderDrawer( {
			...update,
			new_content:
				'<template><a href="https://example.test/offer">Saved offer</a></template>',
		} );

		expect( container.textContent ).toContain( 'Saved offer' );
		expect( container.textContent ).toContain(
			'https://example.test/offer'
		);
	} );

	it( 'can approve with Always allow, and reports the post type', async () => {
		await renderDrawer();
		await click( 'Always allow' );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/plans/upd12345/execute',
				data: { always_allow: true },
			} )
		);
		expect( onApply ).toHaveBeenCalledWith(
			expect.objectContaining( {
				planType: 'update',
				postType: 'page',
				allowedAlways: true,
			} )
		);
	} );

	it( 'shows title, status and field changes with both values, above the summary', async () => {
		serve(
			previewOf( {
				changes: [
					change( {
						field: 'status',
						key: 'post_status',
						current: 'publish',
						proposed: 'draft',
						visibility: 'offline',
					} ),
					change( {
						field: 'title',
						key: 'post_title',
						current: 'Shop',
						proposed: 'Our shop',
					} ),
					change( {
						key: 'rank_math_title',
						label: 'SEO title (Rank Math)',
						current: '',
						proposed: '',
					} ),
					change( { key: 'gallery', current: null } ),
				],
			} )
		);
		await renderDrawer();

		expect( container.textContent ).toContain( 'Also changing' );
		expect( rows() ).toHaveLength( 4 );
		expect( rows()[ 0 ] ).toMatch( /Status.*Published.*Draft/ );
		expect( rows()[ 0 ] ).toContain( 'takes the content offline' );
		expect( rows()[ 1 ] ).toContain( 'Changed from Shop to Our shop.' );
		expect( rows()[ 2 ] ).toContain( 'SEO title (Rank Math)' );
		expect( rows()[ 3 ] ).toContain( 'Other stored data' );
		expect(
			container.querySelector( '.plume-plan-changes__note--warning' )
		).not.toBeNull();

		const text = container.textContent;
		expect( text.indexOf( 'Also changing' ) ).toBeLessThan(
			text.indexOf( 'Summary of changes' )
		);
		expect( subtitle() ).toContain( '5 changes' );
	} );

	// The part of each row a sighted person reads, and the part a screen reader hears.
	const seen = () =>
		Array.from(
			container.querySelectorAll( '.plume-plan-changes__value' )
		).map( ( value ) => {
			const copy = value.cloneNode( true );
			copy.querySelector( '.screen-reader-text' )?.remove();
			return copy.textContent;
		} );
	const heard = () =>
		Array.from(
			container.querySelectorAll(
				'.plume-plan-changes__value .screen-reader-text'
			)
		).map( ( text ) => text.textContent );

	const longBefore =
		'We sell blue widgets to everyone who lives in the town.';
	const longAfter =
		'We sell green widgets to everyone who lives in the town.';

	it( 'shows each kind of change once, in one row per field', async () => {
		serve(
			previewOf( {
				changes: [
					change( {
						field: 'status',
						key: 'post_status',
						current: 'publish',
						proposed: 'draft',
					} ),
					change( { key: 'was_empty', current: '' } ),
					change( { key: 'short' } ),
					change( { key: 'stored', current: null } ),
					change( { key: 'emptied', proposed: '' } ),
					change( {
						key: 'long_emptied',
						current: longBefore,
						proposed: '',
					} ),
					change( {
						key: 'long',
						current: longBefore,
						proposed: longAfter,
					} ),
					change( { key: 'two_lines', current: 'One\nTwo' } ),
				],
			} )
		);
		await renderDrawer();

		expect( seen() ).toEqual( [
			'Published → Draft',
			'New was empty',
			'Old → New',
			'Other stored data → New',
			'Old → Empty',
			`${ longBefore } will be empty`,
			'We sell blue green widgets to everyone who lives in the town.',
			'One\nTwo New',
		] );
		expect( heard() ).toEqual( [
			'Changed from Published to Draft.',
			'Changed from Old to New.',
			'Changed from Other stored data to New.',
			'Changed from Old to Empty.',
			`Changed from ${ longBefore } to Empty.`,
			`Changed from ${ longBefore } to ${ longAfter }.`,
			'Changed from One\nTwo to New.',
		] );
		// What is seen of a compared row is left out of the accessibility tree.
		expect(
			container.querySelectorAll(
				'.plume-plan-changes__value [aria-hidden="true"]'
			)
		).toHaveLength( 7 );
		expect( rows().join( ' ' ) ).not.toMatch( /Current|Not set/ );
		expect( container.querySelectorAll( 'dt' ) ).toHaveLength( 8 );
		expect(
			container.querySelectorAll( 'dd.plume-plan-changes__value' )
		).toHaveLength( 8 );
		expect( container.querySelector( 'del' ).textContent ).toBe(
			longBefore
		);
	} );

	it( 'compares values of 40 characters on one line, and word by word above that', async () => {
		const forty = 'a'.repeat( 40 );
		serve(
			previewOf( {
				changes: [
					change( { key: 'at_limit', current: forty } ),
					change( { key: 'over', current: `${ forty }a` } ),
				],
			} )
		);
		await renderDrawer();

		expect( seen()[ 0 ] ).toBe( `${ forty } → New` );
		expect( seen()[ 1 ] ).not.toContain( '→' );
	} );

	it( 'points the arrow from old to new on a right to left site', async () => {
		// The module itself, so that the component sees the replacement.
		const spy = jest
			.spyOn( require( '@wordpress/i18n' ), 'isRTL' )
			.mockReturnValue( true );
		serve( previewOf( { changes: [ change() ] } ) );
		await renderDrawer();

		expect( seen()[ 0 ] ).toBe( 'Old ← New' );
		// Each value is isolated, or right to left layout would swap them.
		expect(
			Array.from(
				container.querySelectorAll( '.plume-plan-changes__value bdi' ),
				( value ) => value.textContent
			)
		).toEqual( [ 'Old', 'New' ] );
		spy.mockRestore();
	} );

	it( 'renders long values as text, never as markup', async () => {
		serve(
			previewOf( {
				changes: [
					change( {
						current: `${ longBefore } <b>bold</b>`,
						proposed: `${ longBefore } <img src=x onerror=1>`,
					} ),
				],
			} )
		);
		await renderDrawer();

		expect(
			container.querySelector( '.plume-plan-changes :is(img, b)' )
		).toBeNull();
		expect( seen()[ 0 ] ).toContain( '<img src=x onerror=1>' );
	} );

	it.each( [
		[ 'unscheduled', 'cancels the scheduled publication' ],
		[ 'live', 'makes the content public' ],
	] )( 'explains a status change that is %s', async ( visibility, note ) => {
		serve(
			previewOf( {
				changes: [
					change( {
						field: 'status',
						key: 'post_status',
						current: 'draft',
						proposed: 'publish',
						visibility,
					} ),
				],
			} )
		);
		await renderDrawer();

		expect( rows()[ 0 ] ).toContain( note );
	} );

	it( 'renders values as text, never as markup', async () => {
		serve(
			previewOf( {
				changes: [ change( { proposed: '<img src=x onerror=1>' } ) ],
			} )
		);
		await renderDrawer();

		expect(
			container.querySelector( '.plume-plan-changes img' )
		).toBeNull();
		expect( rows()[ 0 ] ).toContain( '<img src=x onerror=1>' );
	} );

	it( 'names the fields that will not be saved, under the reason for each', async () => {
		serve(
			previewOf( {
				skipped: [
					{
						key: '_yoast_wpseo_title',
						label: 'SEO title (Yoast SEO)',
						reason: 'cannot_edit_field',
					},
					{ key: '_private', label: '', reason: 'site' },
					{ key: 'subtitle', label: '', reason: 'cannot_edit_field' },
				],
			} )
		);
		await renderDrawer();

		const notes = Array.from(
			container.querySelectorAll( '.plume-plan-changes__note' )
		).map( ( note ) => note.textContent );
		expect( notes ).toEqual( [
			'These fields will not change because you are not allowed to edit them: SEO title (Yoast SEO), subtitle.',
			'These fields will not change because this site does not allow it: _private.',
		] );
		expect( container.textContent ).not.toContain( 'Also changing' );
	} );

	it( 'hands the fields that were not saved to the chat', async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.includes( '/preview' )
					? previewOf()
					: { ...applied, not_saved: 'Not saved: subtitle.' }
			)
		);
		await renderDrawer();
		await click( 'Apply update' );

		expect( onApply ).toHaveBeenCalledWith(
			expect.objectContaining( { notSaved: 'Not saved: subtitle.' } )
		);
	} );

	it( 'counts a change that only renames the post', async () => {
		serve(
			previewOf( {
				post: { type: 'post', content: paragraph( 'New body.' ) },
				changes: [ change( { field: 'title', key: 'post_title' } ) ],
			} )
		);
		await renderDrawer();

		expect( subtitle() ).toBe( '1 change' );
	} );

	it( 'asks for the summary to be read when there is nothing to list, and leaves Apply on', async () => {
		serve(
			previewOf( {
				post: { type: 'post', content: paragraph( 'New body.' ) },
			} )
		);
		await renderDrawer();

		expect( subtitle() ).toBe(
			'No text changes found. Read the summary before you apply.'
		);
		expect( button( 'Apply update' ).disabled ).toBe( false );
	} );

	it( 'keeps Apply and Always allow off while the current version loads', async () => {
		apiFetch.mockImplementation( () => new Promise( () => {} ) );
		await renderDrawer();

		expect( subtitle() ).toContain( 'Loading the current version' );
		expect( container.querySelector( '[role="status"]' ) ).not.toBeNull();
		expect( button( 'Apply update' ).disabled ).toBe( true );
		expect( button( 'Always allow' ).disabled ).toBe( true );
		await click( 'Apply update' );
		expect( executeCalls() ).toHaveLength( 0 );
		expect( button( 'Cancel' ).disabled ).toBe( false );
	} );

	it( 'keeps them off when loading fails, and recovers on Try again', async () => {
		apiFetch.mockRejectedValueOnce( {} );
		await renderDrawer();

		expect(
			container.querySelector( '[role="alert"]' ).textContent
		).toContain(
			'The preview could not be loaded, so nothing can be applied.'
		);
		expect( subtitle() ).toBe( 'Nothing can be applied yet' );
		expect( button( 'Apply update' ).disabled ).toBe( true );
		expect( button( 'Always allow' ).disabled ).toBe( true );
		expect( executeCalls() ).toHaveLength( 0 );

		await click( 'Try again' );

		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
		expect( container.textContent ).toContain(
			'Previous wording entirely.'
		);
		expect( button( 'Apply update' ).disabled ).toBe( false );
	} );

	it( 'shows the server message for a post that changed, without Try again', async () => {
		apiFetch.mockRejectedValue( {
			message: 'This post changed after the plan was made.',
			data: { status: 409 },
		} );
		await renderDrawer();

		expect(
			container.querySelector( '[role="alert"]' ).textContent
		).toContain( 'This post changed after the plan was made.' );
		expect( button( 'Try again' ) ).toBeUndefined();
		expect( button( 'Apply update' ).disabled ).toBe( true );
	} );

	it( 'reloads the preview when the post changed during the review, and keeps the plan', async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			path.includes( '/preview' )
				? Promise.resolve( previewOf() )
				: Promise.reject( {
						code: 'plan_state_changed',
						message: 'The status of this post changed.',
						data: { status: 409 },
					} )
		);
		await renderDrawer();
		await click( 'Apply update' );

		expect(
			container.querySelector( '[role="alert"]' ).textContent
		).toContain( 'The status of this post changed.' );
		expect(
			apiFetch.mock.calls.filter( ( [ args ] ) =>
				args.path.endsWith( '/preview' )
			)
		).toHaveLength( 2 );
		expect(
			apiFetch.mock.calls.some( ( [ args ] ) => args.method === 'DELETE' )
		).toBe( false );
		expect( onApply ).not.toHaveBeenCalled();
		expect( button( 'Apply update' ).disabled ).toBe( false );
	} );

	it( 'loads the revised plan and ignores a late answer for the old one', async () => {
		const first = deferred();
		const second = deferred();
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path === '/plume/v1/plans/upd12345/preview' ) {
				return first.promise;
			}
			if ( path === '/plume/v1/plans/rev12345/preview' ) {
				return second.promise;
			}
			if ( path.endsWith( '/messages' ) ) {
				return Promise.resolve( {
					content: 'Revised.',
					pending_plan: { ...update, id: 'rev12345' },
				} );
			}
			return Promise.resolve( applied );
		} );
		await renderDrawer();
		await requestRevision();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/plans/rev12345/preview',
		} );
		await act( async () => {
			first.resolve(
				previewOf( {
					post: { type: 'post', content: paragraph( 'Stale text.' ) },
				} )
			);
		} );
		expect( container.textContent ).not.toContain( 'Stale text.' );
		expect( button( 'Apply update' ).disabled ).toBe( true );

		await act( async () => {
			second.resolve( previewOf() );
		} );
		expect( container.textContent ).toContain(
			'Previous wording entirely.'
		);
		expect( button( 'Apply update' ).disabled ).toBe( false );
	} );

	it( 'never pairs a revised plan with the old preview', async () => {
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path === '/plume/v1/plans/upd12345/preview' ) {
				return Promise.resolve( previewOf() );
			}
			if ( path.endsWith( '/messages' ) ) {
				return Promise.resolve( {
					content: 'Revised.',
					pending_plan: { ...update, id: 'rev12345' },
				} );
			}
			return new Promise( () => {} );
		} );
		await renderDrawer();
		await requestRevision();

		expect( container.textContent ).not.toContain(
			'Previous wording entirely.'
		);
		expect( button( 'Apply update' ).disabled ).toBe( true );
	} );
} );

describe( 'CommentThread inside the review', () => {
	it( 'keeps Escape to itself', async () => {
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		await act( async () => {
			root.render(
				<CommentThread
					diffBlockId="b1"
					comments={ [] }
					onSave={ () => {} }
					onDelete={ () => {} }
					onUnsavedChange={ () => {} }
					pendingAnchor="intro"
				/>
			);
		} );
		const event = new window.KeyboardEvent( 'keydown', {
			key: 'Escape',
			bubbles: true,
			cancelable: true,
		} );

		await act( async () => {
			container.querySelector( 'textarea' ).dispatchEvent( event );
		} );

		expect( event.defaultPrevented ).toBe( true );
		act( () => root.unmount() );
		container.remove();
	} );
} );
