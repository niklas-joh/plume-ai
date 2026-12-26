/**
 * Ask from Plume home for a new section on a draft page, naming the page by its title only.
 * The real model has to find the draft itself. Chat then hands the change to the page editor,
 * where the owner confirms it, and the scenario shows what the page looks like afterwards.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'Add a short section about gift vouchers to my Christmas orders page.'
	);
	await shot( 'chat-reply' );

	await page.getByText( 'Open the page to change it' ).click();
	await page.getByRole( 'button', { name: 'Make the change' } ).click();
	const spinner = page.locator( '.components-spinner' ).first();
	await spinner
		.waitFor( { state: 'visible', timeout: 10000 } )
		.catch( () => {} );
	await spinner.waitFor( { state: 'hidden' } );
	await page.waitForTimeout( 3000 );
	await shot( 'page-changed' );
};
