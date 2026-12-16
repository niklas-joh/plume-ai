// tests/E2E/playwright/p1-activation.spec.js
// P1 smoke tests — verify the plugin activates cleanly.
//
// Uses nj_agent (administrator) created by global-setup.js.
// Base URL is controlled by WP_BASE_URL env var (default: http://localhost:8888).
// Run: npx playwright test tests/E2E/playwright/p1-activation.spec.js

const { test, expect } = require( '@playwright/test' );
const { wpLogin } = require( './helpers/login' );

// ---------------------------------------------------------------------------

test.describe( 'P1 — Plugin activation', () => {

	test( 'Admin menu item "Plume" appears after activation', async ( { page } ) => {
		await wpLogin( page );
		await page.goto( '/wp-admin/' );
		await expect( page.locator( '#adminmenu' ) ).toContainText( 'Plume' );
	} );

	test( 'Chat page renders the React mount point (#plume-chat)', async ( { page } ) => {
		await wpLogin( page );
		await page.goto( '/wp-admin/admin.php?page=plume-chat' );
		await expect( page.locator( '#plume-chat' ) ).toBeAttached();
	} );

	test( 'Plugin page loads without PHP fatal errors', async ( { page } ) => {
		await wpLogin( page );
		await page.goto( '/wp-admin/admin.php?page=plume' );
		await expect( page ).not.toHaveTitle( /Fatal error/i );
		// Also confirm the page title is not a generic WordPress error.
		await expect( page ).not.toHaveTitle( /Error/i );
	} );

} );
