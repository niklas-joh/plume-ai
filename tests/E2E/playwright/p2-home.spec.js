// tests/E2E/playwright/p2-home.spec.js
// P2: the chat home, the first card, the menu and the old addresses.
//
// global-setup.js stores the connection choice, so the site opens on the home.
// The first card is asked for through `plumeData`, so no test changes the site.

const { test, expect } = require( '@playwright/test' );
const { wpLogin } = require( './helpers/login' );

const ADMIN = '/wp-admin/admin.php?page=';

test.describe( 'P2: chat home', () => {
	test.beforeEach( async ( { page } ) => {
		await wpLogin( page );
	} );

	test( 'the first card requests nothing until a choice, then opens the home', async ( {
		page,
	} ) => {
		// Show the card on the first page load only; the load after the choice
		// gets the real data.
		await page.addInitScript( () => {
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
						},
					};
				},
				configurable: false,
			} );
		} );

		// Plain permalinks send the route as an encoded `rest_route` argument.
		const names = ( url, route ) =>
			decodeURIComponent( url ).includes( route );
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

	test( 'the menu has five entries', async ( { page } ) => {
		await page.goto( `${ ADMIN }plume` );

		await expect(
			page.locator( '#toplevel_page_plume .wp-submenu a' )
		).toHaveText( [
			'Chat',
			'SEO',
			'Images',
			'Settings',
			'Plan and usage',
		] );
	} );

	test( 'the old addresses still open', async ( { page } ) => {
		await page.goto( `${ ADMIN }plume-chat` );
		await expect( page ).toHaveURL( /page=plume$/ );
		await expect( page.locator( '.plume-home' ) ).toBeVisible();

		await page.goto( `${ ADMIN }plume-upgrade` );
		await expect( page ).toHaveURL( /page=plume-usage#plume-plan$/ );
		await expect( page.locator( '#plume-plan' ) ).toBeVisible();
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
} );
