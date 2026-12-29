// @ts-check
const { test, expect } = require( '@playwright/test' );
const { wpLogin } = require( '../helpers/login' );

// Matches both pretty-permalink and plain-permalink REST URLs.
const isPlumeUrl = ( url ) => url.href.includes( 'plume/v1/conversations' );

const ORIGINAL = 'The quick brown fox jumps over the lazy dog near the river.';
const SHORTER = 'The quick fox jumps over the dog.';

/**
 * Mocks the throwaway conversation and records what was sent.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {Function}                        reply Returns the message reply for a request.
 * @return {Promise<Array<{method: string, url: string, body: any}>>} Recorded requests.
 */
async function mockPlume( page, reply ) {
	const seen = [];
	await page.route( isPlumeUrl, async ( route ) => {
		const request = route.request();
		const url = request.url();
		// apiFetch sends DELETE as a POST with this header and no body.
		const method = (
			request.headers()[ 'x-http-method-override' ] ?? request.method()
		).toUpperCase();
		seen.push( { method, url, body: request.postDataJSON?.() ?? null } );
		if ( method === 'GET' ) {
			return route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: '[]',
			} );
		}
		if ( method === 'DELETE' ) {
			return route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: '{"deleted":true}',
			} );
		}
		if ( url.includes( '/messages' ) ) {
			const { status, body } = reply();
			return route.fulfill( {
				status,
				contentType: 'application/json',
				body: JSON.stringify( body ),
			} );
		}
		return route.fulfill( {
			status: 201,
			contentType: 'application/json',
			body: JSON.stringify( { id: 7, title: 'Ask Plume' } ),
		} );
	} );
	return seen;
}

/**
 * Inserts a block and selects it, keeping the insert as a single history step.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          name  Block name.
 * @param {Object}                          attrs Block attributes.
 * @param {Array<Array>}                    inner Inner blocks.
 */
async function insertBlock( page, name, attrs, inner = [] ) {
	await page.goto( '/wp-admin/post-new.php' );
	await page.waitForFunction(
		() =>
			// @ts-ignore -- wp is the block editor's global.
			!! window.wp?.data?.select( 'core/editor' )?.getCurrentPostId?.()
	);
	await page.evaluate(
		( [ blockName, blockAttrs, innerBlocks ] ) => {
			// @ts-ignore -- wp is the block editor's global.
			const { data, blocks } = window.wp;
			data.dispatch( 'core/preferences' )?.set(
				'core/edit-post',
				'welcomeGuide',
				false
			);
			// Another journey leaves the chat beside the post open, and its
			// chips share names with the buttons pressed here.
			data.dispatch( 'core/preferences' )?.set( 'plume', 'chatOpen', false );
			const block = blocks.createBlock(
				blockName,
				blockAttrs,
				innerBlocks.map( ( [ n, a ] ) => blocks.createBlock( n, a ) )
			);
			data.dispatch( 'core/block-editor' ).insertBlock( block );
			data.dispatch( 'core/block-editor' ).selectBlock( block.clientId );
		},
		[ name, attrs, inner ]
	);
}

const askButton = ( page ) =>
	page.getByRole( 'button', { name: 'Ask Plume', exact: true } );

const blockHtml = ( page ) =>
	page.evaluate( () => {
		// @ts-ignore -- wp is the block editor's global.
		const { data, blocks } = window.wp;
		return blocks.serialize( data.select( 'core/block-editor' ).getBlocks() );
	} );

