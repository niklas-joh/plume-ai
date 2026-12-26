/**
 * On the SEO screen, have Plume write one field at a time for a page, accept one
 * and decline another. The real model writes each field. The scenario reloads to
 * show what was kept.
 */
'use strict';

module.exports = async ( { page, url, shot } ) => {
	const screen = page.locator( '#plume-seo' );
	const open = () =>
		screen.getByRole( 'button', { name: 'Open Our cakes' } ).click();
	const button = ( name ) =>
		screen.getByRole( 'button', { name, exact: true } );

	await page.goto( `${ url }/wp-admin/admin.php?page=plume-seo` );
	await open();

	await button( 'Generate meta title' ).click();
	await button( 'Accept meta title' ).waitFor();
	await shot( 'seo-title-written' );
	await button( 'Accept meta title' ).click();
	await screen.getByText( 'Saved.', { exact: true } ).waitFor();

	await button( 'Generate excerpt' ).click();
	await button( 'Decline excerpt' ).waitFor();
	await shot( 'seo-excerpt-written' );
	await button( 'Decline excerpt' ).click();

	await button( 'Generate OG description' ).click();
	await button( 'Accept OG description' ).waitFor();
	await button( 'Accept OG description' ).click();
	await button( 'Accept OG description' ).waitFor( { state: 'detached' } );
	await shot( 'seo-two-saved' );

	// What is left after a reload is what was accepted.
	await page.reload();
	await open();
	await button( 'Generate meta title' ).waitFor();
	await shot( 'seo-after-reload' );
};
