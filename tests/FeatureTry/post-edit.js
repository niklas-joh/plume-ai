/**
 * Ask from Plume home to change one line of a published post that has a link, a picture and a
 * list, approve the change and open the post. The real model chooses what to keep and what to
 * write. The scenario fails when the change does not land or anything else in the post is lost.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	const kept = [
		`<a href="${ url }/?page_id=2">order form</a>`,
		`<img src="${ url }/wp-includes/images/media/default.png" alt="A cake box"/>`,
		'<li>Delivery within 10 miles</li>',
	];
	const content = `<!-- wp:heading -->
<h2 class="wp-block-heading">How to order</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Send us a note through our ${ kept[ 0 ] }, or ring the shop.</p>
<!-- /wp:paragraph -->

<!-- wp:image -->
<figure class="wp-block-image">${ kept[ 1 ] }</figure>
<!-- /wp:image -->

<!-- wp:paragraph -->
<p>We need three days notice for any cake.</p>
<!-- /wp:paragraph -->

<!-- wp:list -->
<ul class="wp-block-list"><!-- wp:list-item -->
<li>Collection from the shop</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
${ kept[ 2 ] }
<!-- /wp:list-item --></ul>
<!-- /wp:list -->`;

	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	const post = await page.evaluate(
		( data ) =>
			window.wp.apiFetch( { path: '/wp/v2/posts', method: 'POST', data } ),
		{ title: 'Ordering cakes for Christmas', status: 'publish', content }
	);

	await ask(
		'On my post about ordering cakes for Christmas, change the notice period from three days to five days.'
	);
	await shot( 'review' );

	const apply = page.getByRole( 'button', { name: 'Apply update' } );
	await apply.click();
	await apply.waitFor( { state: 'detached' } );

	const saved = await page.evaluate(
		( id ) =>
			window.wp.apiFetch( { path: `/wp/v2/posts/${ id }?context=edit` } ),
		post.id
	);
	await page.goto( `${ url }/?p=${ post.id }` );
	await shot( 'post' );

	const lost = kept.filter( ( part ) => ! saved.content.raw.includes( part ) );
	if ( lost.length ) {
		throw new Error( `Lost from the post: ${ lost.join( ' ' ) }` );
	}
	if ( ! saved.content.raw.includes( 'five days' ) ) {
		throw new Error( 'The notice period was not changed.' );
	}
};