test.describe( 'Ask Plume in the block toolbar', () => {
	test.beforeEach( async ( { page } ) => {
		await wpLogin( page );
	} );

	test( 'reject leaves the block untouched, accept is one undo step', async ( {
		page,
	} ) => {
		const seen = await mockPlume( page, () => ( {
			status: 200,
			body: { content: `[plume-rewrite]${ SHORTER }[/plume-rewrite]` },
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		const before = await blockHtml( page );

		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await expect( page.locator( '.plume-inline-diff' ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Reject' } ).click();
		expect( await blockHtml( page ) ).toBe( before );

		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await page.getByRole( 'button', { name: 'Accept' } ).click();
		expect( await blockHtml( page ) ).toContain( SHORTER );

		await page.evaluate( () =>
			// @ts-ignore -- wp is the block editor's global.
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		expect( await blockHtml( page ) ).toBe( before );

		// The throwaway conversation never links to the post, so the sidebar
		// chat's resumed thread is not displaced.
		const posts = seen.filter(
			( r ) => r.method === 'POST' && ! r.url.includes( '/messages' )
		);
		expect( posts.length ).toBeGreaterThan( 0 );
		posts.forEach( ( r ) => {
			expect( r.body ).toHaveProperty( 'title' );
			expect( r.body ).not.toHaveProperty( 'post_id' );
		} );
		seen
			.filter( ( r ) => r.url.includes( '/messages' ) )
			.forEach( ( r ) => {
				expect( r.body ).toHaveProperty( 'content' );
				expect( r.body ).not.toHaveProperty( 'context_post_id' );
			} );
		// The clean-up DELETE ran for the throwaway conversation.
		expect( seen.some( ( r ) => r.method === 'DELETE' ) ).toBe( true );
	} );

	test( 'a heading is rewritten the same way', async ( { page } ) => {
		await mockPlume( page, () => ( {
			status: 200,
			body: { content: '[plume-rewrite]Shorter heading[/plume-rewrite]' },
		} ) );
		await insertBlock( page, 'core/heading', {
			content: 'A much longer heading about foxes',
			level: 2,
		} );
		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await page.getByRole( 'button', { name: 'Accept' } ).click();
		expect( await blockHtml( page ) ).toContain( 'Shorter heading' );
		await page.evaluate( () =>
			// @ts-ignore -- wp is the block editor's global.
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		expect( await blockHtml( page ) ).toContain(
			'A much longer heading about foxes'
		);
	} );

	test( 'a two-item list is restored by one undo', async ( { page } ) => {
		await mockPlume( page, () => ( {
			status: 200,
			body: {
				content: '[plume-rewrite]<ul><li>Eggs</li><li>Milk</li></ul>[/plume-rewrite]',
			},
		} ) );
		await insertBlock(
			page,
			'core/list',
			{ ordered: false },
			[
				[ 'core/list-item', { content: 'Two free-range eggs' } ],
				[ 'core/list-item', { content: 'A cup of oat milk' } ],
			]
		);
		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await page.getByRole( 'button', { name: 'Accept' } ).click();
		expect( await blockHtml( page ) ).toContain( '<li>Eggs</li>' );
		await page.evaluate( () =>
			// @ts-ignore -- wp is the block editor's global.
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		const html = await blockHtml( page );
		expect( html ).toContain( 'Two free-range eggs' );
		expect( html ).toContain( 'A cup of oat milk' );
	} );

	test( 'changes show by more than colour alone', async ( { page } ) => {
		const rewrites = [
			'The quick red fox jumps over the lazy dog near the river.',
			'Nothing here matches what stood before.',
		];
		await mockPlume( page, () => ( {
			status: 200,
			body: {
				content: `[plume-rewrite]${ rewrites.shift() }[/plume-rewrite]`,
			},
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		const styleOf = ( selector ) =>
			page.locator( selector ).first().evaluate( ( el ) => {
				const style = window.getComputedStyle( el );
				return { color: style.color, line: style.textDecorationLine };
			} );

		// A small edit: single words are marked.
		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Rewrite' } ).click();
		const plain = await styleOf( '.plume-inline-diff' );
		const removed = await styleOf( '.plume-inline-diff del' );
		const added = await styleOf( '.plume-inline-diff ins' );
		expect( removed.line ).toBe( 'line-through' );
		expect( added.line ).toBe( 'underline' );
		expect( removed.color ).not.toBe( plain.color );
		expect( added.color ).not.toBe( plain.color );
		await page.getByRole( 'button', { name: 'Reject' } ).click();

		// A full rewrite: the whole block is marked.
		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Rewrite' } ).click();
		const oldRow = await styleOf( '.plume-inline-diff__row--removed > div' );
		const newRow = await styleOf( '.plume-inline-diff__row--added > div' );
		expect( oldRow.line ).toBe( 'line-through' );
		expect( newRow.line ).toBe( 'underline' );
		expect( oldRow.color ).not.toBe( plain.color );
		expect( newRow.color ).not.toBe( plain.color );
	} );

	test( 'the preview stays on a phone screen', async ( { page } ) => {
		const PHONE_WIDTH = 390;
		await page.setViewportSize( { width: PHONE_WIDTH, height: 844 } );
		await mockPlume( page, () => ( {
			status: 200,
			body: { content: `[plume-rewrite]${ SHORTER }[/plume-rewrite]` },
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await expect( page.locator( '.plume-inline-diff' ) ).toBeVisible();
		const popover = page.locator(
			'.plume-inline-rewrite .components-popover__content'
		);
		// The popover settles after it opens, so wait for both edges.
		await expect( async () => {
			const box = await popover.boundingBox();
			expect( box?.x ?? -1 ).toBeGreaterThanOrEqual( 0 );
			expect( ( box?.x ?? 0 ) + ( box?.width ?? 0 ) ).toBeLessThanOrEqual(
				PHONE_WIDTH
			);
		} ).toPass();
	} );

	test( 'works from the keyboard alone', async ( { page } ) => {
		await mockPlume( page, () => ( {
			status: 200,
			body: { content: `[plume-rewrite]${ SHORTER }[/plume-rewrite]` },
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		// Real Tab presses from the block to the toolbar button.
		// Put keyboard focus in the block (selecting it by API does not), then
		// jump to the block toolbar with the editor's own shortcut.
		const canvas = page.locator( 'iframe[name="editor-canvas"]' );
		const scope = ( await canvas.count() )
			? canvas.contentFrame()
			: page;
		await scope.locator( '[data-type="core/paragraph"]' ).click();
		await page.keyboard.press( 'Alt+F10' );
		// The toolbar uses a roving tabindex: focus lands on its first item, so
		// arrow along it until Ask Plume has focus.
		for ( let i = 0; i < 10; i++ ) {
			const focused = await askButton( page ).evaluate(
				( el ) => el === document.activeElement
			);
			if ( focused ) {
				break;
			}
			await page.keyboard.press( 'ArrowRight' );
		}
		await expect( askButton( page ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		// Focus moves into the popover, onto its first control.
		await expect(
			page.getByRole( 'button', { name: 'Rewrite', exact: true } )
		).toBeFocused();
		await page.keyboard.press( 'Tab' ); // Make it shorter.
		await page.keyboard.press( 'Tab' ); // Elaborate.
		await page.keyboard.press( 'Tab' ); // Instruction field.
		await expect(
			page.getByRole( 'textbox', { name: 'Instruction for Plume' } )
		).toBeFocused();
		await page.keyboard.type( 'make it sound friendlier' );
		await page.keyboard.press( 'Enter' );
		await expect( page.locator( '.plume-inline-diff' ) ).toBeVisible();
		// The preview takes focus, so Accept is one key press away.
		await expect(
			page.getByRole( 'button', { name: 'Accept' } )
		).toBeFocused();
		await page.keyboard.press( 'Enter' );
		expect( await blockHtml( page ) ).toContain( SHORTER );
	} );

	test( 'a failed request shows the error state and leaves the block alone', async ( {
		page,
	} ) => {
		await mockPlume( page, () => ( {
			status: 500,
			body: { code: 'provider_error', message: 'Provider down.' },
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		const before = await blockHtml( page );
		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Rewrite' } ).click();
		// The core Notice has no alert role of its own; it is the error block.
		await expect(
			page.locator( '.plume-inline-rewrite__error .components-notice' )
		).toContainText( 'Provider down.' );
		expect( await blockHtml( page ) ).toBe( before );
	} );

	test( 'tap targets are at least 44px under a coarse pointer', async ( {
		page,
	} ) => {
		await mockPlume( page, () => ( {
			status: 200,
			body: { content: `[plume-rewrite]${ SHORTER }[/plume-rewrite]` },
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		const toggle = askButton( page );
		const toggleBox = await toggle.boundingBox();
		await toggle.click();
		const controls = page.locator(
			'.plume-inline-rewrite .components-button, .plume-inline-rewrite .components-text-control__input'
		);
		const count = await controls.count();
		expect( count ).toBeGreaterThan( 0 );
		// Only a touch device matches (pointer: coarse); on a mouse run the
		// rule is not applied, so the check is skipped there.
		const coarse = await page.evaluate(
			() => window.matchMedia( '(pointer: coarse)' ).matches
		);
		test.skip( ! coarse, 'Needs a touch (coarse pointer) project.' );
		expect( toggleBox?.height ?? 0 ).toBeGreaterThanOrEqual( 44 );
		for ( let i = 0; i < count; i++ ) {
			const box = await controls.nth( i ).boundingBox();
			expect( box?.height ?? 0 ).toBeGreaterThanOrEqual( 44 );
		}
	} );

	test( 'a conversational reply is shown as a message and never offered', async ( {
		page,
	} ) => {
		await mockPlume( page, () => ( {
			status: 200,
			body: {
				content:
					"I appreciate your request, but I need to clarify something. I don't have the ability to create images.",
			},
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		const before = await blockHtml( page );

		await askButton( page ).click();
		await page
			.getByRole( 'textbox', { name: 'Instruction for Plume' } )
			.fill( 'add a picture suitable for this introduction paragraph' );
		await page.keyboard.press( 'Enter' );

		await expect(
			page.locator( '.plume-inline-rewrite [role="status"]' )
		).toContainText( 'I need to clarify' );
		await expect( page.getByRole( 'button', { name: 'Accept' } ) ).toHaveCount( 0 );
		expect( await blockHtml( page ) ).toBe( before );

		await page.getByRole( 'button', { name: 'Close', exact: true } ).click();
		await expect( askButton( page ) ).toBeFocused();
		expect( await blockHtml( page ) ).toBe( before );
	} );

	test( 'an unmarked reply is shown as a message and never written', async ( {
		page,
	} ) => {
		await mockPlume( page, () => ( {
			status: 200,
			body: { content: SHORTER },
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		const before = await blockHtml( page );

		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await expect(
			page.locator( '.plume-inline-rewrite [role="status"]' )
		).toContainText( SHORTER );
		await expect( page.getByRole( 'button', { name: 'Accept' } ) ).toHaveCount( 0 );
		expect( await blockHtml( page ) ).toBe( before );

		await expect(
			page.getByRole( 'button', { name: 'Use this text instead' } )
		).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: 'Try again' } ) ).toBeVisible();
	} );

	test( 'refine: reject leaves the block alone, accept is one undo step', async ( {
		page,
	} ) => {
		let calls = 0;
		const seen = await mockPlume( page, () => ( {
			status: 200,
			body: {
				content: `[plume-rewrite]${
					calls++ === 0 ? SHORTER : 'The fox jumps.'
				}[/plume-rewrite]`,
			},
		} ) );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		const before = await blockHtml( page );

		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await expect( page.locator( '.plume-inline-diff' ) ).toBeVisible();

		// Keyboard only: Accept has focus, Tab to Reject, then to the Refine field.
		await expect( page.getByRole( 'button', { name: 'Accept' } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'textbox', { name: 'Refine' } ) ).toBeFocused();
		await page.keyboard.type( 'make it more formal' );
		await page.keyboard.press( 'Enter' );
		await expect( page.locator( '.plume-inline-diff' ) ).toContainText(
			'The fox jumps.'
		);

		await page.getByRole( 'button', { name: 'Reject' } ).click();
		expect( await blockHtml( page ) ).toBe( before );

		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await page.getByRole( 'button', { name: 'Accept' } ).click();
		expect( await blockHtml( page ) ).toContain( 'The fox jumps.' );
		await page.evaluate( () =>
			// @ts-ignore -- wp is the block editor's global.
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		expect( await blockHtml( page ) ).toBe( before );

		seen
			.filter( ( r ) => r.method === 'POST' && r.body )
			.forEach( ( r ) => {
				expect( r.body ).not.toHaveProperty( 'post_id' );
				expect( r.body ).not.toHaveProperty( 'context_post_id' );
			} );
	} );

	test( 'a reply to a refinement that is not a change stays under the proposal', async ( {
		page,
	} ) => {
		let calls = 0;
		const seen = await mockPlume( page, () => {
			const n = calls++;
			if ( n === 0 ) {
				return { status: 200, body: { content: `[plume-rewrite]${ SHORTER }[/plume-rewrite]` } };
			}
			if ( n === 1 ) {
				return {
					status: 200,
					body: { content: "I can't add a picture, but I can suggest a caption." },
				};
			}
			return { status: 200, body: { content: '[plume-rewrite]The fox jumps.[/plume-rewrite]' } };
		} );
		await insertBlock( page, 'core/paragraph', { content: ORIGINAL } );
		const before = await blockHtml( page );

		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await expect( page.locator( '.plume-inline-diff' ) ).toBeVisible();

		const field = page.getByRole( 'textbox', { name: 'Refine' } );
		await field.fill( 'Please add a picture.' );
		await field.press( 'Enter' );
		await expect(
			page.locator( '.plume-inline-rewrite__response' )
		).toContainText( "I can't add a picture" );
		await expect( page.locator( '.plume-inline-diff' ) ).toContainText( 'quick fox' );
		await expect( page.getByRole( 'button', { name: 'Accept' } ) ).toBeVisible();
		expect( await blockHtml( page ) ).toBe( before );

		await field.fill( 'Make it shorter still.' );
		await field.press( 'Enter' );
		await expect( page.locator( '.plume-inline-diff' ) ).toContainText( 'The fox jumps.' );
		await expect( page.locator( '.plume-inline-rewrite__response' ) ).toHaveCount( 0 );

		await page.getByRole( 'button', { name: 'Accept' } ).click();
		expect( await blockHtml( page ) ).toContain( 'The fox jumps.' );
		await page.evaluate( () =>
			// @ts-ignore -- wp is the block editor's global.
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		expect( await blockHtml( page ) ).toBe( before );

		seen
			.filter( ( r ) => r.method === 'POST' && r.body )
			.forEach( ( r ) => expect( r.body ).not.toHaveProperty( 'post_id' ) );
	} );

	test( 'the prompt keeps the block links and uses bracket markers', async ( {
		page,
	} ) => {
		const seen = await mockPlume( page, () => ( {
			status: 200,
			body: { content: `[plume-rewrite]${ SHORTER }[/plume-rewrite]` },
		} ) );
		await insertBlock( page, 'core/paragraph', {
			content: 'The quick <a href="https://example.com/a">brown fox</a> jumps over the lazy dog.',
		} );
		await askButton( page ).click();
		await page.getByRole( 'button', { name: 'Make it shorter' } ).click();
		await expect( page.locator( '.plume-inline-diff' ) ).toBeVisible();

		// The interception sees the client's body, before the server sanitises it.
		const message = seen.find( ( r ) => r.url.includes( '/messages' ) );
		expect( message?.body.content ).toContain( '[plume-source]' );
		expect( message?.body.content ).toContain( '<a href="https://example.com/a">brown fox</a>' );
		expect( message?.body.content ).toContain( 'Start your reply with [plume-rewrite]' );
	} );
} );
