/**
 * Ask for new words, another picture, one more button and list line, a list line gone, a moved
 * section and a change to an order form on a front page made with Elementor, look at it beside the chat, publish, and
 * put it back. The real model works out which parts of the page to change from the owner's words,
 * and has to say that the order form, which is code, stays as it is.
 *
 * Runs on the small finished site with Elementor on it, see SITES in
 * .github/scripts/feature-try.mjs.
 */
'use strict';

// What the person types.
const ASKED =
	'We bake vegan cakes too now. Update our home page to say so, make the button say "Order a cake", add a second button like it saying "Order bread", show the picture of the cakes instead of the loaves, add "Vegan cakes every Saturday" to the list and take the address off it, move the "Come and see us" section to the top, and add a phone number box to the order form.';

/**
 * What a visitor sees on the front page.
 *
 * @param {Object} page Playwright page.
 * @param {string} url  Site address.
 * @return {Promise<{text: string, pictures: string[]}>} Words and picture files.
 */
async function visit( page, url ) {
	await page.goto( `${ url }/` );
	return {
		text: await page.locator( '.elementor' ).first().innerText(),
		pictures: await page
			.locator( '.elementor img' )
			.evaluateAll( ( found ) => found.map( ( img ) => img.src ) ),
	};
}

/**
 * Change the front page and check it.
 *
 * @param {Object}   tools
 * @param {Object}   tools.page Playwright page.
 * @param {string}   tools.url  Site address.
 * @param {Function} tools.ask  Sends a chat message and waits for the reply.
 * @param {Function} tools.shot Takes laptop and phone screenshots.
 * @return {Promise<string[]>} Lines for the summary.
 */
module.exports = async ( { page, url, ask, shot } ) => {
	// A second tab looks at the site, so the chat stays where it is.
	const visitor = await page.context().newPage();
	const before = await visit( visitor, url );

	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask( ASKED );
	await shot( 'elementor-chat' );
	const card = page.locator( '.plume-page-card' ).last();
	const lines = card.locator( '.plume-element-lines' );
	await lines.waitFor();
	const offered = await card.innerText();
	const reply = await page
		.locator( '.plume-bubble__plain, .plume-bubble__markdown' )
		.last()
		.innerText();

	const publish = page.getByRole( 'button', {
		name: 'Publish',
		exact: true,
	} );
	await page
		.locator( '.plume-draft-pane__frame[data-drawn="true"]' )
		.first()
		.waitFor();
	await page.waitForTimeout( 3000 );
	await shot( 'elementor-beside' );
	if ( ( await visit( visitor, url ) ).text !== before.text ) {
		throw new Error( 'The live page changed before Publish.' );
	}

	await publish.click();
	await page.getByText( 'is live.' ).waitFor();
	await shot( 'elementor-published' );
	const after = await visit( page, url );
	await shot( 'elementor-visitor' );
	if ( after.text === before.text ) {
		throw new Error( 'Publishing did not change the front page.' );
	}

	// Back to the chat later, as an owner who looked at the site would.
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await page.getByText( ASKED.slice( 0, 40 ) ).first().click();
	await page.getByRole( 'button', { name: 'Put back' } ).click();
	await page.getByText( 'is back to how it was.' ).waitFor();
	const back = await visit( visitor, url );
	if ( back.text !== before.text ) {
		throw new Error( 'Put back did not restore the front page.' );
	}

	const seen = after.text.toLowerCase();
	const at = ( words ) => seen.indexOf( words.toLowerCase() );
	const short = ( text, most ) =>
		text.replace( /\s+/g, ' ' ).slice( 0, most );

	return [
		`the card offered: ${ short( offered, 900 ) }`,
		`the reply said: ${ short( reply, 500 ) }`,
		`the first button was renamed: ${ String( at( 'Order a cake' ) >= 0 ) }`,
		`a second button was added: ${ String( at( 'Order bread' ) >= 0 ) }`,
		`the list line was added: ${ String( at( 'Vegan cakes every Saturday' ) >= 0 ) }`,
		`the address was taken off: ${ String( at( '14 Mill Lane' ) < 0 ) }`,
		`the section moved to the top: ${ String(
			at( 'Come and see us' ) >= 0 &&
				at( 'Come and see us' ) < at( 'Order a cake' )
		) }`,
		`the picture changed: ${ String( after.pictures[ 0 ] !== before.pictures[ 0 ] ) }`,
		'seen beside the chat, published, seen as a visitor and put back',
	];
};
