/**
 * On a theme that prints the page title, ask for a page about one person. The
 * real model writes it. The scenario opens the page, says what the theme's title
 * and the first heading below it read, which should not be the same words, and
 * gives the site its own theme back.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	const themes = `${ url }/wp-admin/themes.php`;
	const activate = async ( slug ) => {
		await page.goto( themes );
		const link = page.locator( `.theme[data-slug="${ slug }"] a.activate` );
		await page.goto(
			new URL( await link.getAttribute( 'href' ), themes ).href
		);
	};

	await page.goto( themes );
	const before = await page
		.locator( '.theme.active' )
		.getAttribute( 'data-slug' );
	await activate( 'twentytwentythree' );

	try {
		await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
		await ask(
			'Please make me a new About page. I am Anna Berg, a piano teacher in Leeds. I teach children and adults at home, on weekdays after 3pm.'
		);
		const card = page.locator( '.plume-page-card' ).last();
		await card.waitFor();
		await shot( 'card' );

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

		const headings = await page
			.locator( 'main :is(h1, h2)' )
			.allInnerTexts();
		return [
			`title the theme prints: ${ headings[ 0 ] }`,
			`first heading of the page: ${ headings[ 1 ] }`,
		];
	} finally {
		await activate( before );
	}
};
