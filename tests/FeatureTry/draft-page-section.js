/**
 * Ask from Plume home for a new section on a draft page, naming the page by its title only.
 * The real model has to find the draft itself. Chat then hands the change to the page editor,
 * and the scenario saves it and shows what the page looks like to a visitor.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'Add a short section about gift vouchers to my Christmas orders page.'
	);
	await shot( 'chat-reply' );

	// A change chat has already worked out is put in as the page opens. Otherwise
	// the editor waits for the person to ask.
	const open = page.getByRole( 'link', { name: /^Open the page/ } );
	const applies = ( await open.textContent() ).includes( 'apply' );
	if ( applies ) {
		// The card must not read as if the section is there already.
		await page.getByText( 'Nothing has changed yet.' ).waitFor();
	}
	await open.click();
	if ( ! applies ) {
		await page.getByRole( 'button', { name: 'Make the change' } ).click();
	}
	await page.locator( '.plume-page-change__result' ).waitFor();
	await shot( 'page-changed' );

	await page.keyboard.press( 'Control+s' );
	await page.waitForFunction( () => {
		const editor = window.wp.data.select( 'core/editor' );
		return ! editor.isEditedPostDirty() && ! editor.isSavingPost();
	} );
	const id = await page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	await page.goto( `${ url }/?page_id=${ id }&preview=true` );
	await shot( 'page-saved' );
};
