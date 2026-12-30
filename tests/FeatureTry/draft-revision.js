/**
 * Ask from Plume home for a post, then ask in the chat for a shorter opening while the draft
 * still waits. The real model is given the waiting draft, and should change only the opening.
 * The scenario shows both versions beside the chat and saves the second one.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	/**
	 * The draft that waits for review in the newest chat.
	 *
	 * @return {Promise<?Object>} The pending plan.
	 */
	const waiting = () =>
		page.evaluate( async () => {
			const [ chat ] = await window.wp.apiFetch( {
				path: '/plume/v1/conversations',
			} );
			const answer = await window.wp.apiFetch( {
				path: `/plume/v1/conversations/${ chat.id }/pending-plan`,
			} );
			return answer.pending_plan;
		} );

	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'Write a short blog post for our customers about ordering a celebration cake, with a few subheadings.'
	);
	await shot( 'first-draft' );
	const first = await waiting();

	await ask(
		'Make the opening paragraph shorter and leave the rest as it is.'
	);
	await shot( 'second-draft' );
	const second = await waiting();
	if ( ! first || ! second || first.id === second.id ) {
		throw new Error( 'Asking for a change did not give a new draft.' );
	}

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
};
