/**
 * Unit tests for MessageBubble's structured revision-request rendering.
 *
 * @see src/admin/components/Chat/MessageBubble.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import MessageBubble from '../../src/admin/components/Chat/MessageBubble';
import { buildRevisionMessage } from '../../src/admin/components/Chat/revisionMessage';

jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

describe( 'MessageBubble revision request', () => {
	let container;
	let root;

	beforeEach( () => {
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

	function render( content ) {
		act( () => {
			root.render(
				<MessageBubble message={ { role: 'user', content } } />
			);
		} );
	}

	it( 'shows each comment under its quoted anchor, plus the note', () => {
		render(
			buildRevisionMessage(
				[ { selectedText: 'Opening line', text: 'Make it punchier' } ],
				'Keep it short'
			)
		);
		const item = container.querySelector( 'ul > li' );
		expect( item.querySelector( 'blockquote' ).textContent ).toBe(
			'Opening line'
		);
		expect( item.textContent ).toContain( 'Make it punchier' );
		expect( container.textContent ).toContain( 'Keep it short' );
	} );

	it( 'renders markup in comments as text, not HTML', () => {
		render(
			buildRevisionMessage(
				[ { selectedText: 'a', text: '<b>x</b>' } ],
				''
			)
		);
		expect( container.querySelector( 'b' ) ).toBeNull();
		expect( container.textContent ).toContain( '<b>x</b>' );
	} );

	it( 'leaves ordinary user messages as plain text', () => {
		render( 'Hello there' );
		expect( container.querySelector( 'ul' ) ).toBeNull();
		expect( container.querySelector( 'p' ).textContent ).toBe(
			'Hello there'
		);
	} );
} );

describe( 'MessageBubble actions', () => {
	let container;
	let root;

	beforeEach( () => {
		jest.useFakeTimers();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		jest.useRealTimers();
		delete navigator.clipboard;
	} );

	const button = ( label ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( label )
		);

	it( 'copies a reply as its original Markdown', async () => {
		const writeText = jest.fn( () => Promise.resolve() );
		Object.defineProperty( navigator, 'clipboard', {
			configurable: true,
			value: { writeText },
		} );
		act( () => {
			root.render(
				<MessageBubble
					message={ { role: 'assistant', content: '**Bold** idea' } }
				/>
			);
		} );

		await act( async () => {
			button( 'Copy' ).click();
		} );

		expect( writeText ).toHaveBeenCalledWith( '**Bold** idea' );
		expect( button( 'Copied' ) ).toBeDefined();
	} );

	it( 'offers no Copy button where the clipboard is unavailable', () => {
		// navigator.clipboard is undefined on plain-HTTP admin sites.
		act( () => {
			root.render(
				<MessageBubble
					message={ { role: 'assistant', content: 'Reply' } }
				/>
			);
		} );

		expect( button( 'Copy' ) ).toBeUndefined();
	} );

	it( 'offers Retry on a failed message when a retry handler is given', () => {
		const onRetry = jest.fn();
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Upstream unavailable',
						isError: true,
					} }
					onRetry={ onRetry }
				/>
			);
		} );

		act( () => {
			button( 'Try again' ).click();
		} );

		expect( onRetry ).toHaveBeenCalled();
	} );

	it( 'offers no Retry without a handler', () => {
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Upstream unavailable',
						isError: true,
					} }
				/>
			);
		} );

		expect( button( 'Try again' ) ).toBeUndefined();
	} );
} );

describe( 'MessageBubble post plan', () => {
	let container;
	let root;

	// A plan of SEO details is the one plan that stays a card in the
	// conversation; plans for a post open in the review drawer.
	const createPlan = {
		id: 'abc123',
		plan_type: 'seo',
		post_id: 7,
		post_title: 'Spring herbs',
		meta_title: 'Spring herbs guide',
	};

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {} );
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

	it( 'tells the server when a plan is dismissed, so it does not come back on reload', async () => {
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Here is a plan.',
						pending_plan: createPlan,
					} }
				/>
			);
		} );

		await act( async () => {
			container.querySelector( '.plume-plan-card__dismiss' ).click();
		} );

		expect( container.querySelector( '.plume-plan-card' ) ).toBeNull();
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/plans/abc123',
			method: 'DELETE',
		} );
	} );

	it( 'leaves a plan for a post to the review drawer, not a card', () => {
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Here is a plan.',
						pending_plan: {
							id: 'new12345',
							plan_type: 'create',
							title: 'Spring herbs',
							outline: 'Basil, mint, chives.',
						},
					} }
				/>
			);
		} );

		expect( container.querySelector( '.plume-plan-card' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'Spring herbs' );
	} );

	it( 'shows the SEO card, not the post card, for a plan of SEO details', () => {
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Here are the details.',
						pending_plan: {
							id: 'seo12345',
							plan_type: 'seo',
							post_id: 7,
							post_title: 'Spring herbs',
							meta_title: 'Spring herbs guide',
						},
					} }
				/>
			);
		} );

		expect( container.textContent ).toContain( 'Proposed SEO details' );
		expect( container.textContent ).not.toContain( 'New post' );
	} );

	it( 'sends a change to a page to its review screen, and drops it on Dismiss', async () => {
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'I have changed the heading.',
						pending_plan: {
							id: 'page1234',
							plan_type: 'page',
							post_id: 7,
							title: 'Services',
							change_count: 1,
						},
					} }
				/>
			);
		} );

		const review = [ ...container.querySelectorAll( 'a' ) ].find(
			( link ) => link.textContent === 'Review and approve'
		);
		expect( review.getAttribute( 'href' ) ).toContain(
			'page=plume-page-view&post=7&change=page1234'
		);
		// Nothing can be saved from the chat itself.
		expect( apiFetch ).not.toHaveBeenCalled();

		await act( async () => {
			[ ...container.querySelectorAll( 'button' ) ]
				.find( ( found ) => found.textContent === 'Dismiss' )
				.click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/page-edits/page1234',
			method: 'DELETE',
		} );
		expect( container.textContent ).not.toContain( 'ready to review' );
	} );

	it( 'still hides a dismissed plan when the server call fails', async () => {
		apiFetch.mockRejectedValue( { message: 'offline' } );
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Here is a plan.',
						pending_plan: createPlan,
					} }
				/>
			);
		} );

		await act( async () => {
			container.querySelector( '.plume-plan-card__dismiss' ).click();
		} );

		expect( container.querySelector( '.plume-plan-card' ) ).toBeNull();
	} );

	it( 'shows a plan that arrives after the message was first rendered', () => {
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Here is a plan.',
					} }
				/>
			);
		} );
		expect( container.querySelector( '.plume-plan-card' ) ).toBeNull();

		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Here is a plan.',
						pending_plan: createPlan,
					} }
				/>
			);
		} );

		expect( container.querySelector( '.plume-plan-card' ) ).not.toBeNull();
	} );

	const renderReply = ( message ) =>
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Hello',
						model: 'claude-haiku-4-5-20251001',
						...message,
					} }
				/>
			);
		} );

	it( 'shows only the credits under an AI reply, not the model', () => {
		renderReply( { model_label: 'Claude Haiku 4.5', credits: 15 } );

		const meta = container.querySelector( '.plume-bubble__meta' );
		expect( meta.textContent ).toBe( '15 credits' );
		expect( container.textContent ).not.toContain( 'Claude Haiku' );
		expect( container.textContent ).not.toContain( 'claude-haiku' );
	} );

	// A stored reply carries its token count as text, a live one as a number.
	it.each( [
		[ true, 1240, 'Claude Sonnet 5.6, 1,240 tokens' ],
		[ true, '1240', 'Claude Sonnet 5.6, 1,240 tokens' ],
		[ '', 1240, '3 credits' ],
	] )(
		'shows tokens in place of credits only on the connected provider (%s, %p)',
		( usesConnected, tokens, expected ) => {
			window.plumeData = { connection: { usesConnected } };
			act( () => {
				root.render(
					<MessageBubble
						message={ {
							role: 'assistant',
							content: 'Hello',
							model_label: 'Claude Sonnet 5.6',
							credits: usesConnected ? 0 : 3,
							tokens,
						} }
					/>
				);
			} );

			expect(
				container.querySelector( '.plume-bubble__meta' ).textContent
			).toBe( expected );
			delete window.plumeData;
		}
	);

	it( 'shows the credits when no model name is sent', () => {
		renderReply( { credits: 2 } );

		expect(
			container.querySelector( '.plume-bubble__meta' ).textContent
		).toBe( '2 credits' );
	} );

	it.each( [ undefined, 0 ] )(
		'leaves no line under a reply that cost %s credits',
		( credits ) => {
			renderReply( { model_label: 'Claude Haiku 4.5', credits } );

			expect(
				container.querySelector( '.plume-bubble__meta' )
			).toBeNull();
			expect( container.textContent ).not.toContain( 'Claude Haiku' );
			expect( container.textContent ).not.toContain( 'claude-haiku' );
		}
	);
} );

describe( 'MessageBubble next steps', () => {
	let container;
	let root;

	beforeEach( () => {
		window.plumeData = {
			flowUrls: {
				seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
				images: 'https://example.test/wp-admin/admin.php?page=plume-images',
			},
		};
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

	const EDIT_URL =
		'https://example.test/wp-admin/post.php?post=9&action=edit';

	const renderReply = ( message ) =>
		act( () => {
			root.render(
				<MessageBubble
					message={ {
						role: 'assistant',
						content: 'Tightened the intro.',
						...message,
					} }
				/>
			);
		} );

	const links = () =>
		Array.from(
			container.querySelectorAll( '.plume-bubble__next-steps a' )
		).map( ( a ) => [
			a.firstChild.textContent,
			a.getAttribute( 'href' ),
		] );

	it( 'offers the editor and SEO after an applied update', () => {
		// The message ChatApp appends when the review drawer applies an update.
		renderReply( {
			post_actions: [
				{
					action: 'post_updated',
					post_id: 9,
					post_type: 'post',
					edit_url: EDIT_URL,
				},
			],
		} );

		expect( links() ).toEqual( [
			[ 'Open in editor', EDIT_URL ],
			[
				'Write SEO fields',
				'https://example.test/wp-admin/admin.php?page=plume-seo&post=9',
			],
		] );
		expect( container.textContent ).toContain( 'Post updated.' );
	} );

	it( 'shows one named group per changed post', () => {
		renderReply( {
			post_actions: [
				{
					action: 'seo_applied',
					post_id: 9,
					title: 'First',
					edit_url: EDIT_URL,
				},
				{
					action: 'seo_applied',
					post_id: 10,
					title: 'Second',
					edit_url: '',
				},
			],
		} );

		const groups = container.querySelectorAll(
			'.plume-bubble__next-steps [role="group"]'
		);
		expect( groups ).toHaveLength( 2 );
		expect( groups[ 0 ].textContent ).toContain(
			'SEO fields saved for ‘First’.'
		);
		expect( groups[ 1 ].textContent ).toContain(
			'SEO fields saved for ‘Second’.'
		);
	} );

	it.each( [
		[ 'a reply without actions', {} ],
		[
			'an error',
			{
				isError: true,
				post_actions: [
					{ action: 'seo_applied', post_id: 9, edit_url: EDIT_URL },
				],
			},
		],
		[
			'out of credits',
			{
				outOfCredits: true,
				post_actions: [
					{ action: 'seo_applied', post_id: 9, edit_url: EDIT_URL },
				],
			},
		],
	] )( 'shows no next steps for %s', ( _label, message ) => {
		renderReply( message );

		expect(
			container.querySelector( '.plume-bubble__next-steps' )
		).toBeNull();
	} );

	it.each( [
		[ 'seo_applied', 'Review SEO fields', 'seo' ],
		[ 'seo_applied', 'Open in editor', 'open_editor' ],
		[ 'post_created', 'Open in editor', 'open_editor' ],
		[ 'post_updated', 'Write SEO fields', 'seo' ],
	] )( 'records a %s click on "%s"', ( action, label, step ) => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( null );
		const stop = ( event ) => event.preventDefault();
		document.addEventListener( 'click', stop );
		renderReply( {
			post_actions: [ { action, post_id: 9, edit_url: EDIT_URL } ],
		} );
		const link = Array.from(
			container.querySelectorAll( '.plume-bubble__next-steps a' )
		).find( ( a ) => a.firstChild.textContent === label );
		act( () => {
			link.click();
		} );
		document.removeEventListener( 'click', stop );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			event: 'next_step_click',
			props: { surface: 'admin_chat', step, trigger: action },
		} );
	} );

	it( 'shows nothing for a user message', () => {
		renderReply( {
			role: 'user',
			post_actions: [
				{ action: 'seo_applied', post_id: 9, edit_url: EDIT_URL },
			],
		} );

		expect(
			container.querySelector( '.plume-bubble__next-steps' )
		).toBeNull();
	} );
} );

describe( 'MessageBubble steps', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	const render = ( message ) =>
		act( () => root.render( <MessageBubble message={ message } /> ) );

	it( 'shows a reply’s steps folded, above its text', () => {
		render( {
			role: 'assistant',
			content: 'Done.',
			steps: [
				{
					tool: 'search_posts',
					label: 'Searching your posts',
					ok: true,
				},
			],
		} );
		const bubble = container.firstElementChild;
		expect( bubble.firstElementChild.tagName ).toBe( 'DETAILS' );
		expect( bubble.querySelector( 'summary' ).textContent ).toBe(
			'Finished 1 step'
		);
	} );

	it( 'shows no steps on a reply without them, or on an error', () => {
		render( { role: 'assistant', content: 'Hi', steps: [] } );
		expect( container.querySelector( '.plume-steps' ) ).toBeNull();
		render( {
			role: 'assistant',
			content: 'Failed',
			isError: true,
			steps: [ { tool: 'get_pages', label: 'Looking', ok: false } ],
		} );
		expect( container.querySelector( '.plume-steps' ) ).toBeNull();
	} );

	// Older stored replies still carry tools_used: the step list replaced the pills.
	it( 'shows no tool pills for an older reply that lists tools_used', () => {
		render( {
			role: 'assistant',
			content: 'Hi',
			tools_used: [ 'get_post_content' ],
		} );
		expect( container.querySelector( '.plume-tool-pill' ) ).toBeNull();
	} );
} );
