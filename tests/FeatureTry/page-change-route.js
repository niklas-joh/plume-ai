/**
 * Ask from Plume home to change the words of a plain published page, ask whether that was done,
 * ask for one more change before applying the first, then to redesign it, naming it by its title
 * only. The real model picks the tools. No request may open the post drawer: both wording changes
 * are applied from the one newest card and saved as a page, and the redesign is a separate draft
 * that leaves the page as it is. The answer to the question is read from the try's screenshots:
 * it must not deny the change that is waiting.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	const home = () => page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await home();
	const made = await page.evaluate( () =>
		window.wp.apiFetch( {
			path: '/wp/v2/pages',
			method: 'POST',
			data: {
				title: 'Visiting the bakery',
				content:
					'<!-- wp:paragraph --><p>From Tuesday to Saturday we open at eight.</p><!-- /wp:paragraph -->\n\n' +
					'<!-- wp:paragraph --><p>On Sundays we open at ten.</p><!-- /wp:paragraph -->',
				status: 'publish',
			},
		} )
	);
	const content = () =>
		page.evaluate(
			async ( id ) =>
				(
					await window.wp.apiFetch( {
						path: `/wp/v2/pages/${ id }?context=edit`,
					} )
				 ).content.raw,
			made.id
		);
	const noDrawer = async () => {
		if ( await page.locator( '.plume-review-drawer' ).count() ) {
			throw new Error( 'The post drawer opened for a page.' );
		}
	};

	await home();
	await ask(
		'On my Visiting the bakery page, change the Sunday opening time from ten to nine.'
	);
	const cards = page.getByRole( 'link', { name: /^Open the page/ } );
	await cards.first().waitFor();
	// Asked while the change is still waiting, so the saved page does not have it.
	await ask( 'Have you changed the Sunday time on that page?' );
	await shot( 'asked-while-waiting' );
	const before = await cards.count();
	// The second change is asked for while the first is still waiting.
	await ask(
		'On that page, also say we open from Wednesday to Saturday, not Tuesday.'
	);
	const open = cards.nth( before );
	await open.waitFor();
	await noDrawer();
	await shot( 'page-change-card' );

	await open.click();
	await page.locator( '.plume-page-change__result' ).waitFor();
	await shot( 'page-changed' );
	await page.keyboard.press( 'Control+s' );
	await page.waitForFunction( () => {
		const editor = window.wp.data.select( 'core/editor' );
		return ! editor.isEditedPostDirty() && ! editor.isSavingPost();
	} );

	await home();
	const saved = await content();
	if ( ! saved.includes( 'nine' ) || ! saved.includes( 'Wednesday' ) ) {
		throw new Error( 'The saved page does not hold both changes.' );
	}
	await ask( 'Now give my Visiting the bakery page a whole new design.' );
	await page.getByRole( 'button', { name: 'Open the page' } ).waitFor();
	await noDrawer();
	await shot( 'new-design-card' );
	if ( ( await content() ) !== saved ) {
		throw new Error( 'The page changed before anyone approved it.' );
	}

	await page.goto( `${ url }/?page_id=${ made.id }` );
	await shot( 'page-live' );
};
