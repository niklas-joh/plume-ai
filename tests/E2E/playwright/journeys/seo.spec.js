// @ts-check
const { test, expect } = require( '@playwright/test' );
const { wpLogin } = require( '../helpers/login' );

const TITLE =
	'How to Build Comprehensive WordPress Plugin Tests | Dev Guide';
const DESCRIPTION =
	'A definitive guide to adding integration tests using wp-env and Playwright for WordPress plugins.';

test.describe( 'SEO journey', () => {
	test.beforeEach( async ( { page } ) => {
		await wpLogin( page );
	} );

	/**
	 * Opens the SEO screen and the work area of the newest post or page. A fresh
	 * WordPress site has one of each.
	 *
	 * @param {import('@playwright/test').Page} page
	 * @return {Promise<import('@playwright/test').Locator>} The plugin's screen.
	 */
	async function openFirstPost( page ) {
		await page.goto( '/wp-admin/admin.php?page=plume-seo' );
		const screen = page.locator( '#plume-seo' );
		await screen
			.getByRole( 'button', { name: /^Open / } )
			.first()
			.click( { timeout: 15000 } );
		return screen;
	}

	test( 'lists posts and pages with filters and a search', async ( {
		page,
	} ) => {
		await page.goto( '/wp-admin/admin.php?page=plume-seo' );
		const screen = page.locator( '#plume-seo' );

		await expect(
			screen.getByRole( 'group', { name: 'Filter posts' } )
		).toBeVisible( { timeout: 15000 } );
		await expect(
			screen.getByRole( 'searchbox', { name: 'Search posts and pages' } )
		).toBeVisible();
		await expect(
			screen.getByRole( 'button', { name: /^Open / } ).first()
		).toBeVisible();
	} );

	test( 'generates SEO suggestions and renders specific fixture response text', async ( {
		page,
	} ) => {
		// Mock the seo/generate endpoint, so no model is called. The work area
		// asks for it by path, so WordPress picks the address. The predicate
		// matches both pretty (/wp-json/.../seo/generate) and plain
		// (?rest_route=.../seo/generate) formats.
		await page.route(
			( url ) => url.href.includes( 'seo/generate' ),
			async ( route ) => {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						meta_title: TITLE,
						og_description: DESCRIPTION,
						excerpt:
							'Learn to add integration and E2E tests to your WordPress plugin.',
						alt_text:
							'Developer at laptop writing PHP integration tests',
					} ),
				} );
			}
		);

		const screen = await openFirstPost( page );
		await screen.getByRole( 'button', { name: 'Generate SEO' } ).click();
		// Asked only when the post already has values saved.
		const writeNew = page.getByRole( 'button', { name: 'Write new' } );
		if ( await writeNew.isVisible() ) {
			await writeNew.click();
		}

		await expect(
			screen.getByRole( 'textbox', { name: 'Meta title' } )
		).toHaveValue( TITLE, { timeout: 10000 } );
		await expect(
			screen.getByRole( 'textbox', { name: 'OG description' } )
		).toHaveValue( DESCRIPTION );
	} );

	test( 'shows the four SEO fields once a post is open', async ( {
		page,
	} ) => {
		const screen = await openFirstPost( page );

		for ( const name of [
			'Meta title',
			'OG description',
			'Excerpt',
			'Featured image alt text',
		] ) {
			await expect(
				screen.getByRole( 'textbox', { name } )
			).toBeVisible();
		}
	} );
} );
