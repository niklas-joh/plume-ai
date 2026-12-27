/**
 * A bakery has moved. Say so in chat, check the sentences on the screen it opens, change them,
 * look at the site as a visitor and put everything back. The real model calls the tool from the
 * owner's words and decides which sentences should change.
 *
 * Runs on a small finished Plume Pro site with its own limit, see SITES in
 * .github/scripts/feature-try.mjs.
 */
'use strict';

// What the person types.
const MOVED =
	'We have moved. The shop is now at 3 Station Road, Hopton ZZ1 2CD, not 14 Mill Lane, Hopton ZZ1 4AB.';

const OLD = 'Mill Lane';
const NEW = '3 Station Road';

/**
 * The words a visitor reads on a page.
 *
 * @param {Object} page Playwright page.
 * @param {string} url  Page address.
 * @return {Promise<string>} The text.
 */
async function visit( page, url ) {
	await page.goto( url );
	return page.locator( 'body' ).innerText();
}

/**
 * Move the bakery and check it.
 *
 * @param {Object}   tools
 * @param {Object}   tools.page Playwright page.
 * @param {string}   tools.url  Site address.
 * @param {Function} tools.ask  Sends a chat message and waits for the reply.
 * @param {Function} tools.shot Takes laptop and phone screenshots.
 * @return {Promise<string[]>} Lines for the summary.
 */
module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask( MOVED );
	await shot( 'site-words-chat' );

	const reply = await page
		.locator( '.plume-bubble__plain, .plume-bubble__markdown' )
		.last()
		.innerText()
		.catch( () => '' );
	await page.getByText( 'See the changes' ).first().click();
	await page.getByRole( 'button', { name: 'Check the sentences' } ).waitFor();
	await shot( 'site-words-found' );

	await page.getByRole( 'button', { name: 'Check the sentences' } ).click();
	const change = page.getByRole( 'button', { name: /^Change \d+ place/ } );
	await change.waitFor();
	await page.waitForTimeout( 3000 );
	await shot( 'site-words-review' );
	const review = await page.locator( '.plume-words__panel' ).innerText();

	await change.click();
	const putBack = page.getByRole( 'button', {
		name: 'Put everything back',
	} );
	await putBack.waitFor();
	await page.waitForTimeout( 3000 );
	await shot( 'site-words-done' );
	const screen = page.url();

	const after = await visit( page, `${ url }/find-us/` );
	await shot( 'site-words-find-us' );
	if ( ! after.includes( NEW ) || after.includes( OLD ) ) {
		throw new Error( 'The Find us page does not show the new address.' );
	}

	await page.goto( screen );
	await putBack.click();
	await page.getByRole( 'textbox', { name: 'New address' } ).waitFor();
	await shot( 'site-words-put-back' );
	const back = await visit( page, `${ url }/find-us/` );
	if ( ! back.includes( `14 ${ OLD }` ) || back.includes( NEW ) ) {
		throw new Error( 'Putting back did not restore the Find us page.' );
	}

	return [
		`the chat said: ${ reply.replace( /\s+/g, ' ' ).slice( 0, 300 ) }`,
		`the screen offered: ${ review.replace( /\s+/g, ' ' ).slice( 0, 900 ) }`,
		'changed, seen on Find us, and put back',
	];
};
