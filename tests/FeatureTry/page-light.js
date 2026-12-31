/**
 * On a theme with a dark background, ask for a page, then ask for it without
 * the dark background, in the owner's words. The real model writes both. The
 * scenario opens the second one and says which background a visitor would see.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await page.waitForFunction( () => window.wp?.apiFetch );
	// Give the theme a dark page, as a dark theme would have.
	await page.evaluate( async () => {
		const [ theme ] = await window.wp.apiFetch( {
			path: '/wp/v2/themes?status=active',
		} );
		await window.wp.apiFetch( {
			url: theme._links[ 'wp:user-global-styles' ][ 0 ].href,
			method: 'POST',
			data: {
				styles: { color: { background: '#0f172a', text: '#f1f5f9' } },
			},
		} );
	} );

	const cards = page.locator( '.plume-page-card' );
	await ask(
		'Can you suggest a new contact page for me? Email is hello@example.com and we are open Tuesday to Saturday, 9 to 5.'
	);
	await cards.first().waitFor();
	await shot( 'first-card' );

	await ask( 'Can you avoid having a dark background?' );
	await cards.nth( 1 ).waitFor();
	await shot( 'second-card' );

	await cards.last().getByRole( 'button', { name: 'Open the page' } ).click();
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

	const background = await page
		.locator( 'main' )
		.evaluate( ( main ) => window.getComputedStyle( main ).backgroundColor );
	return [ `background of the page a visitor sees: ${ background }` ];
};
