/**
 * Pick a design in the message box, ask for a page in the owner's words, then
 * change the design on its card. The real model writes the page. The scenario
 * opens it, shows what a visitor would see and says whether the price, the
 * opening days and the address the owner gave are on it.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	const designer = page.locator( '.plume-designer' );
	const use = async ( design ) => {
		await designer
			.locator( '.plume-designer__item', { hasText: design } )
			.click();
		await designer.locator( '.plume-designer__preview iframe' ).waitFor();
		await shot( `designer-${ design.toLowerCase() }` );
		await designer
			.getByRole( 'button', { name: 'Use this design' } )
			.click();
		await designer.waitFor( { state: 'detached' } );
	};

	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await page.locator( '.plume-composer .plume-design-button' ).click();
	await use( 'Mosaic' );

	await ask(
		'Make me a page about ordering our cakes. A sponge cake is £25, we are open Tuesday to Saturday, 9 to 5, and questions go to /contact/.'
	);
	const card = page.locator( '.plume-page-card' );
	const button = card.locator( '.plume-design-button' );
	await button.waitFor();
	await shot( 'page-card' );

	await button.click();
	await use( 'Magazine' );
	await button.filter( { hasText: 'Magazine' } ).waitFor();

	await card.getByRole( 'button', { name: 'Open the page' } ).click();
	await page.waitForURL( /post\.php/ );
	await page.waitForFunction( () =>
		window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
	);
	await shot( 'page-in-editor' );
	const id = await page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	await page.goto( `${ url }/?page_id=${ id }&preview=true` );
	await shot( 'page-draft' );

	const words = await page.locator( 'main' ).innerText();
	const found = ( yes ) => ( yes ? 'yes' : 'no' );
	return [
		`price on the page: ${ found( words.includes( '£25' ) ) }`,
		`opening days on the page: ${ found( /Tuesday/.test( words ) ) }`,
		`link to the address given: ${ found(
			( await page.locator( 'main a[href="/contact/"]' ).count() ) > 0
		) }`,
	];
};
