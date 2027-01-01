/**
 * Ask for a page from an old website by its address alone, then paste its words.
 * The real model answers. The first message must bring a question and no page,
 * the second a page that holds the pasted facts, although it names an address too.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	const cards = page.locator( '.plume-page-card' );

	await ask(
		'Make me a new About page from our old website, https://hilltop-bakery.example'
	);
	await shot( 'asks-for-words' );
	if ( await cards.count() ) {
		throw new Error( 'A page was written before its words were pasted.' );
	}

	await ask(
		'Here are the words from it: "Hilltop Bakery has baked in Ely since 1998. We open Tuesday to Saturday, 8:00-16:00. A sourdough loaf is £4.50." Please also link to our flour mill, https://millers.example'
	);
	const card = cards.first();
	await card.waitFor();
	await shot( 'page-card' );

	await card.getByRole( 'button', { name: 'Open the page' } ).click();
	await page.waitForURL( /post\.php/ );
	await page.waitForFunction( () =>
		window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
	);
	const id = await page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	await page.goto( `${ url }/?page_id=${ id }&preview=true` );
	await shot( 'page-draft' );

	const words = await page.locator( 'main' ).innerText();
	const found = ( yes ) => ( yes ? 'yes' : 'no' );
	return [
		`year on the page: ${ found( words.includes( '1998' ) ) }`,
		`price on the page: ${ found( words.includes( '4.50' ) ) }`,
		`link to the mill: ${ found(
			( await page
				.locator( 'main a[href^="https://millers.example"]' )
				.count() ) > 0
		) }`,
	];
};
