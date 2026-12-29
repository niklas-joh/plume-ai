// @ts-check
const { test, expect } = require( '@playwright/test' );
const { wpLogin } = require( '../helpers/login' );

// URL predicates used for route intercepts — matches both pretty-permalink
// (/wp-json/plume/v1/...) and plain-permalink (?rest_route=...) formats.
const isConversationsUrl = ( url ) =>
	url.href.includes( 'plume/v1/conversations' ) &&
	! url.href.includes( '/messages' );

const isMessagesUrl = ( url ) =>
	url.href.includes( 'plume/v1/conversations' ) &&
	url.href.includes( '/messages' );

test.describe( 'Chat journey', () => {
	test.beforeEach( async ( { page } ) => {
		await wpLogin( page );
	} );

	test( 'sends a message and renders the specific AI response text', async ( { page } ) => {
		// Mock conversation creation (inline — fires when no conversation is active yet).
		await page.route( isConversationsUrl, async ( route ) => {
			if ( route.request().method() === 'POST' ) {
				await route.fulfill( {
					status: 201,
					contentType: 'application/json',
					body: JSON.stringify( {
						id: 1,
						title: 'New conversation',
						created_at: new Date().toISOString(),
					} ),
				} );
			} else {
				await route.continue();
			}
		} );

		// Mock the messages POST to return a specific, verifiable AI response.
		// The GET (loadMessages) should still pass through to the real server.
		await page.route( isMessagesUrl, async ( route ) => {
			if ( route.request().method() === 'POST' ) {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						content: 'This is a uniquely identifiable integration test response about AI automation and testing.',
						model: 'claude-opus-4-6',
						tokens: 42,
					} ),
				} );
			} else {
				await route.continue();
			}
		} );

		await page.goto( '/wp-admin/admin.php?page=plume' );
		// Wait for React to hydrate: .plume-chat is the root chat element.
		await page.waitForSelector( '.plume-chat', { timeout: 10000 } );

		// The composer is on the home and, after the first message, under the
		// thread. Both render .plume-composer__input.
		await page.fill( '.plume-composer__input', 'Summarise the benefits of integration testing' );

		// Composer submits on Enter (without Shift) — handleKeyDown in Composer.jsx.
		await page.locator( '.plume-composer__input' ).press( 'Enter' );

		// AI message bubbles carry .plume-bubble--ai (MessageBubble.jsx line 24).
		// The text is rendered inside .plume-bubble__content via MarkdownContent.
		await expect(
			page.locator( '.plume-bubble--ai .plume-bubble__content' ).last()
		).toContainText( 'uniquely identifiable integration test response', { timeout: 10000 } );
	} );

	test( 'conversation list updates after creating a conversation', async ( { page } ) => {
		// Mock both GET and POST on /conversations so the home shows our fixture title.
		await page.route( isConversationsUrl, async ( route ) => {
			if ( route.request().method() === 'POST' ) {
				await route.fulfill( {
					status: 201,
					contentType: 'application/json',
					body: JSON.stringify( {
						id: 99,
						title: 'Journey Test Conversation',
						created_at: new Date().toISOString(),
					} ),
				} );
			} else if ( route.request().method() === 'GET' ) {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( [
						{
							id: 99,
							title: 'Journey Test Conversation',
							created_at: new Date().toISOString(),
						},
					] ),
				} );
			} else {
				await route.continue();
			}
		} );

		await page.goto( '/wp-admin/admin.php?page=plume' );

		// The home lists the most recent chats under "Recent".
		await expect(
			page.locator( '.plume-home-recent' )
		).toContainText( 'Journey Test Conversation', { timeout: 10000 } );
	} );

	test( 'delete conversation button is present in the history', async ( { page } ) => {
		// Seed one conversation via the GET mock.
		await page.route( isConversationsUrl, async ( route ) => {
			if ( route.request().method() === 'GET' ) {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( [
						{
							id: 7,
							title: 'Deletable Conversation',
							updated_at: new Date().toISOString(),
						},
					] ),
				} );
			} else {
				await route.continue();
			}
		} );

		await page.goto( '/wp-admin/admin.php?page=plume' );
		await page.getByRole( 'button', { name: 'History', exact: true } ).click();

		// Each .plume-conv-item has a .plume-conv-item__delete button
		// (ConversationHistory.jsx line 101).
		await expect(
			page.locator( '.plume-conv-item .plume-conv-item__delete' ).first()
		).toBeVisible( { timeout: 10000 } );
	} );

	test( 'empty state shows when there are no conversations', async ( { page } ) => {
		// Return an empty array so ConversationHistory renders its empty-state div.
		await page.route( isConversationsUrl, async ( route ) => {
			if ( route.request().method() === 'GET' ) {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( [] ),
				} );
			} else {
				await route.continue();
			}
		} );

		await page.goto( '/wp-admin/admin.php?page=plume' );
		await page.getByRole( 'button', { name: 'History', exact: true } ).click();

		// Empty-state node is .plume-history__empty (ConversationHistory.jsx).
		await expect(
			page.locator( '.plume-history__empty' )
		).toBeVisible( { timeout: 10000 } );
	} );

	test( 'write a post: starter, draft beside the chat, a change, save as draft', async ( {
		page,
	} ) => {
		const content =
			'<!-- wp:paragraph --><p>Cover the beds.</p><!-- /wp:paragraph -->';
		const plan = {
			id: 'e2edraft',
			plan_type: 'create',
			status: 'pending_approval',
			post_type: 'post',
			post_status: 'draft',
			title: 'Frost in the garden',
			content,
		};
		const json = ( route, body, status = 200 ) =>
			route.fulfill( {
				status,
				contentType: 'application/json',
				body: JSON.stringify( body ),
			} );
		const shorter = {
			...plan,
			id: 'e2edraft2',
			content:
				'<!-- wp:paragraph --><p>Cover the beds tonight.</p><!-- /wp:paragraph -->',
		};
		let sent = null;
		let saved = null;
		let savedPath = null;

		await page.route(
			( url ) =>
				/plume\/v1\/(conversations|plans)/.test(
					decodeURIComponent( url.href )
				),
			async ( route ) => {
				const request = route.request();
				const url = decodeURIComponent( request.url() );
				const isPost = request.method() === 'POST';
				if ( url.includes( '/execute' ) ) {
					saved = request.postDataJSON();
					savedPath = url;
					return json( route, {
						post_id: 1,
						status: 'draft',
						edit_url: '/wp-admin/post.php?post=1&action=edit',
					} );
				}
				// With no address to draw it at, the draft is shown as plain writing.
				if ( url.includes( '/preview' ) ) {
					const current = url.includes( shorter.id ) ? shorter : plan;
					return json( route, {
						post: { type: 'post', content: current.content },
						proposed: current.content,
						changes: [],
						skipped: [],
					} );
				}
				if ( url.includes( '/messages' ) && isPost ) {
					const isChange = sent !== null;
					sent = sent ?? request.postDataJSON();
					if ( isChange ) {
						return json( route, {
							content: 'Shorter now.',
							model: 'claude-sonnet-5-5',
							pending_plan: shorter,
						} );
					}
					return json( route, {
						content:
							'I have drafted “Frost in the garden”. Review it, then save it when you are ready.',
						model: 'claude-sonnet-5-5',
						pending_plan: plan,
					} );
				}
				if ( isPost || request.method() === 'PATCH' ) {
					return json(
						route,
						{ id: 1, title: 'New conversation' },
						201
					);
				}
				return json( route, [] );
			}
		);

		await page.goto( '/wp-admin/admin.php?page=plume' );
		await page
			.getByRole( 'button', { name: 'Write', exact: true } )
			.click();
		await page
			.getByRole( 'menuitem', { name: 'Write a post about a topic' } )
			.click();
		await expect(
			page.locator( '.plume-composer__starter-pill' )
		).toBeVisible();
		await page
			.locator( '.plume-composer__input' )
			.pressSequentially( 'frost' );
		await page.locator( '.plume-composer__input' ).press( 'Enter' );

		const draft = page.getByRole( 'region', { name: 'Draft preview' } );
		await expect( draft ).toContainText( 'Cover the beds.', {
			timeout: 10000,
		} );
		expect( sent.starter ).toBe( 'write_post' );
		expect( saved ).toBeNull();

		// The chat stays usable beside the draft, and a change takes its place.
		await page.locator( '.plume-composer__input' ).fill( 'Say when.' );
		await page.locator( '.plume-composer__input' ).press( 'Enter' );
		await expect( draft ).toContainText( 'Cover the beds tonight.' );
		expect( saved ).toBeNull();

		await page.getByRole( 'button', { name: 'Save as draft' } ).click();
		await expect( draft ).toBeHidden();
		expect( savedPath ).toContain( shorter.id );
		expect( saved.status ).toBe( 'draft' );
	} );
} );
