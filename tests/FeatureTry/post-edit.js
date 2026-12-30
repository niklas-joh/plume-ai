/**
 * Ask from Plume home to change one line of a published post that has a link, a picture and a
 * list, approve the change and open the post. The real model chooses what to keep and what to
 * write. The scenario fails when the change does not land or anything else in the post is lost.
 * It then asks, in a new chat, only to make the post easier to read, and fails unless that one
 * message brings up a change to check, without chat asking first.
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

<!-- wp:paragraph -->
<p>It should furthermore be noted that, in the event that a customer happens to be desirous of having a particular message piped onto the top of their cake, which is something that we are more than happy to be able to accommodate, it is of considerable importance that the precise wording in question, including the spelling of any and all names that may be involved, is communicated to us at the very same point in time at which the order itself is being placed, on account of the fact that alterations made subsequent to that point cannot in every instance be guaranteed.</p>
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

	// A new chat, so the change above cannot lead the model.
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'Make my post about ordering cakes for Christmas easier to read.'
	);
	await shot( 'easier-to-read' );
	await apply.waitFor( { timeout: 15000 } ).catch( () => {
		throw new Error( 'Chat did not offer the change to check.' );
	} );
};
