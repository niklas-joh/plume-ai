// @ts-check
const { test, expect } = require( '@playwright/test' );
const { wpLogin } = require( '../helpers/login' );

const BEFORE = 'A long and winding opening paragraph about widgets.';
const APPROVED = 'A short opening about widgets.';

const paragraph = ( text ) =>
	`<!-- wp:paragraph --><p>${ text }</p><!-- /wp:paragraph -->`;

/**
 * Creates a draft through the REST API and returns its ID.
 *
 * @param {import('@playwright/test').Page} page Page on a block editor screen.
 * @return {Promise<number>} Post ID.
 */
async function createDraft( page ) {
	await page.goto( '/wp-admin/post-new.php' );
	await page.waitForFunction(
		// @ts-ignore -- wp is the block editor's global.
		() => !! window.wp?.apiFetch
	);
	return page.evaluate(
		async ( content ) => {
			// @ts-ignore -- wp is the block editor's global.
			const post = await window.wp.apiFetch( {
				path: '/wp/v2/posts',
				method: 'POST',
				data: { title: 'Widgets', content, status: 'draft' },
			} );
			return post.id;
		},
		paragraph( BEFORE )
	);
}

/**
 * Mocks a conversation with one update waiting. Approving it writes the post
 * for real, so what the editor loads afterwards comes from WordPress.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {number}                          postId Post the update is for.
 */
async function mockPlume( page, postId ) {
	let applied = false;
	const plan = {
		id: 'e2eplan',
		plan_type: 'update',
		post_id: postId,
		changes: 'Tightens the opening.',
		new_content: paragraph( APPROVED ),
	};
	const json = ( route, body ) =>
		route.fulfill( {
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify( body ),
		} );

	await page.route(
		( url ) =>
			/plume\/v1\/(chat-screen|conversations|plans)/.test(
				decodeURIComponent( url.href )
			),
		async ( route ) => {
			const url = decodeURIComponent( route.request().url() );
			if ( url.includes( '/chat-screen' ) ) {
				// The test site need not be connected for this journey.
				const response = await route.fetch();
				const data = await response.json();
				return json( route, {
					...data,
					connection: { ...data.connection, showCard: false },
				} );
			}
			if ( url.includes( '/execute' ) ) {
				await page.evaluate(
					async ( [ id, content ] ) => {
						// @ts-ignore -- wp is the block editor's global.
						await window.wp.apiFetch( {
							path: `/wp/v2/posts/${ id }`,
							method: 'POST',
							data: { content },
						} );
					},
					[ postId, plan.new_content ]
				);
				applied = true;
				return json( route, {
					post_id: postId,
					status: 'draft',
					edit_url: new URL(
						`/wp-admin/post.php?post=${ postId }&action=edit`,
						page.url()
					).href,
				} );
			}
			if ( url.includes( '/preview' ) ) {
				return json( route, {
					post: { type: 'post', content: paragraph( BEFORE ) },
					changes: [],
					skipped: [],
				} );
			}
			if ( url.includes( '/pending-plan' ) ) {
				return json( route, { pending_plan: applied ? null : plan } );
			}
			if ( url.includes( '/messages' ) ) {
				return json( route, [] );
			}
			return json( route, [ { id: 9, post_id: postId } ] );
		}
	);
}

const editorContent = ( page ) =>
	page.evaluate( () =>
		// @ts-ignore -- wp is the block editor's global.
		window.wp.data.select( 'core/editor' ).getEditedPostContent()
	);

const waitForEditor = ( page ) =>
	page.waitForFunction(
		() =>
			// @ts-ignore -- wp is the block editor's global.
			!! window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
				?.length
	);

test.describe( 'Approving a change from the editor chat', () => {
	test.beforeEach( async ( { page } ) => {
		await wpLogin( page );
	} );

	test( 'the approved text survives a later edit and save', async ( {
		page,
	} ) => {
		// One login and several editor loads.
		test.slow();
		const postId = await createDraft( page );
		await mockPlume( page, postId );
		await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
		await waitForEditor( page );
		await page.evaluate( () => {
			// @ts-ignore -- wp is the block editor's global.
			window.wp.data
				.dispatch( 'core/preferences' )
				?.set( 'core/edit-post', 'welcomeGuide', false );
		} );

		// The chat beside the post may already be open from an earlier run.
		const toggle = page.getByRole( 'button', { name: 'Chat with Plume' } );
		if ( ( await toggle.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
			await toggle.click();
		}
		await page
			.getByRole( 'button', { name: 'Review', exact: true } )
			.click();

		const reloaded = page.waitForEvent( 'load' );
		await page.getByRole( 'button', { name: 'Apply update' } ).click();
		await reloaded;
		await waitForEditor( page );
		expect( await editorContent( page ) ).toContain( APPROVED );

		// An ordinary edit and save must keep the approved text.
		await page.evaluate( async () => {
			// @ts-ignore -- wp is the block editor's global.
			const { data } = window.wp;
			data.dispatch( 'core/editor' ).editPost( {
				title: 'Widgets, edited',
			} );
			await data.dispatch( 'core/editor' ).savePost();
		} );
		await page.reload();
		await waitForEditor( page );

		// Proof that the save happened: the content alone was already there.
		expect(
			await page.evaluate( () =>
				// @ts-ignore -- wp is the block editor's global.
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostAttribute( 'title' )
			)
		).toBe( 'Widgets, edited' );
		const saved = await editorContent( page );
		expect( saved ).toContain( APPROVED );
		expect( saved ).not.toContain( BEFORE );
	} );
} );
