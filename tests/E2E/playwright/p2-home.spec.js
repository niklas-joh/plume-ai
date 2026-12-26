// tests/E2E/playwright/p2-home.spec.js
// P2: the chat home, the first card, the menu and the old addresses.
//
// global-setup.js stores the connection choice, so the site opens on the home.
// The first card is asked for through `plumeData`, so no test changes the site.

const { test, expect } = require( '@playwright/test' );
const { wpLogin } = require( './helpers/login' );

const ADMIN = '/wp-admin/admin.php?page=';

// Plain permalinks send the route as an encoded `rest_route` argument.
const names = ( url, route ) => decodeURIComponent( url ).includes( route );

/**
 * Answers one REST route with fixed data, so no test writes to the site.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          route Part of the route.
 * @param {*}                               body  Response body.
 */
const stub = ( page, route, body ) =>
	page.route(
		( url ) => names( url.href, route ),
		( request ) =>
			request.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( body ),
			} )
	);

// The first card of a new site, on the first page load only; the load after a
// choice gets the real data. The test site may hold a Claude key (global-setup.js
// stores one when CI has it), and a site with a saved key has nothing preselected.
const showCardOnce = () => {
	if ( window.sessionStorage.getItem( 'plume-e2e-card' ) ) {
		return;
	}
	let data;
	Object.defineProperty( window, 'plumeData', {
		get() {
			return data;
		},
		set( value ) {
			window.sessionStorage.setItem( 'plume-e2e-card', '1' );
			data = {
				...value,
				connection: {
					...value.connection,
					showCard: true,
					canChoose: true,
					askUsage: true,
					hasOwnKey: false,
					ownWriter: '',
					creditsRefused: false,
				},
			};
		},
		configurable: false,
	} );
};

const PHONE = { width: 390, height: 844 };
const LAPTOP = { width: 1280, height: 800 };

/**
 * Asserts that a control is at least 44 px each way, the tap-target size.
 *
 * @param {import('@playwright/test').Locator} control Control.
 */
const expectTapTarget = async ( control ) => {
	// Polled: a dialog scales in, so the first measure can be short.
	await expect
		.poll( async () => {
			const box = await control.boundingBox();
			return Math.round( Math.min( box.width, box.height ) );
		} )
		.toBeGreaterThanOrEqual( 44 );
};

