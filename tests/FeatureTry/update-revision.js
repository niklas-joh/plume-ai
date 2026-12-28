/**
 * Ask chat to change a saved post, then ask for one more change before approving it. The real
 * model is given the waiting proposal, and its second one should hold both changes. The
 * scenario shows both cards, applies the second and shows what a visitor sees.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	const link = await page.evaluate( async () => {
		const post = await window.wp.apiFetch( {
			path: '/wp/v2/posts',
			method: 'POST',
			data: {
				title: 'Spring opening hours',
				content:
					'<!-- wp:paragraph --><p>From March we open at nine on weekdays.</p><!-- /wp:paragraph -->\n\n' +
					'<!-- wp:paragraph --><p>On Sundays we open at ten.</p><!-- /wp:paragraph -->',
				status: 'publish',
			},
		} );
		return post.link;
	} );

	/**
	 * The change that waits for review in the newest chat.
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
		'On the Spring opening hours post, change the weekday opening time from nine to eight.'
	);
	const apply = page.getByRole( 'button', { name: 'Apply update' } );
	await apply.waitFor();
	await shot( 'first-change' );
	const first = await waiting();

	await ask( 'Also say that we are closed on Mondays.' );
	await shot( 'second-change' );
	const second = await waiting();
	if ( ! first || ! second || first.id === second.id ) {
		throw new Error( 'Asking for another change did not give a new one.' );
	}
	const text = second.new_content ?? '';
	if ( ! /eight|\b8(?!\d)/i.test( text ) || ! /monday/i.test( text ) ) {
		throw new Error( 'The second proposal does not hold both changes.' );
	}

	await apply.click();
	await page.getByText( 'Post updated.' ).first().waitFor();
	await shot( 'applied' );

	await page.goto( link );
	await shot( 'post-after' );
};
