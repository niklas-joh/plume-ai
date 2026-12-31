/**
 * On a theme with a dark background, ask for a page, then ask for it again
 * without the dark background. The real model writes both. The scenario opens
 * the second one, says which background a visitor would see, and gives the
 * theme its own colours back.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await page.waitForFunction( () => window.wp?.apiFetch );
	// Give the theme a dark page, as a dark theme would have.
	const before = await page.evaluate( async () => {
		const [ theme ] = await window.wp.apiFetch( {
			path: '/wp/v2/themes?status=active',
		} );
		const href = theme._links[ 'wp:user-global-styles' ][ 0 ].href;
		const { styles } = await window.wp.apiFetch( { url: href } );
		await window.wp.apiFetch( {
			url: href,
			method: 'POST',
			data: {
				styles: { color: { background: '#0f172a', text: '#f1f5f9' } },
			},
		} );
		return { href, styles };
	} );

	try {
		return await lightPage( { page, url, ask, shot } );
	} finally {
		// Later scenarios share this site.
		await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
		await page.waitForFunction( () => window.wp?.apiFetch );
		await page.evaluate(
			( { href, styles } ) =>
				window.wp.apiFetch( {
					url: href,
					method: 'POST',
					data: { styles },
				} ),
			before
		);
	}
};

async function lightPage( { page, url, ask, shot } ) {
	const cards = page.locator( '.plume-page-card' );
	await ask(
		'Please make me a new contact page. Our email is hello@example.com and we open Tuesday to Saturday, 9 to 5.'
	);
	await cards.first().waitFor();
	await shot( 'first-card' );

	await ask( 'Could you make it without the dark background?' );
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
		.evaluate(
			( main ) => window.getComputedStyle( main ).backgroundColor
		);
	return [ `background of the page a visitor sees: ${ background }` ];
}