test.describe( 'P2: chat home', () => {
	test.beforeEach( async ( { page } ) => {
		await wpLogin( page );
	} );

	test( 'the first card requests nothing until a choice, then opens the home', async ( {
		page,
	} ) => {
		await page.addInitScript( showCardOnce );

		const requests = [];
		page.on( 'request', ( request ) => {
			if ( names( request.url(), 'plume/v1/' ) ) {
				requests.push( request.url() );
			}
		} );
		let chosen = null;
		await page.route(
			( url ) => names( url.href, 'plume/v1/connection' ),
			async ( route ) => {
				chosen = route.request().postDataJSON();
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( { status: 'ready' } ),
				} );
			}
		);

		await page.goto( `${ ADMIN }plume` );
		await expect(
			page.getByRole( 'heading', { name: 'Welcome to Plume' } )
		).toBeVisible();
		expect( requests ).toEqual( [] );

		await page.getByRole( 'button', { name: 'Skip and continue' } ).click();

		await expect( page.locator( '.plume-home' ) ).toBeVisible();
		expect( chosen ).toEqual( { route: 'managed', share_usage: false } );
	} );

	test( 'the menu has four entries', async ( { page } ) => {
		await page.goto( `${ ADMIN }plume` );

		await expect(
			page.locator( '#toplevel_page_plume .wp-submenu a' )
		).toHaveText( [ 'Chat', 'SEO', 'Images', 'Settings' ] );
	} );

	test( 'the old addresses still open', async ( { page } ) => {
		await page.goto( `${ ADMIN }plume-chat` );
		await expect( page ).toHaveURL( /page=plume$/ );
		await expect( page.locator( '.plume-home' ) ).toBeVisible();

		for ( const [ old, plan ] of [
			[ 'plume-usage', /page=plume-settings&tab=usage$/ ],
			[ 'plume-upgrade', /page=plume-settings&tab=usage#plume-plan$/ ],
		] ) {
			await page.goto( `${ ADMIN }${ old }` );
			await expect( page ).toHaveURL( plan );
			await expect(
				page.getByRole( 'tabpanel', { name: 'Plan and usage' } )
			).toContainText( 'Current plan' );
		}
	} );

	test( 'the command palette offers Chat once and no Upgrade', async ( {
		page,
	} ) => {
		await page.goto( `${ ADMIN }plume` );
		await page.waitForFunction(
			() =>
				// @ts-ignore -- wp is the admin's global.
				!! window.wp?.commands &&
				// @ts-ignore -- wp is the admin's global.
				!! window.wp?.data?.select( 'core/commands' )
		);
		await page.evaluate( () => {
			// @ts-ignore -- wp is the admin's global.
			window.wp.data.dispatch( 'core/commands' ).open();
		} );
		const palette = page.locator( '.commands-command-menu' );
		const input = palette.locator( 'input' ).first();

		await input.fill( 'Plume AI' );
		await expect(
			palette.getByRole( 'option', { name: /Plume AI > Chat\b/ } )
		).toHaveCount( 1 );
		await expect(
			palette.getByRole( 'option', { name: /Upgrade/ } )
		).toHaveCount( 0 );
	} );

	for ( const size of [ PHONE, LAPTOP ] ) {
		test( `the post picker keeps its search box on screen at ${ size.width } wide`, async ( {
			page,
		} ) => {
			await page.setViewportSize( size );
			await stub(
				page,
				'plume/v1/search-posts',
				Array.from( { length: 30 }, ( _, i ) => ( {
					id: i + 1,
					title: `Linen care ${ i + 1 }`,
					type_label: 'Post',
				} ) )
			);
			await page.goto( `${ ADMIN }plume` );
			await page.getByRole( 'button', { name: 'Add a post' } ).click();

			const search = page.locator( '.plume-context-picker__input' );
			await search.fill( 'linen' );
			await expect(
				page.locator( '.plume-context-picker__item' )
			).toHaveCount( 30 );

			await expect( search ).toBeInViewport( { ratio: 1 } );
		} );
	}

	for ( const size of [ PHONE, LAPTOP ] ) {
		test( `long words wrap inside their bubbles at ${ size.width } wide`, async ( {
			page,
		} ) => {
			await page.setViewportSize( size );
			const word = 'linen'.repeat( 60 );
			await stub( page, 'plume/v1/conversations/1/messages', [
				{ id: 1, role: 'user', content: word },
				{ id: 2, role: 'assistant', content: `See ${ word }` },
			] );
			await stub( page, 'plume/v1/conversations/1/pending-plan', {} );
			await page.goto( `${ ADMIN }plume&chat=1` );

			const bubbles = page.locator( '.plume-bubble__content' );
			await expect( bubbles.filter( { hasText: word } ) ).toHaveCount(
				2
			);
			const clipped = await bubbles.evaluateAll( ( all ) =>
				all.filter( ( el ) => el.scrollWidth > el.clientWidth + 1 )
			);
			expect( clipped ).toHaveLength( 0 );
		} );

		test( `History controls are tap targets at ${ size.width } wide`, async ( {
			page,
		} ) => {
			await page.setViewportSize( size );
			await stub( page, 'plume/v1/conversations', [
				{ id: 1, title: 'Spring ideas', updated_at: '2026-01-05' },
			] );
			await page.goto( `${ ADMIN }plume` );
			await page.getByRole( 'button', { name: 'History' } ).click();
			const dialog = page.getByRole( 'dialog' );
			await expectTapTarget(
				dialog.getByRole( 'button', { name: 'Close' } )
			);

			await dialog
				.getByRole( 'button', {
					name: 'Delete conversation: Spring ideas',
				} )
				.click();
			await expectTapTarget(
				dialog.getByRole( 'button', {
					name: 'Confirm delete conversation: Spring ideas',
				} )
			);
			await expectTapTarget(
				dialog.getByRole( 'button', { name: 'Cancel delete' } )
			);
		} );

		test( `the privacy link is a tap target at ${ size.width } wide`, async ( {
			page,
		} ) => {
			await page.setViewportSize( size );
			await page.addInitScript( showCardOnce );
			await page.goto( `${ ADMIN }plume` );

			const link = page.getByRole( 'link', {
				name: /What is sent, and where/,
			} );
			const box = await link.boundingBox();
			expect( Math.round( box.height ) ).toBeGreaterThanOrEqual( 44 );
		} );
	}
} );
