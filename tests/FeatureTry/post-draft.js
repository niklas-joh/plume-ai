/**
 * Ask from Plume home for a post with comparisons and a code snippet, read the draft beside
 * the chat and save it. The real model writes the Markdown. The scenario shows the post as a
 * visitor and as the editor see it, so that lost words or a broken block can be spotted.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'Write a short blog post for our resellers about ordering cakes: one order is > 2 cakes and < 40, and include a short JavaScript snippet that checks it.'
	);
	await shot( 'draft-beside' );

	const save = page.getByRole( 'button', { name: 'Save as draft', exact: true } );
	await save.click();
	await save.waitFor( { state: 'detached' } );

	const [ post ] = await page.evaluate( () =>
		window.wp.apiFetch( {
			path: '/wp/v2/posts?status=draft&per_page=1&orderby=id&order=desc',
		} )
	);
	await page.goto( `${ url }/?p=${ post.id }&preview=true` );
	await shot( 'post' );

	await page.goto(
		`${ url }/wp-admin/post.php?post=${ post.id }&action=edit`
	);
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( 'h1' )
		.waitFor();
	await shot( 'editor' );
};
