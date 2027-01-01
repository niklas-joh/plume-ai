/**
 * Ask for a long page in the owner's words, then have it designed for them in
 * one of the styles. The real model writes the page and its styling. The
 * scenario opens the draft, shows what a visitor would see and says how long
 * the design took, whether the editor accepts every block and whether anything
 * is wider than the screen.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'Make me a page about our bakery. Say what we bake, how to order a celebration cake step by step, our prices (a sponge cake is £25), questions people often ask, our opening hours (Tuesday to Saturday, 9 to 5) and how to get in touch at /contact/.'
	);
	const card = page.locator( '.plume-page-card' );
	await card.locator( '.plume-design-button' ).click();
	const designer = page.locator( '.plume-designer' );
	await designer
		.locator( '.plume-designer__item', { hasText: 'Poster' } )
		.click();
	await shot( 'designer' );

	const started = Date.now();
	await designer
		.getByRole( 'button', { name: 'Design it for me' } )
		.click();
	await designer.waitFor( { state: 'detached' } );
	const own = card
		.locator( '.plume-design-button' )
		.filter( { hasText: 'Designed for you' } );
	const problem = card.locator( '.plume-page-card__error' );
	// A long page can take a few minutes to design.
	await own.or( problem ).first().waitFor( { timeout: 600000 } );
	const seconds = Math.round( ( Date.now() - started ) / 1000 );
	await shot( 'designed-card' );
	if ( await problem.count() ) {
		throw new Error( await problem.innerText() );
	}

	await card.getByRole( 'button', { name: 'Open the page' } ).click();
	await page.waitForURL( /post\.php/ );
	await page.waitForFunction(
		() => window.wp?.data?.select( 'core/block-editor' )?.getBlockCount() > 0
	);
	await shot( 'page-in-editor' );
	const { id, invalid } = await page.evaluate( () => {
		const count = ( blocks ) =>
			blocks.reduce(
				( sum, block ) =>
					sum +
					( block.isValid ? 0 : 1 ) +
					count( block.innerBlocks ),
				0
			);
		return {
			id: window.wp.data.select( 'core/editor' ).getCurrentPostId(),
			invalid: count(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			),
		};
	} );

	await page.goto( `${ url }/?page_id=${ id }&preview=true` );
	await shot( 'page-draft' );
	const wider = [];
	for ( const width of [ 1280, 390 ] ) {
		await page.setViewportSize( { width, height: 800 } );
		const over = await page.evaluate(
			() =>
				document.documentElement.scrollWidth -
				document.documentElement.clientWidth
		);
		wider.push( `${ over }px at ${ width }` );
	}
	await page.setViewportSize( { width: 1280, height: 800 } );

	const words = await page.locator( 'main' ).innerText();
	const found = ( yes ) => ( yes ? 'yes' : 'no' );
	return [
		`design took ${ seconds } seconds`,
		`blocks the editor rejects: ${ invalid }`,
		`wider than the screen by: ${ wider.join( ', ' ) }`,
		`price on the page: ${ found( words.includes( '£25' ) ) }`,
		`opening days on the page: ${ found( /Tuesday/i.test( words ) ) }`,
	];
};
