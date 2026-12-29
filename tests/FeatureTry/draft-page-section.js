/**
 * Ask from Plume home for a new section on a draft page, naming the page by its title only.
 * The real model has to find the draft itself. Chat then hands the change to the page editor,
 * where the owner picks the new section and asks beside the page for it to be shorter, saves,
 * and sees the page as a visitor would. The page is hand-made on a see-through background,
 * which the new section has to fit.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	// The page as it was, so that the new section can be set beside what was there.
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	const [ before ] = await page.evaluate( () =>
		window.wp.apiFetch( {
			path: '/wp/v2/pages?status=draft&search=Christmas%20orders',
		} )
	);
	await page.goto( `${ url }/?page_id=${ before.id }&preview=true` );
	await shot( 'page-before' );

	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'Add a short section about gift vouchers to my Christmas orders page.'
	);
	await shot( 'chat-reply' );

	// A change chat has already worked out is put in as the page opens. Otherwise
	// the words wait in the message box for the person to send.
	const open = page.getByRole( 'link', { name: /^Open the page/ } );
	const applies = ( await open.textContent() ).includes( 'apply' );
	if ( applies ) {
		// The card must not read as if the section is there already.
		await page.getByText( 'Nothing has changed yet.' ).waitFor();
	}
	await open.click();
	const box = page.locator( '.plume-composer__input' );
	await box.waitFor();
	if ( ! applies ) {
		await box.press( 'Enter' );
	}
	await page.locator( '.plume-page-change__result' ).waitFor();
	await page.evaluate( () =>
		window.wp.data
			.dispatch( 'core/preferences' )
			.set( 'core/edit-post', 'welcomeGuide', false )
	);
	await shot( 'page-changed' );

	const content = () =>
		page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getEditedPostContent()
		);
	const sections = () =>
		page.evaluate( () =>
			window.wp.blocks
				.parse(
					window.wp.data.select( 'core/editor' ).getEditedPostContent()
				)
				.map( ( block ) => window.wp.blocks.serialize( [ block ] ) )
		);
	const added = await sections();
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.getByText( /voucher/i )
		.first()
		.click();
	await page.locator( '.plume-composer__picked' ).waitFor();
	await shot( 'section-picked' );

	const unshortened = await content();
	await ask( 'Make this section shorter.' );
	await page.waitForFunction(
		( was ) =>
			window.wp.data.select( 'core/editor' ).getEditedPostContent() !==
			was,
		unshortened
	);
	await page.getByText( 'Changing your page…' ).waitFor( { state: 'hidden' } );
	await shot( 'section-changed' );
	const shortened = await sections();
	const others = added.filter( ( section ) => ! /voucher/i.test( section ) );
	if ( ! others.every( ( section ) => shortened.includes( section ) ) ) {
		throw new Error( 'A section other than the picked one changed.' );
	}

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
