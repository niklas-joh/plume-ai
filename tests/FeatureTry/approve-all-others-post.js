/**
 * With changes set to Approve all, ask chat to change a post that someone else wrote.
 * The real model has to read the post first, so the change waits on its card. The
 * scenario approves it and shows what a visitor sees.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	// A post by a second writer on the site.
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	const link = await page.evaluate( async () => {
		const writer = await window.wp.apiFetch( {
			path: '/wp/v2/users',
			method: 'POST',
			data: {
				username: 'sam',
				email: 'sam@example.test',
				password: window.crypto.randomUUID(),
				roles: [ 'author' ],
			},
		} );
		const post = await window.wp.apiFetch( {
			path: '/wp/v2/posts',
			method: 'POST',
			data: {
				title: 'Spring opening hours',
				content:
					'<!-- wp:paragraph --><p>From March we open at nine, and at ten on Sundays.</p><!-- /wp:paragraph -->',
				status: 'publish',
				author: writer.id,
			},
		} );
		return post.link;
	} );

	await page.goto( `${ url }/wp-admin/admin.php?page=plume-settings` );
	await page.getByRole( 'tab', { name: 'Features' } ).click();
	for ( const name of [
		'Change existing posts and pages',
		'Publish or schedule',
	] ) {
		await page
			.getByRole( 'combobox', { name } )
			.selectOption( { label: 'Approve all' } );
	}
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await page.waitForTimeout( 2000 );

	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'On the Spring opening hours post, change the weekday opening time from nine to eight.'
	);
	const apply = page.getByRole( 'button', { name: 'Apply update' } );
	await apply.waitFor();
	await shot( 'waits-on-card' );

	await apply.click();
	await page.getByText( 'Post updated.' ).first().waitFor();
	await shot( 'applied' );

	await page.goto( link );
	await shot( 'post-after' );
};
